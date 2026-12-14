<?php
/**
 * File: research_group.php
 * Description: One research group (?g=id), open to its active members: the
 *              group's landing page. Its projects first, as cards (owner,
 *              the caller's role, the experiments saved last, Overview and
 *              Add Experiment), then the people in it with their roles. The
 *              owner and managers invite people (one address or many pasted),
 *              change roles, remove people, and add projects they own; a
 *              project's owner sets a member's level on that one project and
 *              takes the project out again; the owner also renames and
 *              deletes the group; anyone else can leave. Changes go through
 *              research_group_action.php.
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
require_once(__DIR__ . '/researchgroups/lib/RgProjects.php');

$gid = isset($_GET['g']) ? (int)$_GET['g'] : 0;
$rgdb = rg_db($db);
$me = (int)$userpkey;
try {
	$g = RgGroups::group($rgdb, $gid, $me);
} catch (RgError $e) {
	// A message meant for this page (for example after being removed) moves to the list
	if (isset($_SESSION['rg_result']) && (int)$_SESSION['rg_result']['gid'] === $gid) {
		$_SESSION['rg_result']['gid'] = 0;
	} else {
		$_SESSION['rg_result'] = array('gid' => 0, 'ok' => false, 'text' => $e->getMessage());
	}
	header('Location: /my_research_groups');
	exit();
}
$members = RgGroups::members($rgdb, $g);
$isOwner = $g['role'] === 'owner';
$manages = RgGroups::manages($g['role']);
$giveable = RgGroups::assignable($g['role']);
$csrf = rg_token();
$result = rg_take_result($gid);
$stateText = array('active' => 'Member', 'invited' => 'Invited', 'declined' => 'Declined');
$projects = RgProjects::listing($rgdb, $g, $me);
$addable = $manages ? RgProjects::addable($rgdb, $me, 'experimental') : array();
$differs = $manages ? RgProjects::exceptionCounts($rgdb, $gid) : array();
// Members whose level a project's owner can set on one project
$levelMembers = array();
foreach ($members as $m) {
	if (in_array($m['role'], RgGroups::LEVELS, true) && $m['state'] !== 'declined') {
		$levelMembers[] = $m;
	}
}
$ownerName = '';
$activeCount = 0;
foreach ($members as $m) {
	if ($m['state'] === 'active') {
		$activeCount++;
	}
	if ($m['role'] === 'owner') {
		$ownerName = (int)$m['user']['pkey'] === $me ? 'You' : $m['user']['name'];
	}
}
$myLevelText = array('owner' => 'Yours', 'editor' => 'Editor', 'contributor' => 'Contributor', 'viewer' => 'Viewer');

include 'includes/mheader.php';
?>

<style>
.rgResult { padding:10px 14px; margin-bottom:20px; border:1px solid #2e7d32; }
.rgResult.bad { border-color:#c0392b; }
.rgResult ul { margin:4px 0 12px 0; }
.rgResult textarea { background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.2); color:inherit; height:5em; }
.rgForm { margin:0; }
.rgActions { display:flex; gap:8px; flex-wrap:wrap; }
.rgBlock { margin-top:2em; }
.rgBlock input[type=text], .rgBlock textarea { background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.2); color:inherit; margin-bottom:1em; }
.rgBlock textarea { height:7em; }
.rgRow { display:flex; gap:12px; align-items:center; flex-wrap:wrap; margin-bottom:1em; }
.rgRow select { width:auto; min-width:12em; }
.rgHelp { opacity:0.75; font-size:0.9em; }
.rgRoles { margin:0 0 1em 1.2em; }
.rgSummary { opacity:0.8; margin-bottom:0; }
.rgFirst { margin-top:1.5em; }
/* One project fills the row, two share it, more become narrow cards; a card lays itself out by its own width */
.rgCards { display:grid; grid-template-columns:repeat(auto-fit, minmax(340px, 1fr)); gap:16px; margin-bottom:1em; }
.rgCard { container-type:inline-size; border:1px solid rgba(255,255,255,0.16); border-radius:6px; background:rgba(255,255,255,0.04); padding:14px 16px; min-width:0; }
.rgCardIn { display:flex; flex-direction:column; height:100%; }
.rgCardMain { display:flex; flex-direction:column; }
.rgCardRecent { flex:1 1 auto; }
.rgCard .rgLevels { margin-left:0; }
.rgCard .rgLevel { gap:4px 12px; padding:0.35em 0; }
.rgCard .rgLevel .rgWho { flex:1 1 100%; min-width:0; font-size:0.9em; opacity:0.85; }
.rgCard .rgLevel form { flex:1 1 100%; min-width:0; }
.rgCard .rgLevel .rgSaved { flex:1 1 100%; text-align:right; }
.rgCard .rgLevel .rgSaved:empty { display:none; }
@container (min-width: 620px) {
	.rgCardIn { display:grid; grid-template-columns:minmax(0, 1fr) minmax(0, 1fr); column-gap:36px; align-items:start; height:auto; }
	.rgCardTop, .rgCardFoot { grid-column:1 / -1; }
	.rgCard .rgCardFoot { flex-direction:row; justify-content:space-between; align-items:flex-start; gap:12px; }
	.rgCard .rgCardFoot > .rgForm { align-self:flex-start; margin-left:auto; }
	.rgCardRecent .rgRecentTitle { margin-top:0.5em; }
	/* Room for the name beside its picker */
	.rgCard .rgLevel { flex-wrap:nowrap; max-width:36em; }
	.rgCard .rgLevel .rgWho { flex:0 0 14em; font-size:1em; opacity:1; }
	.rgCard .rgLevel form { flex:0 1 16em; }
	.rgCard .rgLevel .rgSaved { flex:0 0 auto; text-align:left; }
}
.rgCardTop { display:flex; justify-content:space-between; gap:8px; font-size:0.8em; opacity:0.8; }
.rgKind { text-transform:uppercase; letter-spacing:0.06em; }
.rgCardName { margin:0.35em 0 0.2em 0; font-size:1.2em; line-height:1.3; overflow-wrap:anywhere; }
.rgCardMeta { font-size:0.9em; opacity:0.8; }
.rgRecentTitle { margin-top:0.8em; font-size:0.8em; text-transform:uppercase; letter-spacing:0.06em; opacity:0.65; }
.rgRecent { list-style:none; margin:0.2em 0 0 0; padding:0; font-size:0.9em; }
.rgRecent li { padding:0; overflow-wrap:anywhere; }
.rgRecent li { margin-bottom:0.15em; }
.rgRecent span { opacity:0.7; font-size:0.9em; white-space:nowrap; }
.rgCardActions { display:flex; gap:8px; flex-wrap:wrap; padding-top:0.9em; }
.rgCardActions .button { padding:0 1.1em; }
.rgCard .rgAccess { margin-top:0.8em; font-size:0.95em; }
.rgCard .rgLevel select { min-width:0; width:100%; max-width:100%; box-sizing:border-box; }
/* The foot of a card: what its owner manages, apart from the content above */
.rgCardFoot { display:flex; flex-direction:column; gap:8px; margin-top:1em; padding-top:0.8em; border-top:1px solid rgba(255,255,255,0.12); font-size:0.95em; }
.rgCardFoot .rgAccess { margin-top:0; flex:1 1 auto; min-width:0; }
.rgCardFoot .rgAccess summary { line-height:2.2; }
.rgCardFoot > .rgForm { flex:0 0 auto; align-self:flex-end; }
.rgDiffers { display:block; opacity:0.75; font-size:0.85em; }
.rgAccess summary { cursor:pointer; }
.rgLevels { margin:0.6em 0 0.4em 1.1em; }
.rgLevel { display:flex; align-items:center; gap:12px; flex-wrap:wrap; padding:0.25em 0; }
.rgLevel .rgWho { flex:0 1 14em; min-width:9em; }
.rgLevel select { width:auto; min-width:14em; max-width:100%; }
.rgSaved { font-size:0.85em; opacity:0.85; }
.rgSaved.bad { color:#e57373; opacity:1; }
td .rgSaved { display:block; }
@media (max-width: 736px) {
	.rgForm select { font-size:0.8em; padding:0 1.8em 0 0.5em; min-width:6.5em; }
	.rgForm .button { padding:0 0.8em; }
	td { padding-left:0.3em !important; padding-right:0.3em !important; }
}
</style>

<!-- Main -->
<div id="main" class="wrapper style1">
	<div class="container">

		<header class="major">
			<h2>Research Group</h2>
		</header>

		<section id="content">
			<h3><?php echo htmlspecialchars($g['name'])?></h3>
<?php if ($g['description'] !== '') { ?>
			<p><?php echo nl2br(htmlspecialchars($g['description']))?></p>
<?php } ?>
			<p class="rgSummary">Owner: <?php echo htmlspecialchars($ownerName)?> &middot; <?php echo $activeCount?> <?php echo $activeCount === 1 ? 'member' : 'members'?> &middot; <?php echo count($projects)?> <?php echo count($projects) === 1 ? 'project' : 'projects'?> &middot; Your role: <?php echo htmlspecialchars(RgGroups::roleLabel($g['role']))?></p>
<?php if ($result !== null && isset($result['report'])) {
	$rep = $result['report'];
	$kinds = array('invited' => 'Invited', 'again' => 'Invitation sent again', 'member' => 'Already members');
?>
			<div class="rgResult">
<?php foreach ($kinds as $key => $label) { if (count($rep[$key]) > 0) { ?>
				<strong><?php echo $label?> (<?php echo count($rep[$key])?>)</strong>
				<ul><?php foreach ($rep[$key] as $e) { ?><li><?php echo htmlspecialchars($e)?></li><?php } ?></ul>
<?php } } ?>
<?php if (count($rep['not_emailed']) > 0) { ?>
				<strong>Invited, but the email could not be sent (<?php echo count($rep['not_emailed'])?>)</strong>
				<p>They will still see the invitation on their My Research Groups page.</p>
				<ul><?php foreach ($rep['not_emailed'] as $e) { ?><li><?php echo htmlspecialchars($e)?></li><?php } ?></ul>
<?php } ?>
<?php if (count($rep['no_account']) > 0) { ?>
				<strong>No StraboSpot account (<?php echo count($rep['no_account'])?>)</strong>
				<p>Nothing was sent to these addresses. Ask them to create an account, then paste them here again.</p>
				<textarea readonly aria-label="Addresses with no StraboSpot account"><?php echo htmlspecialchars(implode("\n", $rep['no_account']))?></textarea>
<?php } ?>
<?php if (count($rep['refused']) > 0) { ?>
				<strong>Could not invite (<?php echo count($rep['refused'])?>)</strong>
				<ul><?php foreach ($rep['refused'] as $r) { ?><li><?php echo htmlspecialchars($r[0])?>: <?php echo htmlspecialchars($r[1])?></li><?php } ?></ul>
<?php } ?>
			</div>
<?php } elseif ($result !== null) { ?>
			<div class="rgResult<?php echo $result['ok'] ? '' : ' bad'?>"><?php echo htmlspecialchars($result['text'])?></div>
<?php } ?>
			<div class="rgBlock rgFirst">
				<h3>Projects</h3>
<?php if (count($projects) > 0) { ?>
				<div class="rgCards">
<?php foreach ($projects as $pr) { ?>
					<div class="rgCard">
					<div class="rgCardIn">
						<div class="rgCardTop">
							<span class="rgKind"><?php echo htmlspecialchars(RgProjects::APP_LABEL[$pr['app']])?></span>
							<span class="rgMyRole"><?php echo $pr['mine'] ? 'Your project' : 'You: ' . $myLevelText[$pr['myLevel']]?></span>
						</div>
						<div class="rgCardMain">
						<h4 class="rgCardName"><a href="/experimental/overview_project.php?u=<?php echo htmlspecialchars($pr['projectId'])?>" target="_blank" rel="noopener"><?php echo htmlspecialchars($pr['name'])?></a></h4>
						<div class="rgCardMeta">Owner: <?php echo htmlspecialchars($pr['mine'] ? 'You' : $pr['owner']['name'])?> &middot; <?php echo $pr['itemCount']?> <?php echo $pr['itemCount'] === 1 ? 'experiment' : 'experiments'?></div>
						<div class="rgCardActions">
							<a class="button small" href="/experimental/overview_project.php?u=<?php echo htmlspecialchars($pr['projectId'])?>" target="_blank" rel="noopener">Overview</a>
<?php if ($pr['myLevel'] !== 'viewer') { ?>
							<a class="button small" href="/experimental/add_experiment?ppk=<?php echo $pr['projectKey']?>">Add Experiment</a>
<?php } ?>
						</div>
						</div>
						<div class="rgCardRecent">
<?php if (count($pr['recent']) > 0) { ?>
						<div class="rgRecentTitle">Recently saved</div>
						<ul class="rgRecent">
<?php foreach ($pr['recent'] as $re) { ?>
							<li><a href="/experimental/view_experiment?e=<?php echo $re['pkey']?>"><?php echo htmlspecialchars($re['experimentId'] !== '' ? $re['experimentId'] : 'Experiment')?></a> <span><?php echo htmlspecialchars($re['savedOn'])?>, <?php echo htmlspecialchars($re['savedBy'])?></span></li>
<?php } ?>
						</ul>
<?php } else { ?>
						<div class="rgRecentTitle">No experiments yet</div>
<?php } ?>
						</div>
<?php if ($pr['canRemove'] || ($pr['mine'] && count($levelMembers) > 0)) { ?>
						<div class="rgCardFoot">
<?php if ($pr['mine'] && count($levelMembers) > 0) { ?>
						<details class="rgAccess"<?php echo count($pr['exceptions']) > 0 ? ' open' : ''?>>
							<summary>Who can do what in this project<span data-set-here="<?php echo $pr['id']?>"><?php echo count($pr['exceptions']) > 0 ? ' (' . count($pr['exceptions']) . ' set here)' : ''?></span></summary>
							<div class="rgLevels">
<?php foreach ($levelMembers as $lm) {
	$lpkey = (int)$lm['user']['pkey'];
	$set = isset($pr['exceptions'][$lpkey]) ? $pr['exceptions'][$lpkey] : 'default';
?>
								<div class="rgLevel">
									<span class="rgWho"><?php echo htmlspecialchars($lm['user']['name'])?><?php echo $lm['state'] === 'invited' ? ' (invited)' : ''?></span>
									<form method="post" action="/research_group_action" class="rgForm rgAuto">
										<?php echo rg_form_fields($gid, $csrf)?>
										<input type="hidden" name="action" value="access">
										<input type="hidden" name="gpid" value="<?php echo $pr['id']?>">
										<input type="hidden" name="pkey" value="<?php echo $lpkey?>">
										<select name="access" data-level-of="<?php echo $lpkey?>" aria-label="What <?php echo htmlspecialchars($lm['user']['name'])?> can do in <?php echo htmlspecialchars($pr['name'])?>">
											<option value="default"<?php echo $set === 'default' ? ' selected' : ''?>>Group role (<?php echo RgGroups::roleLabel($lm['role'])?>)</option>
<?php foreach (RgProjects::ACCESS as $a) { ?>
											<option value="<?php echo $a?>"<?php echo $set === $a ? ' selected' : ''?>><?php echo RgProjects::accessLabel($a)?></option>
<?php } ?>
										</select>
									</form>
									<span class="rgSaved" aria-live="polite"></span>
								</div>
<?php } ?>
							</div>
						</details>
<?php } else { ?>
							<span></span>
<?php } ?>
<?php if ($pr['canRemove']) { ?>
							<form method="post" action="/research_group_action" class="rgForm" onsubmit="return confirm('Take this project out of the group? The members lose access to it. The project itself is not changed.')">
								<?php echo rg_form_fields($gid, $csrf)?>
								<input type="hidden" name="action" value="remove_project">
								<input type="hidden" name="gpid" value="<?php echo $pr['id']?>">
								<button type="submit" class="button small" title="The members lose access to it. The project itself is not changed.">Take Out of Group</button>
							</form>
<?php } ?>
						</div>
<?php } ?>
					</div>
					</div>
<?php } ?>
				</div>
				<p class="rgHelp">The group's projects are also listed on each member's <a href="/my_experimental_data">My StraboExperimental Data</a> page, with every experiment in them.</p>
<?php } else { ?>
				<p>There are no projects in this group yet.<?php echo $manages ? '' : ' The group\'s owner and managers add them.'?></p>
<?php } ?>
<?php if ($manages) { ?>
<?php if (count($addable) > 0) { ?>
				<form method="post" action="/research_group_action">
					<?php echo rg_form_fields($gid, $csrf)?>
					<input type="hidden" name="action" value="add_project">
					<input type="hidden" name="app" value="experimental">
					<div class="rgRow">
						<label for="rgProject" style="margin:0;">Add one of my StraboExperimental projects</label>
						<select id="rgProject" name="project_id" required>
							<option value="" selected disabled>Choose a project...</option>
<?php foreach ($addable as $ap) { ?>
							<option value="<?php echo htmlspecialchars($ap['project_id'])?>"><?php echo htmlspecialchars($ap['name'])?></option>
<?php } ?>
						</select>
						<button type="submit" class="button primary small">Add to Group</button>
					</div>
					<p class="rgHelp">The project stays yours. Members work in it at their role in the group, and you can set a different level for one person on one project, or hide it from them.</p>
				</form>
<?php } else { ?>
				<p class="rgHelp">You have no StraboExperimental project to add: each of yours is already in a research group, or you have not made one yet. <a href="/experimental/add_project">Add a project</a></p>
<?php } ?>
<?php } ?>
			</div>

			<div class="rgBlock">
				<h3>People</h3>
<?php if (!$manages) { ?>
				<p class="rgHelp">Only the group's owner and managers can change this list.</p>
<?php } ?>
			<div class="table-wrapper">
				<table class="myDataTable">
					<thead>
						<tr>
							<th>Name</th>
							<th class="hideSmall">Email</th>
							<th>Role</th>
							<th>Status</th>
<?php if ($manages) { ?>
							<th></th>
<?php } ?>
						</tr>
					</thead>
					<tbody>
<?php foreach ($members as $m) {
	$pkey = (int)$m['user']['pkey'];
	$email = $m['user']['email'];
?>
						<tr>
							<td><?php echo htmlspecialchars($m['user']['name'])?><?php echo $pkey === $me ? ' (you)' : ''?></td>
							<td class="hideSmall"><?php echo htmlspecialchars($email)?></td>
							<td>
<?php if (count($m['canChange']) > 0) { ?>
								<form method="post" action="/research_group_action" class="rgForm rgAuto">
									<?php echo rg_form_fields($gid, $csrf)?>
									<input type="hidden" name="action" value="role">
									<input type="hidden" name="pkey" value="<?php echo $pkey?>">
									<select name="role" aria-label="Role of <?php echo htmlspecialchars($m['user']['name'])?>">
<?php foreach ($m['canChange'] as $r) { ?>
										<option value="<?php echo $r?>"<?php echo $r === $m['role'] ? ' selected' : ''?>><?php echo RgGroups::roleLabel($r)?></option>
<?php } ?>
									</select>
								</form>
<?php } else { ?>
								<?php echo htmlspecialchars(RgGroups::roleLabel($m['role']))?>

<?php } ?>
<?php if ($manages) { ?>
								<span class="rgSaved" aria-live="polite"></span>
								<span class="rgDiffers" data-differs="<?php echo $pkey?>"><?php echo isset($differs[$pkey]) ? 'differs on ' . $differs[$pkey] . ($differs[$pkey] === 1 ? ' project' : ' projects') : ''?></span>
<?php } ?>
							</td>
							<td><?php echo htmlspecialchars(isset($stateText[$m['state']]) ? $stateText[$m['state']] : $m['state'])?></td>
<?php if ($manages) { ?>
							<td>
<?php if ($m['canRemove']) { ?>
								<div class="rgActions">
<?php if ($m['state'] !== 'active' && $email !== '' && in_array($m['role'], $giveable, true)) { ?>
									<form method="post" action="/research_group_action" class="rgForm">
										<?php echo rg_form_fields($gid, $csrf)?>
										<input type="hidden" name="action" value="invite">
										<input type="hidden" name="emails" value="<?php echo htmlspecialchars($email)?>">
										<input type="hidden" name="role" value="<?php echo htmlspecialchars($m['role'])?>">
										<button type="submit" class="button small" title="Send this person the invitation email again"><?php echo $m['state'] === 'invited' ? 'Send again' : 'Invite again'?></button>
									</form>
<?php } ?>
<?php
	$removeLabel = $m['state'] === 'active' ? 'Remove' : ($m['state'] === 'invited' ? 'Withdraw' : 'Clear');
	$removeAsk = $m['state'] === 'active'
		? ($m['role'] === 'manager'
			? 'Remove this manager from the group? They lose access to the group\'s projects, and the projects they added leave the group with them.'
			: 'Remove this person from the group? They lose access to the group\'s projects. What they entered stays.')
		: ($m['state'] === 'invited' ? 'Withdraw this invitation?' : 'Clear this declined invitation from the list?');
?>
									<form method="post" action="/research_group_action" class="rgForm" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode($removeAsk))?>)">
										<?php echo rg_form_fields($gid, $csrf)?>
										<input type="hidden" name="action" value="remove">
										<input type="hidden" name="pkey" value="<?php echo $pkey?>">
										<button type="submit" class="button small"><?php echo $removeLabel?></button>
									</form>
								</div>
<?php } ?>
							</td>
<?php } ?>
						</tr>
