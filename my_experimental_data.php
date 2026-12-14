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
$experimentalrows = $db->get_results_prepared("SELECT pkey, uuid, name, notes, to_char(modified_timestamp, 'Month DD, YYYY, HH:MI:SS pm TZ') as timestamp, to_char(modified_timestamp, 'Mon DD, YYYY') as day, ispublic FROM straboexp.project WHERE userpkey = $1 ORDER BY modified_timestamp DESC", array($userpkey));
$experimentalrows = is_array($experimentalrows) ? $experimentalrows : array();
// The research group each of my own projects sits in (uuid => id, name)
$myGroups = array();
foreach($experimentalrows as $er){
	$grp = RgProjects::groupOf(exp_access_db($db), 'experimental', $er->uuid);
	if($grp !== null) $myGroups[$er->uuid] = $grp;
}
// Projects of other people that I reach through a research group
$groupProjectRows = exp_access_group_projects($db, $userpkey, "p.pkey, p.uuid, p.name, p.notes, to_char(p.modified_timestamp, 'Month DD, YYYY, HH:MI:SS pm TZ') as timestamp, to_char(p.modified_timestamp, 'Mon DD, YYYY') as day, p.ispublic, p.userpkey");
$experimentalrows = array_merge($experimentalrows, $groupProjectRows);
$total=0;

