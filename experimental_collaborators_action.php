<?php
/**
 * File: experimental_collaborators_action.php
 * Description: Every change from experimental_collaborators.php and the
 *              project invitations on my_experimental_data.php (POST:
 *              project = its uuid, csrf, action): invite pasted addresses,
 *              change a level, remove someone or withdraw an invitation;
 *              leave; accept or decline an invitation (token). The rules
 *              live in ExpCollab. The result is shown once on the page it
 *              returns to; with ajax=1 (the level picker) the answer is JSON
 *              {ok, text} and nothing is reloaded.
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

$post = function ($key) {
	return isset($_POST[$key]) && is_string($_POST[$key]) ? $_POST[$key] : '';
};
$uuid = $post('project');
$action = $post('action');
$me = (int)$userpkey;
$onList = in_array($action, array('accept', 'decline', 'leave'), true) || $uuid === '';
$result = array('ok' => false, 'text' => 'This request could not be handled.');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	header('Location: /my_experimental_data');
	exit();
}

if (!rg_token_ok($post('csrf'))) {
	$result['text'] = 'This page was open too long. Nothing was changed; please try again.';
} else {
	$rgdb = rg_db($db);
	try {
		if ($action === 'accept' || $action === 'decline') {
			$r = ExpCollab::answer($rgdb, $me, $uuid, $post('token'), $action === 'accept');
			$result = array('ok' => true, 'text' => $action === 'accept'
				? 'You are now a collaborator on "' . $r['name'] . '" (' . RgGroups::roleLabel($r['role']) . '). It is listed below.'
				: 'You declined the invitation to "' . $r['name'] . '".');
		} elseif ($action === 'leave') {
			$name = ExpCollab::leave($rgdb, $me, $uuid);
			$result = array('ok' => true, 'text' => 'You left "' . $name . '". What you entered stays in the project.');
		} elseif ($action === 'invite') {
			if (ExpCollab::project($rgdb, $uuid, $me)['role'] !== 'owner') {
				throw new RgError('forbidden', 'Only the project\'s owner can invite people.');
			}
			$role = $post('role');
			$result = rg_invite_addresses($post('emails'), function ($email) use ($rgdb, $me, $uuid, $role) {
				return ExpCollab::invite($rgdb, $me, $uuid, $email, $role);
			});
		} elseif ($action === 'role') {
			$who = ExpCollab::changeRole($rgdb, $me, $uuid, (int)$post('pkey'), $post('role'));
			$result = array('ok' => true, 'text' => $who['name'] . ' is now ' . RgGroups::roleLabel($post('role')) . '.');
		} elseif ($action === 'remove') {
			$was = ExpCollab::remove($rgdb, $me, $uuid, (int)$post('pkey'));
			$result = array('ok' => true, 'text' => $was === 'active'
				? 'Removed from the project. What they entered stays.'
				: ($was === 'invited' ? 'The invitation was withdrawn.' : 'Cleared.'));
		}
	} catch (RgError $e) {
		$result = array('ok' => false, 'text' => $e->getMessage());
	}
}

if ($post('ajax') === '1') {
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	echo json_encode($result);
	exit();
}

// Shown once by the page for this project, or by My StraboExperimental Data ('')
$_SESSION['exp_collab_result'] = $result + array('project' => $onList ? '' : $uuid);
header('Location: ' . ($onList ? '/my_experimental_data' : '/experimental_collaborators?p=' . urlencode($uuid)));
exit();
