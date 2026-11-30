<?php
/**
 * File: tests/strabosamples/e2e_exp_card.php
 * Description: The StraboExperimental card on the Sample Overview and the
 *              "used in a project that is not public" count (2026-11-29):
 *              - samples_exp_card() (samplesdb/lib/exp_card.php): facility,
 *                apparatus, test and dates, conditions folded per control,
 *                counts, files (name, kind, link only when it can be opened,
 *                picture flag);
 *              - /samples_exp_card.php and /samples_exp_image.php over real
 *                HTTP: a card and its pictures only for an experiment the
 *                viewer may open (public project, or own experiment); logged
 *                out the sample has to be public; a file of another
 *                experiment is refused;
 *              - the page tells a logged-out visitor how many links per
 *                system stay hidden, and nothing else about them.
 *
 *              Fixtures: users 94834-94835, samples "xcard-*", Experimental
 *              rows of those users, files experimental/expimages/<uuid> made
 *              here. Everything is removed at the end.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/strabosamples/e2e_exp_card.php
 *
 * @package    StraboSpot Tests
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'samplesdb/lib/sample_public.php';
require_once 'samplesdb/lib/exp_card.php';

$OWNER = 94834; $OTHER = 94835;
$U = array($OWNER, $OTHER);
$ROOT = '/srv/app/www';
$UU = array(   // fixture file ids (36 characters, as StraboExperimental stores them)
	'pic'   => 'e2ecard0-0000-4000-8000-000000000001',
	'data'  => 'e2ecard0-0000-4000-8000-000000000002',
	'gone'  => 'e2ecard0-0000-4000-8000-000000000003',
	'doc'   => 'e2ecard0-0000-4000-8000-000000000004',
	'priv'  => 'e2ecard0-0000-4000-8000-000000000005',
	'png'   => 'e2ecard0-0000-4000-8000-000000000006',
);
$sessionFiles = array();
$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 600) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }

function cleanup() {
	global $db, $U, $UU, $sessionFiles, $ROOT;
	$in = implode(',', array_map('intval', $U));
	foreach ($UU as $u) @unlink("$ROOT/experimental/expimages/$u");
	foreach (array('document', 'dataset', 'experiment_setup_protocol_parameter', 'experiment_setup_protocol', 'experiment_setup',
	               'apparatus', 'facility', 'sample', 'experiment', 'project') as $t) {
		$db->query("DELETE FROM straboexp.$t WHERE userpkey IN ($in)");
	}
	$db->query("DELETE FROM micro_projectmetadata WHERE strabo_id LIKE 'xcard-%'");
	$db->query("DELETE FROM strabosamples.samples WHERE userpkey IN ($in)");
	$db->query("DELETE FROM users WHERE pkey IN ($in)");
	foreach ($sessionFiles as $f) @unlink($f);
}
function ins($table, array $cols) {
	global $db;
	$names = array_keys($cols);
	$ph = array();
	foreach ($names as $i => $_) $ph[] = '$' . ($i + 1);
	$db->prepare_query("INSERT INTO straboexp.$table (" . implode(', ', $names) . ") VALUES (" . implode(', ', $ph) . ")", array_values($cols));
	$id = (int)$db->get_var("SELECT max(pkey) FROM straboexp.$table WHERE userpkey = " . (int)$cols['userpkey']);
	if ($id <= 0) throw new Exception("insert into $table failed");
	return $id;
}
function mkExperiment($key, $public) {
	global $OWNER;
	$p = ins('project', array('userpkey' => $OWNER, 'uuid' => "xcard-$key", 'name' => "Exp project $key", 'ispublic' => $public ? 't' : 'f'));
	$e = ins('experiment', array('project_pkey' => $p, 'userpkey' => $OWNER, 'uuid' => "xcard-$key-x", 'id' => "RUN-$key"));
	return $e;
}
function mkSample($id) {
	global $db, $OWNER;
	$db->prepare_query("INSERT INTO strabosamples.samples (id, userpkey, name, description, created_by, modified_by)
		VALUES ($1, $2, $3, 'Exp card fixture', $2, $2)", array($id, $OWNER, 'Name ' . $id));
}
function linkExp($id, $key, $experimentPkey) {
	global $db, $OWNER;
	$db->prepare_query("INSERT INTO strabosamples.sample_subsystem_links (sample_id, sample_userpkey, subsystem, reference_id, reference_userpkey, reference_metadata)
		VALUES ($1, $2, 'experimental', $3, $2, $4::jsonb)", array($id, $OWNER, (string)$experimentPkey,
		json_encode(array('project_uuid' => "xcard-$key", 'experiment_uuid' => "xcard-$key-x"))));
}
function picture($uuid, $w, $h, $png = false) {
	global $ROOT;
	$path = "$ROOT/experimental/expimages/$uuid";
	$im = imagecreatetruecolor($w, $h);
	imagefill($im, 0, 0, imagecolorallocate($im, 200, 120, 40));
	if ($png) imagepng($im, $path); else imagejpeg($im, $path, 90);
	chmod($path, 0644);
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
function http($url, $sid = null) {
	$ch = curl_init('http://localhost' . $url);
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false);
	if ($sid !== null) $o[CURLOPT_HTTPHEADER] = array('Cookie: PHPSESSID=' . $sid);
	curl_setopt_array($ch, $o);
	$body = curl_exec($ch);
	$r = array('status' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'type' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE), 'body' => $body, 'j' => json_decode($body, true));
	curl_close($ch);
	return $r;
}
function cards($id, $sid = null, $owner = null) {
	global $OWNER;
	return http('/samples_exp_card.php?owner=' . ($owner === null ? $OWNER : $owner) . '&id=' . rawurlencode($id), $sid);
}
function img($e, $uuid, $s, $sid = null) {
	$r = http('/samples_exp_image.php?e=' . rawurlencode($e) . '&f=' . rawurlencode($uuid) . '&s=' . $s, $sid);
	$r['size'] = ($r['status'] === 200 && $r['body'] !== '') ? @getimagesizefromstring($r['body']) : null;
	return $r;
}
function payload($id, $sid = null) {
	global $OWNER;
	$r = http('/samples/' . $OWNER . '/' . rawurlencode($id), $sid);
	$r['p'] = preg_match('#<script type="application/json" id="sd-data">(.*?)</script>#s', $r['body'], $m) ? json_decode($m[1], true) : null;
	return $r;
}

cleanup();
foreach (array($OWNER => 'Owner', $OTHER => 'Other') as $u => $n) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Card', $2, $3, 'x', 'x', TRUE, FALSE)",
		array($u, $n, "xcard$u@test.strabospot.org"));
}

try {

// ---- fixtures -------------------------------------------------------------
$E = mkExperiment('pub', true);
ins('facility', array('experiment_pkey' => $E, 'userpkey' => $OWNER, 'name' => 'Rock Lab', 'institute' => 'Test University', 'type' => 'University Lab'));
$A = ins('apparatus', array('experiment_pkey' => $E, 'userpkey' => $OWNER, 'name' => 'Big Press', 'type' => 'Other', 'other_type' => 'Custom rig'));
$S = ins('experiment_setup', array('experiment_pkey' => $E, 'userpkey' => $OWNER, 'title' => 'Loading to failure', 'start_date' => '2025-07-02', 'end_date' => '2025-07-04'));
$p1 = ins('experiment_setup_protocol', array('experiment_setup_pkey' => $S, 'userpkey' => $OWNER, 'objective' => 'Load'));
$p2 = ins('experiment_setup_protocol', array('experiment_setup_pkey' => $S, 'userpkey' => $OWNER, 'objective' => 'Heat'));
foreach (array(array($p1, 'Confining Pressure Pc', '10', 'MPa'), array($p2, 'Confining Pressure Pc', '40', 'MPa'), array($p2, 'confining pressure pc', '25.5', 'MPa'),
               array($p1, 'Temperature T', '80', 'degC'), array($p1, 'Saturation', 'Water', '%'), array($p2, 'Saturation', 'Brine', '%'),
               array($p2, 'Empty one', '', 'MPa')) as $x) {
	ins('experiment_setup_protocol_parameter', array('experiment_setup_protocol_pkey' => $x[0], 'userpkey' => $OWNER, 'control' => $x[1], 'value' => $x[2], 'unit' => $x[3]));
}
ins('dataset', array('experiment_pkey' => $E, 'userpkey' => $OWNER, 'id' => 'After the run', 'type' => 'Picture', 'rating' => 'Good', 'description' => 'Fracture showing',
	'uuid' => $UU['pic'], 'original_filename' => 'https://strabospot.org/i/' . $UU['pic'] . '/IMG%201.jpg', 'path' => 'https://strabospot.org/i/' . $UU['pic'] . '/IMG%201.jpg'));
ins('dataset', array('experiment_pkey' => $E, 'userpkey' => $OWNER, 'id' => 'Stress strain', 'type' => 'Data', 'uuid' => $UU['data'], 'original_filename' => 'run.xlsx'));
ins('dataset', array('experiment_pkey' => $E, 'userpkey' => $OWNER, 'id' => 'File that is gone', 'type' => 'Data', 'uuid' => $UU['gone'], 'original_filename' => 'gone.jpg'));
ins('dataset', array('experiment_pkey' => $E, 'userpkey' => $OWNER, 'id' => 'Typed link', 'type' => 'Data', 'path' => 'https://example.org/data.csv'));
ins('dataset', array('experiment_pkey' => $E, 'userpkey' => $OWNER, 'id' => 'Script link', 'type' => 'Data', 'path' => 'javascript:alert(1)'));
ins('document', array('apparatus_pkey' => $A, 'userpkey' => $OWNER, 'id' => 'Press photo', 'type' => 'Picture', 'uuid' => $UU['png'], 'original_filename' => 'press.PNG'));
ins('document', array('experiment_setup_pkey' => $S, 'userpkey' => $OWNER, 'id' => 'Protocol sheet', 'type' => 'Manual', 'uuid' => $UU['doc'], 'original_filename' => 'sheet.pdf'));
picture($UU['pic'], 1600, 800);
picture($UU['png'], 640, 480, true);
file_put_contents("$ROOT/experimental/expimages/" . $UU['data'], 'not a picture');
file_put_contents("$ROOT/experimental/expimages/" . $UU['doc'], '%PDF-1.4 fixture');

$EP = mkExperiment('priv', false);
ins('dataset', array('experiment_pkey' => $EP, 'userpkey' => $OWNER, 'id' => 'Private picture', 'type' => 'Picture', 'uuid' => $UU['priv'], 'original_filename' => 'secret.jpg'));
picture($UU['priv'], 400, 300);
$EE = mkExperiment('bare', true);   // an experiment with nothing filled in

mkSample('xcard-pub');   linkExp('xcard-pub', 'pub', $E);
mkSample('xcard-priv');  linkExp('xcard-priv', 'priv', $EP);
mkSample('xcard-both');  linkExp('xcard-both', 'pub', $E); linkExp('xcard-both', 'priv', $EP);
mkSample('xcard-bare');  linkExp('xcard-bare', 'bare', $EE);
// one public experiment, one private experiment, one private Micro project
$db->prepare_query("INSERT INTO micro_projectmetadata (strabo_id, userpkey, name, ispublic) VALUES ('xcard-m1', $1, 'Hidden micro name', 'f')", array($OWNER));
$db->prepare_query("INSERT INTO strabosamples.sample_subsystem_links (sample_id, sample_userpkey, subsystem, reference_id, reference_userpkey, reference_metadata)
	VALUES ('xcard-both', $1, 'micro', '1', $1, $2::jsonb)", array($OWNER, json_encode(array('project_strabo_id' => 'xcard-m1'))));

// ===========================================================================
section('samples_exp_card()');
$c = samples_exp_card($db, $E, $ROOT);
check('facility, apparatus (typed "other" kind), test and dates', $c['facility'] === 'Rock Lab, Test University' && $c['facility_type'] === 'University Lab'
	&& $c['apparatus'] === 'Big Press, Custom rig' && $c['test'] === 'Loading to failure' && $c['start_date'] === '2025-07-02' && $c['end_date'] === '2025-07-04', $c);
check('counts: steps, data files, documents', $c['counts'] === array('steps' => 2, 'data_files' => 5, 'documents' => 2), $c['counts']);
check('conditions fold per control (any case), numbers as a range, words listed, empty values skipped', $c['conditions'] === array(
	array('control' => 'Confining Pressure Pc', 'value' => '10 to 40 MPa'),
	array('control' => 'Temperature T', 'value' => '80 degC'),
	array('control' => 'Saturation', 'value' => 'Water, Brine')) && $c['condition_count'] === 3, $c['conditions']);
$f = array();
foreach ($c['files'] as $x) $f[$x['name']] = $x;
check('data files first, then documents', array_keys($f) === array('After the run', 'Stress strain', 'File that is gone', 'Typed link', 'Script link', 'Press photo', 'Protocol sheet'), array_keys($f));
check('a stored whole link gives the plain file name and a local link', $f['After the run']['filename'] === 'IMG 1.jpg'
	&& $f['After the run']['href'] === '/i/' . $UU['pic'] . '/IMG%201.jpg' && $f['After the run']['is_image'] === true, $f['After the run']);
check('details: kind, group, description, rating', $f['After the run']['kind'] === 'Picture' && $f['After the run']['group'] === 'Data'
	&& $f['After the run']['description'] === 'Fracture showing' && $f['After the run']['rating'] === 'Good');
check('a file that is not a picture: link, no picture flag', $f['Stress strain']['href'] === '/i/' . $UU['data'] . '/run.xlsx' && $f['Stress strain']['is_image'] === false);
check('a file that is gone from the server: no link, no picture', $f['File that is gone']['href'] === null && $f['File that is gone']['is_image'] === false);
check('a typed web link is kept; a script link is not', $f['Typed link']['href'] === 'https://example.org/data.csv' && $f['Script link']['href'] === null);
check('documents carry where they belong; upper-case extension is a picture', $f['Press photo']['group'] === 'Apparatus document' && $f['Press photo']['is_image'] === true
	&& $f['Protocol sheet']['group'] === 'Protocol document' && $f['Protocol sheet']['is_image'] === false);
$b = samples_exp_card($db, $EE, $ROOT);
check('an experiment with nothing filled in: nulls and zeros', $b['facility'] === null && $b['apparatus'] === null && $b['test'] === null && $b['start_date'] === null
	&& $b['counts'] === array('steps' => 0, 'data_files' => 0, 'documents' => 0) && $b['conditions'] === array() && $b['files'] === array(), $b);
check('file ownership', samples_exp_owns_file($db, $E, $UU['pic']) && samples_exp_owns_file($db, $E, $UU['png'])
	&& !samples_exp_owns_file($db, $E, $UU['priv']) && !samples_exp_owns_file($db, $EP, $UU['pic']) && !samples_exp_owns_file($db, $E, ''));

// ===========================================================================
section('card over HTTP');
$sidOwner = forgeSession($OWNER);
$sidOther = forgeSession($OTHER);
$kPub = $OWNER . '|' . $E; $kPriv = $OWNER . '|' . $EP;
$r = cards('xcard-pub');
check('logged out, public project -> the card', $r['status'] === 200 && isset($r['j']['cards'][$kPub]) && $r['j']['cards'][$kPub]['test'] === 'Loading to failure', $r['body']);
check('no server file paths in the answer', strpos($r['body'], 'expimages') === false && strpos($r['body'], '/srv/') === false);
$r = cards('xcard-priv');
check('logged out, private sample -> 404 not_found', $r['status'] === 404 && $r['j'] === array('ok' => false, 'error' => 'not_found'), $r['body']);
$r2 = cards('xcard-does-not-exist');
check('missing sample -> the identical answer', $r2['status'] === 404 && $r2['body'] === $r['body']);
$r = cards('xcard-both');
check('logged out, one public and one private experiment -> only the public card', $r['status'] === 200 && array_keys($r['j']['cards']) === array($kPub), $r['body']);
check('nothing of the private experiment leaks', strpos($r['body'], 'Private picture') === false && strpos($r['body'], $UU['priv']) === false);
$r = cards('xcard-both', $sidOther);
check('another signed-in user -> only the public card', $r['status'] === 200 && array_keys($r['j']['cards']) === array($kPub));
$r = cards('xcard-both', $sidOwner);
check('owner -> both cards', $r['status'] === 200 && isset($r['j']['cards'][$kPub]) && isset($r['j']['cards'][$kPriv])
	&& $r['j']['cards'][$kPriv]['files'][0]['name'] === 'Private picture', $r['body']);
check('no PHP warnings in the answers', !preg_match('/(Warning|Notice|Fatal error|Deprecated)/', $r['body']));
check('the same id under another owner -> 404', cards('xcard-pub', null, $OTHER)['status'] === 404);

// ===========================================================================
section('pictures over HTTP');
$r = img($E, $UU['pic'], 't');
check('public experiment, logged out: thumbnail scaled to 320', $r['status'] === 200 && strpos($r['type'], 'image/jpeg') === 0 && $r['size'] && $r['size'][0] === 320 && $r['size'][1] === 160, array($r['status'], $r['size']));
$r = img($E, $UU['pic'], 'f');
check('full: the picture as stored', $r['status'] === 200 && $r['size'] && $r['size'][0] === 1600);
$r = img($E, $UU['png'], 'f');
check('a PNG is sent as a PNG', $r['status'] === 200 && strpos($r['type'], 'image/png') === 0 && $r['size'] && $r['size'][0] === 640);
check('a PNG thumbnail', img($E, $UU['png'], 't')['status'] === 200);
check('a file that is not a picture -> 404', img($E, $UU['data'], 'f')['status'] === 404 && img($E, $UU['doc'], 't')['status'] === 404);
check('a file that is gone -> 404', img($E, $UU['gone'], 't')['status'] === 404);
check("another experiment's file through a public experiment -> 404", img($E, $UU['priv'], 'f')['status'] === 404);
check('private experiment, logged out -> 404', img($EP, $UU['priv'], 't')['status'] === 404);
check('private experiment, another user -> 404', img($EP, $UU['priv'], 't', $sidOther)['status'] === 404);
check('private experiment, its owner -> the picture', img($EP, $UU['priv'], 't', $sidOwner)['status'] === 200);
check('ids with path pieces or wrong shapes are refused', img($E, '../../includes/config.inc.php', 'f')['status'] === 404
	&& img($E, 'short', 'f')['status'] === 404 && img($E . ' OR 1=1', $UU['pic'], 't')['status'] === 404 && img('', $UU['pic'], 't')['status'] === 404);

// ===========================================================================
section('the page: what a logged-out visitor is told about hidden links');
$r = payload('xcard-both');
check('public links only, plus a count per system of what is hidden', $r['status'] === 200 && $r['p'] !== null && count($r['p']['links']) === 1
	&& $r['p']['private_links'] === array('experimental' => 1, 'micro' => 1), $r['p'] ? $r['p']['private_links'] : $r['status']);
check('no name or id of the hidden projects anywhere in the page', strpos($r['body'], 'Hidden micro name') === false && strpos($r['body'], 'xcard-m1') === false
	&& strpos($r['body'], 'Exp project priv') === false && strpos($r['body'], 'RUN-priv') === false && strpos($r['body'], 'xcard-priv') === false);
$r = payload('xcard-pub');
check('nothing hidden -> an empty count', $r['p'] !== null && $r['p']['private_links'] === array(), $r['p'] ? $r['p']['private_links'] : null);
$r = payload('xcard-both', $sidOwner);
check('signed in: every link, no hidden count', $r['p'] !== null && count($r['p']['links']) === 3 && $r['p']['private_links'] === array());
check('page has no PHP warnings', $r['status'] === 200 && !preg_match('/(Warning|Notice|Fatal error)<\/b>/', $r['body']));

} finally {
	cleanup();
}

echo "\n" . ($fail === 0 ? "ALL PASS" : "FAILURES") . ": $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
