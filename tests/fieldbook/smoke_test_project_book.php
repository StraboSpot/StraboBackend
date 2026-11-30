<?php
/**
 * File: tests/fieldbook/smoke_test_project_book.php
 * Description: Smoke suite of the project Field Book (My Field Data project menu,
 *              2026-11-30): fieldbook_build.php?projectid= makes one book of every
 *              dataset in a project. Access is the project GeoPackage download's
 *              (owner, active collaborator, public project; run as the owner);
 *              the datasets come from the server, never from the URL. Real web
 *              door over curl with forged PHP sessions; read-only on dev data
 *              (only build state files, removed at the end).
 *
 *              docker exec strabo-php php /srv/app/www/tests/fieldbook/smoke_test_project_book.php
 *              KEEP=/tmp/x.pdf keeps a copy of the built book for a look.
 */
chdir('/srv/app/www'); $_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
ini_set('display_errors', 1); error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);
require_once 'includes/fieldbook/FieldbookBuild.php';

$BASE = 'http://localhost'; $SESS = '/var/lib/php/sessions';
$pass = 0; $fail = 0; $sids = array(); $keys = array();
function check($name, $cond, $detail = '') { global $pass, $fail; if ($cond) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? '  [' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 400) . ']' : '') . "\n"; } }
function section($t) { echo "\n== $t\n"; }
function forge($pkey) {
	global $SESS, $sids;
	$sid = substr(bin2hex(random_bytes(16)), 0, 26);
	file_put_contents("$SESS/sess_$sid", 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';username|s:5:"probe";LAST_ACTIVITY|i:' . time() . ';');
	chmod("$SESS/sess_$sid", 0600); @chown("$SESS/sess_$sid", 'www-data'); @chgrp("$SESS/sess_$sid", 'www-data');
	$sids[] = $sid; return $sid;
}
function http($path, $sid, array $headers = array(), $timeout = 300) {
	global $BASE;
	$ch = curl_init($BASE . $path);
	$hdr = $headers; if ($sid !== null) $hdr[] = 'Cookie: PHPSESSID=' . $sid;
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr));
	$raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
	$h = substr((string)$raw, 0, $hs); $b = substr((string)$raw, $hs);
	$loc = preg_match('/^Location:\s*(.+)$/mi', $h, $m) ? trim($m[1]) : '';
	return array($code, $b, $loc, $h);
}
function hdr($headers, $name) { return preg_match('/^' . preg_quote($name, '/') . ':\s*(.+)$/mi', $headers, $m) ? trim($m[1]) : ''; }
function clean($body) { return stripos($body, 'Warning:') === false && stripos($body, 'Fatal error') === false && stripos($body, 'Notice:') === false; }
function keyOf($body) { return preg_match('/var fbKey = "([a-f0-9]{40})"/', $body, $m) ? $m[1] : ''; }
function modeOf($body) { return preg_match('/var fbMode = "(\w+)"/', $body, $m) ? $m[1] : ''; }
function cleanup() { global $sids, $SESS, $keys; foreach ($sids as $s) @unlink("$SESS/sess_$s"); $sids = array(); foreach ($keys as $k) FieldbookBuild::remove($k); $keys = array(); }


include_once 'includes/config.inc.php'; include 'db.php'; include 'neodb.php';
function projectDatasets($owner, $pid) {
	global $neodb; $out = array();
	foreach ($neodb->query("MATCH (p:Project {id: $pid})-[:HAS_DATASET]->(d:Dataset) WHERE p.userpkey = $owner AND d.userpkey = $owner OPTIONAL MATCH (d)-[:HAS_SPOT]->(s:Spot) RETURN d.id AS id, d.name AS name, count(s) AS n") as $r) $out[(string)$r->get('id')] = array('name' => (string)$r->get('name'), 'spots' => (int)$r->get('n'));
	ksort($out, SORT_NUMERIC); return $out;
}
function isPublic($owner, $pid) { global $db; return (bool)$db->get_var_prepared("SELECT 1 FROM project WHERE strabo_project_id = $1 AND user_pkey = $2 AND ispublic = TRUE LIMIT 1", array((string)$pid, (int)$owner)); }

echo "Project Field Book smoke suite\n";
$OWNER = 3; $STRANGER = 94698;
$P2 = '17738928375596';   // Fiddlers Green Shear Zone: 2 datasets (25 + 4 spots)
$P5 = '17888909305085';   // Memo Test: 5 datasets, one of them empty
$CP = '9999999902'; $COWNER = 13457; $CEDIT = 13458; $CREAD = 13459;   // collab fixture: edit + readonly collaborators
$CPOFF = '9999999903';    // same owner; 13458's collaboration there is disabled
$me = forge($OWNER); $other = forge($STRANGER); $edit = forge($CEDIT); $read = forge($CREAD);
$ds2 = projectDatasets($OWNER, $P2); $ds5 = projectDatasets($OWNER, $P5); $dsC = projectDatasets($COWNER, $CP);
$empty5 = array_filter($ds5, function ($d) { return $d['spots'] === 0; });

