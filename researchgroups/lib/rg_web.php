<?php
/**
 * File: rg_web.php
 * Description: Loads the Research Groups code for website pages
 *              (my_research_groups.php, research_group.php and
 *              research_group_action.php), with the pages' form secret and
 *              one-time result message, and the parts those pages share with
 *              experimental_collaborators.php.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/RgGroups.php';
require_once __DIR__ . '/../../microsync/lib/MsMembers.php'; // parseEmailList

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

/** The look of a list of invitations (rows that lay out in columns in a wide panel). Printed once per page. */
function rg_invitations_styles() {
	static $done = false;
	if ($done) {
		return;
	}
	$done = true;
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
			.rgInvActs .button { font-family:inherit; }
			@container (min-width: 800px) {
				.rgInv { grid-template-columns:minmax(0,1.4fr) 9em minmax(0,1.4fr) auto; align-items:center; gap:1em; }
				.rgInvActs { margin-top:0; }
			}
			</style>
<?php
}

/**
 * The invitations waiting for this person, each with Accept and Decline.
 * Shown on My Research Groups and, with $from 'experimental', 'field' or
 * 'micro', on that application's My Data page (an invitation must not depend on its email
 * arriving). $from says which page the answer returns to. Prints nothing
 * when there are none.
 */
function rg_invitations_block($invites, $csrf, $from = '') {
	if (count($invites) === 0) {
		return;
	}
	rg_invitations_styles();
	$fromField = $from !== '' ? '<input type="hidden" name="from" value="' . htmlspecialchars($from) . '">' : '';
?>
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

/**
 * The same list for invitations to single StraboExperimental projects
 * (ExpCollab::myInvitations), on My StraboExperimental Data.
 */
function rg_project_invitations_block($invites, $csrf) {
	if (count($invites) === 0) {
		return;
	}
	rg_invitations_styles();
?>
			<div class="rgInvIntro">You have been invited to collaborate on the following projects:</div>
			<div class="rgInvList">
<?php foreach ($invites as $inv) { ?>
				<div class="rgInv">
					<div class="rgInvName"><?php echo htmlspecialchars($inv['name'])?></div>
					<div class="rgInvMeta"><b>Role</b><?php echo htmlspecialchars(RgGroups::roleLabel($inv['role']))?></div>
					<div class="rgInvMeta"><b>Invited by</b><?php echo htmlspecialchars(rg_who($inv['invitedBy']))?></div>
					<div class="rgInvActs">
						<form method="post" action="/experimental_collaborators_action" class="rgForm">
							<?php echo rg_project_fields($inv['uuid'], $csrf)?>
							<input type="hidden" name="token" value="<?php echo htmlspecialchars((string)$inv['token'])?>">
							<button type="submit" name="action" value="accept" class="button primary small">Accept</button>
							<button type="submit" name="action" value="decline" class="button small">Decline</button>
						</form>
					</div>
				</div>
<?php } ?>
			</div>
<?php
}

/** The hidden fields of every form about a project's collaborators. */
function rg_project_fields($uuid, $csrf) {
	return '<input type="hidden" name="project" value="' . htmlspecialchars($uuid) . '">'
		. '<input type="hidden" name="csrf" value="' . htmlspecialchars($csrf) . '">';
}

// ------------------------------------------- parts of the pages about people
// Shared by research_group.php and experimental_collaborators.php.

/** Panels, forms and the list of people (inside the page's own <style>). */
function rg_panel_styles() {
?>
.rgResult { padding:10px 14px; margin-bottom:20px; border:1px solid #2e7d32; }
.rgResult.bad { border-color:#c0392b; }
.rgResult ul { margin:4px 0 12px 0; }
.rgResult textarea { background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.2); color:inherit; height:5em; }
.rgForm { margin:0; }
.rgBlock .button, .rgActions .button { font-family:inherit; } /* form buttons look like the links beside them */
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
	.rgManages .rgPerson { grid-template-columns:minmax(0, 1fr) minmax(0, 1.3fr) 12em 6em 17em; }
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
<?php
}

/**
 * What the last action did: a line of text, or for a paste of addresses what
 * happened to each. $stillSeen: where someone whose email failed finds the
 * invitation. Prints nothing for null.
 */
function rg_result_html($result, $stillSeen) {
?>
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
				<p><?php echo htmlspecialchars($stillSeen)?></p>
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
<?php
}

/** The role and level pickers (form.rgAuto) save in place. */
function rg_autosave_script() {
?>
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
					if (typeof res.note === 'string') {
						var set = form.parentNode.querySelector('.rgSetBy');
						if (set) { set.textContent = res.note; }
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
}

// Longest paste handled at once: each address sends its email during the request
const RG_MAX_PASTE = 100;

/**
 * Invite each pasted address on its own, so one refusal does not stop the
 * rest, and report what happened to each. $invite($email) invites one and
 * answers status + emailed, or throws RgError. Answers ok + text, or
 * ok + report.
 */
function rg_invite_addresses($text, $invite) {
	$parsed = MsMembers::parseEmailList($text);
	// Words without an @ are skipped (names in a pasted list), but not one like jane.example.edu: say so
	$noAt = array_values(array_unique(preg_grep('/^[A-Za-z0-9._+-]+\.[a-z]{2,4}$/', preg_split('/[\s,;<>()\[\]"]+/', (string)$text))));
	if (count($parsed['valid']) === 0 && count($parsed['invalid']) === 0 && count($noAt) === 0) {
		return array('ok' => false, 'text' => 'No email addresses were found.');
	}
	if (count($parsed['valid']) > RG_MAX_PASTE) {
		return array('ok' => false, 'text' => 'That is ' . count($parsed['valid']) . ' addresses. Please paste at most ' . RG_MAX_PASTE . ' at a time. Nothing was sent.');
	}
	set_time_limit(0);
	$report = array('invited' => array(), 'again' => array(), 'not_emailed' => array(), 'member' => array(), 'no_account' => array(), 'refused' => array());
	foreach ($noAt as $bad) {
		$report['refused'][] = array($bad, 'This looks like an email address without its @.');
	}
	foreach ($parsed['invalid'] as $bad) {
		$report['refused'][] = array($bad, 'This is not a valid email address.');
	}
	foreach ($parsed['valid'] as $email) {
		try {
			$r = $invite($email);
			$report[$r['status'] === 'reinvited' ? 'again' : 'invited'][] = $email;
			if (!$r['emailed']) {
				$report['not_emailed'][] = $email;
			}
		} catch (RgError $e) {
			if ($e->errorCode === 'no_account') {
				$report['no_account'][] = $email;
			} elseif ($e->errorCode === 'already_member') {
				$report['member'][] = $email;
			} elseif (in_array($e->errorCode, array('not_found', 'in_group'), true)) {
				throw $e; // about the group or project: the same for every address
			} else {
				$report['refused'][] = array($email, $e->getMessage());
			}
		}
	}
	return array('ok' => true, 'report' => $report);
}
