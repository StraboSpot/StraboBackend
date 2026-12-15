<?php
/**
 * File: exp_sections_test.php
 * Description: Two people in one StraboExperimental experiment: the save by
 *              section (different sections both saved, the same section
 *              refused for the second person and counted, the rest of that
 *              save still written), two saves in the same moment, the
 *              sample left alone by a save that does not carry it, who is
 *              editing, and a save to an experiment deleted meanwhile.
 *
 *              Usage:
 *                docker exec strabo-php timeout 900 php /srv/app/www/tests/researchgroups/exp_sections_test.php
 *
 *              Fixture accounts, sessions and cleanup as exp_access_test.php
 *              (do not run the two at the same time).
 */

require_once '/srv/app/www/includes/config.inc.php';
require_once '/srv/app/www/db.php';
require_once '/srv/app/www/neodb.php';
require_once '/srv/app/www/researchgroups/lib/RgProjects.php';
require_once '/srv/app/www/experimental/lib/exp_access.php';
require_once '/srv/app/www/experimental/lib/exp_sections.php';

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


/** Several requests at the same moment. Each: array(sid, json). Returns the list of array(code, json). */
function together($path, $requests) {
	$mh = curl_multi_init();
	$hs = array();
	foreach ($requests as $rq) {
		$ch = curl_init('http://localhost' . $path);
		curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_TIMEOUT => 120,
			CURLOPT_POSTFIELDS => json_encode($rq[1]), CURLOPT_HTTPHEADER => array('Cookie: PHPSESSID=' . $rq[0], 'Content-Type: application/json')));
		curl_multi_add_handle($mh, $ch);
		$hs[] = $ch;
	}
	do {
		curl_multi_exec($mh, $running);
		curl_multi_select($mh, 0.2);
	} while ($running > 0);
	$out = array();
	foreach ($hs as $ch) {
		$out[] = array('code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'json' => json_decode(curl_multi_getcontent($ch), true));
		curl_multi_remove_handle($mh, $ch);
	}
	curl_multi_close($mh);
	return $out;
}

