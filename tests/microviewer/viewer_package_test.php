<?php
require_once(__DIR__ . '/../lib/safe_rm.php');
/**
 * File: tests/microviewer/viewer_package_test.php
 * Description: GET /microdb/viewerProject/{id}[?owner=][&info=1] (2026-12-12):
 *              the files the StraboMicro web viewer reads, zipped, for
 *              showing a project offline in the Field app.
 *              Checks what the zip holds for a StraboMicro2 project (tiles)
 *              and a version 1 project (uiImages out of project.zip), that
 *              the originals and the PDF are left out, the info answer, who
 *              may fetch it, and that no temporary folder stays behind.
 *
 *              Fixtures: users 94841-94842, Micro projects keyed "mvp-*".
 *              Removed at the end.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/microviewer/viewer_package_test.php
 *
 * @package    StraboSpot Tests
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';

$OWNER = 94841; $OTHER = 94842;
$PW = 'mvp-' . bin2hex(random_bytes(6));
$ROOT = '/srv/app/www';
$dirs = array();
$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }
function email($pkey) { return "mvp-$pkey@test.strabospot.org"; }
function cleanup() {
	global $db, $OWNER, $OTHER, $ROOT, $dirs;
	$rows = $db->get_results("SELECT id FROM micro_projectmetadata WHERE strabo_id LIKE 'mvp-%'");
	foreach (is_array($rows) ? $rows : array() as $r) $dirs[(int)$r->id] = true;
	foreach (array_keys($dirs) as $pk) {
		if ($pk > 0 && is_dir("$ROOT/straboMicroFiles/$pk")) safe_rm("$ROOT/straboMicroFiles/$pk");
	}
	$db->query("DELETE FROM micro_permalinks WHERE strabo_id LIKE 'mvp-%'");
	$db->query("DELETE FROM micro_projectmetadata WHERE strabo_id LIKE 'mvp-%'");
	$db->query("DELETE FROM users WHERE pkey IN ($OWNER, $OTHER)");
}
function put($path, $bytes) {
	@mkdir(dirname($path), 0777, true);
	file_put_contents($path, $bytes);
}
/** A project row and its folder; $files: relative path => bytes */
function mkProject($sid, $name, $public, $files) {
	global $db, $OWNER, $ROOT, $dirs;
	$db->prepare_query("INSERT INTO micro_projectmetadata (strabo_id, userpkey, name, ispublic, modifiedtimestamp) VALUES ($1, $2, $3, $4, '1765500000000')", array($sid, $OWNER, $name, $public ? 't' : 'f'));
	$pk = (int)$db->get_var_prepared("SELECT id FROM micro_projectmetadata WHERE strabo_id = $1 AND userpkey = $2", array($sid, $OWNER));
	$dirs[$pk] = true;
	$dir = "$ROOT/straboMicroFiles/$pk";
	@mkdir($dir, 0777, true);
	foreach ($files as $rel => $bytes) put("$dir/$rel", $bytes);
	exec('chmod -R a+rX ' . escapeshellarg($dir));
	return $pk;
}
/** GET as $pkey (Basic login); returns status, body, content type */
function get($path, $pkey) {
	global $PW;
	$bodyFile = tempnam(sys_get_temp_dir(), 'mvp_body_');
	$auth = $pkey === null ? '' : '-u ' . escapeshellarg(email($pkey) . ':' . $PW) . ' ';
	$out = shell_exec("curl -s $auth-o " . escapeshellarg($bodyFile) . " -w '%{http_code} %{content_type}' " . escapeshellarg("http://localhost$path"));
	$parts = explode(' ', (string)$out, 2);
	$body = file_get_contents($bodyFile);
	@unlink($bodyFile);
	return array('status' => (int)$parts[0], 'type' => isset($parts[1]) ? $parts[1] : '', 'body' => $body);
}
/** The entries of a zip given as bytes: name => bytes */
function zipEntries($bytes) {
	$tmp = tempnam(sys_get_temp_dir(), 'mvp_zip_') . '.zip';
	file_put_contents($tmp, $bytes);
	$out = array();
	$za = new ZipArchive();
	if ($za->open($tmp) === true) {
		for ($i = 0; $i < $za->numFiles; $i++) {
			$name = $za->getNameIndex($i);
			if (substr($name, -1) === '/') continue;
			$out[$name] = $za->getFromIndex($i);
		}
		$za->close();
	}
	@unlink($tmp);
	return $out;
}
function tempCount() { global $ROOT; return count(glob("$ROOT/ziptemp/*")); }

