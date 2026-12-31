<?php
require_once(__DIR__ . '/../lib/safe_rm.php');
/**
 * File: tests/microimage/micro_pdf_access_test.php
 * Description: Who may download a StraboMicro project's PDF (2026-11-29).
 *              Before: /download_micro_pdf?project_id=N sent any project's PDF
 *              to anyone, and the file was also served as
 *              straboMicroFiles/N/project.pdf (and through the
 *              microview/smzFiles link). Now both follow the rule of the
 *              pages that offer the download: the project is public, or the
 *              session user owns it. Everything else is a 404 with no body.
 *
 *              Fixtures: users 94836-94837, two Micro projects keyed
 *              "mpdf-*" with a small project.pdf each. Removed at the end.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/microimage/micro_pdf_access_test.php
 *
 * @package    StraboSpot Tests
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';

$OWNER = 94836; $OTHER = 94837;
$ROOT = '/srv/app/www';
$sessionFiles = array();
$dirs = array();
$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }
function cleanup() {
	global $db, $OWNER, $OTHER, $ROOT, $sessionFiles, $dirs;
	$rows = $db->get_results("SELECT id FROM micro_projectmetadata WHERE strabo_id LIKE 'mpdf-%'");
	foreach (is_array($rows) ? $rows : array() as $r) $dirs[(int)$r->id] = true;
	foreach (array_keys($dirs) as $pk) {
		if ($pk > 0 && is_dir("$ROOT/straboMicroFiles/$pk")) safe_rm("$ROOT/straboMicroFiles/$pk");
	}
	$db->query("DELETE FROM micro_permalinks WHERE strabo_id LIKE 'mpdf-%'");
	$db->query("DELETE FROM micro_projectmetadata WHERE strabo_id LIKE 'mpdf-%'");
	$db->query("DELETE FROM users WHERE pkey IN ($OWNER, $OTHER)");
	foreach ($sessionFiles as $f) @unlink($f);
}
function mkProject($sid, $name, $public, $withPdf = true) {
	global $db, $OWNER, $ROOT, $dirs;
	$db->prepare_query("INSERT INTO micro_projectmetadata (strabo_id, userpkey, name, ispublic) VALUES ($1, $2, $3, $4)", array($sid, $OWNER, $name, $public ? 't' : 'f'));
	$pk = (int)$db->get_var_prepared("SELECT id FROM micro_projectmetadata WHERE strabo_id = $1 AND userpkey = $2", array($sid, $OWNER));
	$dirs[$pk] = true;
	@mkdir("$ROOT/straboMicroFiles/$pk", 0777, true);
	if ($withPdf) file_put_contents("$ROOT/straboMicroFiles/$pk/project.pdf", "%PDF-1.4\n% fixture $sid\n");
	file_put_contents("$ROOT/straboMicroFiles/$pk/project.json", '{"id":"' . $sid . '"}');
	exec('chmod -R a+rX ' . escapeshellarg("$ROOT/straboMicroFiles/$pk"));
	return $pk;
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
function get($path, $sid = null) {
	$headers = array();
	$ch = curl_init('http://localhost' . $path);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
		CURLOPT_HTTPHEADER => $sid === null ? array() : array('Cookie: PHPSESSID=' . $sid),
		CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
			$p = strpos($line, ':');
			if ($p !== false) $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
			return strlen($line);
		}));
	$body = (string)curl_exec($ch);
	$out = array('code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $body, 'h' => $headers);
	curl_close($ch);
	return $out;
}
function gotPdf($r, $marker) { return $r['code'] === 200 && strncmp($r['body'], '%PDF-', 5) === 0 && strpos($r['body'], "fixture $marker") !== false; }
function refused($r) { return $r['code'] === 404 && $r['body'] === ''; }

cleanup();
foreach (array($OWNER => 'Owner', $OTHER => 'Other') as $u => $n) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Pdf', $2, $3, 'x', 'x', TRUE, FALSE)",
		array($u, $n, "mpdf$u@test.strabospot.org"));
}

try {

$PRIV = mkProject('mpdf-priv', 'Private Project!', false);
$PUB  = mkProject('mpdf-pub', 'Public Project', true);
$NOPDF = mkProject('mpdf-nopdf', 'No PDF', true, false);
$sidOwner = forgeSession($OWNER);
$sidOther = forgeSession($OTHER);
$paths = function ($pk) {
	return array(
		'the download script'          => "/download_micro_pdf?project_id=$pk",
		'the script with .php'         => "/download_micro_pdf.php?project_id=$pk",
		'the file itself'              => "/straboMicroFiles/$pk/project.pdf",
		'the file through microview'   => "/microview/smzFiles/$pk/project.pdf",
	);
};

section('private project');
foreach ($paths($PRIV) as $what => $url) {
	check("$what: logged out -> 404, empty", refused(get($url)), get($url)['code']);
	check("$what: another signed-in user -> 404, empty", refused(get($url, $sidOther)));
	check("$what: its owner -> the PDF", gotPdf(get($url, $sidOwner), 'mpdf-priv'));
}

section('public project');
foreach ($paths($PUB) as $what => $url) {
	check("$what: logged out -> the PDF", gotPdf(get($url), 'mpdf-pub'));
	check("$what: another signed-in user -> the PDF", gotPdf(get($url, $sidOther), 'mpdf-pub'));
}
$r = get("/download_micro_pdf?project_id=$PUB");
check('sent as a download named after the project', isset($r['h']['content-type']) && strpos($r['h']['content-type'], 'application/pdf') === 0
	&& isset($r['h']['content-disposition']) && strpos($r['h']['content-disposition'], 'public_project.pdf') !== false, $r['h']);

section('refusals look the same');
check('a project number that does not exist -> 404, empty', refused(get('/download_micro_pdf?project_id=999999937')) && refused(get('/straboMicroFiles/999999937/project.pdf')));
check('no project number, or one that is not a number -> 404, empty', refused(get('/download_micro_pdf')) && refused(get('/download_micro_pdf?project_id=abc'))
	&& refused(get('/download_micro_pdf?project_id=' . rawurlencode("$PUB OR 1=1"))) && refused(get('/download_micro_pdf?project_id=-' . $PUB)));
check('a public project without a PDF -> 404, empty (no warning text)', refused(get("/download_micro_pdf?project_id=$NOPDF")));
$r = get("/download_micro_pdf?project_id=$PRIV", $sidOther);
check('nothing of the private project in the refusal', strpos($r['body'], 'Private') === false && !isset($r['h']['content-disposition']));

// The StraboField app downloads a Micro project's PDF through the API
// (GET /microdb/projectPDF/{id} with its Basic login: a zip holding project.json and
// project.pdf, read from disk on the server). It never asks for the file path or for
// download_micro_pdf, so the rule above must not touch it.
section('the StraboField app download (/microdb/projectPDF)');
$appOwner = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1 AND active = TRUE AND deleted = FALSE", array('owner@test.strabospot.org'));
if (!$appOwner) {
	check('test account owner@test.strabospot.org exists (run setup_test_data.php)', false);
} else {
	$db->prepare_query("INSERT INTO micro_projectmetadata (strabo_id, userpkey, name, ispublic) VALUES ('mpdf-app', $1, 'App download', 'f')", array($appOwner));
	$APP = (int)$db->get_var_prepared("SELECT id FROM micro_projectmetadata WHERE strabo_id = 'mpdf-app' AND userpkey = $1", array($appOwner));
	$dirs[$APP] = true;
	@mkdir("$ROOT/straboMicroFiles/$APP", 0777, true);
	file_put_contents("$ROOT/straboMicroFiles/$APP/project.pdf", "%PDF-1.4\n% fixture mpdf-app\n");
	file_put_contents("$ROOT/straboMicroFiles/$APP/project.json", '{"id":"mpdf-app","name":"App download","datasets":[]}');
	exec('chmod -R a+rwX ' . escapeshellarg("$ROOT/straboMicroFiles/$APP"));
	$api = function ($cred) {
		$ch = curl_init('http://localhost/microdb/projectPDF/mpdf-app');
		curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_USERPWD => $cred));
		$body = (string)curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		return array('code' => $code, 'body' => $body);
	};
	$r = $api('owner@test.strabospot.org:testpass123');
	$pdf = null;
	if ($r['code'] === 200 && strncmp($r['body'], "PK", 2) === 0) {
		$tmp = tempnam(sys_get_temp_dir(), 'mpdf_') . '.zip';
		file_put_contents($tmp, $r['body']);
		$z = new ZipArchive();
		if ($z->open($tmp) === true) { $pdf = $z->getFromName('mpdf-app/project.pdf'); $z->close(); }
		@unlink($tmp);
	}
	check('owner, with the app\'s login: a zip comes back', $r['code'] === 200 && strncmp($r['body'], "PK", 2) === 0, $r['code'] . ' ' . substr($r['body'], 0, 80));
	check('the zip holds the project\'s PDF, byte for byte', $pdf === "%PDF-1.4\n% fixture mpdf-app\n", $pdf === false || $pdf === null ? 'no project.pdf in the zip' : $pdf);
	check('another account through the API -> 404 (as before)', $api('outsider@test.strabospot.org:testpass123')['code'] === 404);
	check('the same private PDF by its file path, logged out -> 404', refused(get("/straboMicroFiles/$APP/project.pdf")));
}

section('what is not changed here');
check("the project's other files are served as before (project.json)", get("/straboMicroFiles/$PUB/project.json")['code'] === 200);

} finally {
	cleanup();
}

echo "\n" . ($fail === 0 ? "ALL PASS" : "FAILURES") . ": $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
