<?php
require_once(__DIR__ . '/../lib/safe_rm.php');
/**
 * File: micro_projects_test.php
 * Description: StraboMicro projects in research groups: what can be added, the
 *              member list the group fills in (microsync/lib/MsGroups.php) for
 *              every way a group changes, what the sync API then lets each
 *              person do, the other ways to change the list (refused), the
 *              website pages, and the group's copy (microsync/lib/MsProjectCopy.php):
 *              what it holds, that the original and the group owner's samples
 *              stay untouched, and a copy that fails.
 *
 *              Usage (MICROSYNC_ENABLED must be true in the dev config):
 *                docker exec strabo-php timeout 300 php /srv/app/www/tests/researchgroups/micro_projects_test.php
 *
 *              Fixture accounts from tests/collaboration/setup_test_data.php.
 *              Everything it makes is named "rgmtest-..." and deleted before
 *              and after the run. Exits non-zero on any failure.
 */

$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once '/srv/app/www/includes/config.inc.php';
require_once '/srv/app/www/db.php';
$BASE = 'http://localhost/microsync/v1';
require_once '/srv/app/www/tests/lib/microsync_client.php';
require_once '/srv/app/www/researchgroups/lib/RgGroups.php';
require_once '/srv/app/www/microsync/lib/MsProjectCopy.php';
require_once '/srv/app/www/microsync/lib/MsMembers.php';
require_once '/srv/app/www/microsync/lib/MsJoin.php';
require_once '/srv/app/www/microdb/lib/sync_guard.php';
require_once '/srv/app/www/jwtmicrodb/strabomicroclass.php';

