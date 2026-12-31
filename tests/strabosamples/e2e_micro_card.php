<?php
require_once(__DIR__ . '/../lib/safe_rm.php');
/**
 * File: tests/strabosamples/e2e_micro_card.php
 * Description: The StraboMicro card on the Sample Overview (2026-11-29):
 *              - samples_micro_card() (samplesdb/lib/micro_card.php):
 *                micrographs of the sample in one project (name, type, size,
 *                scale, the micrograph it sits inside, spot count, instrument,
 *                detectors, lab, whether a picture is on the server), counts,
 *                the PDF flag; another sample's micrographs stay out;
 *              - samples_micro_image_file(): which file is sent per folder
 *                layout (ready thumbnail, largest JPEG, PNG original);
 *              - /samples_micro_card.php and /samples_micro_image.php over
 *                real HTTP: a card and its pictures only for a project the
 *                viewer may open (public, or own); logged out the sample has
 *                to be public; private and missing answer the same 404; ids
 *                with path pieces are refused.
 *
 *              Fixtures: users 94832-94833, samples and Micro rows keyed
 *              "mcard-*", folders straboMicroFiles/<pkey> of the two fixture
 *              projects. Everything is removed at the end.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/strabosamples/e2e_micro_card.php
 *
 * @package    StraboSpot Tests
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'samplesdb/lib/sample_public.php';
require_once 'samplesdb/lib/micro_card.php';

$OWNER = 94832; $OTHER = 94833;
$U = array($OWNER, $OTHER);
$ROOT = '/srv/app/www';
$sessionFiles = array();
$madeDirs = array();
$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 500) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }

function cleanup() {
	global $db, $U, $sessionFiles, $madeDirs, $ROOT;
	$in = implode(',', array_map('intval', $U));
	$pids = "(SELECT id FROM micro_projectmetadata WHERE strabo_id LIKE 'mcard-%')";
	$mids = "(SELECT m.id FROM micro_micrographmetadata m JOIN micro_samplemetadata s ON s.id = m.sample_id
	           JOIN micro_datasetmetadata d ON d.id = s.dataset_id WHERE d.project_id IN $pids)";
	// Folders first, while the project rows still tell their numbers.
	$rows = $db->get_results("SELECT id FROM micro_projectmetadata WHERE strabo_id LIKE 'mcard-%'");
	foreach (is_array($rows) ? $rows : array() as $r) $madeDirs[(int)$r->id] = true;
	foreach (array_keys($madeDirs) as $pk) {
		if ($pk > 0 && is_dir("$ROOT/straboMicroFiles/$pk")) safe_rm("$ROOT/straboMicroFiles/$pk");
	}
	$db->query("DELETE FROM micro_instrumentdetector WHERE instrument_id IN (SELECT id FROM micro_instrument WHERE micrograph_id IN $mids)");
	$db->query("DELETE FROM micro_instrument WHERE micrograph_id IN $mids");
	$db->query("DELETE FROM micro_associatedfile WHERE micrograph_id IN $mids OR spot_id IN (SELECT id FROM micro_spotmetadata WHERE micrograph_id IN $mids)");
	$db->query("DELETE FROM micro_spotmetadata WHERE micrograph_id IN $mids");
	$db->query("DELETE FROM micro_micrographmetadata WHERE id IN $mids");
	$db->query("DELETE FROM micro_samplemetadata WHERE dataset_id IN (SELECT id FROM micro_datasetmetadata WHERE project_id IN $pids)");
	$db->query("DELETE FROM micro_datasetmetadata WHERE project_id IN $pids");
	$db->query("DELETE FROM micro_permalinks WHERE strabo_id LIKE 'mcard-%'");
	$db->query("DELETE FROM micro_projectmetadata WHERE strabo_id LIKE 'mcard-%'");
	$db->query("DELETE FROM strabosamples.samples WHERE userpkey IN ($in)");
	$db->query("DELETE FROM users WHERE pkey IN ($in)");
	foreach ($sessionFiles as $f) @unlink($f);
}
function ins($sql, $params) {
	global $db;
	if (!preg_match('/^INSERT INTO (\w+)/', $sql, $m)) throw new Exception('ins(): no table in ' . $sql);
	$db->prepare_query($sql, $params);
	$id = (int)$db->get_var("SELECT max(id) FROM " . $m[1]);   // the fixture is the only writer while it runs
	if ($id <= 0) throw new Exception('insert failed: ' . $sql);
	return $id;
}
function mkProject($sid, $public) {
	global $OWNER;
	$p = ins("INSERT INTO micro_projectmetadata (strabo_id, userpkey, name, ispublic) VALUES ($1, $2, $3, $4)", array($sid, $OWNER, 'Micro ' . $sid, $public ? 't' : 'f'));
	$d = ins("INSERT INTO micro_datasetmetadata (project_id, strabo_id, name) VALUES ($1, $2, 'Card dataset')", array($p, $sid . '-ds'));
	return array($p, $d);
}
function mkMicroSample($dataset, $sampleId) {
	return ins("INSERT INTO micro_samplemetadata (dataset_id, strabo_id, sampleid) VALUES ($1, $2, $2)", array($dataset, $sampleId));
}
function mkMicrograph($sample, $sid, $name, $parent = null, $type = 'Plane Polarized Light', $w = 2000, $h = 1000, $ppcm = 1000) {
	return ins("INSERT INTO micro_micrographmetadata (sample_id, strabo_id, parentid, name, imagetype, width, height, scalepixelspercentimeter)
	            VALUES ($1, $2, $3, $4, $5, $6, $7, $8)", array($sample, $sid, $parent, $name, $type, $w, $h, $ppcm));
}
function mkSample($id) {
	global $db, $OWNER;
	$db->prepare_query("INSERT INTO strabosamples.samples (id, userpkey, name, description, created_by, modified_by)
		VALUES ($1, $2, $3, 'Micro card fixture', $2, $2)", array($id, $OWNER, 'Name ' . $id));
}
function linkMicro($id, $projectPkey, $projectSid, $dataset) {
	global $db, $OWNER;
	$db->prepare_query("INSERT INTO strabosamples.sample_subsystem_links (sample_id, sample_userpkey, subsystem, reference_id, reference_userpkey, reference_metadata)
		VALUES ($1, $2, 'micro', $3, $2, $4::jsonb)", array($id, $OWNER, (string)$projectPkey,
		json_encode(array('project_strabo_id' => $projectSid, 'dataset_id' => $dataset, 'micrograph_count' => 0))));
}
function picture($path, $w, $h, $png = false) {
	@mkdir(dirname($path), 0777, true);
	$im = imagecreatetruecolor($w, $h);
	imagefill($im, 0, 0, imagecolorallocate($im, 40, 120, 200));
	if ($png) imagepng($im, $path); else imagejpeg($im, $path, 90);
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
	return http('/samples_micro_card.php?owner=' . ($owner === null ? $OWNER : $owner) . '&id=' . rawurlencode($id), $sid);
}
function img($p, $id, $s, $sid = null) {
	$r = http('/samples_micro_image.php?p=' . rawurlencode($p) . '&id=' . rawurlencode($id) . '&s=' . $s, $sid);
	$r['size'] = ($r['status'] === 200 && $r['body'] !== '') ? @getimagesizefromstring($r['body']) : null;
	return $r;
}

cleanup();
foreach (array($OWNER => 'Owner', $OTHER => 'Other') as $u => $n) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Card', $2, $3, 'x', 'x', TRUE, FALSE)",
		array($u, $n, "mcard$u@test.strabospot.org"));
}

try {

// ---- fixtures -------------------------------------------------------------
list($PUB, $PUBDS) = mkProject('mcard-pub', true);
list($PRIV, $PRIVDS) = mkProject('mcard-priv', false);
$madeDirs[$PUB] = true; $madeDirs[$PRIV] = true;

$s1 = mkMicroSample($PUBDS, 'mcard-s1');
$sOther = mkMicroSample($PUBDS, 'mcard-s2');
$mA = mkMicrograph($s1, '1001', 'Overview', null, 'Plane Polarized Light', 2000, 1000, 1000);
$mB = mkMicrograph($s1, '1002', 'Detail', '1001', 'Cross Polarized Light', 800, 600, 80000);
$mC = mkMicrograph($s1, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', null, '9999', null, 0, 0, 0);   // nameless, parent not in the sample, no size
$mD = mkMicrograph($s1, '1004', 'Png only');
mkMicrograph($sOther, '2001', 'Another sample');
$spA1 = ins("INSERT INTO micro_spotmetadata (micrograph_id, strabo_id, name) VALUES ($1, 'mcard-sp1', 'Spot 1')", array($mA));
ins("INSERT INTO micro_spotmetadata (micrograph_id, strabo_id, name) VALUES ($1, 'mcard-sp2', 'Spot 2')", array($mA));
ins("INSERT INTO micro_spotmetadata (micrograph_id, strabo_id, name) VALUES ($1, 'mcard-sp3', 'Spot 3')", array($mB));
ins("INSERT INTO micro_associatedfile (micrograph_id, filename) VALUES ($1, 'a.csv')", array($mA));
ins("INSERT INTO micro_associatedfile (spot_id, filename) VALUES ($1, 'b.csv')", array($spA1));
$iA = ins("INSERT INTO micro_instrument (micrograph_id, instrumenttype, instrumentbrand, instrumentmodel, university, laboratory)
           VALUES ($1, 'Optical Microscopy', 'Zeiss', 'Axio', 'KU', 'Structure Lab')", array($mA));
ins("INSERT INTO micro_instrument (micrograph_id, instrumenttype, instrumentbrand, instrumentmodel, university, laboratory)
     VALUES ($1, 'Optical Microscopy', 'Zeiss', 'Axio', 'KU', 'Structure Lab')", array($mB));
ins("INSERT INTO micro_instrumentdetector (instrument_id, detectortype, detectormake, detectormodel) VALUES ($1, 'EBSD', 'Oxford', 'Nordlys')", array($iA));
ins("INSERT INTO micro_instrumentdetector (instrument_id, detectortype, detectormake, detectormodel) VALUES ($1, 'Camera', '', '')", array($iA));

$dir = "$ROOT/straboMicroFiles/$PUB";
picture("$dir/webThumbnails/1001", 200, 100);            // 1001: a ready thumbnail, a web picture and a larger original
picture("$dir/webImages/1001", 750, 375);
picture("$dir/images/1001.jpg", 2000, 1000);
picture("$dir/images/1002.jpg", 1600, 1200);             // 1002: original only (thumbnail is scaled from it)
picture("$dir/images/1004", 900, 500, true);             // 1004: a PNG original only
file_put_contents("$dir/images/aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee.jpg", '');   // an empty placeholder file
file_put_contents("$dir/project.pdf", '%PDF-1.4 fixture');
exec('chmod -R a+rX ' . escapeshellarg($dir));

$sp = mkMicroSample($PRIVDS, 'mcard-s3');
mkMicrograph($sp, '3001', 'Private one');
picture("$ROOT/straboMicroFiles/$PRIV/images/3001.jpg", 400, 300);
exec('chmod -R a+rX ' . escapeshellarg("$ROOT/straboMicroFiles/$PRIV"));

mkSample('mcard-s1');   linkMicro('mcard-s1', $PUB, 'mcard-pub', $PUBDS);
mkSample('mcard-s3');   linkMicro('mcard-s3', $PRIV, 'mcard-priv', $PRIVDS);
mkSample('mcard-both'); linkMicro('mcard-both', $PUB, 'mcard-pub', $PUBDS); linkMicro('mcard-both', $PRIV, 'mcard-priv', $PRIVDS);
mkSample('mcard-stale'); linkMicro('mcard-stale', 999999991, 'mcard-pub', $PUBDS);   // row number from before a re-upload

// ===========================================================================
section('samples_micro_card()');
$c = samples_micro_card($db, $PUB, 'mcard-s1', $ROOT);
$byId = array();
foreach ($c['micrographs'] as $m) $byId[$m['id']] = $m;
check('the sample\'s four micrographs, not another sample\'s', $c['counts']['micrographs'] === 4 && array_map('strval', array_keys($byId)) === array('1001', '1002', 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', '1004'), array_keys($byId));
check('counts: spots over all micrographs, files on micrographs and on their spots', $c['counts'] === array('micrographs' => 4, 'spots' => 3, 'files' => 2), $c['counts']);
check('name, type, size, scale', $byId['1001']['name'] === 'Overview' && $byId['1001']['image_type'] === 'Plane Polarized Light'
	&& $byId['1001']['width'] === 2000 && $byId['1001']['height'] === 1000 && $byId['1001']['px_per_cm'] === 1000.0, $byId['1001']);
check('the micrograph it sits inside, by name', $byId['1002']['parent'] === array('id' => '1001', 'name' => 'Overview') && $byId['1001']['parent'] === null);
check('a parent outside the sample is left out; no name, zero size and zero scale are nulls', $byId['aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']['parent'] === null
	&& $byId['aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']['name'] === null && $byId['aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']['width'] === null
	&& $byId['aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']['px_per_cm'] === null, $byId['aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']);
check('spots per micrograph', $byId['1001']['spots'] === 2 && $byId['1002']['spots'] === 1 && $byId['1004']['spots'] === 0);
check('instrument, lab and detectors', $byId['1001']['instrument'] === 'Optical Microscopy, Zeiss Axio' && $byId['1001']['lab'] === 'KU, Structure Lab'
	&& $byId['1001']['detectors'] === array('EBSD (Oxford Nordlys)', 'Camera') && $byId['1004']['instrument'] === null, $byId['1001']);
check('the same instrument on two micrographs is listed once', $c['instruments'] === array(array('instrument' => 'Optical Microscopy, Zeiss Axio', 'lab' => 'KU, Structure Lab')), $c['instruments']);
check('picture on the server: yes for a file, no for an empty placeholder', $byId['1001']['has_image'] && $byId['1002']['has_image'] && $byId['1004']['has_image']
	&& !$byId['aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']['has_image']);
check('PDF flag follows the file', $c['has_pdf'] === true && samples_micro_card($db, $PRIV, 'mcard-s3', $ROOT)['has_pdf'] === false);
$none = samples_micro_card($db, $PUB, 'mcard-not-in-project', $ROOT);
check('a sample the project does not hold: zero counts, no micrographs', $none['counts'] === array('micrographs' => 0, 'spots' => 0, 'files' => 0) && $none['micrographs'] === array());

section('samples_micro_image_file()');
$f = samples_micro_image_file($ROOT, $PUB, '1001', 'thumb');
check('thumb: the ready thumbnail, sent as it is', $f && substr($f['path'], -18) === 'webThumbnails/1001' && $f['ready'] === true, $f);
$f = samples_micro_image_file($ROOT, $PUB, '1001', 'full');
check('full: the largest JPEG (the original, not the web copy)', $f && substr($f['path'], -15) === 'images/1001.jpg' && $f['ready'] === true, $f);
$f = samples_micro_image_file($ROOT, $PUB, '1002', 'thumb');
check('thumb without a ready one: the original, to be scaled', $f && substr($f['path'], -15) === 'images/1002.jpg' && $f['ready'] === false, $f);
$f = samples_micro_image_file($ROOT, $PUB, '1004', 'full');
check('a PNG original: found, to be converted', $f && $f['type'] === IMAGETYPE_PNG && $f['ready'] === false, $f);
check('empty file and missing file: nothing', samples_micro_image_file($ROOT, $PUB, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'full') === null
	&& samples_micro_image_file($ROOT, $PUB, '7777', 'thumb') === null);

// ===========================================================================
section('card over HTTP');
$sidOwner = forgeSession($OWNER);
$sidOther = forgeSession($OTHER);
$kPub = $OWNER . '|' . $PUB; $kPriv = $OWNER . '|' . $PRIV;
$r = cards('mcard-s1');
check('logged out, public project -> the card', $r['status'] === 200 && isset($r['j']['cards'][$kPub]) && $r['j']['cards'][$kPub]['counts']['micrographs'] === 4, $r['body']);
check('no file paths or internal row numbers of micrographs in the answer', strpos($r['body'], 'straboMicroFiles') === false && strpos($r['body'], '"path"') === false);
$r = cards('mcard-s3');
check('logged out, private sample -> 404 not_found', $r['status'] === 404 && $r['j'] === array('ok' => false, 'error' => 'not_found'), $r['body']);
$r2 = cards('mcard-does-not-exist');
check('missing sample -> the identical answer', $r2['status'] === 404 && $r2['body'] === $r['body']);
$r = cards('mcard-both');
check('logged out, one public and one private project -> only the public card', $r['status'] === 200 && array_keys($r['j']['cards']) === array($kPub), $r['body']);
check('nothing of the private project leaks', strpos($r['body'], 'Private one') === false && strpos($r['body'], '3001') === false);
$r = cards('mcard-both', $sidOther);
check('another signed-in user -> only the public card', $r['status'] === 200 && array_keys($r['j']['cards']) === array($kPub), $r['body']);
$r = cards('mcard-s3', $sidOther);
check('another signed-in user, private sample -> 404, as on the page', $r['status'] === 404 && $r['j'] === array('ok' => false, 'error' => 'not_found'), $r['body']);
$r = cards('mcard-both', $sidOwner);
check('owner -> both cards', $r['status'] === 200 && isset($r['j']['cards'][$kPub]) && isset($r['j']['cards'][$kPriv]), $r['body']);
$r = cards('mcard-s3', $sidOwner);
check('owner -> the private project\'s micrographs', $r['status'] === 200 && isset($r['j']['cards'][$kPriv]) && $r['j']['cards'][$kPriv]['micrographs'][0]['name'] === 'Private one', $r['body']);
$r = cards('mcard-stale', $sidOwner);
check('a link holding an old project row number still finds the project', $r['status'] === 200 && isset($r['j']['cards'][$OWNER . '|999999991'])
	&& $r['j']['cards'][$OWNER . '|999999991']['project_pkey'] === $PUB, $r['body']);
check('no PHP warnings in the answers', !preg_match('/(Warning|Notice|Fatal error|Deprecated)/', $r['body']));
$r = cards('mcard-s1', null, $OTHER);
check('the same id under another owner -> 404', $r['status'] === 404);

// ===========================================================================
section('pictures over HTTP');
$r = img($PUB, '1001', 't');
check('public project, logged out: ready thumbnail as stored', $r['status'] === 200 && strpos($r['type'], 'image/jpeg') === 0 && $r['size'] && $r['size'][0] === 200, array($r['status'], $r['type']));
$r = img($PUB, '1001', 'f');
check('full: the 2000 px original', $r['status'] === 200 && $r['size'] && $r['size'][0] === 2000 && $r['size'][1] === 1000);
$r = img($PUB, '1002', 't');
check('thumbnail scaled from the original (longest side 320)', $r['status'] === 200 && $r['size'] && $r['size'][0] === 320 && $r['size'][1] === 240, $r['size']);
$r = img($PUB, '1004', 'f');
check('PNG original comes back as a JPEG', $r['status'] === 200 && $r['size'] && $r['size'][2] === IMAGETYPE_JPEG && $r['size'][0] === 900, $r['size']);
$r = img($PUB, '1004', 't');
check('PNG original as a thumbnail', $r['status'] === 200 && $r['size'] && $r['size'][0] === 320);
check('empty placeholder file -> 404', img($PUB, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'f')['status'] === 404);
check('unknown micrograph -> 404', img($PUB, '7777', 't')['status'] === 404);
check('private project, logged out -> 404', img($PRIV, '3001', 't')['status'] === 404);
check('private project, another user -> 404', img($PRIV, '3001', 't', $sidOther)['status'] === 404);
$r = img($PRIV, '3001', 't', $sidOwner);
check('private project, its owner -> the picture', $r['status'] === 200 && $r['size'] && $r['size'][0] === 320);
check('an id with path pieces is refused', img($PUB, '../project.pdf', 'f')['status'] === 404 && img($PUB, '1001/../../' . $PRIV . '/images/3001', 'f')['status'] === 404);
check('a project number that is not a number is refused', img($PUB . ' OR 1=1', '1001', 't')['status'] === 404 && img('', '1001', 't')['status'] === 404);

// ===========================================================================
section('the page');
$page = http('/samples/' . $OWNER . '/mcard-both', $sidOwner);
check('page loads for the owner without PHP warnings', $page['status'] === 200 && !preg_match('/(Warning|Notice|Fatal error)<\/b>/', $page['body'])
	&& strpos($page['body'], 'samples_micro_card.php') !== false);

} finally {
	cleanup();
}

echo "\n" . ($fail === 0 ? "ALL PASS" : "FAILURES") . ": $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
