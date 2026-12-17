<?php
/**
 * File: tests/templatedelete/template_delete_test.php
 * Description: Suite for explicit deletes of templates (2026-12-17, POST
 *              /db/projectDeletions, type "template"): a deleted template stays
 *              deleted against uploads that still carry it, its switched-on
 *              copy goes too, "restored" brings it back, only the owner
 *              deletes, and everything else in `templates` is left alone.
 *
 *              Fixture users 94871 to 94873 (emails tpldel99-...), project
 *              9999992001; everything is removed again.
 *
 *              docker exec strabo-php php /srv/app/www/tests/templatedelete/template_delete_test.php
 *
 * @package    StraboSpot Tests
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';

$OWN = 94871; $MATE = 94872; $STRANGER = 94873; $PID = 9999992001;
$IDS = array($OWN, $MATE, $STRANGER);
$pass = 0; $fail = 0; $stamp = 1000;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name  [" . substr(json_encode($detail), 0, 700) . "]\n"; }
}
function cleanup() {
	global $db, $neodb, $IDS, $PID;
	$in = implode(',', $IDS);
	$db->query("delete from field_deletions where project_owner_user_pkey in ($in)");
	$db->query("delete from collaborators where project_owner_user_pkey in ($in)");
	$db->query("delete from rawcache where username like 'tpldel99-%'");
	foreach ($db->get_results("select uuid from versions where userpkey in ($in)") ?: array() as $r) if (preg_match('/^[0-9a-f-]{36}$/i', (string)$r->uuid)) @unlink("/srv/app/www/versions/" . $r->uuid);
	$db->query("delete from versions where userpkey in ($in)");
	$db->query("delete from project where user_pkey in ($in)");
	$db->query("delete from users where pkey in ($in)");
	$neodb->query("MATCH (p:Project) WHERE p.userpkey IN [$in] DETACH DELETE p");
	$neodb->query("MATCH (u:User) WHERE u.userpkey IN [$in] DETACH DELETE u");
}
function call($user, $method, $path, $body = null) {
	$ch = curl_init("http://localhost/db/$path");
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 60, CURLOPT_USERPWD => "tpldel99-$user@example.org:fixture-pw", CURLOPT_HTTPHEADER => array('Content-Type: application/json')));
	if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
	$out = curl_exec($ch);
	return array(curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($out, true), $out);
}
function t($id, $name = null, $values = array('type' => 'planar_orientation', 'feature_type' => 'bedding')) { return array('id' => $id, 'name' => $name ?? "T $id", 'values' => $values); }
function project($templates) { global $PID, $stamp; $stamp += 1000; return array('id' => $PID, 'description' => array('project_name' => 'Templates'), 'modified_timestamp' => $stamp, 'templates' => $templates); }
function full() { return array('useMeasurementTemplates' => true, 'measurementTemplates' => array(t('a'), t('b')), 'activeMeasurementTemplates' => array(t('b')),
	'notes' => array('isInUse' => true, 'templates' => array(t('n1', 'Note', array('note' => "Size:\nüñí \"q\""))), 'active' => array(t('n1', 'Note', array('note' => "Size:\nüñí \"q\"")))),
	'plutonic' => array('isInUse' => false, 'templates' => array(t('r1', 'Granite', array('rock_type' => 'granite')), t('r2', 'Gabbro', array())), 'active' => array())); }
function del($user, $ids, $key = 'deletions', $type = 'template') { global $PID; return call($user, 'POST', "projectDeletions/$PID", array($key => array_map(function ($i) use ($type) { return array('type' => $type, 'id' => $i, 'deleted_at' => 5000); }, $ids))); }
function now_($user = null) { global $OWN, $PID; return call($user ?? $OWN, 'GET', "project/$PID")[1]['templates'] ?? null; }
function ids($l) { return array_map(function ($x) { return $x['id']; }, $l ?? array()); }

cleanup();
try {
	foreach ($IDS as $u) $db->prepare_query("insert into users (pkey, firstname, lastname, email, password, active, deleted, hash) values ($1,$2,'Templater',$3,$4,true,false,$5)",
		array($u, "User$u", "tpldel99-$u@example.org", crypt('fixture-pw', '$1$tpldel99'), "tpldel99$u"));

	echo "\n== As before: an upload that leaves a template out keeps it\n";
	$r = call($OWN, 'POST', 'project', project(full()));
	check('the project goes up', $r[0] < 300 && ids(now_()['measurementTemplates']) === array('a', 'b'), $r);
	call($OWN, 'POST', 'project', project(array('useMeasurementTemplates' => true, 'measurementTemplates' => array(t('a')), 'activeMeasurementTemplates' => array())));
	$n = now_();
	check('left out, it comes back', in_array('b', ids($n['measurementTemplates'])), $n);
	check('the notes and rocks come back too', ids($n['notes']['templates']) === array('n1') && ids($n['plutonic']['templates']) === array('r1', 'r2'), $n);

	echo "\n== A recorded delete\n";
	$g = call($OWN, 'GET', "projectDeletions/$PID");
	check('the server names the type', in_array('template', $g[1]['types'] ?? array()), $g);
	$r = del($OWN, array('b'));
	check('taken, one removed', $r[0] === 200 && $r[1]['recorded'] === 1 && $r[1]['removed'] === 1 && $r[1]['refused'] === array(), $r);
	$n = now_();
	check('gone at once, the switched-on copy too', ids($n['measurementTemplates']) === array('a') && ids($n['activeMeasurementTemplates']) === array(), $n);
	check('the other kinds untouched', $n['notes'] == full()['notes'] && $n['plutonic'] == full()['plutonic'] && $n['useMeasurementTemplates'] === true, $n);
	call($OWN, 'POST', 'project', project(full()));
	$n = now_();
	check('an older copy of the project does not bring it back', ids($n['measurementTemplates']) === array('a') && ids($n['activeMeasurementTemplates']) === array(), $n);
	$r = del($OWN, array('n1', 'r1', 'not-there'));
	$n = now_();
	check('a note and a rock template', $r[1]['removed'] === 2 && ids($n['notes']['templates']) === array() && ids($n['notes']['active']) === array() && ids($n['plutonic']['templates']) === array('r2'), array($r, $n));
	check('listed', count(array_filter(call($OWN, 'GET', "projectDeletions/$PID")[1]['deletions'], function ($d) { return $d['type'] === 'template'; })) === 4);

	echo "\n== Brought back\n";
	$r = del($OWN, array('b'), 'restored');
	call($OWN, 'POST', 'project', project(full()));
	$n = now_();
	check('restored, the next upload brings it', $r[0] === 200 && in_array('b', ids($n['measurementTemplates'])) && !in_array('r1', ids($n['plutonic']['templates'])), array($r, $n));

	echo "\n== Who may\n";
	$db->prepare_query("insert into collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, disabled) values ($1,$2,$3,'edit','t','f')", array($PID, $OWN, $MATE));
	$r = del($MATE, array('a'));
	check('a collaborator is refused, nothing changes', $r[0] === 200 && $r[1]['recorded'] === 0 && count($r[1]['refused']) === 1 && in_array('a', ids(now_()['measurementTemplates'])), $r);
	$mine = project(array('measurementTemplates' => array(t('n-mate')), 'activeMeasurementTemplates' => array()));
	del($OWN, array('n-mate'));
	call($MATE, 'POST', 'project', $mine);
	check("a collaborator's upload does not bring a deleted one back", !in_array('n-mate', ids(now_()['measurementTemplates'])), now_());
	$r = del($STRANGER, array('a'));
	check('a stranger gets 404', $r[0] === 404, $r);
	$r = del($OWN, array(''));
	check('no id: 400', $r[0] === 400, $r);

	echo "\n== A project without templates\n";
	$neodb->query("MATCH (p:Project) WHERE p.userpkey = $OWN DETACH DELETE p");
	$p = project(null); unset($p['templates']);
	call($OWN, 'POST', 'project', $p);
	$r = del($OWN, array('zz'));
	check('a delete is recorded and nothing breaks', $r[0] === 200 && $r[1]['recorded'] === 1 && $r[1]['removed'] === 0, $r);
} finally {
	cleanup();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