$PREFIX = 'rgmtest-';
$FILES = '/srv/app/www/straboMicroFiles';
$failures = array();
$sessions = array();
function check($label, $cond, $detail = null) {
	global $failures;
	echo ($cond ? '  PASS' : '  FAIL') . "  $label" . (!$cond && $detail !== null ? '  -> ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 700) : '') . "\n";
	if (!$cond) $failures[] = $label;
}
function section($name) { echo "\n== $name\n"; }
function forgeSession($pkey, $email) {
	global $sessions;
	$sid = substr(bin2hex(random_bytes(16)), 0, 26);
	$path = '/var/lib/php/sessions/sess_' . $sid;
	file_put_contents($path, 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';username|s:' . strlen($email) . ':"' . $email
		. '";credentials|s:0:"";LAST_ACTIVITY|i:' . time() . ';');
	chmod($path, 0600); @chown($path, 'www-data'); @chgrp($path, 'www-data');
	$sessions[] = $path;
	return $sid;
}
function page($path, $sid, $form = null) {
	$ch = curl_init('http://localhost' . $path);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HEADER => true,
		CURLOPT_HTTPHEADER => array('Cookie: PHPSESSID=' . $sid)) + ($form === null ? array() : array(CURLOPT_POSTFIELDS => http_build_query($form))));
	$raw = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	return array('code' => $code, 'body' => (string)$raw, 'plain' => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)$raw), ENT_QUOTES))));
}
function cleanup() {
	global $db, $PREFIX, $FILES;
	$like = array($PREFIX . '%');
	foreach ((array)$db->get_results_prepared("SELECT p.id, p.userpkey, p.strabo_id FROM strabomicro.micro_projectmetadata p
		WHERE p.name LIKE $1 OR p.strabo_id LIKE $1 OR p.id::text IN (SELECT copy_project_id FROM strabogroups.project_copies c JOIN strabogroups.groups g ON g.id = c.group_id WHERE c.app = 'micro' AND g.name LIKE $1)", $like) as $p) {
		$sm = new StraboMicro(null, (int)$p->userpkey, $db);
		$sm->deleteProjectRows($p->strabo_id);
		$db->prepare_query("DELETE FROM strabomicro.micro_deleted_projects WHERE project_id = $1", array($p->id));
		$db->prepare_query("DELETE FROM strabomicro.micro_projectmetadata WHERE id = $1", array($p->id));
		$db->prepare_query("DELETE FROM strabogroups.projects WHERE app = 'micro' AND project_id = $1", array((string)$p->id));
		foreach (array("$FILES/" . (int)$p->id, "$FILES/_deleted/" . (int)$p->id) as $dir) {
			if (is_dir($dir)) safe_rm($dir);
		}
	}
	$db->prepare_query("DELETE FROM strabomicro.micro_deleted_projects WHERE strabo_id LIKE $1", $like);
	$db->prepare_query("DELETE FROM strabogroups.project_copies c USING strabogroups.groups g WHERE g.id = c.group_id AND g.name LIKE $1", $like);
	$db->prepare_query("DELETE FROM strabogroups.groups WHERE name LIKE $1", $like);
	$db->prepare_query("DELETE FROM strabosamples.samples WHERE id LIKE $1", $like);
	$db->prepare_query("DELETE FROM strabosamples.samples WHERE name LIKE $1", $like);
}

$db->get_var('SELECT 1');
$P = array(); $T = array(); $S = array(); $E = array();
foreach (array('owner' => 'owner@test.strabospot.org', 'manager' => 'dan.okafor@test.strabospot.org', 'editor' => 'editor@test.strabospot.org',
               'contributor' => 'e2e.ana@test.strabospot.org', 'viewer' => 'readonly@test.strabospot.org', 'late' => 'maya.chen@test.strabospot.org',
               'outsider' => 'outsider@test.strabospot.org') as $k => $email) {
	$P[$k] = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1 AND deleted = false", array($email));
	if ($P[$k] <= 0) { fwrite(STDERR, "Missing fixture user $email\n"); exit(2); }
	$E[$k] = $email; $T[$k] = token($P[$k]); $S[$k] = forgeSession($P[$k], $email);
}
cleanup();
$run = substr(uuid(), 0, 8);
$rg = new MsDb($db);

$refused = function ($fn) { try { $fn(); } catch (RgError $e) { return $e->errorCode; } catch (MsHttpError $e) { return $e->errorCode; } return null; };
$roleOf = function ($pid, $who) use ($rg, $P) {
	$m = $rg->row("SELECT role, state, group_id FROM strabomicro.micro_members WHERE project_id = $1 AND user_pkey = $2", array($pid, $P[$who]));
	return $m === null ? null : ($m['state'] === 'active' ? $m['role'] . ($m['group_id'] === null ? '' : '*') : $m['state'] . ($m['group_id'] === null ? '' : '*'));
};
$roles = function ($pid) use ($roleOf) {
	$out = array();
	foreach (array('owner', 'manager', 'editor', 'contributor', 'viewer', 'late') as $w) $out[] = $roleOf($pid, $w) ?? '-';
	return implode(' ', $out);
};
$push = function ($who, $pid, $changes) use (&$T) {
	$r = req('POST', "/projects/$pid/push", $T[$who], array('pushId' => uuid(), 'clientId' => 'rgm-test', 'changes' => $changes));
	return isset($r['body']['results'][0]) ? implode(',', array_unique(array_map(function ($x) { return $x['status']; }, $r['body']['results']))) : $r['code'] . '/' . ($r['body']['error'] ?? '');
};
$api = function ($method, $path, $who, $body = null) use (&$T) {
	$r = req($method, $path, $T[$who], $body);
	return $r['code'] . (isset($r['body']['error']) ? '/' . $r['body']['error'] : '');
};
$create = function ($type, $id, $parentType, $parentId, $body) {
	return array('op' => 'create', 'type' => $type, 'id' => $id, 'body' => $body) + ($parentType === null ? array() : array('parentType' => $parentType, 'parentId' => $parentId));
};
/** A synced project with a dataset, a sample, a micrograph with an image, a spot and a tag. */
$newProject = function ($who, $name, $ready = true) use (&$T, $PREFIX, $run, $create, $push) {
	$sid = $PREFIX . $name . '-' . $run;
	$r = req('POST', '/projects', $T[$who], array('straboId' => $sid, 'name' => "$PREFIX$name $run"));
	$pid = (int)($r['body']['pid'] ?? 0);
	$ids = array('pid' => $pid, 'sid' => $sid, 'ds' => uuid(), 'sample' => $PREFIX . 'sample-' . uuid(), 'mg' => uuid(), 'spot' => uuid(), 'tag' => uuid());
	$st = $push($who, $pid, array(
		$create('project', $sid, null, null, array('name' => "$PREFIX$name $run", 'notes' => 'project ' . $sid)),
		$create('dataset', $ids['ds'], 'project', $sid, array('name' => 'Dataset one')),
		$create('sample', $ids['sample'], 'dataset', $ids['ds'], array('name' => $PREFIX . 'S1', 'label' => $PREFIX . 'S1', 'sampleID' => $PREFIX . 'S1', 'latitude' => 38, 'longitude' => -95.25)),
		$create('micrograph', $ids['mg'], 'sample', $ids['sample'], array('name' => 'Thin section', 'width' => 10, 'height' => 10, 'scalePixelsPerCentimeter' => 100.0)),
		$create('spot', $ids['spot'], 'micrograph', $ids['mg'], array('name' => 'Spot 1')),
		$create('tag', $ids['tag'], 'project', $sid, array('name' => 'Tag 1')),
	));
	$ids['made'] = $st;
	$sha = upload_blob($pid, $T[$who], "image bytes $sid", 'image');
	$ids['sha'] = $sha;
	$ids['ref'] = set_ref($pid, $T[$who], 'micrograph', $ids['mg'], 'image', $sha);
	if ($ready) req('POST', "/projects/$pid/ready", $T[$who]);
	return $ids;
};
$join = function ($gid, $who, $role) use ($rg, &$P, &$E) {
	RgGroups::invite($rg, $P['owner'], $gid, $E[$who], $role);
	RgGroups::accept($rg, $P[$who], $gid, $rg->val("SELECT invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($gid, $P[$who])));
};
$gpid = function ($pid) use ($rg) { return (int)$rg->val("SELECT id FROM strabogroups.projects WHERE app = 'micro' AND project_id = $1", array((string)$pid)); };
$agree = function () use ($rg, &$mine) { return array_values(array_filter(MsGroups::check($rg), function ($d) use (&$mine) { return in_array($d['pid'], $mine, true); })); };
$copyOf = function ($pid) use ($rg) { return (int)$rg->val("SELECT copy_project_id FROM strabogroups.project_copies WHERE app = 'micro' AND source_project_id = $1 ORDER BY id DESC LIMIT 1", array((string)$pid)); };
/** Everything stored about a project but its own ids and seqs, to compare. $swap: id => id put in its place. */
$content = function ($pid, $swap = array()) use ($rg) {
	$out = array(
		'entities' => $rg->rows("SELECT entity_type, entity_id, parent_type, parent_id, body, child_order, version, created_by, created_at, updated_by, updated_at, deleted_at, deleted_by, deleted_root FROM strabomicro.micro_entities WHERE project_id = $1 ORDER BY created_at, entity_type, body::text", array($pid)),
		'changes' => $rg->rows("SELECT entity_type, entity_id, op, version, changed_paths, before, after, user_pkey, on_behalf_of, at FROM strabomicro.micro_changes WHERE project_id = $1 ORDER BY seq", array($pid)),
		'refs' => $rg->rows("SELECT sha256, entity_type, entity_id, role FROM strabomicro.micro_blob_refs WHERE project_id = $1 ORDER BY 1, 2, 3, 4", array($pid)),
		'blobs' => $rg->rows("SELECT sha256, size, kind, uploaded_by, uploaded_at FROM strabomicro.micro_blobs WHERE project_id = $1 ORDER BY 1", array($pid)));
	return strtr(json_encode($out), $swap);
};
$mine = array();

try {
	section('Setup');
	$A = $newProject('editor', 'alpha');
	$pid = $A['pid'];
	$mine[] = $pid;
	check('a synced project of a member, with an image', $pid > 0 && $A['made'] === 'accepted' && $A['ref']['code'] === 200, array($A['made'], $A['ref']['raw']));
	$G = RgGroups::create($rg, $P['owner'], "{$PREFIX}Lab $run");
	foreach (array('manager', 'editor', 'contributor', 'viewer') as $w) $join($G, $w, $w);
	RgGroups::invite($rg, $P['owner'], $G, $E['late'], 'contributor');

	section('What can be added');
	$N = $newProject('editor', 'notready', false);
	check('not before its first upload is done', $refused(function () use ($rg, $P, $G, $N) { RgProjects::add($rg, $P['editor'], $G, 'micro', (string)$N['pid']); }) === 'not_synced');
	$legacy = (int)$rg->val("INSERT INTO strabomicro.micro_projectmetadata (strabo_id, userpkey, name) VALUES ($1, $2, $3) RETURNING id", array("{$PREFIX}legacy-$run", $P['editor'], "{$PREFIX}legacy $run"));
	check('not one that does not sync', $refused(function () use ($rg, $P, $G, $legacy) { RgProjects::add($rg, $P['editor'], $G, 'micro', (string)$legacy); }) === 'not_synced');
	check('not someone else\'s', $refused(function () use ($rg, $P, $G, $pid) { RgProjects::add($rg, $P['contributor'], $G, 'micro', (string)$pid); }) === 'not_yours');
	foreach (array('0', '-1', 'abc', "$pid ", "1' OR '1'='1", '99999999999999') as $bad) {
		check("not a project: $bad", $refused(function () use ($rg, $P, $G, $bad) { RgProjects::add($rg, $P['editor'], $G, 'micro', $bad); }) === 'not_yours');
	}
	$H = $newProject('editor', 'shared');
	$inv = MsMembers::inviteFor($rg, $P['editor'], $H['pid'], $E['outsider'], 'viewer');
	check('not while someone is invited to it', $refused(function () use ($rg, $P, $G, $H) { RgProjects::add($rg, $P['editor'], $G, 'micro', (string)$H['pid']); }) === 'shared');
	$list = array_column(RgProjects::addable($rg, $P['editor'], 'micro'), null, 'project_id');
	check('the list to choose from marks each of them', isset($list[$pid]) && $list[$pid]['synced'] && !$list[$pid]['shared'] && $list[$H['pid']]['shared'] && !$list[$legacy]['synced'] && !$list[$N['pid']]['synced']);
	$b = page("/research_group?g=$G", $S['editor'])['body'];
	$cannot = strstr($b, 'id="rgAdd-micro"');
	check('the page offers only what can be added, and lists the rest by reason', strpos($b, '<option value="micro:' . $pid . '">') !== false && strpos($b, 'value="micro:' . $H['pid'] . '"') === false && strpos($b, 'value="micro:' . $legacy . '"') === false
		&& preg_match('#Shared with individual collaborators \(\d+\).*?<li>' . "{$PREFIX}shared $run" . '</li>#s', $cannot) === 1 && preg_match('#Not synced \(\d+\).*?<li>' . "{$PREFIX}legacy $run" . '</li>#s', $cannot) === 1);
	preg_match('/name="csrf" value="([0-9a-f]{64})"/', $b, $m);
	page('/research_group_action', $S['editor'], array('gid' => $G, 'csrf' => $m[1], 'action' => 'add_project', 'project' => "micro:$pid"));
	check('added through the page', $gpid($pid) > 0);
	check('not a second time', $refused(function () use ($rg, $P, $G, $pid) { RgProjects::add($rg, $P['editor'], $G, 'micro', (string)$pid); }) === 'in_group');

	section('The member list follows the group');
	check('everyone has their level, the owner stays owner, the invited person waits', $roles($pid) === 'editor* editor* owner contributor* viewer* -', $roles($pid));
	$j = $rg->val("SELECT invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($G, $P['late']));
	RgGroups::accept($rg, $P['late'], $G, $j);
	check('accepting the group is enough', $roleOf($pid, 'late') === 'contributor*');
	RgGroups::changeRole($rg, $P['owner'], $G, $P['late'], 'viewer');
	check('a new role', $roleOf($pid, 'late') === 'viewer*');
	RgProjects::setAccess($rg, $P['editor'], $G, $gpid($pid), $P['late'], 'editor');
	check('a level on this project', $roleOf($pid, 'late') === 'editor*');
	RgProjects::setAccess($rg, $P['editor'], $G, $gpid($pid), $P['late'], 'none');
	check('no access', $roleOf($pid, 'late') === 'removed');
	RgGroups::changeRole($rg, $P['owner'], $G, $P['late'], 'contributor');
	check('no access stays through a change of role', $roleOf($pid, 'late') === 'removed');
	RgProjects::setAccess($rg, $P['editor'], $G, $gpid($pid), $P['late'], 'default');
	check('back to the group role', $roleOf($pid, 'late') === 'contributor*');
	RgGroups::remove($rg, $P['owner'], $G, $P['late'], $c);
	$by = $rg->row("SELECT removed_by FROM strabomicro.micro_members WHERE project_id = $1 AND user_pkey = $2", array($pid, $P['late']));
	check('removed from the group, by its owner; no copy, they added nothing', $roleOf($pid, 'late') === 'removed' && (int)$by['removed_by'] === $P['owner'] && $c === array());
	$join($G, 'late', 'contributor');
	RgGroups::leave($rg, $P['late'], $G, $c);
	$r = req('GET', "/projects/$pid", $T['late']);
	check('left on their own: the app is told so', $r['code'] === 403 && $r['body']['error'] === 'access_removed' && $r['body']['left'] === true, $r['raw']);
	check('the check tool agrees', $agree() === array(), $agree());

	section('What each person can do through the sync API');
	$pids = function ($who) use ($api, &$T) { return array_column(req('GET', '/projects', $T[$who])['body'], 'role', 'pid'); };
	check('the project is on everyone\'s list with their role', array($pids('owner')[$pid] ?? 0, $pids('manager')[$pid] ?? 0, $pids('contributor')[$pid] ?? 0, $pids('viewer')[$pid] ?? 0) === array('editor', 'editor', 'contributor', 'viewer'));
	check('not on others\'', !isset($pids('outsider')[$pid]) && !isset($pids('late')[$pid]));
	$cs = uuid();
	check('a contributor adds', $push('contributor', $pid, array($create('spot', $cs, 'micrograph', $A['mg'], array('name' => 'Ana spot')))) === 'accepted');
	$x = $push('contributor', $pid, array(array('op' => 'update', 'type' => 'spot', 'id' => $A['spot'], 'baseVersion' => 1, 'fields' => array('name' => 'x'))));
	check('and does not change what others made', $x !== 'accepted', $x);
	check('the group\'s owner does', ($x = $push('owner', $pid, array(array('op' => 'update', 'type' => 'spot', 'id' => $A['spot'], 'baseVersion' => 1, 'fields' => array('name' => 'Spot 1b'))))) === 'accepted', $x);
	$x = $push('viewer', $pid, array($create('spot', uuid(), 'micrograph', $A['mg'], array('name' => 'no'))));
	check('a viewer adds nothing', $x !== 'accepted', $x);
	check('an outsider sees nothing', $api('GET', "/projects/$pid", 'outsider') === '404/not_found');

	section('The list is changed in the group only');
	check('no invitation from the app', $api('POST', "/projects/$pid/members", 'editor', array('email' => $E['outsider'], 'role' => 'viewer')) === '409/in_group');
	$r = req('POST', "/projects/$pid/members", $T['editor'], array('email' => $E['outsider'], 'role' => 'viewer'));
	check('and it says where', strpos($r['body']['message'], 'My Research Groups') !== false && strpos($r['body']['message'], "{$PREFIX}Lab") !== false, $r['raw']);
	check('no change of role', $api('PATCH', "/projects/$pid/members/{$P['viewer']}", 'editor', array('role' => 'editor')) === '409/in_group');
	check('no removal', $api('DELETE', "/projects/$pid/members/{$P['viewer']}", 'editor') === '409/in_group');
	check('no leaving', $api('DELETE', "/projects/$pid/members/{$P['viewer']}", 'viewer') === '409/in_group');
	check('no offer of ownership', $api('POST', "/projects/$pid/transfer", 'editor', array('pkey' => $P['contributor'])) === '409/in_group');
	check('no deleting from the app', $api('DELETE', "/projects/$pid", 'editor') === '409/in_group' && MsDelete::tombstone($rg, $pid) === null);
	check('no deleting through the old APIs', is_string(micro_sync_delete($db, $P['editor'], $A['sid'])));
	check('no join link', $refused(function () use ($rg, $P, $pid) { MsJoin::createLink($rg, $P['editor'], $pid, 'viewer', 7); }) === 'in_group');
	check('nothing changed', $roles($pid) === 'editor* editor* owner contributor* viewer* removed', $roles($pid));

	section('The website');
	check('built', ($x = build_now($pid)) === 'built', $x);
	$plain = page("/research_group?g=$G", $S['viewer'])['plain'];
	check('the card: application, count, last changes', strpos($plain, "{$PREFIX}alpha $run") !== false && strpos($plain, 'StraboMicro · 1 micrograph') !== false && strpos($plain, 'Spot: Spot 1b') !== false && strpos($plain, 'File > Open Remote Project') !== false, substr($plain, 0, 900));
	foreach (array('viewer' => true, 'editor' => true, 'outsider' => false, 'late' => false) as $w => $may) {
		$r = page("/microproject?id=$pid", $S[$w]);
		check("$w " . ($may ? 'opens' : 'does not open') . ' the overview', $may === (strpos($r['body'], 'Project not found') === false), $r['code']);
		if ($r['code'] === 302 && preg_match('#Location: (/microproject\?m=\S+)#', $r['body'], $m)) {
			$r = page($m[1], $S[$w]);
			if (preg_match('#Location: (/microview/\S+)#', $r['body'], $m)) $r = page($m[1], $S[$w]);
			check("$w: and the viewer behind it", $r['code'] === 200 && strpos($r['body'], 'Project not found') === false, $r['code'] . ' ' . substr($r['plain'], 0, 300));
		}
	}
	$plain = page('/my_micro_data', $S['viewer']);
	check('My StraboMicro Data: shared with me, group, owner and role', $plain['code'] === 200 && strpos($plain['plain'], 'Shared with me') !== false && strpos($plain['plain'], "{$PREFIX}alpha $run Research group: {$PREFIX}Lab $run · Owner:") !== false && strpos($plain['plain'], 'Your role: Viewer') !== false);
	$plain = page('/my_micro_data', $S['editor'])['plain'];
	check('and mine names its group and cannot be deleted', strpos($plain, "Shared with the research group {$PREFIX}Lab $run") !== false && strpos($plain, 'take it out of the group first') !== false);
	$r = page("/micro_collaborators?project_id=$pid", $S['editor']);
	check('the Collaborators page points to the group and offers no changes', strpos($r['plain'], "in the research group {$PREFIX}Lab $run") !== false && strpos($r['body'], 'micro_collaborators_action') === false);
	check('the delete page turns back', page("/micro_delete?project_id=$pid", $S['editor'])['code'] === 302);
	$j2 = RgGroups::invite($rg, $P['owner'], $G, $E['late'], 'viewer');
	$r = page('/my_micro_data', $S['late']);
	check('a group invitation is answered there too', strpos($r['plain'], 'You have been invited to join the following research groups') !== false && strpos($r['body'], 'name="from" value="micro"') !== false);
	RgGroups::remove($rg, $P['owner'], $G, $P['late'], $c);

	section('Shared by hand, without a group: the website');
	$sees = function ($who) use (&$S, $H) { return strpos(page("/microproject?id={$H['pid']}", $S[$who])['body'], 'Project not found') === false; };
	check('built', build_now($H['pid']) === 'built');
	check('an invited person does not see it yet', !$sees('outsider'));
	$rg->q("UPDATE strabomicro.micro_members SET state = 'active' WHERE project_id = $1 AND user_pkey = $2", array($H['pid'], $P['outsider']));
	$x = page('/my_micro_data', $S['outsider'])['plain'];
	check('a member opens it, and has it on My StraboMicro Data', $sees('outsider') && strpos($x, "{$PREFIX}shared $run Owner:") !== false, substr($x, 0, 600));
	check('nobody else', !$sees('viewer'));
	$rg->q("UPDATE strabomicro.micro_members SET state = 'removed', removed_at = now(), removed_by = $3 WHERE project_id = $1 AND user_pkey = $2", array($H['pid'], $P['outsider'], $P['editor']));
	check('nor they, once removed', !$sees('outsider') && strpos(page('/my_micro_data', $S['outsider'])['plain'], "{$PREFIX}shared $run") === false);

	section('Someone with their own copy');
	$rg->q("INSERT INTO strabomicro.micro_projectmetadata (strabo_id, userpkey, name) VALUES ($1, $2, $3)", array($A['sid'], $P['late'], "{$PREFIX}own $run"));
	$join($G, 'late', 'editor');
	check('is left out of that project', $roleOf($pid, 'late') === 'removed' && MsGroups::leftOut($rg, $pid) === array($P['late']) && $agree() === array());
	check('and the page says why', strpos(page("/research_group?g=$G", $S['owner'])['plain'], 'cannot open this project yet, because this person already has their own project with the same id') !== false);
	$rg->q("DELETE FROM strabomicro.micro_projectmetadata WHERE strabo_id = $1 AND userpkey = $2", array($A['sid'], $P['late']));
	page("/research_group?g=$G", $S['owner']);
	check('once their copy is gone, the group page lets them in', $roleOf($pid, 'late') === 'editor*');
	RgGroups::leave($rg, $P['late'], $G, $c);

	section('A copy that fails');
	$was = $content($pid);
	$had = (int)$rg->val("SELECT last_value FROM strabomicro.micro_projectmetadata_id_seq");
	MsProjectCopy::$failForTest = true;
	check('leaving is refused', $refused(function () use ($rg, $P, $G, &$c) { RgGroups::leave($rg, $P['editor'], $G, $c); }) === 'failed');
	MsProjectCopy::$failForTest = false;
	$tried = (int)$rg->val("SELECT last_value FROM strabomicro.micro_projectmetadata_id_seq");
	$left = array();
	for ($i = $had + 1; $i <= $tried; $i++) if (is_dir("$FILES/$i") && $rg->val("SELECT 1 FROM strabomicro.micro_projectmetadata WHERE id = $1", array($i)) === null) $left[] = $i;
	check('nothing changed, no files left behind', $roles($pid) === 'editor* editor* owner contributor* viewer* removed' && $content($pid) === $was && $copyOf($pid) === 0 && $tried > $had && $left === array(), array($roles($pid), $left));

	section('A member leaves: the group\'s copy');
	// Deleted things and their history come along; a sample the group's owner has already; one edited in StraboSamples
	$gone = uuid();
	$push('editor', $pid, array($create('spot', $gone, 'micrograph', $A['mg'], array('name' => 'Deleted spot'))));
	$push('editor', $pid, array(array('op' => 'delete', 'type' => 'spot', 'id' => $gone, 'baseVersion' => 1)));
	$s2 = $PREFIX . 'edited-' . uuid();
	$push('editor', $pid, array($create('sample', $s2, 'dataset', $A['ds'], array('name' => $PREFIX . 'S2', 'label' => $PREFIX . 'S2', 'sampleID' => $PREFIX . 'S2'))));
	check('built again', build_now($pid) === 'built');
	$rg->q("UPDATE strabosamples.samples SET description = 'written in StraboSamples' WHERE id = $1 AND userpkey = $2", array($s2, $P['editor']));
	$rg->q("INSERT INTO strabosamples.samples (id, userpkey, name, notes, created_by, modified_by) VALUES ($1, $2, $3, 'mine', $2, $2)", array($A['sample'], $P['owner'], $PREFIX . 'Owners own'));
	$spine = "SELECT md5(row_to_json(s)::text) FROM strabosamples.samples s WHERE id = $1 AND userpkey = $2";
	$ownSample = $rg->val($spine, array($A['sample'], $P['owner']));
	$was = $content($pid);
	$gp = $gpid($pid);
	RgProjects::setAccess($rg, $P['editor'], $G, $gp, $P['viewer'], 'contributor');
	$copies = array();
	RgGroups::leave($rg, $P['editor'], $G, $copies);
	$copy = $copyOf($pid);
	$mine[] = $copy;
	check('one copy, in the original\'s place in the group', count($copies) === 1 && $copies[0]['pid'] === $copy && $gpid($copy) === $gp && $gpid($pid) === 0);
	check('the original is untouched and the leaver\'s alone', $content($pid) === $was && $roles($pid) === 'removed removed owner removed removed removed', $roles($pid));
	check('the group works in the copy, its owner owns it, levels stay', $roles($copy) === 'owner editor* - contributor* contributor* -', $roles($copy));
	$row = $rg->row("SELECT strabo_id, userpkey, name, ispublic, sync_format, sync_state, head_seq, sharekey FROM strabomicro.micro_projectmetadata WHERE id = $1", array($copy));
	check('a private synced project with an id of its own', $row['strabo_id'] !== $A['sid'] && (int)$row['userpkey'] === $P['owner'] && $row['name'] === "{$PREFIX}alpha $run" && $row['ispublic'] === 'f' && $row['sync_format'] === 'entity' && $row['sync_state'] === 'ready');
	$sampleNow = $rg->val("SELECT entity_id FROM strabomicro.micro_entities WHERE project_id = $1 AND entity_type = 'sample' AND body->>'name' = $2", array($copy, $PREFIX . 'S1'));
	check('the sample whose id the group\'s owner already has got another', $sampleNow !== null && $sampleNow !== $A['sample']);
	// The one difference: what was written in StraboSamples is now a change in the copy
	$extra = $rg->rows("SELECT seq, entity_id, op, changed_paths, user_pkey FROM strabomicro.micro_changes WHERE project_id = $1 ORDER BY seq DESC LIMIT 1", array($copy));
	check('what was written in StraboSamples is kept, as a change by its author', $extra[0]['entity_id'] === $s2 && $extra[0]['changed_paths'] === '{sampleDescription}' && (int)$extra[0]['user_pkey'] === $P['editor']
		&& $rg->val("SELECT body->>'sampleDescription' FROM strabomicro.micro_entities WHERE project_id = $1 AND entity_id = $2", array($copy, $s2)) === 'written in StraboSamples', $extra);
	check('and the copy is up to that change', (int)$row['head_seq'] === (int)$extra[0]['seq']);
	$swap = array($row['strabo_id'] => $A['sid'], $sampleNow => $A['sample']);
	$a = json_decode($content($copy, $swap), true);
	$o = json_decode($was, true);
	array_pop($a['changes']);
	$strip = function ($c) use ($s2) { foreach ($c['entities'] as $i => $e) if ($e['entity_id'] === $s2) unset($c['entities'][$i]); return $c; };
	// notes held the project's id inside a longer text: such text is not touched, so put back what the swap changed
	foreach (array('entities', 'changes', 'refs', 'blobs') as $part) {
		$l = $strip($a)[$part]; $q = $strip($o)[$part];
		check("the same $part, history, authors and times included (" . count($q) . ')', $l === $q, array_slice(array_udiff_assoc($l, $q, function ($u, $v) { return $u === $v ? 0 : 1; }), 0, 1));
	}
	check('text that only mentions the old id is left as written', $rg->val("SELECT body->>'notes' FROM strabomicro.micro_entities WHERE project_id = $1 AND entity_type = 'project'", array($copy)) === 'project ' . $A['sid']);
	check('no trace of the old ids as ids', (int)$rg->val("SELECT count(*) FROM strabomicro.micro_entities WHERE project_id = $1 AND (entity_id IN ($2, $3) OR parent_id IN ($2, $3) OR strpos(child_order::text, $3) > 0)", array($copy, $A['sid'], $A['sample'])) === 0);
	clearstatcache();
	check('the image is the same file, not a second one', is_file("$FILES/$copy/blobs/{$A['sha']}") && fileinode("$FILES/$copy/blobs/{$A['sha']}") === fileinode("$FILES/$pid/blobs/{$A['sha']}"));
	RgProjects::finishCopies($db, $copies);
	check('the copy builds', ($x = build_now($copy)) === 'built' && is_file("$FILES/$copy/images/{$A['mg']}"), $x);
	check('the group owner\'s own sample is untouched', $rg->val($spine, array($A['sample'], $P['owner'])) === $ownSample);
	check('the project of the copy reads the same', json_encode(json_decode(strtr(MsWorker::assemble($rg, $copy, $row['strabo_id'])['json'], $swap))->datasets[0]->samples[0]) === json_encode(json_decode(MsWorker::assemble($rg, $pid, $A['sid'])['json'])->datasets[0]->samples[0]));

	section('Going on in the copy');
	check('a contributor changes what they had added', ($x = $push('contributor', $copy, array(array('op' => 'update', 'type' => 'spot', 'id' => $cs, 'baseVersion' => 1, 'fields' => array('name' => 'Ana again'))))) === 'accepted', $x);
	check('and still not others\'', $push('contributor', $copy, array(array('op' => 'update', 'type' => 'spot', 'id' => $A['spot'], 'baseVersion' => 2, 'fields' => array('name' => 'x')))) !== 'accepted');
	check('the whole project downloads for a member', req('GET', "/projects/$copy/changes?since=0", $T['viewer'])['code'] === 200 || req('GET', "/projects/$copy/pull?since=0", $T['viewer'])['code'] === 200);
	check('work not sent before the project left goes to its owner for review', $push('contributor', $pid, array($create('spot', uuid(), 'micrograph', $A['mg'], array('name' => 'unsent')))) === '403/access_changed'
		&& (int)$rg->val("SELECT count(*) FROM strabomicro.micro_parked_pushes WHERE project_id = $1 AND user_pkey = $2", array($pid, $P['contributor'])) === 1);
	check('the page says it is a copy', strpos($x = page("/research_group?g=$G", $S['viewer'])['plain'], 'Group copy of') !== false && strpos($x, 'left the group') !== false);
	check('the leaver can delete the original; the copy keeps its files', $api('DELETE', "/projects/$pid", 'editor') === '200' && is_file("$FILES/$copy/blobs/{$A['sha']}"));

	section('Taking a project out');
	$B = $newProject('contributor', 'beta');
	$mine[] = $B['pid'];
	RgProjects::add($rg, $P['contributor'], $G, 'micro', (string)$B['pid']);
	RgProjects::remove($rg, $P['contributor'], $G, $gpid($B['pid']), false, $c);
	check('its owner, nobody else worked in it: no copy', $c === array() && $roles($B['pid']) === 'removed removed - owner removed -', $roles($B['pid']));
	RgProjects::add($rg, $P['contributor'], $G, 'micro', (string)$B['pid']);
	check('added again: the same people are back', $roles($B['pid']) === 'editor* editor* - owner contributor* -' || $roles($B['pid']) === 'editor* editor* - owner viewer* -', $roles($B['pid']));
	$push('manager', $B['pid'], array($create('spot', uuid(), 'micrograph', $B['mg'], array('name' => 'Dan spot'))));
	RgProjects::remove($rg, $P['contributor'], $G, $gpid($B['pid']), false, $c);
	$mine[] = $copyOf($B['pid']);
	check('someone worked in it: the group keeps a copy', count($c) === 1 && $roleOf($c[0]['pid'], 'owner') === 'owner' && $roleOf($c[0]['pid'], 'contributor') === 'contributor*');
	RgProjects::add($rg, $P['contributor'], $G, 'micro', (string)$B['pid']);
	RgProjects::remove($rg, $P['owner'], $G, $gpid($B['pid']), false, $c);
	check('the group\'s owner chooses: no copy', $c === array());

	section('The group is deleted');
	$db2 = $c;
	RgProjects::add($rg, $P['contributor'], $G, 'micro', (string)$B['pid']);
	RgGroups::delete($rg, $P['owner'], $G);
	check('nobody has access through it', $roles($B['pid']) === 'removed removed - owner removed -' && $roles($copy) === 'owner removed - removed removed -', $roles($B['pid']) . ' | ' . $roles($copy));
	check('its projects can go into another group', isset(array_column(RgProjects::addable($rg, $P['contributor'], 'micro'), null, 'project_id')[$B['pid']]) && MsGroups::groupOf($rg, $B['pid']) === null);
	$r = MsMembers::inviteFor($rg, $P['contributor'], $B['pid'], $E['viewer'], 'viewer');
	check('or be shared by hand again', $r['status'] === 'invited' && $roleOf($B['pid'], 'viewer') === 'invited');
	check('the check tool agrees at the end', $agree() === array(), $agree());
} catch (Throwable $e) {
	$rg->rollback();
	check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
}

if (!in_array('--keep', $argv, true)) cleanup();
foreach ($sessions as $f) @unlink($f);
echo "\n" . (count($failures) === 0 ? 'ALL PASS' : count($failures) . ' FAILED: ' . implode('; ', $failures)) . "\n";
exit(count($failures) === 0 ? 0 : 1);
