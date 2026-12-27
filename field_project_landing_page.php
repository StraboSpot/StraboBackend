<?php
/**
 * File: field_project_landing_page.php
 * Description: StraboField project page (/fpl/<project id>). Shows every
 *              dataset of the project on one map (StraboFieldProjectDetail/).
 *              For the owner, collaborators, and anyone when it is public.
 *
 *              ?owner=<userpkey>  whose copy of the project (ids repeat)
 *              ?match=<id>,<id>   datasets a search matched: marked and listed
 *                                 first
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */


session_start();

$viewer = (int)($_SESSION['userpkey'] ?? 0);

include("prepare_connections.php");
require_once("StraboFieldProjectDetail/lib/FieldProject.php");

$project_id = (string)($_GET['p'] ?? '');
$wanted = (isset($_GET['owner']) && ctype_digit((string)$_GET['owner'])) ? (int)$_GET['owner'] : 0;
$matched_ids = array_values(array_filter(
	explode(',', is_string($_GET['match'] ?? null) ? $_GET['match'] : ''),
	function ($id) { return preg_match('/^[0-9]{1,18}$/', $id); }));

$owner_pkey = FieldProject::owner($db, $project_id, $viewer, $wanted);
$project = $owner_pkey ? FieldProject::load($neodb, $project_id, $owner_pkey) : null;

include("includes/mheader.php");

if(!$project){
?>
			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">
						<header class="major">
							<h2>Project Not Found.</h2>
						</header>
<?php if(!$viewer){ ?>
						<p style="text-align:center;">If this is a private project of yours, or one you collaborate on, <a href="/login.php?uri=<?php echo rawurlencode($_SERVER['REQUEST_URI'])?>">sign in</a> to open it.</p>
<?php } ?>
					<div class="bottomSpacer"></div>
					</div>
				</div>
<?php
}else{
	include("StraboFieldProjectDetail/view.php");
}

include("includes/mfooter.php");