try {
	section('Setup: one experiment in a group project; an Editor (A) and a Manager (B) work in it');
	$r = page('POST', "$API/save_project.php", $S['owner'], null, array('name' => "{$PREFIX}Sections $run", 'description' => ''));
	$PROJ = (int)$r['json']['pkey'];
	$PUUID = $r['json']['uuid'];
	$first = expBody("RGS-$run", "RGS sample $run");
	$first['experiment']['protocol'] = array(array('step' => 'Load', 'duration' => '10'));
	$first['daq'] = array('name' => 'Logger', 'type' => 'Analog');
	$r = page('POST', "$API/save_experiment.php", $S['owner'], null, array('project_pkey' => $PROJ, 'experiment_id' => "RGS-$run", 'data' => $first));
	$E = (int)$r['json']['pkey'];
	$SID = $r['json']['strabo_id'];
	check('the experiment is there, with a sample', $E > 0 && !empty($SID), $r['body']);
	$G = RgGroups::create($rg, $P['owner'], "{$PREFIX}Sections lab $run");
	join_group($rg, $db, $G, $P['owner'], $U['manager'], 'manager');
	join_group($rg, $db, $G, $P['owner'], $U['editor'], 'editor');
	join_group($rg, $db, $G, $P['owner'], $U['contributor'], 'contributor');
	join_group($rg, $db, $G, $P['owner'], $U['viewer'], 'viewer');
	RgProjects::add($rg, $P['owner'], $G, 'experimental', $PUUID);
	$A = 'editor';
	$B = 'manager';
	$nameA = exp_access_person($db, $P[$A]);
	$nameB = exp_access_person($db, $P[$B]);

	$load = function ($who) use ($S, $API, $E) {
		return page('GET', "$API/get_experiment.php?id=$E", $S[$who])['json'];
	};
	$stored = function () use ($db, $E) {
		return json_decode($db->get_var_prepared("SELECT json FROM straboexp.experiment WHERE pkey = $1", array($E)), true);
	};
	/** A save by section: $sections = key => content; tokens from $loaded (or none with null). */
	$saveSections = function ($who, $sections, $loaded, $id = null) use ($S, $API, $E, $run) {
		$tokens = array();
		if ($loaded !== null) {
			foreach ($sections as $k => $v) {
				$tokens[$k] = $loaded['section_tokens'][$k];
			}
		}
		return page('POST', "$API/save_experiment.php", $S[$who], null, array('pkey' => $E, 'experiment_id' => $id !== null ? $id : "RGS-$run",
			'sections' => (object)$sections, 'section_tokens' => (object)$tokens));
	};

	section('The parts of the document');
	$doc = json_decode(json_encode($first));
	check('six sections, taken out and put back unchanged', (function () use ($doc) {
		$copy = new stdClass();
		foreach (exp_sections_names() as $s => $label) {
			exp_sections_put($copy, $s, exp_sections_get($doc, $s));
		}
		return count(exp_sections_names()) === 6 && exp_sections_tokens($copy) === exp_sections_tokens($doc);
	})());
	check('nothing entered is the same nothing however it is written',
		exp_sections_canonical(new stdClass()) === exp_sections_canonical(null)
		&& exp_sections_canonical(json_decode('{"a":"","b":{"c":[]}}')) === exp_sections_canonical(array())
		&& exp_sections_canonical(json_decode('{"a":1,"b":2}')) === exp_sections_canonical(json_decode('{"b":2,"a":1}'))
		&& exp_sections_canonical(json_decode('{"a":1}')) !== exp_sections_canonical(json_decode('{"a":2}')));
	check('putting the setup keeps the protocol, putting the protocol keeps the setup', (function () use ($first) {
		$d = json_decode(json_encode($first));
		exp_sections_put($d, 'setup', (object)array('id' => 'X', 'title' => 'New'));
		$keeps = $d->experiment->protocol[0]->step === 'Load' && $d->experiment->title === 'New';
		exp_sections_put($d, 'protocol', array((object)array('step' => 'Unload')));
		return $keeps && $d->experiment->title === 'New' && $d->experiment->protocol[0]->step === 'Unload';
	})());
	$l1 = $load($A);
	$l2 = $load($B);
	check('the experiment comes with one token per section, the same for everyone', count($l1['section_tokens']) === 6 && $l1['section_tokens'] === $l2['section_tokens']
		&& preg_match('/^[0-9a-f]{32}$/', $l1['section_tokens']['sample']) === 1);

	section('Two people, different sections: both saved, no message');
	$a = $load($A);
	$b = $load($B);
	$sampleA = $a['data']['sample'];
	$sampleA['name'] = "RGS sample by A $run";
	$r1 = $saveSections($A, array('sample' => $sampleA), $a);
	$r2 = $saveSections($B, array('data' => array('datasets' => array(array('name' => 'Run 1 by B')))), $b);
	$now = $stored();
	check('A saves Sample', $r1['code'] === 200 && $r1['json']['saved'] === array('sample') && $r1['json']['refused'] === array() && empty($r1['json']['partial']), $r1['body']);
	check('B, who loaded before that, saves Data: no refusal', $r2['code'] === 200 && $r2['json']['saved'] === array('data') && $r2['json']['refused'] === array(), $r2['body']);
	check('the stored experiment has both changes', $now['sample']['name'] === "RGS sample by A $run" && $now['data']['datasets'][0]['name'] === 'Run 1 by B');
	check('and the sections nobody sent are as they were', $now['facility'] === $first['facility'] && $now['daq'] === $first['daq']
		&& $now['experiment']['protocol'] === $first['experiment']['protocol'] && $now['experiment']['title'] === $first['experiment']['title']);
	check('the sample is the same sample, the owner\'s, with A\'s name', $now['sample']['strabo_id'] === $SID
		&& $db->get_var_prepared("SELECT name FROM strabosamples.samples WHERE id::text = $1 AND userpkey = $2", array($SID, $P['owner'])) === "RGS sample by A $run");
	check('B\'s save, which carried no Sample, did not touch the sample', (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.sample WHERE experiment_pkey = $1 AND strabo_id::text = $2", array($E, $SID)) === 1);
	check('the answer carries the new tokens: only the saved section moved', $r2['json']['section_tokens']['data'] !== $b['section_tokens']['data']
		&& $r2['json']['section_tokens']['daq'] === $b['section_tokens']['daq'] && $r2['json']['section_tokens'] === $load($A)['section_tokens']);
	check('the experiment still belongs to the owner; last saved by B', (function () use ($db, $E, $P, $B) {
		$row = $db->get_row_prepared("SELECT userpkey, modified_by FROM straboexp.experiment WHERE pkey = $1", array($E));
		return (int)$row->userpkey === $P['owner'] && (int)$row->modified_by === $P[$B];
	})());

	section('A change made on the sample\'s own page survives a save without the Sample section');
	$db->prepare_query("UPDATE strabosamples.samples SET name = $1 WHERE id::text = $2 AND userpkey = $3", array("RGS renamed on its page $run", $SID, $P['owner']));
	$b = $load($B);
	$saveSections($B, array('daq' => array('name' => 'Logger 2', 'type' => 'Analog')), $b);
	check('the sample keeps the name from its page', $db->get_var_prepared("SELECT name FROM strabosamples.samples WHERE id::text = $1 AND userpkey = $2", array($SID, $P['owner'])) === "RGS renamed on its page $run"
		&& $load($A)['data']['sample']['name'] === "RGS renamed on its page $run");

	section('Two people, the same section: the second is refused for that section only');
	$logBefore = (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.collab_log WHERE experiment_pkey = $1 AND kind = 'collision'", array($E));
	$a = $load($A);
	$b = $load($B);
	$r1 = $saveSections($A, array('protocol' => array(array('step' => 'Load by A', 'duration' => '20'))), $a);
	$r2 = $saveSections($B, array('protocol' => array(array('step' => 'Load by B', 'duration' => '30')), 'daq' => array('name' => 'Logger by B', 'type' => 'Digital')), $b);
	$now = $stored();
	check('A saves Protocol', $r1['code'] === 200 && $r1['json']['saved'] === array('protocol'));
	check('B saves Protocol and DAQ: 200, partly saved', $r2['code'] === 200 && $r2['json']['partial'] === true && $r2['json']['saved'] === array('daq')
		&& count($r2['json']['refused']) === 1 && $r2['json']['refused'][0]['section'] === 'protocol', $r2['body']);
	check('the refusal names the section, A and the time', $r2['json']['refused'][0]['label'] === 'Protocol and Controlled Variables' && $r2['json']['refused'][0]['saved_by'] === $nameA
		&& preg_match('/^[A-Z][a-z]{2} \d\d, \d{4} \d\d:\d\d$/', $r2['json']['refused'][0]['saved_at']) === 1
		&& strpos($r2['json']['message'], 'Saved: DAQ. Not saved: Protocol and Controlled Variables (saved by ' . $nameA) === 0, $r2['json']['message']);
	check('Protocol is A\'s, DAQ is B\'s', $now['experiment']['protocol'][0]['step'] === 'Load by A' && $now['daq']['name'] === 'Logger by B');
	check('B\'s token for Protocol is still the old one, so trying again is refused again', $saveSections($B, array('protocol' => array(array('step' => 'Load by B'))), $b)['code'] === 409);
	$log = $db->get_row_prepared("SELECT * FROM straboexp.collab_log WHERE experiment_pkey = $1 AND kind = 'collision' ORDER BY id LIMIT 1 OFFSET $2", array($E, $logBefore));
	check('the collision is counted: section, who was refused, whose save it met', $log && $log->section === 'protocol' && (int)$log->by_user === $P[$B]
		&& (int)$log->other_user === $P[$A] && $log->project_uuid === $PUUID && !empty($log->other_at)
		&& (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.collab_log WHERE experiment_pkey = $1 AND kind = 'collision'", array($E)) === $logBefore + 2);

	section('Nothing could be saved: 409, nothing changed');
	$before = $db->get_var_prepared("SELECT modified_timestamp::text FROM straboexp.experiment WHERE pkey = $1", array($E));
	$versions = (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.versions WHERE uuid::text = $1", array($PUUID));
	$r = $saveSections($B, array('protocol' => array(array('step' => 'Again by B'))), $b);
	check('409 with the reason and the list', $r['code'] === 409 && $r['json']['conflict'] === true && $r['json']['saved'] === array()
		&& $r['json']['refused'][0]['saved_by'] === $nameA && strpos($r['json']['error'], 'Not saved: Protocol and Controlled Variables (') === 0);
	check('the experiment was not written, and no version was made for it', $db->get_var_prepared("SELECT modified_timestamp::text FROM straboexp.experiment WHERE pkey = $1", array($E)) === $before
		&& (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.versions WHERE uuid::text = $1", array($PUUID)) === $versions);

	section('Not a collision');
	$r = $saveSections($B, array('protocol' => array(array('step' => 'Load by A', 'duration' => '20'))), $b);
	check('the same content as the other person saved: accepted', $r['code'] === 200 && $r['json']['refused'] === array());
	$r = $saveSections($B, array('protocol' => array(array('step' => 'No token'))), null);
	check('a section sent without a token is not checked', $r['code'] === 200 && $stored()['experiment']['protocol'][0]['step'] === 'No token');
	$r = $saveSections($B, array(), $load($B));
	check('nothing sent: nothing to save, nothing written', $r['code'] === 200 && $r['json']['saved'] === array() && $r['json']['message'] === 'Nothing to save');
	$a = $load($A);
	$r1 = $saveSections($A, array('daq' => array('name' => 'One', 'type' => 'Analog')), $a);
	$r2 = $saveSections($A, array('daq' => array('name' => 'Two', 'type' => 'Analog')), array('section_tokens' => $r1['json']['section_tokens']));
	check('one person saving twice from the same page, with the tokens of the first answer', $r2['code'] === 200 && $r2['json']['refused'] === array() && $stored()['daq']['name'] === 'Two');

	section('The experiment\'s ID belongs to Experimental Setup');
	$a = $load($A);
	$saveSections($A, array('daq' => array('name' => 'Three', 'type' => 'Analog')), $a, "RGS-ignored-$run");
	check('a save without the Setup section leaves the ID', $db->get_var_prepared("SELECT id FROM straboexp.experiment WHERE pkey = $1", array($E)) === "RGS-$run");
	$a = $load($A);
	$setup = $a['data']['experiment'];
	unset($setup['protocol']);
	$setup['id'] = "RGS-renamed-$run";
	$r = $saveSections($A, array('setup' => $setup), $a, "RGS-renamed-$run");
	$now = $stored();
	check('a save with it changes the ID, and keeps the protocol', $r['code'] === 200 && $db->get_var_prepared("SELECT id FROM straboexp.experiment WHERE pkey = $1", array($E)) === "RGS-renamed-$run"
		&& $now['experiment']['id'] === "RGS-renamed-$run" && $now['experiment']['protocol'][0]['step'] === 'No token');

	section('Who may save by section');
	$l = $load('owner');
	check('a Contributor cannot change a section of someone else\'s experiment', $saveSections('contributor', array('daq' => array('name' => 'C')), $l)['code'] === 403);
	check('a Viewer cannot either; a stranger does not find it', $saveSections('viewer', array('daq' => array('name' => 'V')), $l)['code'] === 403
		&& $saveSections('outsider', array('daq' => array('name' => 'O')), $l)['code'] === 404 && $stored()['daq']['name'] === 'Three');

	section('The whole-experiment save still works, and is counted when refused');
	$a = $load($A);
	$b = $load($B);
	$whole = $a['data'];
	$whole['daq'] = array('name' => 'Whole', 'type' => 'Analog');
	$r1 = page('POST', "$API/save_experiment.php", $S[$A], null, array('pkey' => $E, 'experiment_id' => "RGS-renamed-$run", 'data' => $whole, 'save_token' => $a['save_token']));
	$r2 = page('POST', "$API/save_experiment.php", $S[$B], null, array('pkey' => $E, 'experiment_id' => "RGS-renamed-$run", 'data' => $b['data'], 'save_token' => $b['save_token']));
	check('first one saved, second one refused whole', $r1['code'] === 200 && count($r1['json']['section_tokens']) === 6 && $r2['code'] === 409 && $r2['json']['saved_by'] === $nameA);
	check('counted as a collision of the whole experiment', $db->get_var_prepared("SELECT section FROM straboexp.collab_log WHERE experiment_pkey = $1 AND kind = 'collision' ORDER BY id DESC LIMIT 1", array($E)) === 'whole');
	$r = $saveSections($B, array('data' => array('datasets' => array(array('name' => 'After whole')))), $b);
	check('a section the whole save did not change is still B\'s to save from the old page', $r['code'] === 200 && $r['json']['refused'] === array());
	$r = $saveSections($B, array('daq' => array('name' => 'B over whole')), $b);
	check('the section it did change is refused, naming A', $r['code'] === 409 && $r['json']['refused'][0]['saved_by'] === $nameA);

	section('Two saves of one section in the same moment');
	$bothPassed = 0;
	$nonePassed = 0;
	for ($i = 0; $i < 6; $i++) {
		$a = $load($A);
		$tok = array('daq' => $a['section_tokens']['daq']);
		$res = together("$API/save_experiment.php", array(
			array($S[$A], array('pkey' => $E, 'experiment_id' => 'x', 'sections' => array('daq' => array('name' => "A round $i")), 'section_tokens' => $tok)),
			array($S[$B], array('pkey' => $E, 'experiment_id' => 'x', 'sections' => array('daq' => array('name' => "B round $i")), 'section_tokens' => $tok)),
		));
		$ok = ($res[0]['code'] === 200 ? 1 : 0) + ($res[1]['code'] === 200 ? 1 : 0);
		$bothPassed += $ok === 2 ? 1 : 0;
		$nonePassed += $ok === 0 ? 1 : 0;
		$winner = $res[0]['code'] === 200 ? "A round $i" : "B round $i";
		if ($ok === 1 && $stored()['daq']['name'] !== $winner) {
			$bothPassed++;
		}
	}
	check('six rounds: each time exactly one is saved and the other refused', $bothPassed === 0 && $nonePassed === 0, "both=$bothPassed none=$nonePassed");

	section('Who is editing');
	$ed = function ($who, $action = 'here', $pkey = null) use ($S, $API, $E) {
		return page('POST', "$API/editing.php", $S[$who], null, array('pkey' => $pkey === null ? $E : $pkey, 'action' => $action));
	};
	$db->prepare_query("DELETE FROM straboexp.experiment_editing WHERE experiment_pkey = $1", array($E));
	$r = $ed($A);
	check('A opens it: nobody else is there', $r['code'] === 200 && $r['json']['others'] === array() && count($r['json']['section_tokens']) === 6
		&& $r['json']['save_token'] === $load($A)['save_token']);
	$r = $ed($B);
	check('B opens it: A is editing, opened just now', $r['code'] === 200 && count($r['json']['others']) === 1 && $r['json']['others'][0]['name'] === $nameA && $r['json']['others'][0]['minutes'] === 0);
	check('A sees B at the next round', $ed($A)['json']['others'][0]['name'] === $nameB);
	check('it says who saved each section last', (function () use ($ed, $A, $nameA, $nameB) {
		$s = $ed($A)['json']['section_saved'];
		return $s['data']['name'] === $nameB && $s['data']['label'] === 'Data' && $s['data']['mine'] === false && $s['setup']['name'] === $nameA && $s['setup']['mine'] === true;
	})());
	$db->prepare_query("UPDATE straboexp.experiment_editing SET opened_at = now() - interval '7 minutes' WHERE experiment_pkey = $1 AND user_pkey = $2", array($E, $P[$A]));
	check('minutes since A opened it', $ed($B)['json']['others'][0]['minutes'] === 7);
	$db->prepare_query("UPDATE straboexp.experiment_editing SET seen_at = now() - interval '3 minutes' WHERE experiment_pkey = $1 AND user_pkey = $2", array($E, $P[$A]));
	check('a page that stopped answering no longer counts', $ed($B)['json']['others'] === array());
	$ed($A);
	check('coming back after that starts a new opening time', $ed($B)['json']['others'][0]['minutes'] === 0);
	$ed($A, 'gone');
	check('A closes the page: gone at once', $ed($B)['json']['others'] === array());
	check('a Viewer, a Contributor on someone else\'s experiment and a stranger learn nothing', $ed('viewer')['code'] === 404 && $ed('contributor')['code'] === 404 && $ed('outsider')['code'] === 404
		&& (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.experiment_editing WHERE experiment_pkey = $1 AND user_pkey <> $2", array($E, $P[$B])) === 0);
	check('"gone" removes only the caller\'s own mark', (function () use ($ed, $A, $B) {
		$ed($A);
		$ed('outsider', 'gone');
		return $ed($B)['json']['others'][0]['name'] !== '';
	})());
	$idle = forgeSession($P[$A], $U[$A]['email']);
	$path = '/var/lib/php/sessions/sess_' . $idle;
	$old = time() - 3000;
	file_put_contents($path, preg_replace('/LAST_ACTIVITY\|i:\d+;/', "LAST_ACTIVITY|i:$old;", file_get_contents($path)));
	page('POST', "$API/editing.php", $idle, null, array('pkey' => $E));
	check('an open page does not keep an idle session alive', strpos(file_get_contents($path), "LAST_ACTIVITY|i:$old;") !== false);
	file_put_contents($path, preg_replace('/LAST_ACTIVITY\|i:\d+;/', 'LAST_ACTIVITY|i:' . (time() - 8000) . ';', file_get_contents($path)));
	check('a timed-out session is told to sign in', page('POST', "$API/editing.php", $idle, null, array('pkey' => $E))['code'] === 401
		&& page('POST', "$API/editing.php", 'nosuchsession' . $run, null, array('pkey' => $E))['code'] === 401);

	section('A member\'s own experiment, and deleted while open');
	$r = page('POST', "$API/save_experiment.php", $S['contributor'], null, array('project_pkey' => $PROJ, 'experiment_id' => "RGS-c-$run", 'data' => expBody("RGS-c-$run")));
	$EC = (int)$r['json']['pkey'];
	$lc = page('GET', "$API/get_experiment.php?id=$EC", $S['contributor'])['json'];
	$r = page('POST', "$API/save_experiment.php", $S['contributor'], null, array('pkey' => $EC, 'experiment_id' => "RGS-c-$run",
		'sections' => array('sample' => array('id' => 'CS', 'name' => "RGS contributor sample $run")), 'section_tokens' => array('sample' => $lc['section_tokens']['sample'])));
	check('a Contributor saves a section of their own experiment; the new sample is the owner\'s', $r['code'] === 200 && !empty($r['json']['strabo_id'])
		&& (int)$db->get_var_prepared("SELECT userpkey FROM strabosamples.samples WHERE id::text = $1", array($r['json']['strabo_id'])) === $P['owner'], $r['body']);
	check('and may mark it as open', $ed('contributor', 'here', $EC)['code'] === 200);
	$r = page('POST', "$API/delete_experiment.php?id=$EC", $S[$A]);
	check('A deletes it; the mark goes with it', $r['code'] === 200 && (int)$db->get_var_prepared("SELECT count(*) FROM straboexp.experiment_editing WHERE experiment_pkey = $1", array($EC)) === 0);
	$r = page('POST', "$API/save_experiment.php", $S['contributor'], null, array('pkey' => $EC, 'experiment_id' => "RGS-c-$run",
		'sections' => array('daq' => array('name' => 'late')), 'section_tokens' => array('daq' => $lc['section_tokens']['daq'])));
	check('the Contributor\'s save from the page still open: 410, deleted by A', $r['code'] === 410 && $r['json']['deleted'] === true && $r['json']['deleted_by'] === $nameA
		&& strpos($r['json']['error'], "This experiment was deleted by $nameA while you had it open") === 0, $r['body']);
	check('the whole-experiment save gets the same answer', page('POST', "$API/save_experiment.php", $S['contributor'], null, array('pkey' => $EC, 'data' => expBody('x')))['code'] === 410);
	check('a stranger is told nothing about it', page('POST', "$API/save_experiment.php", $S['outsider'], null, array('pkey' => $EC, 'data' => expBody('x')))['code'] === 404);
	check('the edit page learns it at its next round', $ed('contributor', 'here', $EC)['code'] === 404 && $ed('contributor', 'here', $EC)['json']['gone'] === true);
	check('an experiment that never was: 404', page('POST', "$API/save_experiment.php", $S['owner'], null, array('pkey' => 2000000000, 'data' => expBody('x')))['code'] === 404);

	section('The built web app');
	$built = '';
	foreach (glob('/srv/app/www/experimental/dist/assets/*.js') as $f) {
		$built .= file_get_contents($f);
	}
	check('the edit page sends sections and asks who is editing', strpos($built, 'section_tokens') !== false && strpos($built, '/experimental/api/editing.php') !== false
		&& strpos($built, 'also editing this experiment') !== false);

} finally {
	$db->prepare_query("DELETE FROM straboexp.collab_log WHERE experiment_id LIKE 'RGS-%' OR experiment_id LIKE 'RGX-%'", array());
	cleanup();
	foreach ($sessionFiles as $f) {
		@unlink($f);
	}
}

echo "\n" . (count($failures) === 0 ? 'ALL PASSED' : count($failures) . ' FAILED: ' . implode('; ', $failures)) . "\n";
exit(count($failures) === 0 ? 0 : 1);
