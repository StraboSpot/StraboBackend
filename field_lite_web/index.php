<?php
/**
 * File: index.php
 * Description: StraboField in the browser. Serves the app's page to a signed-in person who is on
 *              the pilot list; everybody else gets the site's "not found".
 *
 *              The page signs in from this site's session: it asks /update_token.php for a
 *              short-lived app token in the background and keeps it in memory. Nothing that
 *              signs a person in is ever in an address.
 *
 *              The pilot list is $field_lite_web_pilot_pkeys in adminkeys.php (not in version control,
 *              so each server has its own). Without that line nobody is on the list.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

chdir(__DIR__ . '/..');
include_once(__DIR__ . '/../includes/session_config.php');
session_start();
include_once(__DIR__ . '/../adminkeys.php');

function field_lite_web_not_found() {
	http_response_code(404);
	header('Content-Type: text/html; charset=utf-8');
	echo '<!DOCTYPE html><html><head><title>404 Not Found</title></head><body><h1>Not Found</h1><p>The requested URL was not found on this server.</p></body></html>';
	exit();
}

$pilot = (isset($field_lite_web_pilot_pkeys) && is_array($field_lite_web_pilot_pkeys)) ? array_map('intval', $field_lite_web_pilot_pkeys) : array();
$loggedin = isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === 'yes';
$pkey = isset($_SESSION['userpkey']) ? (int)$_SESSION['userpkey'] : 0;

// Nobody on the list at all: the page does not exist on this server.
if (count($pilot) === 0) field_lite_web_not_found();

// Not signed in: the site's own sign-in page, then back here. (Signed in and not on the list: not found.)
if (!$loggedin) {
	$_SESSION['uri'] = '/field_lite_web/';
	header('Location: /login.php');
	exit();
}
if ($pkey <= 0 || !in_array($pkey, $pilot, true)) field_lite_web_not_found();

// The app's build is one folder, field_lite_web/app (not in version control: it is built from the app's
// source and put here). The app's addresses all start with /field_lite_web/app/.
$page = __DIR__ . '/app/index.html';
if (!is_file($page)) field_lite_web_not_found();
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (strpos($path, '/field_lite_web/app/') !== 0) {
	header('Location: /field_lite_web/app/');
	exit();
}

header('Content-Type: text/html; charset=utf-8');
// The page itself is never kept by a browser or a proxy: a sign-out takes effect at the next load.
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
readfile($page);
