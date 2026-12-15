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
.rgEnd { margin-top:1.5em; }
/* Each part of the page is a panel of its own, as on the Sample Overview page */
.rgBlock { background:rgba(255,255,255,0.04); border:1px solid rgba(255,255,255,0.12); border-radius:6px; padding:1.25em 1.5em; margin-bottom:1.25em; }
.rgBlock > h3 { display:flex; align-items:baseline; gap:0.6em; color:#ffffff; font-size:1.1em; margin:0 0 1em 0; padding-bottom:0.45em; border-bottom:1px solid rgba(255,255,255,0.12); }
.rgBlock > h3 small { font-size:0.85em; font-weight:400; color:rgba(255,255,255,0.6); }
.rgBlock > :last-child { margin-bottom:0; }
.rgBlock .table-wrapper { margin-bottom:0; }
.rgBlock table { margin-bottom:0; }
.rgBlock input[type=text], .rgBlock textarea { background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.2); color:inherit; margin-bottom:1em; }
.rgBlock textarea { height:7em; }
.rgRow { display:flex; gap:12px; align-items:center; flex-wrap:wrap; margin-bottom:1em; }
.rgRow select { width:auto; min-width:12em; }
.rgHelp { opacity:0.75; font-size:0.9em; }
.rgRoles { margin:0 0 1em 1.2em; }
/* The group itself */
.rgHero { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:flex-start; gap:1em 2.5em; }
.rgHeroText { flex:1 1 24em; min-width:0; }
.rgHeroText h3 { font-size:1.5em; margin:0 0 0.2em 0; color:#ffffff; overflow-wrap:anywhere; }
.rgHeroText p { margin:0; color:rgba(255,255,255,0.8); }
.rgCounts { display:flex; flex-wrap:wrap; gap:0.7em 2em; }
.rgCount { display:flex; flex-direction:column; min-width:5.2em; }
.rgCount b { font-size:1.4em; font-weight:700; color:#ffffff; line-height:1.2; }
.rgCount span { font-size:0.82em; color:rgba(255,255,255,0.66); }
/* A project: one card across the panel, every card built the same */
.rgCard { background:rgba(255,255,255,0.04); border:1px solid rgba(255,255,255,0.12); border-radius:6px; padding:1em 1.2em; margin-bottom:0.9em; }
.rgCardHead { display:flex; align-items:center; gap:0.6em; color:rgba(255,255,255,0.8); font-size:0.92em; }
.rgCardHead img { width:26px; height:26px; opacity:0.9; object-fit:contain; }
.rgCardHead .rgWhat { color:rgba(255,255,255,0.62); }
.rgCardBtns { margin-left:auto; display:flex; flex-wrap:wrap; gap:0.5em; align-items:center; }
.rgCardName { margin:0.7em 0 0.25em 0; font-size:1.25em; line-height:1.3; overflow-wrap:anywhere; }
.rgFields { color:rgba(255,255,255,0.88); font-size:0.92em; line-height:1.55; }
.rgFields .rgLabel { color:rgba(255,255,255,0.55); margin-right:0.4em; font-weight:600; }
.rgFields .rgField { margin-right:1.6em; white-space:nowrap; }
.rgSub { margin:1em 0 0.3em 0; font-size:0.8em; text-transform:uppercase; letter-spacing:0.06em; color:rgba(255,255,255,0.6); }
.rgRecentRow { display:flex; justify-content:space-between; gap:1em; padding:0.3em 0; border-bottom:1px solid rgba(255,255,255,0.08); font-size:0.9em; line-height:1.4; }
.rgRecentRow > a { min-width:0; overflow-wrap:anywhere; }
.rgRecentRow > span { white-space:nowrap; color:rgba(255,255,255,0.7); }
.rgNote { font-size:0.9em; color:rgba(255,255,255,0.62); }
/* What the project's owner manages */
.rgCardFoot { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:flex-start; gap:8px 12px; margin-top:1em; }
.rgCardFoot .rgAccess { flex:1 1 20em; min-width:0; font-size:0.95em; }
.rgCardFoot .rgAccess summary { line-height:2.2; }
.rgCardFoot > .rgForm { flex:0 0 auto; margin-left:auto; }
.rgCard .rgLevels { margin-left:0; max-width:36em; }
.rgCard .rgLevel { flex-wrap:nowrap; padding:0.3em 0; border-bottom:1px solid rgba(255,255,255,0.08); }
.rgCard .rgLevel .rgWho { flex:1 1 12em; min-width:0; }
.rgCard .rgLevel form { flex:0 1 16em; min-width:0; }
.rgCard .rgLevel select { min-width:0; width:100%; box-sizing:border-box; }
.rgCard .rgLevel .rgSaved { flex:0 0 3.5em; }
.rgAdd { margin-top:1.2em; padding-top:1em; border-top:1px solid rgba(255,255,255,0.12); }
.rgAdd .rgRow { margin-bottom:0.6em; }
@media (max-width: 736px) {
	.rgCardHead { flex-wrap:wrap; }
	.rgCardHead > img { flex:0 0 auto; }
	.rgCardHead > span:not(.rgCardBtns) { flex:1 1 0; min-width:0; }
	.rgCardBtns { margin-left:0; flex:1 1 100%; }
	.rgCard .rgLevel { flex-wrap:wrap; }
	.rgCard .rgLevel .rgWho, .rgCard .rgLevel form { flex:1 1 100%; }
}
.rgDiffers { display:block; opacity:0.75; font-size:0.85em; }
.rgAccess summary { cursor:pointer; }
.rgLevels { margin:0.6em 0 0.4em 1.1em; }
.rgLevel { display:flex; align-items:center; gap:12px; flex-wrap:wrap; padding:0.25em 0; }
.rgLevel .rgWho { flex:0 1 14em; min-width:9em; }
.rgLevel select { width:auto; min-width:14em; max-width:100%; }
.rgSaved { font-size:0.85em; opacity:0.85; }
.rgSaved.bad { color:#e57373; opacity:1; }
.rgPRole .rgSaved { display:block; }
/* People: a row each. A wide panel lays them out in columns; a narrow one stacks each person as a small block. */
.rgPeople { container-type:inline-size; }
.rgPerson { display:grid; grid-template-columns:minmax(0, 1fr) auto; gap:0.35em 1em; align-items:center; padding:0.8em 0; border-top:1px solid rgba(255,255,255,0.1); }
.rgPersonHead { display:none; }
.rgPerson > div { min-width:0; }
.rgPName { grid-column:1; grid-row:1; overflow-wrap:break-word; }
.rgPState { grid-column:2; grid-row:1; font-size:0.9em; color:rgba(255,255,255,0.7); }
.rgPEmail { grid-column:1 / -1; font-size:0.9em; color:rgba(255,255,255,0.66); overflow-wrap:anywhere; }
.rgPRole { grid-column:1 / -1; }
.rgPRole select { width:auto; min-width:11em; max-width:100%; }
.rgPActs { grid-column:1 / -1; }
.rgPActs:empty { display:none; }
@container (min-width: 760px) {
	.rgPerson { grid-template-columns:minmax(0, 1fr) minmax(0, 1.3fr) 12em 6em; gap:0 1em; padding:0.5em 0.5em; }
	.rgManages .rgPerson { grid-template-columns:minmax(0, 1fr) minmax(0, 1.3fr) 12em 6em 15em; }
	.rgPerson:nth-child(even) { background:rgba(255,255,255,0.035); }
	.rgPersonHead { display:grid; border-top:none; text-transform:uppercase; letter-spacing:0.06em; }
	.rgPerson > div { grid-column:auto; grid-row:auto; font-size:1em; color:inherit; }
	.rgPersonHead > div { font-size:0.8em; color:rgba(255,255,255,0.6); }
	.rgPRole select { width:100%; min-width:0; }
	.rgPActs:empty { display:block; }
}
@media (max-width: 736px) {
	.rgBlock { padding:1em 0.9em; }
	.rgRow select { flex:1 1 12em; min-width:0; }
}
</style>

<!-- Main -->
<div id="main" class="wrapper style1">
	<div class="container">

		<header class="major">
			<h2>Research Group</h2>
		</header>

		<section id="content">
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
			<div class="rgBlock rgHero">
				<div class="rgHeroText">
					<h3><?php echo htmlspecialchars($g['name'])?></h3>
<?php if ($g['description'] !== '') { ?>
					<p><?php echo nl2br(htmlspecialchars($g['description']))?></p>
<?php } ?>
				</div>
				<div class="rgCounts">
					<div class="rgCount"><b><?php echo count($projects)?></b><span><?php echo count($projects) === 1 ? 'project' : 'projects'?></span></div>
					<div class="rgCount"><b><?php echo $activeCount?></b><span><?php echo $activeCount === 1 ? 'member' : 'members'?></span></div>
					<div class="rgCount"><b><?php echo htmlspecialchars($ownerName)?></b><span>owner</span></div>
					<div class="rgCount"><b><?php echo htmlspecialchars(RgGroups::roleLabel($g['role']))?></b><span>your role</span></div>
				</div>
			</div>

			<div class="rgBlock">
				<h3>Projects <small><?php echo count($projects)?></small></h3>
<?php if (count($projects) === 0) { ?>
				<p class="rgNote">There are no projects in this group yet.<?php echo $manages ? '' : ' The group\'s owner and managers add them.'?></p>
<?php } ?>
<?php foreach ($projects as $pr) {
	$overview = '/experimental/overview_project.php?u=' . htmlspecialchars($pr['projectId']);
?>
				<div class="rgCard">
					<div class="rgCardHead">
						<img src="/fullsearch/images/beaker.png" alt="">
						<span><?php echo htmlspecialchars(RgProjects::APP_LABEL[$pr['app']])?> <span class="rgWhat">&middot; <?php echo $pr['itemCount']?> <?php echo $pr['itemCount'] === 1 ? 'experiment' : 'experiments'?><?php echo count($pr['recent']) > 0 ? ' &middot; Last saved ' . htmlspecialchars($pr['recent'][0]['savedOn']) : ''?></span></span>
						<span class="rgCardBtns">
<?php if ($pr['myLevel'] !== 'viewer') { ?>
							<a class="button small" href="/experimental/add_experiment?ppk=<?php echo $pr['projectKey']?>">Add Experiment</a>
<?php } ?>
							<a class="button primary small" href="<?php echo $overview?>" target="_blank" rel="noopener">Overview</a>
						</span>
					</div>
					<h4 class="rgCardName"><a href="<?php echo $overview?>" target="_blank" rel="noopener"><?php echo htmlspecialchars($pr['name'])?></a></h4>
					<div class="rgFields">
						<span class="rgField"><span class="rgLabel">Owner</span><?php echo htmlspecialchars($pr['mine'] ? 'You' : $pr['owner']['name'])?></span>
						<span class="rgField"><span class="rgLabel">Your role</span><?php echo $pr['mine'] ? 'Owner' : $myLevelText[$pr['myLevel']]?></span>
					</div>
					<div class="rgSub">Recently saved</div>
<?php if (count($pr['recent']) === 0) { ?>
					<div class="rgNote">No experiments yet.</div>
<?php } ?>
<?php foreach ($pr['recent'] as $re) { ?>
					<div class="rgRecentRow">
						<a href="/experimental/view_experiment?e=<?php echo $re['pkey']?>"><?php echo htmlspecialchars($re['experimentId'] !== '' ? $re['experimentId'] : 'Experiment')?></a>
						<span><?php echo htmlspecialchars($re['savedOn'])?> &middot; <?php echo htmlspecialchars($re['savedBy'])?></span>
					</div>
<?php } ?>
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
<?php } ?>
<?php if (count($projects) > 0) { ?>
				<p class="rgHelp">The group's projects are also listed on each member's <a href="/my_experimental_data">My StraboExperimental Data</a> page, with every experiment in them.</p>
<?php } ?>
<?php if ($manages) { ?>
				<div class="rgAdd">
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
				</div>
<?php } ?>
			</div>

			<div class="rgBlock">
				<h3>People <small><?php echo count($members)?></small></h3>
<?php if (!$manages) { ?>
				<p class="rgHelp">Only the group's owner and managers can change this list.</p>
<?php } ?>
				<div class="rgPeople<?php echo $manages ? ' rgManages' : ''?>">
					<div class="rgPerson rgPersonHead">
						<div class="rgPName">Name</div>
						<div class="rgPEmail">Email</div>
						<div class="rgPRole">Role</div>
						<div class="rgPState">Status</div>
<?php if ($manages) { ?>
						<div class="rgPActs">&nbsp;</div>
<?php } ?>
					</div>
<?php foreach ($members as $m) {
	$pkey = (int)$m['user']['pkey'];
	$email = $m['user']['email'];
?>
					<div class="rgPerson">
							<div class="rgPName"><?php echo htmlspecialchars($m['user']['name'])?><?php echo $pkey === $me ? ' (you)' : ''?></div>
							<div class="rgPEmail"><?php echo htmlspecialchars($email)?></div>
							<div class="rgPRole">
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
							</div>
							<div class="rgPState"><?php echo htmlspecialchars(isset($stateText[$m['state']]) ? $stateText[$m['state']] : $m['state'])?></div>
<?php if ($manages) { ?>
							<div class="rgPActs">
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
							</div>
<?php } ?>
					</div>
<?php } ?>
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

			<div class="rgActions rgEnd">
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
