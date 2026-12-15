<?php
/**
 * File: rg_web.php
 * Description: Loads the Research Groups code for website pages
 *              (my_research_groups.php, research_group.php and
 *              research_group_action.php), with the pages' form secret and
 *              one-time result message.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/RgGroups.php';

/** MsDb over the page's $db wrapper. */
function rg_db($db) {
	return new MsDb($db);
}

/** This session's secret for the Research Groups forms (needs session_start). */
function rg_token() {
	if (empty($_SESSION['rg_token'])) {
		$_SESSION['rg_token'] = bin2hex(random_bytes(32));
	}
	return $_SESSION['rg_token'];
}

/** Did this form come from one of our own pages? */
function rg_token_ok($token) {
	return !empty($_SESSION['rg_token']) && is_string($token) && hash_equals($_SESSION['rg_token'], $token);
}

/** The hidden fields of every Research Groups form ($gid 0 = no group yet). */
function rg_form_fields($gid, $csrf) {
	return '<input type="hidden" name="gid" value="' . (int)$gid . '">'
		. '<input type="hidden" name="csrf" value="' . htmlspecialchars($csrf) . '">';
}

/** The result of the last action, shown once on the page for group $gid (0 = the list page). */
function rg_take_result($gid) {
	$r = isset($_SESSION['rg_result']) && (int)$_SESSION['rg_result']['gid'] === (int)$gid ? $_SESSION['rg_result'] : null;
	if ($r !== null) {
		unset($_SESSION['rg_result']);
	}
	return $r;
}

/** "Jane Doe (jane@x.edu)" from a user of RgGroups::users. */
function rg_who($user) {
	return $user['email'] !== '' && $user['email'] !== $user['name'] ? $user['name'] . ' (' . $user['email'] . ')' : $user['name'];
}

/**
 * The invitations waiting for this person, each with Accept and Decline.
 * Shown on My Research Groups and, with $from 'experimental', on My
 * StraboExperimental Data (an invitation must not depend on its email
 * arriving). $from says which page the answer returns to. Prints nothing
 * when there are none.
 */
function rg_invitations_block($invites, $csrf, $from = '') {
	if (count($invites) === 0) {
		return;
	}
	$fromField = $from !== '' ? '<input type="hidden" name="from" value="' . htmlspecialchars($from) . '">' : '';
?>
			<style>
			.rgInvIntro { margin-bottom:0.8em; }
			.rgInvList { container-type:inline-size; margin-bottom:1em; }
			.rgInv { display:grid; grid-template-columns:minmax(0,1fr); gap:0.35em; padding:0.8em 0; border-bottom:1px solid rgba(255,255,255,0.1); }
			.rgInv:first-child { border-top:1px solid rgba(255,255,255,0.1); }
			.rgInvName { font-weight:700; color:#ffffff; overflow-wrap:anywhere; }
			.rgInvMeta { font-size:0.9em; color:rgba(255,255,255,0.8); overflow-wrap:anywhere; }
			.rgInvMeta b { font-weight:600; color:rgba(255,255,255,0.55); margin-right:0.4em; }
			.rgInvActs { display:flex; gap:8px; margin-top:0.3em; }
			.rgInvActs form { margin:0; }
			@container (min-width: 800px) {
				.rgInv { grid-template-columns:minmax(0,1.4fr) 9em minmax(0,1.4fr) auto; align-items:center; gap:1em; }
				.rgInvActs { margin-top:0; }
			}
			</style>
			<div class="rgInvIntro">You have been invited to join the following research groups:</div>
			<div class="rgInvList">
<?php foreach ($invites as $inv) { ?>
				<div class="rgInv">
					<div class="rgInvName"><?php echo htmlspecialchars($inv['name'])?></div>
					<div class="rgInvMeta"><b>Role</b><?php echo htmlspecialchars(RgGroups::roleLabel($inv['role']))?></div>
					<div class="rgInvMeta"><b>Invited by</b><?php echo htmlspecialchars(rg_who($inv['invitedBy']))?></div>
					<div class="rgInvActs">
						<form method="post" action="/research_group_action" class="rgForm">
							<?php echo rg_form_fields($inv['id'], $csrf)?><?php echo $fromField?>
							<input type="hidden" name="token" value="<?php echo htmlspecialchars((string)$inv['token'])?>">
							<button type="submit" name="action" value="accept" class="button primary small">Accept</button>
						</form>
						<form method="post" action="/research_group_action" class="rgForm">
							<?php echo rg_form_fields($inv['id'], $csrf)?><?php echo $fromField?>
							<input type="hidden" name="token" value="<?php echo htmlspecialchars((string)$inv['token'])?>">
							<button type="submit" name="action" value="decline" class="button small">Decline</button>
						</form>
					</div>
				</div>
<?php } ?>
			</div>
<?php
}