section('fixtures');
check('Fiddlers Green has 2 datasets, private', count($ds2) === 2 && !isPublic($OWNER, $P2), $ds2);
check('Memo Test has 5 datasets, at least one empty, private', count($ds5) === 5 && count($empty5) >= 1 && !isPublic($OWNER, $P5), $ds5);
check('collab project has datasets under its owner, private', count($dsC) >= 1 && !isPublic($COWNER, $CP), $dsC);

section('page: the owner');
list($code, $body, $loc) = http("/fieldbook_build?projectid=$P2", null);
check('anonymous visitor redirected to login', $code === 302 && strpos($loc, '/login.php') !== false, "$code $loc");
list($code, $body) = http("/fieldbook_build?projectid=$P2", $me);
$key = keyOf($body); $keys[] = $key;
check('200, progress card, mode run, no PHP noise', $code === 200 && strpos($body, 'id="fb-progress"') !== false && modeOf($body) === 'run' && $key !== '' && clean($body), $code);
check('book is named after the project with "2 datasets"', strpos($body, 'Fiddlers Green Shear Zone') !== false && strpos($body, '(2 datasets)') !== false);
$names = array_column($ds2, 'name'); $all = true; foreach ($names as $n) $all = $all && strpos($body, htmlspecialchars($n, ENT_QUOTES)) !== false;
check('the Datasets line names every dataset', $all && strpos($body, '<strong>Datasets</strong>') !== false, $names);
$st = FieldbookBuild::load($key);
check('state: queued for user 3, every dataset of the project, run as 3', $st && $st['state'] === 'queued' && (int)$st['userpkey'] === $OWNER && $st['params']['dsids'] === implode(',', array_keys($ds2)) && (int)$st['params']['userpkey'] === $OWNER, $st ? $st['params'] : null);
list($code, $bodyD) = http("/fieldbook_build?userpkey=3&dsids=" . implode(',', array_reverse(array_keys($ds2))), $me);
check('same key as the dataset door given the same datasets (one build, not two)', keyOf($bodyD) === $key, keyOf($bodyD));
check('no-JS fallback links the direct door with the datasets', preg_match('~<noscript>.*?/searchdownload\?type=fieldbook&amp;dsids=' . preg_quote(urlencode(implode(',', array_keys($ds2))), '~') . '&amp;userpkey=3~s', $body) === 1);
list($code, $bodyO) = http("/fieldbook_build?projectid=$P2&fb_page=a4", $me);
$keys[] = keyOf($bodyO);
check('options still apply (a4 pages, another key)', strpos($bodyO, 'a4 pages') !== false && keyOf($bodyO) !== '' && keyOf($bodyO) !== $key);
$one = (string)array_keys($ds2)[0];
list($code, $bodyB) = http("/fieldbook_build?userpkey=3&dsids=$one&projectid=$P5", $me);
$keys[] = keyOf($bodyB);
$stB = FieldbookBuild::load(keyOf($bodyB));
check('dsids given: the dataset door as before, projectid ignored', $stB && $stB['params']['dsids'] === $one, $stB ? $stB['params'] : null);

section('page: who may not');
$before = glob(FieldbookBuild::dir() . '/*.json');
list($code, $body) = http("/fieldbook_build?projectid=$P2", $other);
check('a stranger: the no-data card, no key, no project name', $code === 200 && strpos($body, 'id="fb-nodata"') !== false && keyOf($body) === '' && strpos($body, 'Fiddlers') === false && clean($body), $code);
list($code, $body) = http("/fieldbook_build?projectid=$P2&userpkey=3", $other);
check('a stranger naming the owner in the URL: still the no-data card', strpos($body, 'id="fb-nodata"') !== false && keyOf($body) === '');
list($code, $body) = http("/fieldbook_build?projectid=$CPOFF", $edit);
check('a disabled collaborator: the no-data card', strpos($body, 'id="fb-nodata"') !== false && keyOf($body) === '');
foreach (array('abc', '1%20OR%201=1', '', '-5', '99999999999999999999999', $P2 . ']%20RETURN%201//') as $bad) {
	list($code, $body) = http("/fieldbook_build?projectid=$bad", $me);
	check("projectid [$bad]: 200, the no-data card, no PHP noise", $code === 200 && strpos($body, 'id="fb-nodata"') !== false && strpos($body, 'This project has no datasets') !== false && clean($body), $code);
}
check('none of these wrote a build state', glob(FieldbookBuild::dir() . '/*.json') == $before);

