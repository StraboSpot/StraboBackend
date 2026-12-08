<?php
/**
 * File: tests/problemreport/problem_report_test.php
 * Description: Suite for problem reports from the mobile app (2026-12-08):
 *              POST /db/problemReport (includes/AppProblemReport.php).
 *
 *              Who may send one, what a report needs, what is kept (the
 *              person's words, the device, the log's end), the same report
 *              sent twice, the limit per hour, an account switched off, the
 *              mail (what it says, who it answers to), a server without the
 *              recipient set, a JSON body with a charset.
 *
 *              The mail is FILED, never sent: the suite needs
 *              $app_problem_report_to to be an address under
 *              @test.strabospot.org on this server (StraboMail files those),
 *              and stops when it is anything else.
 *
 *              Fixture users 94841 and 94842 (emails prtest99-...); everything
 *              the suite makes is removed again.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/problemreport/problem_report_test.php
 *
 * @package    StraboSpot Tests
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'includes/AppProblemReport.php';

$A = 94841; $B = 94842;
$FIX = array($A => 'prtest99-a@example.org', $B => 'prtest99-b@example.org');
$PWS = array($A => 'fixture-pw', $B => 'other-pw');
$BASE = 'http://localhost';

$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 700) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }
function cleanup() {
	global $db, $FIX;
	$fix = implode(',', array_keys($FIX));
	$db->query("delete from app_problem_reports where user_pkey in ($fix)");
	$db->query("delete from rawcache where username like 'prtest99-%'");
	$db->query("delete from users where pkey in ($fix)");
}
function noisy($body) { return preg_match('~<b>(Warning|Notice|Deprecated|Fatal error|Parse error)</b>~', $body) === 1; }
/** [code, decoded body, raw body] */
function api($method, $cred, $body = null, $door = 'db', $type = 'application/json') {
	global $BASE;
	$ch = curl_init("$BASE/$door/problemReport");
	$opts = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 60);
	if ($cred !== null) $opts[CURLOPT_USERPWD] = $cred;
	if ($body !== null) { $opts[CURLOPT_POSTFIELDS] = is_string($body) ? $body : json_encode($body); $opts[CURLOPT_HTTPHEADER] = array("Content-Type: $type"); }
	curl_setopt_array($ch, $opts);
	$raw = (string)curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	return array($code, json_decode($raw, true), $raw);
}
function cred($pk) { global $FIX, $PWS; return $FIX[$pk] . ':' . $PWS[$pk]; }
function report($over = array()) {
	return array_merge(array(
		'id' => 'prtest-' . bin2hex(random_bytes(8)),
		'message' => "The map went white after I opened the second project.\n\nIt came back when I closed the app.",
		'app' => 'StraboField', 'app_version' => '0.9.0 (41)', 'platform' => 'ios', 'device' => 'iPad Pro 13-inch (M5)', 'os_version' => '26.5',
		'log' => "08:01:02 INFO  started\n08:01:09 WARN  map style not loaded\n08:01:10 ERROR white map",
	), $over);
}
function row($pkey) { global $db; return $db->get_row_prepared("select * from app_problem_reports where pkey = $1", array((int)$pkey)); }
function mail_log() { $f = StraboMail::logFile(); return is_file($f) ? (string)file_get_contents($f) : ''; }

$to = AppProblemReport::recipient();
if (!preg_match('/@test\.strabospot\.org$/i', $to)) {
	echo "STOPPED: \$app_problem_report_to on this server is " . ($to === '' ? 'not set' : 'a real address') . ". Set it to an address under @test.strabospot.org (config.inc.php) so the suite mails nobody.\n";
	exit(2);
}

cleanup();
foreach ($FIX as $pk => $email) {
	$db->prepare_query("insert into users (pkey, firstname, lastname, password, hash, email, active) values ($1, 'Pat', 'Reporter', crypt($2, gen_salt('md5')), $3, $4, true)",
		array($pk, $PWS[$pk], 'prtest99hash' . $pk, $email));
}

// ---------------------------------------------------------------------------
section('Who may send a report');
list($code) = api('POST', null, report());
check('no login: refused (401)', $code === 401, $code);
list($code) = api('POST', $FIX[$A] . ':wrong', report());
check('wrong password: refused (401)', $code === 401, $code);
list($code, $j, $raw) = api('GET', cred($A));
check('GET: 405', $code === 405 && isset($j['Error']), $raw);
check('nothing kept so far', (int)$db->get_var("select count(*) from app_problem_reports where user_pkey in ($A, $B)") === 0);

