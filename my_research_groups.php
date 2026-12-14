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

include 'includes/mheader.php';
?>

<style>
.rgResult { padding:10px 14px; margin-bottom:20px; border:1px solid #2e7d32; }
.rgResult.bad { border-color:#c0392b; }
.rgForm { margin:0; }
.rgNew { margin-top:2em; }
.rgNew input[type=text], .rgNew textarea { background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.2); color:inherit; margin-bottom:1em; }
.rgNew textarea { height:5em; }
.rgHelp { opacity:0.75; font-size:0.9em; }
.rgDescription { opacity:0.75; font-size:0.9em; }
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
			<p>A research group is the people you work with, such as a lab. The group's owner and managers add projects to it, and every member can then work in those projects together.</p>

<?php if (count($invites) > 0) { ?>
			<div>You have been invited to join the following research groups:</div>
			<div class="table-wrapper">
				<table class="myDataTable">
					<thead>
						<tr>
							<th>Research group</th>
							<th class="hideSmall">Role</th>
							<th class="hideSmall">Invited by</th>
							<th></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
<?php foreach ($invites as $inv) { ?>
						<tr>
							<td><?php echo htmlspecialchars($inv['name'])?></td>
							<td class="hideSmall"><?php echo htmlspecialchars(RgGroups::roleLabel($inv['role']))?></td>
							<td class="hideSmall"><?php echo htmlspecialchars(rg_who($inv['invitedBy']))?></td>
							<td>
								<form method="post" action="/research_group_action" class="rgForm">
									<?php echo rg_form_fields($inv['id'], $csrf)?>
									<input type="hidden" name="token" value="<?php echo htmlspecialchars((string)$inv['token'])?>">
									<button type="submit" name="action" value="accept" class="button primary fit small">Accept</button>
								</form>
							</td>
							<td>
								<form method="post" action="/research_group_action" class="rgForm">
									<?php echo rg_form_fields($inv['id'], $csrf)?>
									<input type="hidden" name="token" value="<?php echo htmlspecialchars((string)$inv['token'])?>">
									<button type="submit" name="action" value="decline" class="button fit small">Decline</button>
								</form>
							</td>
						</tr>
<?php } ?>
					</tbody>
				</table>
			</div>
<?php } ?>

<?php if (count($groups) > 0) { ?>
			<div class="table-wrapper">
				<table class="myDataTable">
					<thead>
						<tr>
							<th>Research group</th>
							<th>My role</th>
							<th class="hideSmall">Owner</th>
							<th class="hideSmall">Members</th>
							<th class="hideSmall">Projects</th>
							<th></th>
						</tr>
					</thead>
					<tbody>
<?php foreach ($groups as $g) { ?>
						<tr>
							<td>
								<a href="/research_group?g=<?php echo $g['id']?>"><?php echo htmlspecialchars($g['name'])?></a>
<?php if ($g['description'] !== '') { ?>
								<div class="rgDescription hideSmall"><?php echo htmlspecialchars(mb_strimwidth($g['description'], 0, 140, '...'))?></div>
<?php } ?>
							</td>
							<td><?php echo htmlspecialchars(RgGroups::roleLabel($g['role']))?></td>
							<td class="hideSmall"><?php echo htmlspecialchars($g['role'] === 'owner' ? 'You' : $g['owner']['name'])?></td>
							<td class="hideSmall"><?php echo $g['memberCount']?></td>
							<td class="hideSmall"><?php echo $g['projectCount']?></td>
							<td><a href="/research_group?g=<?php echo $g['id']?>" class="button small"><?php echo RgGroups::manages($g['role']) ? 'Manage' : 'Open'?></a></td>
						</tr>
<?php } ?>
					</tbody>
				</table>
			</div>
<?php } else { ?>
			<p>You are not in a research group yet. Start one below, or ask the owner of an existing group to invite you.</p>
<?php } ?>

			<div class="rgNew">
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
		</section>

	<div class="bottomSpacer"></div>

	</div>
</div>

<?php
include 'includes/mfooter.php';