section('page: collaborators');
list($code, $body) = http("/fieldbook_build?projectid=$CP", $edit);
$keyE = keyOf($body); $keys[] = $keyE; $stE = FieldbookBuild::load($keyE);
check('edit collaborator: the book, read as the owner, kept under the collaborator', $keyE !== '' && $stE && (int)$stE['userpkey'] === $CEDIT && (int)$stE['params']['userpkey'] === $COWNER && $stE['params']['dsids'] === implode(',', array_keys($dsC)), $stE ? $stE['params'] : $code);
list($code, $body) = http("/fieldbook_build?projectid=$CP", $read);
$keyR = keyOf($body); $keys[] = $keyR; $stR = FieldbookBuild::load($keyR);
check('read-only collaborator: the same book, under their own key', $keyR !== '' && $keyR !== $keyE && $stR && (int)$stR['params']['userpkey'] === $COWNER && $stR['params']['dsids'] === $stE['params']['dsids'], $stR ? $stR['params'] : $code);
list($code, $body) = http("/fieldbook_status?k=$keyE", $read);
check('one collaborator cannot read the other\'s build', json_decode($body, true) === array('found' => false), $body);
list($code, $body) = http("/fieldbook_run?k=$keyE", $edit, array(), 600);
$d = json_decode($body, true);
check('the collaborator\'s build runs to a PDF', $code === 200 && $d && $d['state'] === 'done' && $d['bytes'] > 10000, substr($body, 0, 300));
list($code, $pdf) = http("/fieldbook_fetch?k=$keyE", $edit);
check('and the collaborator fetches it', $code === 200 && substr($pdf, 0, 5) === '%PDF-');

section('run: a five-dataset project with an empty dataset');
list($code, $body) = http("/fieldbook_build?projectid=$P5", $me);
$key5 = keyOf($body); $keys[] = $key5;
check('page: Memo Test, 5 datasets', strpos($body, 'Memo Test') !== false && strpos($body, '(5 datasets)') !== false && $key5 !== '', $code);
$t0 = microtime(true);
list($code, $body) = http("/fieldbook_run?k=$key5", $me, array(), 900);
$d = json_decode($body, true); $secs = round(microtime(true) - $t0, 1);
check("build done ($secs s)", $code === 200 && $d && $d['state'] === 'done' && $d['bytes'] > 10000 && $d['fetch_url'] === "/fieldbook_fetch?k=$key5", substr($body, 0, 300));
$st = FieldbookBuild::load($key5);
check('all four stages ran, title is the project', $st && $st['stages_seen'] === array('gather', 'build', 'summary', 'write') && $st['title'] === 'Memo Test', $st ? array($st['stages_seen'], $st['title']) : null);
list($code, $pdf, $loc, $h) = http("/fieldbook_fetch?k=$key5", $me);
check('fetch: a whole PDF named after the project', $code === 200 && substr($pdf, 0, 5) === '%PDF-' && trim(substr($pdf, -6)) === '%%EOF' && strpos(hdr($h, 'Content-Disposition'), 'Memo_Test_fieldbook_') !== false, hdr($h, 'Content-Disposition'));
if (getenv('KEEP')) { file_put_contents(getenv('KEEP'), $pdf); echo "  kept " . getenv('KEEP') . "\n"; }
list($code, $body, $loc) = http("/fieldbook_build?projectid=$P5", $me);
check('a second click within two minutes goes straight to the book', $code === 302 && $loc === "/fieldbook_fetch?k=$key5", "$code $loc");
list($code, $body) = http("/fieldbook_fetch?k=$key5", $other);
check('a stranger cannot fetch it', $code === 404, $code);

section('menu');
$mfd = file_get_contents('my_field_data.php');
check('both project menus offer "Download Project Field Book" after the GeoPackage', substr_count($mfd, "<option value=\"gpkg\">Download Project as GeoPackage</option>\n\t\t\t\t\t\t\t\t\t\t\t\t\t<option value=\"fieldbook\">Download Project Field Book</option>") === 2);
check('the entry opens the progress page with the project only (no userpkey in the URL)', strpos($mfd, "case \"fieldbook\":\n\t\t\t\twindow.open('/fieldbook_build?projectid='+pid);") !== false);
list($code, $page) = http('/my_field_data', $me, array(), 120);
check('My Field Data renders with the entry for every project menu', $code === 200 && substr_count($page, 'Download Project Field Book') === substr_count($page, 'Download Project as GeoPackage') && substr_count($page, 'Download Project Field Book') > 5 && clean($page), $code . ' ' . substr_count($page, 'Download Project Field Book'));

cleanup();
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
