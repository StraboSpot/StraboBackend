<?php
/**
 * File: member_projects_test.php
 * Description: Members' own projects in a research group: who may add one, what
 *              the Add form says, who has access, and that the project's owner
 *              and the group's owner both set a person's level on it, with who
 *              set it and when.
 *
 *              Usage:
 *                docker exec strabo-php timeout 900 php /srv/app/www/tests/researchgroups/member_projects_test.php
 *
 *              Uses the fixture accounts of tests/collaboration/setup_test_data.php.
 *              Everything it makes is named "mptest-..." and deleted before and
 *              after the run. Exits non-zero on any failure.
 */

require_once '/srv/app/www/includes/config.inc.php';
require_once '/srv/app/www/db.php';
require_once '/srv/app/www/neodb.php';
require_once '/srv/app/www/includes/UUID.php';
require_once '/srv/app/www/experimental/lib/exp_samples.php';
require_once '/srv/app/www/experimental/lib/sample_sync.php';
require_once '/srv/app/www/samplesdb/lib/sample_public.php';

$PREFIX = 'mptest-';
$failures = array();
$sessionFiles = array();
function check($label, $cond, $detail = null) {
	global $failures;
	echo ($cond ? '  PASS' : '  FAIL') . "  $label" . (!$cond && $detail !== null ? "  -> $detail" : '') . "\n";
	if (!$cond) $failures[] = $label;
}
function section($name) { echo "\n== $name\n"; }
function forgeSession($pkey, $email) {
	global $sessionFiles;
	$sid = substr(bin2hex(random_bytes(16)), 0, 26);
	$path = '/var/lib/php/sessions/sess_' . $sid;
	file_put_contents($path, 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';username|s:' . strlen($email) . ':"' . $email
		. '";credentials|s:0:"";LAST_ACTIVITY|i:' . time() . ';');
	chmod($path, 0600); @chown($path, 'www-data'); @chgrp($path, 'www-data');
	$sessionFiles[] = $path;
	return $sid;
}
function page($method, $path, $sid, $json = null, $form = null) {
	$ch = curl_init('http://localhost' . $path);
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 120,
		CURLOPT_HTTPHEADER => array('Cookie: PHPSESSID=' . $sid, 'Content-Type: application/json'));
	if ($json !== null) $o[CURLOPT_POSTFIELDS] = json_encode($json);
	if ($form !== null) {
		$o[CURLOPT_POSTFIELDS] = http_build_query($form);
		$o[CURLOPT_HTTPHEADER] = array('Cookie: PHPSESSID=' . $sid);
	}
	curl_setopt_array($ch, $o);
	$body = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	return array('code' => $code, 'body' => $body, 'json' => json_decode($body, true));
}
function cleanup() {
	global $db, $PREFIX, $U;
	$db->prepare_query("DELETE FROM strabogroups.groups WHERE name LIKE $1", array($PREFIX . '%'));
	foreach ((array)$db->get_results_prepared("SELECT pkey, userpkey FROM straboexp.project WHERE name LIKE $1", array($PREFIX . '%')) as $p) {
		foreach ($U as $u) {
			if ($u['pkey'] === (int)$p->userpkey) {
				page('POST', '/experimental/api/delete_project.php?id=' . (int)$p->pkey, forgeSession($u['pkey'], $u['email']));
			}
		}
	}
	$db->prepare_query("DELETE FROM straboexp.versions WHERE projectname LIKE $1", array($PREFIX . '%'));
	$db->prepare_query("DELETE FROM straboexp.project WHERE name LIKE $1", array($PREFIX . '%'));
	$db->get_var("DELETE FROM straboexp.collaborators c WHERE NOT EXISTS (SELECT 1 FROM straboexp.project p WHERE p.uuid = c.project_uuid)");
	$db->prepare_query("DELETE FROM strabosamples.samples WHERE name LIKE $1", array($PREFIX . '%'));
	$db->prepare_query("DELETE FROM strabosearch.item_hit WHERE item_type = 'sample' AND sample_name LIKE $1", array($PREFIX . '%'));
}

