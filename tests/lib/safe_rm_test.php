<?php
/** php /srv/app/www/tests/lib/safe_rm_test.php : deletes nothing but its own folder in /tmp. */
require_once(__DIR__ . '/safe_rm.php');
$bad = 0;
function t($ok, $what) { global $bad; if (!$ok) $bad++; echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n"; }
$w = '/srv/app/www';
foreach (array('', null, '/', '/tmp', '/tmp/', '/srv', '/srv/app', $w, "$w/", "$w/tests", "$w/.git", "$w/straboMicroFiles", "$w/straboMicroFiles/", "$w/straboMicroFiles/0",
	"$w/straboMicroFiles/_archive", "$w/straboMicroFiles/_deleted", "$w/straboMicroFiles//12", "$w/straboMicroFiles/../docs", "$w/ziptemp/.", 'straboMicroFiles/12', "/tmp/a\n") as $p)
	t(!safe_rm_allowed($p), 'refused: ' . json_encode($p));
foreach (array('/tmp/x_1', "$w/straboMicroFiles/12", "$w/straboMicroFiles/_deleted/12", "$w/straboMicroFiles/_staging_12_ab", "$w/ziptemp/123") as $p)
	t(safe_rm_allowed($p), "allowed: $p");
$d = '/tmp/safe_rm_test_' . getmypid(); mkdir("$d/a", 0755, true); touch("$d/a/f");
t(safe_rm($d) && !file_exists($d), 'its own folder is deleted');
echo $bad ? "$bad FAILED\n" : "ALL PASSED\n"; exit($bad ? 1 : 0);
