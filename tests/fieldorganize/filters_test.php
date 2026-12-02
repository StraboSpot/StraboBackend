<?php
/**
 * File: tests/fieldorganize/filters_test.php
 * Description: Suite for the filters of the Move spots list on "Organize
 *              Datasets" (StraboField data management tools, phase 3,
 *              2026-12-02): FieldOrganize::filterFacts(), the spot list as
 *              JSON, and the filter bar on the page.
 *
 *              A made-up project of two datasets whose spots differ in what
 *              the filters ask about: orientation measurements of each type
 *              (one kept under another, one in the property older data
 *              uses), a trace, tags and a rock unit (by spot and by a
 *              feature of a spot), a rock unit kept on the spot itself,
 *              notes, sedimentology, a photo and a sample. One spot sits in
 *              both datasets; another account has a project of its own.
 *
 *              Fixture users 94853 and 94854 (emails fofilter99-...);
 *              everything the suite makes is removed again.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/fieldorganize/filters_test.php
 *              To look at the page with the made-up project:
 *                ... filters_test.php --keep     leaves it, prints the address and a session id
 *                ... filters_test.php --cleanup  removes it
 *
 * @package    StraboSpot Tests
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
error_reporting(E_ERROR);
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'db/strabospotclass.php';
require_once 'includes/geophp/geoPHP.inc';
require_once 'includes/UUID.php';
require_once 'db/lib/search_sync.php';
require_once 'includes/fieldorganize/FieldOrganizeJob.php';

$OWNER = 94853; $OTHER = 94854;
$FIX = array($OWNER => 'fofilter99-owner@example.org', $OTHER => 'fofilter99-other@example.org');
$BASE = 'http://localhost';
$SESS = '/var/lib/php/sessions';
$TOKEN = bin2hex(random_bytes(16));
$ROOT = '/srv/app/www';

$P = 94853000000001; $D1 = 94853000000011; $D2 = 94853000000012;
$S = array(); for ($i = 1; $i <= 12; $i++) $S[$i] = 94853000000100 + $i;
$IMG = 94853000000201; $SMP = 94853000000301;
$T_UNIT = 94853000000501; $T_CONCEPT = 94853000000502; $T_FEATURE = 94853000000503; $T_EMPTY = 94853000000504; $T_GONE = 94853000000505;
$XP = 94854000000001; $XD = 94854000000011; $XS = 94854000000101;

$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 1500) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }
function strabo($pk) { global $db, $neodb; $s = new StraboSpot($neodb, $pk, $db); $s->setuuid(new UUID()); return $s; }
$sids = array();
function cleanup() {
	global $db, $neodb, $FIX, $SESS, $sids, $ROOT;
	$in = implode(',', array_keys($FIX));
	foreach ($neodb->get_results("MATCH (i:Image) WHERE i.userpkey IN [$in] RETURN i.id AS id") ?: array() as $r) @unlink("$ROOT/versions/images/" . $r->get('id'));
	$neodb->query("MATCH (n) WHERE n.userpkey IN [$in] DETACH DELETE n");
	$arr = "{" . $in . "}";
	$db->prepare_query("DELETE FROM strabosearch.item_hit WHERE item_userpkey = ANY($1) OR project_userpkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM strabosearch.image_hit WHERE image_userpkey = ANY($1) OR project_userpkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM project WHERE user_pkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM dataset WHERE user_pkey = ANY($1)", array($arr));
	foreach (array('sample_subsystem_links', 'sample_collaborators', 'sample_changelog') as $t) $db->query("delete from strabosamples.$t where sample_userpkey in ($in)");
	$db->query("delete from strabosamples.samples where userpkey in ($in)");
	$rows = $db->get_results_prepared("select uuid from versions where userpkey in ($in)", array());
	if ($rows) foreach ($rows as $r) if (preg_match('/^[0-9a-f-]{36}$/i', (string)$r->uuid)) @unlink("$ROOT/versions/" . $r->uuid);
	$db->query("delete from versions where userpkey in ($in)");
	$db->query("delete from field_organize where user_pkey in ($in)");
	$db->query("delete from field_copy where user_pkey in ($in)");
	$db->query("delete from collaborators where project_owner_user_pkey in ($in)");
	$db->query("delete from users where pkey in ($in)");
	foreach ($sids as $sid) @unlink("$SESS/sess_$sid");
	// a session a --keep run left behind
	foreach (glob("$SESS/sess_fofilter99*") ?: array() as $f) @unlink($f);
}
function forge($pkey, $email, $sid = null) {
	global $SESS, $sids, $TOKEN;
	if ($sid === null) { $sid = substr(bin2hex(random_bytes(16)), 0, 26); $sids[] = $sid; }
	file_put_contents("$SESS/sess_$sid", 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';username|s:' . strlen($email) . ':"' . $email . '";LAST_ACTIVITY|i:' . time() . ';'
		. 'fieldorganize_csrf|s:' . strlen($TOKEN) . ':"' . $TOKEN . '";');
	chmod("$SESS/sess_$sid", 0600); @chown("$SESS/sess_$sid", 'www-data'); @chgrp("$SESS/sess_$sid", 'www-data');
	return $sid;
}
function web($path, $sid) {
	global $BASE;
	$ch = curl_init($BASE . $path);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $sid ? array('Cookie: PHPSESSID=' . $sid) : array()));
	$body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	return array($code, (string)$body);
}
function noisy($body) { return preg_match('~<b>(Warning|Notice|Deprecated|Fatal error|Parse error)</b>~', $body) === 1; }
function pt($x, $y) { return array('type' => 'Point', 'coordinates' => array($x, $y)); }
function feature($geom, $props) { return json_decode(json_encode(array('type' => 'Feature', 'geometry' => $geom, 'properties' => $props))); }

if (in_array('--cleanup', $argv, true)) { cleanup(); echo "The made-up project of the filters suite is removed.\n"; exit(0); }

// ---------------------------------------------------------------------------
cleanup();
foreach ($FIX as $pk => $email) {
	$db->prepare_query("insert into users (pkey, firstname, lastname, password, hash, email, active) values ($1, 'FO', 'Filter', crypt('fixture-pw', gen_salt('md5')), $2, $3, true)",
		array($pk, 'fofilter99hash' . $pk, $email));
	$neodb->query("CREATE (:User {userpkey: $pk, email: '$email', firstname: 'FO', lastname: 'Filter'})");
}
$sidO = forge($OWNER, $FIX[$OWNER]); $sidX = forge($OTHER, $FIX[$OTHER]);

section('the made-up project');

$s = strabo($OWNER);
$res = $s->insertProject(json_encode(array(
	'id' => $P, 'date' => '2019-06-01T10:00:00.000Z', 'modified_timestamp' => 1780000000000,
	'description' => array('project_name' => 'Filters <demo>'),
	'tags' => array(
		array('id' => $T_UNIT, 'name' => 'Kd', 'type' => 'geologic_unit', 'map_unit_name' => 'Dakota', 'unit_label_abbreviation' => 'Kd', 'spots' => array($S[1], $S[2], $S[9])),
		array('id' => $T_CONCEPT, 'name' => "Fault <zone> & 'more'", 'type' => 'concept', 'spots' => array($S[2], $S[3])),
		// a tag that names a measurement of spot 4, not the spot
		array('id' => $T_FEATURE, 'name' => 'Checked by JD', 'type' => 'other', 'features' => array((string)$S[4] => array(94853000000404))),
		array('id' => $T_EMPTY, 'name' => 'Nobody yet', 'type' => 'other', 'spots' => array()),
		// a tag that names only a spot this project does not hold
		array('id' => $T_GONE, 'name' => 'Left behind', 'type' => 'other', 'spots' => array(94853000009999)),
	),
)));
check('fixture project saved', isset($res->id) && (int)$res->id === $P, $res);
$line = array('type' => 'LineString', 'coordinates' => array(array(-105.26, 38.56), array(-105.24, 38.57)));
$poly = array('type' => 'Polygon', 'coordinates' => array(array(array(-105.3, 38.5), array(-105.2, 38.5), array(-105.2, 38.6), array(-105.3, 38.5))));
$sets = array(
	array($D1, 'Smith 2019', array(
		feature(pt(-105.25, 38.55), array('id' => $S[1], 'name' => 'JS-001', 'date' => '2019-06-01T16:00:00.000Z', 'modified_timestamp' => 1780000001000,
			'orientation_data' => array(array('type' => 'planar_orientation', 'id' => 94853000000401, 'strike' => 10, 'dip' => 20, 'feature_type' => 'bedding')))),
		feature(pt(-105.251, 38.551), array('id' => $S[2], 'name' => 'JS-002', 'date' => '2019-06-01T17:00:00.000Z', 'modified_timestamp' => 1780000002000,
			'notes' => 'Good exposure',
			'orientation_data' => array(
				array('type' => 'planar_orientation', 'id' => 94853000000402, 'strike' => 30, 'dip' => 40, 'feature_type' => 'fault',
					'associated_orientation' => array(array('type' => 'linear_orientation', 'id' => 94853000000403, 'trend' => 5, 'plunge' => 6, 'feature_type' => 'slickenlines')))))),
		feature(pt(-105.252, 38.552), array('id' => $S[3], 'name' => 'JS-003 joints', 'date' => '2019-06-02T16:00:00.000Z', 'modified_timestamp' => 1780000003000,
			'orientation_data' => array(
				array('type' => 'planar_orientation', 'id' => 94853000000404, 'strike' => 50, 'dip' => 60, 'feature_type' => 'option_13'),
				array('type' => 'planar_orientation', 'id' => 94853000000405, 'strike' => 55, 'dip' => 65)))),
		feature(pt(-105.253, 38.553), array('id' => $S[4], 'name' => 'JS-004', 'date' => '2019-06-02T17:00:00.000Z', 'modified_timestamp' => 1780000004000,
			'orientation_data' => array(array('type' => 'linear_orientation', 'id' => 94853000000406, 'trend' => 100, 'plunge' => 0, 'feature_type' => 'fold_hinge')),
			'images' => array(array('id' => $IMG, 'title' => 'Hinge', 'image_type' => 'photo', 'width' => 4000, 'height' => 3000)))),
		feature($line, array('id' => $S[5], 'name' => 'Contact A', 'date' => '2019-06-03T16:00:00.000Z', 'modified_timestamp' => 1780000005000,
			'trace' => array('trace_feature' => true, 'trace_type' => 'contact', 'trace_quality' => 'known'))),
		feature($poly, array('id' => $S[6], 'name' => 'Map area', 'date' => '2019-06-03T17:00:00.000Z', 'modified_timestamp' => 1780000006000)),
	)),
	array($D2, 'Lee 2021', array(
		feature(pt(-105.26, 38.54), array('id' => $S[7], 'name' => 'ML-001', 'date' => '2021-07-10T16:00:00.000Z', 'modified_timestamp' => 1780000007000,
			'orientation_data' => array(array('type' => 'tabular_orientation', 'id' => 94853000000407, 'strike' => 70, 'dip' => 80, 'feature_type' => 'dike')))),
		feature(pt(-105.261, 38.541), array('id' => $S[8], 'name' => 'ML-002', 'date' => '2021-07-10T17:00:00.000Z', 'modified_timestamp' => 1780000008000,
			'samples' => array(array('id' => $SMP, 'sample_id_name' => 'ML-2a', 'material_type' => 'intact_rock', 'label' => 'ML-2a')))),
		feature(pt(-105.262, 38.542), array('id' => $S[9], 'name' => 'ML-003', 'date' => '2021-07-11T16:00:00.000Z', 'modified_timestamp' => 1780000009000,
			'sed' => array('character' => 'bed', 'interval' => array('interval_thickness' => 1.8, 'thickness_units' => 'm')))),
		feature($line, array('id' => $S[10], 'name' => 'Route', 'date' => '2021-07-11T17:00:00.000Z', 'modified_timestamp' => 1780000010000,
			'trace' => array('trace_feature' => false))),
		// no date, no name: the oldest data has such spots
		feature(pt(-105.264, 38.544), array('id' => $S[11], 'modified_timestamp' => 1780000011000)),
		feature(pt(-105.265, 38.545), array('id' => $S[12], 'name' => 'ML-006 bedding', 'date' => '2021-07-12T16:00:00.000Z', 'modified_timestamp' => 1780000012000)),
	)),
);
foreach ($sets as $set) {
	list($did, $dname, $spots) = $set;
	$s->insertDataset(json_encode(array('id' => $did, 'name' => $dname, 'date' => '2019-06-01T10:00:00.000Z', 'modified_timestamp' => 1780000000500)), null, $OWNER);
	$s->addDatasetToProject($P, $did, "HAS_DATASET");
	$s->setSampleSyncContext($P, $did);
	foreach ($s->fixIncomingBasemaps($spots) as $spot) {
		$s->insertSpot(json_encode($spot));
		$s->addSpotToDataset($did, $spot->properties->id);
	}
	$s->clearSampleSyncContext();
	$s->setDatasetCenter($did);
	$s->setProjectCenter($P);
	$s->buildPgDataset($did);
	field_search_sync_dataset($db, $neodb, $did, $OWNER);
}
// Older data: spot 12 keeps its measurements in a property without "json_", and a rock unit on the spot itself.
$old = addslashes(json_encode(array(array('type' => 'planar_orientation', 'id' => 94853000000408, 'strike' => 1, 'dip' => 2, 'feature_type' => 'bedding'))));
$unit = addslashes(json_encode(array('map_unit_name' => 'Goler Formation', 'unit_label_abbreviation' => 'Tgs')));
$neodb->query("match (s:Spot) where s.id = {$S[12]} and s.userpkey = $OWNER set s.orientation_data = '$old', s.json_rock_unit = '$unit' return s");
// spot 6 sits in both datasets
$s->addSpotToDataset($D2, $S[6]);
// the other account has a project with one spot, tagged
$x = strabo($OTHER);
$x->insertProject(json_encode(array('id' => $XP, 'modified_timestamp' => 1780000000000, 'description' => array('project_name' => 'Somebody else'),
	'tags' => array(array('id' => 94854000000501, 'name' => 'Theirs only', 'type' => 'other', 'spots' => array($XS))))));
$x->insertDataset(json_encode(array('id' => $XD, 'name' => 'Theirs', 'modified_timestamp' => 1780000000500)), null, $OTHER);
$x->addDatasetToProject($XP, $XD, "HAS_DATASET");
$x->insertSpot(json_encode(feature(pt(1, 1), array('id' => $XS, 'name' => 'Theirs', 'modified_timestamp' => 1780000000900,
	'orientation_data' => array(array('type' => 'planar_orientation', 'id' => 94854000000401, 'strike' => 1, 'dip' => 2, 'feature_type' => 'vein'))))));
$x->addSpotToDataset($XD, $XS);

$n = (int)$neodb->get_var("match (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(s:Spot) where p.id = $P and p.userpkey = $OWNER return count(distinct s)");
check('the project holds 12 spots', $n === 12, $n);

if (in_array('--keep', $argv, true)) {
	$sid = forge($OWNER, $FIX[$OWNER], 'fofilter99keep' . substr(bin2hex(random_bytes(8)), 0, 12));
	echo "\nThe made-up project is left in place.\n  page:    $BASE/field_organize?p=$P&go=1\n  session: $sid   (cookie PHPSESSID)\n  remove:  php tests/fieldorganize/filters_test.php --cleanup\n";
	foreach ($sids as $x) @unlink("$SESS/sess_$x");
	exit(0);
}

// ---------------------------------------------------------------------------
section('what the filters know of each spot');

$fo = new FieldOrganize($db, $neodb);
$before = json_encode($neodb->get_results("match (n) where n.userpkey = $OWNER return count(n) as n, sum(coalesce(n.modified_timestamp, 0)) as t")[0]->values());
$f = $fo->filterFacts($OWNER, $P);
$kindKeys = array_map(function ($k) { return $k[0]; }, $f['kinds']);
$kindLabel = array(); foreach ($f['kinds'] as $k) $kindLabel[$k[0]] = $k[2];
$kindGroup = array(); foreach ($f['kinds'] as $k) $kindGroup[$k[0]] = $k[1];
$tagKeys = array_map(function ($k) { return $k[0]; }, $f['tags']);
$tagLabel = array(); foreach ($f['tags'] as $k) $tagLabel[$k[0]] = $k[2];
$tagGroup = array(); foreach ($f['tags'] as $k) $tagGroup[$k[0]] = $k[1];
$kindsOf = function ($i) use ($f, $S, $kindKeys) { $o = array(); foreach ($f['spots'][(string)$S[$i]]['kinds'] ?? array() as $at) $o[] = $kindKeys[$at]; sort($o); return $o; };
$tagsOf = function ($i) use ($f, $S, $tagKeys) { $o = array(); foreach ($f['spots'][(string)$S[$i]]['tags'] ?? array() as $at) $o[] = $tagKeys[$at]; sort($o); return $o; };

$want = array('planar', 'planar:bedding', 'planar:fault', 'planar:option_13', 'linear', 'linear:fold_hinge', 'linear:slickenlines', 'tabular', 'tabular:dike',
	'trace', 'trace:contact', 'notes', 'sed');
$a = $kindKeys; $b = $want; sort($a); sort($b);
check('the kinds listed are the ones some spot holds, no others', $a === $b, $kindKeys);
check('in the order of the list: planar, linear, tabular, trace, other data; "Any ..." first in its group',
	$kindKeys === array('planar', 'planar:bedding', 'planar:fault', 'planar:option_13', 'linear', 'linear:fold_hinge', 'linear:slickenlines', 'tabular', 'tabular:dike', 'trace', 'trace:contact', 'notes', 'sed'), $kindKeys);
check('a feature type is named as the app names it (option_13 is "joint")', $kindLabel['planar:option_13'] === 'joint' && $kindLabel['planar:bedding'] === 'bedding', $kindLabel);
check('"Any planar orientation", "Any trace", and the groups', $kindLabel['planar'] === 'Any planar orientation' && $kindLabel['trace'] === 'Any trace' && $kindLabel['tabular'] === 'Any tabular zone orientation'
	&& $kindGroup['linear:fold_hinge'] === 'Linear orientation' && $kindGroup['sed'] === 'Other data' && $kindLabel['sed'] === 'Sedimentology' && $kindLabel['notes'] === 'Notes', $f['kinds']);
check('spot 1: a bedding measurement', $kindsOf(1) === array('planar', 'planar:bedding'), $kindsOf(1));
check('spot 2: the lineation kept under the fault plane counts, and the notes', $kindsOf(2) === array('linear', 'linear:slickenlines', 'notes', 'planar', 'planar:fault'), $kindsOf(2));
check('spot 3: a measurement without a feature type still counts as planar', $kindsOf(3) === array('planar', 'planar:option_13'), $kindsOf(3));
check('spot 4: linear only', $kindsOf(4) === array('linear', 'linear:fold_hinge'), $kindsOf(4));
check('spot 5: a trace and its type', $kindsOf(5) === array('trace', 'trace:contact'), $kindsOf(5));
check('spot 7: tabular', $kindsOf(7) === array('tabular', 'tabular:dike'), $kindsOf(7));
check('spot 9: sedimentology', $kindsOf(9) === array('sed'), $kindsOf(9));
check('spot 10: a trace that is switched off does not count', $kindsOf(10) === array(), $kindsOf(10));
check('spot 12: measurements in the older property count', $kindsOf(12) === array('planar', 'planar:bedding'), $kindsOf(12));
check('spots with nothing to tell are left out (6, 8, 10, 11)', !isset($f['spots'][(string)$S[6]]) && !isset($f['spots'][(string)$S[8]]) && !isset($f['spots'][(string)$S[10]]) && !isset($f['spots'][(string)$S[11]]), array_keys($f['spots']));

$wantTags = array("tag:$T_UNIT", "tag:$T_CONCEPT", "tag:$T_FEATURE", 'spotunit:Tgs');
$a = $tagKeys; $b = $wantTags; sort($a); sort($b);
check('the tags listed: those that name a spot of the project (not the empty one, not the one naming a spot elsewhere)', $a === $b, $tagKeys);
check('rock units first, then tags, then rock units kept on the spot', $tagKeys === array("tag:$T_UNIT", "tag:$T_FEATURE", "tag:$T_CONCEPT", 'spotunit:Tgs'), $tagKeys);
check('their names and groups', $tagLabel["tag:$T_UNIT"] === 'Kd' && $tagGroup["tag:$T_UNIT"] === 'Rock units' && $tagLabel["tag:$T_CONCEPT"] === "Fault <zone> & 'more'" && $tagGroup["tag:$T_CONCEPT"] === 'Tags'
	&& $tagLabel['spotunit:Tgs'] === 'Tgs' && $tagGroup['spotunit:Tgs'] === 'Rock units kept on the spot (older data)', $f['tags']);
check('spot 2 carries the rock unit and the tag', $tagsOf(2) === array("tag:$T_UNIT", "tag:$T_CONCEPT"), $tagsOf(2));
check('spot 4 carries the tag that names one of its measurements', $tagsOf(4) === array("tag:$T_FEATURE"), $tagsOf(4));
check('spot 9 (no measurement) carries the rock unit', $tagsOf(9) === array("tag:$T_UNIT"), $tagsOf(9));
check('spot 12 carries the rock unit kept on it', $tagsOf(12) === array('spotunit:Tgs'), $tagsOf(12));
check('a spot in two datasets is told once', count(array_unique(array_keys($f['spots']))) === count($f['spots']) && count($f['spots']) === 8, array_keys($f['spots']));
$after = json_encode($neodb->get_results("match (n) where n.userpkey = $OWNER return count(n) as n, sum(coalesce(n.modified_timestamp, 0)) as t")[0]->values());
check('reading changes nothing', $before === $after, $after);

section('whose project');

$g = $fo->filterFacts($OTHER, $P);
check('another account learns nothing of this project', $g === array('kinds' => array(), 'tags' => array(), 'spots' => array()), $g);
$g = $fo->filterFacts($OWNER, $XP);
check('... and the owner nothing of theirs', $g === array('kinds' => array(), 'tags' => array(), 'spots' => array()), $g);
$g = $fo->filterFacts($OTHER, $XP);
check('their own project tells its own', count($g['spots']) === 1 && $g['kinds'][1][0] === 'planar:vein' && $g['tags'][0][2] === 'Theirs only', $g);
$g = $fo->filterFacts($OWNER, '12; match (n) detach delete n');
check('a bad id tells nothing', $g === array('kinds' => array(), 'tags' => array(), 'spots' => array()), $g);
check('... and removed nothing', (int)$neodb->get_var("match (n) where n.userpkey = $OWNER return count(n)") > 12);

if (!in_array('--no-web', $argv, true)) {
// ---------------------------------------------------------------------------
section('the page');

list($code, $body) = web("/field_organize?p=$P&spots=1", $sidO);
$data = json_decode($body, true);
$rows = array();
foreach ($data['datasets'] ?? array() as $d) foreach ($d['spots'] as $r) $rows[(string)$r[0]] = $r;
check('the spot list as JSON: 2 datasets, 12 spots, the two lists the filters read', $code === 200 && count($data['datasets']) === 2 && count($rows) === 12 && $data['kinds'] === $f['kinds'] && $data['tags'] === $f['tags'], substr($body, 0, 300));
$ok = true;
foreach ($rows as $id => $r) {
	$w = $f['spots'][$id] ?? array('kinds' => array(), 'tags' => array());
	if (count($r) !== 8 || $r[6] !== $w['kinds'] || $r[7] !== $w['tags']) $ok = false;
}
check('every spot row ends with its kinds and its tags, as places in those lists', $ok, $rows[(string)$S[2]]);
check('a spot with nothing has two empty lists (not left out)', $rows[(string)$S[11]][6] === array() && $rows[(string)$S[11]][7] === array() && $rows[(string)$S[11]][1] === '(unnamed spot)' && $rows[(string)$S[11]][3] === '', $rows[(string)$S[11]]);
check('the row still starts as before: id, name, shape, day, photos, samples', $rows[(string)$S[4]][1] === 'JS-004' && $rows[(string)$S[4]][2] === 'Point' && $rows[(string)$S[4]][3] === '2019-06-02' && $rows[(string)$S[4]][4] === 1
	&& $rows[(string)$S[8]][5] === 1 && $rows[(string)$S[5]][2] === 'LineString', array($rows[(string)$S[4]], $rows[(string)$S[8]]));
check('the tag name travels as it is (the page writes it as text, never as HTML)', $data['tags'][2][2] === "Fault <zone> & 'more'", $data['tags']);
list($code, $body) = web("/field_organize?p=$P&spots=1", $sidX);
$dx = json_decode($body, true);
check('another account gets no spots, kinds or tags', empty($dx['datasets']) && empty($dx['kinds']) && empty($dx['tags']), substr($body, 0, 200));
list($code, $body) = web("/field_organize?p=$P&spots=1", null);
check('signed out: no list', $code !== 200 || strpos($body, 'JS-001') === false, $code);

list($code, $body) = web("/field_organize?p=$P&go=1", $sidO);
$ids = array('fo-filters', 'fo-f-name', 'fo-f-from', 'fo-f-to', 'fo-f-tag', 'fo-f-data', 'fo-f-geom', 'fo-f-photos', 'fo-f-samples', 'fo-f-chosen', 'fo-f-count', 'fo-f-check', 'fo-f-uncheck', 'fo-f-clear', 'fo-move-hidden');
$missing = array_values(array_filter($ids, function ($id) use ($body) { return strpos($body, 'id="' . $id . '"') === false; }));
check('the page has the filter bar and every control of it', $code === 200 && !$missing && !noisy($body), $missing);
check('the bar stays out of sight until the spots are read, and no name of a tag is written into the page', strpos($body, 'id="fo-filters" style="display:none"') !== false && strpos($body, 'Fault <zone>') === false);
check('the move form is as before', strpos($body, 'id="fo-move-form"') !== false && strpos($body, 'id="fo-move-spots"') !== false && strpos($body, 'id="fo-move-go"') !== false);
}

// ---------------------------------------------------------------------------
cleanup();
$left = (int)$neodb->get_var("match (n) where n.userpkey in [$OWNER, $OTHER] return count(n)");
check('nothing of the suite is left', $left === 0, $left);

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
