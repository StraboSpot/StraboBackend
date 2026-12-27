<?php
/**
 * File: tests/fieldsync/web_edit_versions_test.php
 * Description: A version is saved before the web app changes a project
 *              (createVersionBeforeWebEdit): whatever is deleted, moved or
 *              edited there can be brought back, also in a project made after
 *              the website sign-in, also late in a long session.
 *              Needs the accounts of tests/collaboration/setup_test_data.php
 *              and sql/versions_origin.sql. Removes what it makes.
 *
 *   docker exec strabo-php php /srv/app/www/tests/fieldsync/web_edit_versions_test.php
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 */
if (php_sapi_name() !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ERROR);
chdir(dirname(__DIR__, 2));
$_SERVER['DOCUMENT_ROOT'] = getcwd();
foreach (array('includes/config.inc.php', 'db.php', 'neodb.php', 'includes/geophp/geoPHP.inc', 'includes/UUID.php', 'db/strabospotclass.php') as $f) require_once $f;
if (!is_writable('/srv/app/www/versions/images')) { echo "SKIP: no versions/images folder here\n"; exit(1); }

$BASE = 'http://localhost';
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
function where($spot) {
	global $neodb, $U; $o = array();
	foreach (($neodb->get_results("MATCH (d:Dataset)-[:HAS_SPOT]->(s:Spot {id:$spot, userpkey:$U}) RETURN d.id AS id ORDER BY id") ?: array()) as $r) $o[] = $r->value('id');
	return implode('+', $o);
}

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


function versions() { global $db, $P, $U; $o = array(); foreach (($db->get_results_prepared("SELECT uuid FROM versions WHERE projectid=$1 AND userpkey=$2 ORDER BY pkey", array((string)$P, $U)) ?: array()) as $r) $o[] = $r->uuid; return $o; }
/** Does the last version hold a spot of this name (in this dataset)? */
function last_holds($name, $dataset = null) {
	$v = versions(); $j = json_decode((string)gzdecode((string)file_get_contents('/srv/app/www/versions/' . end($v))));
	foreach (($j->versiondatasets ?? array()) as $d) foreach (($d->versionspots->features ?? array()) as $f) if ($f->properties->name === $name && ($dataset === null || (string)$d->id === (string)$dataset)) return true;
	return false;
}
/** As a website sign-in does (login.php), or as for a project made after it. */
function signed_in($yes) {
	global $db, $P, $U;
	$db->prepare_query("DELETE FROM vprojects WHERE userpkey=$1 AND projectid=$2", array($U, (string)$P));
	if ($yes) $db->prepare_query("INSERT INTO vprojects (projectid, userpkey) VALUES ($1, $2)", array((string)$P, $U));
}
function later($minutes) { global $db, $P, $U; $db->prepare_query("UPDATE versions SET datecreated = datecreated - interval '$minutes minutes' WHERE projectid=$1 AND userpkey=$2", array((string)$P, $U)); }
function web_delete($spot, $dataset, $user = null) { return call('POST', 'projectdatasetdeletespot', array('project' => project($GLOBALS['t0']), 'datasets' => array(ds($dataset, $GLOBALS['t0'])), 'spotId' => $spot), $user); }
function web_edit($spot, $name, $ts) { global $D1, $t0; return save(array(ds($D1, $t0, array(spot($spot, $name, $t0 + $ts))))); }
/** How many versions does this add? */
function added($do) { $n = count(versions()); $do(); return count(versions()) - $n; }

try {
	echo "A project made after the sign-in\n";
	seed(); signed_in(false);
	check('deleting a spot saves a version', added(function () use ($S1, $D1) { web_delete($S1, $D1); }) === 1);
	check('  the spot is gone, and stands in that version', where($S1) === '' && last_holds('One'));
	$v = versions();
	$strabo->setuserpkey($U); $strabo->switchVersion(end($v));
	check('  restoring that version brings it back', where($S1) === (string)$D1, where($S1));
	cleanup();

	echo "A long session\n";
	seed(); signed_in(true);
	check('the first edit after the sign-in saves one', added(function () use ($S1) { web_edit($S1, 'One a', 1000); }) === 1 && last_holds('One'));
	check('more edits within ten minutes add none', added(function () use ($S1) { web_edit($S1, 'One b', 2000); web_edit($S1, 'One c', 3000); }) === 0);
	check('a delete saves one, with the spot as edited last', added(function () use ($S1, $D1) { web_delete($S1, $D1); }) === 1 && last_holds('One c'));
	check('deleting an unchanged spot right after adds none: that version holds it', added(function () use ($S2, $D1) { web_delete($S2, $D1); }) === 0 && where($S2) === '' && last_holds('Two'));
	later(11);
	check('ten minutes on, an edit saves one again', added(function () use ($NEW) { web_edit($NEW, 'New', 4000); }) === 1);
	signed_in(true);
	check('so does the first edit after another sign-in', added(function () use ($NEW) { web_edit($NEW, 'New b', 5000); }) === 1 && last_holds('New'));
	cleanup();

	echo "A device uploads in between\n";
	seed(); signed_in(false);
	web_edit($S1, 'Web', 1000);
	call('POST', 'project', project($t0 + 2000)); call('POST', "datasetspots/$D1", fc(array(spot($S1, 'From the phone', $t0 + 2000), spot($S2, 'Two', $t0))));
	check('the next edit saves the upload first', added(function () use ($S1) { web_edit($S1, 'Web again', 3000); }) === 1 && last_holds('From the phone'));
	call('POST', "datasetspots/$D1", fc(array(spot($S1, 'Web again', $t0 + 3000), spot($S2, 'Two from the phone', $t0 + 4000))));
	check('a delete too, when only the spots were uploaded', added(function () use ($S2, $D1) { web_delete($S2, $D1); }) === 1 && last_holds('Two from the phone'));
	cleanup();

	echo "Moving, deleting a dataset, a collaborator, a new project\n";
	seed(); signed_in(false);
	$move = function ($to) use ($S1, $t0) { return function () use ($S1, $to, $t0) { call('POST', 'moveSpotToDataset', array('spot_id' => $S1, 'dataset_id' => $to, 'modified_timestamp' => $t0 + 1)); }; };
	check('moving a spot saves one, with the spot where it was', added($move($D2)) === 1 && where($S1) === (string)$D2 && last_holds('One', $D1));
	check('moving it on saves one: it stood elsewhere in the last', added($move($D1)) === 1 && last_holds('One', $D2));
	check("a collaborator's delete saves one for the owner", added(function () use ($SE, $DE, $EDITOR) { web_delete($SE, $DE, $EDITOR); }) < 2 && where($SE) === '' && last_holds('Editor spot'));
	check('deleting a dataset still does', added(function () use ($D1) { call('DELETE', "dataset/$D1"); }) === 1 && last_holds('Two'));
	cleanup(); signed_in(false);
	$r = call('POST', 'projectdatasetspot', array('project' => project($t0), 'dataset' => ds($D1, $t0), 'spot' => spot($S1, 'First', $t0)));
	check('a project that is not there yet: saved, no version', $r->code < 300 && where($S1) === (string)$D1 && count(versions()) === 0, $r->raw);
} finally {
	cleanup(); signed_in(false);
}
echo $failed ? "\n" . count($failed) . " FAILED\n" : "\nALL $passed PASSED\n";
exit($failed ? 1 : 0);
