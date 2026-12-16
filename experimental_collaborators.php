<?php
/**
 * File: experimental_collaborators.php
 * Description: Who one StraboExperimental project is shared with directly
 *              (?p=project uuid): the owner invites people (one address or
 *              many pasted), changes their levels and removes them; a
 *              collaborator sees the list and can leave. A project in a
 *              research group is not shared this way: the page says so and
 *              links to the group. Changes go through
 *              experimental_collaborators_action.php.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");
include("prepare_connections.php");
require_once(__DIR__ . '/researchgroups/lib/rg_web.php');
require_once(__DIR__ . '/experimental/lib/ExpCollab.php');

$rgdb = rg_db($db);
$me = (int)$userpkey;
$result = isset($_SESSION['exp_collab_result']) ? $_SESSION['exp_collab_result'] : null;
try {
	$p = ExpCollab::project($rgdb, isset($_GET['p']) && is_string($_GET['p']) ? $_GET['p'] : '', $me);
	if ($p['role'] === 'owner' && !RgPilot::canStart($me)) {
		throw new RgError('forbidden', RgPilot::REFUSAL);
	}
} catch (RgError $e) {
	$_SESSION['exp_collab_result'] = array('ok' => false, 'text' => $e->getMessage(), 'project' => '');
	header('Location: /my_experimental_data');
	exit();
}
unset($_SESSION['exp_collab_result']);
if ($result !== null && $result['project'] !== $p['uuid']) {
	$result = null;
}
$isOwner = $p['role'] === 'owner';
$group = $isOwner ? RgProjects::groupOf($rgdb, 'experimental', $p['uuid']) : null;
$people = ExpCollab::people($rgdb, $p);
$csrf = rg_token();
$stateText = array('active' => 'Active', 'invited' => 'Invited', 'declined' => 'Declined');

include 'includes/mheader.php';
?>

<style>
<?php rg_panel_styles(); ?>
.ecName { margin:0 0 0.2em 0; font-size:1.5em; color:#ffffff; overflow-wrap:anywhere; }
</style>

<!-- Main -->
<div id="main" class="wrapper style1">
	<div class="container">

		<header class="major">
			<h2>Collaborators</h2>
		</header>

		<section id="content">
<?php rg_result_html($result, 'They will still see the invitation on their My StraboExperimental Data page.'); ?>
			<div class="rgBlock">
				<h4 class="ecName"><?php echo htmlspecialchars($p['name'])?></h4>
				<div class="rgHelp">StraboExperimental project &middot; <?php echo $isOwner ? 'You are the owner' : 'Your role: ' . htmlspecialchars(RgGroups::roleLabel($p['role']))?></div>
			</div>

<?php if ($group !== null) { ?>
			<div class="rgBlock">
				<h3>Shared with a research group</h3>
				<p>This project is in the research group <a href="/research_group?g=<?php echo $group['id']?>"><?php echo htmlspecialchars($group['name'])?></a>, so its people are managed there. A project is shared either with a research group or with individual collaborators, not both.</p>
				<p class="rgHelp">To share it with individual people instead, take it out of the group first.</p>
			</div>
<?php } else { ?>
			<div class="rgBlock">
				<h3>People <small><?php echo count($people)?></small></h3>
				<div class="rgPeople<?php echo $isOwner ? ' rgManages' : ''?>">
					<div class="rgPerson rgPersonHead">
						<div class="rgPName">Name</div>
						<div class="rgPEmail">Email</div>
						<div class="rgPRole">Role</div>
						<div class="rgPState">Status</div>
<?php if ($isOwner) { ?>
						<div class="rgPActs">&nbsp;</div>
<?php } ?>
					</div>
<?php foreach ($people as $m) {
	$pkey = (int)$m['user']['pkey'];
	$email = $m['user']['email'];
	$mine = $isOwner && $m['role'] !== 'owner';
?>
					<div class="rgPerson">
						<div class="rgPName"><?php echo htmlspecialchars($m['user']['name'])?><?php echo $pkey === $me ? ' (you)' : ''?></div>
						<div class="rgPEmail"><?php echo htmlspecialchars($email)?></div>
						<div class="rgPRole">
<?php if ($mine && $m['state'] !== 'declined') { ?>
							<form method="post" action="/experimental_collaborators_action" class="rgForm rgAuto">
								<?php echo rg_project_fields($p['uuid'], $csrf)?>
								<input type="hidden" name="action" value="role">
								<input type="hidden" name="pkey" value="<?php echo $pkey?>">
								<select name="role" aria-label="Role of <?php echo htmlspecialchars($m['user']['name'])?>">
<?php foreach (RgGroups::LEVELS as $r) { ?>
									<option value="<?php echo $r?>"<?php echo $r === $m['role'] ? ' selected' : ''?>><?php echo RgGroups::roleLabel($r)?></option>
<?php } ?>
								</select>
							</form>
							<span class="rgSaved" aria-live="polite"></span>
<?php } else { ?>
							<?php echo htmlspecialchars(RgGroups::roleLabel($m['role']))?>

<?php } ?>
						</div>
						<div class="rgPState"><?php echo $m['role'] === 'owner' ? '' : $stateText[$m['state']]?></div>
<?php if ($isOwner) { ?>
						<div class="rgPActs">
<?php if ($mine) { ?>
							<div class="rgActions">
<?php if ($m['state'] !== 'active' && $email !== '') { ?>
								<form method="post" action="/experimental_collaborators_action" class="rgForm">
									<?php echo rg_project_fields($p['uuid'], $csrf)?>
									<input type="hidden" name="action" value="invite">
									<input type="hidden" name="emails" value="<?php echo htmlspecialchars($email)?>">
									<input type="hidden" name="role" value="<?php echo htmlspecialchars($m['role'])?>">
									<button type="submit" class="button small" title="Send this person the invitation email again"><?php echo $m['state'] === 'invited' ? 'Send again' : 'Invite again'?></button>
								</form>
<?php } ?>
<?php
	$ask = $m['state'] === 'active'
		? 'Remove this person from the project? They lose access to it. What they entered stays.'
		: ($m['state'] === 'invited' ? 'Withdraw this invitation?' : 'Clear this declined invitation from the list?');
?>
								<form method="post" action="/experimental_collaborators_action" class="rgForm" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode($ask))?>)">
									<?php echo rg_project_fields($p['uuid'], $csrf)?>
									<input type="hidden" name="action" value="remove">
									<input type="hidden" name="pkey" value="<?php echo $pkey?>">
									<button type="submit" class="button small"><?php echo $m['state'] === 'active' ? 'Remove' : ($m['state'] === 'invited' ? 'Withdraw' : 'Clear')?></button>
								</form>
							</div>
<?php } ?>
						</div>
<?php } ?>
					</div>
<?php } ?>
				</div>
			</div>

<?php if ($isOwner) { ?>
			<div class="rgBlock">
				<h3>Invite people</h3>
				<form method="post" action="/experimental_collaborators_action">
					<?php echo rg_project_fields($p['uuid'], $csrf)?>
					<input type="hidden" name="action" value="invite">
					<label for="ecEmails">Email addresses</label>
					<textarea id="ecEmails" name="emails" placeholder="jane@example.edu, sam@example.edu" required></textarea>
					<p class="rgHelp">One address or many. Separate them with commas, spaces or new lines. Each person needs a StraboSpot account.</p>
					<div class="rgRow">
						<label for="ecRole" style="margin:0;">Role</label>
						<select id="ecRole" name="role">
<?php foreach (array_reverse(RgGroups::LEVELS) as $r) { ?>
							<option value="<?php echo $r?>"<?php echo $r === 'contributor' ? ' selected' : ''?>><?php echo RgGroups::roleLabel($r)?></option>
<?php } ?>
						</select>
						<button type="submit" class="button primary small">Send Invitations</button>
					</div>
					<ul class="rgHelp rgRoles">
						<li>Viewers can only look.</li>
						<li>Contributors add experiments and change or delete the ones they added.</li>
						<li>Editors can change anything in the project's experiments.</li>
					</ul>
					<p class="rgHelp">The project stays yours: only you can rename, publish or delete it. If you share several projects with the same people, a <a href="/my_research_groups">research group</a> saves you inviting them to each one.</p>
				</form>
			</div>
<?php } ?>
<?php } ?>

			<div class="rgActions rgEnd">
				<a href="/my_experimental_data" class="button primary small">Back to My StraboExperimental Data</a>
<?php if (!$isOwner) { ?>
				<form method="post" action="/experimental_collaborators_action" class="rgForm" onsubmit="return confirm('Leave this project? You lose access to it. What you entered stays.')">
					<?php echo rg_project_fields($p['uuid'], $csrf)?>
					<input type="hidden" name="action" value="leave">
					<button type="submit" class="button small">Leave Project</button>
				</form>
<?php } ?>
			</div>
		</section>

	<div class="bottomSpacer"></div>

	</div>
</div>

<?php rg_autosave_script(); ?>

<?php
include 'includes/mfooter.php';
