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

$LIST = '/my_research_groups';
$gid = isset($_POST['gid']) ? (int)$_POST['gid'] : 0;
$action = isset($_POST['action']) ? (string)$_POST['action'] : '';
// Where the result is shown: the group's page, or the list (gid 0)
$onList = in_array($action, array('create', 'delete', 'leave', 'accept', 'decline'), true) || $gid <= 0;
$back = $onList ? $LIST : '/research_group?g=' . $gid;
// An invitation answered on My StraboExperimental, StraboField or StraboMicro Data
// returns there (result mark -1, see rg_take_result)
$dataPages = array('experimental' => '/my_experimental_data', 'field' => '/my_field_data', 'micro' => '/my_micro_data');
$fromData = in_array($action, array('accept', 'decline'), true) && isset($_POST['from']) && is_string($_POST['from']) && isset($dataPages[$_POST['from']]);
if ($fromData) {
	$back = $dataPages[$_POST['from']];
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
$copies = array(); // projects the group keeps a copy of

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
			RgGroups::leave($rgdb, $me, $gid, $copies);
			$result = array('gid' => 0, 'ok' => true, 'text' => 'You left the group "' . $g['name'] . '".' . rg_left($copies, true));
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
			// "micro:123" from the page's one list, or app and project_id
			$pick = strpos($post('project'), ':') !== false ? explode(':', $post('project'), 2)
				: array($post('app') !== '' ? $post('app') : 'experimental', $post('project_id'));
			$name = RgProjects::add($rgdb, $me, $gid, $pick[0], $pick[1]);
			$result = array('gid' => $shownOn, 'ok' => true, 'text' => '"' . $name . '" is now in the group. Everyone in it has access at their group role.');
		} elseif ($action === 'remove_project') {
			$name = RgProjects::remove($rgdb, $me, $gid, (int)$post('gpid'), $post('keep') === '1', $copies);
			$planned = count($copies) > 0 && $copies[0]['app'] === 'field' ? $copies[0] : null;
			$result = array('gid' => $shownOn, 'ok' => true, 'text' => $planned !== null
				? ($planned['days'] > 0
					? '"' . $name . '" leaves the group on ' . $planned['on'] . '. Until then everyone can still upload work done in the field, and those who can change it were asked by email to do so.' . ($planned['copy'] ? ' The group then gets its copy.' : ($planned['copy'] === null ? ' If others have worked in it by then, the group gets a copy.' : ''))
					: 'The group\'s copy of "' . $name . '" is being made. It takes the project\'s place here in a few minutes.')
				: '"' . $name . '" was taken out of the group. The project itself was not changed.'
				. (count($copies) > 0 ? ' The group keeps a copy of it.' : ''));
		} elseif ($action === 'keep_project') {
			$name = RgFieldLeaving::cancel($rgdb, $me, $gid, (int)$post('gpid'));
			$result = array('gid' => $shownOn, 'ok' => true, 'text' => '"' . $name . '" stays in the group.');
		} elseif ($action === 'remove_guest') {
			$name = RgProjects::removeGuest($rgdb, $me, $gid, (int)$post('gpid'), (int)$post('pkey'));
			$result = array('gid' => $shownOn, 'ok' => true, 'text' => 'The guest can no longer open "' . $name . '".');
		} elseif ($action === 'invite_guest') {
			$result = rg_invite($rgdb, $me, $gid, RgProjects::guestEmail($rgdb, $me, $gid, (int)$post('gpid'), (int)$post('pkey')), $post('role'));
		} elseif ($action === 'access') {
			$a = RgProjects::setAccess($rgdb, $me, $gid, (int)$post('gpid'), (int)$post('pkey'), $post('access'));
			$result = array('gid' => $shownOn, 'ok' => true, 'text' => $a['access'] === 'none'
				? $a['user']['name'] . ' no longer sees "' . $a['project'] . '".'
				: $a['user']['name'] . ' is ' . RgProjects::accessLabel($a['access']) . ' in "' . $a['project'] . '"'
					. ($a['access'] === $a['role'] ? ', as in the rest of the group.' : '.'));
			// For the page's counts: levels set on this project, and projects where this person differs
			$counts = RgProjects::exceptionCounts($rgdb, $gid);
			$result['differs'] = isset($counts[(int)$post('pkey')]) ? $counts[(int)$post('pkey')] : 0;
			$result['note'] = $a['note'];
			$result['setHere'] = RgProjects::setCount($rgdb, (int)$post('gpid'));
		} elseif ($action === 'remove') {
			$was = RgGroups::remove($rgdb, $me, $gid, (int)$post('pkey'), $copies);
			$result = array('gid' => $shownOn, 'ok' => true,
				'text' => $was === 'active' ? 'Removed from the group.' . rg_left($copies, false) : ($was === 'invited' ? 'The invitation was withdrawn.' : 'Cleared.'));
		}
	} catch (RgError $e) {
		// If the group itself is gone, its page hands this message on to the list
		$result = array('gid' => $shownOn, 'ok' => false, 'text' => $e->getMessage());
	}
}

