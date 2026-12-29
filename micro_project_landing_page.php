<?php
/**
 * File: micro_project_landing_page.php
 * Description: Application landing page
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */


session_start();

if($_SESSION['userpkey']!=""){
	$userpkey = $_SESSION['userpkey'];
}else{
	$userpkey = 0;
}

$p = $_GET['p'];
include("prepare_connections.php");
require_once(__DIR__ . '/microdb/lib/sync_guard.php');
require_once(__DIR__ . '/microdb/lib/permalink.php');

$project_row = $db->get_row_prepared("select * from micro_projectmetadata where strabo_id = $1 and " . micro_sync_readable_sql(), array($p, $userpkey));
$project_pkey = ($project_row && $project_row->id != "") ? $project_row->id : "";
// Deleted by its owner (synced projects, v3 17ad): say so, also after the purge
if($project_pkey != "" ? micro_sync_is_deleted($db, (int)$project_pkey) : micro_sync_viewer_deleted($db, 0, '', (string)$p)){
	micro_sync_deleted_page_exit();
}

if($project_pkey != ""){
	// Upload-stable permalink into the tier-agnostic front door; falls back
	// to the legacy pkey form if a slug cannot be minted.
	$murl = micro_permalink_landing_url($db, $project_row);
}

if($project_pkey == ""){
	include("includes/mheader.php");
?>
			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">
						<header class="major">
							<h2>Project Not Found.</h2>
						</header>
					<div class="bottomSpacer"></div>
					</div>
				</div>
<?php
	include("includes/mfooter.php");
	exit();
}

header("Location: $murl");

?>

?>