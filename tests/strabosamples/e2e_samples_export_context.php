<?php
/**
 * File: tests/strabosamples/e2e_samples_export_context.php
 * Description: My Samples export, three requests of Ellen Nelson (2026-12-07), over real HTTP.
 *              The export (whole and "Export selected", CSV and XLSX) carries read-only columns
 *              after modified_at:
 *
 *                sample_url       the sample's page (/samples/{owner}/{id})
 *                field_project    } where the sample sits in StraboField, read live from the
 *                field_dataset    } graph; a sample on several spots lists each value once,
 *                                 } joined by "; " (no spot id: Jason 2026-12-07)
 *                field_spot_name  }
 *                field_tags       the project tags on the spot, by the Sample Overview's rule
 *                                 (the tag lists the spot, or one of the spot's features)
 *                micro_project    } the StraboMicro / StraboExperimental projects the sample is
 *                experimental_project } used in (Jason 2026-12-07); a private project's name only
 *                                 when the project is the exporter's own
 *
 *              The template has none of them, and an upload of the exported file ignores them
 *              (they never become custom fields).
 *
 *              Fixtures: users 94890-94891, samples "ectx-*", graph ids 977989000000001-099.
 *              Everything is removed at the end.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/strabosamples/e2e_samples_export_context.php
 *
 * @package    StraboSpot Tests
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'samplesdb/services/SampleTabularService.php';

$OWNER = 94890; $FRIEND = 94891;
$U = array($OWNER, $FRIEND);
$NEO_MIN = 977989000000001; $NEO_MAX = 977989000000099;
$P1 = 977989000000001; $D1 = 977989000000002; $D2 = 977989000000003;
$S1 = 977989000000011; $S2 = 977989000000012; $S3 = 977989000000013; $SNEST = 977989000000014; $SPARENT = 977989000000015; $SALONE = 977989000000016; $SGONE = 977989000000019;
$P2 = 977989000000021; $D3 = 977989000000022; $S4 = 977989000000023;
$FEAT = 977989000000031;
$sessionFiles = array(); $tmpFiles = array();
$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 600) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }

function cleanup() {
	global $db, $neodb, $U, $sessionFiles, $tmpFiles, $NEO_MIN, $NEO_MAX;
	$in = implode(',', array_map('intval', $U));
	$neodb->query("MATCH (s:Spot) WHERE s.id >= $NEO_MIN AND s.id <= $NEO_MAX DETACH DELETE s");
	$neodb->query("MATCH (d:Dataset) WHERE d.id >= $NEO_MIN AND d.id <= $NEO_MAX DETACH DELETE d");
	$neodb->query("MATCH (p:Project) WHERE p.id >= $NEO_MIN AND p.id <= $NEO_MAX DETACH DELETE p");
	$neodb->query("MATCH (u:User) WHERE u.userpkey IN [$in] DETACH DELETE u");
	foreach (array('sample_changelog', 'sample_subsystem_links') as $t) {
		if ($db->get_var("select to_regclass('strabosamples.$t')")) $db->query("DELETE FROM strabosamples.$t WHERE sample_userpkey IN ($in)");
	}
	$db->query("DELETE FROM strabosamples.samples WHERE userpkey IN ($in)");
	$db->query("DELETE FROM straboexp.experiment WHERE userpkey IN ($in)");
	$db->query("DELETE FROM straboexp.project WHERE userpkey IN ($in)");
	$db->query("DELETE FROM micro_projectmetadata WHERE strabo_id LIKE 'ectx-%'");
	$db->query("DELETE FROM users WHERE pkey IN ($in)");
	foreach (array_merge($sessionFiles, $tmpFiles) as $f) @unlink($f);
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
function http($url, $sid = null, $form = null, $host = null) {
	$ch = curl_init('http://localhost' . $url);
	$h = array();
	if ($sid !== null) $h[] = 'Cookie: PHPSESSID=' . $sid;
	if ($host !== null) $h[] = 'Host: ' . $host;
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false);
	if ($form !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($form); }
	$o[CURLOPT_HTTPHEADER] = $h;
	curl_setopt_array($ch, $o);
	$body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
	return array($code, $body);
}
/** CSV text -> {headers, rows keyed by strabo_internal_id}. */
function readCsv($csv) {
	$csv = preg_replace('/^\xEF\xBB\xBF/', '', (string)$csv);
	$fh = fopen('php://temp', 'r+'); fwrite($fh, $csv); rewind($fh);
	$headers = fgetcsv($fh); $rows = array();
	while (($line = fgetcsv($fh)) !== false) {
		if (!is_array($headers) || count($line) !== count($headers)) continue;
		$r = array_combine($headers, $line);
		$rows[$r['strabo_internal_id']] = $r;
	}
	fclose($fh);
	return array('headers' => is_array($headers) ? $headers : array(), 'rows' => $rows);
}
function mkSample($id, $owner, $name, $custom = null) {
	global $db;
	$db->prepare_query("INSERT INTO strabosamples.samples (id, userpkey, name, description, custom_data, created_by, modified_by) VALUES ($1, $2, $3, 'Export context fixture', $4::jsonb, $2, $2)",
		array($id, $owner, $name, $custom === null ? null : json_encode($custom)));
}
function mkLink($id, $owner, $spot, $spotOwner) {
	global $db;
	$db->prepare_query("INSERT INTO strabosamples.sample_subsystem_links (sample_id, sample_userpkey, subsystem, reference_id, reference_userpkey, reference_metadata)
		VALUES ($1, $2, 'field', $3, $4, '{}'::jsonb)", array($id, $owner, (string)$spot, $spotOwner));
}

cleanup();
foreach (array($OWNER => 'Owner', $FRIEND => 'Friend') as $u => $n) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Context', $2, $3, 'x', 'x', TRUE, FALSE)",
		array($u, $n, "ectx$u@test.strabospot.org"));
}

