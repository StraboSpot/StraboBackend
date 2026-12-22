<?php
/**
 * File: activate_version.php
 * Description: Activates a specific version of project data
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");

include("prepare_connections.php");

$uuid = $_GET['uuid'];

if(!is_string($uuid) || !preg_match('/^[0-9a-fA-F-]{36}$/', $uuid)){
	exit();
};

include("includes/header.php");

?>

<div id="mymessage" align ="center" style="font-size:1.9em;"><img src="assets/js/images/box.gif">Activating Version...</div>
<div id="continue" align ="center" style="font-size:1.9em;display:none;"><a href="my_field_data">Continue<a></div>

<?php

// This is for the buffer achieve the minimum size in order to flush data
echo str_repeat(' ',1024*128);

// Send output to browser immediately
flush();

// true, an object with an Error (nothing was changed), or false: the version is not
// this user's or its file cannot be read (nothing was changed either).
$result = $strabo->switchVersion("$uuid");

if($result === true){
	$message = "Success! Version loaded successfully.";
}elseif(is_object($result) && isset($result->Error)){
	$message = $result->Error;
}else{
	$message = "This version could not be loaded. Your project was not changed.";
}

echo "\n".'<script type="text/javascript">
document.getElementById("mymessage").textContent='.json_encode($message, JSON_HEX_TAG).';
document.getElementById("continue").style.display="block";
</script>';

// Send output to browser immediately
echo str_repeat(' ',1024*128);
flush();

include("includes/footer.php");
?>