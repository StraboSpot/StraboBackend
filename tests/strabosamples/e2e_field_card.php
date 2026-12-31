<?php
/**
 * File: tests/strabosamples/e2e_field_card.php
 * Description: The StraboField card on the Sample Overview (2026-11-29):
 *              - samples_field_card() (samplesdb/lib/field_card.php): counts
 *                (orientations with their associated ones, samples without
 *                {id} stubs, photos that have a file, tags by spot and by
 *                feature), geometry only for a spot on the real map, the
 *                owner's other samples from the same spot;
 *              - /samples_field_card.php over real HTTP: a logged-out visitor
 *                gets a public sample's cards for public Field projects only,
 *                a private or missing sample answers the same 404; a signed-in
 *                viewer gets what the page shows them;
 *              - the page's Field button opens the sample's own spot, and the
 *                dataset page takes ?spot_id=.
 *
 *              Fixtures: users 94830-94831, samples "fcard-*", graph ids
 *              977970000000001 and up. Everything is removed at the end.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/strabosamples/e2e_field_card.php
 *
 * @package    StraboSpot Tests
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'includes/geophp/geoPHP.inc';
require_once 'samplesdb/lib/sample_public.php';
require_once 'samplesdb/lib/field_card.php';

$OWNER = 94830; $OTHER = 94831;
$U = array($OWNER, $OTHER);
$NEO_MIN = 977970000000000; $NEO_MAX = 977970000000999;
$PROJ = 977970000000001; $DS = 977970000000002;
$SPOT_A = 977970000000011; $SPOT_B = 977970000000012; $SPOT_C = 977970000000013; $SPOT_D = 977970000000014;
$sessionFiles = array();
$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 500) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }

function cleanup() {
	global $db, $neodb, $U, $sessionFiles, $NEO_MIN, $NEO_MAX, $OWNER;
	$in = implode(',', array_map('intval', $U));
	$neodb->query("MATCH (i:Image) WHERE i.id >= $NEO_MIN AND i.id <= $NEO_MAX DETACH DELETE i");
	$neodb->query("MATCH (s:Spot) WHERE s.id >= $NEO_MIN AND s.id <= $NEO_MAX DETACH DELETE s");
	$neodb->query("MATCH (d:Dataset) WHERE d.id >= $NEO_MIN AND d.id <= $NEO_MAX DETACH DELETE d");
	$neodb->query("MATCH (p:Project) WHERE p.id >= $NEO_MIN AND p.id <= $NEO_MAX DETACH DELETE p");
	$neodb->query("MATCH (u:User {userpkey: $OWNER}) DETACH DELETE u");
	$db->query("DELETE FROM strabosearch.item_hit WHERE item_type = 'spot' AND item_userpkey IN ($in)");
	$db->query("DELETE FROM strabosamples.samples WHERE userpkey IN ($in)");
	$db->query("DELETE FROM users WHERE pkey IN ($in)");
	foreach ($sessionFiles as $f) @unlink($f);
}
function mk($id, $name) {
	global $db, $OWNER;
	$db->prepare_query(
		"INSERT INTO strabosamples.samples (id, userpkey, name, description, display_sample_type, created_by, modified_by)
		 VALUES ($1, $2, $3, 'Field card fixture', 'intact_rock', $2, $2)", array($id, $OWNER, $name));
}
function link_field($id, $spot, $public) {
	global $db, $OWNER, $DS;
	$db->prepare_query("INSERT INTO strabosamples.sample_subsystem_links (sample_id, sample_userpkey, subsystem, reference_id, reference_userpkey, reference_metadata)
		VALUES ($1, $2, 'field', $3, $2, $4::jsonb)", array($id, $OWNER, (string)$spot, json_encode(array('dataset_id' => (string)$DS))));
	$has = $db->get_var_prepared("SELECT 1 FROM strabosearch.item_hit WHERE item_type = 'spot' AND item_id = $1 AND item_userpkey = $2", array((string)$spot, $OWNER));
	if (!$has) $db->prepare_query("INSERT INTO strabosearch.item_hit (item_type, item_id, item_userpkey, project_id, project_userpkey, project_subsystem, project_ispublic)
		VALUES ('spot', $1, $2, 'fcard-proj', $2, 'field', $3)", array((string)$spot, $OWNER, $public ? 't' : 'f'));
}
function forgeSession($pkey) {
	global $sessionFiles;
	$sid = substr(bin2hex(random_bytes(16)), 0, 26);
	$path = '/var/lib/php/sessions/sess_' . $sid;
	file_put_contents($path, 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';LAST_ACTIVITY|i:' . time() . ';');
	chmod($path, 0600); @chown($path, 'www-data'); @chgrp($path, 'www-data');
	$sessionFiles[] = $path;
	return $sid;
}
function http($url, $sid = null) {
	$ch = curl_init('http://localhost' . $url);
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false);
	if ($sid !== null) $o[CURLOPT_HTTPHEADER] = array('Cookie: PHPSESSID=' . $sid);
	curl_setopt_array($ch, $o);
	$body = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	return array('status' => $code, 'body' => $body, 'j' => json_decode($body, true));
}
function cards($id, $sid = null, $owner = null) {
	global $OWNER;
	return http('/samples_field_card.php?owner=' . ($owner === null ? $OWNER : $owner) . '&id=' . rawurlencode($id), $sid);
}
function q($s) { return "'" . str_replace(array('\\', "'"), array('\\\\', "\\'"), $s) . "'"; }

cleanup();
foreach (array($OWNER => 'Owner', $OTHER => 'Other') as $u => $n) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Card', $2, $3, 'x', 'x', TRUE, FALSE)",
		array($u, $n, "fcard$u@test.strabospot.org"));
}

try {

// ---- graph fixtures -------------------------------------------------------
$tags = json_encode(array(
	array('id' => 1, 'name' => 'Granite unit', 'type' => 'geologic_unit', 'spots' => array($SPOT_A, $SPOT_B)),
	array('id' => 2, 'name' => 'By feature', 'type' => 'concept', 'features' => array((string)$SPOT_A => array(5))),
	array('id' => 3, 'name' => 'Elsewhere', 'type' => 'concept', 'spots' => array($SPOT_D)),
	array('id' => 4, 'type' => 'other', 'spots' => array((string)$SPOT_A)),
));
$orient = json_encode(array(
	array('type' => 'planar_orientation', 'strike' => 10, 'dip' => 20, 'associated_orientation' => array(array('type' => 'linear_orientation', 'trend' => 5, 'plunge' => 6))),
	array('type' => 'linear_orientation', 'trend' => 100, 'plunge' => 30),
));
$samplesA = json_encode(array(
	array('id' => 1, 'sample_id_name' => 'fcard A1', 'material_type' => 'intact_rock'),
	array('id' => 2, 'sample_id_name' => 'fcard A2'),
	array('id' => 3),                                   // a parent's stub of a sample spot: not counted
));
$neodb->query("CREATE (u:User {userpkey: $OWNER})");
$neodb->query("MATCH (u:User {userpkey: $OWNER})
	CREATE (p:Project {id: $PROJ, userpkey: $OWNER, desc_project_name: 'Field card project', json_tags: " . q($tags) . "})
	CREATE (d:Dataset {id: $DS, userpkey: $OWNER, name: 'Field card dataset'})
	CREATE (u)-[:HAS_PROJECT]->(p) CREATE (p)-[:HAS_DATASET]->(d)
	CREATE (a:Spot {id: $SPOT_A, userpkey: $OWNER, name: 'Outcrop A', date: '2026-03-25T23:59:28.000Z', geometrytype: 'Point',
	                wkt: 'POINT (-95.25 38.95)', origwkt: 'POINT (-95.25 38.95)',
	                json_orientation_data: " . q($orient) . ", json_samples: " . q($samplesA) . "})
	CREATE (b:Spot {id: $SPOT_B, userpkey: $OWNER, name: 'On a photo', geometrytype: 'Point', image_basemap: 977970000000101,
	                wkt: 'POINT (1200 800)', origwkt: 'POINT (1200 800)', json_samples: " . q(json_encode(array(array('id' => 9, 'sample_id_name' => 'fcard B1')))) . "})
	CREATE (c:Spot {id: $SPOT_C, userpkey: $OWNER, name: 'Pixel shape, no flag', geometrytype: 'Point', wkt: 'POINT (5000 3000)', origwkt: 'POINT (5000 3000)'})
	CREATE (e:Spot {id: $SPOT_D, userpkey: $OWNER, name: 'Private spot', geometrytype: 'LineString',
	                wkt: 'LINESTRING (-95.25 38.95, -95.24 38.96)', origwkt: 'LINESTRING (-95.25 38.95, -95.24 38.96)'})
	CREATE (d)-[:HAS_SPOT]->(a) CREATE (d)-[:HAS_SPOT]->(b) CREATE (d)-[:HAS_SPOT]->(c) CREATE (d)-[:HAS_SPOT]->(e)
	CREATE (i2:Image {id: 977970000000102, userpkey: $OWNER, filename: 'fcard-2', title: 'Second', caption: 'A caption', image_type: 'photo', width: 800, height: 600})
	CREATE (i1:Image {id: 977970000000101, userpkey: $OWNER, filename: 'fcard-1', title: 'First', image_type: 'sketch', width: 1200, height: 900})
	CREATE (i3:Image {id: 977970000000103, userpkey: $OWNER, title: 'No file'})
	CREATE (a)-[:HAS_IMAGE]->(i2) CREATE (a)-[:HAS_IMAGE]->(i1) CREATE (a)-[:HAS_IMAGE]->(i3)");

mk('fcard-a1', 'fcard A1');   link_field('fcard-a1', $SPOT_A, true);
mk('fcard-a2', 'fcard A2');   link_field('fcard-a2', $SPOT_A, true);
mk('fcard-b1', 'fcard B1');   link_field('fcard-b1', $SPOT_B, true);
mk('fcard-c1', 'fcard C1');   link_field('fcard-c1', $SPOT_C, true);
mk('fcard-priv', 'fcard P');  link_field('fcard-priv', $SPOT_D, false);
mk('fcard-mixed', 'fcard M'); link_field('fcard-mixed', $SPOT_A, true); link_field('fcard-mixed', $SPOT_D, false);
mk('fcard-gone', 'fcard G');  link_field('fcard-gone', 977970000000099, true);

// ===========================================================================
section('samples_field_card(): a spot on the map');
$c = samples_field_card($db, $neodb, $SPOT_A, $OWNER, 'fcard-a1', $OWNER);
check('found, with the spot name, date and dataset', $c !== null && $c['spot']['name'] === 'Outcrop A'
	&& $c['spot']['date'] === '2026-03-25T23:59:28.000Z' && $c['dataset_id'] === (string)$DS, $c);
check('geometry is the lon/lat point', $c['geometry'] === array('type' => 'Point', 'coordinates' => array(-95.25, 38.95)) && $c['drawn_on'] === null, $c['geometry']);
check('orientations count the associated ones (2 + 1)', $c['counts']['orientations'] === 3, $c['counts']);
check('samples skip the {id} stub (2 of 3)', $c['counts']['samples'] === 2, $c['counts']);
check('photos: only records with a file (2 of 3), oldest first', $c['counts']['photos'] === 2 && count($c['photos']) === 2
	&& $c['photos'][0]['id'] === '977970000000101' && $c['photos'][1]['title'] === 'Second', $c['photos']);
check('photo details: caption, type, size', $c['photos'][1]['caption'] === 'A caption' && $c['photos'][1]['image_type'] === 'photo'
	&& $c['photos'][1]['width'] === 800 && $c['photos'][1]['height'] === 600 && $c['photos'][0]['caption'] === null);
check('photo file names are never sent', strpos(json_encode($c), 'fcard-1') === false && strpos(json_encode($c), 'filename') === false);
$names = array_map(function ($t) { return $t['name']; }, $c['tags']);
check('tags: by spot list, by feature map, a nameless one; not another spot\'s', $c['counts']['tags'] === 3
	&& $names === array('Granite unit', 'By feature', 'Unnamed tag'), $names);
check('same-spot samples: the other ones of this owner, not itself', array_map(function ($s) { return $s['id']; }, $c['siblings']) === array('fcard-a2', 'fcard-mixed'), $c['siblings']);

section('samples_field_card(): a sample that is its own spot');
// StraboField names a sample's own spot after the sample; the spot it was collected at keeps a
// stub of it. The card names that spot (Ellen Nelson 2026-12-07: "Site01-05" should read "Site01").
$SPOT_N = 977970000000021; $SPOT_P = 977970000000022; $SPOT_L = 977970000000023;
$neodb->query("MATCH (d:Dataset {id: $DS})
	CREATE (n:Spot {id: $SPOT_N, userpkey: $OWNER, name: 'Site01-05', isSample: 1, geometrytype: 'Point', wkt: 'POINT (-122.48 48.73)', origwkt: 'POINT (-122.48 48.73)',
	                json_samples: " . q(json_encode(array(array('id' => $SPOT_N, 'sample_id_name' => 'Site01-05')))) . "})
	CREATE (par:Spot {id: $SPOT_P, userpkey: $OWNER, name: 'Site01', json_samples: " . q(json_encode(array(array('id' => $SPOT_N)))) . "})
	CREATE (l:Spot {id: $SPOT_L, userpkey: $OWNER, name: 'Loose-1', isSample: 1,
	                json_samples: " . q(json_encode(array(array('id' => $SPOT_L, 'sample_id_name' => 'Loose-1')))) . "})
	CREATE (d)-[:HAS_SPOT]->(n) CREATE (d)-[:HAS_SPOT]->(par) CREATE (d)-[:HAS_SPOT]->(l)");
$n = samples_field_card($db, $neodb, $SPOT_N, $OWNER, 'fcard-n', $OWNER);
check('the spot name is the spot the sample sits under, not the sample\'s own name', $n !== null && $n['spot']['name'] === 'Site01', $n);
check('the rest of the card is still the sample\'s own spot (id, place, its one sample)', $n['spot']['id'] === (string)$SPOT_N
	&& $n['geometry'] === array('type' => 'Point', 'coordinates' => array(-122.48, 48.73)) && $n['counts']['samples'] === 1, $n);
$l = samples_field_card($db, $neodb, $SPOT_L, $OWNER, 'fcard-l', $OWNER);
check('a sample spot under no spot keeps its own name', $l !== null && $l['spot']['name'] === 'Loose-1', $l);
check('a normal spot keeps its name', $c['spot']['name'] === 'Outcrop A');

section('samples_field_card(): spots without a place on the map');
$b = samples_field_card($db, $neodb, $SPOT_B, $OWNER, 'fcard-b1', $OWNER);
check('drawn on a photo: no geometry, says so', $b !== null && $b['geometry'] === null && $b['drawn_on'] === 'photo', $b);
check('zero counts come back as zeros', $b['counts'] === array('orientations' => 0, 'photos' => 0, 'samples' => 1, 'tags' => 1), $b['counts']);
$cc = samples_field_card($db, $neodb, $SPOT_C, $OWNER, 'fcard-c1', $OWNER);
check('coordinates outside lon/lat are not put on a map', $cc !== null && $cc['geometry'] === null && $cc['drawn_on'] === null, $cc);
$d = samples_field_card($db, $neodb, $SPOT_D, $OWNER, 'fcard-priv', $OWNER);
check('a line keeps its shape', $d['geometry']['type'] === 'LineString' && count($d['geometry']['coordinates']) === 2, $d['geometry']);
check('a spot that is gone -> null', samples_field_card($db, $neodb, 977970000000099, $OWNER, 'fcard-gone', $OWNER) === null);
check('the same spot id under another account -> null', samples_field_card($db, $neodb, $SPOT_A, $OTHER, 'fcard-a1', $OWNER) === null);
check('a spot id that is not a number -> null (never reaches the query)', samples_field_card($db, $neodb, "1}) RETURN 1 //", $OWNER, 'fcard-a1', $OWNER) === null);

// ===========================================================================
section('HTTP, logged out');
$r = cards('fcard-a1');
$k = $OWNER . '|' . $SPOT_A;
check('public sample -> 200 with its card', $r['status'] === 200 && !empty($r['j']['ok']) && isset($r['j']['cards'][$k]) && $r['j']['cards'][$k]['counts']['photos'] === 2, $r['body']);
check('same-spot samples shown are public ones', array_map(function ($s) { return $s['id']; }, $r['j']['cards'][$k]['siblings']) === array('fcard-a2', 'fcard-mixed'));
$r = cards('fcard-priv');
check('private sample -> 404 not_found, nothing else', $r['status'] === 404 && $r['j'] === array('ok' => false, 'error' => 'not_found'), $r['body']);
$r2 = cards('fcard-does-not-exist');
check('missing sample -> the identical answer', $r2['status'] === 404 && $r2['body'] === $r['body']);
$r = cards('fcard-mixed');
check('one public and one private Field project -> only the public card', $r['status'] === 200 && array_keys($r['j']['cards']) === array($k), $r['body']);
check('nothing of the private spot leaks', strpos($r['body'], 'Private spot') === false && strpos($r['body'], (string)$SPOT_D) === false);
$r = cards('fcard-a1', null, $OTHER);
check('the same id under another owner -> 404', $r['status'] === 404);
$r = http('/samples_field_card.php');
check('no parameters -> 404', $r['status'] === 404);
$r = cards('fcard-gone');
check('a link to a spot that is gone -> 200 with no card', $r['status'] === 200 && $r['j']['cards'] === array(), $r['body']);

section('HTTP, signed in');
$sidOwner = forgeSession($OWNER);
$sidOther = forgeSession($OTHER);
$r = cards('fcard-priv', $sidOwner);
check('owner gets the private sample\'s card', $r['status'] === 200 && isset($r['j']['cards'][$OWNER . '|' . $SPOT_D]), $r['body']);
$r = cards('fcard-mixed', $sidOwner);
check('owner gets both cards', $r['status'] === 200 && count($r['j']['cards']) === 2);
$r = cards('fcard-priv', $sidOther);
check('another signed-in user, private sample -> 404, as on the page', $r['status'] === 404 && $r['j'] === array('ok' => false, 'error' => 'not_found'), $r['body']);
check('no PHP warnings in the answers', !preg_match('/(Warning|Notice|Fatal error|Deprecated)/', $r['body']));

// ===========================================================================
section('the button opens the sample\'s own spot');
$page = http('/samples/' . $OWNER . '/fcard-a1', $sidOwner);
$payload = preg_match('#<script type="application/json" id="sd-data">(.*?)</script>#s', $page['body'], $m) ? json_decode($m[1], true) : null;
$href = $payload ? $payload['links'][0]['view_href'] : null;
check('Field link goes to the dataset with spot_id', $href === '/StraboFieldDatasetDetail/?dataset_id=' . $DS . '&owner=' . $OWNER . '&spot_id=' . $SPOT_A, $href);
check('page has no PHP warnings', $page['status'] === 200 && !preg_match('/(Warning|Notice|Fatal error)<\/b>/', $page['body']));
$dp = http('/StraboFieldDatasetDetail/?dataset_id=' . $DS . '&spot_id=' . $SPOT_A);
check('dataset page selects that spot', $dp['status'] === 200 && strpos($dp['body'], 'highlight_spot_id: ' . $SPOT_A) !== false);
$dp = http('/StraboFieldDatasetDetail/?dataset_id=' . $DS . '&spot_id=' . rawurlencode('1;alert(1)'));
check('a spot_id that is not a number is ignored', $dp['status'] === 200 && strpos($dp['body'], 'highlight_spot_id: null') !== false && strpos($dp['body'], 'alert(1)') === false);
$dp = http('/StraboFieldDatasetDetail/?dataset_id=' . $DS);
check('no spot_id: as before', strpos($dp['body'], 'highlight_spot_id: null') !== false);

} finally {
	cleanup();
}

echo "\n" . ($fail === 0 ? "ALL PASS" : "FAILURES") . ": $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
