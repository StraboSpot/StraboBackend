<?php
/**
 * File: mheader.php
 * Description: Page header template
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("sessioncheck.php");
include_once(__DIR__ . "/session_config.php");

session_start();

if($_SERVER['SCRIPT_NAME']=="/index.php") $landing = " landing";

if($_SESSION['loggedin']=="yes"){
	$username=$_SESSION['username'];
	$bartext='<div align="right" style="font-size:.8em;">logged in as: '.htmlspecialchars((string)$username).' (<a href="/logout">logout</a>)</div>';
	$accountheader = htmlspecialchars((string)$username);
}else{
	$accountheader = "Account";
	$bartext="";
}

// Absolute path: a bare "prepare_connections.php" only resolves when the page's
// working directory is the web root, so pages in subfolders (e.g. /strabosearch/)
// silently skipped it and lost $userpkey and $db (admin + My DOIs menu entries).
// Skipped when the page already loaded the classes itself (fullsearch/searchWorker.php
// plain-includes strabospotclass.php, so loading it again is a fatal redeclare).
if(!class_exists('StraboSpot', false)){
	include_once(__DIR__ . "/../prepare_connections.php");
}

$showinstrumentmenu = false;
if($_SESSION['userpkey']!=""){
	if($db){
		$instcount = $db->get_var_prepared("
			select count(*) from instrument_users where users_pkey = $1
		", array($_SESSION['userpkey']));


		if(in_array($userpkey, $admin_pkeys ?? array()) || $instcount > 0){
			$showinstrumentmenu = true;
		}
	}
}

$showadminmenu = false;
if($_SESSION['userpkey']!=""){
	if(in_array($userpkey, $admin_pkeys ?? array())){
		$showadminmenu = true;
	}
}

// Field Camp Wizard: the menu entry shows for accounts on the instructor list;
// dedicated camp accounts lose the password / email / delete entries (they
// share one password that the instructor owns).
$showfieldcamp = false;
$showfieldproject = false;
$iscampaccount = false;
if($_SESSION['userpkey']!="" && $db){
	require_once(__DIR__ . "/fieldcamp/FieldCamp.php");
	$showfieldcamp = FieldCamp::canUse($db, (int)$_SESSION['userpkey']);
	// Field Project Wizard (2026-11-30): every account but the camp accounts.
	$showfieldproject = FieldCamp::canUseProjects($db, (int)$_SESSION['userpkey']);
	$iscampaccount = FieldCamp::isCampAccount($db, (int)$_SESSION['userpkey']);
}

$showdois = false;
if($_SESSION['userpkey']!=""){
	if($db){
		$doicount = $db->get_var_prepared("
			select count(*) from dois where user_pkey = $1
		", array($_SESSION['userpkey']));

		if($doicount > 0){
			$showdois = true;
		}
	}
}

if($userpkey != ""){
	$showcollaborations = false;
	$collaborationcount = $db->get_var_prepared("select count(*) from collaborators where collaborator_user_pkey = $1 and accepted = true", array($userpkey));
	if($collaborationcount > 0){
		$showcollaborations = true;
	}
}

if($userpkey == "adsf"){
	echo "showinstrumentmenu: $showinstrumentmenu<br>";
	echo "showadminmenu: $showadminmenu<br>";
	echo "showdois: $showdois<br>";

}

?>
<!DOCTYPE HTML>
<html>
	<head>
		<title>StraboSpot</title>
		<meta charset="utf-8" />
		<meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=no" />
		<link rel="stylesheet" href="/massets/css/main.css" />
		<noscript><link rel="stylesheet" href="/massets/css/noscript.css" /></noscript>
		<link rel="apple-touch-icon" sizes="57x57" href="/massets/bicons/apple-icon-57x57.png">
		<link rel="apple-touch-icon" sizes="60x60" href="/massets/bicons/apple-icon-60x60.png">
		<link rel="apple-touch-icon" sizes="72x72" href="/massets/bicons/apple-icon-72x72.png">
		<link rel="apple-touch-icon" sizes="76x76" href="/massets/bicons/apple-icon-76x76.png">
		<link rel="apple-touch-icon" sizes="114x114" href="/massets/bicons/apple-icon-114x114.png">
		<link rel="apple-touch-icon" sizes="120x120" href="/massets/bicons/apple-icon-120x120.png">
		<link rel="apple-touch-icon" sizes="144x144" href="/massets/bicons/apple-icon-144x144.png">
		<link rel="apple-touch-icon" sizes="152x152" href="/massets/bicons/apple-icon-152x152.png">
		<link rel="apple-touch-icon" sizes="180x180" href="/massets/bicons/apple-icon-180x180.png">
		<link rel="icon" type="image/png" sizes="192x192"  href="/massets/bicons/android-icon-192x192.png">
		<link rel="icon" type="image/png" sizes="32x32" href="/massets/bicons/favicon-32x32.png">
		<link rel="icon" type="image/png" sizes="96x96" href="/massets/bicons/favicon-96x96.png">
		<link rel="icon" type="image/png" sizes="16x16" href="/massets/bicons/favicon-16x16.png">

		<script src='/assets/js/jquery/jquery.min.js'></script>
		<script src='/assets/js/k/k.js'></script>
		<link rel="stylesheet" href="/assets/js/k/k.css" type="text/css" />
		<script src="/assets/js/featherlight/featherlight.js"></script>
		<script src="/assets/js/clipboardjs/clipboard.js"></script>

		<?php
		if($_SESSION['loggedin']=="yes"){
		?>
		<script>
		window.straboSessionConfig = {
			timeoutSeconds: <?php echo (int)SESSION_IDLE_TIMEOUT; ?>,
			warningSeconds: <?php echo (int)SESSION_WARNING_SECONDS; ?>
		};
		</script>
		<script src="/assets/js/session_timeout.js"></script>
		<?php
		}
		?>

		<?php
		if($_SERVER['PHP_SELF']=="/register.php"){
		?>
		<script src='https://www.google.com/recaptcha/api.js'></script>
		<?php
		}
		?>
	</head>
	<body class="is-preload<?php echo $landing?>">
		<div id="page-wrapper">

			<!-- Header -->
				<header id="header">

					<?php
					if($_SESSION['loggedin']=="yes"){
						$showname = " (" . htmlspecialchars((string)$username) . ")";
					}
					?>
					<h1 id="logo"><a href="/">STRABOSPOT<span id="titleEmail"><?php echo $showname?></span></a></h1>
					<nav id="nav-left">
						<ul>
							<li><a href="/strabofield_landing">StraboField</a></li>
							<li><a href="/strabomicro_landing">StraboMicro</a></li>
							<li><a href="/straboexperimental_landing">StraboExperimental</a></li>
						</ul>
					</nav>
					<nav id="nav">
						<ul>
							<li><a href="#">About</a>
								<ul>
									<li><a href="/overview">Overview</a></li>
									<li><a href="/events">Events</a></li>
									<li><a href="/publications">Publications</a></li>
									<li><a href="/interoperability">Interoperability</a></li>
									<li><a href="/api">API</a></li>
									<li><a href="/citations">Citations</a></li>
									<li><a href="/nsf_funding">NSF Funding</a></li>
									<li><a href="/privacy">Privacy Policy</a></li>
								</ul>
							</li>

							<li>
								<a href="#">Search</a>
								<ul>
									<li><a href="/strabosearch/">Search All Strabo Data</a></li>
									<li><a href="/publicmaps" target="_blank">Search Public Maps</a></li>
								</ul>
							</li>

							<li><a href="/help">Help</a></li>

							<li><a href="#">More</a>
								<ul>
									<li><a href="/teaching">Teaching</a></li>
									<li><a href="/strabotoolsdownload">StraboTools</a></li>
									<li><a href="/whatisstrabospotoffline">StraboSpot Offline</a></li>
								</ul>
							</li>

							<li>
								<a href="#"><?php echo $accountheader?></a>
								<ul>
								<?php
								if($_SESSION['loggedin']=="yes"){
								?>

									<li><a href="/my_field_data">My StraboField Data</a></li>
									<li><a href="/my_micro_data">My StraboMicro Data</a></li>
									<li><a href="/my_experimental_data">My StraboExperimental Data</a></li>
									<li><a href="/my_samples">My Samples</a></li>
<?php
require_once(__DIR__ . '/../researchgroups/lib/RgPilot.php');
if(RgPilot::canStart($_SESSION['userpkey'] ?? 0)){
?>
									<li><a href="/my_research_groups">My Research Groups</a></li>
<?php
}
?>
									<li><a href="/export_builder">Export Builder</a></li>
									<li><a href="/my_exports">My Exports</a></li>
<?php
if($showcollaborationsxxx){
?>
									<li><a href="/my_collaborations">My Collaborations</a></li>
<?php
}
?>
									<li><a href="/load_shapefile">Load Shapefile</a></li>
									<li><a href="/load_geopackage">Load GeoPackage</a></li>
									<li><a href="/TemplateWizard/">Field Template Wizard</a></li>
<?php
if($showfieldproject){
?>
									<li><a href="/field_project_wizard">Field Project Wizard</a></li>
<?php
}
?>
<?php
if($showfieldcamp){
?>
									<li><a href="/field_camp_wizard">Field Camp Wizard</a></li>
<?php
}
?>
									<li><a href="/geotiff">My Maps</a></li>
									<!--<li><a href="/my_jwts">My JWTs</a></li>-->
									<li><a href="/versioning">Versioning</a></li>






<?php
if($showdois){
?>
									<li><a href="/my_dois">My DOIs</a></li>
<?php
}

if($showinstrumentmenuqqq){
?>
									<li><a href="/instrumentcatalog">My Instruments</a></li>
<?php
}

//if($showadminmenu){
if(in_array($userpkey, array(3, 7217))){
?>
									<li><a href="/micromessage_editor">Micro Startup Message</a></li>
									<li><a href="/events_admin">Events Admin</a></li>
									<li><a href="/publications_admin">Publications Admin</a></li>
<?php
}
if($_SESSION['userpkey']=="3"){
?>
									<li><a href="/microErrorReports">Micro Error Reports</a></li>
									<li><a href="/admin_merge_prefs">Project Merge Prefs</a></li>
									<li><a href="/admin_transfers">Project Transfers</a></li>
<?php
}
?>






<?php
if(in_array($userpkey, array(3, 7217))){
?>
									<li><a href="/mailusers">Strabo Users List</a></li>
									<li><a href="/manual_upload">Upload Strabo Manuals</a></li>
<?php
}
?>
<?php
if(!$iscampaccount){
?>
									<li><a href="/change_password">Change Password</a></li>
									<li><a href="/change_email">Change Email</a></li>
									<li><a href="/delete_account">Delete Account</a></li>
<?php
}
?>
									<li><a href="/logout">Logout</a></li>
								<?php
								}else{
								?>
									<li><a href="/login">Login</a></li>
									<li><a href="/register">Register</a></li>
								<?php
								}
								?>
								</ul>
							</li>

						</ul>
					</nav>
				</header>
