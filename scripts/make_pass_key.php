<?php
/**
 * Makes the server's pass key for signed project passes (db/services/ProjectPass.php).
 *
 * Usage (command line only):
 *   php make_pass_key.php <key file, outside the web root> <key id>
 * e.g. on dev:  docker exec strabo-php php /srv/app/www/scripts/make_pass_key.php /dbconfig/strabo_pass_key.json dev-2026-11
 *
 * Writes {"keyId": ..., "secret": base64} with mode 0640 and prints the key id and the PUBLIC
 * key (the app ships that). Refuses to overwrite an existing file: a new key means every pass
 * signed with the old one stops being trusted once the app drops the old public key.
 * Then set $strabo_pass_key_file in includes/config.inc.php to the file's path.
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(404);
	exit;
}
if ($argc !== 3) {
	fwrite(STDERR, "Usage: php make_pass_key.php <key file> <key id>\n");
	exit(1);
}
[$_, $path, $keyId] = $argv;
if (!preg_match('/^[A-Za-z0-9._-]{1,40}$/', $keyId)) {
	fwrite(STDERR, "Key id: letters, digits, . _ - only (at most 40).\n");
	exit(1);
}
if (file_exists($path)) {
	fwrite(STDERR, "$path exists already; not overwritten.\n");
	exit(1);
}
$pair = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey($pair);
$public = sodium_crypto_sign_publickey($pair);
$old = umask(0027);
$ok = file_put_contents($path, json_encode(['keyId' => $keyId, 'secret' => base64_encode($secret)]) . "\n");
umask($old);
if ($ok === false) {
	fwrite(STDERR, "Could not write $path.\n");
	exit(1);
}
chmod($path, 0640);
// Apache runs as www-data: give it read through the group.
if (function_exists('posix_getgrnam') && posix_getgrnam('www-data')) chgrp($path, 'www-data');
echo "Key file: $path\nKey id:   $keyId\nPublic:   " . base64_encode($public) . "\n";
