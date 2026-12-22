<?php
/**
 * File: tests/fieldsync/repro_sync_requests.php
 * Description: What the server does today in the cases of the app developers' sync requests
 *              (docs/AppDevelopersRequests, 2026-12-21), and with recorded deletes after a
 *              version restore. It asserts nothing: it prints what happened, so the same run
 *              before and after a change shows the difference. Uploads go over HTTP as an app
 *              sends them. Everything it makes is removed at the end.
 *
 *              Needs the accounts of tests/collaboration/setup_test_data.php.
 *
 *   docker exec strabo-php php /srv/app/www/tests/fieldsync/repro_sync_requests.php
 */

chdir(__DIR__ . '/../../');
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'includes/UUID.php';
require_once 'includes/geophp/geoPHP.inc';
require_once 'db/strabospotclass.php';

$user = 'owner@test.strabospot.org';
$pass = 'testpass123';
$U = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1", array($user));
if (!$U) die("No test account. Run tests/collaboration/setup_test_data.php first.\n");

$strabo = new StraboSpot($neodb, $U, $db);
$strabo->setuuid(new UUID());

$base = (int)(microtime(true) * 1000) * 10;   // 14 digits, as the apps make ids
$P = $base + 1; $D1 = $base + 2; $D2 = $base + 3; $S1 = $base + 4; $S2 = $base + 5; $T1 = $base + 6; $T2 = $base + 7;
$M = 'memo-' . $base; $TPL = 'tpl-' . $base;
$t0 = (int)(microtime(true) * 1000) - 3600000;   // an hour ago

function say($label, $value) { echo '  ' . str_pad($label, 62) . ' ' . (is_bool($value) ? ($value ? 'YES' : 'no') : $value) . "\n"; }

function call($method, $path, $body = null) {
	global $user, $pass;
	$ch = curl_init('http://localhost/db/' . $path);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
		CURLOPT_USERPWD => "$user:$pass", CURLOPT_HTTPHEADER => array('Content-Type: application/json')));
	if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
	$out = curl_exec($ch);
	return array('code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'json' => json_decode($out), 'raw' => $out);
}

function spot($id, $name, $ts) {
	return array('type' => 'Feature', 'geometry' => array('type' => 'Point', 'coordinates' => array(-110.5, 40.5)),
		'properties' => array('id' => $id, 'name' => $name, 'date' => '2026-12-22T10:00:00.000Z', 'time' => '2026-12-22T10:00:00.000Z', 'modified_timestamp' => $ts));
}
function project($ts, $pref = 'first') {
	global $P, $T1, $T2, $S1, $S2, $M, $TPL, $U;
	return array('id' => $P, 'modified_timestamp' => $ts, 'date' => '2026-12-22T10:00:00.000Z',
		'description' => array('project_name' => 'Sync requests test'),
		'preferences' => array('spot_prefix' => $pref),
		'tags' => array(
			array('id' => $T1, 'name' => 'Unit one', 'type' => 'geologic_unit', 'spots' => array($S1, $S2)),
			array('id' => $T2, 'name' => 'Unit two', 'type' => 'geologic_unit', 'spots' => array($S1, $S2))),
		'reports' => array(array('id' => $M, 'subject' => 'Memo', 'straboUserId' => $U, 'modified_timestamp' => $ts)),
		'templates' => array('measurementTemplates' => array(array('id' => $TPL, 'name' => 'Template'))));
}
function dataset($id, $name, $ts) { return array('id' => $id, 'name' => $name, 'date' => '2026-12-22T10:00:00.000Z', 'modified_timestamp' => $ts); }