<?php } ?>
					</tbody>
				</table>
			</div>
			</div>

<?php if ($manages) { ?>
			<div class="rgBlock">
				<h3>Invite people</h3>
				<form method="post" action="/research_group_action">
					<?php echo rg_form_fields($gid, $csrf)?>
					<input type="hidden" name="action" value="invite">
					<label for="rgEmails">Email addresses</label>
					<textarea id="rgEmails" name="emails" placeholder="jane@example.edu, sam@example.edu"></textarea>
					<p class="rgHelp">One address or many, up to 100 at a time. Separate them with commas, spaces or new lines, or paste a list from an email or a column from a spreadsheet. Each person needs a StraboSpot account.</p>
					<div class="rgRow">
						<label for="rgRole" style="margin:0;">Role</label>
						<select id="rgRole" name="role">
<?php foreach (array_reverse($giveable) as $r) { ?>
							<option value="<?php echo $r?>"<?php echo $r === 'contributor' ? ' selected' : ''?>><?php echo RgGroups::roleLabel($r)?></option>
<?php } ?>
						</select>
						<button type="submit" class="button primary small">Send Invitations</button>
					</div>
					<p class="rgHelp">The role applies to every project in the group:</p>
					<ul class="rgHelp rgRoles">
						<li>Viewers can only look.</li>
						<li>Contributors add anything and change or delete what they added.</li>
						<li>Editors can change anything.</li>
<?php if ($isOwner) { ?>
						<li>Managers can change anything, add their own projects to the group, and invite and remove people. A manager's projects leave the group with them, so students should be Contributors or Editors.</li>
<?php } ?>
					</ul>
				</form>
			</div>
<?php } ?>

