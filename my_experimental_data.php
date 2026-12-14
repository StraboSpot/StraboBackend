<?php
/**
 * File: my_experimental_data.php
 * Description: My StraboExperimental Data: my own projects, then the projects
 *              I reach through a research group, with the options my level
 *              there allows (experimental/lib/exp_access.php).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");
include("prepare_connections.php");

$credentials = $_SESSION['credentials'];
require_once(__DIR__ . '/experimental/lib/exp_access.php');
require_once(__DIR__ . '/researchgroups/lib/rg_web.php');
// Invitations to research groups are answered here too: the email may never arrive
$rgInvites = RgGroups::myInvitations(rg_db($db), (int)$userpkey);
$rgCsrf = rg_token();
$rgResult = rg_take_result(-1);
$experimentalrows = $db->get_results_prepared("SELECT pkey, uuid, name, notes, to_char(modified_timestamp, 'Month DD, YYYY, HH:MI:SS pm TZ') as timestamp, ispublic FROM straboexp.project WHERE userpkey = $1 ORDER BY modified_timestamp DESC", array($userpkey));
$experimentalrows = is_array($experimentalrows) ? $experimentalrows : array();
// The research group each of my own projects sits in (uuid => id, name)
$myGroups = array();
foreach($experimentalrows as $er){
	$grp = RgProjects::groupOf(exp_access_db($db), 'experimental', $er->uuid);
	if($grp !== null) $myGroups[$er->uuid] = $grp;
}
// Projects of other people that I reach through a research group
$groupProjectRows = exp_access_group_projects($db, $userpkey, "p.pkey, p.uuid, p.name, p.notes, to_char(p.modified_timestamp, 'Month DD, YYYY, HH:MI:SS pm TZ') as timestamp, p.ispublic, p.userpkey");
$experimentalrows = array_merge($experimentalrows, $groupProjectRows);
$total=0;

include("adminkeys.php");

$username = $_SESSION['username'];
$apptoken = $uuid = $uuid->v4();
$db->get_var("DELETE from apptokens WHERE created_on < NOW() - INTERVAL '24 hours'");
$db->prepare_query("INSERT INTO apptokens (uuid, email) VALUES ($1, $2)", array($apptoken, $username));
$tokencreds = base64_encode($username."*****".$apptoken);

include("includes/mheader.php");

?>

<style>
.rgResult { padding:10px 14px; margin-bottom:20px; border:1px solid #2e7d32; }
.rgResult.bad { border-color:#c0392b; }
.rgForm { margin:0; }
.rgInvites { margin-bottom:2em; }
.expGroupLine { margin:-0.6em 0 0.9em 0; opacity:0.8; font-size:0.9em; }
</style>

<script type='text/javascript'>

	function  projectExperimentalPub(projectid){
		if(document.getElementById('switch_'+projectid).checked){
			console.log("https://strabospot.org/experimental/api/project_public.php?projectid="+projectid+"&state=public");
			$.get("/experimental/api/project_public.php?projectid="+projectid+"&state=public");
		}else{
			console.log("https://strabospot.org/experimental/api/project_public.php?projectid="+projectid+"&state=private");
			$.get("/experimental/api/project_public.php?projectid="+projectid+"&state=private");
		}
	}

	function doExperimentalProjectDownload(pid, projectname, puuid){
		var selected = $('#edl-'+pid).find(":selected").val();
		$('#edl-'+pid).find(":selected").prop('selected', false);

		switch(selected){
			case "newexperiment":
				window.location='/experimental/add_experiment?ppk='+pid;
				break;
			case "overview":
				window.open('/experimental/overview_project.php?u='+puuid+'&from=mydata', '_blank');
				break;
			case "delete":
				if (confirm("Are you sure you want to delete project "+projectname+"?") == true) {
					window.location='/experimental/delete_project?ppk='+pid;
				}
				break;
			case "edit":
				window.location='/experimental/edit_project?ppk='+pid;
				break;
			case "download":
				window.location='/experimental/download_project.php?u='+puuid;
				break;
			case "json":
				javascript:alert('Coming Soon...');
				break;
			case "plot":
				javascript:alert('Coming Soon...');
				break;
			case "doi":
				window.location='/publish_doi?p='+pid+'&t=e';
				break;
			case "landing":
				window.location='/experimental/landing_redirect?ppk='+pid;
				break;
		}

	}

	function doExperimentalExperimentDownload(pkey, experimentname, euuid){
		var selected = $('#exp-'+pkey).find(":selected").val();
		$('#exp-'+pkey).find(":selected").prop('selected', false);

		switch(selected){
			case "view":
				window.location='/experimental/view_experiment?e='+pkey;
				break;
			case "edit":
				window.location='/experimental/edit_experiment?e='+pkey;
				break;
			case "overview":
				window.open('/experimental/overview_experiment.php?u='+euuid+'&from=mydata', '_blank');
				break;
			case "download":
				window.location='/experimental/download_experiment.php?u='+euuid;
				break;
			case "delete":
				if (confirm("Are you sure you want to delete experiment "+experimentname+"?") == true) {
					window.location='/experimental/delete_experiment?e='+pkey;
				}
				break;
		}
	}

</script>

			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>My StraboExperimental Data</h2>

						</header>
							<div style="text-align:center;"><a href="experimental/add_project">(Add Project)</a></div>
							<section id="content">

<?php if ($rgResult !== null) { ?>
			<div class="rgResult<?php echo $rgResult['ok'] ? '' : ' bad'?>"><?php echo htmlspecialchars($rgResult['text'])?></div>
<?php } ?>
<?php if (count($rgInvites) > 0) { ?>
			<div class="rgInvites">
<?php rg_invitations_block($rgInvites, $rgCsrf, 'experimental'); ?>
				<div style="opacity:0.75;font-size:0.9em;">Once you accept, the group's projects are listed on this page. Your invitations and groups are also under <a href="/my_research_groups">My Research Groups</a>.</div>
			</div>
<?php } ?>
<?php
if(empty($experimentalrows)){
	?>
		<div style="text-align:center;margin-bottom:<?php echo count($rgInvites) > 0 ? '200' : '500'?>px;">No Projects found.<br>Click <a href="/experimental/add_project">here</a> to add project.</div>
	<?php
}else{

		foreach($experimentalrows as $er){

			if($er->ispublic == "t"){
				$checked = " checked";
			}else{
				$checked = "";
			}

			$projectname = addslashes($er->name);
			$pkey = $er->pkey;
			$modified_timestamp = $er->timestamp;

			// What I may do here: my own project, or my level in its research group
			$viaGroup = isset($er->rg_role);
			$myRole = $viaGroup ? $er->rg_role : 'owner';
			$canAdd = $myRole !== 'viewer';
			$roleLabels = array('editor' => 'Editor', 'contributor' => 'Contributor', 'viewer' => 'Viewer');

?>

								<!-- foreach project -->
								<section>
									<h3><?php echo $er->name?></h3>
<?php if($viaGroup){ ?>
									<div class="expGroupLine">Research group: <a href="/research_group?g=<?php echo (int)$er->rg_group_id?>"><?php echo htmlspecialchars($er->rg_group_name)?></a> &middot; Owner: <?php echo htmlspecialchars(exp_access_person($db, $er->userpkey))?> &middot; Your role: <?php echo $roleLabels[$myRole]?></div>
<?php }elseif(isset($myGroups[$er->uuid])){ ?>
									<div class="expGroupLine">Shared with the research group <a href="/research_group?g=<?php echo (int)$myGroups[$er->uuid]['id']?>"><?php echo htmlspecialchars($myGroups[$er->uuid]['name'])?></a></div>
<?php } ?>
									<div style="margin-top:-5px" class="myDataTable">
										<ul class="actions MyDataUL">
											<li>Last Modified: <?php echo $modified_timestamp?></li>
											<li>
												<select class="myDataSelect" id="edl-<?php echo $er->pkey?>" onChange="doExperimentalProjectDownload(<?php echo $er->pkey?>,'<?php echo $projectname?>','<?php echo $er->uuid?>');">
													<option value=""  style="display:none">Options...</option>
<?php if($canAdd){ ?>
													<option value="newexperiment">Add Experiment</option>
<?php } ?>
													<option value="overview">Overview</option>
													<?php 
													///<option value="landing">Landing Page</option> Let's hide this one for now per conversation with Claire 20260729
													?>
<?php if(!$viaGroup){ ?>
													<option value="edit">Edit Project</option>
<?php } ?>
													<option value="download">Download Project</option>
<?php if(!$viaGroup){ ?>
													<option value="delete">Delete Project</option>
													<!--
													<option value="json">Project JSON</option>
													<option value="plot">Plot Data</option>
													-->
													<option value="doi">Get DOI</option>
<?php } ?>
												</select>
											</li>
<?php if(!$viaGroup){ ?>
											<li>
												<span>Public? </span><label class="switch"><input type="checkbox" name="switch_<?php echo $pkey?>" id="switch_<?php echo $pkey?>" onclick="projectExperimentalPub(<?php echo $pkey?>)"<?php echo $checked?>><div class="slider sliderFront"></div></label>
											</li>
<?php } ?>
										</ul>
									</div>

								<?php
								$erows = $db->get_results_prepared("SELECT pkey, uuid, id, userpkey, created_by, to_char(modified_timestamp, 'Month DD, YYYY, HH:MI:SS pm TZ') as timestamp, json FROM straboexp.experiment WHERE project_pkey = $1 ORDER BY modified_timestamp DESC", array($pkey));
								// Show who entered each experiment when the project is shared
								$showEnteredBy = $viaGroup || isset($myGroups[$er->uuid]);
								if(!empty($erows)){
								?>
									<div class="table-wrapper">
										<table class="myDataTable">
											<thead>
												<tr>
													<th>&nbsp;</th>
													<th>Experiment&nbsp;ID</th>
													<th>Apparatus&nbsp;Type</th>
													<th class="hideSmall">Test&nbsp;Features</th>
													<th class="hideSmall">Data&nbsp;Entered</th>
<?php if($showEnteredBy){ ?>
													<th class="hideSmall">Entered&nbsp;By</th>
<?php } ?>
													<th class="hideSmall">Last&nbsp;Modified</th>
												</tr>
											</thead>
											<tbody>

											<?php
											foreach($erows as $erow){

												//gather data
												$epkey = $erow->pkey;
												$euuid = $erow->uuid;
												$experiment_id = $erow->id;
												$modified_timestamp = $erow->timestamp;

												// A Contributor changes and deletes only what they entered; a Viewer nothing
												$enteredBy = exp_access_entered_by($erow);
												$canChange = $myRole === 'owner' || $myRole === 'editor' || ($myRole === 'contributor' && $enteredBy === (int)$userpkey);

												//Gather apparatus type, test features, data entered
												$json = json_decode($erow->json);
												$apparatus_type = $json->apparatus->type;
												if($apparatus_type == "") $apparatus_type = "N/A";
												$test_features = $json->experiment->features;
												if($test_features == ""){
													$test_features = "N/A";
												}else{
													$test_features = implode(", ", $test_features);
												}

												//Data Entered
												$data_entered = [];
												if($json->facility != "") $data_entered[] = "Facility";
												if($json->apparatus != "") $data_entered[] = "Apparatus";
												if($json->daq != "") $data_entered[] = "DAQ";
												if($json->sample != "") $data_entered[] = "Sample";
												if($json->experiment != "") $data_entered[] = "Experiment";
												if($json->data != "") $data_entered[] = "Data";

												if(count($data_entered) > 0){
													$data_entered = implode(", ", $data_entered);
												}else{
													$data_entered = "N/A";
												}

											?>

												<!-- foreach dataset -->
												<tr>
													<td>
														<select class="myDataSelect" id="exp-<?php echo $epkey?>" onChange="doExperimentalExperimentDownload(<?php echo $epkey?>,'<?php echo $experiment_id?>','<?php echo $euuid?>');">
															<option value="" style="display:none;">Options...</option>
															<option value="view">View</option>
<?php if($canChange){ ?>
															<option value="edit">Edit</option>
<?php } ?>
															<option value="overview">Overview</option>
															<option value="download">Download</option>
<?php if($canChange){ ?>
															<option value="delete">Delete</option>
<?php } ?>

														</select>
													</td>
													<td nowrap><?php echo $experiment_id?></td>
													<td nowrap><?php echo $apparatus_type?></td>
													<td class="hideSmall"><?php echo $test_features?></td>
													<td class="hideSmall"><?php echo $data_entered?></td>
<?php if($showEnteredBy){ ?>
													<td class="hideSmall" nowrap><?php echo htmlspecialchars($enteredBy === (int)$userpkey ? 'You' : exp_access_person($db, $enteredBy))?></td>
<?php } ?>
													<td class="hideSmall" nowrap><?php echo $modified_timestamp?></td>
												</tr>

											<?php
											}
											?>

											</tbody>
										</table>
									</div>

								<?php
								}else{
								?>
									<div class="padLeft padBottom">No datasets exist for this project.</div>
								<?php
								}
								?>

								</section>

<?php
	}//end foreach project
}
?>

							</section>

					<div class="bottomSpacer"></div>

					</div>
				</div>

<?php
include("includes/mfooter.php");
?>