// Keywords and search index of the copies the group keeps
if (count($copies) > 0) {
	RgProjects::finishCopies($db, $copies);
}

if ($post('ajax') === '1') {
	unset($result['gid']);
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	echo json_encode($result);
	exit();
}

if ($fromData) {
	$result['gid'] = -1;
}
$_SESSION['rg_result'] = $result;
header('Location: ' . $back);
exit();

/** The names of the copied projects: "A", "B" and "C". */
function rg_names($copies) {
	$names = array_map(function ($c) { return '"' . $c['name'] . '"'; }, $copies);
	$last = array_pop($names);
	return (count($names) > 0 ? implode(', ', $names) . ' and ' : '') . $last;
}

/** What happens to the projects of someone who left ($mine: I did): copies made now, and StraboField ones that follow. */
function rg_left($copies, $mine) {
	$now = array_values(array_filter($copies, function ($c) { return $c['app'] !== 'field'; }));
	$soon = array_values(array_filter($copies, function ($c) { return $c['app'] === 'field' && $c['days'] === 0; }));
	$later = array_values(array_filter($copies, function ($c) { return $c['app'] === 'field' && $c['days'] > 0; }));
	$it = $mine ? 'It' : 'The group';
	$t = count($now) > 0 ? ' ' . $it . ' keeps a copy of ' . rg_names($now) . '.' : '';
	if (count($soon) > 0) {
		$t .= ' ' . $it . ' gets a copy of ' . rg_names($soon) . ' in a few minutes.';
	}
	if (count($later) > 0) {
		$t .= ' ' . rg_names($later) . (count($later) === 1 ? ' stays' : ' stay') . ' shared with the group until ' . $later[0]['on']
			. ', so that others can upload work done in the field. Then the group gets its copy.';
	}
	if ($mine && count($copies) > 0) {
		$t .= ' Your ' . (count($copies) === 1 ? 'original is' : 'originals are') . ' still yours' . (count($now) === count($copies) ? ' and no longer shared with the group.' : '.');
	}
	return $t;
}

/** Invite every pasted address to the group, if my role may give that role. */
function rg_invite($rgdb, $me, $gid, $text, $role) {
	$g = RgGroups::group($rgdb, $gid, $me);
	if (!in_array($role, RgGroups::assignable($g['role']), true)) {
		throw new RgError('forbidden', RgGroups::manages($g['role'])
			? 'You cannot invite someone with that role.'
			: 'Only the group\'s owner and managers can invite people.');
	}
	return array('gid' => $gid) + rg_invite_addresses($text, function ($email) use ($rgdb, $me, $gid, $role) {
		return RgGroups::invite($rgdb, $me, $gid, $email, $role);
	});
}
