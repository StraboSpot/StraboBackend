<?php
/**
 * File: exp_collab_test.php
 * Description: Direct collaborators on a StraboExperimental project
 *              (experimental/lib/ExpCollab.php): inviting, answering, levels,
 *              removing and leaving; what each level may do at the endpoints;
 *              the rule that a project is shared with collaborators or
 *              through a research group, never both (also in the same
 *              moment); version restore, delete; and the pages.
 *
 *              Usage:
 *                docker exec strabo-php timeout 900 php /srv/app/www/tests/researchgroups/exp_collab_test.php
 *
 *              Uses the fixture accounts of tests/collaboration/setup_test_data.php.
 *              Logs in by writing PHP session files (removed afterwards).
 *              Groups and projects are named "ectest-..." and deleted before
 *              and after the run. Exits non-zero on any failure.
 */

require_once '/srv/app/www/includes/config.inc.php';
require_once '/srv/app/www/db.php';
require_once '/srv/app/www/neodb.php';
require_once '/srv/app/www/experimental/lib/exp_access.php';
require_once '/srv/app/www/experimental/lib/experiment_read.php';

$PREFIX = 'ectest-';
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
/** Request with a session cookie. $form = POST fields; $json = POST JSON body. Returns code, body, json, location. */
function page($method, $path, $sid, $form = null, $json = null) {
	$ch = curl_init('http://localhost' . $path);
	$h = array('Cookie: PHPSESSID=' . $sid);
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 120);
	if ($json !== null) {
		$o[CURLOPT_POSTFIELDS] = json_encode($json);
		$h[] = 'Content-Type: application/json';
	} elseif ($form !== null) {
		$o[CURLOPT_POSTFIELDS] = http_build_query($form);
	}
	$o[CURLOPT_HTTPHEADER] = $h;
	curl_setopt_array($ch, $o);
	$raw = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	curl_close($ch);
	$headers = substr($raw, 0, $hs);
	$body = substr($raw, $hs);
	return array('code' => $code, 'body' => $body, 'json' => json_decode($body, true),
		'location' => preg_match('/^Location:\s*(\S+)/mi', $headers, $m) ? $m[1] : '');
}
function refused($fn) {
	try {
		$fn();
	} catch (RgError $e) {
		return $e->errorCode;
	}
	return null;
}
/** An experiment body with the keys real records carry. */
function expBody($id, $sampleName = '') {
	$d = array(
		'facility'   => array('id' => 'EC_FAC', 'name' => 'Research Group Test Lab', 'type' => 'University Lab'),
		'apparatus'  => array('id' => 'EC_APP', 'name' => 'Test Rig', 'type' => 'Triaxial (conventional)', 'features' => array('Loading')),
		'daq'        => new stdClass(),
		'sample'     => new stdClass(),
		'experiment' => array('id' => $id, 'title' => 'Run ' . $id, 'features' => array('Loading')),
		'data'       => new stdClass(),
	);
	if ($sampleName !== '') {
		$d['sample'] = array('id' => $sampleName, 'igsn' => '', 'name' => $sampleName,
			'material' => array('material' => array('name' => 'granite', 'type' => 'Igneous Rock', 'state' => 'Homogeneous')));
	}
	return $d;
}
function cleanup() {
	global $db, $PREFIX, $U;
	// Groups first: a project in a group cannot be deleted
	$db->prepare_query("DELETE FROM strabogroups.project_copies WHERE group_id IN (SELECT id FROM strabogroups.groups WHERE name LIKE $1)", array($PREFIX . '%'));
	$db->prepare_query("DELETE FROM strabogroups.groups WHERE name LIKE $1", array($PREFIX . '%'));
	// Projects through the site's own delete, so samples and search rows go too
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
}

