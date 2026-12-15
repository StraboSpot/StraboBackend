<?php
/**
 * File: exp_access_test.php
 * Description: Research Groups step 2: StraboExperimental projects in a
 *              group. The rules for adding and removing projects and for
 *              per-project levels (RgProjects), then every StraboExperimental
 *              endpoint as the project's owner, a Manager, an Editor, a
 *              Contributor, a Viewer and a stranger: reads, lists, saves,
 *              the save check (someone else saved first), deletes, the
 *              project's own settings, downloads, overviews, the /expdb/
 *              read functions, versions, and the pages.
 *
 *              Usage:
 *                docker exec strabo-php timeout 900 php /srv/app/www/tests/researchgroups/exp_access_test.php
 *
 *              Uses the fixture accounts of tests/collaboration/setup_test_data.php.
 *              Logs in by writing PHP session files (removed afterwards).
 *              Groups and projects are named "rgtest-..." and deleted before
 *              and after the run. Exits non-zero on any failure.
 */

require_once '/srv/app/www/includes/config.inc.php';
require_once '/srv/app/www/db.php';
require_once '/srv/app/www/neodb.php';
require_once '/srv/app/www/researchgroups/lib/RgProjects.php';
require_once '/srv/app/www/experimental/lib/exp_access.php';
require_once '/srv/app/www/experimental/lib/experiment_read.php';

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
		'facility'   => array('id' => 'RG_FAC', 'name' => 'Research Group Test Lab', 'type' => 'University Lab'),
		'apparatus'  => array('id' => 'RG_APP', 'name' => 'Test Rig', 'type' => 'Triaxial (conventional)', 'features' => array('Loading')),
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
}

