<?php
/**
 * File: tests/weblogin/web_login_token_test.php
 * Description: Suite for the mobile app's one-time web sign-in links
 *              (2026-11-30): POST /db/webLoginToken and /auto_login.
 *
 *              Asking for a token (who may, what is kept in the table),
 *              signing in with it (the session it makes, the page it sends
 *              the browser to, the token out of the address), one use only
 *              (also for requests arriving together), running out, wrong
 *              tokens, next= staying on this site, a browser that was signed
 *              in as someone else, the limit per minute, an account switched
 *              off, a password with a colon.
 *
 *              Fixture users 94831 to 94833 (emails wltest99-...); everything
 *              the suite makes is removed again.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/weblogin/web_login_token_test.php
 *
 * @package    StraboSpot Tests
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'includes/WebLoginToken.php';

$A = 94831; $B = 94832; $C = 94833;
$FIX = array($A => 'wltest99-a@example.org', $B => 'wltest99-b@example.org', $C => 'wltest99-c@example.org');
$PWS = array($A => 'fixture-pw', $B => 'other-pw', $C => 'co:lon:pw');
$BASE = 'http://localhost';
$SESS = '/var/lib/php/sessions';
$sids = array();

$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 700) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }
function cleanup() {
	global $db, $FIX, $SESS, $sids;
	$fix = implode(',', array_keys($FIX));
	$db->query("delete from web_login_tokens where user_pkey in ($fix)");
	$db->query("delete from vprojects where userpkey in ($fix)");
	$db->query("delete from logs where content like 'User wltest99-%'");
	$db->query("delete from rawcache where username like 'wltest99-%'");
	$db->query("delete from users where pkey in ($fix)");
	foreach ($sids as $sid) @unlink("$SESS/sess_$sid");
}
function hdr($headers, $name) { return preg_match('/^' . preg_quote($name, '/') . ':\s*(.*)$/mi', $headers, $m) ? trim($m[1]) : ''; }
function noisy($body) { return preg_match('~<b>(Warning|Notice|Deprecated|Fatal error|Parse error)</b>~', $body) === 1; }
/** [code, body, headers] */
function api($method, $cred, $door = 'db') {
	global $BASE;
	$ch = curl_init("$BASE/$door/webLoginToken");
	$opts = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 60, CURLOPT_HEADER => true);
	if ($cred !== null) $opts[CURLOPT_USERPWD] = $cred;
	curl_setopt_array($ch, $opts);
	$raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	return array($code, substr((string)$raw, $hs), substr((string)$raw, 0, $hs));
}
function mint($pk) {
	global $FIX, $PWS;
	list($code, $body) = api('POST', $FIX[$pk] . ':' . $PWS[$pk]);
	$j = json_decode($body, true);
	return ($code === 200 && is_array($j) && isset($j['token'])) ? $j['token'] : null;
}
function curl_web($url, $sid, $method = 'GET') {
	$ch = curl_init($url);
	$opts = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $sid ? array('Cookie: PHPSESSID=' . $sid) : array());
	if ($method === 'HEAD') $opts[CURLOPT_NOBODY] = true;
	curl_setopt_array($ch, $opts);
	return $ch;
}
/** [code, Location, session id from Set-Cookie (or ''), body, headers]; redirects are not followed. */
function parse_web($raw, $ch) {
	global $sids;
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	$h = substr((string)$raw, 0, $hs);
	$sid = '';
	if (preg_match_all('/^Set-Cookie:\s*PHPSESSID=([A-Za-z0-9,-]+)/mi', $h, $m)) { $sid = end($m[1]); foreach ($m[1] as $s) $sids[] = $s; }
	return array($code, hdr($h, 'Location'), $sid, substr((string)$raw, $hs), $h);
}
function web($path, $sid = null, $method = 'GET') {
	global $BASE;
	$ch = curl_web($BASE . $path, $sid, $method);
	return parse_web(curl_exec($ch), $ch);
}
function link_for($token, $next) { return '/auto_login?token=' . $token . '&next=' . rawurlencode($next); }
function sess($sid) { global $SESS; return ($sid !== '' && is_file("$SESS/sess_$sid")) ? (string)file_get_contents("$SESS/sess_$sid") : null; }
function sess_user($sid) { $s = sess($sid); return ($s !== null && preg_match('/userpkey\|(?:i:(\d+)|s:\d+:"(\d+)")/', $s, $m)) ? (int)($m[1] !== '' ? $m[1] : $m[2]) : null; }
function sess_in($sid) { $s = sess($sid); return $s !== null && strpos($s, 'loggedin|s:3:"yes"') !== false; }
function sess_creds($sid) { $s = sess($sid); return ($s !== null && preg_match('/credentials\|s:\d+:"([^"]*)"/', $s, $m)) ? base64_decode($m[1]) : null; }
function forge($pkey, $email) {
	global $SESS, $sids;
	$sid = substr(bin2hex(random_bytes(16)), 0, 26);
	file_put_contents("$SESS/sess_$sid", 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';username|s:' . strlen($email) . ':"' . $email . '";LAST_ACTIVITY|i:' . time() . ';');
	chmod("$SESS/sess_$sid", 0600); @chown("$SESS/sess_$sid", 'www-data'); @chgrp("$SESS/sess_$sid", 'www-data');
	$sids[] = $sid;
	return $sid;
}
function row_for($token) {
	global $db;
	$raw = base64_decode(strtr($token, '-_', '+/') . '=');
	return $db->get_row_prepared("select *, (expires_at > now()) as live, extract(epoch from (expires_at - created_at)) as life from web_login_tokens where token_hash = $1",
		array(hash('sha256', "strabo-web-login-lookup-v1\n" . $raw)));
}
function fresh_minute() { global $db, $FIX; $db->query("delete from web_login_tokens where user_pkey in (" . implode(',', array_keys($FIX)) . ")"); }

