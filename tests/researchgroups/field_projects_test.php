<?php
/**
 * File: tests/researchgroups/field_projects_test.php
 * Description: StraboField projects in Research Groups: the collaborator list
 *              the group fills in (researchgroups/lib/RgField.php), what the
 *              API and the pages then allow, guests, people who hold a project
 *              with the same id, and a project leaving with its copy
 *              (RgFieldLeaving.php, FieldCopy into another account).
 *
 *              Accounts 94861 to 94867 are made here and removed again.
 *
 *              docker exec strabo-php php /srv/app/www/tests/researchgroups/field_projects_test.php
 *
 * @package    StraboSpot Tests
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
error_reporting(E_ERROR);
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'db/strabospotclass.php';
require_once 'includes/geophp/geoPHP.inc';
require_once 'includes/UUID.php';
require_once 'db/lib/search_sync.php';
require_once 'includes/fieldcopy/FieldCopyJob.php';
require_once 'includes/transfer/ProjectTransfer.php';
require_once 'db/services/CollaborationAuth.php';
require_once 'tests/lib/microsync_client.php';
require_once 'researchgroups/lib/RgProjects.php';
RgFieldLeaving::$start = false; // the test runs the worker itself

$ROOT = '/srv/app/www';
$SESS = '/var/lib/php/sessions';
$PREFIX = 'rgftest-';
$P = array('owner' => 94861, 'manager' => 94862, 'editor' => 94863, 'contributor' => 94864, 'viewer' => 94865, 'late' => 94866, 'outsider' => 94867);
$ALL = implode(',', $P);
$E = array(); foreach ($P as $k => $pk) $E[$k] = "rgftest-$k@example.org";
$failures = 0; $sids = array(); $photos = array();
function check($label, $cond, $detail = null) {
	global $failures;
	echo ($cond ? '  PASS' : '  FAIL') . "  $label" . (!$cond && $detail !== null ? '  -> ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 700) : '') . "\n";
	if (!$cond) $failures++;
}
function section($t) { echo "\n== $t\n"; }
function cleanup() {
	global $db, $neodb, $ALL, $ROOT, $SESS, $sids, $PREFIX, $photos;
	foreach ($neodb->get_results("MATCH (i:Image) WHERE i.userpkey IN [$ALL] RETURN i.filename AS f") ?: array() as $r) $photos[] = (string)$r->get('f');
	foreach (array_unique($photos) as $f) if (preg_match('/^\d+$/', $f)) @unlink("$ROOT/dbimages/$f");
	// (label by label: only then an index is used; without one this reads the whole database)
	foreach (array('Project', 'Dataset', 'Spot', 'Image', 'Orientation', 'Sample', 'Tag', 'Trace', 'RockUnit', 'User') as $label) $neodb->query("MATCH (n:$label) WHERE n.userpkey IN [$ALL] DETACH DELETE n");
	foreach (array('item_hit' => 'item_userpkey', 'image_hit' => 'image_userpkey') as $t => $c) $db->query("DELETE FROM strabosearch.$t WHERE $c IN ($ALL) OR project_userpkey IN ($ALL)");
	$db->query("DELETE FROM project WHERE user_pkey IN ($ALL)");
	foreach (array('sample_subsystem_links', 'sample_collaborators', 'sample_changelog') as $t) $db->query("DELETE FROM strabosamples.$t WHERE sample_userpkey IN ($ALL)");
	$db->query("DELETE FROM strabosamples.samples WHERE userpkey IN ($ALL)");
	foreach ($db->get_results("SELECT uuid FROM versions WHERE userpkey IN ($ALL)") ?: array() as $r) if (preg_match('/^[0-9a-f-]{36}$/i', (string)$r->uuid)) @unlink("$ROOT/versions/" . $r->uuid);
	$db->query("DELETE FROM versions WHERE userpkey IN ($ALL)");
	$db->query("DELETE FROM project_guests WHERE project_owner_user_pkey IN ($ALL)");
	$db->query("DELETE FROM collaborators WHERE project_owner_user_pkey IN ($ALL) OR collaborator_user_pkey IN ($ALL)");
	$db->query("DELETE FROM strabogroups.project_copies WHERE copy_owner IN ($ALL) OR source_owner IN ($ALL)");
	$db->query("DELETE FROM strabogroups.groups WHERE name LIKE '$PREFIX%'");
	$db->query("DELETE FROM users WHERE pkey IN ($ALL)");
	foreach ($sids as $sid) @unlink("$SESS/sess_$sid");
}
register_shutdown_function(function () { $GLOBALS['neodb']->reconnect(); cleanup(); }); // (a failed query leaves the connection dead)
cleanup();

$S = array(); $T = array();
$CSRF = bin2hex(random_bytes(16));
foreach ($P as $k => $pk) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, password, hash, email, active) VALUES ($1, $2, 'Rgf', crypt('fixture-pw', gen_salt('md5')), $3, $4, true)",
		array($pk, ucfirst($k), 'rgftesthash' . $pk, $E[$k]));
	$neodb->query("CREATE (:User {userpkey: $pk, email: '{$E[$k]}', firstname: '" . ucfirst($k) . "', lastname: 'Rgf'})");
	$S[$k] = substr(bin2hex(random_bytes(16)), 0, 26);
	$sids[] = $S[$k];
	file_put_contents("$SESS/sess_{$S[$k]}", 'loggedin|s:3:"yes";userpkey|i:' . $pk . ';username|s:' . strlen($E[$k]) . ':"' . $E[$k] . '";LAST_ACTIVITY|i:' . time() . ';rg_token|s:32:"' . $CSRF . '";');
	chmod("$SESS/sess_{$S[$k]}", 0600); chown("$SESS/sess_{$S[$k]}", 'www-data'); chgrp("$SESS/sess_{$S[$k]}", 'www-data');
	$T[$k] = token($pk);
}
/** [code, text, Location, html] */
function web($path, $who, $post = null) {
	global $S;
	$ch = curl_init('http://localhost' . $path);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => array('Cookie: PHPSESSID=' . $S[$who]))
		+ ($post === null ? array() : array(CURLOPT_POSTFIELDS => http_build_query($post))));
	$raw = (string)curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	// RGF_SNAP=<folder>: keep every page, to look at it in a browser
	static $snap = 0;
	if (getenv('RGF_SNAP') && $code === 200) file_put_contents(getenv('RGF_SNAP') . sprintf('/%02d-%s-%s.html', ++$snap, $who, preg_replace('/\W+/', '_', explode('?', $path)[0])), preg_replace('/^.*?\r\n\r\n/s', '', $raw));
	return array($code, trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($raw), ENT_QUOTES))), preg_match('/^Location:\s*(.+)$/mi', $raw, $m) ? trim($m[1]) : '', $raw);
}
function clean($r) { return $r[0] === 200 && !preg_match('~<b>(Warning|Notice|Deprecated|Fatal error|Parse error)</b>~', $r[3]); }
function api($method, $path, $who, $body = null) { global $T; return http_req($method, 'http://localhost/jwtdb' . $path, $T[$who], $body); }
function strabo($pk) { global $db, $neodb; $s = new StraboSpot($neodb, $pk, $db); $s->setuuid(new UUID()); return $s; }
$n = 94861000000000;
/** A project of $pk with one dataset, a spot with a photo and a sample: ids. */
function project($pk, $name, $id = null) {
	global $n, $db, $neodb, $ROOT, $photos;
	$i = array('p' => $id ?? ++$n, 'd' => ++$n, 's' => ++$n, 'i' => ++$n, 'smp' => ++$n);
	$s = strabo($pk);
	$s->insertProject(json_encode(array('id' => $i['p'], 'description' => array('project_name' => $name), 'date' => '2026-12-29', 'modified_timestamp' => 1798500000000,
		'tags' => array(array('id' => ++$n, 'name' => 'Tag', 'type' => 'concept', 'spots' => array($i['s']))))));
	dataset($pk, $i, 'Dataset one');
	$f = $db->get_var("select nextval('image_seq')");
	file_put_contents("$ROOT/dbimages/$f", "photo $f");
	$photos[] = $f;
	$neodb->query("MATCH (x:Image) WHERE x.id = {$i['i']} AND x.userpkey = $pk SET x.filename = '$f', x.imagesha1 = '" . sha1("photo $f") . "' RETURN x");
	return $i;
}
function dataset($pk, $i, $name) {
	global $db, $neodb;
	$s = strabo($pk);
	$s->insertDataset(json_encode(array('id' => $i['d'], 'name' => $name, 'date' => '2026-12-29', 'modified_timestamp' => 1798500000000)), null, $pk);
	$s->addDatasetToProject($i['p'], $i['d'], 'HAS_DATASET');
	$s->setSampleSyncContext($i['p'], $i['d']);
	$s->insertSpot(json_encode(array('type' => 'Feature', 'geometry' => array('type' => 'Point', 'coordinates' => array(-95.2, 38.9)),
		'properties' => array('id' => $i['s'], 'name' => 'Spot 1', 'date' => '2026-12-29', 'modified_timestamp' => 1798500000000, 'images' => array(array('id' => $i['i'], 'title' => 'P1', 'annotated' => true)),
			'samples' => array(array('id' => $i['smp'], 'label' => 'RGF-1'))))));
	$s->addSpotToDataset($i['d'], $i['s']);
	$s->clearSampleSyncContext();
	$s->setDatasetCenter($i['d']);
	$s->buildPgDataset($i['d']);
	field_search_sync_dataset($db, $neodb, $i['d'], $pk);
}
$rg = new MsDb($db);
$auth = new CollaborationAuth($db, $neodb);
$refused = function ($fn) { try { $fn(); } catch (RgError $e) { return $e->errorCode; } return null; };
$join = function ($gid, $who, $role) use ($rg, &$P, &$E) {
	RgGroups::invite($rg, $P['owner'], $gid, $E[$who], $role);
	RgGroups::accept($rg, $P[$who], $gid, $rg->val("SELECT invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($gid, $P[$who])));
};
/** Who is on the list of a project: "manager=edit* ..." (* = through the group). Removed people are not named. */
$list = function ($owner, $pid) use ($rg, $P) {
	$out = array();
	foreach ($rg->rows("SELECT collaborator_user_pkey AS u, collaboration_level AS l, group_id FROM collaborators WHERE project_owner_user_pkey = $1 AND strabo_project_id = $2 AND accepted AND NOT disabled ORDER BY 1",
		array($owner, (string)$pid)) as $r) $out[] = array_search((int)$r['u'], $P, true) . '=' . $r['l'] . ($r['group_id'] === null ? '' : '*');
	return implode(' ', $out);
};
$gpid = function ($key) use ($rg) { return (int)$rg->val("SELECT id FROM strabogroups.projects WHERE app = 'field' AND project_id = $1", array($key)); };
$agree = function () use ($rg, $ALL) { return array_filter(RgField::check($rg), function ($d) use ($ALL) { return in_array($d['user'], explode(',', $ALL)); }); };
$perm = function ($who, $pid) use ($auth, $P) { return $auth->getProjectContext($P[$who], (string)$pid)->permissionLevel; };

// ---------------------------------------------------------------------------
section('a project goes into a group');
$gid = RgGroups::create($rg, $P['owner'], $PREFIX . 'group', '');
foreach (array('manager', 'editor', 'contributor', 'viewer') as $r) $join($gid, $r, $r);
$A = project($P['contributor'], $PREFIX . 'A');
$keyA = RgField::key($P['contributor'], $A['p']);
check('a key is split again, and nothing else is', RgField::split($keyA) === array($P['contributor'], $A['p']) && RgField::split('12') === null && RgField::split('1-2-3') === null && RgField::split("1-2\n") === null || RgField::split("1-2\n") === array(1, 2));
check('it can be added', in_array($keyA, array_column(RgProjects::addable($rg, $P['contributor'], 'field'), 'project_id'), true));
check('a viewer cannot add', $refused(function () use ($rg, $P, $gid, $keyA) { RgProjects::add($rg, $P['viewer'], $gid, 'field', $keyA); }) === 'forbidden');
check('someone else\'s cannot be added', $refused(function () use ($rg, $P, $gid, $keyA) { RgProjects::add($rg, $P['editor'], $gid, 'field', $keyA); }) === 'not_yours');
$r = web('/research_group_action', 'contributor', array('gid' => $gid, 'csrf' => $CSRF, 'action' => 'add_project', 'project' => 'field:' . $keyA));
check('added through the page, everyone on the list at their level', $list($P['contributor'], $A['p']) === 'owner=edit* manager=edit* editor=edit* viewer=readonly*', array($r[0], $list($P['contributor'], $A['p'])));
check('the server\'s own rules agree', array($perm('owner', $A['p']), $perm('editor', $A['p']), $perm('viewer', $A['p']), $perm('outsider', $A['p'])) === array('edit', 'edit', 'readonly', 'none'));
check('samples of the project get no lasting grants', (int)$rg->val("SELECT count(*) FROM strabosamples.sample_collaborators WHERE sample_userpkey = $1", array($P['contributor'])) === 0);

section('what the app and the pages do');
$mine = api('GET', '/myProjects', 'editor');
check('the app lists it for a member', $mine['code'] === 200 && strpos($mine['raw'], (string)$A['p']) !== false, $mine['raw']);
check('and not for someone outside', strpos(api('GET', '/myProjects', 'outsider')['raw'], (string)$A['p']) === false);
$D = array('p' => $A['p'], 'd' => ++$n);
$r1 = api('POST', '/dataset', 'editor', array('id' => $D['d'], 'name' => 'Made by Editor', 'date' => '2026-12-29', 'modified_timestamp' => 1798500100000));
$r2 = api('POST', '/projectDatasets/' . $A['p'], 'editor', array('id' => $D['d']));
$made = $neodb->get_results("MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset) WHERE p.id = {$A['p']} AND d.id = {$D['d']} RETURN d.userpkey AS u, d.created_by AS c");
check('a member uploads a dataset of their own: under the owner, made by them', count($made) === 1 && (int)$made[0]->get('u') === $P['contributor'] && (int)$made[0]->get('c') === $P['editor'], array($r1['code'], $r2['code'], $r2['raw']));
$r = api('POST', '/projectDatasets/' . $A['p'], 'viewer', array('id' => ++$n));
check('a viewer does not', $r['code'] === 403 || $r['code'] === 404, $r['code']);
$r = web('/collaborate?p=' . $A['p'], 'contributor');
check('Collaborators points to the group', clean($r) && strpos($r[1], 'is in the research group') !== false && strpos($r[1], 'Invite') === false, $r[1]);
foreach (array('/invite_collaborators?p=', '/halt_collaboration?p=', '/delete_project?id=', '/transfer_project?p=') as $path) {
	$r = web($path . $A['p'], 'contributor');
	check("$path goes there too", $r[0] === 302 && strpos($r[2], '/collaborate?p=' . $A['p']) !== false, array($r[0], $r[2]));
}
$before = $list($P['contributor'], $A['p']);
$uu = $rg->val("SELECT uuid FROM collaborators WHERE collaborator_user_pkey = $1 AND group_id = $2", array($P['viewer'], $gid));
web("/update_collaboration_level?u=$uu&l=edit", 'contributor'); web("/delete_collaborator?u=$uu", 'contributor'); web("/delete_collaborator?u=$uu", 'viewer');
check('old links change nobody who is in through the group', $list($P['contributor'], $A['p']) === $before);
$r = api('DELETE', '/project/' . $A['p'], 'contributor');
check('the API does not delete it', $r['code'] === 409 && strpos($r['raw'], $PREFIX . 'group') !== false && $neodb->get_var("MATCH (p:Project) WHERE p.id = {$A['p']} RETURN count(p)") > 0, array($r['code'], $r['raw']));
strabo($P['contributor'])->createVersion($A['p']);
$ver = $rg->val("SELECT uuid FROM versions WHERE userpkey = $1 AND projectid = $2 ORDER BY pkey DESC LIMIT 1", array($P['contributor'], (string)$A['p']));
$x = $ver === null ? null : strabo($P['contributor'])->switchVersion($ver);
check('its owner cannot restore an older version', is_object($x) && strpos($x->Error, 'research group') !== false && (int)$neodb->get_var("MATCH (p:Project)-[:HAS_DATASET]->(d) WHERE p.id = {$A['p']} AND p.userpkey = {$P['contributor']} RETURN count(d)") === 2, array($ver, $x));
$tr = new ProjectTransfer($db, $neodb);
$el = $tr->checkEligibility($A['p'], $P['contributor'], $P['outsider']);
check('it cannot be transferred', !$el['ok'] && strpos($el['reason'], 'research group') !== false, $el);
foreach (array('owner', 'contributor', 'viewer') as $w) {
	$r = web('/research_group?g=' . $gid, $w);
	check("the group page for the $w", clean($r) && strpos($r[1], $PREFIX . 'A') !== false && strpos($r[1], 'Dataset: Made by Editor') !== false && strpos($r[1], '2 datasets') !== false, substr($r[1], 0, 600));
}
foreach (array('contributor' => 'Shared with the research group', 'viewer' => 'Shared through the research group') as $w => $says) {
	$r = web('/my_field_data', $w);
	check("My StraboField Data for the $w", clean($r) && strpos($r[1], $says . ' ' . $PREFIX . 'group') !== false && strpos($r[1], '(Remove)') === false, substr($r[1], 0, 600));
}
$r = web('/fpl/' . $A['p'] . '?owner=' . $P['contributor'], 'viewer');
check('a member opens the project page', $r[0] === 200 && strpos($r[1], $PREFIX . 'A') !== false, $r[0]);

section('people and levels');
RgProjects::setAccess($rg, $P['contributor'], $gid, $gpid($keyA), $P['editor'], 'viewer');
RgProjects::setAccess($rg, $P['contributor'], $gid, $gpid($keyA), $P['viewer'], 'none');
check('levels on one project', $list($P['contributor'], $A['p']) === 'owner=edit* manager=edit* editor=readonly*', $list($P['contributor'], $A['p']));
RgProjects::setAccess($rg, $P['contributor'], $gid, $gpid($keyA), $P['editor'], 'default');
RgGroups::changeRole($rg, $P['owner'], $gid, $P['manager'], 'viewer');
check('a new role in the group', $list($P['contributor'], $A['p']) === 'owner=edit* manager=readonly* editor=edit*', $list($P['contributor'], $A['p']));
RgProjects::setAccess($rg, $P['contributor'], $gid, $gpid($keyA), $P['viewer'], 'default');
// Someone with their own project of the same id
$own = project($P['late'], $PREFIX . 'own copy', $A['p']);
$join($gid, 'late', 'editor');
check('someone with their own copy is left out, and named', strpos($list($P['contributor'], $A['p']), 'late') === false && RgField::leftOut($rg, $keyA) === array($P['late'])
	&& strpos(web('/research_group?g=' . $gid, 'owner')[1], 'Late Rgf cannot open this project yet') !== false);
check('they cannot add that copy to the same group', $refused(function () use ($rg, $P, $gid, $own) { RgProjects::add($rg, $P['late'], $gid, 'field', RgField::key($P['late'], $own['p'])); }) === 'same_id');
$neodb->query("MATCH (p:Project) WHERE p.id = {$own['p']} AND p.userpkey = {$P['late']} DETACH DELETE p");
web('/research_group?g=' . $gid, 'owner');
check('once that copy is gone, the group page lets them in', strpos($list($P['contributor'], $A['p']), 'late=edit*') !== false, $list($P['contributor'], $A['p']));
RgGroups::remove($rg, $P['owner'], $gid, $P['late']);
$row = $rg->row("SELECT accepted, disabled, collaboration_level AS l, group_id FROM collaborators WHERE collaborator_user_pkey = $1 AND strabo_project_id = $2", array($P['late'], (string)$A['p']));
check('someone removed keeps a closed row, so their app cannot upload the project as their own', $row === array('accepted' => 'f', 'disabled' => 't', 'l' => 'readonly', 'group_id' => null)
	&& $perm('late', $A['p']) === 'none', $row);
check('lists and groups agree', $agree() === array(), $agree());

section('single collaborators and guests');
$B = project($P['contributor'], $PREFIX . 'B');
$keyB = RgField::key($P['contributor'], $B['p']);
$hand = function ($who, $accepted, $disabled) use ($db, $P, $B) {
	$db->prepare_query("DELETE FROM collaborators WHERE strabo_project_id = $1 AND collaborator_user_pkey = $2", array((string)$B['p'], $P[$who]));
	$db->prepare_query("INSERT INTO collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, disabled, uuid) VALUES ($1, $2, $3, 'edit', $4, $5, $6)",
		array((string)$B['p'], $P['contributor'], $P[$who], $accepted, $disabled, uuid()));
};
$addB = function () use ($rg, $P, $gid, $keyB) { return RgProjects::add($rg, $P['contributor'], $gid, 'field', $keyB); };
foreach (array('invited' => array('f', 'f'), 'active' => array('t', 'f'), 'paused' => array('t', 't')) as $what => $s) {
	$hand('outsider', $s[0], $s[1]);
	check("a project with someone $what cannot be added", $refused($addB) === 'shared' && array_column(RgProjects::addable($rg, $P['contributor'], 'field'), 'shared', 'project_id')[$keyB] === true);
}
$hand('outsider', 't', 'f');
$db->prepare_query("INSERT INTO project_guests (strabo_project_id, project_owner_user_pkey, device_key, name, level, issued_at, approval_text, approval_sig, joined_user_pkey) VALUES ($1, $2, 'rgftest-key', 'G', 'edit', 1, 'x', 'x', $3)",
	array((string)$B['p'], $P['contributor'], $P['outsider']));
check('with a guest from StraboField Lite it can', $refused($addB) === null && strpos($list($P['contributor'], $B['p']), 'outsider=edit') !== false && strpos($list($P['contributor'], $B['p']), 'outsider=edit*') === false, $list($P['contributor'], $B['p']));
check('the guest is in that project only', $perm('outsider', $B['p']) === 'edit' && $perm('outsider', $A['p']) === 'none' && $refused(function () use ($rg, $P, $gid) { RgGroups::group($rg, $gid, $P['outsider']); }) !== null);
$B2 = array('p' => $B['p'], 'd' => ++$n, 's' => ++$n, 'i' => ++$n, 'smp' => ++$n);
dataset($P['contributor'], $B2, 'With a sample');
$grants = array_column($rg->rows("SELECT collaborator_pkey FROM strabosamples.sample_collaborators WHERE sample_userpkey = $1 AND sample_id = $2", array($P['contributor'], (string)$B2['smp'])), 'collaborator_pkey');
check('a new sample gives the guest a lasting grant as always, the group\'s members none', array_map('intval', $grants) === array($P['outsider']), $grants);
$r = web('/research_group?g=' . $gid, 'owner');
check('the group page names the guest', clean($r) && strpos($r[1], 'Outsider Rgf') !== false && strpos($r[1], 'Invite to Group') !== false);
$act = function ($who, $a, $more) use ($gid, $CSRF) { return json_decode(preg_replace('/^.*?\r\n\r\n/s', '', web('/research_group_action', $who, array('gid' => $gid, 'csrf' => $CSRF, 'action' => $a, 'ajax' => 1) + $more)[3]), true); };
$x = $act('editor', 'remove_guest', array('gpid' => $gpid($keyB), 'pkey' => $P['outsider']));
check('an editor cannot remove the guest', $x['ok'] === false && $perm('outsider', $B['p']) === 'edit', $x);
$x = $act('owner', 'invite_guest', array('gpid' => $gpid($keyB), 'pkey' => $P['outsider'], 'role' => 'viewer'));
RgGroups::accept($rg, $P['outsider'], $gid, $rg->val("SELECT invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($gid, $P['outsider'])));
check('invited to the group, the guest becomes a member like the others', $x['ok'] === true && strpos($list($P['contributor'], $B['p']), 'outsider=readonly*') !== false && strpos($list($P['contributor'], $A['p']), 'outsider=readonly*') !== false, $x);
RgGroups::remove($rg, $P['owner'], $gid, $P['outsider']);
$hand('outsider', 't', 'f');
$x = $act('contributor', 'remove_guest', array('gpid' => $gpid($keyB), 'pkey' => $P['outsider']));
check('the project\'s owner removes a guest', $x['ok'] === true && $perm('outsider', $B['p']) === 'none', $x);
$hand('outsider', 't', 'f'); // stays for the next part

section('leaving at once, only when nobody else can change it');
$O = project($P['owner'], $PREFIX . 'O');
$keyO = RgField::key($P['owner'], $O['p']);
RgProjects::add($rg, $P['owner'], $gid, 'field', $keyO);
foreach (array('manager', 'editor', 'contributor') as $w) RgProjects::setAccess($rg, $P['owner'], $gid, $gpid($keyO), $P[$w], 'viewer');
$copies = null;
RgProjects::remove($rg, $P['owner'], $gid, $gpid($keyO), false, $copies);
check('everyone else could only look: gone at once, no copy', $copies === array() && $gpid($keyO) === 0 && $list($P['owner'], $O['p']) === '', $copies);
$takeB = function () use ($rg, $P, $gid, $gpid, $keyB) { $c = null; RgProjects::remove($rg, $P['contributor'], $gid, $gpid($keyB), false, $c); return $c; };
$c = $takeB();
$plan = $rg->row("SELECT leave_copy, round(extract(epoch FROM leave_at - now()) / 86400) AS days FROM strabogroups.projects WHERE id = $1", array($gpid($keyB)));
check('nobody has uploaded, but others can change it: seven days, the copy decided then', count($c) === 1 && $c[0]['days'] === 7 && $plan === array('leave_copy' => null, 'days' => '7'), array($c, $plan));
$r = web('/research_group?g=' . $gid, 'editor');
check('the page says what becomes of it', clean($r) && strpos($r[1], 'If others have worked in it by then, the group gets its own copy.') !== false);
$due = function ($id) use ($db) { $db->query("UPDATE strabogroups.projects SET leave_at = now() - interval '1 minute' WHERE id = " . (int)$id); };
$id = $gpid($keyB); $due($id);
$run = RgFieldLeaving::run($db, $neodb, null, array($id));
check('nobody did: gone without a copy, the guest stays', $run === array($id => 'left') && $gpid($keyB) === 0 && $list($P['contributor'], $B['p']) === 'outsider=edit', array($run, $list($P['contributor'], $B['p'])));
$db->prepare_query("DELETE FROM collaborators WHERE strabo_project_id = $1 AND collaborator_user_pkey = $2", array((string)$B['p'], $P['outsider']));
$addB(); $takeB();
$W = array('d' => ++$n);
api('POST', '/dataset', 'editor', array('id' => $W['d'], 'name' => 'Unsent until now', 'date' => '2026-12-29', 'modified_timestamp' => 1798500100000));
api('POST', '/projectDatasets/' . $B['p'], 'editor', array('id' => $W['d']));
$id = $gpid($keyB); $due($id);
$run = RgFieldLeaving::run($db, $neodb, null, array($id));
$k = RgField::split($rg->val("SELECT project_id FROM strabogroups.projects WHERE id = $1", array($id)));
check('someone uploaded during the wait: the group gets its copy, with that work', $run === array($id => 'copied') && $k[0] === $P['owner']
	&& (int)$neodb->get_var("MATCH (p:Project)-[:HAS_DATASET]->(d) WHERE p.id = {$k[1]} AND p.userpkey = {$k[0]} AND d.name = 'Unsent until now' AND d.created_by = {$P['editor']} RETURN count(d)") === 1, array($run, $k));
$B = project($P['contributor'], $PREFIX . 'B2');
$keyB = RgField::key($P['contributor'], $B['p']);
RgProjects::add($rg, $P['contributor'], $gid, 'field', $keyB);

section('a member leaves: seven days for their projects');
$x = $act('contributor', 'leave', array());
$leave = $rg->rows("SELECT leave_copy, leave_reason, round(extract(epoch FROM leave_at - now()) / 86400) AS days FROM strabogroups.projects WHERE project_id IN ($1, $2)", array($keyA, $keyB));
check('both stay for 7 days, then the group gets its copies', $x['ok'] === true && $leave === array_fill(0, 2, array('leave_copy' => 't', 'leave_reason' => 'left', 'days' => '7'))
	&& strpos($x['text'], 'stay shared with the group until') !== false, array($x, $leave));
check('the members can still upload', $perm('editor', $A['p']) === 'edit' && strpos($list($P['contributor'], $A['p']), 'viewer=readonly*') !== false);
$r = web('/research_group?g=' . $gid, 'editor');
check('the page says until when', clean($r) && strpos($r[1], 'Leaves the group on ') !== false && strpos($r[1], 'Keep in the Group') === false);
check('nobody can keep the project of someone who left', $refused(function () use ($rg, $P, $gid, $gpid, $keyA) { RgFieldLeaving::cancel($rg, $P['owner'], $gid, $gpid($keyA)); }) === 'forbidden');
$idA = $gpid($keyA); $idB = $gpid($keyB);
$holds = function () use ($neodb, $P) {
	$h = 0;
	foreach (array('Project', 'Dataset', 'Spot', 'Image', 'Sample') as $label) $h += (int)$neodb->get_var("MATCH (n:$label) WHERE n.userpkey = {$P['owner']} RETURN count(n)");
	return $h;
};
// Opening the group's page starts the real worker for a project that is due
$due($idB); web('/research_group?g=' . $gid, 'editor');
for ($w = 0; $w < 60 && $rg->val("SELECT 1 FROM strabogroups.projects WHERE id = $1 AND leave_at IS NOT NULL", array($idB)) !== null; $w++) usleep(500000);
check('the worker the page started made the copy of the other one', RgField::split($rg->val("SELECT project_id FROM strabogroups.projects WHERE id = $1", array($idB)))[0] === $P['owner']);
sleep(1);

/** Fails, or is changed under its hands, in the middle of a copy. */
class RgTestCopy extends FieldCopy {
	public $do = null;
	protected function afterDataset($datasetId) { if ($this->do) call_user_func($this->do); }
}
$fc = new RgTestCopy($db, $neodb);
$fc->do = function () { throw new Exception('made to fail'); };
$db->query("UPDATE strabogroups.projects SET leave_at = now() - interval '1 minute' WHERE id = $idA");
$filesBefore = count(scandir("$ROOT/dbimages")); $h0 = $holds();
$run = RgFieldLeaving::run($db, $neodb, $fc, array($idA));
check('a copy that fails changes nothing and is tried again', $run === array($idA => 'failed') && $gpid($keyA) === $idA && $holds() === $h0 && count(scandir("$ROOT/dbimages")) === $filesBefore
	&& $perm('editor', $A['p']) === 'edit' && $rg->val("SELECT leave_at > now() AND leave_error IS NOT NULL FROM strabogroups.projects WHERE id = $1", array($idA)) === 't', array($run, $holds(), $h0));
check('the page says so', strpos(web('/research_group?g=' . $gid, 'owner')[1], 'could not be made yet') !== false);
// an upload during the copy, once
$db->query("UPDATE strabogroups.projects SET leave_at = now() - interval '1 minute' WHERE id = $idA");
$times = 0;
$fc->do = function () use (&$times, $neodb, $D) { if (++$times === 1) $neodb->query("MATCH (d:Dataset) WHERE d.id = {$D['d']} SET d.modified_timestamp = 1999999999999, d.name = 'Late upload' RETURN d"); };
$run = RgFieldLeaving::run($db, $neodb, $fc, array($idA));
$newKey = $rg->val("SELECT project_id FROM strabogroups.projects WHERE id = $1", array($idA));
list($cOwner, $cPid) = RgField::split($newKey);
check('the copy takes the project\'s place, owned by the group\'s owner', $run === array($idA => 'copied') && $cOwner === $P['owner'] && $cPid !== $A['p'], array($run, $newKey));
$ds = array();
foreach ($neodb->get_results("MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset) WHERE p.id = $cPid AND p.userpkey = $cOwner RETURN d.name AS n, d.created_by AS c, d.userpkey AS u ORDER BY d.name") as $r) $ds[] = array($r->get('n'), (int)$r->get('c'), (int)$r->get('u'));
check('it holds the upload made meanwhile; each dataset stays with its maker', $ds === array(array('Dataset one', $P['owner'], $P['owner']), array('Late upload', $P['editor'], $P['owner'])) && $times === 4, array($ds, $times));
check('there is one copy only', (int)$neodb->get_var("MATCH (p:Project) WHERE p.userpkey = $cOwner AND p.desc_project_name = '{$PREFIX}A' RETURN count(p)") === 1);
$img = $neodb->get_results("MATCH (p:Project)-[:HAS_DATASET]->()-[:HAS_SPOT]->(s:Spot)-[:HAS_IMAGE]->(i:Image) WHERE p.id = $cPid AND p.userpkey = $cOwner RETURN s.name AS s, i.filename AS f, i.id AS id");
$orig = $neodb->get_var("MATCH (i:Image) WHERE i.id = {$A['i']} RETURN i.filename");
check('with the spot and its own photo file', count($img) === 1 && $img[0]->get('f') !== $orig && file_get_contents("$ROOT/dbimages/" . $img[0]->get('f')) === file_get_contents("$ROOT/dbimages/$orig"));
$smp = $rg->rows("SELECT id, name, userpkey FROM strabosamples.samples WHERE userpkey IN ($ALL)");
check('the sample is there, owned by the group\'s owner', count(array_filter($smp, function ($x) use ($P) { return (int)$x['userpkey'] === $P['owner']; })) === 5, $smp);
check('the members are on the copy\'s list and off the original\'s', $list($cOwner, $cPid) === 'manager=readonly* editor=edit* viewer=readonly*' && $list($P['contributor'], $A['p']) === '', array($list($cOwner, $cPid), $list($P['contributor'], $A['p'])));
check('the original is still its owner\'s, unchanged', (int)$neodb->get_var("MATCH (p:Project)-[:HAS_DATASET]->(d)-[:HAS_SPOT]->(s) WHERE p.id = {$A['p']} AND p.userpkey = {$P['contributor']} RETURN count(s)") === 1 && $perm('contributor', $A['p']) !== 'none' && $perm('editor', $A['p']) === 'none');
$r = web('/research_group?g=' . $gid, 'editor');
check('the group page calls it a copy and says whose', clean($r) && strpos($r[1], 'Group Copy') !== false && strpos($r[1], "Contributor Rgf's project") !== false);
$r = api('POST', '/dataset', 'editor', array('id' => (int)$neodb->get_var("MATCH (p:Project)-[:HAS_DATASET]->(d) WHERE p.id = $cPid AND d.created_by = {$P['editor']} RETURN d.id"), 'name' => 'Edited in the copy', 'date' => '2026-12-29', 'modified_timestamp' => 2000000001000));
check('the member goes on with their dataset in the copy', (int)$neodb->get_var("MATCH (p:Project)-[:HAS_DATASET]->(d) WHERE p.id = $cPid AND d.name = 'Edited in the copy' RETURN count(d)") === 1, $r['raw']);

section('changing one\'s mind, no copy, a deleted group');
$fc->do = null;
$C = project($P['editor'], $PREFIX . 'C');
$keyC = RgField::key($P['editor'], $C['p']);
RgProjects::add($rg, $P['editor'], $gid, 'field', $keyC);
$C2 = array('p' => $C['p'], 'd' => ++$n);
strabo($P['editor'])->insertDataset(json_encode(array('id' => $C2['d'], 'name' => 'By owner')), null, $P['owner']);
strabo($P['editor'])->addDatasetToProject($C['p'], $C2['d'], 'HAS_DATASET', null, $P['owner']);
$x = $act('editor', 'remove_project', array('gpid' => $gpid($keyC)));
check('taken out after others worked in it: in 7 days', $x['ok'] === true && strpos($x['text'], 'leaves the group on') !== false, $x);
check('asking twice is refused', $act('editor', 'remove_project', array('gpid' => $gpid($keyC)))['ok'] === false);
$r = web('/research_group?g=' . $gid, 'editor');
check('its owner sees Keep in the Group', clean($r) && strpos($r[1], 'Keep in the Group') !== false);
check('and uses it', $act('editor', 'keep_project', array('gpid' => $gpid($keyC)))['ok'] === true && !RgFieldLeaving::isLeaving($rg, $gpid($keyC)));
$x = $act('owner', 'remove_project', array('gpid' => $gpid($keyC), 'keep' => '0'));
$idC = $gpid($keyC);
$db->query("UPDATE strabogroups.projects SET leave_at = now() WHERE id = $idC");
$run = RgFieldLeaving::run($db, $neodb, $fc, array($idC));
check('the group\'s owner lets it go without a copy', $run === array($idC => 'left') && $gpid($keyC) === 0 && $list($P['editor'], $C['p']) === '', array($x, $run));
RgProjects::add($rg, $P['editor'], $gid, 'field', $keyC);
RgGroups::delete($rg, $P['owner'], $gid);
check('a deleted group: nobody is left on any list', $list($P['editor'], $C['p']) === '' && $list($cOwner, $cPid) === '' && $agree() === array(), $agree());
check('and the project can go into another group', in_array($keyC, array_column(RgProjects::addable($rg, $P['editor'], 'field'), 'project_id'), true));

echo "\n" . ($failures === 0 ? 'ALL PASS' : "$failures FAILED") . "\n";
exit($failures === 0 ? 0 : 1);
