<?php
/**
 * File: tests/security/session_password_test.php
 * Description: The web session does not keep the sign-in password (2026-12-31), and the legacy web app is
 *   handed exactly what it was: base64(email*****temporary token) in its address, good for its API calls.
 * Hermetic: one throwaway account, removed at the end. DEV ONLY.
 *   docker exec -w /srv/app/www strabo-php php tests/security/session_password_test.php
 */
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www'; chdir('/srv/app/www');
include "includes/config.inc.php"; include "db.php"; include "neodb.php"; error_reporting(E_ERROR);
$pass = 0; $fails = array();
function ok($c, $m, $d = '') { global $pass, $fails; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fails[] = $m; echo "  FAIL  $m  [" . substr((string)$d, 0, 200) . "]\n"; } }
const PW = 'Str4bo:pass+word 77'; const DIR = '/var/lib/php/sessions';
$sids = array();
function web($path, $sid = '', $post = null, $basic = null, $json = null) {
	global $sids; $c = curl_init('http://localhost' . $path); $h = array(); if ($sid !== '') $h[] = "Cookie: PHPSESSID=$sid"; if ($json !== null) $h[] = 'Content-Type: application/json';
	curl_setopt_array($c, array(CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $h));
	if ($post !== null) curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); if ($json !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($json));
	if ($basic) curl_setopt($c, CURLOPT_USERPWD, $basic);
	$r = (string)curl_exec($c); $n = curl_getinfo($c, CURLINFO_HEADER_SIZE); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
	$new = preg_match_all('/PHPSESSID=([A-Za-z0-9,-]+)/', substr($r, 0, $n), $m) ? end($m[1]) : $sid; if ($new !== '') $sids[$new] = 1;
	return array($code, substr($r, $n), $new);
}
function clean_session($name, $sid, $e, $u) {
	$s = $sid !== '' ? (string)@file_get_contents(DIR . "/sess_$sid") : '';
	ok(strpos($s, 'loggedin|s:3:"yes"') !== false && strpos($s, 'loggedin_username|s:' . strlen($e) . ":\"$e\"") !== false && preg_match('/userpkey\|(i:|s:\d+:")' . $u . '\b/', $s), "$name signs in");
	ok($s !== '' && strpos($s, 'credentials') === false && strpos($s, PW) === false && strpos($s, base64_encode(PW)) === false && strpos($s, base64_encode("$e*****" . PW)) === false, "$name: no password in the session");
}

