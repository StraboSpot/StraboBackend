<?php
/** The limit on wrong passwords (includes/SignInLimit.php), through every door over HTTP. Dev only.
 *  docker exec strabo-php php /srv/app/www/tests/security/sign_in_limit_test.php */
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www'; chdir('/srv/app/www');
require 'includes/config.inc.php'; require 'db.php'; require 'includes/SignInLimit.php';
$pass = 0; $fail = 0; $RUN = bin2hex(random_bytes(4)); $PW = "right-$RUN"; $users = array(); $sess = array();
function t($ok, $what, $more = '') { global $pass, $fail; $ok ? $pass++ : $fail++; if (!$ok) echo "  FAIL  $what " . substr((string)$more, 0, 200) . "\n"; else echo "  PASS  $what\n"; }
function user($n) { global $db, $RUN, $PW, $users; $e = strtolower("limit-$n-$RUN@test.strabospot.org");
	$pk = (int)$db->get_var_prepared("WITH i AS (INSERT INTO users (firstname, lastname, email, password, hash, active) VALUES ('Limit', 'Test', $1, crypt($2, gen_salt('md5')), 'x', true) RETURNING pkey) SELECT pkey FROM i", array($e, $PW));
	if ($pk <= 0) exit("no test user\n"); $users[$pk] = $e; return $e; }
$net = 0; function ip() { global $net; $net++; return '198.51.100.' . $net; }
function web($path, $o, $xff) { $h = tempnam('/tmp', 'sil'); $c = 'curl -s -m 60 -D ' . escapeshellarg($h) . ' -H ' . escapeshellarg("X-Forwarded-For: $xff");
	if (isset($o['basic'])) $c .= ' -u ' . escapeshellarg($o['basic']); if (isset($o['json'])) $c .= ' -H "Content-Type: application/json" --data ' . escapeshellarg($o['json']);
	if (isset($o['post'])) $c .= ' --data ' . escapeshellarg(http_build_query($o['post'])); if (isset($o['sid'])) $c .= ' -H ' . escapeshellarg('Cookie: PHPSESSID=' . $o['sid']);
	$b = shell_exec("$c " . escapeshellarg("http://localhost$path")); $head = file_get_contents($h); unlink($h); preg_match('#^HTTP/\S+ (\d+)#', $head, $m); return array((int)$m[1], (string)$b, $head); }
// each door: true when it lets the person in
$basic = function ($p) { return function ($e, $w, $x) use ($p) { $r = web($p, array('basic' => "$e:$w"), $x); return $r[0] !== 401; }; };
$doors = array(
	'jwtauth/login' => function ($e, $w, $x) { return web('/jwtauth/login.php', array('json' => json_encode(array('email' => $e, 'password' => $w))), $x)[0] === 200; },
	'login page' => function ($e, $w, $x) { return web('/login.php', array('post' => array('submit_login' => 'Login', 'email' => $e, 'password' => $w)), $x)[0] === 302; },
	'rockd_login' => function ($e, $w, $x) { $r = web('/rockd_login.php', array('post' => array('submit_login' => 'Login', 'email' => $e, 'password' => $w)), $x); return strpos($r[1], 'Login failed') === false && strpos($r[1], 'Too many wrong') === false; },
	'auto_micro_login' => function ($e, $w, $x) { return web('/auto_micro_login.php?' . http_build_query(array('email' => $e, 'password' => base64_encode($w))), array(), $x)[0] === 302; },
	'userAuthenticate' => function ($e, $w, $x) { return strpos(web('/userAuthenticate.php', array('json' => json_encode(array('email' => $e, 'password' => $w))), $x)[1], '"true"') !== false; },
	'microdb' => $basic('/microdb/myProjects'), 'expdb' => $basic('/expdb/myProjects'), 'samplesdb' => $basic('/samplesdb/samples'), 'searchdb' => $basic('/searchdb/counts'), 'versionsdb' => $basic('/versionsdb/projects'));
