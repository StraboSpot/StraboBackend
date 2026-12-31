<?php
require_once __DIR__ . '/includes/html_out.php';
/**
 * File: my_micro_data.php
 * Description: Personal Strabo Micro data dashboard and project listing
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");
include("prepare_connections.php");
require_once(__DIR__ . '/microdb/lib/permalink.php');
require_once(__DIR__ . '/microdb/lib/sync_guard.php');
require_once(__DIR__ . '/microdb/lib/micro_members_web.php');

$credentials = $_SESSION['credentials'];
$microrows = $db->get_results_prepared("SELECT id, strabo_id, name, to_char(uploaddate, 'Month DD, YYYY, HH:MI:SS pm TZ') as uploaddate, ispublic, projectjson, sync_format FROM micro_projectmetadata WHERE userpkey = $1 AND " . micro_sync_visible_sql() . " ORDER BY micro_projectmetadata.uploaddate DESC NULLS LAST, id DESC", array($userpkey));
$total=0;

// Collaboration invitations (synced projects); a problem here never hides the page
$microInvites = array();
try {
	$microInvites = MsMembers::invitationsFor(micro_members_db($db), (int)$userpkey);
} catch (Throwable $e) {
	error_log('my_micro_data invitations: ' . $e->getMessage());
}
$microInviteResult = isset($_SESSION['micro_invite_result']) ? $_SESSION['micro_invite_result'] : null;
unset($_SESSION['micro_invite_result']);

// Research groups: waiting invitations, other people's projects I am in (invited,
// or through a group), the group each of my own projects is in, and which are group copies
$rgInvites = array();
$rgProjects = array();
$rgOrigins = array();
$rgOf = array();
$rgResult = null;
try {
	require_once(__DIR__ . '/researchgroups/lib/rg_web.php');
	require_once(__DIR__ . '/experimental/lib/ExpProjectCopy.php');
	$rgdb = rg_db($db);
	$rgInvites = RgGroups::myInvitations($rgdb, (int)$userpkey);
	$rgResult = rg_take_result(-1);
	$rgProjects = RgMicro::sharedWith($rgdb, (int)$userpkey);
	foreach ((array)$microrows as $mr) {
		$grp = MsGroups::groupOf($rgdb, (int)$mr->id);
		if ($grp !== null) $rgOf[(int)$mr->id] = $grp;
	}
	$rgOrigins = ExpProjectCopy::origins($rgdb, array_merge(array_map(function($mr){ return $mr->id; }, (array)$microrows), array_column($rgProjects, 'id')), 'micro');
} catch (Throwable $e) {
	error_log('my_micro_data research groups: ' . $e->getMessage());
}

// Synced projects deleted from StraboSpot that can still be restored (v3 17ad)
$microDeleted = array();
try {
	$microDeleted = MsDelete::restorableFor(micro_members_db($db), (int)$userpkey);
} catch (Throwable $e) {
	error_log('my_micro_data deleted projects: ' . $e->getMessage());
}
$microDeleteResult = isset($_SESSION['micro_delete_result']) ? $_SESSION['micro_delete_result'] : null;
unset($_SESSION['micro_delete_result']);
if (empty($_SESSION['micro_delete_token'])) {
	$_SESSION['micro_delete_token'] = bin2hex(random_bytes(16));
}

include("adminkeys.php");

$username = $_SESSION['username'];
$apptoken = $uuid = $uuid->v4();
$db->get_var("DELETE from apptokens WHERE created_on < NOW() - INTERVAL '24 hours'");
$db->prepare_query("INSERT INTO apptokens (uuid, email) VALUES ($1, $2)", array($apptoken, $username));
$tokencreds = base64_encode($username."*****".$apptoken);

include("includes/mheader.php");

?>

<script type='text/javascript'>
	function  projectMicroPub(projectid){
		if(document.getElementById('switch_'+projectid).checked){
			console.log("https://strabospot.org/micro_project_public?projectid="+projectid+"&state=public");
			$.get("/micro_project_public?projectid="+projectid+"&state=public");
		}else{
			console.log("https://strabospot.org/micro_project_public?projectid="+projectid+"&state=private");
			$.get("/micro_project_public?projectid="+projectid+"&state=private");
		}
	}

	function doMicroProjectDownload(pkey, projectname, murl, pid){

		var selected = $('#mdl-'+pkey).find(":selected").val();
		$('#mdl-'+pkey).find(":selected").prop('selected', false);
		switch(selected){
			case "view":
				window.open(murl, '_blank');
				break;
			case "download":
				window.location='/download_micro_file?project_id='+pkey;
				break;
			case "share":
				window.location='/share_micro_file?project_id='+pkey;
				break;
			case "doi":
				window.location='/publish_doi?p='+pkey+'&t=m';
				break;
			case "collaborators":
				window.location='/micro_collaborators?project_id='+pkey;
				break;
			case "history":
				// Synced projects: who changed what, and the project as of a date (v3 17ae)
				window.location='/micro_history?project_id='+pkey;
				break;
			case "deletesynced":
				// Synced projects: the confirmation page names who else has it (v3 17ac)
				window.location='/micro_delete?project_id='+pkey;
				break;
			case "delete":
				if (confirm("Are you sure you want to delete project "+projectname+"?") == true) {
					window.location='/delete_micrograph_project?project_id='+pid;
				}
				break;
		}

	}
</script>

			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>My StraboMicro Data</h2>
						</header>

							<section id="content">

<?php
if($microDeleteResult !== null){
	?>
		<div style="border:1px solid <?php echo $microDeleteResult['ok'] ? '#2e7d32' : '#c0392b'?>;padding:10px 14px;margin-bottom:20px;"><?php echo htmlspecialchars($microDeleteResult['text'])?></div>
	<?php
}
if($microInviteResult !== null){
	?>
		<div style="border:1px solid <?php echo $microInviteResult['ok'] ? '#2e7d32' : '#c0392b'?>;padding:10px 14px;margin-bottom:20px;"><?php echo htmlspecialchars($microInviteResult['text'])?></div>
	<?php
}
if($rgResult !== null){
	?>
		<div style="border:1px solid <?php echo $rgResult['ok'] ? '#2e7d32' : '#c0392b'?>;padding:10px 14px;margin-bottom:20px;"><?php echo htmlspecialchars($rgResult['text'])?></div>
	<?php
}
if(!empty($rgInvites)){
	rg_invitations_block($rgInvites, rg_token(), 'micro');
	?>
		<div style="padding-bottom:40px;"></div>
	<?php
}
if(!empty($microInvites)){
	?>
		<div>You have been invited to collaborate on the following StraboMicro projects:</div>
		<div class="table-wrapper">
			<table class="myDataTable">
				<thead>
					<tr>
						<th>Project</th>
						<th class="hideSmall">Role</th>
						<th class="hideSmall">Invited by</th>
						<th></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
<?php
	foreach($microInvites as $inv){
		$by = $inv['invitedBy'] !== null ? $inv['invitedBy']['name'] . (isset($inv['invitedBy']['email']) ? ' (' . $inv['invitedBy']['email'] . ')' : '') : '';
?>
					<tr>
						<td><?php echo htmlspecialchars($inv['name'])?></td>
						<td class="hideSmall"><?php echo htmlspecialchars(micro_role_label($inv['role']))?></td>
						<td class="hideSmall"><?php echo htmlspecialchars($by)?></td>
						<td>
							<form method="post" action="/micro_invitation" style="margin:0;">
								<input type="hidden" name="pid" value="<?php echo (int)$inv['pid']?>">
								<input type="hidden" name="token" value="<?php echo htmlspecialchars((string)$inv['token'])?>">
								<button type="submit" name="action" value="accept" class="button primary fit small">Accept</button>
							</form>
						</td>
						<td>
							<form method="post" action="/micro_invitation" style="margin:0;">
								<input type="hidden" name="pid" value="<?php echo (int)$inv['pid']?>">
								<input type="hidden" name="token" value="<?php echo htmlspecialchars((string)$inv['token'])?>">
								<button type="submit" name="action" value="decline" class="button fit small">Decline</button>
							</form>
						</td>
					</tr>
<?php
	}
?>
				</tbody>
			</table>
		</div>
		<div style="padding-bottom:40px;"></div>
	<?php
}
if(isset($_GET['deleteblocked'])){
	?>
		<div style="border:1px solid #c0392b;padding:10px 14px;margin-bottom:20px;">This project is shared with other people or in a research group, so it cannot be deleted here.</div>
	<?php
}
if(!empty($rgProjects)){
	?>
								<header><h2 style="font-size:1.6em;margin:0 0 0.6em 0;">Shared with me</h2></header>
<?php
	foreach($rgProjects as $rp){
		$rpid = (int)$rp['id'];
?>
								<section>
									<h3><?php echo htmlspecialchars($rp['name'])?></h3>
									<div style="margin-top:-5px;margin-bottom:8px;">
<?php if($rp['group_id'] !== null){ ?>
										Research group: <a href="/research_group?g=<?php echo (int)$rp['group_id']?>"><?php echo htmlspecialchars($rp['group_name'])?></a> &middot;
<?php } ?>
										Owner: <?php echo htmlspecialchars($rp['owner']['name'])?>
										&middot; Your role: <?php echo htmlspecialchars(micro_role_label($rp['role']))?>
										<br>Last Changed: <?php echo htmlspecialchars(trim(preg_replace('/\s+/', ' ', (string)$rp['changed_on'])))?>
<?php if(isset($rgOrigins[$rpid])){ ?>
										<br><?php echo htmlspecialchars($rgOrigins[$rpid])?>
<?php } ?>
									</div>
									<div class="table-wrapper">
		<div class="strabotable" style="margin-left:0px;margin-top:3px;">
			<table>
				<tr>
					<td style="width:300px;">&nbsp;</td>
					<td>Num Micrographs</td>
					<td>Num Spots</td>
				</tr>
				<tr>
					<td nowrap>
						<select class="myDataSelect" id="mdl-<?php echo $rpid?>" onChange="doMicroProjectDownload(<?php echo $rpid?>, '', '/microproject?id=<?php echo $rpid?>', '');">
							<option value=""  style="display:none">Options...</option>
<?php if($rp['built']){ ?>
							<option value="view">View</option>
							<option value="download">Download</option>
<?php } ?>
							<option value="collaborators">Collaborators</option>
							<option value="history">History</option>
						</select>
					</td>
					<td><?php echo (int)$rp['micrographs']?></td>
					<td><?php echo (int)$rp['spots']?></td>
				</tr>
			</table>
		</div>
									</div>
								</section>
<?php
	}
	if(!empty($microrows)){
	?>
								<header><h2 style="font-size:1.6em;margin:0 0 0.6em 0;">My projects</h2></header>
	<?php
	}
}
if(empty($microrows) && !empty($rgProjects)){
	// Only other people's projects: listed above
}elseif(empty($microrows)){
	?>
		<div style="text-align:center;margin-bottom:500px;">No Projects found.</div>
	<?php
}else{

	foreach($microrows as $mr){

		if($mr->ispublic == "t"){
			$checked = " checked";
		}else{
			$checked = "";
		}

		$projectname = $mr->name;
		$projectid = $mr->id;
		$strabo_id = $mr->strabo_id;

		$micrographcount = 0;
		$spotcount = 0;

		$pdata = json_decode($mr->projectjson);
		foreach($pdata->datasets as $d){
			foreach($d->samples as $s){
				foreach($s->micrographs as $m){
					$micrographcount++;
					foreach($m->spots as $sp){
						$spotcount++;
					}
				}
			}
		}

		// Upload-stable permalink into the tier-agnostic front door; the old
		// tier-picked pkey URLs remain as fallback if a slug cannot be minted.
		$mslug = micro_permalink_get_or_create($db, $mr->strabo_id, (int)$userpkey);
		if($mslug !== null){
			$murl = "microproject?m=$mslug";
		}elseif(is_dir("straboMicroFiles/$projectid/webImages")){
			$murl = "straboMicroView/view?p=$projectid";
		}else{
			$murl = "microproject?id=$projectid";
		}

?>

								<!-- foreach project -->
								<section>
									<h3><?php echo strabo_h($mr->name)?></h3>
<?php if(isset($rgOf[(int)$projectid]) || isset($rgOrigins[$projectid])){ ?>
									<div style="margin-top:-5px;margin-bottom:12px;">
<?php if(isset($rgOf[(int)$projectid])){ ?>
										Shared with the research group <a href="/research_group?g=<?php echo (int)$rgOf[(int)$projectid]['id']?>"><?php echo htmlspecialchars($rgOf[(int)$projectid]['name'])?></a><br>
<?php } ?>
<?php if(isset($rgOrigins[$projectid])){ echo htmlspecialchars($rgOrigins[$projectid]); } ?>
									</div>
<?php } ?>
									<div style="margin-top:-5px" class="myDataTable">
										<ul class="actions MyDataUL">
											<li><h3><?php echo $mr->sync_format === 'entity' ? 'Last Changed' : 'Upload Date'?>: <?php echo strabo_h($mr->uploaddate)?></li>
											<li>
												<span>Public? </span><label class="switch"><input type="checkbox" name="switch_<?php echo strabo_h($projectid)?>" id="switch_<?php echo strabo_h($projectid)?>" onclick="projectMicroPub(<?php echo (int)$projectid?>)"<?php echo $checked?>><div class="slider sliderFront"></div></label>
											</li>
										</ul>
									</div>

									<div class="table-wrapper">
		<div class="strabotable" style="margin-left:0px;margin-top:3px;">
			<table>

				<tr>
					<td style="width:300px;">&nbsp;</td>
					<td>Num Micrographs</td>
					<td>Num Spots</td>
				</tr>

				<tr>
					<td nowrap>
						<select class="myDataSelect" id="mdl-<?php echo strabo_h($projectid)?>" onChange="doMicroProjectDownload(<?php echo (int)$projectid?>, '<?php echo strabo_js($projectname)?>', '<?php echo strabo_js($murl)?>', '<?php echo strabo_js($strabo_id)?>');">
							<option value=""  style="display:none">Options...</option>
							<option value="view">View</option>
							<option value="download">Download</option>
							<option value="share">Share</option>
<?php if($mr->sync_format === 'entity'){ ?>
							<option value="collaborators">Collaborators</option>
							<option value="history">History</option>
<?php } ?>
							<option value="doi">Get DOI</option>
<?php if(isset($rgOf[(int)$projectid])){ ?>
							<option value="" disabled>Delete (take it out of the group first)</option>
<?php }else{ ?>
							<option value="<?php echo $mr->sync_format === 'entity' ? 'deletesynced' : 'delete'?>">Delete</option>
<?php } ?>
						</select>
					</td>
					<td><?php echo $micrographcount?></td>
					<td><?php echo $spotcount?></td>
				</tr>

			</table>
		</div>
									</div>

								</section>

<?php
	}//end foreach project
}

if(!empty($microDeleted)){
	?>
		<div style="padding-top:20px;"></div>
		<header>
			<h3>Deleted projects</h3>
		</header>
		<div>These synced projects were deleted from StraboSpot. Each can be restored, with its members, until the date shown; after that it is deleted for good.</div>
		<div style="margin-top:8px;"><strong>A copy you kept on your computer stays separate after a restore.</strong> It does not sync with the restored project. To work in the restored project, open it in StraboMicro with File &gt; Open Remote Project. Turning sync on for the kept copy instead makes a second, unrelated project with the same name.</div>
		<div class="table-wrapper">
			<table class="myDataTable">
				<thead>
					<tr>
						<th>Project</th>
						<th class="hideSmall">Deleted</th>
						<th>Can be restored until</th>
						<th></th>
					</tr>
				</thead>
				<tbody>
<?php
	foreach($microDeleted as $dp){
		$untilTs = strtotime($dp['restorable_until']);
		$daysLeft = max(0, (int)ceil(($untilTs - time()) / 86400));
?>
					<tr>
						<td><?php echo htmlspecialchars((string)$dp['name'])?></td>
						<td class="hideSmall"><?php echo htmlspecialchars(date('F j, Y', strtotime($dp['deleted_at'])))?></td>
						<td><?php echo htmlspecialchars(date('F j, Y', $untilTs))?> (<?php echo $daysLeft === 1 ? '1 day left' : "$daysLeft days left"?>)</td>
						<td>
							<form method="post" action="/micro_delete" style="margin:0;">
								<input type="hidden" name="action" value="restore">
								<input type="hidden" name="pid" value="<?php echo (int)$dp['project_id']?>">
								<input type="hidden" name="token" value="<?php echo htmlspecialchars($_SESSION['micro_delete_token'])?>">
								<button type="submit" class="button primary fit small">Restore</button>
							</form>
						</td>
					</tr>
<?php
	}
?>
				</tbody>
			</table>
		</div>
	<?php
}
?>

							</section>

					<div class="bottomSpacer"></div>

					</div>
				</div>

<?php
include("includes/mfooter.php");
?>