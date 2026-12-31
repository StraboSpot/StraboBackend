<?php
require_once __DIR__ . '/includes/html_out.php';
/**
 * File: passwordreset.php
 * Description: Password reset form handler and email sender
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("./includes/config.inc.php");
include("db.php");

require_once __DIR__ . '/includes/PasswordReset.php';

// One-time token from the reset email (includes/PasswordReset.php)
$token = $_GET['hash'] ?? $_POST['hash'] ?? '';
$token = is_string($token) ? preg_replace('/[^a-zA-Z0-9]/', '', $token) : '';
$resetPkey = PasswordReset::account($db, $token);

// Field camp accounts share one password that their instructor set; it cannot
// be reset through a link.
require_once __DIR__ . '/includes/fieldcamp/FieldCamp.php';
if($resetPkey !== null && FieldCamp::isCampAccount($db, $resetPkey)){
	exit("This is a field camp account. Its password is managed by your instructor.");
}

// The address holds a key to the account: do not pass it on to other sites.
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$error = "";
$errordelim = "";
$linkGone = ($resetPkey === null);

if(!$linkGone){

	if(($_POST['submit'] ?? '')!=""){
		//check passwords
		$password=(string)($_POST['password'] ?? '');
		$passwordconfirm=(string)($_POST['passwordconfirm'] ?? '');

		if($password==""){
			$error.=$errordelim."Password cannot be blank.";$errordelim="<br>";
		}

		if($password!=""){
			if($password != $passwordconfirm){
				$error.=$errordelim."Passwords do not match.";$errordelim="<br>";
			}
		}

		// False: the link was used or ran out while the form was open.
		if($error=="" && !PasswordReset::setPassword($db, $token, $password)) $linkGone = true;

		if($error=="" && !$linkGone){

			include("includes/mheader.php");
			?>
			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>Success!</h2>
						</header>
				Password has been reset.
					<div class="bottomSpacer"></div>

					</div>
				</div>
			<?php
			include("includes/mfooter.php");
			exit();
		}
	}

	if($error!="" && !$linkGone){
		$error="<div style=\"color:#e44c65;padding:10px;\">$error</div>";
	}

}

if(!$linkGone){

	include("includes/mheader.php");

	?>
			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>Password Reset</h2>
						</header>
		<?php echo $error?>
		<form method="POST">
			<div class="row gtr-uniform gtr-50">
			<div class="col-12"><h3>New Password:</h3></div>
			<div class="col-12"><input type="password" name="password"></div>
			<div class="col-12"><h3>Confirm New Password:</h3></div>
			<div class="col-12"><input type="password" name="passwordconfirm"></div>
			<div class="col-12"><input class="primary" type="submit" name="submit" value="Submit"></div>
			</div>
		<input type="hidden" name="hash" value="<?php echo strabo_h($token)?>">
		</form>

					<div class="bottomSpacer"></div>

					</div>
				</div>

	<?php

	include("includes/mfooter.php");

}else{

	include("includes/mheader.php");
	?>
			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>Link No Longer Valid</h2>
						</header>
				This password reset link has already been used, or it has run out.
				Reset links work once, for <?php echo PasswordReset::HOURS?> hours.<br><br>
				<a href="/forgotpassword">Request a new link</a>

					<div class="bottomSpacer"></div>

					</div>
				</div>
	<?php
	include("includes/mfooter.php");

}

?>
