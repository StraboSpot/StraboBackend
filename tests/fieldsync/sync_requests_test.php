<?php
/**
 * File: tests/fieldsync/sync_requests_test.php
 * Description: The app developers' sync requests of 2026-12-21, over HTTP as an app sends them:
 *              refused spots are listed, expected_modified_timestamp, recorded dataset and spot
 *              deletes, one dataset per spot, the timestamp lists, image times. Also what the
 *              released apps rely on (requests without the new field), collaborators, and that a
 *              read-only collaborator cannot save. Removes what it makes.
 *
 *              Needs the accounts of tests/collaboration/setup_test_data.php and
 *              sql/field_deletions_dataset.sql.
 *
 *   docker exec strabo-php php /srv/app/www/tests/fieldsync/sync_requests_test.php [part]
 *
 *              part: refused, expected, datasets, spots, one (default: all, in turn, over a minute).
 *              Each part has ids of its own, so they can run at the same time.
 */
chdir(__DIR__ . '/../../');
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'includes/UUID.php';
require_once 'includes/geophp/geoPHP.inc';
require_once 'db/strabospotclass.php';

$BASE = 'http://localhost';
$PART = $argv[1] ?? '';
function part($name) { global $PART; return $PART === '' || $PART === $name; }
$passed = 0; $failed = array();
function check($label, $ok, $info = '') {
	global $passed, $failed;
	if ($ok) $passed++; else $failed[] = $label;
	echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . ($ok || $info === '' ? '' : "\n          " . (is_string($info) ? $info : json_encode($info))) . "\n";
}
function pkey($email) { global $db; return (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1", array($email)); }
$OWNER = 'owner@test.strabospot.org'; $EDITOR = 'editor@test.strabospot.org'; $READER = 'readonly@test.strabospot.org';
$U = pkey($OWNER); $E = pkey($EDITOR); $R = pkey($READER);
if (!$U || !$E || !$R) die("No test accounts. Run tests/collaboration/setup_test_data.php first.\n");
$strabo = new StraboSpot($neodb, $U, $db);
$strabo->setuuid(new UUID());

$base = ((int)(microtime(true) * 1000) - random_int(1, 900000000)) * 10;
list($P, $D1, $D2, $DE, $S1, $S2, $SE, $T1, $IMG, $NEW) = array_map(function ($i) use ($base) { return $base + $i; }, range(1, 10));
$t0 = (int)(microtime(true) * 1000) - 3600000;

function call($method, $path, $body = null, $user = null, $form = false) {
	global $BASE, $OWNER;
	$ch = curl_init($BASE . '/db/' . $path);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_USERPWD => ($user ?: $OWNER) . ':testpass123'));
	if (!$form) curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
	if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $form ? $body : json_encode($body));
	$out = curl_exec($ch);
	return (object)array('code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'json' => json_decode($out), 'raw' => $out);
}
function spot($id, $name, $ts, $more = array()) {
	return array('type' => 'Feature', 'geometry' => array('type' => 'Point', 'coordinates' => array(-110.5, 40.5)),
		'properties' => array('id' => $id, 'name' => $name, 'date' => '2026-12-22T10:00:00.000Z', 'time' => '2026-12-22T10:00:00.000Z', 'modified_timestamp' => $ts) + $more);
}
function fc($spots) { return array('type' => 'FeatureCollection', 'features' => $spots); }
function ds($id, $ts, $spots = null, $more = array()) {
	return array('id' => $id, 'name' => "Dataset $id", 'date' => '2026-12-22T10:00:00.000Z', 'modified_timestamp' => $ts) + ($spots === null ? array() : array('spots' => fc($spots))) + $more;
}
function project($ts, $pref = 'first', $more = array()) {
	global $P, $T1, $S1;
	return array('id' => $P, 'modified_timestamp' => $ts, 'description' => array('project_name' => 'Sync requests test'), 'preferences' => array('spot_prefix' => $pref),
		'tags' => array(array('id' => $T1, 'name' => 'Unit', 'type' => 'geologic_unit', 'spots' => array($S1)))) + $more;
}
function save($datasets, $projectMore = array(), $user = null) { return call('POST', 'projectdatasetsspots', array('project' => project($GLOBALS['t0'], 'first', $projectMore) + array('datasets' => $datasets)), $user); }
function refused($r, $type = null) { $o = array(); foreach (($r->json->refused ?? array()) as $x) if ($type === null || $x->type === $type) $o[] = $x->id . ':' . $x->code; return implode(',', $o); }
function where($spot) {
	global $neodb, $U; $o = array();
	foreach (($neodb->get_results("MATCH (d:Dataset)-[:HAS_SPOT]->(s:Spot {id:$spot, userpkey:$U}) RETURN d.id AS id ORDER BY id") ?: array()) as $r) $o[] = $r->value('id');
	return implode('+', $o);
}
function field($label, $id, $f) { global $neodb, $U; return $neodb->get_var("MATCH (n:$label {id:$id, userpkey:$U}) RETURN n.$f"); }
function stored() { return call('GET', 'project/' . $GLOBALS['P'])->json; }
function del($type, $id, $at, $user = null) { return call('POST', 'projectDeletions/' . $GLOBALS['P'], array('deletions' => array(array('type' => $type, 'id' => $id, 'deleted_at' => $at))), $user); }

