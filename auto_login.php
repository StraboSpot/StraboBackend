<?php
/**
 * File: auto_login.php
 * Description: Signs the browser in from a one-time link made by the mobile
 *              app (POST /db/webLoginToken, includes/WebLoginToken.php), then
 *              sends it on to the page without the token:
 *
 *                /auto_login?token=<token>&next=<path on this site>
 *
 *              A token works once and for a minute. When it is used up, run
 *              out or wrong, a browser that is already signed in goes on to
 *              the page; any other gets the login page and then the page.
 *              next takes only a path on this site (includes/login_return.php).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include_once(__DIR__ . "/includes/session_config.php");
session_start();

include_once "./includes/config.inc.php";
include("db.php");
require_once("./includes/login_return.php");
require_once("./includes/WebLoginToken.php");

// The link holds a login: keep it out of caches and out of the next page's Referer.
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$next = login_return_path(isset($_GET['next']) ? $_GET['next'] : null);
if ($next === null || strpos($next, '/auto_login') === 0) $next = '/';

$who = null;
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['token']) && is_string($_GET['token'])) {
	$who = WebLoginToken::redeem($db, $_GET['token'], (string)($_SERVER['REMOTE_ADDR'] ?? ''));
}

$user = null;
if ($who !== null) {
	$user = $db->get_row_prepared("SELECT * FROM users WHERE pkey = $1 AND active = TRUE AND deleted = FALSE", array($who['userpkey']));
}

if (!$user) {
	$idle = isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY'] > SESSION_IDLE_TIMEOUT);
	if (isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === "yes" && !$idle) {
		header("Location: $next");
		exit();
	}
	$_SESSION['uri'] = $next;
	header("Location: /login.php");
	exit();
}

// A new session for this account: whoever the browser was signed in as before is signed out.
session_regenerate_id(true);
$_SESSION = array();

$userpkey = (int)$user->pkey;
$email = strtolower(trim($user->email));

// As login.php: entries in vprojects keep track of needed versioning from the web app
include("neodb.php");
$db->prepare_query("DELETE FROM vprojects WHERE userpkey = $1", array($userpkey));
$projects = $neodb->get_results("MATCH (p:Project {userpkey:" . $userpkey . "}) RETURN p");
foreach ($projects as $project) {
	$project = $project->get("p");
	$project = $project->values();
	$db->prepare_query("INSERT INTO vprojects (projectid,userpkey) VALUES ($1,$2)", array($project['id'], $userpkey));
}

$db->prepare_query("INSERT INTO logs (log_pkey,logtime,ip_address,content) VALUES (nextval('log_seq'),$1,$2,$3)",
	array(date("m/d/Y h:i:s a"), $_SERVER['REMOTE_ADDR'], 'User ' . $email . ' logged in successfully (app link)'));

$_SESSION['loggedin'] = "yes";
$_SESSION['userpkey'] = $user->pkey;
$_SESSION['username'] = $user->email;
$_SESSION['loggedin_username'] = $user->email;
$_SESSION['firstname'] = $user->firstname;
$_SESSION['lastname'] = $user->lastname;
$_SESSION['userlevel'] = $user->userlevel;
$_SESSION['credentials'] = base64_encode($email . "*****" . $who['password']);
$_SESSION['LAST_ACTIVITY'] = time();

header("Location: $next");
exit();