cleanup();
foreach ($FIX as $pk => $email) {
	$db->prepare_query("insert into users (pkey, firstname, lastname, password, hash, email, active) values ($1, 'WL', 'Test', crypt($2, gen_salt('md5')), $3, $4, true)",
		array($pk, $PWS[$pk], 'wltest99hash' . $pk, $email));
}
$NEXT = '/samples/' . $A . '/17944282066385?tab=igsn&x=1';

// ---------------------------------------------------------------------------
section('Asking for a token');
list($code, $body, $h) = api('POST', $FIX[$A] . ':' . $PWS[$A]);
$j = json_decode($body, true);
check('POST /db/webLoginToken answers 200', $code === 200, "$code $body");
$tok = is_array($j) ? ($j['token'] ?? '') : '';
check('the token is 43 URL-safe characters', WebLoginToken::wellFormed($tok), $tok);
check('expires_in is 60', is_array($j) && ($j['expires_in'] ?? null) === 60, $body);
check('the answer holds nothing else', is_array($j) && count($j) === 2, $body);
check('the answer is not to be cached', stripos(hdr($h, 'Cache-Control'), 'no-store') !== false, hdr($h, 'Cache-Control'));
$r = row_for($tok);
check('one row, for this account', $r && (int)$r->user_pkey === $A);
check('it runs out 60 seconds after it was made', $r && abs((float)$r->life - 60) < 1, $r ? $r->life : '');
$dump = json_encode($db->get_results_prepared("select * from web_login_tokens where user_pkey = $1", array($A)));
check('the table does not hold the token', strpos($dump, $tok) === false);
check('the table does not hold the password', strpos($dump, $PWS[$A]) === false && strpos($dump, base64_encode($PWS[$A])) === false);
check('the sealed login is there until the token is used', $r && strlen((string)$r->sealed) > 40);
$t2 = mint($A);
check('a second token is a different one', $t2 !== null && $t2 !== $tok);
list($code) = api('POST', $FIX[$A] . ':wrong-password');
check('a wrong password gets 401', $code === 401, $code);
list($code) = api('POST', null);
check('no login gets 401', $code === 401, $code);
list($code, $body) = api('GET', $FIX[$A] . ':' . $PWS[$A]);
check('GET gets 405 and no token', $code === 405 && strpos($body, 'token"') === false, "$code $body");
$rc = $db->get_var_prepared("select count(*) from rawcache where username = $1 and (rawdata like $2 or request_uri like $2)", array($FIX[$A], '%' . $tok . '%'));
check('the request log does not hold the token', (int)$rc === 0, $rc);

// ---------------------------------------------------------------------------
section('Signing in with the link');
list($code, $loc, $sid, $body, $h) = web(link_for($tok, $NEXT));
check('the link answers with a redirect', $code === 302, $code);
check('to the page asked for, without the token', $loc === $NEXT, $loc);
check('no PHP noise', !noisy($body) && trim($body) === '', $body);
check('the redirect is not cached and sends no Referer on', stripos(hdr($h, 'Cache-Control'), 'no-store') !== false && hdr($h, 'Referrer-Policy') === 'no-referrer', $h);
check('a session cookie is set', $sid !== '');
check('the session is signed in as the account', sess_in($sid) && sess_user($sid) === $A, sess($sid));
check('the session does not hold the password', sess_creds($sid) === null && strpos((string)sess($sid), $PWS[$A]) === false);
$s = (string)sess($sid);
check('the session has the name fields login.php sets', strpos($s, 'username|s:' . strlen($FIX[$A]) . ':"' . $FIX[$A] . '"') !== false && strpos($s, 'loggedin_username|') !== false
	&& strpos($s, 'firstname|s:2:"WL"') !== false && strpos($s, 'lastname|s:4:"Test"') !== false && strpos($s, 'userlevel|') !== false && strpos($s, 'LAST_ACTIVITY|i:') !== false, $s);
