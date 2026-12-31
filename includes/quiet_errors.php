<?php
/**
 * File: quiet_errors.php
 * Description: Keeps errors out of what visitors and apps receive. Both database
 *              classes load it, so it covers every page that uses a database.
 *              Errors go to the server's log as before. When a request cannot be
 *              finished it answers 500 with a plain message: JSON for the APIs,
 *              a short page otherwise. Command line scripts still print errors.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

if (PHP_SAPI !== 'cli' && !defined('STRABO_QUIET_ERRORS')) {
	define('STRABO_QUIET_ERRORS', true);
	ini_set('display_errors', '0');
	ini_set('log_errors', '1');

	register_shutdown_function(function () {
		$error = error_get_last();
		if (!$error || !in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true)) return;
		$text = 'Something went wrong on our side. Please try again in a few minutes.';
		if (headers_sent()) {
			// Part of the page is out already: only a web page can still take a sentence.
			foreach (headers_list() as $h) if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) return;
			echo '<p>' . $text . '</p>';
			return;
		}
		$json = preg_match('#^/+(db|jwtdb|microdb|jwtmicrodb|expdb|samplesdb|samplesjwtdb|versionsdb|searchdb|jwtauth|experimental/api|REST)(/|$)#', (string)($_SERVER['REQUEST_URI'] ?? '')) === 1;
		foreach (headers_list() as $h) if (stripos($h, 'content-type:') === 0 && stripos($h, 'json') !== false) $json = true;
		while (ob_get_level() > 0 && @ob_end_clean());
		http_response_code(500);
		header_remove('Content-Length');
		header_remove('Content-Disposition');
		header_remove('Content-Encoding');
		header('Content-Type: ' . ($json ? 'application/json' : 'text/html; charset=utf-8'));
		if ($json) echo json_encode(array('Error' => $text));
		else echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>StraboSpot</title></head>'
			. '<body style="font-family: sans-serif; max-width: 34em; margin: 4em auto; padding: 0 1em;"><h1>Sorry</h1><p>' . $text . '</p><p><a href="/">StraboSpot home</a></p></body></html>';
	});
}
