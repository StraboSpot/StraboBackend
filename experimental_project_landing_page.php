<?php
require_once __DIR__ . '/includes/html_out.php';
/**
 * File: experimental_project_landing_page.php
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

$p = $_GET['p'] ?? '';
$p = preg_replace('/[^a-zA-Z0-9\-]/', '', $p);
include("prepare_connections.php");

$project_pkey = $db->get_var_prepared("SELECT pkey FROM straboexp.project WHERE uuid=$1 AND (ispublic OR userpkey = $2)",
	array($p, $userpkey));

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

$rows = $db->get_results_prepared("SELECT * FROM straboexp.experiment WHERE project_pkey = $1", array($project_pkey));

if(empty($rows)){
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

if(count($rows ?? array()) == 1){
	$pkey = $rows[0]->pkey;
	header("Location: /experimental/view_experiment?e=".$pkey);
	exit();
}

	include("includes/mheader.php");
?>
			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">
						<header class="major">
							<h2>Select Experiment:</h2>
						</header>
<?php
	// A research group's copy says what it was copied from
	require_once(__DIR__ . '/experimental/lib/ExpProjectCopy.php');
	$origin = ExpProjectCopy::origin($db, $p);
	if($origin !== ''){ ?>
						<p style="text-align:center;"><?php echo htmlspecialchars($origin)?></p>
<?php } ?>

<div class="textRight"><a href="/experimental/download_project.php?u=<?php echo strabo_h($p)?>">Download Project</a></div>

<div class="table-wrapper">
										<table class="myDataTable">
											<thead>
												<tr>
													<th></th>
													<th>Experiment Name</th>
												</tr>
											</thead>
											<tbody>

<?php

foreach($rows as $row){
?>
												<tr>
													<td style="width: 200px;">
														<a href="/experimental/view_experiment?e=<?php echo strabo_h($row->pkey)?>" target="_blank">View</a>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<a href="/experimental/download_experiment.php?u=<?php echo strabo_h($row->uuid)?>">Download</a>
													</td>
													<td>
														<?php echo strabo_h($row->id)?>
													</td>
												</tr>
<?php
}

?>
											</tbody>
										</table>
									</div>

					<div class="bottomSpacer"></div>
					</div>
				</div>
<?php
	include("includes/mfooter.php");

?>