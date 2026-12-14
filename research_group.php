<?php
/**
 * File: research_group.php
 * Description: One research group (?g=id), open to its active members: the
 *              people in it with their roles. The owner and managers invite
 *              people (one address or many pasted), change roles and remove
 *              people; the owner also renames and deletes the group; anyone
 *              else can leave. Changes go through research_group_action.php.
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
<?php if (!$manages) { ?>
			<p>Only the group's owner and managers can change this list.</p>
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
								<form method="post" action="/research_group_action" class="rgForm">
									<?php echo rg_form_fields($gid, $csrf)?>
									<input type="hidden" name="action" value="role">
									<input type="hidden" name="pkey" value="<?php echo $pkey?>">
									<select name="role" aria-label="Role of <?php echo htmlspecialchars($m['user']['name'])?>" onchange="this.form.submit()">
<?php foreach ($m['canChange'] as $r) { ?>
										<option value="<?php echo $r?>"<?php echo $r === $m['role'] ? ' selected' : ''?>><?php echo RgGroups::roleLabel($r)?></option>
<?php } ?>
									</select>
								</form>
<?php } else { ?>
								<?php echo htmlspecialchars(RgGroups::roleLabel($m['role']))?>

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

<?php
include 'includes/mfooter.php';
