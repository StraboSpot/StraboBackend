<?php
/**
 * File: index.php
 * Description: Main page or directory index
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */


set_time_limit(0);
//Initialize Databases
include_once "../includes/config.inc.php";
include "../db.php";
include "../neodb.php";
include "./straboexpclass.php";
include_once('../includes/geophp/geoPHP.inc');
include_once "../includes/UUID.php";

$username=$_SERVER['PHP_AUTH_USER'];
$password=$_SERVER['PHP_AUTH_PW'];
$server = print_r($_SERVER, true);

if(file_exists("uploadLog.txt")){
}

require_once __DIR__ . '/../includes/SignInLimit.php';
$password = SignInLimit::gate($db, $username, $password);

$row = $db->get_row_prepared("select * from users where email=$1 and crypt($2, password) = password and active = TRUE limit 1", array($username, $password));

// The Field app's token (as /db and /microdb take it): the browser version of the app signs in with
// one, since it never holds the password. Only a live account's own token, and its use is noted.
$tokenok = false;
if($row->pkey == ""){
	$db->get_row_prepared("SELECT users.pkey FROM apptokens, users WHERE users.email = apptokens.email AND apptokens.email=$1 AND apptokens.uuid = $2 AND users.deleted = FALSE AND users.active = TRUE", array($username, $password));
	if($db->num_rows > 0){
		$tokenok = true;
		$db->prepare_query("UPDATE apptokens SET created_on = now() WHERE email=$1 AND uuid = $2", array($username, $password));
	}
}

if($row->pkey == "" && !$tokenok && md5($password)!=$hashval){
	SignInLimit::wrong($db);
	header('WWW-Authenticate: Basic realm="StraboExperimental"');
	header("HTTP/1.1 401 Unauthorized");
	echo "Unauthorized";exit();
}

SignInLimit::right($db);

$userpkey=$db->get_var_prepared("select pkey from users where email=$1", array($username));

if($userpkey == ""){
	header('WWW-Authenticate: Basic realm="StraboExperimental"');
	header("HTTP/1.1 401 Unauthorized");
	echo "Unauthorized";exit();
}

$userpkey=(int)$userpkey;

//Load Base Controller
include "./controllers/MyController.php";

//Load Additional Controllers
foreach (glob("./controllers/*.php") as $filename){
	include_once $filename;
}

include "./library/Request.php";
include "./views/ApiView.php";
include "./views/JsonView.php";
include "./views/HtmlView.php";

$expclass = new StraboExp($neodb,$userpkey,$db);

//pass along uuid class
$uuid = new UUID();
$expclass->setuuid($uuid);

$request = new Request();

//log raw input for debug

if(file_exists("log.txt")){
	if($username=="jasonash@ku.edu" || $username=="schermer@wwu.edu"){
		$rawinput = file_get_contents("php://input");
		file_put_contents ("log.txt", "\n\n************************************************************************************************************************\n\n", FILE_APPEND);
		file_put_contents ("log.txt", "REQUEST: ".ucfirst($request->url_elements[1])."\n\n", FILE_APPEND);
		file_put_contents ("log.txt", "REQUEST_URI: ".$_SERVER["REQUEST_URI"]."\n\n", FILE_APPEND);
		file_put_contents ("log.txt", "username: $username\n\n", FILE_APPEND);
		file_put_contents ("log.txt", "Raw Input:\n".$rawinput, FILE_APPEND);
		file_put_contents ("log.txt", "Request Method: ".$_SERVER['REQUEST_METHOD'], FILE_APPEND);
	}
}

// route the request to the right place
$controller_name = ucfirst($request->url_elements[1]) . 'Controller';

$showcontroller = $request->url_elements[1];
if($showcontroller==""){$showcontroller="null";}

if (class_exists($controller_name)) {
	$controller = new $controller_name();
	$controller->setstraboexphandler($expclass);
	$action_name = strtolower($request->verb) . 'Action';
	$result = $controller->$action_name($request);
}else{
	//send an error header with brief explanation.
	header("Bad Request", true, 404);
	$result['Error']="No such function (".$showcontroller.")";
	header('Content-Type: application/json; charset=utf8');
}

$view_name = ucfirst($request->apiformat) . 'View';
if(class_exists($view_name)) {
	$view = new $view_name();
	$view->render($result);
}else{
	header("Bad Request", true, 400);
	echo "Error: $request->format output not supported.";
}