<?php
/**
 * File: my_research_groups.php
 * Description: My Research Groups: the invitations waiting for me (accept or
 *              decline), the groups I own or belong to, and the form that
 *              starts a new group. Changes go through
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

$rgdb = rg_db($db);
$me = (int)$userpkey;
$invites = RgGroups::myInvitations($rgdb, $me);
$groups = RgGroups::myGroups($rgdb, $me);
$csrf = rg_token();
$result = rg_take_result(0);
$canStart = RgPilot::canStart($me);
// Not launched for this person, and nobody invited them: there is nothing here
if (!$canStart && count($invites) + count($groups) === 0 && $result === null) {
	header('Location: /my_experimental_data');
	exit();
}

include 'includes/mheader.php';
?>

<style>
.rgResult { padding:10px 14px; margin-bottom:20px; border:1px solid #2e7d32; }
.rgResult.bad { border-color:#c0392b; }
.rgForm { margin:0; }
.rgHelp { opacity:0.75; font-size:0.9em; }
.rgIntro { margin-bottom:1.25em; }
/* Each part of the page is a panel of its own, as on the research group page */
.rgBlock { background:rgba(255,255,255,0.04); border:1px solid rgba(255,255,255,0.12); border-radius:6px; padding:1.25em 1.5em; margin-bottom:1.25em; }
.rgBlock > h3 { display:flex; align-items:baseline; gap:0.6em; color:#ffffff; font-size:1.1em; margin:0 0 1em 0; padding-bottom:0.45em; border-bottom:1px solid rgba(255,255,255,0.12); }
.rgBlock > h3 small { font-size:0.85em; font-weight:400; color:rgba(255,255,255,0.6); }
.rgBlock .button { font-family:inherit; }
.rgBlock > :last-child { margin-bottom:0; }
.rgBlock .rgInvList { margin-bottom:0; }
.rgBlock input[type=text], .rgBlock textarea { background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.2); color:inherit; margin-bottom:1em; }
.rgBlock textarea { height:5em; }
/* A group: one card across the panel, every card built the same. Wide: name, counts and button side by side. Narrow: stacked. */
.rgGroups { container-type:inline-size; }
.rgGroup { display:grid; grid-template-columns:minmax(0,1fr); gap:0.8em; background:rgba(255,255,255,0.04); border:1px solid rgba(255,255,255,0.12); border-radius:6px; padding:1em 1.2em; margin-bottom:0.9em; }
.rgGroup:last-child { margin-bottom:0; }
.rgGroupName { margin:0; font-size:1.25em; line-height:1.3; overflow-wrap:anywhere; }
.rgGroupText p { margin:0.25em 0 0 0; font-size:0.9em; color:rgba(255,255,255,0.75); overflow-wrap:anywhere; }
.rgCounts { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:0.7em 1.2em; }
.rgCount { display:flex; flex-direction:column; min-width:0; }
.rgCount b { font-size:1.15em; font-weight:700; color:#ffffff; line-height:1.3; overflow-wrap:anywhere; }
.rgCount span { font-size:0.82em; color:rgba(255,255,255,0.66); }
.rgGroupBtn .button { margin:0; }
@container (min-width: 520px) {
	.rgCounts { grid-template-columns:5em 5em minmax(0,1fr) minmax(0,1fr); }
}
@container (min-width: 860px) {
	.rgGroup { grid-template-columns:minmax(0,1fr) 27em 6.5em; align-items:center; gap:1.5em; }
	.rgGroupBtn { text-align:right; }
}
@media (max-width: 736px) {
	.rgBlock { padding:1em 0.8em; }
	.rgGroup { padding:0.9em 0.8em; }
}
</style>

<!-- Main -->
<div id="main" class="wrapper style1">
	<div class="container">

		<header class="major">
			<h2>My Research Groups</h2>
		</header>

		<section id="content">
<?php if ($result !== null) { ?>
			<div class="rgResult<?php echo $result['ok'] ? '' : ' bad'?>"><?php echo htmlspecialchars($result['text'])?></div>
<?php } ?>
			<p class="rgIntro">A research group is the people you work with, such as a lab. Its members add their own projects to it, and everyone can then work in those projects together. <a href="/help_research_groups" target="_blank">How research groups work</a></p>

<?php if (count($invites) > 0) { ?>
			<div class="rgBlock">
				<h3>Invitations <small><?php echo count($invites)?></small></h3>
<?php rg_invitations_block($invites, $csrf); ?>
			</div>
<?php } ?>

			<div class="rgBlock">
				<h3>My groups <small><?php echo count($groups)?></small></h3>
<?php if (count($groups) > 0) { ?>
				<div class="rgGroups">
<?php foreach ($groups as $g) { ?>
					<div class="rgGroup">
						<div class="rgGroupText">
							<h4 class="rgGroupName"><a href="/research_group?g=<?php echo $g['id']?>"><?php echo htmlspecialchars($g['name'])?></a></h4>
<?php if ($g['description'] !== '') { ?>
							<p><?php echo htmlspecialchars(mb_strimwidth($g['description'], 0, 140, '...'))?></p>
<?php } ?>
						</div>
						<div class="rgCounts">
							<div class="rgCount"><b><?php echo $g['projectCount']?></b><span><?php echo (int)$g['projectCount'] === 1 ? 'Project' : 'Projects'?></span></div>
							<div class="rgCount"><b><?php echo $g['memberCount']?></b><span><?php echo (int)$g['memberCount'] === 1 ? 'Member' : 'Members'?></span></div>
							<div class="rgCount"><b><?php echo htmlspecialchars($g['role'] === 'owner' ? 'You' : $g['owner']['name'])?></b><span>Owner</span></div>
							<div class="rgCount"><b><?php echo htmlspecialchars(RgGroups::roleLabel($g['role']))?></b><span>Your role</span></div>
						</div>
						<div class="rgGroupBtn"><a href="/research_group?g=<?php echo $g['id']?>" class="button small"><?php echo RgGroups::manages($g['role']) ? 'Manage' : 'Open'?></a></div>
					</div>
<?php } ?>
				</div>
<?php } else { ?>
				<p>You are not in a research group yet. <?php echo $canStart ? 'Start one below, or ask' : 'Ask'?> the owner of an existing group to invite you.</p>
<?php } ?>
			</div>

<?php if ($canStart) { ?>
			<div class="rgBlock">
				<h3>Start a research group</h3>
				<form method="post" action="/research_group_action">
					<?php echo rg_form_fields(0, $csrf)?>
					<input type="hidden" name="action" value="create">
					<label for="rgName">Name</label>
					<input type="text" id="rgName" name="name" maxlength="<?php echo RgGroups::NAME_MAX?>" placeholder="Rock Mechanics Lab" required>
					<label for="rgDescription">Description (optional)</label>
					<textarea id="rgDescription" name="description" maxlength="<?php echo RgGroups::DESCRIPTION_MAX?>" placeholder="Who the group is and what it works on"></textarea>
					<button type="submit" class="button primary small">Create Group</button>
					<p class="rgHelp">You become the group's owner. Next you invite people and choose what each of them can do.</p>
				</form>
			</div>
<?php } ?>
		</section>

	<div class="bottomSpacer"></div>

	</div>
</div>

<?php
include 'includes/mfooter.php';