$e = 'sesspw-' . bin2hex(random_bytes(4)) . '@test.strabospot.org'; $u = 0; $tmp = '';
try {
	$db->prepare_query("INSERT INTO users (firstname,lastname,password,hash,email,active,deleted) VALUES ('Sess','Test',crypt($1,gen_salt('md5')),$2,$3,true,false)", array(PW, md5($e), $e));
	$u = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email=$1", array($e)); if ($u <= 0) throw new Exception('no account');
	$P = 97796800000000 + mt_rand(0, 99999) * 1000; $D = $P + 1;
	$neodb->query("CREATE (:User {userpkey: $u, email: '$e'})-[:HAS_PROJECT]->(:Project {id: $P, userpkey: $u, desc_project_name: 'Session test', modified_timestamp: $P})-[:HAS_DATASET]->(:Dataset {id: $D, userpkey: $u, name: 'Default', modified_timestamp: $P})");

	echo "== the three ways in\n";
	list(, , $sid) = web('/login', '', array('email' => $e, 'password' => PW, 'submit_login' => 'Login')); clean_session('the sign-in page', $sid, $e, $u);
	list(, , $s2) = web('/auto_micro_login?email=' . rawurlencode($e) . '&password=' . rawurlencode(base64_encode(PW))); clean_session('the StraboMicro link', $s2, $e, $u);
	list(, $b) = web('/db/webLoginToken', '', null, "$e:" . PW, new stdClass()); $t = json_decode($b)->token ?? ''; ok($t !== '', 'the app gets a one-time link', $b);
	list(, , $s3) = web('/auto_login?token=' . $t . '&next=/my_samples'); clean_session('the one-time link', $s3, $e, $u);
	list(, , $s4) = web('/login', '', array('email' => $e, 'password' => 'wrong', 'submit_login' => 'Login')); ok(strpos((string)@file_get_contents(DIR . "/sess_$s4"), 'loggedin|s:3:"yes"') === false, 'a wrong password does not sign in');

	echo "== the legacy web app\n";
	list($c, $page) = web('/my_field_data', $sid);
	ok($c === 200 && strpos($page, 'let editurl = "https://app2.strabospot.org/index.html#/app/manage-project?credentials="+tokenCreds+"&projectid="+pid+"&r="+randnum;') !== false, 'My StraboField Data builds the same address', $c);
	list(, $b) = web('/update_token', $sid);
	foreach (array('update_token' => json_decode($b)->tokencreds ?? '') as $n => $cred) {
		$x = explode('*****', (string)base64_decode($cred)); $tok = $x[1] ?? '';
		ok(count($x) === 2 && $x[0] === $e && preg_match('/^[0-9a-f-]{36}$/', $tok), "$n: email and a temporary token");
		list(, $b) = web('/userAuthenticate', '', null, null, array('email' => $e, 'password' => $tok)); ok((json_decode($b)->valid ?? '') === 'true', "$n: the app's sign-in takes it", $b);
		list($c, $b) = web("/db/project/$P", '', null, "$e:$tok"); ok($c === 200 && strpos($b, (string)$P) !== false, "$n: the app reads the project", "$c $b");
	}

	echo "== the pages\n";
	foreach (array('/my_micro_data', '/my_experimental_data', '/apparatus_repository', '/institutes', "/image_basemaps?id=$D", "/image_basemap?id=$D", "/dataset_strat_sections?id=$D", "/pdataset_strat_sections?dataset_ids=$D", "/outprojectjson?id=$P") as $a) {
		list($c, $b) = web($a, $sid); ok($c === 200 && !preg_match('/<b>(Warning|Notice|Fatal error)|Undefined|Something went wrong on our side/', $b), $a, "$c " . substr(strip_tags($b), 0, 120)); }
	$bad = array(); foreach (explode("\n", (string)shell_exec("grep -rlE \"_SESSION\\[.credentials\" /srv/app/www --include='*.php' --exclude-dir=tests --exclude-dir=docs --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=.git 2>/dev/null")) as $x) if (trim($x) !== '') $bad[] = $x;
	ok(!$bad, 'no page keeps or reads it', implode(' ', $bad));

	echo "== taking it out of old files\n";
	$tmp = sys_get_temp_dir() . '/sesspw' . bin2hex(random_bytes(4)); mkdir($tmp);
	$cr = 'credentials|s:' . strlen($x = base64_encode("$e*****" . PW)) . ":\"$x\";"; $a = 'loggedin|s:3:"yes";userpkey|s:1:"5";'; $z = 'LAST_ACTIVITY|i:5;uri|s:13:"/credentials?";';
	file_put_contents("$tmp/sess_mid", $a . $cr . $z); file_put_contents("$tmp/sess_last", $a . $cr); file_put_contents("$tmp/sess_none", $a . $z); file_put_contents("$tmp/sess_arr", 'l|a:1:{i:0;i:1;}' . $cr . $z);
	$run = fn($c) => trim((string)shell_exec('php /srv/app/www/scripts/session/strip_passwords.php ' . $c . ' ' . escapeshellarg($tmp)));
	ok($run('check') === '4 session files, 3 hold a password' && strpos(file_get_contents("$tmp/sess_mid"), $cr) !== false, 'check only counts');
	$o = $run(''); ok($o === '4 session files, 3 held a password, 0 still do', 'it takes them out', $o);
	ok(file_get_contents("$tmp/sess_mid") === $a . $z && file_get_contents("$tmp/sess_last") === $a && file_get_contents("$tmp/sess_none") === $a . $z && file_get_contents("$tmp/sess_arr") === 'l|a:1:{i:0;i:1;}' . $z, 'and nothing else');
	list($c) = web('/scripts/session/strip_passwords.php'); ok($c >= 400, 'it does not run from the web', $c);
} catch (Throwable $x) { ok(false, 'STOPPED', $x->getMessage()); } finally {
	if ($tmp !== '' && strpos($tmp, sys_get_temp_dir() . '/sesspw') === 0) { foreach (array('mid', 'last', 'none', 'arr') as $n) @unlink("$tmp/sess_$n"); @rmdir($tmp); }
	foreach (array_keys($sids) as $s) if (preg_match('/^[A-Za-z0-9,-]{20,}$/', $s)) @unlink(DIR . "/sess_$s");
	if ($u > 0) { $neodb->query("MATCH (n) WHERE n.userpkey = $u DETACH DELETE n");
		foreach (array('vprojects WHERE userpkey', 'versions WHERE userpkey', 'web_login_tokens WHERE user_pkey', 'project WHERE user_pkey', 'users WHERE pkey') as $q) $db->prepare_query("DELETE FROM $q = $1", array($u)); }
	$db->prepare_query("DELETE FROM apptokens WHERE email=$1", array($e)); $db->prepare_query("DELETE FROM rawcache WHERE username=$1", array($e));
	ok((int)$db->get_var_prepared("SELECT count(*) FROM users WHERE email=$1", array($e)) === 0, 'the test account is gone');
}
echo "\n$pass passed, " . count($fails) . " failed\n"; exit($fails ? 1 : 0);
