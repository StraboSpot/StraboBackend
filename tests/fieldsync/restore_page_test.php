<?php
/**
 * File: tests/fieldsync/restore_page_test.php
 * Description: The restore page (activate_version.php), signed in: a good version is restored; a
 *              version whose file cannot be read, one of another account, and one of a project the
 *              user collaborates on are refused with a message that says so, and change nothing.
 *              Removes what it makes.
 *
 *   docker exec strabo-php php /srv/app/www/tests/fieldsync/restore_page_test.php
 */
chdir(__DIR__ . '/../../');
require_once 'includes/config.inc.php'; require_once 'db.php'; require_once 'neodb.php';
require_once 'includes/UUID.php'; require_once 'includes/geophp/geoPHP.inc'; require_once 'db/strabospotclass.php';
$bad = 0;
function check($l, $ok, $i = '') { global $bad; if (!$ok) $bad++; echo ($ok ? '  PASS  ' : '  FAIL  ') . $l . ($ok ? '' : '  ' . json_encode($i)) . "\n"; }
$pk = function ($e) use ($db) { return (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1", array($e)); };
$U = $pk('owner@test.strabospot.org'); $E = $pk('editor@test.strabospot.org');
if (!$U || !$E) die("No test accounts.\n");
$strabo = new StraboSpot($neodb, $U, $db); $strabo->setuuid(new UUID());
$P = ((int)(microtime(true) * 1000) - random_int(1, 900000000)) * 10 + 1;
$sessions = array();
function session($user) {
	global $sessions; $sid = bin2hex(random_bytes(13)); $f = "/var/lib/php/sessions/sess_$sid"; $sessions[] = $f;
	file_put_contents($f, 'loggedin|s:3:"yes";userpkey|i:' . $user . ';LAST_ACTIVITY|i:' . time() . ';');
	chmod($f, 0600); chown($f, 'www-data'); chgrp($f, 'www-data'); return $sid;
}
function page($sid, $uuid) {
	$ch = curl_init('http://localhost/activate_version?uuid=' . urlencode($uuid));
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid"));
	$out = curl_exec($ch);
	return preg_match('/textContent=(".*?");\n/', $out, $m) ? json_decode($m[1]) : 'NO MESSAGE, HTTP ' . curl_getinfo($ch, CURLINFO_HTTP_CODE);
}
function name() { global $strabo, $P; return $strabo->getProject($P)->description->project_name ?? null; }
function save($n) { global $strabo, $P; $strabo->insertProject(json_encode(array('id' => $P, 'modified_timestamp' => (int)(microtime(true) * 1000), 'description' => array('project_name' => $n)))); }
try {
	$own = session($U); $other = session($E);
	save('First'); $v = $strabo->createVersion($P); save('Second');
	check('fixture: a version, then a change', $v && name() === 'Second', array($v, name()));
	$file = "/srv/app/www/versions/$v"; $good = file_get_contents($file);
	file_put_contents($file, 'damaged');
	$m = page($own, $v);
	check('damaged file: says it could not be loaded, project unchanged', strpos((string)$m, 'could not be loaded') !== false && name() === 'Second', array($m, name()));
	file_put_contents($file, $good);
	$m = page($other, $v);
	check('another account: could not be loaded, project unchanged', strpos((string)$m, 'could not be loaded') !== false && name() === 'Second', $m);
	$db->prepare_query("INSERT INTO collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, disabled, uuid) VALUES ($1,$2,$3,'edit',true,false,'restorepage')", array((string)$P, $E, $U));
	$m = page($own, $v);
	check('collaborating on a project with this id: the reason is shown, project unchanged', strpos((string)$m, 'you are collaborating') !== false && name() === 'Second', $m);
	$db->prepare_query("DELETE FROM collaborators WHERE strabo_project_id = $1", array((string)$P));
	$m = page($own, $v);
	check('good version: Success, and restored', strpos((string)$m, 'Success!') === 0 && name() === 'First', array($m, name()));
} finally {
	foreach ($sessions as $f) @unlink($f);
	$strabo->deleteProject($P);
	foreach (($db->get_results_prepared("SELECT uuid FROM versions WHERE projectid=$1 AND userpkey=$2", array((string)$P, $U)) ?: array()) as $r) @unlink('/srv/app/www/versions/' . $r->uuid);
	foreach (array('versions', 'verlog') as $t) $db->prepare_query("DELETE FROM $t WHERE projectid=$1 AND userpkey=$2", array((string)$P, $U));
	$db->prepare_query("DELETE FROM collaborators WHERE strabo_project_id = $1", array((string)$P));
}
echo $bad ? "$bad FAILED\n" : "ALL PASS\n"; exit($bad ? 1 : 0);
