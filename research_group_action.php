<?php
/**
 * File: research_group_action.php
 * Description: Every change from my_research_groups.php and
 *              research_group.php (POST: gid, csrf, action): create, rename
 *              and delete a group; invite pasted addresses, change a role,
 *              remove someone or withdraw an invitation; leave; accept or
 *              decline an invitation (token); add one of my projects to the
 *              group, take a project out, and set one member's level on one
 *              project. The rules live in RgGroups and RgProjects.
 *              The result is shown once on the page it returns to. With
 *              ajax=1 (the role and level pickers) nothing is reloaded: the
 *              answer is JSON {ok, text} plus the counts the page shows.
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
require_once(__DIR__ . '/microsync/lib/MsMembers.php'); // parseEmailList

// Longest paste handled at once: each address sends its email during the request
const RG_MAX_PASTE = 100;

$LIST = '/my_research_groups';
$gid = isset($_POST['gid']) ? (int)$_POST['gid'] : 0;
$action = isset($_POST['action']) ? (string)$_POST['action'] : '';
// Where the result is shown: the group's page, or the list (gid 0)
$onList = in_array($action, array('create', 'delete', 'leave', 'accept', 'decline'), true) || $gid <= 0;
$back = $onList ? $LIST : '/research_group?g=' . $gid;
// An invitation answered on My StraboExperimental Data returns there
// (result mark -1, see rg_take_result)
$fromExperimental = in_array($action, array('accept', 'decline'), true) && isset($_POST['from']) && $_POST['from'] === 'experimental';
if ($fromExperimental) {
	$back = '/my_experimental_data';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	header('Location: ' . $back);
	exit();
}

$me = (int)$userpkey;
$post = function ($key) {
	return isset($_POST[$key]) ? (string)$_POST[$key] : '';
};
$shownOn = $onList ? 0 : $gid;
$result = array('gid' => $shownOn, 'ok' => false, 'text' => 'This request could not be handled.');

if (!rg_token_ok(isset($_POST['csrf']) ? $_POST['csrf'] : null)) {
	$result['text'] = 'This page was open too long. Nothing was changed; please try again.';
} else {
	$rgdb = rg_db($db);
	try {
		if ($action === 'create') {
			$new = RgGroups::create($rgdb, $me, $post('name'), $post('description'));
			$back = '/research_group?g=' . $new;
			$result = array('gid' => $new, 'ok' => true, 'text' => 'The group was created. Invite the people who work with you below.');
		} elseif ($action === 'rename') {
			RgGroups::rename($rgdb, $me, $gid, $post('name'), $post('description'));
			$result = array('gid' => $shownOn, 'ok' => true, 'text' => 'Saved.');
		} elseif ($action === 'delete') {
			$g = RgGroups::group($rgdb, $gid, $me);
			RgGroups::delete($rgdb, $me, $gid);
			$result = array('gid' => 0, 'ok' => true, 'text' => 'The group "' . $g['name'] . '" was deleted. Its projects were not changed.');
		} elseif ($action === 'leave') {
			$g = RgGroups::group($rgdb, $gid, $me);
			RgGroups::leave($rgdb, $me, $gid);
			$result = array('gid' => 0, 'ok' => true, 'text' => 'You left the group "' . $g['name'] . '".');
		} elseif ($action === 'accept') {
			$r = RgGroups::accept($rgdb, $me, $gid, $post('token'));
			$result = array('gid' => 0, 'ok' => true, 'text' => 'You joined "' . $r['name'] . '" as ' . RgGroups::roleLabel($r['role']) . '.');
		} elseif ($action === 'decline') {
			$r = RgGroups::decline($rgdb, $me, $gid, $post('token'));
			$result = array('gid' => 0, 'ok' => true, 'text' => 'You declined the invitation to "' . $r['name'] . '".');
		} elseif ($action === 'invite') {
			$result = rg_invite($rgdb, $me, $gid, $post('emails'), $post('role'));
		} elseif ($action === 'role') {
			$m = RgGroups::changeRole($rgdb, $me, $gid, (int)$post('pkey'), $post('role'));
			$result = array('gid' => $shownOn, 'ok' => true, 'text' => $m['user']['name'] . ' is now ' . RgGroups::roleLabel($m['role']) . '.',
				'roleLabel' => RgGroups::roleLabel($m['role']));
		} elseif ($action === 'add_project') {
			$name = RgProjects::add($rgdb, $me, $gid, $post('app') !== '' ? $post('app') : 'experimental', $post('project_id'));
			$result = array('gid' => $shownOn, 'ok' => true, 'text' => '"' . $name . '" is now in the group. Every member can work in it at their role.');
		} elseif ($action === 'remove_project') {
			$name = RgProjects::remove($rgdb, $me, $gid, (int)$post('gpid'));
			$result = array('gid' => $shownOn, 'ok' => true, 'text' => '"' . $name . '" was taken out of the group. The project itself was not changed.');
		} elseif ($action === 'access') {
			$a = RgProjects::setAccess($rgdb, $me, $gid, (int)$post('gpid'), (int)$post('pkey'), $post('access'));
			$result = array('gid' => $shownOn, 'ok' => true, 'text' => $a['access'] === 'none'
				? $a['user']['name'] . ' no longer sees "' . $a['project'] . '".'
				: $a['user']['name'] . ' is ' . RgProjects::accessLabel($a['access']) . ' in "' . $a['project'] . '"'
					. ($a['access'] === $a['role'] ? ', as in the rest of the group.' : '.'));
			// For the page's counts: levels set on this project, and projects where this person differs
			$counts = RgProjects::exceptionCounts($rgdb, $gid);
			$result['differs'] = isset($counts[(int)$post('pkey')]) ? $counts[(int)$post('pkey')] : 0;
			$result['setHere'] = RgProjects::setCount($rgdb, (int)$post('gpid'));
		} elseif ($action === 'remove') {
			$was = RgGroups::remove($rgdb, $me, $gid, (int)$post('pkey'));
			$result = array('gid' => $shownOn, 'ok' => true,
				'text' => $was === 'active' ? 'Removed from the group.' : ($was === 'invited' ? 'The invitation was withdrawn.' : 'Cleared.'));
		}
	} catch (RgError $e) {
		// If the group itself is gone, its page hands this message on to the list
		$result = array('gid' => $shownOn, 'ok' => false, 'text' => $e->getMessage());
	}
}

if ($post('ajax') === '1') {
	unset($result['gid']);
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	echo json_encode($result);
	exit();
}

if ($fromExperimental) {
	$result['gid'] = -1;
}
$_SESSION['rg_result'] = $result;
header('Location: ' . $back);
exit();

/**
 * Invite each pasted address on its own, so one refusal does not stop the
 * rest, and report what happened to each.
 */
