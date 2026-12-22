<?php
/**
 * File: tests/fieldsync/legacy_replay.php
 * Description: Sends what the released StraboField apps send (phone Upload, web app saves, moves,
 *              deletes, a collaborator's upload) and prints every reply and what a download gives
 *              after it, with ids and server times replaced by names. Run against two servers
 *              (old and new code on the same databases), the outputs can be compared with diff.
 *
 *   docker exec strabo-php php /srv/app/www/tests/fieldsync/legacy_replay.php <host> [db|jwtdb]
 */
chdir(__DIR__ . '/../../');
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'includes/UUID.php';
require_once 'includes/geophp/geoPHP.inc';
require_once 'db/strabospotclass.php';
$HOST = $argv[1] ?? 'localhost'; $API = $argv[2] ?? 'db';
$OWNER = 'owner@test.strabospot.org'; $EDITOR = 'editor@test.strabospot.org';
$pk = function ($e) use ($db) { return (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1", array($e)); };
$U = $pk($OWNER); $E = $pk($EDITOR);
$strabo = new StraboSpot($neodb, $U, $db); $strabo->setuuid(new UUID());
$t0 = 1790000000000;
$base = ((int)(microtime(true) * 1000) - random_int(1, 900000000)) * 10;
$names = array('P', 'D1', 'D2', 'DE', 'S1', 'S2', 'S3', 'SE', 'T1');
foreach ($names as $i => $n) $$n = $base + $i + 1;
$login = array();
if ($API === 'jwtdb') foreach (array($OWNER, $EDITOR) as $who) {
	$ch = curl_init("http://$HOST/jwtauth/login.php");
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_HTTPHEADER => array('Content-Type: application/json'), CURLOPT_POSTFIELDS => json_encode(array('email' => $who, 'password' => 'testpass123'))));
	$j = json_decode(curl_exec($ch)); $login[$who] = $j->access_token ?? $j->jwt ?? $j->token ?? '';
}
function call($method, $path, $body = null, $user = null, $show = true) {
	global $HOST, $API, $OWNER, $login, $names;
	$user = $user ?: $OWNER;
	$ch = curl_init("http://$HOST/$API/$path");
	$h = array('Content-Type: application/json');
	if ($API === 'jwtdb') $h[] = 'Authorization: Bearer ' . $login[$user]; else curl_setopt($ch, CURLOPT_USERPWD, "$user:testpass123");
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h));
	if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
	$out = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	if ($show) {
		$d = json_decode($out, true);
		$text = $d === null ? trim($out) : json_encode(sorted($d), JSON_PRETTY_PRINT);
		$text = preg_replace('/"(datecreated|uploaddate)": "?\d+"?/', '"$1": TIME', $text);
		foreach ($names as $n) $text = str_replace(array((string)$GLOBALS[$n], (string)($GLOBALS[$n] + 1000)), array($n, "$n-orientation"), $text);
		$p = $path; foreach ($names as $n) $p = str_replace((string)$GLOBALS[$n], $n, $p);
		echo "$method $p => $code\n$text\n";
	}
}
function sorted($d) {
	if (!is_array($d)) return $d;
	foreach ($d as $k => $v) $d[$k] = sorted($v);
	if (array_keys($d) !== range(0, count($d) - 1)) ksort($d);
	elseif ($d && is_array($d[0])) usort($d, function ($a, $b) { return strcmp(json_encode($a), json_encode($b)); });
	return $d;
}
function spot($id, $name, $ts, $more = array()) {
	return array('type' => 'Feature', 'geometry' => array('type' => 'Point', 'coordinates' => array(-110.5, 40.5)),
		'properties' => array('id' => $id, 'name' => $name, 'date' => '2026-12-22T10:00:00.000Z', 'modified_timestamp' => $ts,
			'orientation_data' => array(array('type' => 'planar_orientation', 'strike' => 12, 'dip' => 34, 'id' => $id + 1000))) + $more);
}
function fc($s) { return array('type' => 'FeatureCollection', 'features' => $s); }
function ds($id, $ts, $s = null) { return array('id' => $id, 'name' => 'Day', 'date' => '2026-12-22T10:00:00.000Z', 'modified_timestamp' => $ts) + ($s === null ? array() : array('spots' => fc($s))); }
function project($ts, $pref) { global $P, $T1, $S1; return array('id' => $P, 'modified_timestamp' => $ts, 'date' => '2026-12-22T10:00:00.000Z', 'description' => array('project_name' => 'Replay'),
	'preferences' => array('spot_prefix' => $pref), 'templates' => array('measurementTemplates' => array()), 'reports' => array(), 'tags' => array(array('id' => $T1, 'name' => 'Unit', 'type' => 'geologic_unit', 'spots' => array($S1)))); }
