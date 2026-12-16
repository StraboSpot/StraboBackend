<?php
/**
 * File: project_copy_test.php
 * Description: The group's copy of a member's project
 *              (experimental/lib/ExpProjectCopy.php): when one is made (leaving,
 *              removal, taking out, closing the account, deleting the group),
 *              what it holds, what stays untouched, a copy that fails, and
 *              the rules that go with it: no deleting a project while it is in
 *              a group, and no deleting or restoring away what others entered.
 *
 *              Usage:
 *                docker exec strabo-php timeout 900 php /srv/app/www/tests/researchgroups/project_copy_test.php
 *
 *              Uses the fixture accounts of tests/collaboration/setup_test_data.php
 *              (no account is deleted: closing one is tested up to that point).
 *              Everything it makes is named "pctest-..." and deleted before and
 *              after the run. Exits non-zero on any failure.
 */

require_once '/srv/app/www/includes/config.inc.php';
require_once '/srv/app/www/db.php';
require_once '/srv/app/www/neodb.php';
require_once '/srv/app/www/includes/UUID.php';
require_once '/srv/app/www/experimental/lib/exp_samples.php';
require_once '/srv/app/www/experimental/lib/sample_sync.php';
require_once '/srv/app/www/samplesdb/lib/sample_public.php';