$db->get_var('SELECT 1');
$U = array();
foreach (array('owner' => 'owner@test.strabospot.org', 'editor' => 'editor@test.strabospot.org', 'contributor' => 'e2e.ana@test.strabospot.org',
               'viewer' => 'readonly@test.strabospot.org', 'outsider' => 'outsider@test.strabospot.org') as $k => $email) {
	$pkey = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1 AND deleted = false", array($email));
	if ($pkey <= 0) { fwrite(STDERR, "Missing fixture user $email\n"); exit(2); }
	$U[$k] = array('pkey' => $pkey, 'email' => $email);
}
$P = array(); $S = array();
foreach ($U as $k => $u) { $P[$k] = $u['pkey']; $S[$k] = forgeSession($u['pkey'], $u['email']); }
cleanup();
$run = substr(bin2hex(random_bytes(4)), 0, 8);
$rg = new MsDb($db);
$uuidGen = new UUID();
$API = '/experimental/api';

$refused = function ($fn) { try { $fn(); } catch (RgError $e) { return $e->errorCode; } return null; };
$newProject = function ($who, $name) use ($S, $API, $PREFIX, $run) {
	$r = page('POST', "$API/save_project.php", $S[$who], array('name' => "$PREFIX$name $run", 'description' => ''));
	return array((int)$r['json']['pkey'], $r['json']['uuid']);
};
$role = function ($who, $proj) use ($S, $API) {
	$r = page('GET', "$API/get_project.php?id=$proj", $S[$who]);
	return $r['code'] === 200 ? $r['json']['role'] : $r['code'];
};
$gpid = function ($uuid) use ($db) { return (int)$db->get_var_prepared("SELECT id FROM strabogroups.projects WHERE project_id = $1", array($uuid)); };
$csrf = function ($who) use ($S) {
	return preg_match('/name="csrf" value="([0-9a-f]{64})"/', page('GET', '/my_research_groups', $S[$who])['body'], $m) ? $m[1] : '';
};
$plain = function ($html) { return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES))); };