<?php if ($isOwner) { ?>
			<div class="rgBlock">
				<h3>Group settings</h3>
				<form method="post" action="/research_group_action">
					<?php echo rg_form_fields($gid, $csrf)?>
					<input type="hidden" name="action" value="rename">
					<label for="rgName">Name</label>
					<input type="text" id="rgName" name="name" maxlength="<?php echo RgGroups::NAME_MAX?>" value="<?php echo htmlspecialchars($g['name'])?>" required>
					<label for="rgDescription">Description (optional)</label>
					<textarea id="rgDescription" name="description" maxlength="<?php echo RgGroups::DESCRIPTION_MAX?>"><?php echo htmlspecialchars($g['description'])?></textarea>
					<button type="submit" class="button small">Save</button>
				</form>
			</div>
<?php } ?>

			<div class="rgBlock rgActions">
				<a href="/my_research_groups" class="button primary small">Back to My Research Groups</a>
<?php if ($isOwner) { ?>
				<form method="post" action="/research_group_action" class="rgForm" onsubmit="return confirm('Delete this research group? Its members lose access to each other\'s projects. The projects themselves are not deleted.')">
					<?php echo rg_form_fields($gid, $csrf)?>
					<input type="hidden" name="action" value="delete">
					<button type="submit" class="button small">Delete Group</button>
				</form>
<?php } else { ?>
				<form method="post" action="/research_group_action" class="rgForm" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode($g['role'] === 'manager'
					? 'Leave this research group? You lose access to its projects, and the projects you added leave the group with you.'
					: 'Leave this research group? You lose access to its projects. What you entered stays.'))?>)">
					<?php echo rg_form_fields($gid, $csrf)?>
					<input type="hidden" name="action" value="leave">
					<button type="submit" class="button small">Leave Group</button>
				</form>