$db->get_var('SELECT 1');
$U = array();
foreach (array('owner' => 'owner@test.strabospot.org', 'editor' => 'editor@test.strabospot.org', 'contributor' => 'e2e.ana@test.strabospot.org',
               'viewer' => 'readonly@test.strabospot.org', 'outsider' => 'outsider@test.strabospot.org') as $k => $email) {
	$pkey = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1 AND deleted = false", array($email));
	if ($pkey <= 0) {
		fwrite(STDERR, "Missing fixture user $email (run tests/collaboration/setup_test_data.php)\n");
		exit(2);
	}
	$U[$k] = array('pkey' => $pkey, 'email' => $email);
}
$P = array();
$S = array();
foreach ($U as $k => $u) {
	$P[$k] = $u['pkey'];
	$S[$k] = forgeSession($u['pkey'], $u['email']);
}
cleanup();
$run = substr(bin2hex(random_bytes(4)), 0, 8);
$rg = new MsDb($db);
$API = '/experimental/api';
$tokenOf = function ($uuid, $who) use ($db, $P) {
	return (string)$db->get_var_prepared("SELECT invite_token FROM straboexp.collaborators WHERE project_uuid = $1 AND user_pkey = $2", array($uuid, $P[$who]));
};
$join = function ($uuid, $who, $level) use ($rg, $P, $U, $tokenOf) {
	ExpCollab::invite($rg, $P['owner'], $uuid, $U[$who]['email'], $level);
	ExpCollab::answer($rg, $P[$who], $uuid, $tokenOf($uuid, $who), true);
};
$newProject = function ($name) use ($S, $API) {
	$r = page('POST', "$API/save_project.php", $S['owner'], null, array('name' => $name, 'description' => ''));
	return array((int)$r['json']['pkey'], $r['json']['uuid']);
};
$newExp = function ($who, $proj, $id, $sample = '') use ($S, $API) {
	return page('POST', "$API/save_experiment.php", $S[$who], null, array('project_pkey' => $proj, 'experiment_id' => $id, 'data' => expBody($id, $sample)));
};
$reads = function ($who, $proj) use ($S, $API) {
	return page('GET', "$API/get_project.php?id=$proj", $S[$who]);
};
$block = function ($who, $name) use ($S) {
	$b = page('GET', '/my_experimental_data', $S[$who])['body'];
	$i = strpos($b, '<h3>' . htmlspecialchars($name));
	return $i === false ? '' : substr($b, $i, strpos($b, '</section>', $i) - $i);
};