function cleanup() {
	global $strabo, $db, $neodb, $U, $E, $P, $D1, $D2, $DE, $S1, $S2, $SE, $IMG, $NEW;
	foreach (($neodb->get_results("MATCH (i:Image {id:$IMG}) RETURN i.filename AS f") ?: array()) as $r) if (preg_match('/^\d+$/', (string)$r->value('f'))) @unlink('/srv/app/www/dbimages/' . $r->value('f'));
	$strabo->deleteProject($P);
	$neodb->query("MATCH (n) WHERE n.id IN [$D1, $D2, $DE, $S1, $S2, $SE, $NEW, $IMG] AND n.userpkey IN [$U, $E] DETACH DELETE n");
	foreach (($db->get_results_prepared("SELECT uuid FROM versions WHERE projectid=$1 AND userpkey=$2", array((string)$P, $U)) ?: array()) as $r) @unlink('/srv/app/www/versions/' . $r->uuid);
	@unlink("/srv/app/www/versions/images/$IMG");
	foreach (array('versions', 'verlog') as $t) $db->prepare_query("DELETE FROM $t WHERE projectid=$1 AND userpkey=$2", array((string)$P, $U));
	$db->prepare_query("DELETE FROM field_deletions WHERE strabo_project_id=$1", array((string)$P));
	$db->prepare_query("DELETE FROM collaborators WHERE strabo_project_id=$1", array((string)$P));
}
function seed() {
	global $db, $P, $D1, $D2, $DE, $S1, $S2, $SE, $t0, $U, $E, $R, $EDITOR;
	call('POST', 'project', project($t0));
	foreach (array($D1, $D2) as $d) { call('POST', 'dataset', ds($d, $t0)); call('POST', "projectDatasets/$P", array('id' => $d)); }
	call('POST', "datasetspots/$D1", fc(array(spot($S1, 'One', $t0), spot($S2, 'Two', $t0))));
	foreach (array(array($E, 'edit'), array($R, 'readonly')) as $c) $db->prepare_query("INSERT INTO collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, disabled, uuid) VALUES ($1,$2,$3,$4,true,false,$5)", array((string)$P, $U, $c[0], $c[1], 'synctest' . $c[0]));
	call('POST', 'dataset', ds($DE, $t0), $EDITOR); call('POST', "projectDatasets/$P", array('id' => $DE), $EDITOR);
	call('POST', "datasetspots/$DE", fc(array(spot($SE, 'Editor spot', $t0))), $EDITOR);
}

