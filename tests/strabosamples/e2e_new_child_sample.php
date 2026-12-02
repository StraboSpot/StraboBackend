<?php
/**
 * File: tests/strabosamples/e2e_new_child_sample.php
 * Description: "+ New Child Sample" on the Sample Overview (/samples/{owner}/{id}), over real HTTP:
 *              who is offered the button (permissions.canAddChild: anyone signed in who may read the
 *              sample; not a stranger, not a signed-out visitor), the popup's markup, and the create
 *              call the popup makes (samples_create.php with the page's sample as parent): the child
 *              is made in the caller's own account, shows on the parent's page, and a stranger cannot
 *              hang a child under a sample they may not read.
 *
 *              Fixtures: users 94750-94752, samples "newchild-*". Everything is removed at the end.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/strabosamples/e2e_new_child_sample.php
 *
 * @package    StraboSpot Tests
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';

$OWNER = 94750; $OTHER = 94751; $COLLAB = 94752;
$U = array($OWNER, $OTHER, $COLLAB);
$sessionFiles = array();
$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 400) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }

function cleanup() {
	global $db, $U, $sessionFiles;
	$in = implode(',', array_map('intval', $U));
	foreach (array('sample_changelog', 'sample_collaborators', 'sample_subsystem_links') as $t) {
		if ($db->get_var("select to_regclass('strabosamples.$t')")) $db->query("DELETE FROM strabosamples.$t WHERE sample_userpkey IN ($in)");
	}
	$db->query("UPDATE strabosamples.samples SET parent_sample_id = NULL, parent_userpkey = NULL WHERE userpkey IN ($in) OR parent_userpkey IN ($in)");
	$db->query("DELETE FROM strabosamples.samples WHERE userpkey IN ($in)");
	$db->query("DELETE FROM users WHERE pkey IN ($in)");
	foreach ($sessionFiles as $f) @unlink($f);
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
function http($url, $sid = null, $json = null) {
	$ch = curl_init('http://localhost' . $url);
	$h = array();
	if ($sid !== null) $h[] = 'Cookie: PHPSESSID=' . $sid;
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false);
	if ($json !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = json_encode($json); $h[] = 'Content-Type: application/json'; }
	$o[CURLOPT_HTTPHEADER] = $h;
	curl_setopt_array($ch, $o);
	$body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
	return array($code, $body);
}
function page($owner, $id, $sid = null) {
	list($code, $body) = http('/samples/' . $owner . '/' . rawurlencode($id), $sid);
	$p = preg_match('#<script type="application/json" id="sd-data">(.*?)</script>#s', $body, $m) ? json_decode($m[1], true) : null;
	return array('status' => $code, 'body' => $body, 'p' => $p);
}

cleanup();
foreach (array($OWNER => 'Owner', $OTHER => 'Other', $COLLAB => 'Collab') as $u => $n) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Child', $2, $3, 'x', 'x', TRUE, FALSE)",
		array($u, $n, "newchild$u@test.strabospot.org"));
}

try {

$db->prepare_query("INSERT INTO strabosamples.samples (id, userpkey, name, description, latitude, longitude, created_by, modified_by)
	VALUES ('newchild-parent', $1, 'Parent rock', 'New child fixture', 38.95, -95.25, $1, $1)", array($OWNER));
$db->prepare_query("INSERT INTO strabosamples.sample_collaborators (sample_id, sample_userpkey, collaborator_pkey, permission_level, uuid, accepted, accepted_at, added_by)
	VALUES ('newchild-parent', $1, $2, 'readonly', 'newchild-collab-1', TRUE, now(), $1)", array($OWNER, $COLLAB));
$sOwner = forgeSession($OWNER); $sOther = forgeSession($OTHER); $sCollab = forgeSession($COLLAB);

section('who is offered the button');
$o = page($OWNER, 'newchild-parent', $sOwner);
check('owner: the page opens and says canAddChild', $o['status'] === 200 && ($o['p']['permissions']['canAddChild'] ?? null) === true, $o['p']['permissions'] ?? $o['status']);
$c = page($OWNER, 'newchild-parent', $sCollab);
check('a view-only collaborator: canAddChild (the child will be their own sample), canEdit stays false', ($c['p']['permissions']['canAddChild'] ?? null) === true && ($c['p']['permissions']['canEdit'] ?? null) === false, $c['p']['permissions'] ?? $c['status']);
$x = page($OWNER, 'newchild-parent', $sOther);
check('a signed-in stranger: not offered', empty($x['p']['permissions']['canAddChild']), $x['p']['permissions'] ?? $x['status']);
$a = page($OWNER, 'newchild-parent');
check('signed out: not offered (the sample is private: no page at all, or no flag)', $a['p'] === null || empty($a['p']['permissions']['canAddChild']), $a['status']);

section('the button and the popup');
$b = $o['body'];
check('the button sits with Edit Metadata, hidden until the script shows it', (bool)preg_match('~id="sd-edit-btn"[^>]*>Edit Metadata</a>\s*<a class="sd-action-btn" href="#" id="sd-newchild-btn" style="display:none"[^>]*>\+ New Child Sample</a>~', $b));
check('the popup holds the fields of Create Sample', !array_filter(array('nc-f-name', 'nc-f-igsn', 'nc-f-type', 'nc-f-type-other', 'nc-f-purpose', 'nc-f-purpose-other', 'nc-f-lat', 'nc-f-lng', 'nc-f-desc', 'nc-f-notes', 'nc-parent-label', 'nc-modal-submit'),
	function ($id) use ($b) { return substr_count($b, 'id="' . $id . '"') !== 1; }));
check('the popup starts hidden and has no parent search box (the parent is this sample)', strpos($b, '<div id="nc-modal-overlay" class="em-modal-overlay" hidden>') !== false && strpos($b, 'id="nc-f-parent"') === false);
check('the script sends this sample as the parent', strpos($b, 'parent_sample_id: sample.id, parent_userpkey: sample.userpkey') !== false);
check('no em dash in the new code', !preg_match('~nc[A-Z]\w*\([^\n]*\x{2014}~u', $b));

section('what the popup sends');
list($code, $body) = http('/samples_create.php', $sOwner, array('name' => 'Child A', 'display_sample_type' => 'rock', 'latitude' => 38.9, 'longitude' => -95.2,
	'parent_sample_id' => 'newchild-parent', 'parent_userpkey' => $OWNER));
$r = json_decode($body, true);
check('owner: the child is made (201) with the parent set', $code === 201 && !empty($r['ok']) && ($r['sample']['parent_sample_id'] ?? null) === 'newchild-parent' && (int)($r['sample']['parent_userpkey'] ?? 0) === $OWNER
	&& (int)$r['sample']['userpkey'] === $OWNER && $r['sample']['name'] === 'Child A', array($code, $body));
$childA = $r['sample']['id'] ?? '';
$o2 = page($OWNER, 'newchild-parent', $sOwner);
check('the parent\'s page lists the child after a reload', in_array($childA, array_column($o2['p']['family']['children'] ?? array(), 'id'), true), $o2['p']['family'] ?? null);
$k = page($OWNER, $childA, $sOwner);
check('the child\'s own page opens and names the parent', $k['status'] === 200 && ($k['p']['family']['parent']['id'] ?? null) === 'newchild-parent', $k['p']['family'] ?? $k['status']);

list($code, $body) = http('/samples_create.php', $sCollab, array('name' => 'Child of collaborator', 'parent_sample_id' => 'newchild-parent', 'parent_userpkey' => $OWNER));
$r = json_decode($body, true);
check('view-only collaborator: the child is made in THEIR account, under the owner\'s sample', $code === 201 && (int)($r['sample']['userpkey'] ?? 0) === $COLLAB && ($r['sample']['parent_sample_id'] ?? null) === 'newchild-parent'
	&& (int)$r['sample']['parent_userpkey'] === $OWNER, array($code, $body));

$before = (int)$db->get_var("select count(*) from strabosamples.samples where userpkey = $OTHER");
list($code, $body) = http('/samples_create.php', $sOther, array('name' => 'Sneaky child', 'parent_sample_id' => 'newchild-parent', 'parent_userpkey' => $OWNER));
check('a stranger cannot hang a child under it (404, nothing made)', $code === 404 && (json_decode($body, true)['error'] ?? '') === 'parent_not_accessible'
	&& (int)$db->get_var("select count(*) from strabosamples.samples where userpkey = $OTHER") === $before, array($code, $body));
list($code, $body) = http('/samples_create.php', null, array('name' => 'Anon child', 'parent_sample_id' => 'newchild-parent', 'parent_userpkey' => $OWNER));
check('signed out: 401', $code === 401, $code);
$row = $db->get_row("select name, description, latitude, parent_sample_id from strabosamples.samples where id = 'newchild-parent' and userpkey = $OWNER");
check('the parent sample itself is not changed', $row->name === 'Parent rock' && $row->description === 'New child fixture' && (float)$row->latitude === 38.95 && $row->parent_sample_id === null, $row);

} finally { cleanup(); }

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