try {
	section('Inviting');
	$NAME = "{$PREFIX}Two <colleagues> $run";
	list($PROJ, $UUID) = $newProject($NAME);
	$EOWN = (int)$newExp('owner', $PROJ, "ECX-own-$run", "EC sample $run")['json']['pkey'];
	check('setup: a project and an experiment', $PROJ > 0 && $EOWN > 0);
	$inv = function ($me, $email, $level, $uuid = null) use ($rg, $P, $UUID) {
		return refused(function () use ($rg, $P, $me, $email, $level, $uuid, $UUID) { ExpCollab::invite($rg, $P[$me], $uuid === null ? $UUID : $uuid, $email, $level); });
	};
	check('a stranger cannot invite', $inv('outsider', $U['editor']['email'], 'viewer') === 'not_found');
	check('not to a project that does not exist', $inv('owner', $U['editor']['email'], 'viewer', '00000000-0000-4000-8000-000000000000') === 'not_found');
	check('not a made-up level, nor Manager or Owner', $inv('owner', $U['editor']['email'], 'admin') === 'bad_request'
		&& $inv('owner', $U['editor']['email'], 'manager') === 'bad_request' && $inv('owner', $U['editor']['email'], 'owner') === 'bad_request');
	check('not myself, not an address without an account, not a bad address', $inv('owner', strtoupper($U['owner']['email']), 'viewer') === 'self'
		&& $inv('owner', 'nobody-' . $run . '@test.strabospot.org', 'viewer') === 'no_account' && $inv('owner', 'nonsense', 'viewer') === 'bad_request');
	check('nothing was shared by any of that', !ExpCollab::isShared($rg, $UUID));
	$r = ExpCollab::invite($rg, $P['owner'], $UUID, strtoupper($U['editor']['email']), 'viewer');
	check('the owner invites by email, in any case', $r['status'] === 'invited');
	check('an invitation gives nothing yet', $reads('editor', $PROJ)['code'] === 404 && $block('editor', $NAME) === '');
	$t1 = $tokenOf($UUID, 'editor');
	check('inviting again changes the level and the token', ExpCollab::invite($rg, $P['owner'], $UUID, $U['editor']['email'], 'editor')['status'] === 'reinvited' && $tokenOf($UUID, 'editor') !== $t1);
	$ans = function ($who, $token, $yes) use ($rg, $P, $UUID) {
		return refused(function () use ($rg, $P, $who, $token, $yes, $UUID) { ExpCollab::answer($rg, $P[$who], $UUID, $token, $yes); });
	};
	$t2 = $tokenOf($UUID, 'editor');
	check('the old token, an empty one and someone else are refused', $ans('editor', $t1, true) === 'not_found' && $ans('editor', '', true) === 'not_found' && $ans('outsider', $t2, true) === 'not_found');

	section('The invitation on My StraboExperimental Data');
	$b = page('GET', '/my_experimental_data', $S['editor'])['body'];
	check('it waits there with the project, level and owner', strpos($b, 'You have been invited to collaborate') !== false && strpos($b, htmlspecialchars($NAME)) !== false
		&& strpos($b, '<b>Role</b>Editor') !== false && strpos($b, 'Test Owner') !== false && strpos($b, '<colleagues>') === false);
	check('nobody else sees one', strpos(page('GET', '/my_experimental_data', $S['outsider'])['body'], 'You have been invited') === false);
	$csrf = array();
	$csrf['editor'] = preg_match('/name="csrf" value="([0-9a-f]{64})"/', $b, $m) ? $m[1] : '';
	$act = function ($who, $f) use ($S, $UUID, &$csrf) {
		return page('POST', '/experimental_collaborators_action', $S[$who], $f + array('project' => $UUID, 'csrf' => isset($csrf[$who]) ? $csrf[$who] : ''));
	};
	page('POST', '/experimental_collaborators_action', $S['editor'], array('project' => $UUID, 'csrf' => 'x', 'action' => 'accept', 'token' => $t2));
	check('a form without our secret changes nothing', $reads('editor', $PROJ)['code'] === 404);
	$r = $act('editor', array('action' => 'accept', 'token' => $t2));
	$b = page('GET', '/my_experimental_data', $S['editor'])['body'];
	check('accepted: back on that page, told so, and the project is there', $r['location'] === '/my_experimental_data' && strpos($b, 'You are now a collaborator') !== false
		&& strpos($b, 'You have been invited') === false && $reads('editor', $PROJ)['code'] === 200);
	check('told once', strpos(page('GET', '/my_experimental_data', $S['editor'])['body'], 'You are now a collaborator') === false);
	ExpCollab::invite($rg, $P['owner'], $UUID, $U['outsider']['email'], 'viewer');
	ExpCollab::answer($rg, $P['outsider'], $UUID, $tokenOf($UUID, 'outsider'), false);
	check('declined: no access', $reads('outsider', $PROJ)['code'] === 404);
	$join($UUID, 'contributor', 'contributor');
	$join($UUID, 'viewer', 'viewer');
	check('an active collaborator is not invited a second time', $inv('owner', $U['viewer']['email'], 'editor') === 'already_member');

	section('What each level may do');
	foreach (array('editor' => array(true, true), 'contributor' => array(true, false), 'viewer' => array(false, false)) as $who => $can) {
		$p = $reads($who, $PROJ);
		$e = page('GET', "$API/get_experiment.php?id=$EOWN", $S[$who]);
		check("$who reads the project and the experiment with the right flags", $p['code'] === 200 && $p['json']['role'] === $who && $p['json']['group'] === null
			&& $p['json']['is_owner'] === false && $p['json']['can_edit'] === false && $p['json']['can_delete'] === false && $p['json']['owner_name'] === 'Test Owner'
			&& $p['json']['can_add_experiment'] === $can[0] && $e['code'] === 200 && $e['json']['can_edit'] === $can[1] && $e['json']['entered_by'] === 'Test Owner', substr($p['body'], 0, 300));
		$l = array_values(array_filter(page('GET', "$API/get_projects.php", $S[$who])['json']['projects'], function ($x) use ($PROJ) { return $x['pkey'] === $PROJ; }));
		check("$who has it in the project list, with owner and level and no group", count($l) === 1 && $l[0]['role'] === $who && $l[0]['group'] === null && $l[0]['owner_name'] === 'Test Owner');
		check("$who " . ($can[0] ? 'is' : 'is not') . ' offered the owner\'s samples', page('GET', "$API/get_my_samples.php?project=$PROJ", $S[$who])['code'] === ($can[0] ? 200 : 404));
		$r = $newExp($who, $PROJ, "ECX-$who-$run");
		$row = $can[0] ? $db->get_row_prepared("SELECT userpkey, created_by FROM straboexp.experiment WHERE pkey = $1", array((int)$r['json']['pkey'])) : null;
		check("$who " . ($can[0] ? 'adds an experiment: the owner\'s, entered by them' : 'cannot add one'), $can[0]
			? $r['code'] === 200 && (int)$row->userpkey === $P['owner'] && (int)$row->created_by === $P[$who] : $r['code'] === 403, $r['body']);
		$made[$who] = $can[0] ? (int)$r['json']['pkey'] : 0;
		$r = page('POST', "$API/save_experiment.php", $S[$who], null, array('pkey' => $EOWN, 'experiment_id' => "ECX-own-$run", 'data' => expBody("ECX-own-$run", "EC sample $run")));
		check("$who " . ($can[1] ? 'changes' : 'cannot change') . ' the owner\'s experiment', $r['code'] === ($can[1] ? 200 : 403), $r['body']);
		$a = page('POST', "$API/save_project.php", $S[$who], null, array('pkey' => $PROJ, 'name' => 'Taken', 'description' => ''));
		page('GET', "$API/project_public.php?projectid=$PROJ&state=public", $S[$who]);
		$d = page('POST', "$API/delete_project.php?id=$PROJ", $S[$who]);
		$row = $db->get_row_prepared("SELECT name, ispublic FROM straboexp.project WHERE pkey = $1", array($PROJ));
		check("$who cannot rename, publish or delete the project", $a['code'] === 404 && $d['code'] === 404 && $row->name === $NAME && $row->ispublic === 'f');
		check("$who opens the overview, the PDF and the app's read", strpos(page('GET', "/experimental/overview_project.php?u=$UUID", $S[$who])['body'], "ECX-own-$run") !== false
			&& strpos(page('GET', "$API/download_project_pdf.php?id=$PROJ", $S[$who])['body'], '%PDF') !== false && exp_read_project($db, $neodb, $P[$who], $PROJ) !== null);
	}
	check('the contributor changes and deletes their own, not the editor\'s', page('POST', "$API/delete_experiment.php?id={$made['editor']}", $S['contributor'])['code'] === 403
		&& page('POST', "$API/delete_experiment.php?id={$made['contributor']}", $S['contributor'])['code'] === 200);
	check('a stranger still reads nothing', $reads('outsider', $PROJ)['code'] === 404 && page('GET', "$API/get_experiment.php?id=$EOWN", $S['outsider'])['code'] === 404
		&& exp_read_project($db, $neodb, $P['outsider'], $PROJ) === null);

	section('The Collaborators page');
	$URL = "/experimental_collaborators?p=$UUID";
	$b = page('GET', $URL, $S['owner'])['body'];
	$csrf['owner'] = preg_match('/name="csrf" value="([0-9a-f]{64})"/', $b, $m) ? $m[1] : '';
	check('the owner sees everyone, also who declined, and can invite', strpos($b, 'Send Invitations') !== false && substr_count($b, 'class="rgPerson"') === 5
		&& strpos($b, '<small>5</small>') !== false && strpos($b, 'Declined') !== false && strpos($b, '<colleagues>') === false);
	$b = page('GET', $URL, $S['viewer'])['body'];
	check('a collaborator sees the people and Leave, no controls, nobody who declined', substr_count($b, 'class="rgPerson"') === 4 && strpos($b, 'Leave Project</button>') !== false
		&& strpos($b, 'Send Invitations') === false && strpos($b, '<select name="role"') === false && strpos($b, 'Declined') === false);
	check('a stranger is sent back, also with a made-up address', page('GET', $URL, $S['outsider'])['location'] === '/my_experimental_data'
		&& page('GET', '/experimental_collaborators?p=x', $S['owner'])['location'] === '/my_experimental_data' && page('GET', '/experimental_collaborators?p[]=x', $S['owner'])['location'] === '/my_experimental_data');
	$r = $act('owner', array('action' => 'role', 'pkey' => $P['viewer'], 'role' => 'contributor', 'ajax' => '1'));
	check('the level picker saves in place and counts at once', $r['json']['ok'] === true && $reads('viewer', $PROJ)['json']['role'] === 'contributor', $r['body']);
	$act('owner', array('action' => 'role', 'pkey' => $P['viewer'], 'role' => 'viewer', 'ajax' => '1'));
	$csrf['editor'] = preg_match('/name="csrf" value="([0-9a-f]{64})"/', page('GET', $URL, $S['editor'])['body'], $m) ? $m[1] : '';
	$x = $act('editor', array('action' => 'role', 'pkey' => $P['viewer'], 'role' => 'editor', 'ajax' => '1'));
	$act('editor', array('action' => 'remove', 'pkey' => $P['viewer']));
	$act('editor', array('action' => 'invite', 'emails' => $U['outsider']['email'], 'role' => 'editor'));
	check('an editor\'s forms change nothing', $x['json']['ok'] === false && $reads('viewer', $PROJ)['json']['role'] === 'viewer' && $tokenOf($UUID, 'outsider') === '');
	$act('owner', array('action' => 'invite', 'emails' => "{$U['outsider']['email']}, nobody-$run@test.strabospot.org\n{$U['viewer']['email']}", 'role' => 'viewer'));
	$b = page('GET', $URL, $S['owner'])['body'];
	check('a paste of three reports each: invited, no account, already there', strpos($b, '<strong>Invited (1)') !== false && strpos($b, 'No StraboSpot account (1)') !== false
		&& strpos($b, 'Already members (1)') !== false && $tokenOf($UUID, 'outsider') !== '');
	$act('owner', array('action' => 'remove', 'pkey' => $P['outsider']));
	check('an invitation is withdrawn: its token is dead', $tokenOf($UUID, 'outsider') === '' && strpos(page('GET', '/my_experimental_data', $S['outsider'])['body'], 'You have been invited') === false);

	section('My StraboExperimental Data');
	$b = $block('owner', htmlspecialchars_decode($NAME));
	check('the owner sees how many it is shared with', strpos($b, '3 collaborators</a>') !== false && strpos($b, 'value="collaborators"') !== false);
	$b = $block('contributor', $NAME);
	check('a collaborator sees owner and level, no group, Collaborators, and no project settings', strpos($b, 'Owner: Test Owner') !== false && strpos($b, 'Your role: Contributor') !== false
		&& strpos($b, 'Research group:') === false && strpos($b, 'value="collaborators"') !== false && strpos($b, 'value="newexperiment"') !== false
		&& strpos($b, '>Edit Project<') === false && strpos($b, '>Delete Project<') === false && strpos($b, 'Public?') === false);

	$page = page('GET', '/my_experimental_data', $S['contributor'])['body'];
	check('someone else\'s project is marked, under its own heading', strpos($b, 'Shared with Me</a>') !== false && strpos($page, '<section class="exBlock exTheirs">') !== false
		&& strpos($page, '>Collaborative Projects</h2>') !== false);
	$b = $block('owner', $NAME);
	check('my own shared project is marked Collaborating', strpos($b, 'Collaborating</a>') !== false && strpos($b, 'Shared with Me') === false);
	list($PLAIN, $PLAINU) = $newProject("{$PREFIX}Plain $run");
	ExpCollab::invite($rg, $P['owner'], $PLAINU, $U['outsider']['email'], 'viewer');
	$b = $block('owner', "{$PREFIX}Plain $run");
	check('a project with only a waiting invitation is not marked yet', $b !== '' && strpos($b, 'exBadge') === false && strpos($b, 'not accepted yet') !== false);
	ExpCollab::remove($rg, $P['owner'], $PLAINU, $P['outsider']);

	section('One way or the other, never both');
	$G = RgGroups::create($rg, $P['owner'], "{$PREFIX}Lab $run");
	$add = function ($uuid) use ($rg, $P, $G) {
		return refused(function () use ($rg, $P, $G, $uuid) { RgProjects::add($rg, $P['owner'], $G, 'experimental', $uuid); });
	};
	check('a shared project cannot go into a group', $add($UUID) === 'shared' && RgProjects::groupOf($rg, 'experimental', $UUID) === null);
	$b = page('GET', "/research_group?g=$G", $S['owner'])['body'];
	check('the group page names it, not to be chosen, and says why', strpos($b, 'value="experimental:' . $UUID . '"') === false && preg_match('#Shared with individual collaborators \(1\).*?<li>#s', $b) === 1 && strpos($b, 'not both') !== false);
	list($PROJ2, $UUID2) = $newProject("{$PREFIX}Second $run");
	ExpCollab::invite($rg, $P['owner'], $UUID2, $U['editor']['email'], 'viewer');
	check('a waiting invitation counts as shared', $add($UUID2) === 'shared');
	ExpCollab::answer($rg, $P['editor'], $UUID2, $tokenOf($UUID2, 'editor'), false);
	check('a declined one does not: the project goes into the group', $add($UUID2) === null && RgProjects::groupOf($rg, 'experimental', $UUID2) !== null);
	check('my project in a group is marked Research Group', strpos($block('owner', "{$PREFIX}Second $run"), 'Research Group</a>') !== false);
	check('a project in a group takes no collaborators', $inv('owner', $U['viewer']['email'], 'viewer', $UUID2) === 'in_group' && !ExpCollab::isShared($rg, $UUID2));
	$b = page('GET', "/experimental_collaborators?p=$UUID2", $S['owner'])['body'];
	check('its Collaborators page points to the group and has no invite form', strpos($b, "/research_group?g=$G") !== false && strpos($b, 'Send Invitations') === false);
	page('POST', '/experimental_collaborators_action', $S['owner'], array('project' => $UUID2, 'csrf' => $csrf['owner'], 'action' => 'invite', 'emails' => $U['viewer']['email'], 'role' => 'viewer'));
	check('a page left open from before is refused too, with the reason', strpos(page('GET', "/experimental_collaborators?p=$UUID2", $S['owner'])['body'], 'is in the research group') !== false && !ExpCollab::isShared($rg, $UUID2));
	RgProjects::remove($rg, $P['owner'], $G, (int)$db->get_var_prepared("SELECT id FROM strabogroups.projects WHERE project_id = $1", array($UUID2)));
	check('taken out of the group, it can be shared again', $inv('owner', $U['viewer']['email'], 'viewer', $UUID2) === null);
	ExpCollab::remove($rg, $P['owner'], $UUID2, $P['viewer']);

	section('Both in the same moment');
	$bad = 0;
	$wins = array('group' => 0, 'collab' => 0);
	$csrfG = $csrf['owner']; // one secret per session for both forms
	for ($i = 0; $i < 12; $i++) {
		// Two logins of the owner, so the session file does not put them in line
		$mh = curl_multi_init();
		$hs = array();
		foreach (array(array('/research_group_action', array('gid' => $G, 'csrf' => $csrfG, 'action' => 'add_project', 'app' => 'experimental', 'project_id' => $UUID2)),
		               array('/experimental_collaborators_action', array('project' => $UUID2, 'csrf' => $csrfG, 'action' => 'invite', 'emails' => $U['viewer']['email'], 'role' => 'viewer'))) as $n => $x) {
			$sid = forgeSession($P['owner'], $U['owner']['email']);
			file_put_contents('/var/lib/php/sessions/sess_' . $sid, 'rg_token|s:' . strlen($csrfG) . ':"' . $csrfG . '";', FILE_APPEND);
			$h = curl_init('http://localhost' . $x[0]);
			curl_setopt_array($h, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => http_build_query($x[1]), CURLOPT_HTTPHEADER => array('Cookie: PHPSESSID=' . $sid)));
			curl_multi_add_handle($mh, $h);
		}
		do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.05); } while ($running > 0);
		$inGroup = RgProjects::groupOf($rg, 'experimental', $UUID2) !== null;
		$shared = ExpCollab::isShared($rg, $UUID2);
		if ($inGroup === $shared) {
			$bad++;
		}
		$wins['group'] += $inGroup ? 1 : 0;
		$wins['collab'] += $shared ? 1 : 0;
		$db->prepare_query("DELETE FROM strabogroups.projects WHERE project_id = $1", array($UUID2));
		ExpCollab::forget($rg, $UUID2);
	}
	check('twelve times at once: exactly one of the two each time', $bad === 0, "bad=$bad " . json_encode($wins));
	echo "        (group first {$wins['group']}, collaborator first {$wins['collab']})\n";

	section('Leaving, removing, restoring, deleting');
	$csrf['contributor'] = preg_match('/name="csrf" value="([0-9a-f]{64})"/', page('GET', $URL, $S['contributor'])['body'], $m) ? $m[1] : '';
	$r = $newExp('contributor', $PROJ, "ECX-stays-$run");
	$act('contributor', array('action' => 'leave'));
	check('a collaborator leaves: no access, told so, what they entered stays', $reads('contributor', $PROJ)['code'] === 404
		&& strpos(page('GET', '/my_experimental_data', $S['contributor'])['body'], 'You left') !== false
		&& (int)$db->get_var_prepared("SELECT userpkey FROM straboexp.experiment WHERE pkey = $1", array((int)$r['json']['pkey'])) === $P['owner']);
	check('the owner cannot leave', refused(function () use ($rg, $P, $UUID) { ExpCollab::leave($rg, $P['owner'], $UUID); }) === 'owner');
	ExpCollab::remove($rg, $P['owner'], $UUID, $P['viewer']);
	check('a removed collaborator cannot read or save', $reads('viewer', $PROJ)['code'] === 404);
	check('and cannot be given a level without a new invitation', refused(function () use ($rg, $P, $UUID) { ExpCollab::changeRole($rg, $P['owner'], $UUID, $P['viewer'], 'editor'); }) === 'not_found');
	$join($UUID, 'viewer', 'contributor');
	check('they can be invited again', $reads('viewer', $PROJ)['json']['role'] === 'contributor');
	$ver = (int)$db->get_var_prepared("SELECT max(pkey) FROM straboexp.versions WHERE uuid = $1", array($UUID));
	page('GET', "$API/activate_version.php?p=$ver", $S['owner']);
	$NEW = (int)$db->get_var_prepared("SELECT pkey FROM straboexp.project WHERE uuid = $1", array($UUID));
	check('a restored version keeps its collaborators', $ver > 0 && $NEW > 0 && $NEW !== $PROJ && $reads('editor', $NEW)['json']['role'] === 'editor' && $reads('outsider', $NEW)['code'] === 404);
	check('deleting the project removes them', page('POST', "$API/delete_project.php?id=$NEW", $S['owner'])['code'] === 200
		&& (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.collaborators WHERE project_uuid = $1", array($UUID)) === 0);
} finally {
	cleanup();
	foreach ($sessionFiles as $f) {
		@unlink($f);
	}
}

echo "\n" . (count($failures) === 0 ? 'ALL PASSED' : count($failures) . ' FAILED: ' . implode('; ', $failures)) . "\n";
exit(count($failures) === 0 ? 0 : 1);
