<?php
/**
 * File: mailing_list_test.php
 * Description: What a person types as name or email never runs in the shell (includes/MailingList.php).
 *              Runs the real command line with a stand-in "curl" that prints its arguments; nothing is sent.
 *              php tests/account/mailing_list_test.php   (inside strabo-php)
 */
require_once __DIR__ . '/../../includes/MailingList.php';

$fail = 0; $pass = 0;
function ok($what, $is) { global $fail, $pass; if ($is) $pass++; else $fail++; echo ($is ? 'ok    ' : 'FAIL  '), $what, "\n"; }

$dir = sys_get_temp_dir() . '/mltest' . getmypid();
mkdir($dir);
$marker = "$dir/ran";
file_put_contents("$dir/curl", "#!/bin/sh\nfor a in \"\$@\"; do printf '%s\\0' \"\$a\"; done\n");
chmod("$dir/curl", 0755);
function args($command) { global $dir; return explode("\0", rtrim((string)shell_exec('PATH=' . escapeshellarg($dir) . ':$PATH; ' . $command), "\0")); }

$names = array('Maria', "O'Brien", 'Zoë "Zo" Ångström', "';touch $marker;'", "\$(touch $marker)", "`touch $marker`", "a\\'; touch $marker #", "x\ntouch $marker", '@/etc/passwd');
foreach ($names as $n) {
	$a = args(MailingList::addCommand('k-us8', 'a@b.org', $n, $n));
	$body = json_decode(end($a), true);
	ok('name arrives as typed: ' . json_encode($n), count($a) === 7 && $body['merge_fields']['FNAME'] === $n && $body['merge_fields']['LNAME'] === $n && $body['email_address'] === 'a@b.org');
	ok('  and nothing ran', !file_exists($marker));
	@unlink($marker);
}
foreach (array('a@b.org', "o'b@b.org", "a|touch\${IFS}$marker|@b.org", "a`touch`@b.org", 'a&b@b.org', 'a/../x?y#z@b.org') as $e) {
	$a = args(MailingList::removeCommand('k-us8', $e));
	ok("address stays one part of the URL: $e", count($a) === 5 && $a[2] === MailingList::MEMBERS . '/' . rawurlencode($e));
	ok('  and nothing ran', !file_exists($marker));
	@unlink($marker);
}
ok('text that is not UTF-8 sends nothing', MailingList::addCommand('k', 'a@b.org', "\xff", 'x') === null);
unlink("$dir/curl"); rmdir($dir);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