function stored() {
	$r = call('GET', 'project/' . $GLOBALS['P']); return $r['json'];
}
function ids($list) { $o = array(); foreach (($list ?: array()) as $x) $o[] = (string)$x->id; return $o; }
function where($spot) {
	global $neodb, $U, $D1, $D2;
	$o = array();
	foreach (($neodb->get_results("MATCH (d:Dataset)-[:HAS_SPOT]->(s:Spot {id:$spot, userpkey:$U}) RETURN d.id AS id ORDER BY id") ?: array()) as $r) $o[] = $r->value('id') == $D1 ? 'D1' : ($r->value('id') == $D2 ? 'D2' : $r->value('id'));
	return $o ? implode('+', $o) : 'gone';
}
function spotName($spot) { global $neodb, $U; return (string)$neodb->get_var("MATCH (s:Spot {id:$spot, userpkey:$U}) RETURN s.name"); }
function show($p) {
	global $T1, $T2, $S2, $M, $TPL;
	$unit2 = null; foreach (($p->tags ?? array()) as $t) if ((string)$t->id === (string)$T2) $unit2 = $t;
	say('unit one is there', in_array((string)$T1, ids($p->tags ?? null)));
	say('spot 2 is in unit two', $unit2 && in_array($S2, $unit2->spots ?? array()));
	say('memo is there', in_array($M, ids($p->reports ?? null)));
	say('template is there', in_array($TPL, ids($p->templates->measurementTemplates ?? null)));
	say('spot 2 is in', where($S2));
}
function cleanup() {
	global $strabo, $db, $neodb, $U, $P, $D1, $D2, $S1, $S2;
	$strabo->deleteProject($P);
	foreach (array($S1, $S2) as $s) $neodb->query("MATCH (s:Spot {id:$s, userpkey:$U}) DETACH DELETE s");
	foreach (array($D1, $D2) as $d) $neodb->query("MATCH (d:Dataset {id:$d, userpkey:$U}) DETACH DELETE d");
	foreach (($db->get_results_prepared("SELECT uuid FROM versions WHERE projectid=$1 AND userpkey=$2", array((string)$P, $U)) ?: array()) as $r) @unlink('/srv/app/www/versions/' . $r->uuid);
	foreach (array('versions', 'verlog') as $t) $db->prepare_query("DELETE FROM $t WHERE projectid=$1 AND userpkey=$2", array((string)$P, $U));
	$db->prepare_query("DELETE FROM field_deletions WHERE strabo_project_id=$1 AND project_owner_user_pkey=$2", array((string)$P, $U));
}
function seed() {
	global $P, $D1, $D2, $S1, $S2, $t0;
	call('POST', 'project', project($t0));
	foreach (array(array($D1, 'Day 1'), array($D2, 'Day 2')) as $d) {
		call('POST', 'dataset', dataset($d[0], $d[1], $t0));
		call('POST', "projectDatasets/$P", array('id' => $d[0]));
	}
	return call('POST', "datasetspots/$D1", array('type' => 'FeatureCollection', 'features' => array(spot($S1, 'One', $t0), spot($S2, 'Two', $t0))))['code'];
}