function save($ts, $datasets, $user = null) { call('POST', 'projectdatasetsspots', array('project' => project($ts, 'web') + array('datasets' => $datasets)), $user); }
function download($user = null) { foreach (array("project/{$GLOBALS['P']}", "projectDatasets/{$GLOBALS['P']}", "datasetSpots/{$GLOBALS['D1']}", "datasetSpots/{$GLOBALS['D2']}", "datasetSpots/{$GLOBALS['DE']}") as $x) call('GET', $x, null, $user); }

try {
	echo "## phone Upload\n";
	call('POST', "project/$P", project($t0, 'a'));
	foreach (array($D1, $D2) as $d) { call('POST', 'dataset', ds($d, $t0)); call('POST', "projectDatasets/$P", array('id' => $d)); }
	call('POST', "datasetspots/$D1", fc(array(spot($S1, 'One', $t0), spot($S2, 'Two', $t0, array('samples' => array(array('id' => 'x' . $S2, 'sample_id_name' => 'R1')))))));
	call('DELETE', "datasetSpots/$D2");
	download();
	echo "## phone Upload again: nothing changed, then a changed, an added and a left out spot\n";
	call('POST', 'dataset', ds($D1, $t0)); call('POST', 'dataset', ds($D1, $t0 + 10));
	call('POST', "datasetspots/$D1", fc(array(spot($S1, 'One b', $t0 + 10), spot($S3, 'Three', $t0 + 10))));
	download();
	echo "## web app: edit, new spot, dataset renamed, older spot, project save, move, delete\n";
	save($t0 + 20, array(ds($D1, $t0 + 20, array(spot($S1, 'One c', $t0 + 20)))));
	save($t0 + 30, array(ds($D2, $t0 + 30, array(spot($S2, 'Two again', $t0 + 30)))));
	save($t0 + 40, array(array('name' => 'Renamed') + ds($D1, $t0 + 40), ds($D2, $t0 + 30)));
	save($t0 + 41, array(ds($D1, $t0 + 41, array(spot($S1, 'Older', $t0 + 5)))));
	call('POST', "project/$P", project($t0 + 50, 'b'));
	call('POST', 'moveSpotToDataset', array('spot_id' => $S3, 'dataset_id' => $D2, 'modified_timestamp' => $t0 + 60));
	download();
	call('POST', 'projectdatasetdeletespot', array('project' => project($t0 + 70, 'c'), 'datasets' => array(ds($D1, $t0 + 70), ds($D2, $t0 + 70)), 'spotId' => $S3));
	download();
	echo "## one spot at a time\n";
	call('POST', "datasetsinglespot/$D1", spot($S3, 'Single', $t0 + 80)); call('POST', "datasetsinglespot/$D1", spot($S3, 'Single b', $t0 + 90));
	echo "## a phone moves a spot by uploading it under another dataset\n";
	call('POST', 'dataset', ds($D2, $t0 + 100)); call('POST', "datasetspots/$D2", fc(array(spot($S2, 'Two', $t0 + 30), spot($S3, 'Single b', $t0 + 90))));
	download();
	echo "## the app developers' auto-sync test builds (dev/feat-auto-sync, seen on prod 12-17): dataset, moves, changed spots, deletes\n";
	call('POST', 'dataset', ds($D1, $t0 + 101)); call('POST', "projectDatasets/$P", array('id' => $D1));
	call('POST', 'moveSpotToDataset', array('spot_id' => $S3, 'dataset_id' => $D1, 'modified_timestamp' => $t0 + 90));
	save($t0 + 101, array(ds($D1, $t0 + 101, array(spot($S1, 'One d', $t0 + 101), spot($S3, 'Single c', $t0 + 101)))));
	call('POST', 'dataset', ds($D2, $t0 + 101)); call('POST', 'dataset', ds($D2, $t0 + 101));
	call('POST', 'moveSpotToDataset', array('spot_id' => $S3, 'dataset_id' => $D2, 'modified_timestamp' => $t0 + 102));
	call('POST', 'moveSpotToDataset', array('spot_id' => $S3 + 500, 'dataset_id' => $D2, 'modified_timestamp' => $t0 + 102));
	call('POST', 'projectdatasetdeletespot', array('project' => project($t0 + 103, 'd'), 'datasets' => array(ds($D1, $t0 + 103)), 'spotId' => $S1));
	call('POST', 'projectdatasetdeletespot', array('project' => project($t0 + 103, 'd'), 'datasets' => array(ds($D1, $t0 + 103)), 'spotId' => $S1));
	save($t0 + 104, array(ds($D1, $t0 + 104, array(spot($S1, 'One again', $t0 + 104)))));
	download();
	echo "## collaborator\n";
	$db->prepare_query("INSERT INTO collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, disabled, uuid) VALUES ($1,$2,$3,'edit',true,false,'replay')", array((string)$P, $U, $E));
	call('POST', "project/$P", project($t0 + 110, 'editor'), $EDITOR);
	call('POST', 'dataset', ds($DE, $t0 + 110), $EDITOR); call('POST', "projectDatasets/$P", array('id' => $DE), $EDITOR);
	call('POST', "datasetspots/$DE", fc(array(spot($SE, 'E', $t0 + 110))), $EDITOR);
	save($t0 + 120, array(ds($DE, $t0 + 120, array(spot($SE, 'E b', $t0 + 120)))), $EDITOR);
	call('POST', 'dataset', ds($D1, $t0 + 500), $EDITOR);
	download($EDITOR);
	echo "## deletes\n";
	call('POST', "projectDeletions/$P", array('deletions' => array(array('type' => 'spot', 'id' => $S3, 'deleted_at' => $t0 + 130), array('type' => 'tag', 'id' => $T1, 'deleted_at' => $t0 + 130))));
	call('POST', "datasetspots/$D2", fc(array(spot($S2, 'Two', $t0 + 30), spot($S3, 'Single b', $t0 + 90))));
	call('DELETE', "dataset/$D1"); call('POST', 'dataset', ds($D1, $t0)); call('POST', "projectDatasets/$P", array('id' => $D1));
	download();
	call('DELETE', "project/$P"); call('GET', "project/$P");
} finally {
	$strabo->deleteProject($P);
	$neodb->query("MATCH (n) WHERE n.id IN [$D1, $D2, $DE, $S1, $S2, $S3, $SE] AND n.userpkey IN [$U, $E] DETACH DELETE n");
	foreach (($db->get_results_prepared("SELECT uuid FROM versions WHERE projectid=$1 AND userpkey=$2", array((string)$P, $U)) ?: array()) as $r) {
		foreach (array('/srv/app/www') as $w) @unlink("$w/versions/" . $r->uuid);
	}
	foreach (array('versions', 'verlog') as $t) $db->prepare_query("DELETE FROM $t WHERE projectid=$1 AND userpkey=$2", array((string)$P, $U));
	$db->prepare_query("DELETE FROM field_deletions WHERE strabo_project_id=$1", array((string)$P));
	$db->prepare_query("DELETE FROM collaborators WHERE strabo_project_id=$1", array((string)$P));
}