list($code, $loc2, , $body) = web('/my_field_data', $sid);
check('a page behind the login opens with that session', $code === 200 && !noisy($body), "$code $loc2");
list($code, $loc2) = web('/my_field_data', null);
check('(the same page without it goes to the login page)', $code === 302 && strpos($loc2, '/login') === 0, "$code $loc2");
$r = row_for($tok);
check('the token is marked used and its sealed login is gone', $r && $r->used_at !== null && $r->sealed === null, json_encode($r));
$lg = $db->get_var_prepared("select count(*) from logs where content = $1", array('User ' . $FIX[$A] . ' logged in successfully (app link)'));
check('the sign-in is in the logs table', (int)$lg === 1, $lg);

// ---------------------------------------------------------------------------
section('One use only');
list($code, $loc, $sidx) = web(link_for($tok, $NEXT));
check('the same link again goes to the login page', $code === 302 && $loc === '/login.php', "$code $loc");
check('and signs nobody in', !sess_in($sidx));
check('the login page will send the user on to the page', strpos((string)sess($sidx), 'uri|s:' . strlen($NEXT) . ':"' . $NEXT . '"') !== false, sess($sidx));
list($code, $loc, $sidx) = web(link_for($tok, $NEXT), $sid);
check('the same link again in the signed-in browser goes on to the page', $code === 302 && $loc === $NEXT && sess_user($sid) === $A, "$code $loc");

$t = mint($A);
list($code, , $sidh) = web(link_for($t, $NEXT), null, 'HEAD');
$r = row_for($t);
check('a HEAD request does not use a token up', $r && $r->used_at === null && !sess_in($sidh), $code);

$N = 8; $mh = curl_multi_init(); $chs = array();
for ($i = 0; $i < $N; $i++) { $chs[$i] = curl_web($BASE . link_for($t, $NEXT), null); curl_multi_add_handle($mh, $chs[$i]); }
do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.2); } while ($running > 0);
$won = 0; $lost = 0; $inSessions = 0;
foreach ($chs as $ch) {
	list($code, $loc, $sidp) = parse_web(curl_multi_getcontent($ch), $ch);
	if ($code === 302 && $loc === $NEXT) $won++; elseif ($code === 302 && $loc === '/login.php') $lost++;
	if (sess_in($sidp)) $inSessions++;
	curl_multi_remove_handle($mh, $ch);
}
check("of $N requests arriving together, one is signed in", $won === 1 && $lost === $N - 1 && $inSessions === 1, "won $won lost $lost sessions $inSessions");

// ---------------------------------------------------------------------------
section('Running out and wrong tokens');
fresh_minute();
$t = mint($A);
$db->prepare_query("update web_login_tokens set expires_at = now() - interval '1 second' where user_pkey = $1", array($A));
list($code, $loc, $sidx) = web(link_for($t, $NEXT));
check('a token past its minute goes to the login page', $code === 302 && $loc === '/login.php' && !sess_in($sidx), "$code $loc");
$r = row_for($t);
check('and is not marked used', $r && $r->used_at === null);
mint($A);
$r = row_for($t);
check('the next token asked for empties the sealed login of the one that ran out', $r && $r->sealed === null, json_encode($r));
$db->prepare_query("update web_login_tokens set expires_at = now() - interval '11 minutes' where token_hash = $1", array($r->token_hash));
mint($A);
check('and its row goes ten minutes later', row_for($t) === null);

$t = mint($A);
$bad = array(
	'no token' => '/auto_login?next=' . rawurlencode($NEXT),
	'an empty token' => link_for('', $NEXT),
	'a short token' => link_for(substr($t, 0, 42), $NEXT),
	'a token that was never made' => link_for(rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), $NEXT),
	'a token with a wrong character' => link_for(substr($t, 0, 42) . '!', $NEXT),
	'a token given as a list' => '/auto_login?token[]=' . $t . '&next=' . rawurlencode($NEXT),
);
foreach ($bad as $what => $path) {
	list($code, $loc, $sidx, $body) = web($path);
	check("$what goes to the login page", $code === 302 && $loc === '/login.php' && !sess_in($sidx) && !noisy($body), "$code $loc $body");
}
check('none of them used the real token up', ($r = row_for($t)) && $r->used_at === null);