try {
	echo "\nA. Restore a version after recorded deletes\n";
	say('seeded (HTTP code of the spots)', seed());
	$version = $strabo->createVersion($P);
	$del = $t0 + 600000;
	$r = call('POST', "projectDeletions/$P", array('deletions' => array(
		array('type' => 'tag', 'id' => $T1, 'deleted_at' => $del), array('type' => 'tag_spot', 'id' => "$T2/$S2", 'deleted_at' => $del),
		array('type' => 'report', 'id' => $M, 'deleted_at' => $del), array('type' => 'template', 'id' => $TPL, 'deleted_at' => $del),
		array('type' => 'spot', 'id' => $S2, 'deleted_at' => $del))));
	call('POST', "datasetspots/$D1", array('type' => 'FeatureCollection', 'features' => array(spot($S1, 'One', $t0))));
	echo " after the deletes (nothing should be there):\n"; show(stored());
	$strabo->switchVersion($version);
	echo " after the restore (everything should be back):\n"; $p = stored(); show($p);
	say('project timestamp is the version\'s old one', (string)$p->modified_timestamp === (string)$t0);
	call('POST', "datasetspots/$D1", array('type' => 'FeatureCollection', 'features' => array(spot($S1, 'One', $t0), spot($S2, 'Two', $t0))));
	echo " a device downloads the restored project and uploads it again:\n"; say('spot 2 is in', where($S2));
	$r = call('POST', 'dataset', dataset($D1, 'Day 1 from a device that never saw the restore', $t0 + 1200000));
	say('older device copy of the dataset replaces the restored one', !empty($r['json']->modified_on_server));
	cleanup();

	echo "\nB. Test 12: an older copy of a spot\n";
	seed();
	foreach (array('projectdatasetsspots', 'datasetsinglespot') as $ep) {
		$body = $ep === 'datasetsinglespot' ? spot($S1, 'Older copy', $t0 - 5000)
			: array('project' => project($t0) + array('datasets' => array(dataset($D1, 'Day 1', $t0) + array('spots' => array('type' => 'FeatureCollection', 'features' => array(spot($S1, 'Older copy', $t0 - 5000)))))));
		$r = call('POST', $ep . ($ep === 'datasetsinglespot' ? "/$D1" : ''), $body);
		say("$ep: HTTP code", $r['code']); say('  server keeps', spotName($S1)); say('  reply shows the refused copy as saved', strpos($r['raw'], 'Older copy') !== false);
	}

	echo "\nC. Test 7: an older project, and expected_modified_timestamp\n";
	call('POST', "project/$P", project($t0 + 9000, 'web'));
	call('POST', "project/$P", project($t0 + 5000, 'older phone') + array('expected_modified_timestamp' => $t0));
	$p = stored();
	say('preference kept', $p->preferences->spot_prefix); say('timestamp went backwards', $p->modified_timestamp < $t0 + 9000);
	say('server stores and gives back the expected field', isset($p->expected_modified_timestamp));
	cleanup();

	echo "\nD. Test 15: an older copy of a deleted dataset\n";
	seed();
	$r = call('POST', "projectDeletions/$P", array('deletions' => array(array('type' => 'dataset', 'id' => $D1, 'deleted_at' => $t0 + 1000))));
	say('recording a dataset delete: HTTP code', $r['code']);
	call('DELETE', "dataset/$D1");
	$r = call('POST', 'dataset', dataset($D1, 'Day 1', $t0));
	say('older copy recreates it', !empty($r['json']->modified_on_server));
	$neodb->query("MATCH (d:Dataset {id:$D1, userpkey:$U}) DETACH DELETE d"); cleanup();

	echo "\nE. Test 32: an older copy of a recorded spot delete\n";
	foreach (array('projectdatasetsspots', 'datasetsinglespot') as $ep) {
		seed();
		call('POST', "projectDeletions/$P", array('deletions' => array(array('type' => 'spot', 'id' => $S2, 'deleted_at' => $del))));
		call('POST', "datasetspots/$D1", array('type' => 'FeatureCollection', 'features' => array(spot($S1, 'One', $t0))));
		$body = $ep === 'datasetsinglespot' ? spot($S2, 'Two', $t0)
			: array('project' => project($t0) + array('datasets' => array(dataset($D1, 'Day 1', $t0) + array('spots' => array('type' => 'FeatureCollection', 'features' => array(spot($S2, 'Two', $t0)))))));
		call('POST', $ep . ($ep === 'datasetsinglespot' ? "/$D1" : ''), $body);
		say("$ep: deleted spot is in", where($S2));
		cleanup();
	}

	echo "\nF. Test 20: a spot sent under another dataset\n";
	foreach (array('projectdatasetsspots', 'datasetsinglespot') as $ep) {
		seed();
		$body = $ep === 'datasetsinglespot' ? spot($S1, 'Edited', $t0 + 2000)
			: array('project' => project($t0) + array('datasets' => array(dataset($D2, 'Day 2', $t0) + array('spots' => array('type' => 'FeatureCollection', 'features' => array(spot($S1, 'Edited', $t0 + 2000)))))));
		call('POST', $ep . ($ep === 'datasetsinglespot' ? "/$D2" : ''), $body);
		say("$ep: spot is in", where($S1)); 
		cleanup();
	}
} finally {
	cleanup();
}
echo "\n";