// Whether a part of an experiment holds anything: a value somewhere inside it
function exp_part_filled($part){
	if(is_object($part) || is_array($part)){
		foreach((array)$part as $v){
			if(exp_part_filled($v)) return true;
		}
		return false;
	}
	return $part !== null && $part !== '' && $part !== false;
}
function exp_h($text){
	return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8', false);
}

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
/* Each project is a panel of its own, as on the Research Group page */
.exBlock { background:rgba(255,255,255,0.04); border:1px solid rgba(255,255,255,0.12); border-radius:6px; padding:1.25em 1.5em; margin-bottom:1.25em; }
.exBlock > :last-child { margin-bottom:0; }
.exTop { display:flex; justify-content:flex-end; margin-bottom:1em; }
.exHead { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:0.6em 1.5em; padding-bottom:0.8em; margin-bottom:0.8em; border-bottom:1px solid rgba(255,255,255,0.12); }
.exHeadText { flex:1 1 20em; min-width:0; }
.exHeadText h3 { margin:0 0 0.15em 0; font-size:1.3em; color:#ffffff; overflow-wrap:anywhere; }
.exMeta { font-size:0.9em; color:rgba(255,255,255,0.66); line-height:1.5; }
.exHeadTools { display:flex; align-items:center; gap:1.2em; flex:0 0 auto; }
.exHeadTools .myDataSelect { margin:0; }
.exPublic { display:flex; align-items:center; gap:0.5em; font-size:0.9em; white-space:nowrap; }
.exPublic .switch { margin:0; }
.exBlock .table-wrapper { margin-bottom:0; }
/* The same columns in the same places in every project */
.exTable { margin-bottom:0; table-layout:fixed; width:100%; }
.exTable th.exOpt { width:118px; }
.exTable th.exApp { width:18%; }
.exTable th.exFeat { width:11%; }
.exTable th.exData { width:12%; }
.exTable th.exBy { width:10%; }
.exTable th.exWhen { width:11%; }
.exTable th { font-size:0.8em; text-transform:uppercase; letter-spacing:0.06em; color:rgba(255,255,255,0.6); font-weight:400; white-space:nowrap; }
.exTable td { vertical-align:middle; font-size:0.95em; }
.exTable td.exOpt { white-space:nowrap; }
.exTable td.exId { overflow-wrap:anywhere; }
.exTable .myDataSelect { margin:0; }
.exQuiet { color:rgba(255,255,255,0.5); }
.exMore { cursor:help; border-bottom:1px dotted rgba(255,255,255,0.4); white-space:nowrap; }
/* Which of the six parts hold data: a filled mark for each one that does */
.exParts { display:inline-flex; gap:3px; vertical-align:middle; cursor:help; }
.exParts i { width:9px; height:9px; border-radius:2px; border:1px solid rgba(255,255,255,0.35); }
.exParts i.on { background:#e44c65; border-color:#e44c65; }
.exPartsText { margin-left:0.5em; font-size:0.9em; color:rgba(255,255,255,0.7); white-space:nowrap; }
.exNote { color:rgba(255,255,255,0.62); font-size:0.95em; }
.rgInvites { margin-bottom:1.25em; }
@media (max-width: 736px) {
	.exBlock { padding:1em 0.8em; }
	.exHeadTools { flex-wrap:wrap; }
}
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
							<section id="content">
								<div class="exTop"><a class="button primary small" href="/experimental/add_project">Add Project</a></div>

<?php if ($rgResult !== null) { ?>
			<div class="rgResult<?php echo $rgResult['ok'] ? '' : ' bad'?>"><?php echo htmlspecialchars($rgResult['text'])?></div>
<?php } ?>
<?php if (count($rgInvites) > 0) { ?>
			<div class="rgInvites exBlock">
<?php rg_invitations_block($rgInvites, $rgCsrf, 'experimental'); ?>
				<div style="opacity:0.75;font-size:0.9em;">Once you accept, the group's projects are listed on this page. Your invitations and groups are also under <a href="/my_research_groups">My Research Groups</a>.</div>
			</div>
<?php } ?>
<?php
if(empty($experimentalrows)){
	?>
		<div class="exBlock exNote" style="text-align:center;margin-bottom:<?php echo count($rgInvites) > 0 ? '200' : '420'?>px;">You have no projects yet. Use Add Project to make one.</div>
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

<?php
								$erows = $db->get_results_prepared("SELECT pkey, uuid, id, userpkey, created_by, to_char(modified_timestamp, 'Month DD, YYYY, HH:MI:SS pm TZ') as timestamp, to_char(modified_timestamp, 'Mon DD, YYYY') as day, json FROM straboexp.experiment WHERE project_pkey = $1 ORDER BY modified_timestamp DESC", array($pkey));
								$erows = is_array($erows) ? $erows : array();
?>
								<!-- foreach project -->
								<section class="exBlock">
									<div class="exHead">
										<div class="exHeadText">
											<h3><?php echo exp_h($er->name)?></h3>
											<div class="exMeta"><?php echo count($erows)?> <?php echo count($erows) === 1 ? 'experiment' : 'experiments'?> &middot; <span title="<?php echo exp_h(trim(preg_replace('/\s+/', ' ', $modified_timestamp)))?>">Last modified <?php echo exp_h($er->day)?></span></div>
<?php if($viaGroup){ ?>
											<div class="exMeta">Research group: <a href="/research_group?g=<?php echo (int)$er->rg_group_id?>"><?php echo htmlspecialchars($er->rg_group_name)?></a> &middot; Owner: <?php echo htmlspecialchars(exp_access_person($db, $er->userpkey))?> &middot; Your role: <?php echo $roleLabels[$myRole]?></div>
<?php }elseif(isset($myGroups[$er->uuid])){ ?>
											<div class="exMeta">Shared with the research group <a href="/research_group?g=<?php echo (int)$myGroups[$er->uuid]['id']?>"><?php echo htmlspecialchars($myGroups[$er->uuid]['name'])?></a></div>
<?php } ?>
										</div>
										<div class="exHeadTools">
<?php if(!$viaGroup){ ?>
											<span class="exPublic"><span>Public? </span><label class="switch"><input type="checkbox" name="switch_<?php echo $pkey?>" id="switch_<?php echo $pkey?>" onclick="projectExperimentalPub(<?php echo $pkey?>)"<?php echo $checked?>><div class="slider sliderFront"></div></label></span>
<?php } ?>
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
										</div>
									</div>

<?php
								if(!empty($erows)){
								?>
									<div class="table-wrapper">
										<table class="myDataTable exTable">
											<thead>
												<tr>
													<th class="exOpt">&nbsp;</th>
													<th>Experiment&nbsp;ID</th>
													<th class="exApp">Apparatus</th>
													<th class="hideSmall exFeat">Test&nbsp;Features</th>
													<th class="hideSmall exData">Data&nbsp;Entered</th>
													<th class="hideSmall exBy">Entered&nbsp;By</th>
													<th class="hideSmall exWhen">Last&nbsp;Modified</th>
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

												// Apparatus, test features (how many, the list on hover), and which of the six parts hold data
												$json = json_decode($erow->json);
												$apparatus_type = isset($json->apparatus->type) ? (string)$json->apparatus->type : '';
												$features = isset($json->experiment->features) && is_array($json->experiment->features) ? array_values(array_filter($json->experiment->features, 'is_string')) : array();
												$parts = array('Facility' => 'facility', 'Apparatus' => 'apparatus', 'DAQ' => 'daq', 'Sample' => 'sample', 'Experiment' => 'experiment', 'Data' => 'data');
												$has = array();
												$missing = array();
												foreach($parts as $label => $key){
													$has[$label] = isset($json->$key) && exp_part_filled($json->$key);
													if(!$has[$label]) $missing[] = $label;
												}
												$partsTitle = count($missing) === 0 ? 'Entered: all six parts' : (count($missing) === 6 ? 'Nothing entered yet' : 'Entered: ' . implode(', ', array_keys(array_filter($has))) . '. Not yet: ' . implode(', ', $missing));

											?>

												<!-- foreach dataset -->
												<tr>
													<td class="exOpt">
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
													<td class="exId"><a href="/experimental/view_experiment?e=<?php echo $epkey?>"><?php echo exp_h($experiment_id !== '' && $experiment_id !== null ? $experiment_id : 'Experiment')?></a></td>
													<td><?php echo $apparatus_type !== '' ? exp_h($apparatus_type) : '<span class="exQuiet">None</span>'?></td>
													<td class="hideSmall"><?php if(count($features) === 0){ ?><span class="exQuiet">None</span><?php }elseif(count($features) === 1){ echo exp_h($features[0]); }else{ ?><span class="exMore" title="<?php echo exp_h(implode(', ', $features))?>"><?php echo count($features)?> features</span><?php } ?></td>
													<td class="hideSmall" nowrap><span class="exParts" title="<?php echo exp_h($partsTitle)?>"><?php foreach($has as $on){ ?><i<?php echo $on ? ' class="on"' : ''?>></i><?php } ?></span><span class="exPartsText"><?php echo count($missing) === 0 ? 'All 6' : (6 - count($missing)) . ' of 6'?></span></td>
													<td class="hideSmall"><?php echo htmlspecialchars($enteredBy === (int)$userpkey ? 'You' : exp_access_person($db, $enteredBy))?></td>
													<td class="hideSmall" nowrap title="<?php echo exp_h(trim(preg_replace('/\s+/', ' ', $modified_timestamp)))?>"><?php echo exp_h($erow->day)?></td>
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
									<div class="exNote">No experiments yet.<?php echo $canAdd ? ' Choose Add Experiment under Options.' : ''?></div>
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