function rg_invite($rgdb, $me, $gid, $text, $role) {
	$g = RgGroups::group($rgdb, $gid, $me);
	if (!in_array($role, RgGroups::assignable($g['role']), true)) {
		throw new RgError('forbidden', RgGroups::manages($g['role'])
			? 'You cannot invite someone with that role.'
			: 'Only the group\'s owner and managers can invite people.');
	}
	$parsed = MsMembers::parseEmailList($text);
	if (count($parsed['valid']) === 0 && count($parsed['invalid']) === 0) {
		return array('gid' => $gid, 'ok' => false, 'text' => 'No email addresses were found.');
	}
	if (count($parsed['valid']) > RG_MAX_PASTE) {
		return array('gid' => $gid, 'ok' => false, 'text' => 'That is ' . count($parsed['valid']) . ' addresses. Please paste at most ' . RG_MAX_PASTE . ' at a time. Nothing was sent.');
	}
	set_time_limit(0);
	$report = array('invited' => array(), 'again' => array(), 'not_emailed' => array(), 'member' => array(), 'no_account' => array(), 'refused' => array());
	foreach ($parsed['invalid'] as $bad) {
		$report['refused'][] = array($bad, 'This is not a valid email address.');
	}
	foreach ($parsed['valid'] as $email) {
		try {
			$r = RgGroups::invite($rgdb, $me, $gid, $email, $role);
			$report[$r['status'] === 'reinvited' ? 'again' : 'invited'][] = $email;
			if (!$r['emailed']) {
				$report['not_emailed'][] = $email;
			}
		} catch (RgError $e) {
			if ($e->errorCode === 'no_account') {
				$report['no_account'][] = $email;
			} elseif ($e->errorCode === 'already_member') {
				$report['member'][] = $email;
			} elseif ($e->errorCode === 'not_found') {
				throw $e; // the group is gone: the same for every address
			} else {
				$report['refused'][] = array($email, $e->getMessage());
			}
		}
	}
	return array('gid' => $gid, 'ok' => true, 'report' => $report);
}
