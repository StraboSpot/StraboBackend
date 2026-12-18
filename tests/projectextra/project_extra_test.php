<?php
/**
 * File: tests/projectextra/project_extra_test.php
 * Description: Suite for extra top-level keys of a project upload (2026-12-17):
 *              a key the server has no field for is kept and comes back with the
 *              project, an upload without it keeps it, null removes it, the keys
 *              the server writes itself are never stored, a collaborator who may
 *              edit can set one, a read-only one cannot, a copy carries them.
 *
 *              Fixture users 94901 to 94903 (emails prjext99-...), project
 *              9999994001; everything is removed again.
 *
 *              docker exec strabo-php php /srv/app/www/tests/projectextra/project_extra_test.php
 *
 * @package    StraboSpot Tests
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';

$OWN = 94901; $MATE = 94902; $READER = 94903; $PID = 9999994001;
$IDS = array($OWN, $MATE, $READER);
$pass = 0; $fail = 0; $stamp = 1000;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name  [" . substr(json_encode($detail), 0, 900) . "]\n"; }
}
function cleanup() {
	global $db, $neodb, $IDS;
	$in = implode(',', $IDS);
	$db->query("delete from field_deletions where project_owner_user_pkey in ($in)");
	$db->query("delete from collaborators where project_owner_user_pkey in ($in)");
	$db->query("delete from rawcache where username like 'prjext99-%'");
	foreach ($db->get_results("select uuid from versions where userpkey in ($in)") ?: array() as $r) if (preg_match('/^[0-9a-f-]{36}$/i', (string)$r->uuid)) @unlink("/srv/app/www/versions/" . $r->uuid);
	$db->query("delete from versions where userpkey in ($in)");
	$db->query("delete from project where user_pkey in ($in)");
	$db->query("delete from users where pkey in ($in)");
	$neodb->query("MATCH (p:Project) WHERE p.userpkey IN [$in] DETACH DELETE p");
	$neodb->query("MATCH (u:User) WHERE u.userpkey IN [$in] DETACH DELETE u");
}
function call($user, $method, $path, $body = null) {
	$ch = curl_init("http://localhost/db/$path");
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 60, CURLOPT_USERPWD => "prjext99-$user@example.org:fixture-pw", CURLOPT_HTTPHEADER => array('Content-Type: application/json')));
	if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
	$out = curl_exec($ch);
	return array(curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($out, true), $out);
}
function project($more = array()) { global $PID, $stamp; $stamp += 1000; return array_merge(array('id' => $PID, 'description' => array('project_name' => 'Extra keys'), 'modified_timestamp' => $stamp), $more); }
function now_($user = null) { global $OWN, $PID; return call($user ?? $OWN, 'GET', "project/$PID")[1]; }
function stored() { global $neodb, $OWN, $PID; return json_decode((string)$neodb->get_var("match (p:Project) where p.userpkey = $OWN and p.id = $PID return p.json_extra"), true); }

$QAQC = array(
	array('id' => 17660000000001, 'spot_id' => 17650000000001, 'note' => "Dip looks too steep: \"check\" it\nüñí <b>&</b> \\ 'q'", 'resolved' => false, 'by' => array('name' => 'A B', 'n' => 0)),
	array('id' => 17660000000002, 'spot_id' => 17650000000002, 'note' => '', 'resolved' => true, 'empty_list' => array(), 'empty_object' => new stdClass()),
);

cleanup();
try {
	foreach ($IDS as $u) $db->prepare_query("insert into users (pkey, firstname, lastname, email, password, active, deleted, hash) values ($1,$2,'Extra',$3,$4,true,false,$5)",
		array($u, "User$u", "prjext99-$u@example.org", crypt('fixture-pw', '$1$prjext99'), "prjext99$u"));

	echo "\n== A new project with extra keys\n";
	$r = call($OWN, 'POST', 'project', project(array('qaqc' => $QAQC, 'app_flag' => false, 'app_count' => 0, 'app_text' => '', 'app_obj' => array('a' => array('b' => 1)))));
	check('the upload is taken and answers with the key', $r[0] < 300 && isset($r[1]['qaqc']) && count($r[1]['qaqc']) === 2, $r);
	$n = now_();
	$want = json_decode(json_encode($QAQC), true);
	check('the list comes back as it was sent', $n['qaqc'] === $want, $n['qaqc'] ?? $n);
	$raw = call($OWN, 'GET', "project/$PID")[2];
	check('an empty object stays an object, an empty list a list', strpos($raw, '"empty_object":{}') !== false && strpos($raw, '"empty_list":[]') !== false, $raw);
	check('false, 0, an empty text and a nested object are kept', $n['app_flag'] === false && $n['app_count'] === 0 && $n['app_text'] === '' && $n['app_obj'] === array('a' => array('b' => 1)), $n);
	check('the known parts are as before', $n['description']['project_name'] === 'Extra keys' && $n['id'] === $PID && $n['isOwner'] === true, $n);

	echo "\n== Uploads after it\n";
	call($OWN, 'POST', 'project', project());
	check('an upload without the keys keeps them', now_()['qaqc'] === $want && now_()['app_obj'] === array('a' => array('b' => 1)), now_());
	call($OWN, 'POST', 'project', project(array('qaqc' => array($QAQC[1]))));
	$n = now_();
	check('an upload with the key replaces it whole, the others stay', count($n['qaqc']) === 1 && $n['qaqc'][0]['id'] === 17660000000002 && $n['app_count'] === 0, $n);
	$r = call($OWN, 'POST', 'project', project(array('app_obj' => null, 'app_text' => null)));
	$n = now_();
	check('null removes a key', !array_key_exists('app_obj', $n) && !array_key_exists('app_text', $n) && isset($n['qaqc']) && !array_key_exists('app_obj', $r[1]), array($r, $n));
	call($OWN, 'POST', 'project', project(array('never_there' => null)));
	check('null for a key never sent changes nothing', array_keys(stored()) === array('qaqc', 'app_flag', 'app_count'), stored());

	echo "\n== What an app sends back from a download\n";
	$down = now_();
	$down['modified_timestamp'] = ($stamp += 1000);
	$down['owner_name'] = 'Somebody Else'; $down['isReadOnly'] = true; $down['userpkey'] = $MATE; $down['public'] = true; $down['projecttype'] = 'x';
	$down['json_tags'] = '[1]'; $down['desc_x'] = 'y'; $down['bad key'] = 1; $down['9lives'] = 1; $down['centroid'] = 'POINT(0 0)';
	call($OWN, 'POST', 'project', $down);
	check('the whole download sent back: only the extra keys are stored as extra', array_keys(stored()) === array('qaqc', 'app_flag', 'app_count'), stored());
	$n = now_();
	check('the server still answers its own values', $n['owner_name'] === "User$OWN Extra" && $n['isReadOnly'] === false && $n['isOwner'] === true && !array_key_exists('bad key', $n) && !array_key_exists('9lives', $n) && !array_key_exists('json_extra', $n), $n);
	check('the project did not become public or change hands', (int)$neodb->get_var("match (p:Project) where p.id = $PID and p.userpkey = $OWN and not exists(p.public) return count(p)") === 1);
	// A stored extra can never stand in for a value of the server, even if one got in by another way.
	$neodb->query("match (p:Project) where p.userpkey = $OWN and p.id = $PID set p += " . $neodb->escape(json_encode(array('json_extra' => json_encode(array('qaqc' => array($QAQC[1]), 'isOwner' => 'no', 'self' => 'x', 'tags' => array(1), 'app_count' => 0))))) . " return id(p)");
	$n = now_();
	check('a stored key with a server name is not given out', $n['isOwner'] === true && strpos($n['self'], "/db/project/$PID") !== false && !isset($n['tags']) && $n['app_count'] === 0, $n);

	echo "\n== Tags, templates and the other parts beside it\n";
	call($OWN, 'POST', 'project', project(array('tags' => array(array('id' => 1, 'name' => 'T1', 'type' => 'concept')), 'templates' => array('measurementTemplates' => array(array('id' => 'a', 'name' => 'A', 'values' => array())), 'activeMeasurementTemplates' => array()), 'qaqc' => $QAQC)));
	$n = now_();
	check('tags, templates and the extra key together', $n['tags'][0]['name'] === 'T1' && $n['templates']['measurementTemplates'][0]['id'] === 'a' && $n['qaqc'] === $want, $n);

	echo "\n== A shared project\n";
	$db->prepare_query("insert into collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, disabled) values ($1,$2,$3,'edit','t','f')", array($PID, $OWN, $MATE));
	$db->prepare_query("insert into collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, disabled) values ($1,$2,$3,'readonly','t','f')", array($PID, $OWN, $READER));
	check('a collaborator downloads the keys', now_($MATE)['qaqc'] === $want && now_($READER)['qaqc'] === $want, now_($MATE));
	$r = call($MATE, 'POST', 'project', project(array('qaqc' => array($QAQC[0]), 'mate_key' => 'm')));
	$n = now_();
	check('a collaborator who may edit sets a key', count($n['qaqc']) === 1 && $n['qaqc'][0]['id'] === 17660000000001 && $n['mate_key'] === 'm' && $n['tags'][0]['name'] === 'T1', array($r, $n));
	call($MATE, 'POST', 'project', project());
	check("a collaborator's upload without the keys keeps them", now_()['mate_key'] === 'm' && count(now_()['qaqc']) === 1, now_());
	$r = call($READER, 'POST', 'project', project(array('qaqc' => array(), 'reader_key' => 'r')));
	$n = now_();
	check('a read-only collaborator changes nothing', count($n['qaqc']) === 1 && !array_key_exists('reader_key', $n), array($r, $n));
	check('one project node, still the owner\'s', (int)$neodb->get_var("match (p:Project) where p.id = $PID return count(p)") === 1, array($r, array_map(function ($x) { return $x->get('u'); }, $neodb->query("match (p:Project) where p.id = $PID return p.userpkey as u"))));

	echo "\n== Deletions and versions go through the same door\n";
	$r = call($OWN, 'POST', "projectDeletions/$PID", array('deletions' => array(array('type' => 'template', 'id' => 'a', 'deleted_at' => 5000))));
	$n = now_();
	check('a recorded template delete leaves the extra keys', $r[0] === 200 && $r[1]['removed'] === 1 && $n['mate_key'] === 'm' && count($n['qaqc']) === 1, array($r, $n));

	echo "\n== Too large\n";
	$r = call($OWN, 'POST', 'project', project(array('big' => str_repeat('x', 1100000))));
	$n = now_();
	check('refused with an error, nothing changed', isset($r[1]['Error']) && !array_key_exists('big', $n) && $n['mate_key'] === 'm', array(substr($r[2], 0, 300), array_keys($n)));
	$r = call($OWN, 'POST', 'project', project(array('fits' => str_repeat('x', 500000))));
	check('half a megabyte fits', strlen(now_()['fits'] ?? '') === 500000, substr($r[2], 0, 300));
} finally {
	cleanup();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