try {
	if (part('refused')) {
	echo "\n1. Refused spots are listed (test 12)\n";
	seed();
	check('fixture: three datasets, three spots', where($S1) == $D1 && where($S2) == $D1 && where($SE) == $DE, array(where($S1), where($SE)));
	$r = save(array(ds($D1, $t0, array(spot($S1, 'Older', $t0 - 5000), spot($S2, 'Two edited', $t0 + 1000)))));
	check('projectdatasetsspots: the older spot is listed', $r->code === 201 && refused($r) === "$S1:older", $r->raw);
	check('  with the server\'s time', ($r->json->refused[0]->modified_timestamp ?? 0) === $t0);
	check('  the server keeps its copy, the other spot is saved', field('Spot', $S1, 'name') === 'One' && field('Spot', $S2, 'name') === 'Two edited');
	$r = save(array(ds($D1, $t0, array(spot($S1, 'Same time', $t0)))));
	check('an equal time is still taken, nothing listed', field('Spot', $S1, 'name') === 'Same time' && $r->json->refused === array());
	$r = call('POST', "datasetsinglespot/$D1", spot($S1, 'Older', $t0 - 5000));
	check('datasetsinglespot: listed too', $r->code === 200 && refused($r) === "$S1:older" && field('Spot', $S1, 'name') === 'Same time', $r->raw);

	cleanup();
	}
	if (part('expected')) {
	echo "\n2. expected_modified_timestamp (test 7)\n";
	seed();
	call('POST', "project/$P", project($t0 + 9000, 'web'));
	$before = json_encode(stored());
	$r = call('POST', "project/$P", project($t0 + 9500, 'phone', array('expected_modified_timestamp' => $t0)));
	check('no longer matches: 409 with the server\'s copy', $r->code === 409 && $r->json->code === 'changed' && $r->json->project->preferences->spot_prefix === 'web' && $r->json->modified_timestamp === $t0 + 9000, $r->raw);
	check('  the stored project is unchanged', json_encode(stored()) === $before);
	$r = call('POST', "project/$P", project($t0 + 9500, 'phone', array('expected_modified_timestamp' => $t0 + 9000)));
	check('matches: saved', $r->code === 201 && stored()->preferences->spot_prefix === 'phone' && stored()->modified_timestamp === $t0 + 9500, $r->raw);
	check('  the field is neither stored nor given back', strpos($r->raw . json_encode(stored()), 'expected_modified') === false);
	$r = call('POST', "project/$P", project($t0 + 100, 'old app'));
	check('not sent (released app): an older project is saved as before', $r->code === 201 && stored()->preferences->spot_prefix === 'old app');
	$r = save(array(ds($D1, $t0, array(spot($S1, 'Saved anyway', $t0 + 2000)))), array('expected_modified_timestamp' => $t0 + 77));
	check('projectdatasetsspots: spot saved, project refused and said so', field('Spot', $S1, 'name') === 'Saved anyway' && refused($r) === "$P:changed" && stored()->preferences->spot_prefix === 'old app' && isset($r->json->refused[0]->project->description), $r->raw);
	$r = call('POST', 'projectdatasetdeletespot', array('project' => project($t0, 'x', array('expected_modified_timestamp' => $t0 + 77)), 'datasets' => array(ds($D1, $t0)), 'spotId' => $S2));
	check('projectdatasetdeletespot: spot deleted, project refused and said so', where($S2) === '' && refused($r) === "$P:changed" && stored()->preferences->spot_prefix === 'old app', $r->raw);
	$r = call('POST', "project/$NEW", array('id' => $NEW, 'expected_modified_timestamp' => $t0) + project($t0));
	check('a project that is gone from the server: 409, not made again', $r->code === 409 && $r->json->code === 'missing' && !field('Project', $NEW, 'id'), $r->raw);
	$r = save(array(ds($D1, $t0, array(spot($S1, 'x', $t0 + 3000, array('expected_modified_timestamp' => $t0 + 1), ), spot($S2, 'x', $t0 + 3000, array('expected_modified_timestamp' => $t0))))));
	check('for a spot: changed, and gone', refused($r) === "$S1:changed,$S2:missing" && field('Spot', $S1, 'name') === 'Saved anyway' && where($S2) === '', $r->raw);
	$r = save(array(ds($D1, $t0, array(spot($S1, 'Third', $t0 + 3000, array('expected_modified_timestamp' => $t0 + 2000))))));
	check('for a spot that matches: saved, field not stored', field('Spot', $S1, 'name') === 'Third' && !field('Spot', $S1, 'expected_modified_timestamp') && $r->json->refused === array(), $r->raw);
	$r = call('POST', 'dataset', ds($D2, $t0 + 50, null, array('expected_modified_timestamp' => $t0 - 1)));
	check('for a dataset: refused, modified_on_server false', $r->json->modified_on_server === false && refused($r) === "$D2:changed" && field('Dataset', $D2, 'modified_timestamp') == $t0, $r->raw);
	$r = call('POST', 'dataset', ds($D2, $t0 + 50, null, array('expected_modified_timestamp' => $t0)));
	check('for a dataset that matches: saved, field not stored', $r->json->modified_on_server === true && field('Dataset', $D2, 'modified_timestamp') == $t0 + 50 && !field('Dataset', $D2, 'expected_modified_timestamp'), $r->raw);
	$future = (int)(microtime(true) * 1000) + 3 * 86400000;
	$ts = stored()->modified_timestamp;
	$r = save(array(ds($D1, $t0, array(spot($S1, 'Future', $future)))), array('expected_modified_timestamp' => $ts));
	check('a time days ahead: refused for a sender of the field', refused($r, 'spot') === "$S1:future" && field('Spot', $S1, 'name') === 'Third', $r->raw);
	$dts = (int)field('Dataset', $D1, 'modified_timestamp');
	check('  the same for a dataset', refused(call('POST', 'dataset', ds($D1, $future, null, array('expected_modified_timestamp' => $dts)))) === "$D1:future"
		&& refused(save(array(ds($D1, $future, array(), array('expected_modified_timestamp' => $dts))))) === "$D1:future" && field('Dataset', $D1, 'modified_timestamp') == $dts);
	$r = call('POST', 'projectdatasetsspots', array('project' => array('id' => $P, 'modified_timestamp' => $t0 + 20000, 'datasets' => array(ds($D1, $t0, array(spot($S1, 'Short', $t0 + 4000)))))));
	$p = stored();
	check('a short project (id, time): the spot is saved, the project keeps everything', field('Spot', $S1, 'name') === 'Short' && ($p->description->project_name ?? '') === 'Sync requests test' && count($p->tags ?? array()) === 1 && $p->modified_timestamp === $t0 + 20000, json_encode($p));
	cleanup();

	}
	if (part('datasets')) {
	echo "\n3. Deleted datasets (test 15)\n";
	seed();
	$at = $t0 + 5000;
	$r = del('dataset', $D1, $at);
	check('recorded', $r->code === 200 && $r->json->recorded === 1, $r->raw);
	check('recording deletes nothing', where($S1) == $D1);
	check('GET names the type and the delete', in_array('dataset', call('GET', "projectDeletions/$P")->json->types) && strpos(call('GET', "projectDeletions/$P")->raw, '"dataset"') !== false);
	call('DELETE', "dataset/$D1");
	$r = call('POST', 'dataset', ds($D1, $t0));
	check('an older copy through /dataset is refused and says so', $r->json->modified_on_server === false && refused($r) === "$D1:deleted" && !field('Dataset', $D1, 'id'), $r->raw);
	$r = call('POST', 'dataset', ds($D1, $at));
	check('  also one changed at the very time of the delete', $r->json->modified_on_server === false);
	$r = save(array(ds($D1, $t0, array(spot($S1, 'One', $t0)))));
	check('an older copy through /projectdatasetsspots is refused with its spots', refused($r) === "$D1:deleted,$S1:dataset_deleted" && !field('Dataset', $D1, 'id') && !field('Spot', $S1, 'id'), $r->raw);
	$r = save(array(ds($D1, $t0, array(spot($S1, 'Edited since', $at + 1)))));
	check('a spot edited after the delete brings its dataset back', $r->json->refused === array() && where($S1) == $D1, $r->raw);
	check('  and the delete is forgotten', strpos(call('GET', "projectDeletions/$P")->raw, '"dataset","id"') === false);
	del('dataset', $D2, $at); call('DELETE', "dataset/$D2");
	$r = call('POST', 'dataset', ds($D2, $at + 1));
	check('/dataset: a copy changed after the delete is saved, the delete forgotten', $r->json->modified_on_server === true && field('Dataset', $D2, 'id') && strpos(call('GET', "projectDeletions/$P")->raw, '"dataset","id"') === false, $r->raw);
	$r = del('dataset', $DE, $at);
	check('the owner cannot delete a collaborator\'s dataset (as DELETE /dataset)', ($r->json->recorded ?? 1) === 0 && count($r->json->refused) === 1, $r->raw);
	$r = del('dataset', $DE, $at, $EDITOR);
	check('its maker can', $r->json->recorded === 1);
	call('DELETE', "dataset/$DE", null, $EDITOR);
	$r = call('POST', 'dataset', ds($DE, $t0), $EDITOR);
	check('  and their older copy is refused, no stray dataset under their account', $r->json->modified_on_server === false && !$neodb->get_var("MATCH (d:Dataset {id:$DE}) RETURN count(d)"), $r->raw);
	check('a read-only collaborator records nothing', del('dataset', $D1, $at, $READER)->code === 403);
	check('restored forgets it', call('POST', "projectDeletions/$P", array('restored' => array(array('type' => 'dataset', 'id' => $DE))))->json->restored === 1 && strpos(call('GET', "projectDeletions/$P")->raw, '"dataset","id"') === false);
	cleanup();

	}
	if (part('spots')) {
	$at = $t0 + 5000;
	echo "\n4. Recorded spot deletes (test 32)\n";
	foreach (array('projectdatasetsspots', 'datasetsinglespot') as $ep) {
		seed();
		$send = function ($s) use ($ep, $D1, $t0) { return $ep === 'datasetsinglespot' ? call('POST', "$ep/$D1", $s) : save(array(ds($D1, $t0, array($s)))); };
		del('spot', $S2, $at);
		call('POST', "datasetspots/$D1", fc(array(spot($S1, 'One', $t0))));
		$r = $send(spot($S2, 'Two', $t0));
		check("$ep: the older copy is refused and listed", where($S2) === '' && refused($r) === "$S2:deleted" && $r->json->refused[0]->deleted_at === $at, $r->raw);
		$r = $send(spot($S2, 'Two', $at + 1));
		check('  a copy edited after the delete is saved, the delete forgotten', where($S2) == $D1 && $r->json->refused === array() && strpos(call('GET', "projectDeletions/$P")->raw, '"spot","id"') === false, $r->raw);
		cleanup();
	}

	}
	if (part('one')) {
	echo "\n5. One dataset per spot (test 20)\n";
	seed();
	$ts = stored()->modified_timestamp;
	$r = save(array(ds($D2, $t0, array(spot($S1, 'Sent under 2', $t0 + 2000)))), array('expected_modified_timestamp' => $ts));
	check('new version: refused, listed with the dataset it is in, stays there', where($S1) == $D1 && refused($r) === "$S1:other_dataset" && $r->json->refused[0]->dataset_id === $D1 && field('Spot', $S1, 'name') === 'One', $r->raw);
	$r = save(array(ds($D2, $t0, array(spot($S1, 'Released web app', $t0 + 2000)))));
	check('released web app: the edit is saved, the spot stays in its one dataset', where($S1) == $D1 && field('Spot', $S1, 'name') === 'Released web app' && $r->json->refused === array(), $r->raw);
	$r = call('POST', "datasetsinglespot/$D2", spot($S1, 'Single', $t0 + 2500));
	check('datasetsinglespot: the same', where($S1) == $D1 && field('Spot', $S1, 'name') === 'Single', $r->raw);
	$r = save(array(ds($D1, $t0, array(spot($SE, 'Taken over', $t0 + 2000)))));
	check('somebody else\'s spot is never changed this way', where($SE) == $DE && field('Spot', $SE, 'name') === 'Editor spot' && refused($r) === "$SE:other_dataset", $r->raw);
	$neodb->query("MATCH (d:Dataset {id:$D2, userpkey:$U}), (s:Spot {id:$S1, userpkey:$U}) CREATE (d)-[:HAS_SPOT]->(s)");
	$r = save(array(ds($D2, $t0, array(spot($S1, 'In both', $t0 + 3000)))), array('expected_modified_timestamp' => stored()->modified_timestamp));
	check('a spot already in both datasets can still be edited', field('Spot', $S1, 'name') === 'In both' && refused($r, 'spot') === '', $r->raw);
	$neodb->query("MATCH (d:Dataset {id:$D2, userpkey:$U})-[r:HAS_SPOT]->(s:Spot {id:$S1}) DELETE r");
	call('POST', "datasetspots/$D2", fc(array(spot($S2, 'Moved by a phone', $t0 + 1))));
	check('datasetspots still moves a spot (released phones move spots this way)', where($S2) == $D2, where($S2));
	$r = call('POST', 'moveSpotToDataset', array('spot_id' => $S2, 'dataset_id' => $D1, 'modified_timestamp' => $t0 + 6000));
	check('moveSpotToDataset still works', $r->code === 201 && where($S2) == $D1, $r->raw);

	echo "\n6. Who may save\n";
	$before = json_encode(stored());
	$r = save(array(), array(), $READER);
	check('read-only collaborator, no datasets: 403, the project is unchanged', $r->code === 403 && json_encode(stored()) === $before, $r->code);
	$r = call('POST', 'projectdatasetdeletespot', array('project' => project($t0, 'reader'), 'datasets' => array(), 'spotId' => $S1), $READER);
	check('  the same through projectdatasetdeletespot', $r->code === 403 && json_encode(stored()) === $before, $r->code);
	$db->prepare_query("UPDATE collaborators SET disabled = true WHERE strabo_project_id = $1", array((string)$P));
	$r = save(array(), array(), $EDITOR);
	$db->prepare_query("UPDATE collaborators SET disabled = false WHERE strabo_project_id = $1", array((string)$P));
	check('  an editor while collaboration is halted: the same', $r->code === 403 && json_encode(stored()) === $before, $r->code);
	$r = save(array(ds($DE, $t0, array(spot($SE, 'Edited by its maker', $t0 + 10))), ds($D1, $t0, array(spot($S1, 'Not theirs', $t0 + 90000)))), array(), $EDITOR);
	check('editor: their own spot is saved, the owner\'s refused and listed', field('Spot', $SE, 'name') === 'Edited by its maker' && field('Spot', $S1, 'name') === 'In both' && refused($r, 'spot') === "$S1:not_allowed", $r->raw);

	echo "\n7. Lists of times\n";
	$all = call('GET', "projectSpotTimestamps/$P")->json;
	$n = 0; foreach (($all->datasets ?? array()) as $d) $n += count($d->spots);
	check('project: every dataset and spot with its time', $all->id === $P && count($all->datasets) === 3 && $n === 3, json_encode($all));
	$one = call('GET', "datasetSpotTimestamps/$DE", null, $EDITOR)->json;
	check('dataset: its spots, for a collaborator', $one->id === $DE && count($one->spots) === 1 && $one->spots[0]->id === $SE && $one->spots[0]->modified_timestamp === $t0 + 10, json_encode($one));
	$r = call('POST', "datasetSpotTimestamps/$D1", array('ids' => array($S1, $SE)))->json;
	$whole = call('GET', "datasetSpots/$D1")->json; $same = null;
	foreach ($whole->features as $f) if ($f->properties->id === $S1) $same = $f;
	check('some spots by id: as datasetSpots gives them, none of another dataset', count($r->features) === 1 && $r->features[0] == $same, json_encode($r));
	$outsider = 'nobody-' . $base . '@example.org';
	check('not for a stranger', call('GET', "projectSpotTimestamps/$P", null, $outsider)->code !== 200 || !isset(call('GET', "projectSpotTimestamps/$P", null, $outsider)->json->datasets));
	check('bad ids: 400', call('POST', "datasetSpotTimestamps/$D1", array('ids' => array('1] return s //')))->code === 400);

	echo "\n8. Images (test 18)\n";
	$png = sys_get_temp_dir() . "/sync_$base.png";
	file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
	save(array(ds($D1, $t0, array(spot($S1, 'Photo', $t0 + 5000, array('images' => array(array('id' => $IMG, 'modified_timestamp' => $t0))))))));
	$up = function ($ts, $more = array()) use ($IMG, $png) { return call('POST', 'image', array('id' => $IMG, 'modified_timestamp' => $ts, 'image_file' => new CURLFile($png, 'image/png', 'image.png')) + $more, null, true); };
	$r = $up($t0 + 7000);
	$image = function () use ($D1, $S1) { foreach (call('GET', "datasetSpots/$D1")->json->features as $f) if ($f->properties->id === $S1) return $f->properties->images[0]; };
	check('the time of an upload is a number', $r->code === 201 && $image()->modified_timestamp === $t0 + 7000, array($r->raw, $image()));
	$r = $up($t0 + 6000, array('expected_modified_timestamp' => $t0 + 1));
	check('expected time no longer matches: 409, nothing replaced', $r->code === 409 && $r->json->modified_timestamp === $t0 + 7000 && $image()->modified_timestamp === $t0 + 7000, $r->raw);
	$r = $up($t0 + 6000);
	check('not sent (released app): replaced as before', $r->code === 201 && $image()->modified_timestamp === $t0 + 6000, $r->raw);
	@unlink($png);
	}
} finally {
	cleanup();
}
echo "\n" . ($failed ? count($failed) . " FAILED:\n  - " . implode("\n  - ", $failed) : 'ALL PASS') . " ($passed passed)\n";
exit($failed ? 1 : 0);
