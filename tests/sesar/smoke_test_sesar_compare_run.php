<?php
/**
 * File: tests/sesar/smoke_test_sesar_compare_run.php
 * Description: The background run of "Compare with SESAR" (SesarCompareRun):
 *              start (one per user, only well-formed jobs), the worker loop
 *              with a stand-in for SesarCompare::apply (order, failures, a
 *              refused connection, a silent SESAR, stop, a worker that died,
 *              two workers), retry, what the page is told, the email, and
 *              the endpoint's refusals. Never talks to SESAR.
 *
 *              Fixture users 94792-94793 (test domain: emails go to the log file).
 *                docker exec strabo-php php /srv/app/www/tests/sesar/smoke_test_sesar_compare_run.php
 *
 * @package    StraboSpot Tests
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'includes/sesar/SesarCompareRun.php';

$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name  [" . substr(json_encode($detail), 0, 600) . "]\n"; }
}
function err($fn) { try { $fn(); return null; } catch (SesarError $e) { return $e; } }
$A = 94792; $B = 94793;
function cleanup() { global $db; $db->query("DELETE FROM users WHERE pkey IN (94792, 94793)"); }   // runs and choices go with them
cleanup();
foreach (array($A, $B) as $u) $db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Run', 'Fixture', $2, 'x', 'x', TRUE, FALSE)", array($u, "sesarrun$u@test.strabospot.org"));

$job = function ($id, array $x = array()) { return $x + array('sample_id' => $id, 'igsn' => '10.58052/' . $id, 'move_from' => '', 'add' => false, 'choices' => array('name' => array('side' => 'o', 'ours' => 'a', 'theirs' => null))); };
$good = array('ok' => true, 'igsn' => '10.58052/x', 'linked' => true, 'sent' => array('Name'), 'copied' => array(), 'skipped' => array(), 'notes' => array());
$lines = array();
$log = function ($t) use (&$lines) { $lines[] = $t; };
$mailLog = StraboMail::logFile();
$mails = function ($u) use ($mailLog) { return substr_count((string)@file_get_contents($mailLog), "To: sesarrun$u@test.strabospot.org"); };
$age = function ($uuid) use ($db) { $db->prepare_query("UPDATE strabosamples.sesar_compare_runs SET heartbeat_at = now() - interval '1 minute', created_at = now() - interval '1 minute' WHERE uuid = $1", array($uuid)); };

try {
	$run = new SesarCompareRun($db, 'sandbox');
	$prog = new SesarCompareProgress($db, 'sandbox');

	echo "\n== start\n";
	check('nothing yet', $run->view($A) === null);
	check('no jobs: refused', ($e = err(function () use ($run, $A) { $run->start($A, array(), true); })) !== null && $e->status === 400);
	foreach (array('no igsn' => $job('s1', array('igsn' => '')), 'unknown field' => $job('s1', array('choices' => array('password' => array('side' => 'o', 'ours' => 'a', 'theirs' => 'b')))),
		'unknown side' => $job('s1', array('choices' => array('name' => array('side' => 'l', 'ours' => 'a', 'theirs' => 'b')))), 'a value that is no text' => $job('s1', array('choices' => array('name' => array('side' => 'o', 'ours' => array(1), 'theirs' => 'b'))))) as $what => $bad) {
		check("$what: refused, nothing started", ($e = err(function () use ($run, $A, $bad) { $run->start($A, array($bad), true); })) !== null && $e->status === 400 && $run->view($A) === null);
	}
	$u1 = $run->start($A, array($job('s1'), $job('s2'), $job('s3')), true);
	$v = $run->view($A);
	check('started: queued, nothing done, no items yet', $v['uuid'] === $u1 && $v['status'] === 'queued' && $v['pos'] === 0 && $v['total'] === 3 && $v['email'] === true && !isset($v['items']), $v);
	check('a second one is refused while it is open', ($e = err(function () use ($run, $A, $job) { $run->start($A, array($job('s9')), true); })) !== null && $e->status === 409);
	check('nobody else sees it, nor the other SESAR site', $run->view($B) === null && (new SesarCompareRun($db, 'production'))->view($A) === null);
	check('the other SESAR site\'s worker leaves it', (new SesarCompareRun($db, 'production'))->work($u1, function () {}, $log, 0) === null && $run->view($A)['status'] === 'queued');

	echo "\n== work\n";
	$prog->save($A, array('at' => array('scope' => 'all', 'ids' => null, 'step' => 4), 'skip|likely' => true, 'ch|s1|name' => array('v' => 'o', 'ours' => 'a', 'theirs' => null), 'ch|s1|purpose' => array('v' => 'l', 'ours' => 'a', 'theirs' => 'b')));
	$got = array(); $m0 = $mails($A);
	$st = $run->work($u1, function ($u, $id, $j) use (&$got, $good, $run, $A) { $got[] = array($u, $id, $j['choices']['name'], $run->view($A)['pos']); return $good; }, $log, 0);
	$v = $run->view($A);
	check('every job once, in order, as the right user, with its choices', array_column($got, 1) === array('s1', 's2', 's3') && array_unique(array_column($got, 0)) === array($A) && $got[0][2] == array('side' => 'o', 'ours' => 'a', 'theirs' => null), $got);
	check('the page sees each step', array_column($got, 3) === array(0, 1, 2), $got);
	check('done, with a result per sample', $st === 'done' && $v['status'] === 'done' && array_column($v['items'], 'ok') === array(true, true, true) && $v['items'][0]['id'] === 's1' && $v['items'][0]['result']['sent'] === array('Name'), $v);
	check('nothing to continue; only "Change neither" is remembered', array_keys($prog->load($A)) === array('ch|s1|purpose'), $prog->load($A));
	$tail = substr(file_get_contents($mailLog), -1500);
	check('one email, with the counts and the link', $mails($A) === $m0 + 1 && strpos($tail, '3 of 3') !== false && strpos($tail, 'samples_igsn.php?compare=1') !== false, $tail);
	check('a finished run is not worked on again', $run->work($u1, function () { throw new Exception('called'); }, $log, 0) === null);
	$run->seen($B); check('still there after somebody else read theirs', $run->view($A) !== null);
	$run->seen($A); check('gone once it was read', $run->view($A) === null);

	echo "\n== failures and retry\n";
	$u2 = $run->start($A, array($job('f1'), $job('f2'), $job('f3'), $job('f4')), false);
	$calls = array(); $m0 = $mails($A);
	$run->work($u2, function ($u, $id) use (&$calls, $good) {
		$calls[] = $id;
		if ($id === 'f1') throw new SesarError(409, 'Compare again.');
		if ($id === 'f2' && count(array_keys($calls, 'f2')) === 1) throw new SesarError(0, 'silence');
		if ($id === 'f3') throw new TypeError('secret detail');
		return $good;
	}, $log, 0);
	$v = $run->view($A);
	check('one failure does not end the run; no answer is asked once more', $v['status'] === 'done' && array_column($v['items'], 'ok') === array(false, true, false, true) && $calls === array('f1', 'f2', 'f2', 'f3', 'f4'), array($v, $calls));
	check('the reason is told, an internal one only in the log', $v['items'][0]['message'] === 'Compare again.' && strpos(json_encode($v), 'secret') === false && strpos(implode($lines), 'secret detail') !== false);
	check('no email when it was not asked for', $mails($A) === $m0);
	$u3 = $run->retry($A); $again = array();
	$run->work($u3, function ($u, $id) use (&$again, $good) { $again[] = $id; return $good; }, $log, 0);
	check('trying again does only what was not done', $u3 !== $u2 && $again === array('f1', 'f3'), $again);
	check('nothing left: retry is refused', err(function () use ($run, $A) { $run->retry($A); }) !== null);

	$u4 = $run->start($A, array($job('a1'), $job('a2'), $job('a3')), true);
	$prog->save($A, array('at' => array('scope' => 'all', 'ids' => null, 'step' => 4)));
	$st = $run->work($u4, function ($u, $id) use ($good) { if ($id === 'a2') throw new SesarError(401, 'expired'); return $good; }, $log, 0);
	$v = $run->view($A);
	check('SESAR refuses the connection: ends there, the rest is not lost', $st === 'failed' && $v['pos'] === 1 && array_column($v['items'], 'ok') === array(true, null, null) && strpos($v['message'], 'connect again') !== false && $prog->left($A) !== null, $v);
	check('the email says so', strpos(substr(file_get_contents($mailLog), -1500), '1 of 3') !== false);
	$u5 = $run->start($A, array($job('n1'), $job('n2'), $job('n3'), $job('n4')), false);
	$st = $run->work($u5, function () { throw new SesarError(503, 'down'); }, $log, 0);
	check('three samples in a row without an answer: ends', $st === 'failed' && $run->view($A)['pos'] === 3 && strpos($run->view($A)['message'], 'stopped answering') !== false, $run->view($A));

	echo "\n== stop, a dead worker, two workers\n";
	$u6 = $run->start($A, array($job('p1'), $job('p2'), $job('p3')), false);
	$st = $run->work($u6, function () use ($run, $A, $good) { $run->stop($A); return $good; }, $log, 0);
	check('stop: the sample under way is finished, then it ends', $st === 'stopped' && array_column($run->view($A)['items'], 'ok') === array(true, null, null));
	$u7 = $run->start($A, array($job('d1'), $job('d2')), false);
	$db2 = clone $db; $db2->dbh = pg_connect("host={$db->dbhost} port={$db->port} dbname={$db->dbname} user={$db->dbuser} password={$db->dbpassword}", PGSQL_CONNECT_FORCE_NEW);
	$other = new SesarCompareRun($db2, 'sandbox'); $second = 'not tried'; $found = null;
	$run->work($u7, function ($u, $id) use ($other, $u7, &$second, &$found, $good, $db2, $db, $A, $age) {
		if ($id === 'd1') {
			$second = $other->work($u7, function () { throw new Exception('two at once'); }, function () {}, 0);
			$age($u7); $found = SesarCompareRun::recover($db2, $A);
		}
		return $good;
	}, $log, 0);
	check('a second worker leaves a run alone that has one', $second === null, $second);
	check('a slow sample does not look like a dead worker', $found === array(), $found);
	$u8 = $run->start($A, array($job('k1'), $job('k2')), false);
	$db->prepare_query("UPDATE strabosamples.sesar_compare_runs SET status = 'running', attempt = 1, started_at = now(), heartbeat_at = now() WHERE uuid = $1", array($u8));
	check('fresh: not taken for dead', SesarCompareRun::recover($db, $A) === array());
	$seen = array();
	$st = $run->work($u8, function ($u, $id) use (&$seen, $good) { $seen[] = $id; return $good; }, $log, 0);
	check('the next worker goes on where the dead one was', $st === 'done' && $seen === array('k1', 'k2'));
	$u9 = $run->start($A, array($job('x1'), $job('x2')), false);
	$db->prepare_query("UPDATE strabosamples.sesar_compare_runs SET status = 'running', attempt = 3 WHERE uuid = $1", array($u9));
	$run->work($u9, function ($u, $id) use ($good) { if ($id === 'x1') throw new Exception('must not be tried a 4th time'); return $good; }, $log, 0);
	check('a sample that killed three workers is given up, the next is done', array_column($run->view($A)['items'], 'ok') === array(false, true), $run->view($A));

	echo "\n== endpoint\n";
	foreach (array('start', 'retry', 'run', 'stop', 'email', 'seen') as $act) {
		$ch = curl_init('http://localhost/sesar_compare.php');
		curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array('Content-Type: application/json'), CURLOPT_POSTFIELDS => json_encode(array('action' => $act))));
		curl_exec($ch);
		check("$act: no session -> 401", curl_getinfo($ch, CURLINFO_HTTP_CODE) === 401);
	}
	$ch = curl_init('http://localhost/samplesdb/tools/sesar_compare_worker.php');
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true)); curl_exec($ch);
	check('the worker cannot be started from the web', curl_getinfo($ch, CURLINFO_HTTP_CODE) === 404);
} finally {
	cleanup();
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
