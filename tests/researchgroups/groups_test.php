<?php
/**
 * File: groups_test.php
 * Description: Research Groups step 1: the rules in RgGroups (who may invite,
 *              change roles, remove, leave, rename and delete) and the
 *              website pages (my_research_groups.php, research_group.php,
 *              research_group_action.php).
 *
 *              Usage:
 *                docker exec strabo-php timeout 600 php /srv/app/www/tests/researchgroups/groups_test.php
 *
 *              Uses the fixture accounts of tests/collaboration/setup_test_data.php
 *              (their mail goes to the mail log file, never out). Logs in by
 *              writing PHP session files (removed afterwards). Groups are
 *              named "rgtest-..." and deleted before and after the run.
 *              Exits non-zero on any failure.
 */

require_once '/srv/app/www/includes/config.inc.php';
require_once '/srv/app/www/db.php';
require_once '/srv/app/www/researchgroups/lib/RgGroups.php';

$PREFIX = 'rgtest-';
$failures = array();
$sessionFiles = array();
function check($label, $cond, $detail = null) {
	global $failures;
	echo ($cond ? '  PASS' : '  FAIL') . "  $label" . (!$cond && $detail !== null ? "  -> $detail" : '') . "\n";
	if (!$cond) {
		$failures[] = $label;
	}
}
function section($name) {
	echo "\n== $name\n";
}
function cleanup() {
	global $db, $PREFIX;
	$db->prepare_query("DELETE FROM strabogroups.groups WHERE name LIKE $1", array($PREFIX . '%'));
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
/** Website request with a session cookie; $form = POST fields. Returns code, body, location. */
function page($method, $path, $sid, $form = null) {
	$ch = curl_init('http://localhost' . $path);
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 60,
		CURLOPT_HTTPHEADER => array('Cookie: PHPSESSID=' . $sid));
	if ($form !== null) {
		$o[CURLOPT_POSTFIELDS] = http_build_query($form);
	}
	curl_setopt_array($ch, $o);
	$raw = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	curl_close($ch);
	$headers = substr($raw, 0, $hs);
	return array('code' => $code, 'body' => substr($raw, $hs),
		'location' => preg_match('/^Location:\s*(\S+)/mi', $headers, $m) ? $m[1] : '');
}
/** The error code a call throws, or null. */
function refused($fn) {
	try {
		$fn();
	} catch (RgError $e) {
		return $e->errorCode;
	}
	return null;
}
function memberOf($db, $gid, $pkey) {
	$r = $db->get_row_prepared("SELECT role, state, invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($gid, $pkey));
	return $r ? $r : (object)array('role' => null, 'state' => null, 'invite_token' => null);
}
/** The form secret of a logged-in session, read from a page. */
function csrfOf($sid) {
	return preg_match('/name="csrf" value="([0-9a-f]{64})"/', page('GET', '/my_research_groups', $sid)['body'], $m) ? $m[1] : '';
}

$db->get_var('SELECT 1');
$U = array();
foreach (array('owner' => 'owner@test.strabospot.org', 'manager' => 'e2e.ana@test.strabospot.org',
               'manager2' => 'e2e.ben@test.strabospot.org', 'editor' => 'editor@test.strabospot.org',
               'viewer' => 'readonly@test.strabospot.org', 'outsider' => 'outsider@test.strabospot.org') as $k => $email) {
	$pkey = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1 AND deleted = false", array($email));
	if ($pkey <= 0) {
		fwrite(STDERR, "Missing fixture user $email (run tests/collaboration/setup_test_data.php)\n");
		exit(2);
	}
	$U[$k] = array('pkey' => $pkey, 'email' => $email);
}
$P = array();
foreach ($U as $k => $u) {
	$P[$k] = $u['pkey'];
}

cleanup();
$run = substr(bin2hex(random_bytes(4)), 0, 8);
$rg = new MsDb($db);

try {
	// ------------------------------------------------------------ the rules
	section('Create');
	$G = RgGroups::create($rg, $P['owner'], "  {$PREFIX}Rock   Lab $run ", ' A lab. ');
	$g = RgGroups::group($rg, $G, $P['owner']);
	check('the maker is the owner, name and description tidied', $g['role'] === 'owner' && $g['name'] === "{$PREFIX}Rock Lab $run"
		&& $g['description'] === 'A lab.' && $g['owner_pkey'] === $P['owner']);
	check('an empty name is refused', refused(function () use ($rg, $P) { RgGroups::create($rg, $P['owner'], '   '); }) === 'bad_request');
	check('a name that is too long is refused', refused(function () use ($rg, $P, $PREFIX) {
		RgGroups::create($rg, $P['owner'], $PREFIX . str_repeat('x', RgGroups::NAME_MAX)); }) === 'bad_request');
	check('a stranger cannot see the group', refused(function () use ($rg, $G, $P) { RgGroups::group($rg, $G, $P['outsider']); }) === 'not_found');

	section('Invite, accept, decline');
	$r = RgGroups::invite($rg, $P['owner'], $G, strtoupper($U['manager']['email']), 'manager');
	check('owner invites a manager (address in capitals)', $r['status'] === 'invited' && $r['emailed'] === true
		&& memberOf($db, $G, $P['manager'])->state === 'invited', json_encode($r));
	RgGroups::invite($rg, $P['owner'], $G, $U['editor']['email'], 'editor');
	RgGroups::invite($rg, $P['owner'], $G, $U['viewer']['email'], 'viewer');
	check('no account -> no_account', refused(function () use ($rg, $G, $P) {
		RgGroups::invite($rg, $P['owner'], $G, 'nobody-here@test.strabospot.org', 'viewer'); }) === 'no_account');
	check('inviting yourself is refused', refused(function () use ($rg, $G, $P, $U) {
		RgGroups::invite($rg, $P['owner'], $G, $U['owner']['email'], 'viewer'); }) === 'self');
	check('owner is not a role to give', refused(function () use ($rg, $G, $P, $U) {
		RgGroups::invite($rg, $P['owner'], $G, $U['outsider']['email'], 'owner'); }) === 'bad_request');
	check('an invited person cannot see the group yet', refused(function () use ($rg, $G, $P) { RgGroups::group($rg, $G, $P['editor']); }) === 'not_found');
	$inv = RgGroups::myInvitations($rg, $P['editor']);
	check('the invitation is listed with role and inviter', count($inv) === 1 && $inv[0]['id'] === $G && $inv[0]['role'] === 'editor'
		&& $inv[0]['invitedBy']['email'] === $U['owner']['email']);
	check('a wrong token is refused', refused(function () use ($rg, $G, $P) { RgGroups::accept($rg, $P['editor'], $G, 'wrong'); }) === 'closed');
	check('someone else cannot use the token', refused(function () use ($rg, $G, $P, $inv) {
		RgGroups::accept($rg, $P['outsider'], $G, $inv[0]['token']); }) === 'closed');
	$a = RgGroups::accept($rg, $P['editor'], $G, $inv[0]['token']);
	check('accept -> active member', $a['role'] === 'editor' && memberOf($db, $G, $P['editor'])->state === 'active');
	check('the token works once', refused(function () use ($rg, $G, $P, $inv) { RgGroups::accept($rg, $P['editor'], $G, $inv[0]['token']); }) === 'closed');
	RgGroups::accept($rg, $P['manager'], $G, memberOf($db, $G, $P['manager'])->invite_token);
	RgGroups::decline($rg, $P['viewer'], $G, memberOf($db, $G, $P['viewer'])->invite_token);
	check('decline -> declined', memberOf($db, $G, $P['viewer'])->state === 'declined');
	check('an active member cannot be invited again', refused(function () use ($rg, $G, $P, $U) {
		RgGroups::invite($rg, $P['owner'], $G, $U['editor']['email'], 'viewer'); }) === 'already_member');
	$r = RgGroups::invite($rg, $P['owner'], $G, $U['viewer']['email'], 'viewer');
	check('someone who declined can be invited again', $r['status'] === 'invited' && memberOf($db, $G, $P['viewer'])->state === 'invited');
	$r = RgGroups::invite($rg, $P['owner'], $G, $U['viewer']['email'], 'contributor');
	check('a pending invitation is sent again with the new role', $r['status'] === 'reinvited' && memberOf($db, $G, $P['viewer'])->role === 'contributor');
	RgGroups::accept($rg, $P['viewer'], $G, memberOf($db, $G, $P['viewer'])->invite_token);

	section('What each role may do');
	check('an editor cannot invite', refused(function () use ($rg, $G, $P, $U) {
		RgGroups::invite($rg, $P['editor'], $G, $U['outsider']['email'], 'viewer'); }) === 'forbidden');
	check('an editor cannot change a role', refused(function () use ($rg, $G, $P) {
		RgGroups::changeRole($rg, $P['editor'], $G, $P['viewer'], 'editor'); }) === 'forbidden');
	check('an editor cannot remove', refused(function () use ($rg, $G, $P) {
		RgGroups::remove($rg, $P['editor'], $G, $P['viewer']); }) === 'forbidden');
	check('an editor cannot rename or delete', refused(function () use ($rg, $G, $P) { RgGroups::rename($rg, $P['editor'], $G, 'x', ''); }) === 'forbidden'
		&& refused(function () use ($rg, $G, $P) { RgGroups::delete($rg, $P['editor'], $G); }) === 'forbidden');
	check('a manager cannot rename or delete', refused(function () use ($rg, $G, $P) { RgGroups::rename($rg, $P['manager'], $G, 'x', ''); }) === 'forbidden'
		&& refused(function () use ($rg, $G, $P) { RgGroups::delete($rg, $P['manager'], $G); }) === 'forbidden');
	check('a manager cannot name a manager by invitation', refused(function () use ($rg, $G, $P, $U) {
		RgGroups::invite($rg, $P['manager'], $G, $U['outsider']['email'], 'manager'); }) === 'forbidden');
	check('a manager cannot name a manager by role change', refused(function () use ($rg, $G, $P) {
		RgGroups::changeRole($rg, $P['manager'], $G, $P['editor'], 'manager'); }) === 'forbidden');
	check('a manager cannot change or remove the owner', refused(function () use ($rg, $G, $P) {
		RgGroups::changeRole($rg, $P['manager'], $G, $P['owner'], 'viewer'); }) === 'forbidden'
		&& refused(function () use ($rg, $G, $P) { RgGroups::remove($rg, $P['manager'], $G, $P['owner']); }) === 'forbidden');
	RgGroups::invite($rg, $P['owner'], $G, $U['manager2']['email'], 'manager');
	check('a manager cannot change a pending manager invitation', refused(function () use ($rg, $G, $P, $U) {
		RgGroups::invite($rg, $P['manager'], $G, $U['manager2']['email'], 'viewer'); }) === 'forbidden'
		&& refused(function () use ($rg, $G, $P) { RgGroups::remove($rg, $P['manager'], $G, $P['manager2']); }) === 'forbidden');
	RgGroups::accept($rg, $P['manager2'], $G, memberOf($db, $G, $P['manager2'])->invite_token);
	check('a manager cannot change or remove another manager', refused(function () use ($rg, $G, $P) {
		RgGroups::changeRole($rg, $P['manager'], $G, $P['manager2'], 'viewer'); }) === 'forbidden'
		&& refused(function () use ($rg, $G, $P) { RgGroups::remove($rg, $P['manager'], $G, $P['manager2']); }) === 'forbidden');
	$m = RgGroups::changeRole($rg, $P['manager'], $G, $P['viewer'], 'viewer');
	check('a manager changes a member\'s level', $m['role'] === 'viewer' && memberOf($db, $G, $P['viewer'])->role === 'viewer');
	$r = RgGroups::invite($rg, $P['manager'], $G, $U['outsider']['email'], 'contributor');
	check('a manager invites', $r['status'] === 'invited' && memberOf($db, $G, $P['outsider'])->role === 'contributor');
	check('a manager withdraws an invitation', RgGroups::remove($rg, $P['manager'], $G, $P['outsider']) === 'invited'
		&& memberOf($db, $G, $P['outsider'])->state === 'removed');
	check('the withdrawn invitation cannot be accepted', count(RgGroups::myInvitations($rg, $P['outsider'])) === 0);
	check('the owner cannot be changed or removed by the owner', refused(function () use ($rg, $G, $P) {
		RgGroups::changeRole($rg, $P['owner'], $G, $P['owner'], 'editor'); }) === 'forbidden'
		&& refused(function () use ($rg, $G, $P) { RgGroups::remove($rg, $P['owner'], $G, $P['owner']); }) === 'forbidden');
	check('the owner cannot leave', refused(function () use ($rg, $G, $P) { RgGroups::leave($rg, $P['owner'], $G); }) === 'owner');
	check('changing someone who is not in the group -> not_found', refused(function () use ($rg, $G, $P) {
		RgGroups::changeRole($rg, $P['owner'], $G, $P['outsider'], 'editor'); }) === 'not_found');

	section('Lists');
	$list = RgGroups::members($rg, RgGroups::group($rg, $G, $P['owner']));
	$by = array();
	foreach ($list as $m) {
		$by[$m['user']['pkey']] = $m;
	}
	check('owner first, then managers', $list[0]['role'] === 'owner' && $list[1]['role'] === 'manager' && $list[2]['role'] === 'manager');
	check('the owner may give any role but owner, and to anyone but the owner', $by[$P['manager']]['canChange'] === array('manager', 'editor', 'contributor', 'viewer')
		&& $by[$P['manager']]['canRemove'] === true && $by[$P['owner']]['canChange'] === array() && $by[$P['owner']]['canRemove'] === false);
	$list = RgGroups::members($rg, RgGroups::group($rg, $G, $P['manager']));
	$by = array();
	foreach ($list as $m) {
		$by[$m['user']['pkey']] = $m;
	}
	check('a manager may change members but not managers', $by[$P['editor']]['canChange'] === RgGroups::LEVELS && $by[$P['editor']]['canRemove'] === true
		&& $by[$P['manager2']]['canChange'] === array() && $by[$P['manager2']]['canRemove'] === false);
	$list = RgGroups::members($rg, RgGroups::group($rg, $G, $P['editor']));
	check('an editor sees the list and can change nobody', count($list) === 5 && count(array_filter($list, function ($m) {
		return count($m['canChange']) > 0 || $m['canRemove']; })) === 0);
	$mine = RgGroups::myGroups($rg, $P['editor']);
	$mine = array_values(array_filter($mine, function ($x) use ($G) { return $x['id'] === $G; }));
	check('My groups: role, owner, counts', count($mine) === 1 && $mine[0]['role'] === 'editor' && $mine[0]['owner']['pkey'] === $P['owner']
		&& $mine[0]['memberCount'] === 5 && $mine[0]['projectCount'] === 0, json_encode($mine));

	section('Remove and leave');
	// A project added by manager2 and a per-project level of the viewer (step 2 writes these through its own functions)
	$db->prepare_query("INSERT INTO strabogroups.projects (group_id, app, project_id, added_by) VALUES ($1, 'experimental', $2, $3)",
		array($G, 'rgtest-' . $run . '-a', $P['manager2']));
	$db->prepare_query("INSERT INTO strabogroups.projects (group_id, app, project_id, added_by) VALUES ($1, 'experimental', $2, $3)",
		array($G, 'rgtest-' . $run . '-b', $P['owner']));
	$ownerProject = (int)$db->get_var_prepared("SELECT id FROM strabogroups.projects WHERE group_id = $1 AND added_by = $2", array($G, $P['owner']));
	$db->prepare_query("INSERT INTO strabogroups.project_access (group_project_id, user_pkey, access, set_by) VALUES ($1, $2, 'none', $3)",
		array($ownerProject, $P['viewer'], $P['owner']));
	RgGroups::leave($rg, $P['manager2'], $G);
	check('a manager leaves', memberOf($db, $G, $P['manager2'])->state === 'left'
		&& refused(function () use ($rg, $G, $P) { RgGroups::group($rg, $G, $P['manager2']); }) === 'not_found');
	check('their projects leave the group with them, the owner\'s stay',
		(int)$db->get_var_prepared("SELECT count(*) FROM strabogroups.projects WHERE group_id = $1", array($G)) === 1
		&& (int)$db->get_var_prepared("SELECT count(*) FROM strabogroups.projects WHERE group_id = $1 AND added_by = $2", array($G, $P['owner'])) === 1);
	check('remove an active member', RgGroups::remove($rg, $P['manager'], $G, $P['viewer']) === 'active' && memberOf($db, $G, $P['viewer'])->state === 'removed');
	check('their per-project levels are cleared',
		(int)$db->get_var_prepared("SELECT count(*) FROM strabogroups.project_access WHERE group_project_id = $1", array($ownerProject)) === 0);
	check('removing them twice -> not_found', refused(function () use ($rg, $G, $P) { RgGroups::remove($rg, $P['manager'], $G, $P['viewer']); }) === 'not_found');
	$r = RgGroups::invite($rg, $P['owner'], $G, $U['viewer']['email'], 'viewer');
	check('a removed member can be invited back', $r['status'] === 'invited' && memberOf($db, $G, $P['viewer'])->state === 'invited');
	check('the owner removes a manager', RgGroups::remove($rg, $P['owner'], $G, $P['manager']) === 'active');

	section('Rename and delete');
	RgGroups::rename($rg, $P['owner'], $G, "{$PREFIX}Ice Lab $run", '');
	check('rename', RgGroups::group($rg, $G, $P['owner'])['name'] === "{$PREFIX}Ice Lab $run");
	RgGroups::delete($rg, $P['owner'], $G);
	check('a deleted group is gone for everyone', refused(function () use ($rg, $G, $P) { RgGroups::group($rg, $G, $P['owner']); }) === 'not_found'
		&& refused(function () use ($rg, $G, $P) { RgGroups::group($rg, $G, $P['editor']); }) === 'not_found');
	check('its open invitation is gone too', count(RgGroups::myInvitations($rg, $P['viewer'])) === 0);
	check('its rows are kept', (int)$db->get_var_prepared("SELECT count(*) FROM strabogroups.members WHERE group_id = $1", array($G)) === 6);

	// --------------------------------------------------------------- website
	$OWNS = forgeSession($P['owner']);
	$MANS = forgeSession($P['manager']);
	$EDIT = forgeSession($P['editor']);
	$OUTS = forgeSession($P['outsider']);
	$action = '/research_group_action';

	section('Website: start a group');
	$r = page('GET', '/my_research_groups', $OWNS);
	check('My Research Groups loads', $r['code'] === 200 && strpos($r['body'], 'Start a research group') !== false, 'HTTP ' . $r['code']);
	check('the menu has the link', strpos($r['body'], '<a href="/my_research_groups">My Research Groups</a>') !== false);
	check('logged out -> not the page', strpos(page('GET', '/my_research_groups', 'nosuchsession')['body'], 'Start a research group') === false);
	$CS = csrfOf($OWNS);
	$name = "{$PREFIX}Web Lab $run";
	$r = page('POST', $action, $OWNS, array('gid' => 0, 'csrf' => 'bad', 'action' => 'create', 'name' => $name));
	check('a form without our secret changes nothing', (int)$db->get_var_prepared("SELECT count(*) FROM strabogroups.groups WHERE name = $1", array($name)) === 0
		&& strpos(page('GET', '/my_research_groups', $OWNS)['body'], 'open too long') !== false);
	$r = page('POST', $action, $OWNS, array('gid' => 0, 'csrf' => $CS, 'action' => 'create', 'name' => $name, 'description' => 'Made by the test'));
	$W = (int)$db->get_var_prepared("SELECT id FROM strabogroups.groups WHERE name = $1", array($name));
	check('create -> the new group\'s page', $W > 0 && $r['location'] === "/research_group?g=$W", $r['location']);
	$body = page('GET', "/research_group?g=$W", $OWNS)['body'];
	check('the group page shows the name, the result once, the owner', strpos($body, htmlspecialchars($name)) !== false
		&& strpos($body, 'The group was created') !== false && strpos($body, 'Test Owner (you)') !== false);
	check('the result shows once', strpos(page('GET', "/research_group?g=$W", $OWNS)['body'], 'The group was created') === false);
	check('GET of the handler does nothing', page('GET', $action, $OWNS)['location'] === '/my_research_groups');
	$r = page('POST', $action, $OWNS, array('gid' => 0, 'csrf' => $CS, 'action' => 'create', 'name' => ' '));
	check('an empty name is refused with a message', $r['location'] === '/my_research_groups'
		&& strpos(page('GET', '/my_research_groups', $OWNS)['body'], 'Please give the group a name.') !== false);

	section('Website: invite');
	$r = page('POST', $action, $OWNS, array('gid' => $W, 'csrf' => $CS, 'action' => 'invite', 'role' => 'manager', 'emails' => $U['manager']['email']));
	page('POST', $action, $OWNS, array('gid' => $W, 'csrf' => $CS, 'action' => 'invite', 'role' => 'contributor',
		'emails' => "Test Editor <{$U['editor']['email']}>; nobody-here@test.strabospot.org\nnot@an@address, {$U['manager']['email']}"));
	$body = page('GET', "/research_group?g=$W", $OWNS)['body'];
	check('a pasted list is reported per address', strpos($body, 'Invited (1)') !== false && strpos($body, 'No StraboSpot account (1)') !== false
		&& strpos($body, 'Could not invite (1)') !== false && strpos($body, 'Invitation sent again (1)') !== false, substr(strip_tags($body), 0, 0));
	check('the editor is invited as Contributor, the manager is now invited as Contributor',
		memberOf($db, $W, $P['editor'])->role === 'contributor' && memberOf($db, $W, $P['manager'])->role === 'contributor');
	page('POST', $action, $OWNS, array('gid' => $W, 'csrf' => $CS, 'action' => 'role', 'pkey' => $P['manager'], 'role' => 'manager'));
	check('role change of a pending invitation', memberOf($db, $W, $P['manager'])->role === 'manager' && memberOf($db, $W, $P['manager'])->state === 'invited');
	check('the owner\'s role picker offers Manager', strpos($body, '<option value="manager"') !== false);
	check('an invited person is sent to the list from the group page', page('GET', "/research_group?g=$W", $EDIT)['location'] === '/my_research_groups');
	check('and told to accept the invitation there, not that the group is missing', strpos($list = page('GET', '/my_research_groups', $EDIT)['body'], 'You are invited to this group.') !== false
		&& strpos($list, 'Research group not found.') === false);
	check('a stranger too, with a message', page('GET', "/research_group?g=$W", $OUTS)['location'] === '/my_research_groups'
		&& strpos(page('GET', '/my_research_groups', $OUTS)['body'], 'Research group not found.') !== false);
	page('POST', $action, $OWNS, array('gid' => $W, 'csrf' => $CS, 'action' => 'invite', 'role' => 'viewer', 'emails' => "Dr. J.Smith jane.example.edu"));
	$body = page('GET', "/research_group?g=$W", $OWNS)['body'];
	check('an address without its @ is named, a person\'s name is not', strpos($body, 'Could not invite (1)') !== false
		&& strpos($body, 'jane.example.edu: This looks like an email address without its @.') !== false);

	section('Website: accept and decline');
	$body = page('GET', '/my_research_groups', $EDIT)['body'];
	check('the invitation is listed with Accept and Decline', strpos($body, 'invited to join the following research groups') !== false
		&& strpos($body, htmlspecialchars($name)) !== false && strpos($body, 'value="accept"') !== false && strpos($body, 'value="decline"') !== false
		&& strpos($body, $U['owner']['email']) !== false);
	$CE = csrfOf($EDIT);
	page('POST', $action, $EDIT, array('gid' => $W, 'csrf' => $CE, 'action' => 'accept', 'token' => 'wrong'));
	check('a wrong token changes nothing and says so', memberOf($db, $W, $P['editor'])->state === 'invited'
		&& strpos(page('GET', '/my_research_groups', $EDIT)['body'], 'This invitation is no longer open.') !== false);
	$r = page('POST', $action, $EDIT, array('gid' => $W, 'csrf' => $CE, 'action' => 'accept', 'token' => memberOf($db, $W, $P['editor'])->invite_token));
	$body = page('GET', '/my_research_groups', $EDIT)['body'];
	check('accept -> member, banner, the group listed', $r['location'] === '/my_research_groups' && memberOf($db, $W, $P['editor'])->state === 'active'
		&& strpos($body, 'You joined') !== false && strpos($body, 'as Contributor') !== false && strpos($body, "/research_group?g=$W") !== false);
	$CM = csrfOf($MANS);
	page('POST', $action, $MANS, array('gid' => $W, 'csrf' => $CM, 'action' => 'decline', 'token' => memberOf($db, $W, $P['manager'])->invite_token));
	check('decline -> declined, banner', memberOf($db, $W, $P['manager'])->state === 'declined'
		&& strpos(page('GET', '/my_research_groups', $MANS)['body'], 'You declined the invitation') !== false);
	$body = page('GET', "/research_group?g=$W", $OWNS)['body'];
	check('the owner sees the declined invitation with Invite again and Clear', strpos($body, 'Declined') !== false
		&& strpos($body, 'Invite again') !== false && strpos($body, '>Clear<') !== false);

	section('Website: a member\'s view');
	$body = page('GET', "/research_group?g=$W", $EDIT)['body'];
	check('a contributor sees the list', strpos($body, 'Test Owner') !== false && strpos($body, 'Test Editor (you)') !== false);
	check('and no forms but Leave', strpos($body, 'Invite people') === false && strpos($body, 'Group settings') === false
		&& strpos($body, 'Delete Group') === false && strpos($body, 'name="action" value="role"') === false
		&& strpos($body, 'Leave Group') !== false && strpos($body, 'Declined') === false);
	page('POST', $action, $EDIT, array('gid' => $W, 'csrf' => $CE, 'action' => 'invite', 'role' => 'viewer', 'emails' => $U['outsider']['email']));
	check('a contributor\'s invite form is refused', memberOf($db, $W, $P['outsider'])->state === null
		&& strpos(page('GET', "/research_group?g=$W", $EDIT)['body'], 'Only the group&#039;s owner and managers can invite people.') !== false);
	page('POST', $action, $EDIT, array('gid' => $W, 'csrf' => $CE, 'action' => 'remove', 'pkey' => $P['owner']));
	page('POST', $action, $EDIT, array('gid' => $W, 'csrf' => $CE, 'action' => 'delete'));
	page('POST', $action, $EDIT, array('gid' => $W, 'csrf' => $CE, 'action' => 'rename', 'name' => 'Taken over'));
	check('nor can they remove the owner, delete or rename', memberOf($db, $W, $P['owner'])->state === 'active'
		&& $db->get_var_prepared("SELECT name FROM strabogroups.groups WHERE id = $1 AND deleted_at IS NULL", array($W)) === $name);

	section('Website: a manager\'s view');
	page('POST', $action, $OWNS, array('gid' => $W, 'csrf' => $CS, 'action' => 'invite', 'role' => 'manager', 'emails' => $U['manager']['email']));
	page('POST', $action, $MANS, array('gid' => $W, 'csrf' => $CM, 'action' => 'accept', 'token' => memberOf($db, $W, $P['manager'])->invite_token));
	$body = page('GET', "/research_group?g=$W", $MANS)['body'];
	check('a manager has the invite form without Manager, and no settings', strpos($body, 'Invite people') !== false
		&& strpos($body, '<option value="manager"') === false && strpos($body, 'Group settings') === false && strpos($body, 'Delete Group') === false
		&& strpos($body, 'Leave Group') !== false);
	page('POST', $action, $MANS, array('gid' => $W, 'csrf' => $CM, 'action' => 'role', 'pkey' => $P['editor'], 'role' => 'editor'));
	check('a manager changes a level', memberOf($db, $W, $P['editor'])->role === 'editor'
		&& strpos(page('GET', "/research_group?g=$W", $MANS)['body'], 'Test Editor is now Editor.') !== false);
	page('POST', $action, $MANS, array('gid' => $W, 'csrf' => $CM, 'action' => 'role', 'pkey' => $P['editor'], 'role' => 'manager'));
	check('a manager cannot name a manager', memberOf($db, $W, $P['editor'])->role === 'editor');

	section('Website: remove, leave, rename, delete');
	page('POST', $action, $MANS, array('gid' => $W, 'csrf' => $CM, 'action' => 'remove', 'pkey' => $P['editor']));
	check('a manager removes a member', memberOf($db, $W, $P['editor'])->state === 'removed');
	check('the removed member loses the page and the list entry', page('GET', "/research_group?g=$W", $EDIT)['location'] === '/my_research_groups'
		&& strpos(page('GET', '/my_research_groups', $EDIT)['body'], "/research_group?g=$W") === false);
	$r = page('POST', $action, $MANS, array('gid' => $W, 'csrf' => $CM, 'action' => 'leave'));
	check('a manager leaves, with a message on the list', $r['location'] === '/my_research_groups' && memberOf($db, $W, $P['manager'])->state === 'left'
		&& strpos(page('GET', '/my_research_groups', $MANS)['body'], 'You left the group') !== false);
	page('POST', $action, $OWNS, array('gid' => $W, 'csrf' => $CS, 'action' => 'leave'));
	check('the owner cannot leave', memberOf($db, $W, $P['owner'])->state === 'active');
	page('GET', '/my_research_groups', $OWNS);
	page('POST', $action, $OWNS, array('gid' => $W, 'csrf' => $CS, 'action' => 'rename', 'name' => "{$PREFIX}Web Lab renamed $run", 'description' => "Two\nlines"));
	$body = page('GET', "/research_group?g=$W", $OWNS)['body'];
	check('rename shows', strpos($body, "Web Lab renamed $run") !== false && strpos($body, 'Saved.') !== false && strpos($body, "Two<br />\nlines") !== false);
	$r = page('POST', $action, $OWNS, array('gid' => $W, 'csrf' => $CS, 'action' => 'delete'));
	$body = page('GET', '/my_research_groups', $OWNS)['body'];
	check('delete -> the list, with a message, the group gone', $r['location'] === '/my_research_groups' && strpos($body, 'was deleted') !== false
		&& strpos($body, "/research_group?g=$W") === false);
	check('a script in a name is shown as text', (function () use ($rg, $P, $PREFIX, $OWNS) {
		$x = RgGroups::create($rg, $P['owner'], $PREFIX . '<script>alert(1)</script>', '<b>bold</b>');
		$b = page('GET', "/research_group?g=$x", $OWNS)['body'] . page('GET', '/my_research_groups', $OWNS)['body'];
		return strpos($b, '<script>alert(1)</script>') === false && strpos($b, '<b>bold</b>') === false && strpos($b, '&lt;script&gt;alert(1)') !== false;
	})());

} finally {
	cleanup();
	foreach ($sessionFiles as $f) {
		@unlink($f);
	}
}

echo "\n" . (count($failures) === 0 ? 'ALL PASSED' : count($failures) . ' FAILED: ' . implode('; ', $failures)) . "\n";
exit(count($failures) === 0 ? 0 : 1);