// ---------------------------------------------------------------------------
section('next stays on this site');
$outside = array('https://evil.example/x', '//evil.example/x', '/\\evil.example/x', 'evil.example', "/ok\r\nSet-Cookie: x=1", '/login.php?uri=/x', '/auto_login?token=x');
foreach ($outside as $n) {
	fresh_minute();
	$t = mint($A);
	list($code, $loc, $sidx, , $h) = web(link_for($t, $n));
	check('next=' . json_encode($n) . ' ends at the home page, signed in', $code === 302 && $loc === '/' && sess_user($sidx) === $A && stripos($h, 'Set-Cookie: x=1') === false, "$code $loc");
}
fresh_minute();
$t = mint($A);
list($code, $loc, $sidx) = web('/auto_login?token=' . $t);
check('no next ends at the home page, signed in', $code === 302 && $loc === '/' && sess_user($sidx) === $A, "$code $loc");
list($code, $loc) = web('/auto_login?token=' . $t . '&next=' . rawurlencode('https://evil.example/x'));
check('a used token with an outside next goes to the login page', $code === 302 && $loc === '/login.php', "$code $loc");

// ---------------------------------------------------------------------------
section('A browser that was signed in as someone else');
$old = forge($B, $FIX[$B]);
$t = mint($A);
list($code, $loc, $new) = web(link_for($t, $NEXT), $old);
check('the link signs the browser in as the account of the token', $code === 302 && $loc === $NEXT && sess_user($new) === $A, "$code $loc " . sess_user($new));
check('under a new session id', $new !== '' && $new !== $old);
check('the old session is gone', sess($old) === null);
check('nothing of the other person is left in the new one', strpos((string)sess($new), $FIX[$B]) === false, sess($new));
$old = forge($B, $FIX[$B]);
list($code, $loc) = web(link_for($t, $NEXT), $old);
check('a used link leaves the other person signed in and goes on to the page', $code === 302 && $loc === $NEXT && sess_user($old) === $B, "$code $loc");

// ---------------------------------------------------------------------------
section('A password with a colon');
$t = mint($C);
check('a token is made', $t !== null);
list($code, $loc, $sidc) = web(link_for($t, $NEXT));
check('it signs in, and the session does not hold the password', sess_in($sidc) && sess_user($sidc) === $C && sess_creds($sidc) === null);

// ---------------------------------------------------------------------------
section('An account switched off');
$t = mint($B);
$db->prepare_query("update users set active = false where pkey = $1", array($B));
list($code, $loc, $sidx) = web(link_for($t, $NEXT));
check('its token signs nobody in', $code === 302 && $loc === '/login.php' && !sess_in($sidx), "$code $loc");
$db->prepare_query("update users set active = true, deleted = true where pkey = $1", array($B));
check('no token is made for a deleted account', WebLoginToken::mint($db, $B, $PWS[$B]) === WebLoginToken::NO_ACCOUNT);
$db->prepare_query("update users set deleted = false where pkey = $1", array($B));
check('nor for no account at all', WebLoginToken::mint($db, 0, 'x') === WebLoginToken::NO_ACCOUNT && WebLoginToken::mint($db, $B, '') === WebLoginToken::NO_ACCOUNT);

// ---------------------------------------------------------------------------
section('The limit per minute');
fresh_minute();
$okc = 0;
for ($i = 0; $i < WebLoginToken::MAX_PER_MINUTE; $i++) if (mint($A) !== null) $okc++;
check('ten tokens in a minute are made', $okc === 10, $okc);
list($code, $body, $h) = api('POST', $FIX[$A] . ':' . $PWS[$A]);
check('the eleventh gets 429 with Retry-After', $code === 429 && hdr($h, 'Retry-After') === '60' && strpos($body, 'token"') === false, "$code $body");
check('another account is not held back', mint($C) !== null);
$db->prepare_query("update web_login_tokens set created_at = created_at - interval '61 seconds' where user_pkey = $1", array($A));
check('a minute later tokens are made again', mint($A) !== null);

// ---------------------------------------------------------------------------
section('The JWT door');
require_once 'db/controllers/MyController.php';
require_once 'db/controllers/WebLoginTokenController.php';
$stub = new stdClass(); $stub->db = $db; $stub->userpkey = $A;
$c = new WebLoginTokenController(); $c->setstrabohandler($stub);
fresh_minute();
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer abc.def.ghi';
$out = @$c->postAction(null);
check('a call without a Basic login gets no token', is_array($out) && isset($out['Error']) && !isset($out['token']), json_encode($out));
$n = $db->get_var_prepared("select count(*) from web_login_tokens where user_pkey = $1", array($A));
check('and makes no row', (int)$n === 0, $n);
unset($_SERVER['HTTP_AUTHORIZATION']);

cleanup();
$left = $db->get_var_prepared("select count(*) from web_login_tokens where user_pkey in ($A, $B, $C)", array())
	+ $db->get_var_prepared("select count(*) from users where pkey in ($A, $B, $C)", array());
check('fixtures removed', (int)$left === 0, $left);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
