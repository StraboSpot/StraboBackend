<?php
/**
 * File: scripts/session/strip_passwords.php
 * Description: Takes the sign-in password out of session files written before 2026-12-31, when the sign-in
 *   pages still kept it there. Everything else in the session stays, so nobody is signed out. Each file is
 *   locked the way PHP locks it, so a page being served at that moment is waited for. Prints counts only.
 *   docker exec strabo-php php /srv/app/www/scripts/session/strip_passwords.php [check] [folder]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$args = array_slice($argv, 1); $check = ($args[0] ?? '') === 'check'; if ($check) array_shift($args);
$dir = $args[0] ?? '/var/lib/php/sessions'; $re = '/(^|;|})credentials\|(?:s:\d+:"[A-Za-z0-9+\/=]*";|N;)/';
if (!is_dir($dir) || !is_readable($dir)) { fwrite(STDERR, "cannot read $dir\n"); exit(2); }

$files = 0; $held = 0; $left = 0;
foreach (scandir($dir) as $name) {
	if (strpos($name, 'sess_') !== 0 || !is_file("$dir/$name")) continue;
	$h = @fopen("$dir/$name", $check ? 'r' : 'r+'); if (!$h) continue;
	$files++; flock($h, $check ? LOCK_SH : LOCK_EX); $s = (string)stream_get_contents($h);
	if (strpos($s, 'credentials|') !== false) {
		$held++;
		if (!$check) {
			$n = preg_replace($re, '$1', $s);
			if (is_string($n) && $n !== $s) { rewind($h); ftruncate($h, 0); fwrite($h, $n); fflush($h); $s = $n; }
			if (strpos($s, 'credentials|') !== false) $left++;
		}
	}
	flock($h, LOCK_UN); fclose($h);
}
echo $check ? "$files session files, $held hold a password\n" : "$files session files, $held held a password, $left still do\n";
exit($left > 0 ? 1 : 0);
