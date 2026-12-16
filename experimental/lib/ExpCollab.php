<?php
/**
 * File: ExpCollab.php
 * Description: Direct collaborators of a StraboExperimental project (table
 *              straboexp.collaborators, sql/research_groups.sql): one person
 *              works with one or two others on one project, without a
 *              research group. The rules:
 *                - The project's owner invites people by email as editor,
 *                  contributor or viewer, changes those levels, and removes
 *                  people. The levels mean what they mean in a research group.
 *                - Only existing StraboSpot accounts are invited, and an
 *                  invitation gives nothing until it is accepted.
 *                - A collaborator can leave.
 *                - A project is shared one way only: with collaborators or
 *                  through a research group, never both. A waiting invitation
 *                  counts as sharing. RgProjects::add holds the other half of
 *                  the rule, under the same lock (lockProject).
 *              A project is named by its uuid (its pkey changes when a
 *              version is restored). exp_access.php asks levels() for what a
 *              person may do. Every function that changes something throws
 *              RgError (errorCode + a message fit to show).
 *
 * @package    StraboExperimental
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 */

require_once __DIR__ . '/../../researchgroups/lib/RgProjects.php';

class ExpCollab {

	const LEVEL_TEXT = array(
		'editor'      => 'Editor (you can add, change, and delete any experiment in the project)',
		'contributor' => 'Contributor (you can add experiments, and change or delete the ones you added)',
		'viewer'      => 'Viewer (you can see everything in the project)',
	);

	// ------------------------------------------------------------ the answer

	/**
	 * What $user may do as a direct collaborator: project uuid => level.
	 * With $uuids null, every project they collaborate on.
	 */
	public static function levels($db, $user, $uuids = null) {
		$user = (int)$user;
		if ($user <= 0 || ($uuids !== null && count($uuids) === 0)) {
			return array();
		}
		$out = array();
		foreach ($db->rows(
			"SELECT project_uuid, role FROM straboexp.collaborators WHERE user_pkey = $1 AND state = 'active'", array($user)) as $r) {
			if ($uuids === null || in_array($r['project_uuid'], $uuids, true)) {
				$out[$r['project_uuid']] = $r['role'];
			}
		}
		return $out;
	}