cleanup();
foreach (array($OWNER => 'Owner', $OTHER => 'Other') as $pk => $last) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Viewer', $2, $3, crypt($4, gen_salt('bf')), 'x', TRUE, FALSE)",
		array($pk, $last, email($pk), $PW));
}

$json = function ($sid) { return json_encode(array('id' => $sid, 'name' => "Project $sid", 'datasets' => array())); };

// A StraboMicro2 project: tiles, an affine pyramid, thumbnails; and what must stay out
$tiles = mkProject('mvp-tiles', 'Viewer tiles', false, array(
	'project.json' => $json('mvp-tiles'),
	'tiles/m1/metadata.json' => '{"width":512,"height":512}',
	'tiles/m1/thumbnail.jpg' => 'THUMB',
	'tiles/m1/medium.jpg' => 'MEDIUM',
	'tiles/m1/tiles/tile_0_0.webp' => 'TILE00',
	'tiles/m1/tiles/tile_1_0.webp' => 'TILE10',
	'tilesAffine/m2/metadata.json' => '{"width":256,"height":256}',
	'tilesAffine/m2/tiles/tile_0_0.webp' => 'AFFINE00',
	'compositeThumbnails/m1' => 'COMPOSITE',
	'images/m1' => str_repeat('ORIGINAL', 4000),
	'project.pdf' => "%PDF-1.4\n" . str_repeat('PDF', 4000),
	'associatedFiles/notes.txt' => 'ASSOCIATED',
	'point-counts/m1.json' => '{}',
));
$public = mkProject('mvp-public', 'Viewer public', true, array(
	'project.json' => $json('mvp-public'),
	'tiles/m1/metadata.json' => '{"width":256,"height":256}',
	'tiles/m1/tiles/tile_0_0.webp' => 'PUBLICTILE',
));
// A version 1 project: the display copies are only inside project.zip
$single = mkProject('mvp-single', 'Viewer single', false, array(
	'project.json' => $json('mvp-single'),
	'webImages/m1' => 'SMALLCOPY',
	'project.pdf' => "%PDF-1.4\n",
));
$sz = new ZipArchive();
$sz->open("$ROOT/straboMicroFiles/$single/project.zip", ZipArchive::CREATE);
$sz->addFromString('mvp-single/project.json', $json('mvp-single'));
$sz->addFromString('mvp-single/uiImages/m1', 'DISPLAYCOPY1');
$sz->addFromString('mvp-single/uiImages/m2', 'DISPLAYCOPY2');
$sz->addFromString('mvp-single/compositeThumbnails/m1', 'V1COMPOSITE');
$sz->addFromString('mvp-single/webImages/m1', 'SMALLCOPY');
$sz->addFromString('mvp-single/images/m1', 'V1ORIGINAL');
$sz->addFromString('mvp-single/project.pdf', '%PDF');
$sz->close();
exec('chmod -R a+rX ' . escapeshellarg("$ROOT/straboMicroFiles/$single"));
// Nothing the viewer reads
$bare = mkProject('mvp-bare', 'Viewer bare', false, array(
	'project.json' => $json('mvp-bare'),
	'images/m1' => 'ORIGINAL',
));

$before = tempCount();

section('StraboMicro2 project (tiles)');
$r = get('/microdb/viewerProject/mvp-tiles', $OWNER);
check('200 with a zip', $r['status'] === 200 && strpos($r['type'], 'application/zip') === 0, $r['status'] . ' ' . $r['type']);
$e = zipEntries($r['body']);
$names = array_keys($e); sort($names);
check('holds exactly what the viewer reads', $names === array(
	'mvp-tiles/compositeThumbnails/m1',
	'mvp-tiles/project.json',
	'mvp-tiles/tiles/m1/medium.jpg',
	'mvp-tiles/tiles/m1/metadata.json',
	'mvp-tiles/tiles/m1/thumbnail.jpg',
	'mvp-tiles/tiles/m1/tiles/tile_0_0.webp',
	'mvp-tiles/tiles/m1/tiles/tile_1_0.webp',
	'mvp-tiles/tilesAffine/m2/metadata.json',
	'mvp-tiles/tilesAffine/m2/tiles/tile_0_0.webp',
), $names);
check('a tile arrives unchanged', isset($e['mvp-tiles/tiles/m1/tiles/tile_1_0.webp']) && $e['mvp-tiles/tiles/m1/tiles/tile_1_0.webp'] === 'TILE10');
$pj = isset($e['mvp-tiles/project.json']) ? json_decode($e['mvp-tiles/project.json']) : null;
check('project.json is the project', $pj && $pj->id === 'mvp-tiles');
check('smaller than the folder (no originals, no PDF)', strlen($r['body']) < 8000, strlen($r['body']));

