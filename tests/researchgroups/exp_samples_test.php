<?php
/**
 * File: exp_samples_test.php
 * Description: Samples of other people in StraboExperimental experiments
 *              (experimental/lib/exp_samples.php, exp_sample_sync()): which
 *              samples a group member is offered and may link, that a linked
 *              sample of someone else is never changed, unlinking, deleting
 *              on either side, version restore, public projects, and
 *              StraboField samples (number ids).
 *
 *              Usage:
 *                docker exec strabo-php timeout 900 php /srv/app/www/tests/researchgroups/exp_samples_test.php
 *
 *              Uses the fixture accounts of tests/collaboration/setup_test_data.php.
 *              Groups, projects and samples are named "estest-..." and deleted
 *              before and after the run. Exits non-zero on any failure.
 */

require_once '/srv/app/www/includes/config.inc.php';
require_once '/srv/app/www/db.php';
require_once '/srv/app/www/neodb.php';
require_once '/srv/app/www/includes/UUID.php';
require_once '/srv/app/www/experimental/lib/exp_samples.php';
require_once '/srv/app/www/experimental/lib/sample_sync.php';
require_once '/srv/app/www/samplesdb/lib/sample_public.php';

$PREFIX = 'estest-';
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
function page($method, $path, $sid, $json = null) {
	$ch = curl_init('http://localhost' . $path);
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 120,
		CURLOPT_HTTPHEADER => array('Cookie: PHPSESSID=' . $sid, 'Content-Type: application/json'));
	if ($json !== null) $o[CURLOPT_POSTFIELDS] = json_encode($json);
	curl_setopt_array($ch, $o);
	$body = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	return array('code' => $code, 'body' => $body, 'json' => json_decode($body, true));
}
function cleanup() {
	global $db, $PREFIX, $U;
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

/** A sample made outside Experimental. $field = a StraboField sample with a number id. */
$mkSample = function ($who, $name, $field = false) use ($db, $P, $PREFIX, $run, $uuidGen) {
	$id = $field ? (string)(99000000000000 + random_int(1, 999999999)) : $uuidGen->v4();
	$db->prepare_query("INSERT INTO strabosamples.samples (id, userpkey, name, igsn, description, created_by, modified_by, field_data, display_sample_type)
		VALUES ($1, $2, $3, $4, 'as entered by its owner', $2, $2, $5, $6)",
		array($id, $P[$who], "$PREFIX$name $run", 'IG' . strtoupper(substr(md5($name . $run), 0, 7)), $field ? '{"label":"x"}' : null, $field ? 'intact_rock' : null));
	return $id;
};
$spine = function ($id, $who) use ($db, $P) {
	$r = $db->get_row_prepared("SELECT md5(row_to_json(s)::text) AS h FROM strabosamples.samples s WHERE id = $1 AND userpkey = $2", array($id, $P[$who]));
	return $r ? $r->h : null;
};
$links = function ($id, $who) use ($db, $P) {
	return (int)$db->get_var_prepared("SELECT count(*) FROM strabosamples.sample_subsystem_links WHERE sample_id = $1 AND sample_userpkey = $2 AND subsystem = 'experimental'", array($id, $P[$who]));
};
$rowsOf = function ($id) use ($db) { return (int)$db->get_var_prepared("SELECT count(*) FROM strabosamples.samples WHERE id = $1", array($id)); };
$sampleBody = function ($id, $owner, $name) {
	$s = array('name' => $name, 'id' => $name, 'igsn' => '', 'description' => 'changed in the experiment',
		'material' => array('material' => array('type' => 'Igneous Rock', 'name' => 'granite', 'state' => 'Homogeneous')));
	if ($id !== null) $s['strabo_id'] = $id;
	if ($owner !== null) $s['strabo_owner'] = $owner;
	return $s;
};
$doc = function ($title, $sample) {
	return array('facility' => new stdClass(), 'apparatus' => array('name' => 'Rig', 'type' => 'Triaxial (conventional)'), 'daq' => new stdClass(),
		'sample' => $sample === null ? new stdClass() : $sample, 'experiment' => array('id' => $title, 'title' => $title), 'data' => new stdClass());
};
$newProject = function ($who, $name) use ($S, $API, $PREFIX, $run) {
	$r = page('POST', "$API/save_project.php", $S[$who], array('name' => "$PREFIX$name $run", 'description' => ''));
	return array((int)$r['json']['pkey'], $r['json']['uuid']);
};
$add = function ($who, $proj, $title, $sample) use ($S, $API, $doc) {
	return page('POST', "$API/save_experiment.php", $S[$who], array('project_pkey' => $proj, 'experiment_id' => $title, 'data' => $doc($title, $sample)));
};
$change = function ($who, $pkey, $title, $sample) use ($S, $API, $doc) {
	return page('POST', "$API/save_experiment.php", $S[$who], array('pkey' => $pkey, 'experiment_id' => $title, 'data' => $doc($title, $sample)));
};
$stored = function ($exp) use ($db) {
	$r = $db->get_row_prepared("SELECT sm.strabo_id, sm.sample_owner, e.json FROM straboexp.experiment e LEFT JOIN straboexp.sample sm ON sm.experiment_pkey = e.pkey WHERE e.pkey = $1", array($exp));
	$j = json_decode($r->json);
	return array('id' => $r->strabo_id, 'owner' => $r->sample_owner === null ? null : (int)$r->sample_owner,
		'jsonId' => isset($j->sample->strabo_id) ? $j->sample->strabo_id : null, 'jsonOwner' => isset($j->sample->strabo_owner) ? (int)$j->sample->strabo_owner : null);
};
$offered = function ($who, $proj) use ($S, $API) {
	$out = array();
	$r = page('GET', "$API/get_my_samples.php?project=$proj", $S[$who]);
	foreach ((array)($r['json']['samples'] ?? array()) as $s) $out[(int)$s['userpkey'] . '|' . $s['id']] = $s;
	return $out;
};

try {
	section('Setup');
	$g = RgGroups::create($rg, $P['owner'], "{$PREFIX}Lab $run");
	$gid = is_array($g) ? (int)$g['id'] : (int)$g;
	foreach (array('editor' => 'editor', 'contributor' => 'contributor', 'viewer' => 'viewer') as $who => $role) {
		RgGroups::invite($rg, $P['owner'], $gid, $U[$who]['email'], $role);
		$t = $db->get_var_prepared("SELECT invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($gid, $P[$who]));
		RgGroups::accept($rg, $P[$who], $gid, $t);
	}
	list($PA, $UA) = $newProject('owner', 'Project A');
	list($PB, $UB) = $newProject('owner', 'Project B');
	list($PX, $UX) = $newProject('owner', 'Not in the group');
	RgProjects::add($rg, $P['owner'], $gid, 'experimental', $UA);
	RgProjects::add($rg, $P['owner'], $gid, 'experimental', $UB);
	$oUsed = $mkSample('owner', 'owner used');
	$oUnused = $mkSample('owner', 'owner unused');
	$oOutside = $mkSample('owner', 'owner outside');
	$oField = $mkSample('owner', 'owner field', true);
	$eOwn = $mkSample('editor', 'editor own');
	$cOwn = $mkSample('contributor', 'contributor own');
	$xOwn = $mkSample('outsider', 'outsider own');
	$E1 = (int)$add('owner', $PA, 'A1', $sampleBody($oUsed, null, "{$PREFIX}owner used $run"))['json']['pkey'];
	$EX = (int)$add('owner', $PX, 'X1', $sampleBody($oOutside, null, "{$PREFIX}owner outside $run"))['json']['pkey'];
	check('a group, two projects in it, one outside, samples', $gid > 0 && $PA > 0 && $PB > 0 && $PX > 0 && $E1 > 0 && $EX > 0);

	section('A StraboField sample (number id) is linked');
	$EF = (int)$add('owner', $PB, 'B1', $sampleBody($oField, null, "{$PREFIX}owner field $run"))['json']['pkey'];
	$st = $stored($EF);
	check('the experiment is linked to it, in the row and in the document', $st['id'] === $oField && $st['jsonId'] === $oField && $st['owner'] === null && $links($oField, 'owner') === 1, json_encode($st));
	check('no second sample was made', $rowsOf($oField) === 1);
	$e = page('GET', "$API/get_experiment.php?id=$EF", $S['owner'])['json'];
	check('the material type stays the one chosen in the experiment', $e['data']['sample']['material']['material']['type'] === 'Igneous Rock', json_encode($e['data']['sample']['material']));
	check('its name comes from the sample', $e['data']['sample']['name'] === "{$PREFIX}owner field $run");
	check('it still reads the same after another save', $change('owner', $EF, 'B1', $sampleBody($oField, null, "{$PREFIX}owner field $run"))['code'] === 200 && $stored($EF)['id'] === $oField && $links($oField, 'owner') === 1);

	section('What is offered');
	$l = $offered('editor', $PA);
	check('a member: own samples and the ones used in the group', isset($l[$P['editor'] . "|$eOwn"], $l[$P['owner'] . "|$oUsed"], $l[$P['owner'] . "|$oField"]));
	check('not the owner\'s other samples, used outside the group or nowhere', !isset($l[$P['owner'] . "|$oUnused"]) && !isset($l[$P['owner'] . "|$oOutside"]));
	check('nobody else\'s', !isset($l[$P['contributor'] . "|$cOwn"]) && !isset($l[$P['outsider'] . "|$xOwn"]));
	check('they can be linked, and say whose they are', $l[$P['owner'] . "|$oUsed"]['linkable'] === true && $l[$P['owner'] . "|$oUsed"]['owner_name'] === 'Test Owner' && $l[$P['editor'] . "|$eOwn"]['linkable'] === true && !isset($l[$P['editor'] . "|$eOwn"]['owner_name']));
	$l = $offered('owner', $PA);
	check('the owner: all their own', isset($l[$P['owner'] . "|$oUnused"], $l[$P['owner'] . "|$oOutside"], $l[$P['owner'] . "|$oUsed"]) && !isset($l[$P['editor'] . "|$eOwn"]));
	check('a viewer and a stranger get no list', page('GET', "$API/get_my_samples.php?project=$PA", $S['viewer'])['code'] === 404 && page('GET', "$API/get_my_samples.php?project=$PA", $S['outsider'])['code'] === 404);
	$gpB = (int)$db->get_var_prepared("SELECT id FROM strabogroups.projects WHERE project_id = $1", array($UB));
	RgProjects::setAccess($rg, $P['owner'], $gid, $gpB, $P['contributor'], 'none');
	$l = $offered('contributor', $PA);
	check('No access on a project hides the samples used only there', !isset($l[$P['owner'] . "|$oField"]) && isset($l[$P['owner'] . "|$oUsed"]));

	section('Linking a member\'s own sample in the owner\'s project');
	$before = $spine($eOwn, 'editor');
	$r = $add('editor', $PA, 'A2', $sampleBody($eOwn, $P['editor'], 'renamed in the form'));
	$E2 = (int)$r['json']['pkey'];
	$st = $stored($E2);
	check('saved with the link and the sample\'s owner', $r['code'] === 200 && $st === array('id' => $eOwn, 'owner' => $P['editor'], 'jsonId' => $eOwn, 'jsonOwner' => $P['editor']), json_encode($st) . $r['body']);
	check('the sample itself is exactly as it was', $spine($eOwn, 'editor') === $before);
	check('no copy of it under the project\'s owner', $rowsOf($eOwn) === 1 && $links($eOwn, 'editor') === 1);
	check('the sample keeps no data of the experiment', $db->get_var_prepared("SELECT experimental_data FROM strabosamples.samples WHERE id = $1", array($eOwn)) === null);
	$e = page('GET', "$API/get_experiment.php?id=$E2", $S['owner'])['json'];
	check('the experiment shows the sample\'s own name', $e['data']['sample']['name'] === "{$PREFIX}editor own $run");
	$ov = page('GET', '/experimental/overview_experiment.php?u=' . $e['uuid'], $S['owner'])['body'];
	check('the overview links to the owner of the sample', strpos($ov, "/samples/{$P['editor']}/$eOwn") !== false && strpos($ov, "/samples/{$P['owner']}/$eOwn") === false);
	check('the PDF is made', strpos(page('GET', "$API/download_pdf.php?id=$E2", $S['owner'])['body'], '%PDF') !== false);
	check('now the group is offered it', isset($offered('contributor', $PA)[$P['editor'] . "|$eOwn"], $offered('owner', $PB)[$P['editor'] . "|$eOwn"]));
	$g1 = page('GET', "$API/get_sample.php?id=$eOwn&owner={$P['editor']}&project=$PA", $S['contributor']);
	check('a member reads it, without who else it is shared with', $g1['code'] === 200 && $g1['json']['sample']['id'] === $eOwn && !isset($g1['json']['sample']['collaborators']));
	check('a viewer reads it too, a stranger does not', page('GET', "$API/get_sample.php?id=$eOwn&owner={$P['editor']}&project=$PA", $S['viewer'])['code'] === 200
		&& page('GET', "$API/get_sample.php?id=$eOwn&owner={$P['editor']}&project=$PA", $S['outsider'])['code'] === 404);
	check('a sample the group does not use is not read that way', page('GET', "$API/get_sample.php?id=$oUnused&owner={$P['owner']}&project=$PA", $S['editor'])['code'] === 404);

	section('Other people use it');
	$r = $add('contributor', $PA, 'A3', $sampleBody($eOwn, $P['editor'], 'x'));
	$E3 = (int)$r['json']['pkey'];
	check('a contributor links a colleague\'s sample', $stored($E3)['owner'] === $P['editor'] && $links($eOwn, 'editor') === 2);
	$r = $add('owner', $PB, 'B2', $sampleBody($eOwn, $P['editor'], 'x'));
	$E4 = (int)$r['json']['pkey'];
	check('so does the project\'s owner', $stored($E4)['owner'] === $P['editor'] && $links($eOwn, 'editor') === 3);
	check('a save by the owner, with no owner named, keeps the link', $change('owner', $E2, 'A2', $sampleBody($eOwn, null, 'x'))['code'] === 200 && $stored($E2)['owner'] === $P['editor'] && $stored($E2)['jsonOwner'] === $P['editor']);
	check('and the sample is still exactly as it was', $spine($eOwn, 'editor') === $before && $rowsOf($eOwn) === 1);

	section('What is refused');
	foreach (array(
		'a stranger\'s sample' => array('editor', $xOwn, $P['outsider']),
		'a colleague\'s sample the group does not use' => array('editor', $cOwn, $P['contributor']),
		'the owner\'s sample used only outside the group' => array('editor', $oOutside, $P['owner']),
		'the same without naming the owner' => array('editor', $oOutside, null),
		'a sample hidden by No access' => array('contributor', $oField, $P['owner']),
		'an owner that is not the sample\'s' => array('editor', $cOwn, $P['editor']),
	) as $label => $c) {
		$r = $add($c[0], $PA, 'bad', $sampleBody($c[1], $c[2], "{$PREFIX}own copy $run"));
		$st = $stored((int)$r['json']['pkey']);
		check("$label: saved as a new sample, not linked", $r['code'] === 200 && $st['id'] !== $c[1] && $st['owner'] === null && $st['jsonOwner'] === null && $st['jsonId'] === $st['id'] && $rowsOf($c[1]) === 1, json_encode($st));
	}
	$change('editor', $E3, 'A3', $sampleBody($xOwn, $P['outsider'], 'x'));
	check('changing a link to a stranger\'s sample leaves the link as it was', $stored($E3)['id'] === $eOwn && $stored($E3)['owner'] === $P['editor'] && $links($xOwn, 'outsider') === 0);

	section('Unlinking and deleting');
	$b = $sampleBody(null, null, "{$PREFIX}free $run"); $b['strabo_id'] = null;
	$change('contributor', $E3, 'A3', $b);
	$st = $stored($E3);
	check('unlink: the experiment has its own sample again, the project owner\'s', $st['id'] !== $eOwn && $st['owner'] === null && $st['jsonOwner'] === null && $links($eOwn, 'editor') === 2 && $spine($st['id'], 'owner') !== null);
	$change('contributor', $E3, 'A3', $sampleBody($eOwn, $P['editor'], 'x'));
	check('and can be linked again', $stored($E3)['owner'] === $P['editor'] && $links($eOwn, 'editor') === 3 && $rowsOf($st['id']) === 0);
	page('POST', "$API/delete_experiment.php?id=$E3", $S['contributor']);
	page('POST', "$API/delete_experiment.php?id=$E4", $S['owner']);
	check('deleting experiments removes their links only', $links($eOwn, 'editor') === 1 && $spine($eOwn, 'editor') === $before);
	$change('owner', $E2, 'A2', null);
	check('emptying the Sample section removes the last link, and the sample stays', $links($eOwn, 'editor') === 0 && $spine($eOwn, 'editor') === $before && $stored($E2)['id'] === null);

	section('Version restore');
	$change('editor', $E2, 'A2', $sampleBody($eOwn, $P['editor'], 'x'));
	$change('editor', $E2, 'A2 later', $sampleBody($eOwn, $P['editor'], 'x'));
	$ver = (int)$db->get_var_prepared("SELECT max(pkey) FROM straboexp.versions WHERE uuid = $1", array($UA));
	page('GET', "$API/activate_version.php?p=$ver", $S['owner']);
	$PA2 = (int)$db->get_var_prepared("SELECT pkey FROM straboexp.project WHERE uuid = $1", array($UA));
	$E2b = (int)$db->get_var_prepared("SELECT e.pkey FROM straboexp.experiment e WHERE project_pkey = $1 AND id = 'A2'", array($PA2));
	check('(restored)', $PA2 !== $PA && $E2b > 0);
	if ($E2b > 0) {
		check('the link to the colleague\'s sample is back, once', $stored($E2b) === array('id' => $eOwn, 'owner' => $P['editor'], 'jsonId' => $eOwn, 'jsonOwner' => $P['editor']) && $links($eOwn, 'editor') === 1, json_encode($stored($E2b)) . ' links ' . $links($eOwn, 'editor'));
		check('the sample is still exactly as it was, with no copy', $spine($eOwn, 'editor') === $before && $rowsOf($eOwn) === 1);

		section('Making the owner\'s project public says nothing about the member\'s sample');
		page('GET', "$API/project_public.php?projectid=$PA2&state=public", $S['owner']);
		check('(public)', $db->get_var_prepared("SELECT ispublic FROM straboexp.project WHERE pkey = $1", array($PA2)) === 't');
		check('its page is not public, the owner\'s own sample\'s is', samples_public_status($db, $eOwn, $P['editor']) === null && samples_public_status($db, $oUsed, $P['owner']) !== null);
		check('nor is it in the search under that project', (int)$db->get_var_prepared("SELECT count(*) FROM strabosearch.item_hit WHERE item_type = 'sample' AND item_id = $1", array($eOwn)) === 0);
		check('a stranger who reads the public project cannot open the sample through it', page('GET', "$API/get_sample.php?id=$eOwn&owner={$P['editor']}&project=$PA2", $S['outsider'])['code'] === 404);

		section('The member deletes their sample');
		$db->prepare_query("DELETE FROM strabosamples.samples WHERE id = $1 AND userpkey = $2", array($eOwn, $P['editor']));
		check('the experiment still opens', page('GET', "$API/get_experiment.php?id=$E2b", $S['owner'])['code'] === 200);
		$r = $change('owner', $E2b, 'A2', $sampleBody($eOwn, $P['editor'], "{$PREFIX}editor own $run"));
		$st = $stored($E2b);
		check('the next save gives the project\'s owner a sample of what the experiment holds', $r['code'] === 200 && $st['id'] !== $eOwn && $st['owner'] === null && $st['jsonOwner'] === null && $spine($st['id'], 'owner') !== null && $rowsOf($eOwn) === 0, json_encode($st));
	}

	section('Outside a group nothing changed');
	$l = $offered('owner', $PX);
	check('the owner of a project of their own: all their samples, nobody else\'s', isset($l[$P['owner'] . "|$oUnused"]) && !isset($l[$P['contributor'] . "|$cOwn"]));
	ExpCollab::invite($rg, $P['owner'], $UX, $U['editor']['email'], 'editor');
	ExpCollab::answer($rg, $P['editor'], $UX, $db->get_var_prepared("SELECT invite_token FROM straboexp.collaborators WHERE project_uuid = $1 AND user_pkey = $2", array($UX, $P['editor'])), true);
	$l = $offered('editor', $PX);
	check('a direct collaborator: the owner\'s samples, all linkable', isset($l[$P['owner'] . "|$oUnused"]) && count(array_filter($l, function ($s) use ($P) { return (int)$s['userpkey'] !== $P['owner'] || $s['linkable'] !== true; })) === 0);
	$st = $stored((int)$add('editor', $PX, 'X2', $sampleBody($oUnused, null, "{$PREFIX}owner unused $run"))['json']['pkey']);
	check('and links one', $st['id'] === $oUnused && $st['owner'] === null);
} finally {
	cleanup();
	foreach ($sessionFiles as $f) @unlink($f);
}
echo "\n" . (count($failures) === 0 ? 'ALL PASS' : count($failures) . ' FAILED: ' . implode('; ', $failures)) . "\n";
exit(count($failures) === 0 ? 0 : 1);