$PREFIX = 'pctest-';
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
	$db->prepare_query("DELETE FROM strabogroups.project_copies c WHERE EXISTS (SELECT 1 FROM straboexp.project p WHERE p.uuid IN (c.copy_project_id, c.source_project_id) AND p.name LIKE $1) OR c.group_id IN (SELECT id FROM strabogroups.groups WHERE name LIKE $1)", array($PREFIX . '%'));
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
	$db->prepare_query("DELETE FROM strabogroups.groups WHERE name LIKE $1", array($PREFIX . '%'));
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
$newProject = function ($who, $name) use (&$S, $API, $PREFIX, $run) {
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


require_once '/srv/app/www/experimental/lib/ExpProjectCopy.php';
$mkSample = function ($who, $name) use ($db, $P, $PREFIX, $run, $uuidGen) {
	$id = $uuidGen->v4();
	$db->prepare_query("INSERT INTO strabosamples.samples (id, userpkey, name, created_by, modified_by) VALUES ($1, $2, $3, $2, $2)", array($id, $P[$who], "$PREFIX$name $run"));
	return $id;
};
$add = function ($who, $proj, $id, $sample = null, $more = array()) use (&$S, $API) {
	$d = array('facility' => new stdClass(), 'apparatus' => array('name' => 'Rig', 'type' => 'Triaxial (conventional)'), 'daq' => new stdClass(),
		'sample' => $sample === null ? new stdClass() : $sample, 'experiment' => array('id' => $id, 'title' => $id), 'data' => new stdClass());
	$r = page('POST', "$API/save_experiment.php", $S[$who], array('project_pkey' => $proj, 'experiment_id' => $id, 'data' => $more + $d));
	return (int)($r['json']['pkey'] ?? 0);
};
$exps = function ($uuid) use ($db) {
	$out = array();
	foreach ((array)$db->get_results_prepared("SELECT e.*, s.strabo_id, s.sample_owner, s.json AS sjson, (SELECT count(*) FROM straboexp.document d WHERE d.sample_pkey = s.pkey) AS docs,
		(SELECT count(*) FROM straboexp.sample_composition d WHERE d.sample_pkey = s.pkey) AS comps
		FROM straboexp.experiment e JOIN straboexp.project p ON p.pkey = e.project_pkey LEFT JOIN straboexp.sample s ON s.experiment_pkey = e.pkey WHERE p.uuid = $1 ORDER BY e.id", array($uuid)) as $e) $out[$e->id] = $e;
	return $out;
};
$proj = function ($uuid) use ($db) { return $db->get_row_prepared("SELECT * FROM straboexp.project WHERE uuid = $1", array($uuid)); };
$copyOf = function ($uuid) use ($db) { return $db->get_row_prepared("SELECT c.*, p.pkey, p.name, p.userpkey, p.ispublic, p.notes FROM strabogroups.project_copies c JOIN straboexp.project p ON p.uuid = c.copy_project_id WHERE c.source_project_id = $1 ORDER BY c.id DESC LIMIT 1", array($uuid)); };
$copies = function ($uuid) use ($db) { return (int)$db->get_var_prepared("SELECT count(*) FROM strabogroups.project_copies WHERE source_project_id = $1", array($uuid)); };
$inGroup = function ($gid) use ($db) { return array_map(function ($r) { return $r->project_id; }, (array)$db->get_results_prepared("SELECT project_id FROM strabogroups.projects WHERE group_id = $1 ORDER BY id", array($gid))); };
$join = function ($gid, $who, $role) use ($rg, $db, &$P, &$U) {
	RgGroups::invite($rg, $P['owner'], $gid, $U[$who]['email'], $role);
	RgGroups::accept($rg, $P[$who], $gid, $db->get_var_prepared("SELECT invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($gid, $P[$who])));
};
$spine = function ($id) use ($db) { return $db->get_var_prepared("SELECT md5(string_agg(row_to_json(s)::text, '')) FROM strabosamples.samples s WHERE id = $1", array($id)); };
$links = function ($id) use ($db) { return (int)$db->get_var_prepared("SELECT count(*) FROM strabosamples.sample_subsystem_links WHERE sample_id = $1", array($id)); };
$state = function ($gid) use ($db) { // everything a failed copy must leave alone
	return $db->get_var_prepared("SELECT md5(concat((SELECT string_agg(m::text, '' ORDER BY m.id) FROM strabogroups.members m WHERE group_id = $1), (SELECT string_agg(p::text, '' ORDER BY p.id) FROM strabogroups.projects p WHERE group_id = $1),
		(SELECT count(*) FROM straboexp.project), (SELECT count(*) FROM straboexp.experiment), (SELECT count(*) FROM straboexp.sample), (SELECT count(*) FROM strabogroups.project_copies), (SELECT count(*) FROM strabosamples.sample_subsystem_links)))", array($gid));
};
$today = date('M d, Y', strtotime($db->get_var("SELECT now()::text")));
$C = array(); foreach (array('owner', 'editor', 'contributor') as $who) $C[$who] = $csrf($who);
$post = function ($who, $gid, $fields) use ($S, $C) { return page('POST', '/research_group_action', $S[$who], null, $fields + array('gid' => $gid, 'csrf' => $C[$who])); };
$group = function ($name) use ($rg, $P, $PREFIX, $run) { return (int)RgGroups::create($rg, $P['owner'], "$PREFIX$name $run"); };

try {
	section('Setup: a contributor\'s project that three people work in');
	$gid = $group('Lab');
	foreach (array('contributor', 'editor', 'viewer') as $who) $join($gid, $who, $who);
	list($pk, $uu) = $newProject('contributor', 'Thesis');
	$db->prepare_query("UPDATE straboexp.project SET notes = 'the notes' WHERE uuid = $1", array($uu));
	$sOwner = $mkSample('owner', 'owner sample'); $sEditor = $mkSample('editor', 'editor sample');
	$file = $uuidGen->v4();
	$full = array('name' => "{$PREFIX}typed $run", 'igsn' => 'IE' . strtoupper(substr(md5($run), 0, 7)), 'material' => array('material' => array('type' => 'Igneous Rock'), 'composition' => array(array('mineral' => 'Quartz', 'fraction' => 1.0))),
		'documents' => array(array('uuid' => $file, 'path' => 'a.pdf', 'type' => 'Photo')));
	$data = array('data' => array('datasets' => array(array('uuid' => $file, 'path' => 'run.csv', 'data' => 'Time Series', 'empty' => new stdClass(), 'n' => 0.1))));
	$e1 = $add('contributor', $pk, 'E1', $full, $data);
	RgProjects::add($rg, $P['contributor'], $gid, 'experimental', $uu);
	$e2 = $add('editor', $pk, 'E2', array('name' => 'x', 'strabo_id' => $sEditor, 'strabo_owner' => $P['editor'], 'material' => array('material' => array('type' => 'Igneous Rock'))));
	list($pkO, $uuO) = $newProject('owner', 'Owner project');
	RgProjects::add($rg, $P['owner'], $gid, 'experimental', $uuO);
	$add('owner', $pkO, 'O1', array('name' => 'x', 'strabo_id' => $sOwner, 'material' => array('material' => array('type' => 'Igneous Rock'))));
	$e3 = $add('owner', $pk, 'E3', array('name' => 'x', 'strabo_id' => $sOwner, 'strabo_owner' => $P['owner'], 'material' => array('material' => array('type' => 'Igneous Rock'))));
	$e4 = $add('contributor', $pk, 'E4');
	$sTyped = $exps($uu)['E1']->strabo_id;
	// Older rows do not say who entered them: the project's owner
	$db->prepare_query("UPDATE straboexp.experiment SET created_by = NULL, modified_by = NULL WHERE pkey = $1", array($e4));
	$gp = $gpid($uu);
	RgProjects::setAccess($rg, $P['contributor'], $gid, $gp, $P['viewer'], 'editor');
	$o = $exps($uu);
	check('four experiments: three people, a typed sample, the editor\'s and the group owner\'s', count($o) === 4 && $sTyped != '' && (int)$o['E2']->sample_owner === $P['editor'] && (int)$o['E3']->sample_owner === $P['owner'] && $o['E4']->strabo_id === null && (int)$o['E1']->docs === 1, json_encode(array_map(function ($x) { return array($x->strabo_id, $x->sample_owner, $x->docs); }, $o)));

	section('What its owner cannot do while it is in the group');
	$r = page('POST', "$API/delete_project.php?id=$pk", $S['contributor']);
	check('delete the project: refused, with the way out', $r['code'] === 409 && strpos($r['json']['error'], 'Take it out of the group first') !== false && $proj($uu) !== null, $r['body']);
	$r = page('POST', "$API/delete_experiment.php?id=$e2", $S['contributor']);
	check('delete what someone else entered: refused, naming the group\'s owner', $r['code'] === 403 && strpos($r['json']['error'], 'entered by Test Editor') !== false && strpos($r['json']['error'], 'Test Owner') !== false && count($exps($uu)) === 4, $r['body']);
	$ver = $db->get_var_prepared("SELECT min(pkey) FROM straboexp.versions WHERE uuid = $1 AND experimentcount = 1", array($uu));
	page('GET', "$API/activate_version.php?p=$ver", $S['contributor']);
	check('restore a version without it: refused', $ver > 0 && count($exps($uu)) === 4 && (int)$proj($uu)->pkey === $pk);
	$b = page('GET', '/my_experimental_data', $S['contributor'])['body'];
	check('and told why, on My Data', strpos($b, 'This version was not restored') !== false && strpos($b, 'entered by Test Editor') !== false);
	check('where neither delete is offered', strpos($b, 'Delete Project (take it out of the group first)') !== false && strpos($b, 'Delete (ask the group\'s owner)') !== false);
	$j = page('GET', "$API/get_project.php?id=$pk", $S['contributor'])['json'];
	check('the API says so too', $j['can_delete'] === false && $j['origin'] === '');
	$tmp = $add('contributor', $pk, 'E5'); $tmp2 = $add('editor', $pk, 'E6');
	check('their own experiment they delete', page('POST', "$API/delete_experiment.php?id=$tmp", $S['contributor'])['code'] === 200);
	check('and the group\'s owner deletes the editor\'s', page('POST', "$API/delete_experiment.php?id=$tmp2", $S['owner'])['code'] === 200 && count($exps($uu)) === 4);

	section('A copy that fails changes nothing');
	$before = $state($gid);
	ExpProjectCopy::$failForTest = true;
	$said = null;
	try { RgGroups::leave($rg, $P['contributor'], $gid); } catch (RgError $e) { $said = $e->getMessage(); }
	check('leaving: refused, the person is still in, the project too', $said !== null && strpos($said, 'Nothing was changed') !== false && $state($gid) === $before, (string)$said);
	check('removing: the same', $refused(function () use ($rg, $P, $gid) { RgGroups::remove($rg, $P['owner'], $gid, $P['contributor']); }) === 'failed' && $state($gid) === $before);
	check('taking out: the same', $refused(function () use ($rg, $P, $gid, $gp) { RgProjects::remove($rg, $P['contributor'], $gid, $gp); }) === 'failed' && $state($gid) === $before);
	check('closing the account: the same', $refused(function () use ($rg, $P) { RgGroups::closeAccount($rg, $P['contributor']); }) === 'failed' && $state($gid) === $before);
	ExpProjectCopy::$failForTest = false;

	section('The contributor leaves');
	$spines = array($spine($sTyped), $spine($sOwner), $spine($sEditor)); $l0 = array($links($sTyped), $links($sOwner), $links($sEditor));
	$orig = json_encode($exps($uu));
	$b = page('GET', "/research_group?g=$gid", $S['contributor'])['body'];
	check('the question says what happens', strpos(html_entity_decode($b), 'The group keeps a copy of the project you added') !== false);
	$post('contributor', $gid, array('action' => 'leave'));
	$b = html_entity_decode(page('GET', '/my_research_groups', $S['contributor'])['body']);
	check('and is told afterwards', strpos($b, "It keeps a copy of \"{$PREFIX}Thesis $run\". Your original is still yours") !== false);
	$c = $copyOf($uu);
	check('one copy, the group owner\'s, private, with name and notes', $copies($uu) === 1 && (int)$c->userpkey === $P['owner'] && $c->ispublic === 'f' && $c->name === "{$PREFIX}Thesis $run" && $c->notes === 'the notes' && $c->reason === 'left');
	check('it took the original\'s place in the group', $inGroup($gid) == array($c->copy_project_id, $uuO));
	check('the original is untouched', json_encode($exps($uu)) === $orig && (int)$proj($uu)->userpkey === $P['contributor']);
	$n = $exps($c->copy_project_id); $o = $exps($uu);
	$same = count($n) === 4; $who = true; $own = true;
	foreach ($o as $id => $x) {
		$y = $n[$id];
		$a = json_decode($x->json); $bb = json_decode($y->json);
		if (isset($a->sample)) unset($a->sample->strabo_owner); if (isset($bb->sample)) unset($bb->sample->strabo_owner);
		$same = $same && json_encode($a) === json_encode($bb) && $x->created_timestamp === $y->created_timestamp && $x->modified_timestamp === $y->modified_timestamp && $x->section_meta === $y->section_meta
			&& $x->strabo_id === $y->strabo_id && $x->docs === $y->docs && $x->comps === $y->comps && $x->uuid !== $y->uuid && $x->pkey !== $y->pkey;
		$own = $own && (int)$y->userpkey === $P['owner'];
	}
	check('every experiment is the same, under a uuid of its own', $same);
	check('all belong to the group\'s owner', $own);
	check('who entered and saved each one is kept, and filled in where it was empty', array((int)$n['E1']->created_by, (int)$n['E2']->created_by, (int)$n['E3']->created_by, (int)$n['E4']->created_by, (int)$n['E4']->modified_by)
		=== array($P['contributor'], $P['editor'], $P['owner'], $P['contributor'], $P['contributor']));
	check('whose sample it is, seen from the new owner', (int)$n['E1']->sample_owner === $P['contributor'] && (int)$n['E2']->sample_owner === $P['editor'] && $n['E3']->sample_owner === null
		&& json_decode($n['E1']->json)->sample->strabo_owner === $P['contributor'] && !isset(json_decode($n['E3']->json)->sample->strabo_owner) && json_decode($n['E1']->sjson)->strabo_owner === $P['contributor']);
	check('no sample changed or was made, each has one link more', array($spine($sTyped), $spine($sOwner), $spine($sEditor)) === $spines && array($links($sTyped), $links($sOwner), $links($sEditor)) === array($l0[0] + 1, $l0[1] + 1, $l0[2] + 1));
	check('it names the same file', strpos($n['E1']->json, $file) !== false && substr_count($n['E1']->json, $file) === substr_count($o['E1']->json, $file));
	check('a level set for one person came along', $role('viewer', $c->pkey) === 'editor' && $role('editor', $c->pkey) === 'editor');
	check('the one who left has the original and not the copy; the group the other way round', $role('contributor', $c->pkey) === 404 && $role('contributor', $pk) === 'owner' && $role('owner', $pk) === 404 && $role('editor', $pk) === 404);

	section('The copy says where it comes from');
	$line = "Group copy of Ana Ruiz's project, made $today when Ana Ruiz left the group";
	$has = function ($who, $path) use ($S, $line) { return strpos(html_entity_decode(page('GET', $path, $S[$who])['body'], ENT_QUOTES), $line) !== false; };
	check('on the group page and My Data, with a badge', $has('editor', "/research_group?g=$gid") && $has('owner', '/my_experimental_data') && $has('editor', '/my_experimental_data') && strpos(page('GET', '/my_experimental_data', $S['owner'])['body'], 'exCopy"') !== false);
	check('on both overviews, the download and the API', $has('owner', "/experimental/overview_project.php?u={$c->copy_project_id}") && $has('owner', "/experimental/overview_experiment.php?u={$n['E1']->uuid}")
		&& page('GET', "$API/download_project.php?id={$c->pkey}", $S['owner'])['json']['project']['origin'] === $line
		&& page('GET', "$API/get_experiment.php?id={$n['E1']->pkey}", $S['owner'])['json']['project_origin'] === $line);
	check('the PDF is made', strpos(page('GET', "$API/download_project_pdf.php?id={$c->pkey}", $S['owner'])['body'], '%PDF') !== false);
	page('GET', "$API/project_public.php?projectid={$c->pkey}&state=public", $S['owner']);
	check('still there when it is made public, for a stranger', $has('outsider', "/experimental_project_landing_page.php?p={$c->copy_project_id}") && $has('outsider', "/experimental/overview_project.php?u={$c->copy_project_id}"));
	check('the original says nothing of the kind', !$has('contributor', "/experimental/overview_project.php?u=$uu"));
	page('GET', "$API/project_public.php?projectid={$c->pkey}&state=private", $S['owner']);
	check('it is in the search index as the owner\'s', (int)$db->get_var_prepared("SELECT count(*) FROM strabosearch.item_hit WHERE project_id = $1 AND item_type = 'experiment' AND project_userpkey = $2", array($c->copy_project_id, $P['owner'])) === 4);

	section('From then on they are separate');
	$r = page('POST', "$API/save_experiment.php", $S['editor'], array('pkey' => $e2, 'experiment_id' => 'E2', 'data' => array('experiment' => array('id' => 'E2', 'title' => 'late'))));
	check('someone who still had the original open is sent to the copy', $r['code'] === 404 && !empty($r['json']['moved']) && strpos($r['json']['error'], 'has its own copy') !== false, $r['body']);
	$r = page('POST', "$API/save_experiment.php", $S['editor'], array('pkey' => (int)$n['E1']->pkey, 'experiment_id' => 'E1', 'data' => array('sample' => json_decode($n['E1']->json)->sample, 'experiment' => array('id' => 'E1', 'title' => 'changed in the copy'))));
	check('the group goes on in the copy; original and sample stay as they were', $r['code'] === 200 && $spine($sTyped) === $spines[0] && json_encode($exps($uu)) === $orig && (int)$exps($c->copy_project_id)['E1']->sample_owner === $P['contributor']);
	$r = page('POST', "$API/delete_project.php?id=$pk", $S['contributor']);
	check('the original can be deleted now', $r['code'] === 200 && $proj($uu) === null);
	check('the copy and its samples still work', count($exps($c->copy_project_id)) === 4 && $spine($sTyped) !== null && $links($sTyped) === 1
		&& page('GET', "$API/get_experiment.php?id={$n['E1']->pkey}", $S['editor'])['json']['data']['sample']['name'] === "{$PREFIX}typed $run" && $has('owner', "/experimental/overview_project.php?u={$c->copy_project_id}"));

	section('Removed, and taken out');
	$join($gid, 'contributor', 'contributor');
	list($pk2, $uu2) = $newProject('contributor', 'Second'); $add('contributor', $pk2, 'S1');
	RgProjects::add($rg, $P['contributor'], $gid, 'experimental', $uu2);
	$post('contributor', $gid, array('action' => 'remove_project', 'gpid' => $gpid($uu2)));
	check('taken out by its owner, nobody else worked in it: no copy', $copies($uu2) === 0 && $gpid($uu2) === 0 && $proj($uu2) !== null);
	RgProjects::add($rg, $P['contributor'], $gid, 'experimental', $uu2);
	$x = $add('editor', $pk2, 'S2');
	page('POST', "$API/delete_experiment.php?id=$x", $S['editor']);
	check('the page warns once someone else worked in it', strpos(html_entity_decode(page('GET', "/research_group?g=$gid", $S['contributor'])['body']), 'Others in the group have worked in it, so the group keeps a copy') !== false);
	$post('contributor', $gid, array('action' => 'remove_project', 'gpid' => $gpid($uu2)));
	$c2 = $copyOf($uu2);
	check('then taking it out leaves a copy', $copies($uu2) === 1 && $c2->reason === 'taken_out' && $role('contributor', $c2->pkey) === 'contributor');
	check('worded so', ExpProjectCopy::origin($db, $c2->copy_project_id) === "Group copy of Ana Ruiz's project, made $today when the project was taken out of the group");
	list($pk3, $uu3) = $newProject('contributor', 'Third'); $s1 = $add('contributor', $pk3, 'T1');
	RgProjects::add($rg, $P['contributor'], $gid, 'experimental', $uu3);
	$sec = page('GET', "$API/get_experiment.php?id=$s1", $S['editor'])['json'];
	page('POST', "$API/save_experiment.php", $S['editor'], array('pkey' => $s1, 'sections' => array('daq' => array('daq' => array('name' => 'logger'))), 'section_tokens' => $sec['section_tokens']));
	$sec = page('GET', "$API/get_experiment.php?id=$s1", $S['contributor'])['json'];
	page('POST', "$API/save_experiment.php", $S['contributor'], array('pkey' => $s1, 'sections' => array('daq' => array('daq' => array('name' => 'logger two'))), 'section_tokens' => $sec['section_tokens']));
	$change = $exps($uu3)['T1'];
	check('a change by someone else counts, also after its owner saved again', RgProjects::othersWorked($rg, $uu3) === true && strpos($change->json, 'logger two') !== false && (int)$change->modified_by === $P['contributor']);
	$post('owner', $gid, array('action' => 'remove_project', 'gpid' => $gpid($uu3), 'keep' => '0'));
	check('taken out by the group\'s owner without a copy: none, whatever happened in it', $copies($uu3) === 0 && $gpid($uu3) === 0);
	RgProjects::add($rg, $P['contributor'], $gid, 'experimental', $uu3);
	check('the group\'s owner gets both choices for it', substr_count($b = page('GET', "/research_group?g=$gid", $S['owner'])['body'], 'Take Out, Keep a Copy</button>') === 1 && substr_count($b, 'Take Out, No Copy</button>') === 1);
	$post('owner', $gid, array('action' => 'remove_project', 'gpid' => $gpid($uu3), 'keep' => '1'));
	check('with one: a copy', $copies($uu3) === 1 && $copyOf($uu3)->reason === 'released');
	$post('owner', $gid, array('action' => 'remove_project', 'gpid' => $gpid($uuO), 'keep' => '1'));
	check('their own project: never a copy', $copies($uuO) === 0 && $gpid($uuO) === 0);
	RgProjects::add($rg, $P['contributor'], $gid, 'experimental', $uu2); RgProjects::add($rg, $P['contributor'], $gid, 'experimental', $uu3);
	$post('owner', $gid, array('action' => 'remove', 'pkey' => $P['contributor']));
	check('a removed member: a copy of each project they added', $copies($uu2) === 2 && $copies($uu3) === 2 && $copyOf($uu3)->reason === 'removed' && strpos(html_entity_decode(page('GET', "/research_group?g=$gid", $S['owner'])['body']), "keeps a copy of \"{$PREFIX}Second $run\" and \"{$PREFIX}Third $run\"") !== false);

	section('Closing an account');
	check('refused while the person owns a group', strpos((function () use ($rg, $P) { try { RgGroups::closeAccount($rg, $P['owner']); } catch (RgError $e) { return $e->getMessage(); } return ''; })(), "\"{$PREFIX}Lab $run\"") !== false);
	$join($gid, 'contributor', 'editor'); $g2 = $group('Second lab'); $join($g2, 'contributor', 'contributor');
	$g3 = $group('Third lab'); RgGroups::invite($rg, $P['owner'], $g3, $U['contributor']['email'], 'viewer');
	RgProjects::add($rg, $P['contributor'], $gid, 'experimental', $uu2); RgProjects::add($rg, $P['contributor'], $g2, 'experimental', $uu3);
	RgGroups::closeAccount($rg, $P['contributor'], $made);
	check('else they leave every group, each with its copy, and invitations are closed', count($made) === 2 && $copyOf($uu2)->reason === 'account' && $inGroup($g2) == array($copyOf($uu3)->copy_project_id)
		&& (int)$db->get_var_prepared("SELECT count(*) FROM strabogroups.members WHERE user_pkey = $1 AND state IN ('active', 'invited') AND group_id IN ($2, $3, $4)", array($P['contributor'], $gid, $g2, $g3)) === 0);

	// Through the API and the page, with an account made for this (the page's own success path calls the mailing list service)
	$mail = 'pctest-' . $run . '@test.strabospot.org'; $pw = bin2hex(random_bytes(8));
	$db->prepare_query("INSERT INTO users (email, password, firstname, lastname, hash, active, deleted) VALUES ($1, crypt($2, gen_salt('bf')), 'Pat', 'Closing', $3, true, false)", array($mail, $pw, md5($mail)));
	$TEMP = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1", array($mail));
	$U['temp'] = array('pkey' => $TEMP, 'email' => $mail); $P['temp'] = $TEMP; $S['temp'] = forgeSession($TEMP, $mail);
	$close = function () use ($mail, $pw) {
		$ch = curl_init('http://localhost/db/account');
		curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_USERPWD => "$mail:$pw", CURLOPT_TIMEOUT => 60));
		$body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
		return array($code, $body);
	};
	$deleted = function () use ($db, $TEMP) { return $db->get_var_prepared("SELECT deleted FROM users WHERE pkey = $1", array($TEMP)) === 't'; };
	$join($gid, 'temp', 'contributor');
	list($pkT, $uuT) = $newProject('temp', 'Pats project'); $add('temp', $pkT, 'P1');
	RgProjects::add($rg, $TEMP, $gid, 'experimental', $uuT);
	$gt = (int)RgGroups::create($rg, $TEMP, "{$PREFIX}Pats lab $run");
	$b = html_entity_decode(page('POST', '/delete_account', $S['temp'], null, array('email' => $mail, 'password' => $pw, 'accountsubmit' => 'Delete Account'))['body']);
	check('the page refuses while they own a group, and names it', strpos($b, "{$PREFIX}Pats lab $run") !== false && strpos($b, 'Account deleted') === false && !$deleted());
	$a = $close();
	check('so does the API', $a[0] === 409 && strpos($a[1], 'Pats lab') !== false && !$deleted() && $copies($uuT) === 0, json_encode($a));
	RgGroups::delete($rg, $TEMP, $gt);
	$a = $close();
	check('without one the account is closed and the group has its copy', $a[0] === 204 && $deleted() && $copies($uuT) === 1 && $role('owner', $copyOf($uuT)->pkey) === 'owner', json_encode($a));

	section('A copy of a copy, and a deleted group');
	$uc = $copyOf($uu3)->copy_project_id;
	$db->prepare_query("DELETE FROM strabogroups.projects WHERE project_id = $1", array($uc));
	$ge = (int)RgGroups::create($rg, $P['editor'], "{$PREFIX}Editor lab $run");
	RgGroups::invite($rg, $P['editor'], $ge, $U['owner']['email'], 'editor');
	RgGroups::accept($rg, $P['owner'], $ge, $db->get_var_prepared("SELECT invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($ge, $P['owner'])));
	RgProjects::add($rg, $P['owner'], $ge, 'experimental', $uc);
	RgGroups::leave($rg, $P['owner'], $ge);
	check('it names both', ExpProjectCopy::origin($db, $copyOf($uc)->copy_project_id) === "Group copy of Test Owner's project, made $today when Test Owner left the group. That project was itself a group copy of Ana Ruiz's project, made $today when Ana Ruiz left the group");
	$join($g2, 'contributor', 'contributor'); RgProjects::add($rg, $P['contributor'], $g2, 'experimental', $uu3);
	$nc = $copies($uu3);
	RgGroups::delete($rg, $P['owner'], $g2);
	check('a deleted group keeps no copy, and the project can be deleted', $copies($uu3) === $nc && page('POST', "$API/delete_project.php?id=$pk3", $S['contributor'])['code'] === 200 && $proj($uu3) === null);
} finally {
	cleanup();
	if (!empty($TEMP)) {
		foreach (array('strabogroups.members WHERE user_pkey = $1 OR invited_by = $1 OR removed_by = $1', 'straboexp.versions WHERE userpkey = $1', 'users WHERE pkey = $1') as $x) $db->prepare_query("DELETE FROM $x", array($TEMP));
	}
	foreach ($sessionFiles as $f) @unlink($f);
}
echo "\n" . (count($failures) === 0 ? 'ALL PASS' : count($failures) . ' FAILED: ' . implode('; ', $failures)) . "\n";
exit(count($failures) === 0 ? 0 : 1);