try {

// ---- Fixture ----
// The owner's project: two datasets, three spots. "Big Rock" lists spot 1; "Fold hinge" is on a
// feature of spot 2; "Float" lists spots 1 and 2; "Elsewhere" lists a spot no sample is on; one
// tag has no name. Spot 3 has a number for a name.
$tags1 = array(
	array('id' => 1, 'name' => 'Big Rock', 'type' => 'concept', 'spots' => array($S1)),
	array('id' => 2, 'name' => 'Fold hinge', 'type' => 'other', 'features' => array((string)$S2 => array($FEAT))),
	array('id' => 3, 'name' => 'Float', 'type' => 'other', 'spots' => array($S1, $S2)),
	array('id' => 4, 'name' => 'Elsewhere', 'type' => 'other', 'spots' => array(977989000000098)),
	array('id' => 5, 'type' => 'other', 'spots' => array($S3)),
	array('id' => 6, 'name' => 'On the sample spot', 'type' => 'other', 'spots' => array($SNEST)),
);
$tags2 = array(array('id' => 9, 'name' => 'Friend; tag, "quoted"', 'type' => 'other', 'spots' => array($S4)));
$q = function ($s) { return str_replace(array('\\', "'"), array('\\\\', "\\'"), $s); };
$neodb->query("CREATE (u:User {userpkey: $OWNER})");
$neodb->query("CREATE (u:User {userpkey: $FRIEND})");
$neodb->query("MATCH (u:User {userpkey: $OWNER})
	CREATE (p:Project {id: $P1, userpkey: $OWNER, desc_project_name: 'Sage Hen Mapping', json_tags: '" . $q(json_encode($tags1)) . "'})
	CREATE (d1:Dataset {id: $D1, userpkey: $OWNER, name: 'Week one'})
	CREATE (d2:Dataset {id: $D2, userpkey: $OWNER, name: 'Week two'})
	CREATE (s1:Spot {id: $S1, userpkey: $OWNER, name: 'Outcrop 7'})
	CREATE (s2:Spot {id: $S2, userpkey: $OWNER, name: 'Creek bend'})
	CREATE (s3:Spot {id: $S3, userpkey: $OWNER, name: 42})
	CREATE (u)-[:HAS_PROJECT]->(p) CREATE (p)-[:HAS_DATASET]->(d1) CREATE (p)-[:HAS_DATASET]->(d2)
	CREATE (d1)-[:HAS_SPOT]->(s1) CREATE (d2)-[:HAS_SPOT]->(s2) CREATE (d1)-[:HAS_SPOT]->(s3)");
// StraboField makes a sample its own spot, named after the sample; the spot it was collected at
// keeps a stub of it (Ellen Nelson 2026-12-07: the export named the sample, not the site).
// "Site01-01" sits under "Site01" (in the other dataset); "Loose-1" is a sample spot under no spot.
$neodb->query("MATCH (d1:Dataset {id: $D1}), (d2:Dataset {id: $D2})
	CREATE (n:Spot {id: $SNEST, userpkey: $OWNER, name: 'Site01-01', isSample: 1, json_samples: '[{\"id\":$SNEST,\"sample_id_name\":\"Site01-01\"}]'})
	CREATE (par:Spot {id: $SPARENT, userpkey: $OWNER, name: 'Site01', json_samples: '[{\"id\":$SNEST}]'})
	CREATE (a:Spot {id: $SALONE, userpkey: $OWNER, name: 'Loose-1', isSample: 1, json_samples: '[{\"id\":$SALONE,\"sample_id_name\":\"Loose-1\"}]'})
	CREATE (d1)-[:HAS_SPOT]->(n) CREATE (d2)-[:HAS_SPOT]->(par) CREATE (d1)-[:HAS_SPOT]->(a)");
// The friend's project holds a spot that one of the owner's samples sits on (a shared project).
$neodb->query("MATCH (u:User {userpkey: $FRIEND})
	CREATE (p:Project {id: $P2, userpkey: $FRIEND, desc_project_name: 'Friend Project', json_tags: '" . $q(json_encode($tags2)) . "'})
	CREATE (d:Dataset {id: $D3, userpkey: $FRIEND, name: 'Shared set'})
	CREATE (s:Spot {id: $S4, userpkey: $FRIEND, name: 'Their spot'})
	CREATE (u)-[:HAS_PROJECT]->(p) CREATE (p)-[:HAS_DATASET]->(d) CREATE (d)-[:HAS_SPOT]->(s)");

mkSample('ectx-one', $OWNER, 'A-1', array('lab_code' => 'L-17'));   // one spot
mkSample('ectx-two', $OWNER, 'A-2');        // two spots, two datasets
mkSample('ectx-num', $OWNER, 'A-3');        // spot with a number for a name, a tag without a name
mkSample('ectx-shared', $OWNER, 'A-4');     // on a spot in the friend's project
mkSample('ectx-gone', $OWNER, 'A-5');       // its spot is no longer in the graph
mkSample('ectx plain/1', $OWNER, 'A-6');    // no Field link; an id that needs encoding
mkSample('ectx-theirs', $FRIEND, 'B-1');    // the friend's own sample on spot 4
mkSample('ectx-nested', $OWNER, 'Site01-01');  // its own sample spot, under the spot "Site01"
mkSample('ectx-alone', $OWNER, 'Loose-1');     // its own sample spot, under no spot
mkLink('ectx-nested', $OWNER, $SNEST, $OWNER);
mkLink('ectx-alone', $OWNER, $SALONE, $OWNER);
mkLink('ectx-one', $OWNER, $S1, $OWNER);
mkLink('ectx-two', $OWNER, $S1, $OWNER);
mkLink('ectx-two', $OWNER, $S2, $OWNER);
mkLink('ectx-num', $OWNER, $S3, $OWNER);
mkLink('ectx-shared', $OWNER, $S4, $FRIEND);
mkLink('ectx-gone', $OWNER, $SGONE, $OWNER);
mkLink('ectx-theirs', $FRIEND, $S4, $FRIEND);

// StraboMicro and StraboExperimental projects. A private project's name goes into the export only
// when the project is the exporter's own; a public one always.
$other = function ($id, $owner, $subsystem, $refId, $refOwner, $meta) use ($db) {
	$db->prepare_query("INSERT INTO strabosamples.sample_subsystem_links (sample_id, sample_userpkey, subsystem, reference_id, reference_userpkey, reference_metadata)
		VALUES ($1, $2, $3, $4, $5, $6::jsonb)", array($id, $owner, $subsystem, (string)$refId, $refOwner, json_encode($meta)));
};
$micro = function ($sid, $owner, $name, $public) use ($db) {
	$db->prepare_query("INSERT INTO micro_projectmetadata (strabo_id, userpkey, name, ispublic) VALUES ($1, $2, $3, $4)", array($sid, $owner, $name, $public ? 't' : 'f'));
};
$exp = function ($uuid, $owner, $name, $public) use ($db) {
	$db->prepare_query("INSERT INTO straboexp.project (userpkey, uuid, name, ispublic) VALUES ($1, $2, $3, $4)", array($owner, $uuid, $name, $public ? 't' : 'f'));
	$pk = (int)$db->get_var_prepared("SELECT pkey FROM straboexp.project WHERE uuid = $1 AND userpkey = $2", array($uuid, $owner));
	$db->prepare_query("INSERT INTO straboexp.experiment (project_pkey, userpkey, uuid, id) VALUES ($1, $2, $3, 'RUN')", array($pk, $owner, $uuid . '-run'));
	return (int)$db->get_var_prepared("SELECT pkey FROM straboexp.experiment WHERE uuid = $1 AND userpkey = $2", array($uuid . '-run', $owner));
};
$micro('ectx-m-own', $OWNER, 'Own Thin Sections', false);
$micro('ectx-m-own2', $OWNER, 'Second Thin Sections', false);
$micro('ectx-m-own', $FRIEND, 'Somebody elses copy', true);       // the same project file uploaded by another account
$micro('ectx-m-theirs', $FRIEND, 'Friend Private Sections', false);
$micro('ectx-m-pub', $FRIEND, 'Friend Public Sections', true);
$xOwn = $exp('ectx-x-own', $OWNER, 'Own Creep Runs', false);
$xTheirs = $exp('ectx-x-theirs', $FRIEND, 'Friend Private Runs', false);
$xPub = $exp('ectx-x-pub', $FRIEND, 'Friend Public Runs', true);
$other('ectx-one', $OWNER, 'micro', 1, $OWNER, array('project_strabo_id' => 'ectx-m-own'));           // Field + Micro + Experimental
$other('ectx-one', $OWNER, 'experimental', $xOwn, $OWNER, array('experiment_uuid' => 'ectx-x-own-run'));
$other('ectx plain/1', $OWNER, 'micro', 1, $OWNER, array('project_strabo_id' => 'ectx-m-own'));       // two own Micro projects
$other('ectx plain/1', $OWNER, 'micro', 2, $OWNER, array('project_strabo_id' => 'ectx-m-own2'));
$other('ectx-gone', $OWNER, 'micro', 3, $FRIEND, array('project_strabo_id' => 'ectx-m-theirs'));      // in the friend's private projects
$other('ectx-gone', $OWNER, 'experimental', $xTheirs, $FRIEND, array('experiment_uuid' => 'ectx-x-theirs-run'));
$other('ectx-num', $OWNER, 'micro', 4, $FRIEND, array('project_strabo_id' => 'ectx-m-pub'));          // in the friend's public projects
$other('ectx-num', $OWNER, 'experimental', $xPub, $FRIEND, array('experiment_uuid' => 'ectx-x-pub-run'));

$sOwner = forgeSession($OWNER); $sFriend = forgeSession($FRIEND);
$CTX = array('sample_url', 'field_project', 'field_dataset', 'field_spot_name', 'field_tags', 'micro_project', 'experimental_project');

section('1. the CSV export');
list($code, $csv) = http('/samples_tabular_download.php?what=export&format=csv', $sOwner);
$x = readCsv($csv);
check('the export arrives with the owner\'s eight samples', $code === 200 && count($x['rows']) === 8, array($code, array_keys($x['rows'])));
$h = $x['headers'];
$at = array_search('modified_at', $h);
check('the seven context columns follow modified_at, in order, before the custom columns',
	$at !== false && array_slice($h, $at + 1, 7) === $CTX && array_slice($h, $at + 8) === array('lab_code'), $h);
check('no spot id column', !in_array('field_spot_id', $h, true) && strpos($csv, (string)$S1) === false);
check('the editable columns come first', array_slice($h, 0, 10) === array('strabo_internal_id', 'sample_id', 'igsn', 'material_type', 'sampling_purpose', 'description', 'notes', 'latitude', 'longitude', 'external_links'), $h);
$r = isset($x['rows']['ectx-one']) ? $x['rows']['ectx-one'] : array_fill_keys($h, null);
check('sample_url is the sample\'s page', $r['sample_url'] === "http://localhost/samples/$OWNER/ectx-one", $r['sample_url']);
check('a sample on one spot: project, dataset and spot name',
	$r['field_project'] === 'Sage Hen Mapping' && $r['field_dataset'] === 'Week one' && $r['field_spot_name'] === 'Outcrop 7', $r);
check('its tags: the ones that list the spot, not the tag of another spot', $r['field_tags'] === 'Big Rock; Float', $r['field_tags']);
check('its custom field is still exported', $r['lab_code'] === 'L-17', $r);
$r = isset($x['rows']['ectx-two']) ? $x['rows']['ectx-two'] : array_fill_keys($h, null);
check('a sample on two spots lists both spots and both datasets, the project once',
	$r['field_project'] === 'Sage Hen Mapping' && $r['field_dataset'] === 'Week one; Week two' && $r['field_spot_name'] === 'Outcrop 7; Creek bend', $r);
check('its tags come from both spots, each once, a tag on a feature of the spot included', $r['field_tags'] === 'Big Rock; Float; Fold hinge', $r['field_tags']);
$r = isset($x['rows']['ectx-num']) ? $x['rows']['ectx-num'] : array_fill_keys($h, null);
check('a spot named with a number', $r['field_spot_name'] === '42', $r);
check('a tag without a name reads as on the sample page', $r['field_tags'] === 'Unnamed tag', $r['field_tags']);
$r = isset($x['rows']['ectx-shared']) ? $x['rows']['ectx-shared'] : array_fill_keys($h, null);
check('a sample on a spot in another account\'s project: that project\'s names',
	$r['field_project'] === 'Friend Project' && $r['field_dataset'] === 'Shared set' && $r['field_spot_name'] === 'Their spot', $r);
check('and that project\'s tag, punctuation kept', $r['field_tags'] === 'Friend; tag, "quoted"', $r['field_tags']);
$r = isset($x['rows']['ectx-gone']) ? $x['rows']['ectx-gone'] : array_fill_keys($h, null);
check('a sample whose spot is gone from the graph: the address only',
	$r['sample_url'] === "http://localhost/samples/$OWNER/ectx-gone" && $r['field_project'] === '' && $r['field_dataset'] === '' && $r['field_spot_name'] === '' && $r['field_tags'] === '', $r);
$r = isset($x['rows']['ectx plain/1']) ? $x['rows']['ectx plain/1'] : array_fill_keys($h, null);
check('a sample with no Field link: the address (id encoded), the Field columns empty',
	$r['sample_url'] === "http://localhost/samples/$OWNER/ectx%20plain%2F1" && $r['field_project'] === '' && $r['field_spot_name'] === '' && $r['field_tags'] === '', $r);
$r = isset($x['rows']['ectx-nested']) ? $x['rows']['ectx-nested'] : array_fill_keys($h, null);
check('a sample that is its own spot: the spot name is the spot it sits under, not its own name', $r['field_spot_name'] === 'Site01', $r);
check('its dataset and tags stay those of the sample\'s own spot', $r['field_dataset'] === 'Week one' && $r['field_tags'] === 'On the sample spot' && $r['field_project'] === 'Sage Hen Mapping', $r);
$r = isset($x['rows']['ectx-alone']) ? $x['rows']['ectx-alone'] : array_fill_keys($h, null);
check('a sample spot under no spot keeps its own name', $r['field_spot_name'] === 'Loose-1', $r);
section('1b. StraboMicro and StraboExperimental project names');
$g = function ($id, $col) use ($x) { return $x['rows'][$id][$col] ?? null; };
check('a sample in the exporter\'s own private Micro and Experimental projects carries both names (and its Field columns)',
	$g('ectx-one', 'micro_project') === 'Own Thin Sections' && $g('ectx-one', 'experimental_project') === 'Own Creep Runs' && $g('ectx-one', 'field_project') === 'Sage Hen Mapping', $x['rows']['ectx-one'] ?? null);
check('another account\'s upload of the same Micro project file is not picked up', strpos($csv, 'Somebody elses copy') === false);
check('a sample in two Micro projects lists both', $g('ectx plain/1', 'micro_project') === 'Own Thin Sections; Second Thin Sections' && $g('ectx plain/1', 'experimental_project') === '', $x['rows']['ectx plain/1'] ?? null);
check('a sample in someone else\'s PRIVATE projects: no names', $g('ectx-gone', 'micro_project') === '' && $g('ectx-gone', 'experimental_project') === ''
	&& strpos($csv, 'Friend Private') === false, $x['rows']['ectx-gone'] ?? null);
check('a sample in someone else\'s PUBLIC projects: the names', $g('ectx-num', 'micro_project') === 'Friend Public Sections' && $g('ectx-num', 'experimental_project') === 'Friend Public Runs', $x['rows']['ectx-num'] ?? null);
check('a sample in neither: both empty', $g('ectx-two', 'micro_project') === '' && $g('ectx-two', 'experimental_project') === '');

check('the friend\'s sample is not in the owner\'s export', !isset($x['rows']['ectx-theirs']) && strpos($csv, 'B-1') === false);

list($code, $csvF) = http('/samples_tabular_download.php?what=export&format=csv', $sFriend);
$xf = readCsv($csvF);
check('the friend\'s export: their own sample with their own address', $code === 200 && array_keys($xf['rows']) === array('ectx-theirs')
	&& $xf['rows']['ectx-theirs']['sample_url'] === "http://localhost/samples/$FRIEND/ectx-theirs" && $xf['rows']['ectx-theirs']['field_spot_name'] === 'Their spot', $xf['rows']);
check('nothing of the owner\'s projects in it', strpos($csvF, 'Sage Hen') === false && strpos($csvF, 'Big Rock') === false && strpos($csvF, 'Own Thin') === false && strpos($csvF, 'Own Creep') === false);

list($code, $csvH) = http('/samples_tabular_download.php?what=export&format=csv', $sOwner, null, 'strabospot.example');
$xh = readCsv($csvH);
check('the address follows the host the export was asked from', isset($xh['rows']['ectx-one']) && $xh['rows']['ectx-one']['sample_url'] === "http://strabospot.example/samples/$OWNER/ectx-one", $xh['rows']['ectx-one']['sample_url'] ?? null);

section('2. the address opens the sample page, and the page shows the same tags');
list($code, $page) = http("/samples/$OWNER/ectx-one", $sOwner);
check('the exported address opens the Sample Overview', $code === 200 && strpos($page, 'A-1') !== false, $code);
require_once 'samplesdb/lib/field_card.php';
$names = function ($card) { return array_map(function ($t) { return $t['name']; }, is_array($card) ? $card['tags'] : array()); };
$c1 = samples_field_card($db, $neodb, $S1, $OWNER, 'ectx-two', $OWNER);
$c2 = samples_field_card($db, $neodb, $S2, $OWNER, 'ectx-two', $OWNER);
check('the Sample Overview card of spot 1 names the same tags', $names($c1) === array('Big Rock', 'Float'), $names($c1));
check('the Sample Overview card of spot 2 names the same tags (the feature tag too)', $names($c2) === array('Fold hinge', 'Float'), $names($c2));
$union = array_values(array_unique(array_merge($names($c1), $names($c2))));
sort($union);
$exported = explode('; ', $x['rows']['ectx-two']['field_tags']);
sort($exported);
check('export and cards agree for the sample on both spots', $union === $exported, array($union, $exported));

section('3. Export selected');
list($code, $csvS) = http('/samples_tabular_download.php?what=export&format=csv', $sOwner, array('ids' => json_encode(array('ectx-two', 'ectx plain/1', 'ectx-theirs'))));
$xs = readCsv($csvS);
$sel = array_keys($xs['rows']); sort($sel);
check('only the two selected own samples', $code === 200 && $sel === array('ectx plain/1', 'ectx-two'), $sel);
check('with the same context columns and values', array_slice($xs['headers'], array_search('modified_at', $xs['headers']) + 1, 7) === $CTX
	&& array_intersect_key($xs['rows']['ectx-two'] ?? array(), array_flip($CTX)) === array_intersect_key($x['rows']['ectx-two'], array_flip($CTX)), $xs['rows']['ectx-two'] ?? null);

section('4. the spreadsheet');
list($code, $xlsx) = http('/samples_tabular_download.php?what=export', $sOwner);
$xp = tempnam(sys_get_temp_dir(), 'ectx') . '.xlsx'; file_put_contents($xp, $xlsx); $tmpFiles[] = $xp; $tmpFiles[] = substr($xp, 0, -5);
check('a real xlsx file', $code === 200 && substr($xlsx, 0, 2) === 'PK', array($code, strlen($xlsx)));
require_once 'PHPExcel.php';
require_once 'PHPExcel/IOFactory.php';
$wb = PHPExcel_IOFactory::load($xp);
$sheet = $wb->getSheetByName('Data');
$grid = $sheet->toArray(null, false, false, false);
$xh2 = array_map('strval', $grid[0]);
$byId = array();
foreach (array_slice($grid, 1) as $line) { $byId[(string)$line[0]] = array_combine($xh2, array_map('strval', $line)); }
check('the same header row as the CSV', $xh2 === $h, $xh2);
$same = true;
foreach ($x['rows'] as $id => $row) { foreach ($CTX as $c) { if (!isset($byId[$id]) || $byId[$id][$c] !== $row[$c]) $same = false; } }
check('the same context values as the CSV for every sample', $same, $byId['ectx-two'] ?? null);
$locked = true;
foreach ($CTX as $c) {
	$col = PHPExcel_Cell::stringFromColumnIndex(array_search($c, $xh2));
	if ($sheet->getStyle($col . '2')->getProtection()->getLocked() !== PHPExcel_Style_Protection::PROTECTION_PROTECTED) $locked = false;
}
check('the context cells are protected like the other read-only columns', $locked);
check('a data cell stays editable', $sheet->getStyle('B2')->getProtection()->getLocked() !== PHPExcel_Style_Protection::PROTECTION_PROTECTED);
$instr = implode("\n", array_map(function ($l) { return (string)$l[0]; }, $wb->getSheetByName('Instructions')->toArray(null, false, false, false)));
check('the Instructions sheet explains the read-only columns', strpos($instr, 'sample_url') !== false && strpos($instr, 'field_tags') !== false && strpos($instr, 'micro_project') !== false && strpos($instr, 'experimental_project') !== false && strpos($instr, 'READ-ONLY EXPORT COLUMNS') < strpos($instr, 'CUSTOM COLUMNS'));
$wb->disconnectWorksheets();

section('5. the template has none of it');
list($code, $tpl) = http('/samples_tabular_download.php?what=template&format=csv', $sOwner);
$th = readCsv($tpl)['headers'];
check('the template\'s header row is the ten editable columns', $code === 200 && $th === array('strabo_internal_id', 'sample_id', 'igsn', 'material_type', 'sampling_purpose', 'description', 'notes', 'latitude', 'longitude', 'external_links'), $th);
list($code, $tplX) = http('/samples_tabular_download.php?what=template', $sOwner);
$tp = tempnam(sys_get_temp_dir(), 'ectx') . '.xlsx'; file_put_contents($tp, $tplX); $tmpFiles[] = $tp; $tmpFiles[] = substr($tp, 0, -5);
$twb = PHPExcel_IOFactory::load($tp);
$tInstr = implode("\n", array_map(function ($l) { return (string)$l[0]; }, $twb->getSheetByName('Instructions')->toArray(null, false, false, false)));
check('the template\'s Instructions do not talk about export columns', strpos($tInstr, 'READ-ONLY EXPORT COLUMNS') === false && strpos($tInstr, 'CUSTOM COLUMNS') !== false);
$twb->disconnectWorksheets();

section('6. uploading the exported file changes nothing');
$svc = new SampleTabularService($db, $neodb);
$svc->setUserpkey($OWNER);
foreach (array('xlsx' => $xp, 'csv' => null) as $kind => $path) {
	if ($path === null) { $path = tempnam(sys_get_temp_dir(), 'ectx') . '.csv'; file_put_contents($path, $csv); $tmpFiles[] = $path; $tmpFiles[] = substr($path, 0, -4); }
	$parsed = $svc->parseUpload($path, 'export.' . $kind);
	check("$kind: the file reads", !empty($parsed['ok']), $parsed['error'] ?? null);
	check("$kind: the context columns are not offered as custom fields (only lab_code is)", ($parsed['custom_headers'] ?? null) === array('lab_code'), $parsed['custom_headers'] ?? null);
	$plan = $svc->plan($parsed, array('custom_columns' => array('lab_code' => 'import')));
	check("$kind: the plan is clean and changes no sample", $plan['clean'] === true && $plan['counts']['noop'] === 8 && $plan['counts']['create'] === 0 && $plan['counts']['update'] === 0, $plan['counts']);
}
$cd = $db->get_var_prepared("SELECT custom_data::text FROM strabosamples.samples WHERE id = 'ectx-one' AND userpkey = $1", array($OWNER));
check('the sample\'s custom fields are as before', json_decode($cd, true) === array('lab_code' => 'L-17'), $cd);

section('7. signed out');
list($code, $body) = http('/samples_tabular_download.php?what=export&format=csv');
check('no export without a session', strpos((string)$body, 'ectx-') === false && strpos((string)$body, 'Sage Hen') === false, $code);

section('8. the changed code holds no em dash in its new lines');
$new = '';
$src = file_get_contents('samplesdb/services/SampleTabularService.php');
$a = strpos($src, 'public function addExportContext'); $z = strpos($src, '/** PHP string list -> PostgreSQL text[] literal');
if ($a !== false && $z > $a) $new .= substr($src, $a, $z - $a);
$new .= file_get_contents('samples_tabular_download.php') === false ? '' : implode("\n", preg_grep('/addExportContext|contextCols|scheme|host/', file('samples_tabular_download.php')));
check('none', $new !== '' && strpos($new, "\xE2\x80\x94") === false);

} catch (\Throwable $e) {
	$fail++;
	echo "\n  FAIL  the test stopped: " . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
}

cleanup();
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