// ---------------------------------------------------------------------------
section('A report');
$before = strlen(mail_log());
$r = report();
list($code, $j, $raw) = api('POST', cred($A), $r);
check('200 with the report number', $code === 200 && is_array($j) && is_int($j['report'] ?? null) && $j['again'] === false, $raw);
check('no PHP notices in the answer', !noisy($raw), $raw);
$row = row($j['report'] ?? 0);
check('kept for the account', $row && (int)$row->user_pkey === $A && $row->client_id === $r['id']);
check('the person\'s words, whole', $row && $row->message === $r['message'], $row->message ?? '');
check('who: the account\'s email and name', $row && $row->email === $FIX[$A] && $row->name === 'Pat Reporter', json_encode($row));
check('the app, version, device and system', $row && $row->app === 'StraboField' && $row->app_version === '0.9.0 (41)' && $row->platform === 'ios' && $row->device === 'iPad Pro 13-inch (M5)' && $row->os_version === '26.5');
check('the log as sent', $row && $row->app_log === $r['log']);
check('mailed (filed on this server)', $row && $row->mailed_via === 'file' && $row->mailed_at !== null, $row->mailed_via ?? '');
$mail = substr(mail_log(), $before);
check('the mail goes to the address in the config', strpos($mail, "To: $to") !== false, substr($mail, 0, 300));
check('subject: the number, the app, the first words', preg_match('/Subject: Problem report #' . (int)$j['report'] . ' from StraboField: The map went white after I opened the second project\./', $mail) === 1, substr($mail, 0, 300));
check('the mail says who, the device and that the log is attached', strpos($mail, $FIX[$A]) !== false && strpos($mail, 'iPad Pro 13-inch (M5), ios 26.5') !== false && strpos($mail, 'attached (3 lines)') !== false, $mail);
check('the mail holds both paragraphs of the message', strpos($mail, 'The map went white') !== false && strpos($mail, 'It came back when I closed the app.') !== false);

// ---------------------------------------------------------------------------
section('The same report sent twice');
$before = strlen(mail_log());
list($code2, $j2, $raw2) = api('POST', cred($A), $r);
check('200, the same number, "again"', $code2 === 200 && ($j2['report'] ?? null) === $j['report'] && $j2['again'] === true, $raw2);
check('kept once', (int)$db->get_var_prepared("select count(*) from app_problem_reports where user_pkey = $1", array($A)) === 1);
check('mailed once', strlen(mail_log()) === $before);
list($code3, $j3) = api('POST', cred($B), $r);
check('another account with the same id: its own report', $code3 === 200 && $j3['again'] === false && $j3['report'] !== $j['report'], json_encode($j3));

// ---------------------------------------------------------------------------
section('What a report needs');
foreach (array(
	'no message' => report(array('message' => '')),
	'a message of spaces' => report(array('message' => "  \n ")),
	'a message that is not text' => report(array('message' => array('x'))),
	'no id' => array_diff_key(report(), array('id' => 1)),
	'an id with other characters' => report(array('id' => 'abc def;drop')),
	'an id too short' => report(array('id' => 'abc')),
	'a message too long' => report(array('message' => str_repeat('a', AppProblemReport::MAX_MESSAGE + 1))),
) as $what => $body) {
	list($code, $j, $raw) = api('POST', cred($A), $body);
	check("$what: 400 with a reason", $code === 400 && is_string($j['Error'] ?? null) && strlen($j['Error']) > 10, $raw);
}
list($code, $j, $raw) = api('POST', cred($A), 'not json at all');
check('a body that is not JSON: 400', $code === 400, $raw);
check('none of those was kept', (int)$db->get_var_prepared("select count(*) from app_problem_reports where user_pkey = $1", array($A)) === 1);

// ---------------------------------------------------------------------------
section('What is kept');
list($code, $j) = api('POST', cred($A), array_diff_key(report(), array('log' => 1)));
$row = row($j['report'] ?? 0);
check('without a log: kept, the log empty', $code === 200 && $row && $row->app_log === null);
list($code, $j) = api('POST', cred($A), array('id' => 'prtest-only-words', 'message' => 'Just the words.'));
$row = row($j['report'] ?? 0);
check('only an id and a message: kept, the rest empty', $code === 200 && $row && $row->message === 'Just the words.' && $row->app === '' && $row->device === '');
$long = str_repeat("old line\n", 40000) . 'THE NEWEST LINE';
list($code, $j) = api('POST', cred($A), report(array('log' => $long)));
$row = row($j['report'] ?? 0);
check('a long log: its end is kept (the newest lines)', $code === 200 && $row && mb_strlen($row->app_log) === AppProblemReport::MAX_LOG && substr($row->app_log, -15) === 'THE NEWEST LINE', $row ? mb_strlen($row->app_log) : 'no row');
list($code, $j) = api('POST', cred($A), report(array('device' => "iPad\n\tPro " . str_repeat('x', 300), 'app_version' => 12, 'platform' => array('ios'))));
$row = row($j['report'] ?? 0);
check('device on one line and cut to its length; a number is text; a list is nothing', $code === 200 && $row && strpos($row->device, "\n") === false && mb_strlen($row->device) === 120 && $row->app_version === '12' && $row->platform === '', json_encode($row ? array($row->device, $row->app_version, $row->platform) : null));
$odd = "Ünïcödé, an emoji 🪨, a quote ' and \"double\", <b>tags</b> and a backslash \\";
list($code, $j) = api('POST', cred($A), report(array('message' => $odd)));
$row = row($j['report'] ?? 0);
check('odd characters are kept as written', $code === 200 && $row && $row->message === $odd, $row->message ?? '');
list($subject, $rendered) = AppProblemReport::compose(7, $A, $FIX[$A], 'Pat Reporter', AppProblemReport::read(report(array('message' => $odd))));
check('and are escaped in the mail\'s HTML', strpos($rendered['html'], '<b>tags</b>') === false && strpos($rendered['html'], '&lt;b&gt;tags&lt;/b&gt;') !== false);
list($code, $j, $raw) = api('POST', cred($A), report(), 'db', 'application/json; charset=UTF-8');
check('a JSON body with a charset is read', $code === 200 && is_int($j['report'] ?? null), $raw);

