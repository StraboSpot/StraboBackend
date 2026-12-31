<?php
require_once __DIR__ . '/includes/html_out.php';
/**
 * File: collaborate.php
 * Description: Project Collaborators
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");
include("prepare_connections.php");

$project_id = $_GET['p'] ?? '';
$project_id = preg_replace('/[^a-zA-Z0-9\-]/', '', $project_id);
if($project_id == "") exit("No project id provided.");

$project = $strabo->getProject($project_id);

if($project->Error != "") exit(strabo_h($project->Error));

$project_name = $project->description->project_name;

$rows = $db->get_results_prepared("
	SELECT 	collaborator_user_pkey,
			collaboration_level,
			accepted,
			uuid,
			(SELECT email FROM users WHERE pkey = collaborator_user_pkey) as email
	FROM collaborators
	WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 and disabled = false
	ORDER BY email
", array($project_id, $userpkey));

require_once(__DIR__ . '/researchgroups/lib/RgField.php');
$rgGroup = RgField::groupOf($db, $userpkey, (int)$project_id);

include 'includes/mheader.php';
?>
<script>

function updateCollaborationLevel(uuid){
	console.log(uuid + ' changed');

	var collablevel = $('#collaborationlevel_'+uuid).find(":selected").val();
	console.log("level: " + collablevel);

	$.get("/update_collaboration_level?u="+uuid+"&l="+collablevel);

}

</script>
			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>Project Collaborators</h2>
						</header>
<?php
// One-shot result of the last "Invite Collaborators" submit (invite_collaborators.php).
$inviteResults = $_SESSION['invite_results'] ?? null;
unset($_SESSION['invite_results']);
if(is_array($inviteResults) && (count($inviteResults['invited']) || !empty($inviteResults['updated']) || !empty($inviteResults['errors']))){
?>
						<div class="invite-results" style="margin:0 0 1.5em 0;padding:1em 1.25em;border-radius:6px;background:rgba(255,255,255,0.06);border-left:4px solid #e44c65;font-size:.95em;line-height:1.5;">
<?php if(!empty($inviteResults['invited'])){ ?>
							<div><strong>Invited:</strong></div>
							<ul style="margin:0 0 .5em 1.25em;">
<?php foreach($inviteResults['invited'] as $line){ ?>
								<li><?php echo htmlspecialchars($line, ENT_QUOTES, 'UTF-8')?></li>
<?php } ?>
							</ul>
<?php } if(!empty($inviteResults['updated'])){ ?>
							<div><strong>Updated:</strong></div>
							<ul style="margin:0 0 .5em 1.25em;">
<?php foreach($inviteResults['updated'] as $line){ ?>
								<li><?php echo htmlspecialchars($line, ENT_QUOTES, 'UTF-8')?></li>
<?php } ?>
							</ul>
<?php } if(!empty($inviteResults['errors'])){ ?>
							<div><strong>Not invited:</strong></div>
							<ul style="margin:0 0 0 1.25em;">
<?php foreach($inviteResults['errors'] as $line){ ?>
								<li><?php echo htmlspecialchars($line, ENT_QUOTES, 'UTF-8')?></li>
<?php } ?>
							</ul>
<?php } ?>
						</div>
<?php } ?>

<?php
if($rgGroup !== null){ // its people are managed on the group's page
?>
						<div style="margin:0 0 1.5em 0;padding:1em 1.25em;border-radius:6px;background:rgba(255,255,255,0.06);border-left:4px solid #6cc3b8;">
							<p style="margin:0 0 .8em 0;"><strong><?php echo htmlspecialchars((string)$project_name)?></strong> is in the research group <strong><?php echo htmlspecialchars($rgGroup['name'])?></strong>. Who can work in it, and at which level, is set on the group's page.</p>
							<p style="margin:0 0 1em 0;">While it is in the group it cannot be shared with single people, paused, transferred or deleted. To do that, take it out of the group first.</p>
							<a class="button primary small" href="/research_group?g=<?php echo strabo_h($rgGroup['id'])?>">Open the Group</a>
							<a class="button small" href="/my_field_data">My StraboField Data</a>
						</div>
						<div class="bottomSpacer"></div>
					</div>
				</div>
<?php
	include 'includes/mfooter.php';
	exit();
}

if(!empty($rows)){

?>

<div class="row gtr-uniform gtr-50">

<?php
foreach($rows as $row){
?>
	<div class="col-3 col-12-small">
		<?php echo strabo_h($row->email)?>
	</div>
	<div class="col-3 col-12-small">
		<select name="collaborationlevel_<?php echo strabo_h($row->uuid)?>" onchange="updateCollaborationLevel('<?php echo strabo_js($row->uuid)?>');" id="collaborationlevel_<?php echo strabo_h($row->uuid)?>" class="amyDataSelect">
			<option value="readonly"<?php if($row->collaboration_level=="readonly"){echo " selected";}?>>Read Only</option>
			<option value="edit"<?php if($row->collaboration_level=="edit"){echo " selected";}?>>Edit</option>
		</select>
	</div>
	<div class="col-3 col-12-small">

<?php
if($row->accepted == "t"){
?>

		<div class="button primary fit green">Status: Active</div>

<?php
}else{
?>

		<div class="button primary fit">Status: Pending</div>

<?php
}
?>
	</div>
	<div class="col-3 col-12-small">
		<!--<td style="width:10px;"><a href="delete_collaborator?p=<?php echo strabo_h($project_id)?>&u=<?php echo strabo_h($row->uuid)?>" class="amyDataSelect" onclick="return confirm('Are you sure you want to remove <?php echo strabo_js($row->email)?> from your collaborator list? This user will no longer be able to work on this project.')">X</a></td>-->

		<a href="delete_collaborator?p=<?php echo strabo_h($project_id)?>&u=<?php echo strabo_h($row->uuid)?>" class="button primary fit" onclick="return confirm('Are you sure you want to remove <?php echo strabo_js($row->email)?> from your collaborator list? This user will no longer be able to work on this project.')">Delete</a>

	</div>
	<div class="col-12 col-12-small hideBigNineEighty">
		<hr>
	</div>

<?php
}
?>

</div>

<?php
}else{
?>

		<div class="medHeader" style="padding-top:0px;padding-bottom:20px;text-align:center;">
			No collaborators exist yet for project <?php echo strabo_h($project_name)?>
			<div style="padding-top:30px;">
			</div>

		</div>

<?php
}
?>



		<div class="row aln-center padtop">
			<div class="col-3 col-6-medium col-12-xsmall">
				<ul class="actions stacked">
					<li><a href="invite_collaborators?p=<?php echo strabo_h($project_id)?>" class="button primary fit green">Invite Collaborators</a></li>
				</ul>
			</div>
			<?php if(!empty($rows)){?>
			<div class="col-3 col-6-medium col-12-xsmall">
				<ul class="actions stacked">
					<li><a href="halt_collaboration?p=<?php echo strabo_h($project_id)?>" class="button primary fit" onclick="return confirm('Are you sure you want to stop collaborating on this project?\nCollaborators will no longer be able to work on this project.')">Halt Collaboration</a></li>
				</ul>
			</div>
			<?php } ?>
		</div>

					<div class="bottomSpacer"></div>

					</div>
				</div>

<?php
include 'includes/mfooter.php';

?>