	/**
	 * How many people each of $owner's projects is shared with:
	 * project uuid => array(active, invited). Projects shared with nobody
	 * are left out.
	 */
	public static function counts($db, $owner) {
		$out = array();
		foreach ($db->rows(
			"SELECT c.project_uuid, sum(CASE WHEN c.state = 'active' THEN 1 ELSE 0 END) AS active,
			        sum(CASE WHEN c.state = 'invited' THEN 1 ELSE 0 END) AS invited
			   FROM straboexp.collaborators c
			   JOIN straboexp.project p ON p.uuid = c.project_uuid AND p.userpkey = $1
			  WHERE c.state IN ('active', 'invited') GROUP BY c.project_uuid", array((int)$owner)) as $r) {
			$out[$r['project_uuid']] = array('active' => (int)$r['active'], 'invited' => (int)$r['invited']);
		}
		return $out;
	}

	/** Is the project shared with anyone directly (a waiting invitation counts)? */
	public static function isShared($db, $uuid) {
		return $db->row("SELECT 1 AS x FROM straboexp.collaborators WHERE project_uuid = $1 AND state IN ('active', 'invited') LIMIT 1",
			array((string)$uuid)) !== null;
	}

	/**
	 * Held until the transaction ends by everything that shares a project,
	 * so that "with collaborators" and "in a group" cannot both be decided
	 * in the same moment.
	 */
	public static function lockProject($db, $uuid) {
		$db->q("SELECT pg_advisory_xact_lock(hashtext($1))", array('exp-share:' . $uuid));
	}

	// ------------------------------------------------------------- the page

	/**
	 * The project as $me sees it: uuid, pkey, name, owner_pkey, role ('owner'
	 * or my level). Throws not_found for everyone else.
	 */
	public static function project($db, $uuid, $me) {
		$p = $db->row("SELECT uuid, pkey, name, userpkey FROM straboexp.project WHERE uuid = $1", array((string)$uuid));
		$role = null;
		if ($p !== null) {
			$levels = self::levels($db, $me, array($p['uuid']));
			$role = (int)$p['userpkey'] === (int)$me ? 'owner' : (isset($levels[$p['uuid']]) ? $levels[$p['uuid']] : null);
		}
		if ($role === null) {
			throw new RgError('not_found', 'This project was not found, or it is not shared with you.');
		}
		return array('uuid' => $p['uuid'], 'pkey' => (int)$p['pkey'], 'name' => $p['name'], 'owner_pkey' => (int)$p['userpkey'], 'role' => $role);
	}

	/** The owner first, then the collaborators (declined invitations: for the owner only). */
	public static function people($db, $p) {
		$states = $p['role'] === 'owner' ? "'active', 'invited', 'declined'" : "'active', 'invited'";
		$rows = $db->rows(
			"SELECT user_pkey, role, state FROM straboexp.collaborators
			  WHERE project_uuid = $1 AND state IN ($states)
			  ORDER BY CASE state WHEN 'active' THEN 0 WHEN 'invited' THEN 1 ELSE 2 END, id", array($p['uuid']));
		array_unshift($rows, array('user_pkey' => $p['owner_pkey'], 'role' => 'owner', 'state' => 'active'));
		$users = RgGroups::users($db, array_column($rows, 'user_pkey'));
		$out = array();
		foreach ($rows as $r) {
			$out[] = array('user' => RgGroups::user($users, (int)$r['user_pkey']), 'role' => $r['role'], 'state' => $r['state']);
		}
		return $out;
	}

	// ----------------------------------------------------------- invitations

	/** Invitations waiting for $me: project uuid and name, role, token, invitedBy. */
	public static function myInvitations($db, $me) {
		$rows = $db->rows(
			"SELECT c.project_uuid, p.name, c.role, c.invite_token, c.invited_by
			   FROM straboexp.collaborators c JOIN straboexp.project p ON p.uuid = c.project_uuid
			  WHERE c.user_pkey = $1 AND c.state = 'invited' ORDER BY c.invited_at DESC, c.id", array((int)$me));
		$users = RgGroups::users($db, array_column($rows, 'invited_by'));
		$out = array();
		foreach ($rows as $r) {
			$out[] = array('uuid' => $r['project_uuid'], 'name' => $r['name'], 'role' => $r['role'], 'token' => $r['invite_token'],
				'invitedBy' => RgGroups::user($users, (int)$r['invited_by']));
		}
		return $out;
	}

	/**
	 * Invite one address. Answers status ('invited' or 'reinvited') and
	 * emailed. A waiting invitation is sent again with the new level;
	 * someone who declined, left or was removed is invited again.
	 */
	public static function invite($db, $me, $uuid, $email, $role) {
		if (!RgPilot::canStart($me)) {
			throw new RgError('forbidden', RgPilot::REFUSAL);
		}
		self::needLevel($role);
		$email = trim((string)$email);
		if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new RgError('bad_request', 'A valid email address is required.');
		}
		$db->begin();
		try {
			$p = self::owned($db, $uuid, $me);
			$group = RgProjects::groupOf($db, 'experimental', $p['uuid']);
			if ($group !== null) {
				throw new RgError('in_group', 'This project is in the research group "' . $group['name']
					. '". Invite people to the group, or take the project out of it first.');
			}
			$invitee = $db->row(
				"SELECT pkey, firstname, email FROM public.users
				  WHERE lower(email) = lower($1) AND deleted = false ORDER BY pkey LIMIT 1", array($email));
			if ($invitee === null) {
				throw new RgError('no_account', 'No StraboSpot account uses that email. Ask them to create one, then invite them again.');
			}
			$who = (int)$invitee['pkey'];
			if ($who === (int)$me) {
				throw new RgError('self', 'This is your own project.');
			}
			$row = self::person($db, $p['uuid'], $who);
			if ($row !== null && $row['state'] === 'active') {
				throw new RgError('already_member', 'This person is already a collaborator; change their role instead.');
			}
			$db->q(
				"INSERT INTO straboexp.collaborators (project_uuid, user_pkey, role, state, invited_by, invite_token)
				 VALUES ($1, $2, $3, 'invited', $4, $5)
				 ON CONFLICT (project_uuid, user_pkey) DO UPDATE
				    SET role = EXCLUDED.role, state = 'invited', invited_by = EXCLUDED.invited_by, invited_at = now(),
				        invite_token = EXCLUDED.invite_token, responded_at = NULL, removed_at = NULL",
				array($p['uuid'], $who, $role, (int)$me, bin2hex(random_bytes(16))));
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			throw $e;
		}
		return array('status' => $row !== null && $row['state'] === 'invited' ? 'reinvited' : 'invited',
			'emailed' => self::mailInvitation($db, $invitee, $me, $p['name'], $role));
	}

	/** Accept or decline my invitation; answers the project's name and my role. */
	public static function answer($db, $me, $uuid, $token, $accept) {
		$row = $db->row(
			"UPDATE straboexp.collaborators c SET state = $4, responded_at = now(), invite_token = NULL
			   FROM straboexp.project p
			  WHERE p.uuid = c.project_uuid AND c.project_uuid = $1 AND c.user_pkey = $2 AND c.state = 'invited' AND c.invite_token = $3
			 RETURNING p.name, c.role",
			array((string)$uuid, (int)$me, (string)$token, $accept ? 'active' : 'declined'));
		if ($row === null) {
			throw new RgError('not_found', 'This invitation is no longer open. It may have been withdrawn or sent again; reload the page to see.');
		}
		return $row;
	}

	// --------------------------------------------------------------- people

	/** Change someone's level (the owner); answers the user. */
	public static function changeRole($db, $me, $uuid, $pkey, $role) {
		self::needLevel($role);
		$p = self::owned($db, $uuid, $me);
		if ($db->row("UPDATE straboexp.collaborators SET role = $3 WHERE project_uuid = $1 AND user_pkey = $2 AND state IN ('active', 'invited') RETURNING id",
			array($p['uuid'], (int)$pkey, $role)) === null) {
			throw new RgError('not_found', 'That person is not a collaborator on this project.');
		}
		return RgGroups::user(RgGroups::users($db, array((int)$pkey)), (int)$pkey);
	}

	/** Remove someone, withdraw an invitation or clear a declined one (the owner); answers the state they were in. */
	public static function remove($db, $me, $uuid, $pkey) {
		$p = self::owned($db, $uuid, $me);
		$row = self::person($db, $p['uuid'], (int)$pkey);
		if ($row === null || !in_array($row['state'], array('active', 'invited', 'declined'), true)) {
			throw new RgError('not_found', 'That person is not a collaborator on this project.');
		}
		self::takeOut($db, $p['uuid'], (int)$pkey, 'removed');
		return $row['state'];
	}

	/** Leave a project shared with me; answers its name. */
	public static function leave($db, $me, $uuid) {
		$p = self::project($db, $uuid, $me);
		if ($p['role'] === 'owner') {
			throw new RgError('owner', 'This is your own project.');
		}
		self::takeOut($db, $p['uuid'], (int)$me, 'left');
		return $p['name'];
	}

	/** The project is being deleted for good. */
	public static function forget($db, $uuid) {
		$db->q("DELETE FROM straboexp.collaborators WHERE project_uuid = $1", array((string)$uuid));
	}

	// --------------------------------------------------------------- helpers

	/** My own project, for a change; also takes its sharing lock when inside a transaction. */
	private static function owned($db, $uuid, $me) {
		$p = self::project($db, $uuid, $me);
		if ($p['role'] !== 'owner') {
			throw new RgError('forbidden', 'Only the project\'s owner can change who it is shared with.');
		}
		if ($db->inTransaction()) {
			self::lockProject($db, $p['uuid']);
		}
		return $p;
	}

	private static function needLevel($role) {
		if (!in_array($role, RgGroups::LEVELS, true)) {
			throw new RgError('bad_request', 'The role must be Editor, Contributor or Viewer.');
		}
	}

	private static function person($db, $uuid, $pkey) {
		return $db->row("SELECT role, state FROM straboexp.collaborators WHERE project_uuid = $1 AND user_pkey = $2", array($uuid, (int)$pkey));
	}

	private static function takeOut($db, $uuid, $pkey, $state) {
		$db->q("UPDATE straboexp.collaborators SET state = $3, removed_at = now(), invite_token = NULL WHERE project_uuid = $1 AND user_pkey = $2",
			array($uuid, (int)$pkey, $state));
	}

	/** Email the invitation; true when sent or filed. Never throws. */
	private static function mailInvitation($db, $invitee, $inviter, $projectName, $role) {
		try {
			require_once __DIR__ . '/../../includes/StraboMail.php';
			$u = RgGroups::user(RgGroups::users($db, array((int)$inviter)), (int)$inviter);
			$who = $u['email'] !== '' && $u['name'] !== $u['email'] ? $u['name'] . ' (' . $u['email'] . ')' : $u['name'];
			$first = trim((string)$invitee['firstname']);
			$m = StraboMail::render(array(
				'title'    => 'You are invited to collaborate on a StraboExperimental project',
				'greeting' => 'Hi ' . ($first !== '' ? $first : 'there') . ',',
				'intro'    => array("$who has invited you to collaborate on the StraboExperimental project \"$projectName\"."),
				'facts'    => array(
					'Project'    => $projectName,
					'Invited by' => $who,
					'Role'       => self::LEVEL_TEXT[$role],
				),
				'button'   => array('Review the invitation', RgGroups::SITE . '/my_experimental_data'),
				'after'    => array(
					'You can accept or decline it at the top of your My StraboExperimental Data page. Nothing changes in your account until you accept.',
					'Once accepted, the project appears on that page with your own projects.',
				),
				'site_url' => RgGroups::SITE,
				'footer'   => 'You received this because ' . $who . ' invited the StraboSpot account ' . $invitee['email']
					. ' to a project. If you were not expecting it, you can decline it or simply ignore this message.',
			));
			return StraboMail::send($invitee['email'], "$who invited you to collaborate on \"$projectName\" in StraboSpot", $m,
				array('to_name' => $first)) !== 'none';
		} catch (Exception $e) {
			error_log('experimental collaborators: mail to ' . $invitee['email'] . ' failed: ' . $e->getMessage());
			return false;
		}
	}
}
