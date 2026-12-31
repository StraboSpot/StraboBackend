<?php
/**
 * File: audit_1231_test.php
 * Description: The four holes found in the audit of 2026-12-31 stay closed:
 *                A. a private StraboMicro project cannot be fetched by its number
 *                B. share codes and uploaded values cannot carry SQL
 *                C. a damaged upload leaves the stored project as it was
 *                D. a password reset link works once and runs out
 *              Real HTTP requests against this server; own accounts and
 *              projects, removed again.
 *
 *   docker exec strabo-php php /srv/app/www/tests/security/audit_1231_test.php
 */
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
chdir('/srv/app/www');
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'includes/StraboMail.php';
require_once 'includes/PasswordReset.php';
require_once 'microdb/lib/download_ticket.php';

$H = 'http://localhost'; $W = sys_get_temp_dir() . '/audit1231_' . getmypid(); mkdir($W);
$FILES = '/srv/app/www/straboMicroFiles';
$pass = 0; $fail = 0;
function check($n, $c, $d = '') { global $pass, $fail; if ($c) $pass++; else $fail++; echo ($c ? '  PASS  ' : '  FAIL  ') . $n . ($c || $d === '' ? '' : "  [" . substr((string)$d, 0, 300) . "]") . "\n"; }
function http($path, $o = array()) {
	global $H; $ch = curl_init($H . $path);
	curl_setopt_array($ch, $o + array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60));
	$b = curl_exec($ch); $r = array(curl_getinfo($ch, CURLINFO_HTTP_CODE), (string)$b, json_decode((string)$b)); curl_close($ch); return $r;
}
function user($name) {
	global $db; $e = "audit-$name-" . bin2hex(random_bytes(4)) . '@test.strabospot.org';
	$pk = (int)$db->get_var_prepared("WITH i AS (INSERT INTO users (firstname,lastname,password,hash,email,active,deleted) VALUES ('Audit',$1,crypt('Pw-$name-1',gen_salt('md5')),$2,$3,true,false) RETURNING pkey) SELECT pkey FROM i", array($name, bin2hex(random_bytes(10)), $e));
	if ($pk <= 0) { echo "no test account\n"; exit(1); }
	return array('pk' => $pk, 'email' => $e, 'pw' => "Pw-$name-1", 'basic' => array(CURLOPT_USERPWD => "$e:Pw-$name-1"));
}
function login($u) { global $W; $jar = "$W/jar{$u['pk']}"; http('/login.php', array(CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_POSTFIELDS => http_build_query(array('email' => $u['email'], 'password' => $u['pw'], 'submit_login' => 'Login')))); return array(CURLOPT_COOKIEFILE => $jar); }
function token($u) { $r = http('/jwtauth/login.php', array(CURLOPT_POSTFIELDS => json_encode(array('email' => $u['email'], 'password' => $u['pw'])), CURLOPT_HTTPHEADER => array('Content-Type: application/json'))); foreach (array('access_token', 'accessToken', 'token') as $k) if (isset($r[2]->$k)) return array(CURLOPT_HTTPHEADER => array('Authorization: Bearer ' . $r[2]->$k)); return array(); }
function project($sid, $over = array(), $mg = array()) {
	global $W; static $n = 0; $f = "$W/p" . (++$n) . '.zip';
	$j = $over + array('id' => $sid, 'name' => 'Audit fixture', 'datasets' => array(array('id' => "$sid" . '01', 'name' => 'D', 'samples' => array(array('id' => "$sid" . '02', 'label' => 'S1', 'sampleID' => 'S1',
		'micrographs' => array($mg + array('id' => "$sid" . '03', 'name' => 'M1', 'width' => 100, 'height' => 80)))))));
	$z = new ZipArchive(); $z->open($f, ZipArchive::CREATE); $z->addFromString("$sid/project.json", json_encode($j)); $z->addFromString("$sid/images/{$sid}03", str_repeat('not a picture ', 500)); $z->close();
	return $f;
}
function upload($api, $auth, $sid, $file, $name = 'p.zip') { return http("/$api/project", $auth + array(CURLOPT_POSTFIELDS => array('project_id' => $sid, 'overwrite' => 'yes', 'microProject' => new CURLFile($file, 'application/zip', $name)))); }
/** A whole .smz of this project (the website merges sample edits in, so its bytes may differ from the stored file). */
function whole($bytes, $sid) { global $W; file_put_contents("$W/got.zip", $bytes); $z = new ZipArchive(); if ($z->open("$W/got.zip", ZipArchive::CHECKCONS) !== true) return false; $j = json_decode((string)$z->getFromName("$sid/project.json")); $ok = is_object($j) && $j->id == $sid && strlen((string)$z->getFromName("$sid/images/{$sid}03")) === 7000; $z->close(); return $ok; }
function row($u, $sid) { global $db; return $db->get_row_prepared("SELECT id, sharekey, name, original_filename FROM micro_projectmetadata WHERE userpkey=$1 AND strabo_id=$2", array($u['pk'], $sid)); }
function files($id) { global $FILES; $o = array(); if (!$id || !is_dir("$FILES/$id")) return $o; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$FILES/$id", FilesystemIterator::SKIP_DOTS)) as $f) $o[$f->getPathname()] = md5_file($f->getPathname()); ksort($o); return $o; }
function workdirs() { global $FILES; return array_merge(glob("$FILES/_staging_*") ?: array(), glob("$FILES/_trash_*") ?: array()); }

$own = user('owner'); $str = user('stranger'); $sids = array();
$dirs0 = workdirs();
try {
	$apis = array('microdb' => array($own['basic'], $str['basic']), 'jwtmicrodb' => array(token($own), token($str)));
	check('fixture: both accounts have a token', count($apis['jwtmicrodb'][0]) && count($apis['jwtmicrodb'][1]));
	$ownWeb = login($own); $strWeb = login($str);

	foreach ($apis as $api => list($auth, $strAuth)) {
		echo "== $api\n";
		$sids[] = $sid = '9' . random_int(1000000000, 9999999999);
		$r = upload($api, $auth, $sid, project($sid)); $p = row($own, $sid);
		check('upload works', $r[0] === 201 && $p && $p->name === 'Audit fixture', $r[1]);
		$id = (int)$p->id;

		// A
		$zip = file_get_contents("$FILES/$id/project.zip");
		foreach (array("/download_micro_file.php?project_id=$id", "/download_micro_file?project_id=$id", "/straboMicroFiles/$id/project.zip", "/microview/smzFiles/$id/project.zip", "/straboMicroFiles/$id/project.json", "/microview/smzFiles/$id/project.json", "/straboMicroFiles/%30/../$id/project.json", "//straboMicroFiles//$id//project.zip", "//straboMicroFiles//$id//project.json") as $u) {
			$a = http($u, array(CURLOPT_PATH_AS_IS => true)); $b = http($u, $strWeb + array(CURLOPT_PATH_AS_IS => true));
			check("private: refused signed out and to a stranger: $u", $a[0] >= 400 && $b[0] >= 400, "$a[0] $b[0]");
		}
		check('private: the owner downloads it in the browser', whole(http("/download_micro_file?project_id=$id", $ownWeb)[1], $sid));
		check('private: the owner\'s viewer gets project.json', http("/microview/smzFiles/$id/project.json", $ownWeb)[2]->id == $sid);
		check('sharedURL by number refused to a stranger', http("/$api/sharedURL/$id", $strAuth)[0] === 404);
		check('sharedURL by number answers its owner', (http("/$api/sharedURL/$id", $auth)[2]->bytes ?? 0) > 0);

		$k = http("/$api/sharedProject/{$p->sharekey}", $strAuth)[2]->key ?? null;
		check('share code gives a ticket, not the number', micro_ticket_shape($k) && $k !== (string)$id, json_encode($k));
		check('StraboMicro2: the ticket downloads the file without signing in', http("/straboMicroFiles/$k/project.zip")[1] === $zip);
		$s = http("/$api/sharedURL/$k", $strAuth);
		check('JavaFX app: sharedURL with the ticket, then its url', ($s[2]->bytes ?? 0) > 0 && substr(http($s[2]->url)[1], 0, 2) === 'PK', $s[1]);
		$u = http("/$api/projectURL/$sid", $auth);
		check('own project: projectURL, then its url', substr(http($u[2]->url ?? '/x')[1], 0, 2) === 'PK' && ($u[2]->bytes ?? 0) > 0, $u[1]);
		$db->prepare_query("UPDATE micro_download_tickets SET expires_at = now() - interval '1 second' WHERE ticket_hash = $1", array(hash('sha256', $k)));
		check('a ticket that ran out is refused', http("/straboMicroFiles/$k/project.zip")[0] === 404);
		$d = micro_ticket_make($db, $id, $own['pk'], true);
		check('digit ticket (Open in StraboMicro) works, HEAD too', preg_match('/^[0-9]{12}$/', $d) && whole(http("/download_micro_file?project_id=$d")[1], $sid) && http("/download_micro_file?project_id=$d", array(CURLOPT_NOBODY => true))[0] === 200);
		mkdir("$FILES/$id/tiles");
		$v = http("/microview/?p=$id", $ownWeb);
		check('viewer page of a private project carries a digit ticket', preg_match('#strabomicro://open\?p=([0-9]{12})\'#', $v[1], $m) === 1 && whole(http("/download_micro_file?project_id=$m[1]")[1], $sid), substr($v[1], 0, 200));
		check('viewer page refused to a stranger', strpos(http("/microview/?p=$id", $strWeb)[1], 'not found') !== false);
		$db->prepare_query("UPDATE micro_projectmetadata SET ispublic = true WHERE id = $1", array($id));
		check('public: anyone, no ticket in the viewer', whole(http("/download_micro_file?project_id=$id")[1], $sid) && http("/straboMicroFiles/$id/project.json")[0] === 200 && !preg_match('#open\?p=[0-9]{12}#', http("/microview/?p=$id")[1]));
		$db->prepare_query("UPDATE micro_projectmetadata SET ispublic = false WHERE id = $1", array($id));
		rmdir("$FILES/$id/tiles");

		// B
		foreach (array("zzzz' or '1'='1", "zzzz'or'1'='1", "x' union select 1--") as $bad) {
			$q = rawurlencode($bad);
			check("share code with SQL finds nothing: $bad", (http("/$api/sharedProject/$q", $strAuth)[2]->key ?? null) === null && (http("/$api/sharedProjectExists/$q", $strAuth)[2]->exists ?? 'no') === 'no');
		}
		check('wrong share code: null key, as before', http("/$api/sharedProject/zzzzzz", $strAuth)[1] === '{"key":null}');
		$sids[] = $sql = '9' . random_int(1000000000, 9999999999);
		$r = upload($api, $auth, $sql, project($sql, array(), array('width' => '(select 4242)', 'height' => '7')), "o'x.zip");
		check('SQL in a number of the file is not run', (int)$db->get_var_prepared("SELECT count(*) FROM micro_micrographmetadata WHERE strabo_id = $1 AND width = 4242", array($sql . '03')) === 0);
		check('an apostrophe in the file name is stored', (row($own, $sql)->original_filename ?? '') === "o'x.zip");

		// C
		$before = array(json_encode(row($own, $sid)), files($id));
		$good = file_get_contents(project($sid)); $n = 0;
		$flip = $good; $pos = strpos($flip, 'project.json') + 40; $flip[$pos] = chr(ord($flip[$pos]) ^ 0xFF);
		foreach (array('cut off' => substr($good, 0, 200), 'empty' => '', 'not a zip' => 'hello', 'changed bytes' => $flip, 'no project.json' => null) as $what => $bytes) {
			$f = "$W/bad" . (++$n) . '.zip';
			if ($bytes === null) { $z = new ZipArchive(); $z->open($f, ZipArchive::CREATE); $z->addFromString("$sid/other.txt", 'x'); $z->close(); } else file_put_contents($f, $bytes);
			$r = upload($api, $auth, $sid, $f);
			check("damaged upload ($what): refused, project as it was", $r[0] === 400 && array(json_encode(row($own, $sid)), files($id)) === $before, "$r[0] $r[1]");
		}
		$r = upload($api, $auth, $sid, project($sid, array('name' => 'Second'))); $p2 = row($own, $sid);
		check('a good upload still replaces it, same share code', $r[0] === 201 && $p2->name === 'Second' && $p2->sharekey === $p->sharekey && is_file("$FILES/{$p2->id}/project.zip"), $r[1]);
		check('no work folders left', workdirs() === $dirs0, json_encode(workdirs()));
	}

	echo "== password reset\n";
	$hash = $db->get_var_prepared("SELECT hash FROM users WHERE pkey=$1", array($str['pk']));
	$can = function ($pw) use ($str) { return http('/jwtauth/login.php', array(CURLOPT_POSTFIELDS => json_encode(array('email' => $str['email'], 'password' => $pw)), CURLOPT_HTTPHEADER => array('Content-Type: application/json')))[0] === 200; };
	$set = function ($t, $pw) { return http("/passwdreset/$t", array(CURLOPT_POSTFIELDS => http_build_query(array('hash' => $t, 'password' => $pw, 'passwordconfirm' => $pw, 'submit' => 'Submit')))); };
	$set($hash, 'Old-link-1');
	check('an old link (users.hash) changes nothing', !$can('Old-link-1') && $can($str['pw']));
	$mark = is_file(StraboMail::logFile()) ? filesize(StraboMail::logFile()) : 0;
	http('/forgotpassword.php', array(CURLOPT_POSTFIELDS => http_build_query(array('submit_forgot_password' => 'Submit', 'email' => $str['email']))));
	clearstatcache(); $mail = (string)substr(file_get_contents(StraboMail::logFile()), $mark);
	preg_match('#passwdreset/([0-9a-f]{48})#', $mail, $m); $t = $m[1] ?? '';
	check('the email holds a new token', $t !== '');
	$other = PasswordReset::create($db, $str['pk']);
	check('opening the link does not use it up', strpos(http("/passwdreset/$t")[1], 'Confirm New Password') !== false && strpos(http("/passwdreset/$t")[1], 'Confirm New Password') !== false);
	check('the link sets the password', strpos($set($t, 'New-pw-1')[1], 'has been reset') !== false && $can('New-pw-1') && !$can($str['pw']));
	check('a second time it does not', strpos($set($t, 'New-pw-2')[1], 'No Longer Valid') !== false && !$can('New-pw-2'));
	$set($other, 'New-pw-3'); check('other open links of the account are used up too', !$can('New-pw-3'));
	$t = PasswordReset::create($db, $str['pk']); $db->prepare_query("UPDATE password_resets SET expires_at = now() - interval '1 second' WHERE token_hash=$1", array(hash('sha256', $t)));
	$set($t, 'New-pw-4'); check('a link that ran out changes nothing', !$can('New-pw-4') && $can('New-pw-1'));
	$b = http('/passwdreset/nonsense'); check('no PHP warnings on the pages', stripos($b[1], 'Warning') === false && stripos($b[1], 'Fatal') === false && stripos($b[1], 'Deprecated') === false);
} finally {
	foreach ($sids as $sid) { http("/microdb/project/$sid", $own['basic'] + array(CURLOPT_CUSTOMREQUEST => 'DELETE')); }
	foreach (array($own['pk'], $str['pk']) as $pk) {
		$left = (int)$db->get_var_prepared("SELECT count(*) FROM micro_projectmetadata WHERE userpkey=$1", array($pk));
		if ($left) check("cleanup: projects of $pk", false, $left);
		foreach (array('password_resets' => 'user_pkey', 'micro_download_tickets' => 'user_pkey', 'refresh_tokens' => 'userpkey', 'up_down_stats' => 'userpkey', 'vprojects' => 'userpkey', 'strabosamples.sample_changelog' => 'sample_userpkey', 'micro_permalinks' => 'userpkey', 'users' => 'pkey') as $tab => $col) $db->prepare_query("DELETE FROM $tab WHERE $col = $1", array($pk));
	}
	exec('rm -rf ' . escapeshellarg($W));
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