try {
	section('Setup');
	$gid = (int)RgGroups::create($rg, $P['owner'], "{$PREFIX}Lab $run");
	foreach (array('editor' => 'editor', 'contributor' => 'contributor', 'viewer' => 'viewer') as $who => $r) {
		RgGroups::invite($rg, $P['owner'], $gid, $U[$who]['email'], $r);
		RgGroups::accept($rg, $P[$who], $gid, $db->get_var_prepared("SELECT invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($gid, $P[$who])));
	}
	RgGroups::invite($rg, $P['owner'], $gid, $U['outsider']['email'], 'viewer');
	$pk = array(); $uu = array();
	foreach (array('owner', 'editor', 'contributor', 'viewer') as $who) list($pk[$who], $uu[$who]) = $newProject($who, "$who project");
	list($pk2, $uu2) = $newProject('editor', 'second project');
	$E = (int)page('POST', "$API/save_experiment.php", $S['contributor'], array('project_pkey' => $pk['contributor'], 'experiment_id' => 'C1', 'data' => array('experiment' => array('id' => 'C1', 'title' => 'C1'))))['json']['pkey'];
	check('a group, an invited person, a project each, an experiment', $gid > 0 && count(array_filter($pk)) === 4 && $pk2 > 0 && $E > 0);

	section('The Add form');
	$b = $plain(page('GET', "/research_group?g=$gid", $S['contributor'])['body']);
	check('a contributor gets it, with what they agree to', strpos($b, 'Add your project to this group') !== false
		&& strpos($b, 'Everyone in the group gets access at their group role, including people who join later. The group\'s owner and managers can edit everything in it.') !== false
		&& strpos($b, 'In a StraboExperimental project, group members can also see the samples used in it and link them to their own work in the group.') !== false
		&& strpos($b, 'You still own the project. Only you can make it public or delete it, and it has to leave the group before you can delete it.') !== false
		&& strpos($b, 'If you leave the group or are removed, the group keeps a copy of this project, owned by the group\'s owner. You keep your original.') !== false);
	check('it counts the others by role', strpos($b, 'People with access right now: the group\'s owner, 1 Editor and 1 Viewer. 1 more person has been invited.') !== false);
	check('it offers only their own projects', strpos($b, "contributor project $run") !== false && strpos($b, "editor project $run") === false);
	$b = $plain(page('GET', "/research_group?g=$gid", $S['owner'])['body']);
	check('the group\'s owner: no word about leaving', strpos($b, 'People with access right now: 1 Editor, 1 Contributor and 1 Viewer.') !== false && strpos($b, 'the group keeps a copy') === false && strpos($b, 'The group\'s managers can edit everything') !== false);
	$b = page('GET', "/research_group?g=$gid", $S['viewer'])['body'];
	check('a viewer gets no form', strpos($b, 'Add your project') === false && strpos($b, 'add_project') === false && strpos($b, 'Everyone in the group except Viewers') !== false);

	section('Adding');
	$C = array(); foreach (array('owner', 'editor', 'contributor', 'viewer') as $who) $C[$who] = $csrf($who);
	$post = function ($who, $fields) use ($S, $C, $gid) { return page('POST', '/research_group_action', $S[$who], null, $fields + array('gid' => $gid, 'csrf' => $C[$who])); };
	$post('viewer', array('action' => 'add_project', 'project_id' => $uu['viewer']));
	check('a viewer cannot, with the form either', $gpid($uu['viewer']) === 0 && $refused(function () use ($rg, $P, $gid, $uu) { RgProjects::add($rg, $P['viewer'], $gid, 'experimental', $uu['viewer']); }) === 'forbidden');
	$post('contributor', array('action' => 'add_project', 'project_id' => $uu['editor']));
	check('nobody adds someone else\'s project', $gpid($uu['editor']) === 0);
	$post('contributor', array('action' => 'add_project', 'project_id' => $uu['contributor']));
	$post('editor', array('action' => 'add_project', 'project_id' => $uu['editor']));
	$post('owner', array('action' => 'add_project', 'project_id' => $uu['owner']));
	check('a contributor and an editor add theirs from the page', $gpid($uu['contributor']) > 0 && $gpid($uu['editor']) > 0 && $gpid($uu['owner']) > 0);
	check('it stays theirs', page('GET', "$API/get_project.php?id={$pk['contributor']}", $S['contributor'])['json']['is_owner'] === true);
	check('the others are in at their group role, the owner as editor', $role('owner', $pk['contributor']) === 'editor' && $role('editor', $pk['contributor']) === 'editor'
		&& $role('viewer', $pk['contributor']) === 'viewer' && $role('contributor', $pk['editor']) === 'contributor');
	check('an invited person and a project not added: nothing', $role('outsider', $pk['contributor']) === 404 && $role('owner', $pk2) === 404);

	section('Levels on one project: its owner and the group\'s owner');
	$gC = $gpid($uu['contributor']); $gE = $gpid($uu['editor']); $gO = $gpid($uu['owner']);
	$set = function ($me, $gp, $who, $access) use ($rg, $P, $gid) { return RgProjects::setAccess($rg, $P[$me], $gid, $gp, $P[$who], $access); };
	$today = date('M d, Y', strtotime($db->get_var("SELECT now()::text")));
	$a = $set('contributor', $gC, 'editor', 'viewer');
	check('a contributor sets it on their own project', $role('editor', $pk['contributor']) === 'viewer' && $a['note'] === "Set by you, $today", $a['note']);
	$a = $set('owner', $gC, 'editor', 'contributor');
	check('the group owner changes it: the latest counts', $role('editor', $pk['contributor']) === 'contributor');
	$n = function ($who, $uuid) use ($rg, $P, $gid) {
		foreach (RgProjects::listing($rg, RgGroups::group($rg, $gid, $P[$who]), $P[$who]) as $x) if ($x['projectId'] === $uuid) return $x;
	};
	$x = $n('contributor', $uu['contributor']);
	check('the project\'s owner sees who set it and when', $x['exceptions'] === array($P['editor'] => 'contributor') && $x['setNotes'] === array($P['editor'] => "Set by Test Owner, $today"), json_encode($x['setNotes']));
	$at = $db->get_var_prepared("SELECT set_at FROM strabogroups.project_access WHERE group_project_id = $1", array($gC));
	$set('contributor', $gC, 'editor', 'contributor');
	check('choosing what already holds changes nothing, and not who set it', $db->get_var_prepared("SELECT set_at FROM strabogroups.project_access WHERE group_project_id = $1", array($gC)) === $at && $n('contributor', $uu['contributor'])['setNotes'] === array($P['editor'] => "Set by Test Owner, $today"));
	$set('owner', $gC, 'editor', 'default');
	$x = $n('contributor', $uu['contributor']);
	check('back to the group role says so too, and is no exception', $role('editor', $pk['contributor']) === 'editor' && $x['exceptions'] === array() && $x['setNotes'] === array($P['editor'] => "Set back to the group role by Test Owner, $today")
		&& RgProjects::exceptionCounts($rg, $gid) === array() && RgProjects::setCount($rg, $gC) === 0);
	RgGroups::changeRole($rg, $P['owner'], $gid, $P['editor'], 'contributor');
	check('and it follows a later change of the group role', $role('editor', $pk['contributor']) === 'contributor');
	RgGroups::changeRole($rg, $P['owner'], $gid, $P['editor'], 'editor');
	check('not set on the project\'s own owner', $refused(function () use ($set, $gC) { $set('owner', $gC, 'contributor', 'viewer'); }) === 'forbidden' && $refused(function () use ($set, $gC) { $set('contributor', $gC, 'contributor', 'viewer'); }) === 'forbidden');
	check('nor on the group\'s owner', $refused(function () use ($set, $gC) { $set('contributor', $gC, 'owner', 'none'); }) === 'forbidden');
	check('nobody else sets it', $refused(function () use ($set, $gC) { $set('editor', $gC, 'viewer', 'editor'); }) === 'forbidden' && $refused(function () use ($set, $gO) { $set('contributor', $gO, 'viewer', 'editor'); }) === 'forbidden');
	check('someone else sees no levels', $n('editor', $uu['contributor'])['canSetLevels'] === false && $n('editor', $uu['contributor'])['setNotes'] === array());
	$set('contributor', $gC, 'viewer', 'none');
	check('hidden from one person', $role('viewer', $pk['contributor']) === 404 && $n('viewer', $uu['contributor']) === null && $n('owner', $uu['contributor'])['exceptions'] === array($P['viewer'] => 'none'));

	section('The page');
	$b = page('GET', "/research_group?g=$gid", $S['owner'])['body'];
	check('the group\'s owner has the levels on all three projects', substr_count($b, 'Who can do what in this project') === 3 && strpos($b, "Set by Ana Ruiz, $today") !== false);
	check('each without the project\'s own owner', strpos($b, "aria-label=\"What Ana Ruiz can do in {$PREFIX}contributor project $run\"") === false && strpos($b, "aria-label=\"What Ana Ruiz can do in {$PREFIX}editor project $run\"") !== false);
	$b = page('GET', "/research_group?g=$gid", $S['contributor'])['body'];
	check('a contributor has them on their own, and can take it out', substr_count($b, 'Who can do what in this project') === 1 && substr_count($b, 'Take Out of Group</button>') === 1 && strpos($b, 'You and the group\'s owner can set these.') !== false);
	check('leaving warns about the project', strpos($b, 'The group keeps a copy of the project you added, owned by the group') !== false && strpos(page('GET', "/research_group?g=$gid", $S['viewer'])['body'], 'keeps a copy of the project you added') === false);
	$r = $post('owner', array('action' => 'access', 'gpid' => $gC, 'pkey' => $P['viewer'], 'access' => 'editor', 'ajax' => '1'));
	check('the picker answers who set it', $r['json']['ok'] === true && $r['json']['note'] === "Set by you, $today" && $r['json']['setHere'] === 1, $r['body']);

	section('Out of the group again');
	check('an editor cannot take out a contributor\'s project', $refused(function () use ($rg, $P, $gid, $gC) { RgProjects::remove($rg, $P['editor'], $gid, $gC); }) === 'forbidden');
	RgGroups::changeRole($rg, $P['owner'], $gid, $P['editor'], 'viewer');
	check('someone who became a viewer keeps their project in, and may take it out', $role('contributor', $pk['editor']) === 'contributor' && RgProjects::remove($rg, $P['editor'], $gid, $gE) !== '' && $role('contributor', $pk['editor']) === 404);
	check('and cannot add it again', $refused(function () use ($rg, $P, $gid, $uu) { RgProjects::add($rg, $P['editor'], $gid, 'experimental', $uu['editor']); }) === 'forbidden');
} finally {
	cleanup();
	foreach ($sessionFiles as $f) @unlink($f);
}
echo "\n" . (count($failures) === 0 ? 'ALL PASS' : count($failures) . ' FAILED: ' . implode('; ', $failures)) . "\n";
exit(count($failures) === 0 ? 0 : 1);