<?php } ?>
			</div>
		</section>

	<div class="bottomSpacer"></div>

	</div>
</div>

<script>
// The role and level pickers save in place: no reload, the page stays where it is.
(function () {
	function note(form, text, bad) {
		var box = form.parentNode.querySelector('.rgSaved');
		if (!box) { return; }
		box.textContent = text;
		box.classList.toggle('bad', !!bad);
		clearTimeout(box.rgTimer);
		if (!bad) { box.rgTimer = setTimeout(function () { box.textContent = ''; }, 4000); }
	}
	document.querySelectorAll('form.rgAuto select').forEach(function (select) {
		var form = select.form;
		var last = select.value;
		form.addEventListener('submit', function (e) { e.preventDefault(); });
		select.addEventListener('change', function () {
			var data = new URLSearchParams(new FormData(form));
			data.set('ajax', '1');
			select.disabled = true;
			note(form, 'Saving...');
			// (form.action would be the hidden field named "action")
			fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin', redirect: 'error' })
				.then(function (r) { return r.json(); })
				.then(function (res) {
					select.disabled = false;
					if (!res.ok) {
						select.value = last;
						note(form, res.text || 'Not saved.', true);
						return;
					}
					last = select.value;
					note(form, 'Saved');
					var pkey = form.elements.pkey.value;
					if (res.roleLabel) {
						// The "Group role (...)" choice of this person's level pickers follows
						document.querySelectorAll('select[data-level-of="' + pkey + '"] option[value="default"]').forEach(function (o) {
							o.textContent = 'Group role (' + res.roleLabel + ')';
						});
					}
					if (typeof res.setHere === 'number') {
						var here = document.querySelector('[data-set-here="' + form.elements.gpid.value + '"]');
						if (here) { here.textContent = res.setHere > 0 ? ' (' + res.setHere + ' set here)' : ''; }
						var differs = document.querySelector('[data-differs="' + pkey + '"]');
						if (differs) { differs.textContent = res.differs > 0 ? 'differs on ' + res.differs + (res.differs === 1 ? ' project' : ' projects') : ''; }
						// A level equal to the group role is the group role
						if (select.selectedOptions[0] && res.text.indexOf('as in the rest of the group') !== -1) { select.value = 'default'; last = 'default'; }
					}
				})
				.catch(function () {
					select.disabled = false;
					select.value = last;
					note(form, 'Not saved. Reload the page and try again.', true);
				});
		});
	});
})();
</script>

<?php
include 'includes/mfooter.php';