// ---------------------------------------------------------------------------
section('The mail');
$mailer_to = 'someone@example.org';
list($subject, $rendered) = AppProblemReport::compose(12, $A, $FIX[$A], 'Pat Reporter', AppProblemReport::read(report()));
// (Built, never sent: a made-up mail account stands in, with a Reply-To of its own that must not survive.)
$keptSmtp = $GLOBALS['strabo_mail_smtp'] ?? null;
$GLOBALS['strabo_mail_smtp'] = array('host' => 'smtp.invalid', 'user' => 'u', 'pass' => 'p', 'from' => 'noreply@strabospot.org', 'reply_to' => 'site@example.org');
$m = AppProblemReport::buildMail($mailer_to, $subject, $rendered, 12, $FIX[$A], 'Pat Reporter', "a\nb");
$m->preSend(); $mime = $m->getSentMIMEMessage();
$m0 = AppProblemReport::buildMail($mailer_to, $subject, $rendered, 12, $FIX[$A], 'Pat Reporter', null);
$m0->preSend(); $mime0 = $m0->getSentMIMEMessage();
if ($keptSmtp === null) unset($GLOBALS['strabo_mail_smtp']); else $GLOBALS['strabo_mail_smtp'] = $keptSmtp;
check('without a log nothing is attached', strpos($mime0, 'problem-report-12-log.txt') === false);
check('answers go to the person who sent the report, not to the site', preg_match('/^Reply-To: .*' . preg_quote($FIX[$A], '/') . '/mi', $mime) === 1 && strpos($mime, 'site@example.org') === false);
check('the log is an attached text file', strpos($mime, 'problem-report-12-log.txt') !== false);
list($s2) = AppProblemReport::compose(13, $A, $FIX[$A], '', AppProblemReport::read(array('id' => 'prtest-12345', 'message' => str_repeat('long words ', 30))));
check('a subject stays short', strlen($s2) < 130 && strpos($s2, 'from the app') !== false, $s2);

// ---------------------------------------------------------------------------
section('A server with nowhere to mail');
$kept = $GLOBALS['app_problem_report_to'];
$GLOBALS['app_problem_report_to'] = '';
$made = AppProblemReport::keep($db, $B, AppProblemReport::read(report()));
$row = is_array($made) ? row($made['report']) : null;
check('the report is kept, nothing is mailed', $row && $row->mailed_via === 'none' && $row->mailed_at === null, json_encode($made));
$GLOBALS['app_problem_report_to'] = 'not an address';
check('an address that is none counts as not set', AppProblemReport::recipient() === '');
$GLOBALS['app_problem_report_to'] = $kept;

// ---------------------------------------------------------------------------
section('The limit per hour');
$db->prepare_query("delete from app_problem_reports where user_pkey = $1", array($A));
$codes = array();
for ($i = 0; $i < AppProblemReport::PER_HOUR; $i++) { list($c) = api('POST', cred($A), report(array('log' => null))); $codes[] = $c; }
check(AppProblemReport::PER_HOUR . ' reports in a row are all kept', array_unique($codes) === array(200), json_encode(array_count_values($codes)));
$last = report();
list($code, $j, $raw) = api('POST', cred($A), $last);
check('one more: 429 with a reason', $code === 429 && is_string($j['Error'] ?? null), $raw);
check('and it was not kept', (int)$db->get_var_prepared("select count(*) from app_problem_reports where user_pkey = $1", array($A)) === AppProblemReport::PER_HOUR);
$first = $db->get_var_prepared("select client_id from app_problem_reports where user_pkey = $1 order by pkey limit 1", array($A));
list($code, $j) = api('POST', cred($A), report(array('id' => $first)));
check('a report already kept, sent again at the limit: still 200 "again"', $code === 200 && $j['again'] === true, json_encode($j));
list($code) = api('POST', cred($B), report());
check('another account is not held back', $code === 200, $code);
$db->prepare_query("update app_problem_reports set created_at = now() - interval '61 minutes' where user_pkey = $1", array($A));
list($code) = api('POST', cred($A), $last);
check('an hour later the report goes through', $code === 200, $code);

// ---------------------------------------------------------------------------
section('An account switched off');
$db->prepare_query("update users set active = false where pkey = $1", array($B));
$made = AppProblemReport::keep($db, $B, AppProblemReport::read(report()));
check('no report from an account that is not active', $made === AppProblemReport::NO_ACCOUNT, json_encode($made));

cleanup();
check('everything the suite made is removed', (int)$db->get_var("select count(*) from app_problem_reports where user_pkey in ($A, $B)") === 0 && (int)$db->get_var("select count(*) from users where pkey in ($A, $B)") === 0);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