try {
	foreach ($doors as $name => $in) {
		$e = user(preg_replace('/\W/', '', $name)); $x = ip();
		$ok = 0; for ($i = 0; $i < 9; $i++) if ($in($e, "wrong$i", $x)) $ok++;
		t($ok === 0 && $in($e, $PW, $x), "$name: 9 wrong, then the right one is let in");
		for ($i = 0; $i < 10; $i++) if ($in($e, "bad$i", $x)) $ok++;
		t($ok === 0 && !$in($e, $PW, $x), "$name: after 10 wrong ones the right one has to wait");
		t($in($e, $PW, ip()), "$name: the same person from another address is let in");
	}
	$jwt = $doors['jwtauth/login']; $e = user('rules'); $x = ip();
	for ($i = 0; $i < 25; $i++) $jwt($e, 'old saved password', $x);
	t($jwt($e, $PW, $x), 'one old password sent 25 times shuts nobody out');
	for ($i = 0; $i < 10; $i++) $jwt($e, "w$i", "10.9.8.$i, $x");
	t(!$jwt($e, $PW, "7.7.7.7, $x"), 'an invented address in front of the real one does not help');
	t(!$doors['microdb']($e, $PW, $x), 'the wait counts for the other doors too');
	$r = web('/login.php', array('post' => array('submit_login' => 'Login', 'email' => $e, 'password' => $PW)), $x);
	t(preg_match('/Too many wrong passwords\. Please try again in 1[45] minutes\./', $r[1]) === 1, 'the login page says how long');
	$r = web('/jwtauth/login.php', array('json' => json_encode(array('email' => $e, 'password' => $PW))), $x);
	t($r[0] === 401 && json_decode($r[1], true) === array('error' => 'invalid_credentials', 'message' => 'Invalid email or password'), 'the app gets the answer it knows', $r[1]);
	$db->prepare_query("WITH d AS (DELETE FROM sign_in_failures WHERE address = $1 RETURNING *) INSERT INTO sign_in_failures (address, account, guess, at) SELECT address, account, guess, at - interval '16 minutes' FROM d", array($x));
	t($jwt($e, $PW, $x), 'after 15 minutes the right one is let in');
	$x = ip(); $db->prepare_query("INSERT INTO sign_in_failures (address, account, guess) SELECT $1, md5(n::text), 'aaaa' FROM generate_series(1, 99) n", array($x));
	t($jwt($e, $PW, $x), '99 wrong ones on other accounts: still let in');
	$db->prepare_query("INSERT INTO sign_in_failures (address, account, guess) VALUES ($1, md5('x'), 'aaaa')", array($x));
	t(!$jwt($e, $PW, $x), '100 wrong ones over many accounts: the address has to wait');
	t($jwt($e, $PW, ip()), 'other addresses do not');
	// /db/: per account
	$fdb = $basic('/db/myProjects'); $e = user('db');
	for ($i = 0; $i < 29; $i++) $fdb($e, "w$i", ip());
	t($fdb($e, $PW, ip()), '/db/: 29 wrong ones, then the right one is let in');
	for ($i = 0; $i < 30; $i++) $fdb($e, "v$i", ip());
	t(!$fdb($e, $PW, ip()), '/db/: after 30 wrong ones the right one has to wait');
	t($jwt($e, $PW, ip()), '/db/ waiting does not close the other doors');
	t($fdb(user('db2'), $PW, ip()), '/db/ waiting does not touch another account');
	// signed-in pages
	$e = user('pages'); $pk = (int)array_search($e, $users); $sid = substr(bin2hex(random_bytes(16)), 0, 26); $f = "/var/lib/php/sessions/sess_$sid"; $sess[] = $f;
	file_put_contents($f, 'loggedin|s:3:"yes";userpkey|i:' . $pk . ';username|s:' . strlen($e) . ':"' . $e . '";LAST_ACTIVITY|i:' . time() . ';'); chmod($f, 0600); chown($f, 'www-data'); chgrp($f, 'www-data');
	$x = ip(); $cp = function ($w, $new) use ($sid, $x) { return web('/change_password.php', array('sid' => $sid, 'post' => array('submit' => 'x', 'currentpassword' => $w, 'password' => $new, 'passwordconfirm' => $new)), $x)[1]; };
	t(strpos($cp('nope', 'n1'), 'Incorrect current password') !== false, 'change password: a wrong one is answered as before');
	for ($i = 0; $i < 9; $i++) $cp("n$i", 'n1');
	t(strpos($cp($PW, 'n1'), 'Too many wrong passwords') !== false && $jwt($e, $PW, ip()), 'change password: waits after 10, and nothing was changed');
	$db->prepare_query("DELETE FROM sign_in_failures WHERE address = $1", array($x)); $cp($PW, "new-$RUN");
	t($jwt($e, "new-$RUN", ip()), 'change password: works with the right one');
	// addresses
	foreach (array(array('172.18.0.1', '203.0.113.9', '203.0.113.9'), array('172.18.0.1', '1.1.1.1, 203.0.113.9', '203.0.113.9'), array('8.8.8.8', '203.0.113.9', '8.8.8.8'), array('172.18.0.1', '', '172.18.0.1'), array('172.18.0.1', 'rubbish', '172.18.0.1'), array('', '', 'unknown')) as $a)
		t(SignInLimit::address(array('REMOTE_ADDR' => $a[0], 'HTTP_X_FORWARDED_FOR' => $a[1])) === $a[2], "address: $a[0] with '$a[1]' is $a[2]");
	t(SignInLimit::address(array('REMOTE_ADDR' => '2001:db8:1:2:3::4')) === SignInLimit::address(array('REMOTE_ADDR' => '2001:db8:1:2:9::9')), 'address: one IPv6 connection is one address');
	$db->query("SELECT 1");
	t((int)$db->get_var_prepared("SELECT count(*) FROM sign_in_failures WHERE length(guess) <> 4 OR account LIKE '%@%'", array()) === 0, 'the table holds no password and no email address');
} finally {
	$db->prepare_query("DELETE FROM sign_in_failures WHERE address LIKE '198.51.100.%' OR account = md5('x')", array());
	foreach ($users as $pk => $e) { $db->prepare_query("DELETE FROM sign_in_failures WHERE account = $1", array(substr(hash_hmac('sha256', 'sign-in-limit:' . $e, JWT_SECRET), 0, 32)));
		foreach (array('refresh_tokens', 'vprojects') as $tb) $db->prepare_query("DELETE FROM $tb WHERE userpkey = $1", array($pk)); $db->prepare_query("DELETE FROM users WHERE pkey = $1 AND email = $2", array($pk, $e)); }
	foreach ($sess as $f) @unlink($f);
}
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