$db->get_var('SELECT 1');
$U = array();
foreach (array('owner' => 'owner@test.strabospot.org', 'manager' => 'e2e.ben@test.strabospot.org',
               'editor' => 'editor@test.strabospot.org', 'contributor' => 'e2e.ana@test.strabospot.org',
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
$ROLES = array('owner', 'manager', 'editor', 'contributor', 'viewer', 'outsider');

cleanup();
$run = substr(bin2hex(random_bytes(4)), 0, 8);
$rg = new MsDb($db);
$API = '/experimental/api';

/** Join someone to a group as an active member. */
function join_group($rg, $db, $gid, $ownerPkey, $u, $role) {
	RgGroups::invite($rg, $ownerPkey, $gid, $u['email'], $role);
	RgGroups::accept($rg, $u['pkey'], $gid,
		$db->get_var_prepared("SELECT invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($gid, $u['pkey'])));
}

try {
	// ----------------------------------------------------------------- setup
	section('Setup: the owner\'s project and experiment, the group and its members');
	$projName = "{$PREFIX}Granite creep $run";
	$r = page('POST', "$API/save_project.php", $S['owner'], null, array('name' => $projName, 'description' => 'Owner project'));
	$PROJ = (int)$r['json']['pkey'];
	$PUUID = $r['json']['uuid'];
	check('the owner makes a project', $PROJ > 0 && strlen($PUUID) === 36, $r['body']);
	$r = page('POST', "$API/save_experiment.php", $S['owner'], null, array('project_pkey' => $PROJ, 'experiment_id' => "RGX-own-$run", 'data' => expBody("RGX-own-$run", "RG sample $run")));
	$EOWN = (int)$r['json']['pkey'];
	$EOWNUUID = $r['json']['uuid'];
	check('and an experiment with a sample', $EOWN > 0 && !empty($r['json']['strabo_id']), $r['body']);
	$erow = $db->get_row_prepared("SELECT userpkey, created_by, modified_by FROM straboexp.experiment WHERE pkey = $1", array($EOWN));
	check('the owner\'s experiment: theirs, entered by them', (int)$erow->userpkey === $P['owner'] && (int)$erow->created_by === $P['owner']);
	$r = page('POST', "$API/save_project.php", $S['owner'], null, array('name' => "{$PREFIX}Private $run", 'description' => ''));
	$PRIV = (int)$r['json']['pkey'];
	$PRIVUUID = $r['json']['uuid'];
	$r = page('POST', "$API/save_project.php", $S['manager'], null, array('name' => "{$PREFIX}Manager project $run", 'description' => ''));
	$MPROJ = (int)$r['json']['pkey'];
	$MUUID = $r['json']['uuid'];

	$G = RgGroups::create($rg, $P['owner'], "{$PREFIX}Lab $run");
	join_group($rg, $db, $G, $P['owner'], $U['manager'], 'manager');
	join_group($rg, $db, $G, $P['owner'], $U['editor'], 'editor');
	join_group($rg, $db, $G, $P['owner'], $U['contributor'], 'contributor');
	join_group($rg, $db, $G, $P['owner'], $U['viewer'], 'viewer');

	section('Before the project is in the group, members are strangers to it');
	foreach (array('manager', 'editor', 'contributor', 'viewer', 'outsider') as $who) {
		check("$who cannot read it", page('GET', "$API/get_project.php?id=$PROJ", $S[$who])['code'] === 404
			&& page('GET', "$API/get_experiment.php?id=$EOWN", $S[$who])['code'] === 404);
	}

	// ----------------------------------------------- projects in a group
	section('Adding projects to a group');
	check('a viewer cannot add a project', refused(function () use ($rg, $G, $P, $PUUID) { RgProjects::add($rg, $P['viewer'], $G, 'experimental', $PUUID); }) === 'forbidden');
	check('an editor cannot add someone else\'s project', refused(function () use ($rg, $G, $P, $PUUID) { RgProjects::add($rg, $P['editor'], $G, 'experimental', $PUUID); }) === 'not_yours');
	check('a manager cannot add someone else\'s project', refused(function () use ($rg, $G, $P, $PUUID) { RgProjects::add($rg, $P['manager'], $G, 'experimental', $PUUID); }) === 'not_yours');
	check('a stranger cannot add to the group', refused(function () use ($rg, $G, $P, $PUUID) { RgProjects::add($rg, $P['outsider'], $G, 'experimental', $PUUID); }) === 'not_found');
	check('a project that does not exist', refused(function () use ($rg, $G, $P) { RgProjects::add($rg, $P['owner'], $G, 'experimental', '00000000-0000-4000-8000-000000000000'); }) === 'not_yours');
	check('StraboField projects cannot be added yet', refused(function () use ($rg, $G, $P) { RgProjects::add($rg, $P['owner'], $G, 'field', '1'); }) === 'bad_request');
	$addable = array_column(RgProjects::addable($rg, $P['owner'], 'experimental'), 'project_id');
	check('the owner is offered their own projects', in_array($PUUID, $addable, true) && in_array($PRIVUUID, $addable, true) && !in_array($MUUID, $addable, true));
	check('the owner adds the project', RgProjects::add($rg, $P['owner'], $G, 'experimental', $PUUID) === $projName);
	check('it is no longer offered', !in_array($PUUID, array_column(RgProjects::addable($rg, $P['owner'], 'experimental'), 'project_id'), true));
	check('it cannot be added twice', refused(function () use ($rg, $G, $P, $PUUID) { RgProjects::add($rg, $P['owner'], $G, 'experimental', $PUUID); }) === 'in_group');
	$G2 = RgGroups::create($rg, $P['owner'], "{$PREFIX}Second lab $run");
	check('nor to a second group', refused(function () use ($rg, $G2, $P, $PUUID) { RgProjects::add($rg, $P['owner'], $G2, 'experimental', $PUUID); }) === 'in_group');
	check('a manager adds their own project', RgProjects::add($rg, $P['manager'], $G, 'experimental', $MUUID) === "{$PREFIX}Manager project $run");

	section('Levels through the group');
	$expect = array('manager' => 'editor', 'editor' => 'editor', 'contributor' => 'contributor', 'viewer' => 'viewer');
	foreach ($expect as $who => $level) {
		$l = RgProjects::level($rg, $P[$who], 'experimental', $PUUID);
		check("$who is $level in the owner's project", $l !== null && $l['level'] === $level && $l['group_id'] === $G);
	}
	check('a stranger has no level', RgProjects::level($rg, $P['outsider'], 'experimental', $PUUID) === null);
	check('nobody has a level in the project that is not in the group', RgProjects::level($rg, $P['editor'], 'experimental', $PRIVUUID) === null);
	$l = RgProjects::level($rg, $P['owner'], 'experimental', $MUUID);
	check('the group owner is an editor in the manager\'s project', $l !== null && $l['level'] === 'editor');
	$GP = (int)$db->get_var_prepared("SELECT id FROM strabogroups.projects WHERE project_id = $1", array($PUUID));
	$MGP = (int)$db->get_var_prepared("SELECT id FROM strabogroups.projects WHERE project_id = $1", array($MUUID));

	// ------------------------------------------------------------- reading
	section('Reading the project and the experiment');
	foreach ($ROLES as $who) {
		$p = page('GET', "$API/get_project.php?id=$PROJ", $S[$who]);
		$e = page('GET', "$API/get_experiment.php?id=$EOWN", $S[$who]);
		if ($who === 'outsider') {
			check('outsider: 404 for both', $p['code'] === 404 && $e['code'] === 404);
			continue;
		}
		$canChange = in_array($who, array('owner', 'manager', 'editor'), true);
		check("$who reads the project: role, flags", $p['code'] === 200 && $p['json']['name'] === $projName
			&& $p['json']['is_owner'] === ($who === 'owner') && $p['json']['can_edit'] === ($who === 'owner') && $p['json']['can_delete'] === false
			&& $p['json']['can_add_experiment'] === ($who !== 'viewer')
			&& $p['json']['role'] === ($who === 'owner' ? 'owner' : $expect[$who])
			&& count($p['json']['experiments']) === 1 && $p['json']['experiments'][0]['can_edit'] === $canChange, substr($p['body'], 0, 300));
		check("$who reads the experiment: flags", $e['code'] === 200 && $e['json']['experiment_id'] === "RGX-own-$run"
			&& $e['json']['can_edit'] === $canChange && $e['json']['can_delete'] === $canChange && $e['json']['is_owner'] === ($who === 'owner')
			&& $e['json']['can_link_sample'] === $canChange && $e['json']['owner_pkey'] === $P['owner']
			&& (isset($e['json']['project_owner_name']) ? $e['json']['project_owner_name'] : null) === ($who === 'owner' ? null : exp_access_person($db, $P['owner']))
			&& !empty($e['json']['save_token']) && $e['json']['data']['sample']['name'] === "RG sample $run", substr($e['body'], 0, 300));
	}
	check('members see who entered it', page('GET', "$API/get_experiment.php?id=$EOWN", $S['viewer'])['json']['entered_by'] === 'Test Owner');
	check('the project not in the group stays private', page('GET', "$API/get_project.php?id=$PRIV", $S['editor'])['code'] === 404);

	section('Lists');
	foreach ($ROLES as $who) {
		$list = page('GET', "$API/get_projects.php", $S[$who])['json']['projects'];
		$mine = array_values(array_filter($list, function ($x) use ($PROJ) { return $x['pkey'] === $PROJ; }));
		if ($who === 'outsider') {
			check('outsider: not listed', count($mine) === 0);
		} elseif ($who === 'owner') {
			check('owner: listed as their own', count($mine) === 1 && $mine[0]['is_owner'] === true && $mine[0]['role'] === 'owner' && !isset($mine[0]['group']));
		} else {
			check("$who: listed with group, owner and role", count($mine) === 1 && $mine[0]['is_owner'] === false && $mine[0]['role'] === $expect[$who]
				&& $mine[0]['group']['id'] === $G && $mine[0]['owner_name'] === 'Test Owner' && $mine[0]['can_edit'] === false
				&& $mine[0]['can_add_experiment'] === ($who !== 'viewer'), json_encode($mine));
		}
		check("$who: never the private project of someone else", $who === 'owner' || count(array_filter($list, function ($x) use ($PRIV) { return $x['pkey'] === $PRIV; })) === 0);
	}
	$load = page('GET', "$API/get_my_experiments.php", $S['contributor'])['json']['projects'];
	$lp = array_values(array_filter($load, function ($x) use ($PROJ) { return (int)$x['pkey'] === $PROJ; }));
	check('Load from Previous Experiment offers the group\'s experiments', count($lp) === 1 && count($lp[0]['experiments']) === 1);
	check('and not to a stranger', count(array_filter(page('GET', "$API/get_my_experiments.php", $S['outsider'])['json']['projects'],
		function ($x) use ($PROJ) { return (int)$x['pkey'] === $PROJ; })) === 0);

	// ---------------------------------------------------------------- adding
	section('Picking a sample to link: own ones and those used in the group (more in exp_samples_test.php)');
	$SIDOWN = page('GET', "$API/get_experiment.php?id=$EOWN", $S['owner'])['json']['data']['sample']['strabo_id'];
	$ownerName = exp_access_person($db, $P['owner']);
	$l = page('GET', "$API/get_my_samples.php?project=$PROJ", $S['owner']);
	check('the owner\'s list for their own project is their own list', $l['code'] === 200 && $l['json']['viewer_pkey'] === $P['owner'] && !isset($l['json']['owner_name'])
		&& in_array($SIDOWN, array_column($l['json']['samples'], 'id'), true));
	foreach (array('manager', 'editor', 'contributor') as $who) {
		$l = page('GET', "$API/get_my_samples.php?project=$PROJ", $S[$who]);
		check("$who is offered the sample used in this project, and otherwise only their own", $l['code'] === 200 && $l['json']['viewer_pkey'] === $P[$who] && $l['json']['owner_name'] === $ownerName
			&& in_array($SIDOWN, array_column($l['json']['samples'], 'id'), true)
			&& count(array_filter($l['json']['samples'], function ($x) use ($P, $who) { return !in_array((int)$x['userpkey'], array($P['owner'], $P[$who]), true); })) === 0, substr($l['body'], 0, 200));
	}
	check('a Viewer and a stranger are not', page('GET', "$API/get_my_samples.php?project=$PROJ", $S['viewer'])['code'] === 404
		&& page('GET', "$API/get_my_samples.php?project=$PROJ", $S['outsider'])['code'] === 404);
	check('nor is anyone for a project that is not in the group', page('GET', "$API/get_my_samples.php?project=$PRIV", $S['editor'])['code'] === 404);
	check('without a project, a member\'s list is their own and has none of the owner\'s', (function () use ($S, $API, $SIDOWN) {
		$l = page('GET', "$API/get_my_samples.php", $S['editor']);
		return $l['code'] === 200 && !in_array($SIDOWN, array_column($l['json']['samples'], 'id'), true);
	})());
	$g = page('GET', "$API/get_sample.php?id=$SIDOWN&project=$PROJ", $S['editor']);
	check('a member reads one of those samples through the project, without who it is shared with', $g['code'] === 200 && $g['json']['sample']['name'] === "RG sample $run"
		&& (int)$g['json']['sample']['userpkey'] === $P['owner'] && !array_key_exists('collaborators', $g['json']['sample']), substr($g['body'], 0, 200));
	check('a Viewer too (the name on the linked line); the owner as always', page('GET', "$API/get_sample.php?id=$SIDOWN&project=$PROJ", $S['viewer'])['code'] === 200
		&& array_key_exists('collaborators', page('GET', "$API/get_sample.php?id=$SIDOWN", $S['owner'])['json']['sample']));
	check('not without the project, not through another project, not a stranger, not someone else\'s sample', page('GET', "$API/get_sample.php?id=$SIDOWN", $S['editor'])['code'] === 404
		&& page('GET', "$API/get_sample.php?id=$SIDOWN&owner={$P['owner']}", $S['editor'])['code'] === 404
		&& page('GET', "$API/get_sample.php?id=$SIDOWN&project=$PRIV", $S['editor'])['code'] === 404
		&& page('GET', "$API/get_sample.php?id=$SIDOWN&project=$PROJ", $S['outsider'])['code'] === 404
		&& page('GET', "$API/get_sample.php?id=$SIDOWN&owner={$P['manager']}&project=$PROJ", $S['editor'])['code'] === 404);
	$linked = expBody("RGX-linked-$run", "RG sample $run");
	$linked['sample']['strabo_id'] = $SIDOWN;
	$r = page('POST', "$API/save_experiment.php", $S['editor'], null, array('project_pkey' => $PROJ, 'experiment_id' => "RGX-linked-$run", 'data' => $linked));
	check('an Editor\'s new experiment links to the owner\'s existing sample (no second sample is made)', $r['code'] === 200 && $r['json']['strabo_id'] === $SIDOWN
		&& (int)$db->get_var_prepared("SELECT count(*) FROM strabosamples.samples WHERE userpkey = $1 AND name = $2", array($P['owner'], "RG sample $run")) === 1, $r['body']);
	$r2 = page('POST', "$API/delete_experiment.php?id=" . (int)$r['json']['pkey'], $S['editor']);
	check('deleting that experiment leaves the sample to the owner\'s first experiment', $r2['code'] === 200
		&& (int)$db->get_var_prepared("SELECT count(*) FROM strabosamples.samples WHERE userpkey = $1 AND id::text = $2", array($P['owner'], $SIDOWN)) === 1
		&& page('GET', "$API/get_experiment.php?id=$EOWN", $S['owner'])['json']['data']['sample']['strabo_id'] === $SIDOWN);
	check('the sample\'s own page opens for a member', page('GET', "/samples/{$P['owner']}/$SIDOWN", $S['editor'])['code'] === 200);

	section('Adding experiments');
	$made = array();
	foreach ($ROLES as $who) {
		if ($who === 'owner') {
			continue;
		}
		$r = page('POST', "$API/save_experiment.php", $S[$who], null,
			array('project_pkey' => $PROJ, 'experiment_id' => "RGX-$who-$run", 'data' => expBody("RGX-$who-$run", $who === 'contributor' ? "RG contributor sample $run" : '')));
		if ($who === 'viewer') {
			check('viewer: 403', $r['code'] === 403 && strpos($r['json']['error'], 'permission to add') !== false, $r['body']);
		} elseif ($who === 'outsider') {
			check('outsider: 404', $r['code'] === 404, $r['body']);
		} else {
			$made[$who] = (int)$r['json']['pkey'];
			$row = $db->get_row_prepared("SELECT userpkey, created_by, modified_by FROM straboexp.experiment WHERE pkey = $1", array($made[$who]));
			check("$who adds one: it belongs to the project's owner, entered by $who", $r['code'] === 200 && $made[$who] > 0
				&& (int)$row->userpkey === $P['owner'] && (int)$row->created_by === $P[$who] && (int)$row->modified_by === $P[$who], $r['body']);
		}
	}
	check('nothing was added for the viewer or the stranger',
		(int)$db->get_var_prepared("SELECT count(*) FROM straboexp.experiment WHERE project_pkey = $1", array($PROJ)) === 4);
	$sid = page('GET', "$API/get_experiment.php?id={$made['contributor']}", $S['contributor'])['json']['data']['sample']['strabo_id'];
	check('the contributor\'s sample is the project owner\'s sample', !empty($sid)
		&& (int)$db->get_var_prepared("SELECT userpkey FROM strabosamples.samples WHERE id = $1", array($sid)) === $P['owner'], (string)$sid);
	check('a contributor cannot add to a project outside the group', page('POST', "$API/save_experiment.php", $S['contributor'], null,
		array('project_pkey' => $PRIV, 'experiment_id' => 'x', 'data' => expBody('x')))['code'] === 404);

	// --------------------------------------------------------------- changing
	section('Changing experiments');
	$save = function ($who, $pkey, $id, $token = null, $sampleName = '') use ($S, $API) {
		$body = array('pkey' => $pkey, 'experiment_id' => $id, 'data' => expBody($id, $sampleName));
		if ($token !== null) {
			$body['save_token'] = $token;
		}
		return page('POST', "$API/save_experiment.php", $S[$who], null, $body);
	};
	$idOf = function ($pkey) use ($db) {
		return $db->get_var_prepared("SELECT id FROM straboexp.experiment WHERE pkey = $1", array($pkey));
	};
	$r = $save('viewer', $EOWN, 'viewer-was-here');
	check('viewer cannot change: 403, nothing changed', $r['code'] === 403 && $idOf($EOWN) === "RGX-own-$run");
	$r = $save('outsider', $EOWN, 'outsider-was-here');
	check('outsider cannot change: 404, nothing changed', $r['code'] === 404 && $idOf($EOWN) === "RGX-own-$run");
	$r = $save('contributor', $EOWN, 'contributor-was-here');
	check('contributor cannot change the owner\'s experiment: 403 with the reason', $r['code'] === 403
		&& strpos($r['json']['error'], 'only the experiments you entered') !== false && $idOf($EOWN) === "RGX-own-$run");
	$r = $save('contributor', $made['editor'], 'contributor-was-here');
	check('nor the editor\'s', $r['code'] === 403 && $idOf($made['editor']) === "RGX-editor-$run");
	$r = $save('contributor', $made['contributor'], "RGX-contributor2-$run", null, "RG contributor sample $run");
	check('contributor changes their own', $r['code'] === 200 && $idOf($made['contributor']) === "RGX-contributor2-$run", $r['body']);
	$r = $save('editor', $made['contributor'], "RGX-contributor3-$run", null, "RG contributor sample renamed $run");
	$row = $db->get_row_prepared("SELECT userpkey, created_by, modified_by FROM straboexp.experiment WHERE pkey = $1", array($made['contributor']));
	check('editor changes the contributor\'s: still entered by the contributor, saved by the editor', $r['code'] === 200
		&& (int)$row->created_by === $P['contributor'] && (int)$row->modified_by === $P['editor'] && (int)$row->userpkey === $P['owner']);
	check('the contributor still may change it afterwards', $save('contributor', $made['contributor'], "RGX-contributor4-$run", null, "RG contributor sample renamed $run")['code'] === 200);
	check('manager changes the owner\'s experiment', $save('manager', $EOWN, "RGX-own2-$run")['code'] === 200 && $idOf($EOWN) === "RGX-own2-$run");
	check('owner changes the editor\'s experiment', $save('owner', $made['editor'], "RGX-editor2-$run")['code'] === 200);
	check('a sample changed by members is the same sample, still the owner\'s (the owner\'s own was emptied by a save without one)', (int)$db->get_var_prepared(
		"SELECT count(*) FROM strabosamples.samples WHERE userpkey <> $1 AND id::text IN (SELECT s.strabo_id::text FROM straboexp.sample s JOIN straboexp.experiment e ON e.pkey = s.experiment_pkey WHERE e.project_pkey = $2)",
		array($P['owner'], $PROJ)) === 0
		&& (int)$db->get_var_prepared(
		"SELECT count(*) FROM strabosamples.samples WHERE userpkey = $1 AND id::text IN (SELECT s.strabo_id::text FROM straboexp.sample s JOIN straboexp.experiment e ON e.pkey = s.experiment_pkey WHERE e.project_pkey = $2)",
		array($P['owner'], $PROJ)) === 1
		&& $db->get_var_prepared("SELECT name FROM strabosamples.samples WHERE id = $1 AND userpkey = $2", array($sid, $P['owner'])) === "RG contributor sample renamed $run");

	section('Someone else saved first');
	$tokEditor = page('GET', "$API/get_experiment.php?id=$EOWN", $S['editor'])['json']['save_token'];
	$tokOwner = page('GET', "$API/get_experiment.php?id=$EOWN", $S['owner'])['json']['save_token'];
	check('both loaded the same copy', $tokEditor === $tokOwner && $tokEditor !== '');
	$r = $save('owner', $EOWN, "RGX-own3-$run", $tokOwner);
	check('the first save goes through and answers a new token', $r['code'] === 200 && !empty($r['json']['save_token']) && $r['json']['save_token'] !== $tokOwner, $r['body']);
	$versionsBefore = (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.versions WHERE uuid = $1", array($PUUID));
	$r2 = $save('editor', $EOWN, "RGX-editor-overwrites-$run", $tokEditor);
	check('the second is refused: 409, names who saved, nothing changed', $r2['code'] === 409 && $r2['json']['conflict'] === true
		&& $r2['json']['saved_by'] === 'Test Owner' && strpos($r2['json']['error'], 'Test Owner') !== false && $idOf($EOWN) === "RGX-own3-$run", $r2['body']);
	check('no version snapshot was made for the refused save',
		(int)$db->get_var_prepared("SELECT count(*) FROM straboexp.versions WHERE uuid = $1", array($PUUID)) === $versionsBefore);
	$fresh = page('GET', "$API/get_experiment.php?id=$EOWN", $S['editor'])['json']['save_token'];
	check('after loading again the save goes through', $fresh === $r['json']['save_token'] && $save('editor', $EOWN, "RGX-own4-$run", $fresh)['code'] === 200);
	check('the owner\'s own older copy is refused too', $save('owner', $EOWN, 'stale', $r['json']['save_token'])['code'] === 409);
	check('a save without a token is not checked (older pages)', $save('owner', $EOWN, "RGX-own5-$run")['code'] === 200);
	check('saved by is shown', page('GET', "$API/get_experiment.php?id=$EOWN", $S['viewer'])['json']['saved_by'] === 'Test Owner');

	// ----------------------------------------------- the project's own things
	section('The project itself stays with its owner');
	foreach (array('manager', 'editor', 'contributor', 'viewer', 'outsider') as $who) {
		$a = page('POST', "$API/save_project.php", $S[$who], null, array('pkey' => $PROJ, 'name' => 'Taken over', 'description' => ''));
		$b = page('GET', "$API/project_public.php?projectid=$PROJ&state=public", $S[$who]);
		$c = page('POST', "$API/delete_project.php?id=$PROJ", $S[$who]);
		$row = $db->get_row_prepared("SELECT name, ispublic FROM straboexp.project WHERE pkey = $1", array($PROJ));
		check("$who cannot rename, publish or delete it", $a['code'] === 404 && $b['code'] !== 200 && $c['code'] === 404
			&& $row && $row->name === $projName && $row->ispublic === 'f', "{$a['code']} {$b['code']} {$c['code']}");
	}
	$ver = (int)$db->get_var_prepared("SELECT max(pkey) FROM straboexp.versions WHERE uuid = $1", array($PUUID));
	check('versions were saved, under the owner', $ver > 0
		&& (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.versions WHERE uuid = $1 AND userpkey <> $2", array($PUUID, $P['owner'])) === 0);
	page('GET', "$API/activate_version.php?p=$ver", $S['editor']);
	check('an editor cannot restore a version', (int)$db->get_var_prepared("SELECT pkey FROM straboexp.project WHERE uuid = $1", array($PUUID)) === $PROJ);

	// ------------------------------------------------------------ downloads
	section('Downloads and overviews');
	$marker = "RGX-own5-$run";
	$reads = array(
		'JSON download (experiment)' => array("$API/download_experiment.php?id=$EOWN", $marker),
		'JSON download (project)'    => array("$API/download_project.php?id=$PROJ", $marker),
		'PDF (experiment)'           => array("$API/download_pdf.php?id=$EOWN", '%PDF'),
		'PDF (project)'              => array("$API/download_project_pdf.php?id=$PROJ", '%PDF'),
		'download page (experiment)' => array("/experimental/download_experiment.php?u=$EOWNUUID", $marker),
		'download page (project)'    => array("/experimental/download_project.php?u=$PUUID", htmlspecialchars($projName)),
		'overview (experiment)'      => array("/experimental/overview_experiment.php?u=$EOWNUUID", $marker),
		'overview (project)'         => array("/experimental/overview_project.php?u=$PUUID", $marker),
	);
	foreach ($reads as $label => $x) {
		$ok = array();
		foreach ($ROLES as $who) {
			$r = page('GET', $x[0], $S[$who]);
			$has = strpos($r['body'], $x[1]) !== false;
			$ok[$who] = $who === 'outsider' ? !$has : ($has && $r['code'] === 200);
		}
		check("$label: every member, not the stranger", !in_array(false, $ok, true), json_encode($ok));
	}

	section('The /expdb/ read functions (the Field app)');
	foreach ($ROLES as $who) {
		$e = exp_read_experiment($db, $neodb, $P[$who], $EOWN);
		$p = exp_read_project($db, $neodb, $P[$who], $PROJ);
		if ($who === 'outsider') {
			check('outsider: nothing', $e === null && $p === null);
		} else {
			check("$who reads the experiment and the whole project", $e !== null && $e->experiment_id === $marker && $e->is_owner === ($who === 'owner')
				&& $p !== null && count($p->experiments) === 4);
		}
	}
	check('a member\'s own project list is still only their own', count(array_filter(exp_read_my_projects($db, $P['editor']),
		function ($x) use ($PROJ) { return $x->pkey === $PROJ; })) === 0);

	// -------------------------------------------------------------- deleting
	section('Deleting experiments');
	$del = function ($who, $pkey) use ($S, $API) {
		return page('POST', "$API/delete_experiment.php?id=$pkey", $S[$who]);
	};
	$exists = function ($pkey) use ($db) {
		return (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.experiment WHERE pkey = $1", array($pkey)) === 1;
	};
	check('viewer cannot delete: 403', $del('viewer', $EOWN)['code'] === 403 && $exists($EOWN));
	check('outsider cannot delete: 404', $del('outsider', $EOWN)['code'] === 404 && $exists($EOWN));
	$r = $del('contributor', $made['editor']);
	check('contributor cannot delete the editor\'s: 403 with the reason', $r['code'] === 403 && strpos($r['json']['error'], 'only the experiments you entered') !== false && $exists($made['editor']));
	check('contributor deletes their own, and its sample goes from the owner\'s samples', $del('contributor', $made['contributor'])['code'] === 200 && !$exists($made['contributor'])
		&& (int)$db->get_var_prepared("SELECT count(*) FROM strabosamples.samples WHERE id = $1", array($sid)) === 0);
	check('editor deletes the manager\'s', $del('editor', $made['manager'])['code'] === 200 && !$exists($made['manager']));

	// ------------------------------------------------------------ exceptions
	section('A level for one person on one project');
	check('a manager or an editor cannot set it on someone else\'s project', refused(function () use ($rg, $G, $GP, $P) { RgProjects::setAccess($rg, $P['manager'], $G, $GP, $P['viewer'], 'editor'); }) === 'forbidden'
		&& refused(function () use ($rg, $G, $GP, $P) { RgProjects::setAccess($rg, $P['editor'], $G, $GP, $P['viewer'], 'editor'); }) === 'forbidden');
	RgProjects::setAccess($rg, $P['owner'], $G, $MGP, $P['viewer'], 'editor');
	check('the group owner sets it on a manager\'s project', page('GET', "$API/get_project.php?id=$MPROJ", $S['viewer'])['json']['role'] === 'editor');
	RgProjects::setAccess($rg, $P['manager'], $G, $MGP, $P['viewer'], 'default');
	check('and the manager, whose project it is, sets it back', page('GET', "$API/get_project.php?id=$MPROJ", $S['viewer'])['json']['role'] === 'viewer');
	check('not for a manager', refused(function () use ($rg, $G, $GP, $P) { RgProjects::setAccess($rg, $P['owner'], $G, $GP, $P['manager'], 'viewer'); }) === 'forbidden');
	check('not for someone outside the group', refused(function () use ($rg, $G, $GP, $P) { RgProjects::setAccess($rg, $P['owner'], $G, $GP, $P['outsider'], 'viewer'); }) === 'not_found');
	check('not a made-up level', refused(function () use ($rg, $G, $GP, $P) { RgProjects::setAccess($rg, $P['owner'], $G, $GP, $P['viewer'], 'owner'); }) === 'bad_request');
	RgProjects::setAccess($rg, $P['owner'], $G, $GP, $P['viewer'], 'editor');
	check('the viewer is an editor here', $save('viewer', $EOWN, "RGX-own6-$run")['code'] === 200
		&& page('GET', "$API/get_project.php?id=$PROJ", $S['viewer'])['json']['role'] === 'editor');
	check('and still a viewer in the manager\'s project', page('GET', "$API/get_project.php?id=$MPROJ", $S['viewer'])['json']['role'] === 'viewer');
	RgProjects::setAccess($rg, $P['owner'], $G, $GP, $P['editor'], 'none');
	check('the editor no longer sees this project', page('GET', "$API/get_project.php?id=$PROJ", $S['editor'])['code'] === 404
		&& page('GET', "$API/get_experiment.php?id=$EOWN", $S['editor'])['code'] === 404 && $save('editor', $EOWN, 'hidden')['code'] === 404
		&& count(array_filter(page('GET', "$API/get_projects.php", $S['editor'])['json']['projects'], function ($x) use ($PROJ) { return $x['pkey'] === $PROJ; })) === 0
		&& exp_read_project($db, $neodb, $P['editor'], $PROJ) === null);
	check('but still the manager\'s project', page('GET', "$API/get_project.php?id=$MPROJ", $S['editor'])['code'] === 200);
	$listing = RgProjects::listing($rg, RgGroups::group($rg, $G, $P['editor']), $P['editor']);
	check('the group page hides it from them too', count($listing) === 1 && $listing[0]['projectId'] === $MUUID);
	$listing = RgProjects::listing($rg, RgGroups::group($rg, $G, $P['owner']), $P['owner']);
	$mineL = array_values(array_filter($listing, function ($x) use ($PUUID) { return $x['projectId'] === $PUUID; }));
	check('the owner sees both levels set on their project, and none on the manager\'s', count($listing) === 2 && count($mineL) === 1
		&& $mineL[0]['exceptions'] == array($P['viewer'] => 'editor', $P['editor'] => 'none') && $mineL[0]['myLevel'] === 'owner');
	check('the member list counts them', RgProjects::exceptionCounts($rg, $G) == array($P['viewer'] => 1, $P['editor'] => 1));
	RgProjects::setAccess($rg, $P['owner'], $G, $GP, $P['editor'], 'default');
	RgProjects::setAccess($rg, $P['owner'], $G, $GP, $P['viewer'], 'viewer');
	check('back to the group role, for both', (int)$db->get_var_prepared("SELECT count(*) FROM strabogroups.project_access WHERE group_project_id = $1 AND access <> 'default'", array($GP)) === 0
		&& page('GET', "$API/get_project.php?id=$PROJ", $S['editor'])['json']['role'] === 'editor' && $save('viewer', $EOWN, 'no more')['code'] === 403);
	RgGroups::changeRole($rg, $P['owner'], $G, $P['viewer'], 'contributor');
	check('a role change in the group applies at once', page('GET', "$API/get_project.php?id=$PROJ", $S['viewer'])['json']['role'] === 'contributor');
	RgGroups::changeRole($rg, $P['owner'], $G, $P['viewer'], 'viewer');

	// ----------------------------------------------------------------- pages
	section('Pages');
	$body = page('GET', '/my_experimental_data', $S['contributor'])['body'];
	check('My StraboExperimental Data lists the group\'s project with group, owner and role', strpos($body, htmlspecialchars($projName)) !== false
		&& strpos($body, "{$PREFIX}Lab $run") !== false && strpos($body, 'Owner: Test Owner') !== false && strpos($body, 'Your role: Contributor') !== false);
	$mine = substr($body, strpos($body, htmlspecialchars($projName)));
	$mine = substr($mine, 0, strpos($mine, '</section>'));
	check('a contributor is offered Add Experiment and no project settings', strpos($mine, 'value="newexperiment"') !== false
		&& strpos($mine, 'value="edit">Edit Project') === false && strpos($mine, 'value="delete">Delete Project') === false
		&& strpos($mine, 'value="doi"') === false && strpos($mine, 'Public?') === false);
	check('and Edit only on... nothing here (none is theirs), with Entered By shown', substr_count($mine, '<option value="edit">Edit</option>') === 0
		&& strpos($mine, 'Entered&nbsp;By') !== false && substr_count($mine, '<option value="view">View</option>') === 2);
	$body = page('GET', '/my_experimental_data', $S['viewer'])['body'];
	$mine = substr($body, strpos($body, htmlspecialchars($projName)));
	$mine = substr($mine, 0, strpos($mine, '</section>'));
	check('a viewer is offered no Add Experiment, Edit or Delete', strpos($mine, 'Your role: Viewer') !== false && strpos($mine, 'value="newexperiment"') === false
		&& strpos($mine, '>Edit</option>') === false && strpos($mine, '>Delete</option>') === false && strpos($mine, 'value="download"') !== false);
	$body = page('GET', '/my_experimental_data', $S['owner'])['body'];
	$mine = substr($body, strpos($body, htmlspecialchars($projName)));
	$mine = substr($mine, 0, strpos($mine, '</section>'));
	check('the owner sees the group it is shared with, and everything as before', strpos($mine, 'Shared with the research group') !== false
		&& strpos($mine, 'value="edit">Edit Project') !== false && strpos($mine, 'value="doi"') !== false && strpos($mine, 'Public?') !== false
		&& substr_count($mine, '<option value="edit">Edit</option>') === 2);
	check('a stranger\'s page does not have it', strpos(page('GET', '/my_experimental_data', $S['outsider'])['body'], htmlspecialchars($projName)) === false);

	$csrf = function ($who) use ($S) {
		return preg_match('/name="csrf" value="([0-9a-f]{64})"/', page('GET', '/my_research_groups', $S[$who])['body'], $m) ? $m[1] : '';
	};
	$CO = $csrf('owner');
	$CE = $csrf('editor');
	$body = page('GET', "/research_group?g=$G", $S['owner'])['body'];
	check('the group page lists the projects, with the owner\'s level table and the add form', strpos($body, '<h3>Projects <small>2</small></h3>') !== false
		&& strpos($body, htmlspecialchars($projName)) !== false && strpos($body, "Manager project $run") !== false
		&& strpos($body, 'Who can do what in this project') !== false && strpos($body, 'Add to Group') !== false
		&& strpos($body, htmlspecialchars("{$PREFIX}Private $run")) !== false && substr_count($body, 'Take Out of Group</button>') === 1 && substr_count($body, 'Take Out, Keep a Copy</button>') === 1);
	check('as cards, each built the same: kind and counts, owner and my role, the experiments saved last with who saved them, Overview and Add Experiment', substr_count($body, 'class="rgCard"') === 2
		&& substr_count($body, 'class="rgCardHead"') === 2 && substr_count($body, '<div class="rgSub">Recently saved</div>') === 2
		&& strpos($body, '<span class="rgLabel">Your role</span>Owner') !== false && strpos($body, '<span class="rgLabel">Your role</span>Editor') !== false
		&& preg_match('#<a href="/experimental/view_experiment\?e=\d+">RGX-[^<]+</a>\s*<span>[A-Z][a-z]{2} \d\d, \d{4} &middot; [^<]+</span>#', $body) === 1
		&& strpos($body, "/experimental/add_experiment?ppk=$PROJ\"") !== false && strpos($body, "/experimental/overview_project.php?u=$PUUID\"") !== false, '');
	check('the group\'s own panel counts projects and members, and the parts come in order: group, projects, people', strpos($body, '<b>2</b><span>projects</span>') !== false
		&& strpos($body, '<b>5</b><span>members</span>') !== false && strpos($body, '<b>You</b><span>owner</span>') !== false && strpos($body, '<b>Owner</b><span>your role</span>') !== false
		&& strpos($body, 'rgHero') < strpos($body, '<h3>Projects ') && strpos($body, '<h3>Projects ') < strpos($body, '<h3>People '));
	$body = page('GET', "/research_group?g=$G", $S['editor'])['body'];
	check('an editor with no project of their own sees the projects and can change nothing about them', strpos($body, htmlspecialchars($projName)) !== false
		&& strpos($body, 'Who can do what') === false && strpos($body, 'Add to Group') === false && strpos($body, 'Take Out of Group') === false
		&& strpos($body, "/experimental/add_experiment?ppk=$PROJ\"") !== false && strpos($body, '<b>Test Owner</b><span>owner</span>') !== false && strpos($body, '<b>Editor</b><span>your role</span>') !== false);
	$body = page('GET', "/research_group?g=$G", $S['viewer'])['body'];
	check('a viewer gets the cards with Overview and no Add Experiment', strpos($body, '<span class="rgLabel">Your role</span>Viewer') !== false && strpos($body, 'overview_project.php') !== false
		&& strpos($body, '/experimental/add_experiment') === false);
	page('POST', '/research_group_action', $S['owner'], array('gid' => $G, 'csrf' => $CO, 'action' => 'access', 'gpid' => $GP, 'pkey' => $P['viewer'], 'access' => 'none'));
	$body = page('GET', "/research_group?g=$G", $S['owner'])['body'];
	check('the owner sets a level from the page', RgProjects::level($rg, $P['viewer'], 'experimental', $PUUID) === null
		&& strpos($body, 'no longer sees') !== false && strpos($body, 'differs on 1 project') !== false && strpos($body, '(1 set here)') !== false);
	$r = page('POST', '/research_group_action', $S['owner'], array('gid' => $G, 'csrf' => $CO, 'action' => 'access', 'gpid' => $GP, 'pkey' => $P['editor'], 'access' => 'viewer', 'ajax' => '1'));
	check('the level picker saves in place: JSON answer with the counts, no redirect', $r['code'] === 200 && $r['location'] === '' && $r['json']['ok'] === true
		&& $r['json']['setHere'] === 2 && $r['json']['differs'] === 1 && RgProjects::level($rg, $P['editor'], 'experimental', $PUUID)['level'] === 'viewer', $r['body']);
	$r = page('POST', '/research_group_action', $S['owner'], array('gid' => $G, 'csrf' => $CO, 'action' => 'access', 'gpid' => $GP, 'pkey' => $P['editor'], 'access' => 'editor', 'ajax' => '1'));
	check('choosing the group role itself clears the level', $r['json']['ok'] === true && $r['json']['setHere'] === 1 && $r['json']['differs'] === 0
		&& strpos($r['json']['text'], 'as in the rest of the group') !== false);
	check('that answer leaves no message waiting for the next page', strpos(page('GET', "/research_group?g=$G", $S['owner'])['body'], 'rgResult') === strpos(page('GET', "/research_group?g=$G", $S['owner'])['body'], 'rgResult')
		&& strpos(page('GET', "/research_group?g=$G", $S['owner'])['body'], '<div class="rgResult') === false);
	$r = page('POST', '/research_group_action', $S['owner'], array('gid' => $G, 'csrf' => $CO, 'action' => 'role', 'pkey' => $P['viewer'], 'role' => 'viewer', 'ajax' => '1'));
	check('the role picker saves in place too', $r['json']['ok'] === true && $r['json']['roleLabel'] === 'Viewer');
	$r = page('POST', '/research_group_action', $S['editor'], array('gid' => $G, 'csrf' => $CE, 'action' => 'access', 'gpid' => $GP, 'pkey' => $P['viewer'], 'access' => 'editor', 'ajax' => '1'));
	check('a refusal in place: ok false with the reason', $r['json']['ok'] === false && strpos($r['json']['text'], 'Only the project') !== false);
	check('the level list is not a table inside the table', strpos(page('GET', "/research_group?g=$G", $S['owner'])['body'], 'class="rgLevel"') !== false);
	page('POST', '/research_group_action', $S['editor'], array('gid' => $G, 'csrf' => $CE, 'action' => 'access', 'gpid' => $GP, 'pkey' => $P['viewer'], 'access' => 'editor'));
	page('POST', '/research_group_action', $S['editor'], array('gid' => $G, 'csrf' => $CE, 'action' => 'remove_project', 'gpid' => $GP));
	page('POST', '/research_group_action', $S['editor'], array('gid' => $G, 'csrf' => $CE, 'action' => 'add_project', 'project_id' => $PRIVUUID));
	check('an editor\'s forms change nothing', RgProjects::level($rg, $P['viewer'], 'experimental', $PUUID) === null
		&& (int)$db->get_var_prepared("SELECT count(*) FROM strabogroups.projects WHERE group_id = $1", array($G)) === 2);
	page('POST', '/research_group_action', $S['owner'], array('gid' => $G, 'csrf' => $CO, 'action' => 'access', 'gpid' => $GP, 'pkey' => $P['viewer'], 'access' => 'default'));
	page('POST', '/research_group_action', $S['owner'], array('gid' => $G, 'csrf' => $CO, 'action' => 'add_project', 'app' => 'experimental', 'project_id' => $PRIVUUID));
	check('the owner adds a project from the page', RgProjects::level($rg, $P['editor'], 'experimental', $PRIVUUID) !== null
		&& strpos(page('GET', "/research_group?g=$G", $S['owner'])['body'], 'is now in the group') !== false);
	$PGP = (int)$db->get_var_prepared("SELECT id FROM strabogroups.projects WHERE project_id = $1", array($PRIVUUID));
	page('POST', '/research_group_action', $S['owner'], array('gid' => $G, 'csrf' => $CO, 'action' => 'remove_project', 'gpid' => $PGP));
	check('and takes it out again: members lose it', RgProjects::level($rg, $P['editor'], 'experimental', $PRIVUUID) === null
		&& page('GET', "$API/get_project.php?id=$PRIV", $S['editor'])['code'] === 404);
	check('the group owner can take out a manager\'s project, an editor cannot', refused(function () use ($rg, $G, $MGP, $P) { RgProjects::remove($rg, $P['editor'], $G, $MGP); }) === 'forbidden'
		&& RgProjects::remove($rg, $P['owner'], $G, $MGP) === "{$PREFIX}Manager project $run");
	RgProjects::add($rg, $P['manager'], $G, 'experimental', $MUUID);

	// -------------------------------------------------------------- versions
	section('Restoring a version');
	$before = (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.experiment WHERE project_pkey = $1", array($PROJ));
	$verAll = (int)$db->get_var_prepared(
		"SELECT max(pkey) FROM straboexp.versions WHERE uuid = $1 AND experimentcount = 4", array($PUUID));
	check('there is a version from when the project held four experiments', $verAll > 0 && $before === 2, "before=$before ver=$verAll");
	page('GET', "$API/activate_version.php?p=$verAll", $S['owner']);
	$NEWPROJ = (int)$db->get_var_prepared("SELECT pkey FROM straboexp.project WHERE uuid = $1", array($PUUID));
	$rows = (array)$db->get_results_prepared("SELECT id, userpkey, created_by, modified_by FROM straboexp.experiment WHERE project_pkey = $1", array($NEWPROJ));
	$by = array();
	foreach ($rows as $x) {
		$by[$x->id] = $x;
	}
	check('the owner restores it: the project has a new number and four experiments again', $NEWPROJ > 0 && $NEWPROJ !== $PROJ && count($rows) === 4, "new=$NEWPROJ n=" . count($rows) . ' ' . implode(',', array_keys($by)));
	$cid = null;
	foreach (array_keys($by) as $id) {
		if (strpos($id, 'RGX-contributor') === 0) {
			$cid = $id;
		}
	}
	check('each is still the owner\'s, and the contributor\'s is still entered by the contributor', $cid !== null
		&& (int)$by[$cid]->created_by === $P['contributor'] && count(array_filter($rows, function ($x) use ($P) { return (int)$x->userpkey !== $P['owner']; })) === 0);
	check('the project is still in the group for every member', page('GET', "$API/get_project.php?id=$NEWPROJ", $S['viewer'])['code'] === 200
		&& page('GET', "$API/get_project.php?id=$NEWPROJ", $S['editor'])['json']['role'] === 'editor');
	$cpk = (int)$db->get_var_prepared("SELECT pkey FROM straboexp.experiment WHERE project_pkey = $1 AND id = $2", array($NEWPROJ, $cid));
	check('so the contributor can change theirs again, and not the others', $save('contributor', $cpk, "RGX-contributor9-$run")['code'] === 200
		&& $save('contributor', (int)$db->get_var_prepared("SELECT pkey FROM straboexp.experiment WHERE project_pkey = $1 AND id LIKE 'RGX-editor%'", array($NEWPROJ)), 'no')['code'] === 403);
	$PROJ = $NEWPROJ;
	$EOWN = (int)$db->get_var_prepared("SELECT pkey FROM straboexp.experiment WHERE project_pkey = $1 AND id LIKE 'RGX-own%'", array($PROJ));

	// ---------------------------------------------------------------- leaving
	section('Leaving the group ends access, the data stays');
	RgGroups::remove($rg, $P['owner'], $G, $P['contributor']);
	check('a removed contributor reads nothing', page('GET', "$API/get_project.php?id=$PROJ", $S['contributor'])['code'] === 404
		&& $save('contributor', $cpk, 'gone')['code'] === 404 && page('GET', "/experimental/overview_project.php?u=$PUUID", $S['contributor'])['code'] !== 500
		&& strpos(page('GET', "/experimental/overview_project.php?u=$PUUID", $S['contributor'])['body'], "RGX-") === false);
	check('what they entered is still there, under the owner', (int)$db->get_var_prepared("SELECT userpkey FROM straboexp.experiment WHERE pkey = $1", array($cpk)) === $P['owner']);
	check('an invited person who has not accepted reads nothing', (function () use ($rg, $G, $P, $U, $S, $API, $PROJ) {
		RgGroups::invite($rg, $P['owner'], $G, $U['contributor']['email'], 'editor');
		return page('GET', "$API/get_project.php?id=$PROJ", $S['contributor'])['code'] === 404;
	})());
	$pg = page('GET', '/my_experimental_data', $S['contributor']);
	check('the invitation waits on My StraboExperimental Data too, with Accept and Decline', $pg['code'] === 200
		&& strpos($pg['body'], 'You have been invited to join the following research groups') !== false && strpos($pg['body'], "{$PREFIX}Lab $run") !== false
		&& strpos($pg['body'], 'name="from" value="experimental"') !== false && strpos($pg['body'], 'value="accept"') !== false && strpos($pg['body'], 'value="decline"') !== false);
	check('someone without an invitation sees no such block there', strpos(page('GET', '/my_experimental_data', $S['outsider'])['body'], 'You have been invited') === false);
	$tok = $db->get_var_prepared("SELECT invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($G, $P['contributor']));
	preg_match('/name="csrf" value="([0-9a-f]+)"/', $pg['body'], $mm);
	$r = page('POST', '/research_group_action', $S['contributor'], array('gid' => $G, 'csrf' => $mm[1], 'action' => 'accept', 'token' => $tok, 'from' => 'experimental'));
	$pg = page('GET', '/my_experimental_data', $S['contributor']);
	check('accepted there: back on that page, told so, and the group\'s project is listed', $r['code'] === 302 && $r['location'] === '/my_experimental_data'
		&& strpos($pg['body'], 'You joined') !== false && strpos($pg['body'], 'You have been invited') === false && strpos($pg['body'], htmlspecialchars($projName)) !== false);
	check('the message is shown once', strpos(page('GET', '/my_experimental_data', $S['contributor'])['body'], 'You joined') === false);
	check('My Research Groups still shows invitations the same way', (function () use ($rg, $G, $P, $U, $S) {
		RgGroups::invite($rg, $P['owner'], $G, $U['outsider']['email'], 'viewer');
		$b = page('GET', '/my_research_groups', $S['outsider'])['body'];
		$ok = strpos($b, 'You have been invited to join the following research groups') !== false && strpos($b, 'name="from"') === false;
		RgGroups::remove($rg, $P['owner'], $G, $P['outsider']);
		return $ok;
	})());
	RgGroups::leave($rg, $P['manager'], $G);
	check('a manager who leaves takes their project along (the group\'s copy: project_copy_test.php)', page('GET', "$API/get_project.php?id=$MPROJ", $S['editor'])['code'] === 404
		&& page('GET', "$API/get_project.php?id=$PROJ", $S['manager'])['code'] === 404
		&& page('GET', "$API/get_project.php?id=$MPROJ", $S['manager'])['json']['is_owner'] === true);
	RgGroups::delete($rg, $P['owner'], $G);
	check('a deleted group gives nobody access', page('GET', "$API/get_project.php?id=$PROJ", $S['editor'])['code'] === 404
		&& page('GET', "$API/get_experiment.php?id=$EOWN", $S['viewer'])['code'] === 404
		&& page('GET', "$API/get_project.php?id=$PROJ", $S['owner'])['json']['is_owner'] === true);
	check('its project can go into another group', RgProjects::add($rg, $P['owner'], $G2, 'experimental', $PUUID) === $projName);

	section('Public projects and deleting a project');
	page('GET', "$API/project_public.php?projectid=$PROJ&state=public", $S['owner']);
	$p = page('GET', "$API/get_project.php?id=$PROJ", $S['outsider']);
	check('a public project is read by a stranger, who can change nothing', $p['code'] === 200 && $p['json']['role'] === null && $p['json']['can_add_experiment'] === false
		&& $p['json']['experiments'][0]['can_edit'] === false && $save('outsider', $EOWN, 'public')['code'] === 403
		&& $del('outsider', $EOWN)['code'] === 403 && page('POST', "$API/save_experiment.php", $S['outsider'], null,
			array('project_pkey' => $PROJ, 'experiment_id' => 'x', 'data' => expBody('x')))['code'] === 403);
	page('GET', "$API/project_public.php?projectid=$PROJ&state=private", $S['owner']);
	$r = page('POST', "$API/delete_project.php?id=$PROJ", $S['owner']);
	check('its owner cannot delete it while it is in a group', $r['code'] === 409 && strpos($r['json']['error'], 'Take it out of the group first') !== false);
	RgProjects::remove($rg, $P['owner'], $G2, (int)$db->get_var_prepared("SELECT id FROM strabogroups.projects WHERE project_id = $1", array($PUUID)));
	$r = page('POST', "$API/delete_project.php?id=$PROJ", $S['owner']);
	check('taken out, they delete it', $r['code'] === 200
		&& (int)$db->get_var_prepared("SELECT count(*) FROM strabogroups.projects WHERE project_id = $1", array($PUUID)) === 0);

} finally {
	cleanup();
	foreach ($sessionFiles as $f) {
		@unlink($f);
	}
}

echo "\n" . (count($failures) === 0 ? 'ALL PASSED' : count($failures) . ' FAILED: ' . implode('; ', $failures)) . "\n";
exit(count($failures) === 0 ? 0 : 1);