section('info=1');
$r = get('/microdb/viewerProject/mvp-tiles?info=1', $OWNER);
$i = json_decode($r['body']);
check('200 JSON', $r['status'] === 200 && $i !== null, $r['status'] . ' ' . substr($r['body'], 0, 200));
$expectBytes = strlen($json('mvp-tiles')) + strlen('{"width":512,"height":512}') + strlen('THUMB') + strlen('MEDIUM') + strlen('TILE00') + strlen('TILE10') + strlen('{"width":256,"height":256}') + strlen('AFFINE00') + strlen('COMPOSITE');
check('kind, files, bytes', $i && $i->kind === 'tiles' && $i->files === 9 && $i->bytes === $expectBytes, $r['body']);
check('names the project, its owner and its time', $i && $i->project_id === 'mvp-tiles' && $i->owner === $OWNER && $i->name === 'Viewer tiles' && $i->modifiedtimestamp === 1765500000000, $r['body']);

section('Version 1 project (display copies out of project.zip)');
$r = get('/microdb/viewerProject/mvp-single', $OWNER);
$e = zipEntries($r['body']);
$names = array_keys($e); sort($names);
check('200 with a zip', $r['status'] === 200 && strpos($r['type'], 'application/zip') === 0, $r['status'] . ' ' . $r['type']);
check('holds project.json, uiImages, compositeThumbnails only', $names === array(
	'mvp-single/compositeThumbnails/m1',
	'mvp-single/project.json',
	'mvp-single/uiImages/m1',
	'mvp-single/uiImages/m2',
), $names);
check('a display copy arrives unchanged', isset($e['mvp-single/uiImages/m2']) && $e['mvp-single/uiImages/m2'] === 'DISPLAYCOPY2');
$r = get('/microdb/viewerProject/mvp-single?info=1', $OWNER);
$i = json_decode($r['body']);
check('info: kind single, 4 files', $i && $i->kind === 'single' && $i->files === 4, $r['body']);

section('Nothing for the viewer');
$r = get('/microdb/viewerProject/mvp-bare', $OWNER);
check('404', $r['status'] === 404, $r['status']);
$r = get('/microdb/viewerProject/mvp-bare?info=1', $OWNER);
check('404 for info too', $r['status'] === 404, $r['status']);

section('Who may fetch it');
$r = get('/microdb/viewerProject/mvp-tiles', null);
check('no login: 401', $r['status'] === 401, $r['status']);
$r = get('/microdb/viewerProject/mvp-tiles', $OTHER);
check("another user, no owner given: 404 (it is not theirs)", $r['status'] === 404, $r['status']);
$r = get("/microdb/viewerProject/mvp-tiles?owner=$OWNER", $OTHER);
check("another user's private project: 404", $r['status'] === 404, $r['status']);
check('and nothing of it in the answer', strpos($r['body'], 'TILE') === false && strpos($r['body'], 'Viewer tiles') === false, substr($r['body'], 0, 200));
$r = get("/microdb/viewerProject/mvp-tiles?owner=$OWNER&info=1", $OTHER);
check("another user's private project, info: 404", $r['status'] === 404, $r['status']);
$r = get("/microdb/viewerProject/mvp-public?owner=$OWNER", $OTHER);
$e = zipEntries($r['body']);
check("another user's public project: 200 with its tile", $r['status'] === 200 && isset($e['mvp-public/tiles/m1/tiles/tile_0_0.webp']), $r['status']);
$r = get('/microdb/viewerProject/..%2F..%2Fetc', $OWNER);
check('an id that is not an id: 404', $r['status'] === 404, $r['status']);
$r = get('/microdb/viewerProject/mvp-tiles/extra', $OWNER);
check('an extra path part: 400', $r['status'] === 400, $r['status']);
$r = get('/microdb/viewerProject', $OWNER);
check('no id: 400', $r['status'] === 400, $r['status']);

section('Housekeeping');
check('no temporary folder left behind', tempCount() === $before, tempCount() . ' vs ' . $before);
check('the project folder is untouched (no links, originals still there)', is_file("$ROOT/straboMicroFiles/$tiles/images/m1") && is_file("$ROOT/straboMicroFiles/$tiles/tiles/m1/tiles/tile_0_0.webp") && !is_link("$ROOT/straboMicroFiles/$tiles/tiles"));

cleanup();
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
