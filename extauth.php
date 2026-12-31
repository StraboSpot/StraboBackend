#!/usr/bin/php
<?php
/**
 * File: extauth.php
 * Description: Handles External Authentication for Apache
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

// External Authenticator for Apache

include_once "/srv/app/www/includes/config.inc.php";
include("/srv/app/www/db.php");

function signed_in($db){
	SignInLimit::right($db);
	exit(0);
}

$prog = $argv[0];
$user = trim(fgets(STDIN));
$pass = trim(fgets(STDIN));

if($user == "" || $pass == ""){
	exit(1);
}

// Apache does not say who is asking: this door counts per account.
require_once "/srv/app/www/includes/SignInLimit.php";
$pass = SignInLimit::gate($db, $user, $pass, SignInLimit::NO_ADDRESS);

$count = $db->get_var_prepared("SELECT count(*) FROM users WHERE email=$1 AND deleted = FALSE", array($user));
if($count > 0){
	if(md5($pass)==$hashval) signed_in($db);
}

$rows=$db->get_row_prepared("SELECT * FROM users WHERE email=$1 AND crypt($2, password) = password AND active = TRUE AND deleted = FALSE", array($user, $pass));
if($db->num_rows>0) signed_in($db);

//Also check in apptokens table, but delete first
$db->query("DELETE FROM apptokens WHERE created_on < NOW() - INTERVAL '2 hours'");

$rows=$db->get_row_prepared("SELECT * FROM apptokens, users WHERE users.email = apptokens.email AND apptokens.email=$1 AND apptokens.uuid = $2 AND users.deleted = FALSE", array($user, $pass));
if($db->num_rows>0){
	$db->prepare_query("UPDATE apptokens SET created_on = now() WHERE email=$1 AND uuid = $2", array($user, $pass));
	signed_in($db);
}

SignInLimit::wrong($db);
exit(1);

?>