<?php
require_once __DIR__ . '/includes/html_out.php';
/**
 * File: my_experimental_data.php
 * Description: My StraboExperimental Data: my own projects, then the projects
 *              shared with me (as a collaborator or through a research group),
 *              with the options my level there allows (experimental/lib/exp_access.php).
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
// Invitations to single projects, and the result of answering one or leaving
$projectInvites = ExpCollab::myInvitations(rg_db($db), (int)$userpkey);
if($rgResult === null && isset($_SESSION['exp_collab_result'])) $rgResult = $_SESSION['exp_collab_result']['project'] === '' ? $_SESSION['exp_collab_result'] : null;
unset($_SESSION['exp_collab_result']);
$hasInvites = count($rgInvites) + count($projectInvites) > 0;
$experimentalrows = $db->get_results_prepared("SELECT pkey, uuid, name, notes, to_char(modified_timestamp, 'Month DD, YYYY, HH:MI:SS pm TZ') as timestamp, to_char(modified_timestamp, 'Mon DD, YYYY') as day, ispublic FROM straboexp.project WHERE userpkey = $1 ORDER BY modified_timestamp DESC", array($userpkey));
$experimentalrows = is_array($experimentalrows) ? $experimentalrows : array();
// The research group each of my own projects sits in (uuid => id, name)
$myGroups = array();
foreach($experimentalrows as $er){
	$grp = RgProjects::groupOf(exp_access_db($db), 'experimental', $er->uuid);
	if($grp !== null) $myGroups[$er->uuid] = $grp;
}
// How many collaborators each of my own projects has (uuid => active, invited)
// Which of all these projects are a research group's copies (uuid => where from): filled below
require_once(__DIR__ . '/experimental/lib/ExpProjectCopy.php');
$myShares = ExpCollab::counts(exp_access_db($db), $userpkey);
// Projects of other people that are shared with me
$sharedProjectRows = exp_access_shared_projects($db, $userpkey, "p.pkey, p.uuid, p.name, p.notes, to_char(p.modified_timestamp, 'Month DD, YYYY, HH:MI:SS pm TZ') as timestamp, to_char(p.modified_timestamp, 'Mon DD, YYYY') as day, p.ispublic, p.userpkey");
// Other people's projects first, then mine, each under its heading (as on My StraboField Data)
$experimentalrows = array_merge($sharedProjectRows, $experimentalrows);
$origins = ExpProjectCopy::origins(exp_access_db($db), array_map(function($er){ return $er->uuid; }, $experimentalrows));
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
.exHeadText h3 .exBadge { font-size:0.6em; }
/* Collaborative projects stand out by color, as on My StraboField Data: teal = mine and shared, amber = someone else's */
.exBlock.exMineShared { border-left:3px solid #6cc3b8; }
.exBlock.exTheirs { border-left:3px solid #e3b25f; }
.exBadge { display:inline-flex; align-items:center; gap:0.4em; margin-left:0.6em; padding:0.2em 0.75em; border:1px solid #6cc3b8; border-radius:999px; color:#6cc3b8 !important; font-weight:400; letter-spacing:0.04em; line-height:1.4; vertical-align:middle; text-decoration:none; white-space:nowrap; }
.exBadge:hover { background:rgba(108,195,184,0.15); border-bottom-color:#6cc3b8; }
.exTheirs .exBadge { border-color:#e3b25f; color:#e3b25f !important; }
.exTheirs .exBadge:hover { background:rgba(227,178,95,0.15); border-bottom-color:#e3b25f; }
.exBlock .exBadge.exCopy, .exBlock .exBadge.exCopy:hover { border-color:rgba(255,255,255,0.45); color:rgba(255,255,255,0.8) !important; background:none; }
.exGroupHead { margin:0 0 0.8em 0; font-size:1.4em; color:#ffffff; }
.exBlock + .exGroupHead { margin-top:2em; }
.exMeta { font-size:0.9em; color:rgba(255,255,255,0.66); line-height:1.5; }
.exHeadTools { display:flex; align-items:center; gap:1.2em; flex:0 0 auto; }
.exHeadTools .myDataSelect { margin:0; min-width:90px; }
.exPublic { display:flex; align-items:center; gap:0.5em; font-size:0.9em; white-space:nowrap; }
.exPublic .switch { margin:0; }
.exPublic .switch .slider { margin:0 !important; }
/* Experiments: a row each. A wide panel lays them out in columns (the same in every project);
   a narrow one (a phone, a small window) stacks each experiment as its own small block. */
.exList { container-type:inline-size; }
.exRow { display:grid; grid-template-columns:minmax(0, 1fr) auto; gap:0.3em 1em; align-items:center; padding:0.8em 0; border-top:1px solid rgba(255,255,255,0.1); font-size:0.95em; }
.exRowHead { display:none; }
.exCell { min-width:0; }
.exRow .exId { grid-column:1; grid-row:1; font-size:1.05em; overflow-wrap:break-word; }
.exRow .exOpt { grid-column:2; grid-row:1; }
.exRow .exApp, .exRow .exFeat, .exRow .exData, .exRow .exBy, .exRow .exWhen { grid-column:1 / -1; display:flex; gap:0.8em; align-items:baseline; font-size:0.92em; }
.exRow .exCell[data-label]::before { content:attr(data-label); flex:0 0 8em; color:rgba(255,255,255,0.55); font-size:0.9em; }
.exRow .myDataSelect { margin:0; min-width:90px; }
/* Room for two details side by side */
@container (min-width: 520px) {
	.exRow { grid-template-columns:minmax(0, 1fr) minmax(0, 1fr) auto; }
	.exRow .exId { grid-column:1 / 3; }
	.exRow .exOpt { grid-column:3; }
	.exRow .exApp, .exRow .exData, .exRow .exWhen { grid-column:1; }
	.exRow .exFeat, .exRow .exBy { grid-column:2 / -1; }
	.exRow .exApp, .exRow .exFeat { grid-row:2; }
	.exRow .exData, .exRow .exBy { grid-row:3; }
	.exRow .exWhen { grid-row:4; }
}
@container (min-width: 860px) {
	.exRow { grid-template-columns:118px minmax(0, 1fr) 18% 11% 13% 10% 11%; gap:0 1em; padding:0.55em 0.5em; }
	.exRow:nth-child(even) { background:rgba(255,255,255,0.035); }
	.exRowHead { display:grid; border-top:none; padding-bottom:0.4em; font-size:0.8em; text-transform:uppercase; letter-spacing:0.06em; color:rgba(255,255,255,0.6); white-space:nowrap; }
	.exRow .exCell, .exRow .exId, .exRow .exOpt, .exRow .exApp, .exRow .exFeat, .exRow .exData, .exRow .exBy, .exRow .exWhen { grid-column:auto; grid-row:auto; display:block; font-size:1em; }
	.exRow .exCell[data-label]::before { content:none; }
	.exRow .exData, .exRow .exWhen { white-space:nowrap; }
}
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
	.exHeadTools { flex:1 1 100%; justify-content:space-between; }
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
			case "collaborators":
				window.location='/experimental_collaborators?p='+puuid;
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
<?php if (count($projectInvites) > 0) { ?>
			<div class="rgInvites exBlock">
<?php rg_project_invitations_block($projectInvites, $rgCsrf); ?>
				<div style="opacity:0.75;font-size:0.9em;">Once you accept, the project is listed on this page.</div>
			</div>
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
		<div class="exBlock exNote" style="text-align:center;margin-bottom:<?php echo $hasInvites ? '200' : '420'?>px;">You have no projects yet. Use Add Project to make one.</div>
	<?php
}else{

		$headed = '';
		foreach($experimentalrows as $er){

			// Headings only when there are projects of other people to tell apart from mine
			$heading = isset($er->rg_role) ? 'Collaborative Projects' : 'My Projects';
			if(count($sharedProjectRows) > 0 && $heading !== $headed){
				$headed = $heading;
				echo '<h2 class="exGroupHead">' . $heading . '</h2>';
			}

			if($er->ispublic == "t"){
				$checked = " checked";
			}else{
				$checked = "";
			}

			$projectname = $er->name;
			$pkey = $er->pkey;
			$modified_timestamp = $er->timestamp;

			// What I may do here: my own project, or my level in someone else's
			$shared = isset($er->rg_role);
			$myRole = $shared ? $er->rg_role : 'owner';
			$canAdd = $myRole !== 'viewer';
			$roleLabels = array('editor' => 'Editor', 'contributor' => 'Contributor', 'viewer' => 'Viewer');

?>

<?php
								$erows = $db->get_results_prepared("SELECT pkey, uuid, id, userpkey, created_by, to_char(modified_timestamp, 'Month DD, YYYY, HH:MI:SS pm TZ') as timestamp, to_char(modified_timestamp, 'Mon DD, YYYY') as day, json FROM straboexp.experiment WHERE project_pkey = $1 ORDER BY modified_timestamp DESC", array($pkey));
								$erows = is_array($erows) ? $erows : array();
?>
								<!-- foreach project -->
<?php
								// The mark of a collaborative project (a waiting invitation is not one yet)
								$badge = null;
								if($shared){
									$badge = array('Shared with Me', $er->rg_group_id !== null ? '/research_group?g=' . (int)$er->rg_group_id : '/experimental_collaborators?p=' . urlencode($er->uuid),
										'This project belongs to ' . exp_access_person($db, $er->userpkey));
								}elseif(isset($myGroups[$er->uuid])){
									$badge = array('Research Group', '/research_group?g=' . (int)$myGroups[$er->uuid]['id'], 'Your project, shared with the research group ' . $myGroups[$er->uuid]['name']);
								}elseif(isset($myShares[$er->uuid]) && $myShares[$er->uuid]['active'] > 0){
									$n = $myShares[$er->uuid]['active'];
									$badge = array('Collaborating', '/experimental_collaborators?p=' . urlencode($er->uuid), 'Your project, shared with ' . $n . ($n === 1 ? ' collaborator' : ' collaborators'));
								}
?>
								<section class="exBlock<?php echo $badge === null ? '' : ($shared ? ' exTheirs' : ' exMineShared')?>">
									<div class="exHead">
										<div class="exHeadText">
											<h3><?php echo exp_h($er->name)?><?php if($badge !== null){ ?> <a class="exBadge" href="<?php echo strabo_h($badge[1])?>" title="<?php echo exp_h($badge[2])?>"><i class="fas fa-users"></i> <?php echo strabo_h($badge[0])?></a><?php } ?><?php if(isset($origins[$er->uuid])){ ?> <span class="exBadge exCopy" title="<?php echo exp_h($origins[$er->uuid])?>">Group Copy</span><?php } ?></h3>
<?php if(isset($origins[$er->uuid])){ ?>
											<div class="exMeta"><?php echo exp_h($origins[$er->uuid])?></div>
<?php } ?>
											<div class="exMeta"><?php echo count($erows)?> <?php echo count($erows) === 1 ? 'experiment' : 'experiments'?> &middot; <span title="<?php echo exp_h(trim(preg_replace('/\s+/', ' ', $modified_timestamp)))?>">Last modified <?php echo exp_h($er->day)?></span></div>
<?php if($shared){ ?>
											<div class="exMeta"><?php if($er->rg_group_id !== null){ ?>Research group: <a href="/research_group?g=<?php echo (int)$er->rg_group_id?>"><?php echo htmlspecialchars($er->rg_group_name)?></a> &middot; <?php } ?>Owner: <?php echo htmlspecialchars(exp_access_person($db, $er->userpkey))?> &middot; Your role: <?php echo $roleLabels[$myRole]?></div>
<?php }elseif(isset($myGroups[$er->uuid])){ ?>
											<div class="exMeta">Shared with the research group <a href="/research_group?g=<?php echo (int)$myGroups[$er->uuid]['id']?>"><?php echo htmlspecialchars($myGroups[$er->uuid]['name'])?></a></div>
<?php }elseif(isset($myShares[$er->uuid])){ $sh = $myShares[$er->uuid]; $n = $sh['active'] + $sh['invited']; ?>
											<div class="exMeta">Shared with <a href="/experimental_collaborators?p=<?php echo exp_h($er->uuid)?>"><?php echo $n?> <?php echo $n === 1 ? 'collaborator' : 'collaborators'?></a><?php echo $sh['invited'] > 0 ? ' (' . strabo_h($sh['invited']) . ' not accepted yet)' : ''?></div>
<?php } ?>
										</div>
										<div class="exHeadTools">
<?php if(!$shared){ ?>
											<span class="exPublic"><span>Public? </span><label class="switch"><input type="checkbox" name="switch_<?php echo strabo_h($pkey)?>" id="switch_<?php echo strabo_h($pkey)?>" onclick="projectExperimentalPub(<?php echo (int)$pkey?>)"<?php echo $checked?>><div class="slider sliderFront"></div></label></span>
<?php } ?>
												<select class="myDataSelect" id="edl-<?php echo strabo_h($er->pkey)?>" onChange="doExperimentalProjectDownload(<?php echo (int)$er->pkey?>,'<?php echo strabo_js($projectname)?>','<?php echo strabo_js($er->uuid)?>');">
													<option value=""  style="display:none">Options...</option>
<?php if($canAdd){ ?>
													<option value="newexperiment">Add Experiment</option>
<?php } ?>
													<option value="overview">Overview</option>
													<?php 
													///<option value="landing">Landing Page</option> Let's hide this one for now per conversation with Claire 20260729
													?>
<?php if(!$shared){ ?>
													<option value="edit">Edit Project</option>
<?php } ?>
<?php if($shared ? $er->rg_group_id === null : RgPilot::canStart($userpkey)){ ?>
													<option value="collaborators">Collaborators</option>
<?php } ?>
													<option value="download">Download Project</option>
<?php if(!$shared){ ?>
<?php if(isset($myGroups[$er->uuid])){ ?>
													<option value="" disabled>Delete Project (take it out of the group first)</option>
<?php }else{ ?>
													<option value="delete">Delete Project</option>
<?php } ?>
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
									<div class="exList">
										<div class="exRow exRowHead">
											<div class="exCell exOpt">&nbsp;</div>
											<div class="exCell exId">Experiment&nbsp;ID</div>
											<div class="exCell exApp">Apparatus</div>
											<div class="exCell exFeat">Test&nbsp;Features</div>
											<div class="exCell exData">Data&nbsp;Entered</div>
											<div class="exCell exBy">Entered&nbsp;By</div>
											<div class="exCell exWhen">Last&nbsp;Modified</div>
										</div>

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
												<div class="exRow">
													<div class="exCell exOpt">
														<select class="myDataSelect" id="exp-<?php echo strabo_h($epkey)?>" onChange="doExperimentalExperimentDownload(<?php echo (int)$epkey?>,'<?php echo strabo_js($experiment_id)?>','<?php echo strabo_js($euuid)?>');">
															<option value="" style="display:none;">Options...</option>
															<option value="view">View</option>
<?php if($canChange){ ?>
															<option value="edit">Edit</option>
<?php } ?>
															<option value="overview">Overview</option>
															<option value="download">Download</option>
<?php if($canChange && $myRole === 'owner' && $enteredBy !== (int)$userpkey && isset($myGroups[$er->uuid]) && $myGroups[$er->uuid]['owner_pkey'] !== (int)$userpkey){ ?>
															<option value="" disabled>Delete (ask the group's owner)</option>
<?php }elseif($canChange){ ?>
															<option value="delete">Delete</option>
<?php } ?>

														</select>
													</div>
													<div class="exCell exId"><a href="/experimental/view_experiment?e=<?php echo strabo_h($epkey)?>"><?php echo exp_h($experiment_id !== '' && $experiment_id !== null ? $experiment_id : 'Experiment')?></a></div>
													<div class="exCell exApp" data-label="Apparatus"><?php echo $apparatus_type !== '' ? exp_h($apparatus_type) : '<span class="exQuiet">None</span>'?></div>
													<div class="exCell exFeat" data-label="Test features"><?php if(count($features) === 0){ ?><span class="exQuiet">None</span><?php }elseif(count($features) === 1){ echo exp_h($features[0]); }else{ ?><span class="exMore" title="<?php echo exp_h(implode(', ', $features))?>"><?php echo count($features)?> features</span><?php } ?></div>
													<div class="exCell exData" data-label="Data entered"><span class="exParts" title="<?php echo exp_h($partsTitle)?>"><?php foreach($has as $on){ ?><i<?php echo $on ? ' class="on"' : ''?>></i><?php } ?></span><span class="exPartsText"><?php echo count($missing) === 0 ? 'All 6' : (6 - count($missing)) . ' of 6'?></span></div>
													<div class="exCell exBy" data-label="Entered by"><?php echo htmlspecialchars($enteredBy === (int)$userpkey ? 'You' : exp_access_person($db, $enteredBy))?></div>
													<div class="exCell exWhen" data-label="Modified" title="<?php echo exp_h(trim(preg_replace('/\s+/', ' ', $modified_timestamp)))?>"><?php echo exp_h($erow->day)?></div>
												</div>

											<?php
											}
											?>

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