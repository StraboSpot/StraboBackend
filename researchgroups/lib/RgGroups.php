<?php
/**
 * File: RgGroups.php
 * Description: Research Groups: the groups themselves and who belongs to
 *              them (tables in schema strabogroups, sql/research_groups.sql).
 *
 *              A group has one owner, any number of managers, and members
 *              with a level (editor, contributor, viewer). The rules:
 *                - The owner renames and deletes the group, names and removes
 *                  managers, and does everything a manager does.
 *                - A manager invites people as editor, contributor or viewer,
 *                  changes those levels, and removes those people. A manager
 *                  cannot act on the owner or on another manager.
 *                - Anyone but the owner can leave.
 *                - Only existing StraboSpot accounts are invited, and an
 *                  invitation gives nothing until it is accepted.
 *              Every function takes an MsDb and the acting user's pkey, and
 *              throws RgError (errorCode + a message fit to show).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/../../microsync/lib/MsDb.php';
require_once __DIR__ . '/RgPilot.php';

class RgError extends Exception {
	public $errorCode;
	public function __construct($errorCode, $message) {
		parent::__construct($message);
		$this->errorCode = $errorCode;
	}
}

class RgGroups {

	/** Levels a manager gives; the owner also gives 'manager'. */
	const LEVELS = array('editor', 'contributor', 'viewer');

	const ROLE_LABEL = array(
		'owner'       => 'Owner',
		'manager'     => 'Manager',
		'editor'      => 'Editor',
		'contributor' => 'Contributor',
		'viewer'      => 'Viewer',
	);

	const ROLE_TEXT = array(
		'manager'     => 'Manager (you can add your own projects to the group, invite and remove people, and change anything in the group\'s projects)',
		'editor'      => 'Editor (you can add, change, and delete anything in the group\'s projects, and add your own projects to the group)',
		'contributor' => 'Contributor (you can add to the group\'s projects, change or delete what you added, and add your own projects to the group)',
		'viewer'      => 'Viewer (you can see everything in the group\'s projects)',
	);

	const NAME_MAX = 120;
	const DESCRIPTION_MAX = 2000;
	const SITE = 'https://strabospot.org';

	// ---------------------------------------------------------------- groups

	/** Make a group owned by $me; answers its id. */
	public static function create($db, $me, $name, $description = '') {
		if (!RgPilot::canStart($me)) {
			throw new RgError('forbidden', RgPilot::REFUSAL);
		}
		list($name, $description) = self::cleanText($name, $description);
		$db->begin();
		try {
			$gid = (int)$db->val(
				"INSERT INTO strabogroups.groups (uuid, name, description, created_by) VALUES ($1, $2, $3, $4) RETURNING id",
				array(self::uuid4(), $name, $description, $me));
			$db->q(
				"INSERT INTO strabogroups.members (group_id, user_pkey, role, state, invited_by, responded_at)
				 VALUES ($1, $2, 'owner', 'active', $2, now())",
				array($gid, $me));
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			throw $e;
		}
		return $gid;
	}

	/**
	 * The group as an active member sees it: id, uuid, name, description,
	 * role (mine), owner_pkey. Throws not_found for anyone else, so a
	 * stranger cannot tell whether a group exists.
	 */
	public static function group($db, $gid, $me, $lock = false) {
		$g = $db->row(
			"SELECT g.id, g.uuid, g.name, g.description, g.created_at, m.role,
			        (SELECT o.user_pkey FROM strabogroups.members o
			          WHERE o.group_id = g.id AND o.role = 'owner' AND o.state = 'active') AS owner_pkey
			   FROM strabogroups.groups g
			   JOIN strabogroups.members m ON m.group_id = g.id AND m.user_pkey = $2 AND m.state = 'active'
			  WHERE g.id = $1 AND g.deleted_at IS NULL" . ($lock ? ' FOR UPDATE OF g' : ''),
			array((int)$gid, (int)$me));
		if ($g === null) {
			throw new RgError('not_found', 'Research group not found.');
		}
		$g['id'] = (int)$g['id'];
		$g['owner_pkey'] = (int)$g['owner_pkey'];
		return $g;
	}

	/** Change the name and description (owner). */
	public static function rename($db, $me, $gid, $name, $description) {
		list($name, $description) = self::cleanText($name, $description);
		$g = self::group($db, $gid, $me);
		if ($g['role'] !== 'owner') {
			throw new RgError('forbidden', 'Only the owner can change the group\'s name and description.');
		}
		$db->q("UPDATE strabogroups.groups SET name = $2, description = $3, modified_at = now() WHERE id = $1",
			array($g['id'], $name, $description));
	}

	/**
	 * Delete the group (owner). The rows are kept; the group no longer shows
	 * and gives nobody access. The projects themselves are not touched.
	 */
	public static function delete($db, $me, $gid) {
		$db->begin();
		try {
			$g = self::group($db, $gid, $me, true);
			if ($g['role'] !== 'owner') {
				throw new RgError('forbidden', 'Only the owner can delete the group.');
			}
			$db->q("UPDATE strabogroups.groups SET deleted_at = now(), deleted_by = $2 WHERE id = $1", array($g['id'], $me));
			RgProjects::tellApps($db, $g['id'], $me);
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			throw $e;
		}
	}

	/** The groups $me is an active member of, the ones they own first. */
	public static function myGroups($db, $me) {
		$rows = $db->rows(
			"SELECT g.id, g.name, g.description, m.role, o.user_pkey AS owner_pkey,
			        (SELECT count(*) FROM strabogroups.members x WHERE x.group_id = g.id AND x.state = 'active') AS member_count,
			        (SELECT count(*) FROM strabogroups.projects p WHERE p.group_id = g.id) AS project_count
			   FROM strabogroups.groups g
			   JOIN strabogroups.members m ON m.group_id = g.id AND m.user_pkey = $1 AND m.state = 'active'
			   JOIN strabogroups.members o ON o.group_id = g.id AND o.role = 'owner' AND o.state = 'active'
			  WHERE g.deleted_at IS NULL
			  ORDER BY CASE m.role WHEN 'owner' THEN 0 WHEN 'manager' THEN 1 ELSE 2 END, lower(g.name), g.id",
			array((int)$me));
		$users = self::users($db, array_column($rows, 'owner_pkey'));
		$out = array();
		foreach ($rows as $r) {
			$out[] = array(
				'id'           => (int)$r['id'],
				'name'         => $r['name'],
				'description'  => $r['description'],
				'role'         => $r['role'],
				'owner'        => self::user($users, (int)$r['owner_pkey']),
				'memberCount'  => (int)$r['member_count'],
				'projectCount' => (int)$r['project_count'],
			);
		}
		return $out;
	}

	// ----------------------------------------------------------- invitations

	/** Invitations waiting for $me: group id, name, role, token, who invited, when. */
	public static function myInvitations($db, $me) {
		$rows = $db->rows(
			"SELECT g.id, g.name, g.description, m.role, m.invite_token, m.invited_by,
			        to_char(m.invited_at, 'Mon DD, YYYY') AS invited_on
			   FROM strabogroups.members m
			   JOIN strabogroups.groups g ON g.id = m.group_id AND g.deleted_at IS NULL
			  WHERE m.user_pkey = $1 AND m.state = 'invited'
			  ORDER BY m.invited_at DESC, g.id",
			array((int)$me));
		$users = self::users($db, array_column($rows, 'invited_by'));
		$out = array();
		foreach ($rows as $r) {
			$out[] = array(
				'id'          => (int)$r['id'],
				'name'        => $r['name'],
				'description' => $r['description'],
				'role'        => $r['role'],
				'token'       => $r['invite_token'],
				'invitedBy'   => self::user($users, (int)$r['invited_by']),
				'invitedOn'   => $r['invited_on'],
			);
		}
		return $out;
	}

	/**
	 * Invite one address. Answers status ('invited' or 'reinvited'), member,
	 * emailed. A pending invitation is sent again with the new role; someone
	 * who declined, left or was removed is invited again.
	 */
	public static function invite($db, $me, $gid, $email, $role) {
		$email = trim((string)$email);
		if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new RgError('bad_request', 'A valid email address is required.');
		}
		$db->begin();
		try {
			$g = self::group($db, $gid, $me, true);
			self::needAssignable($g['role'], $role);
			$invitee = $db->row(
				"SELECT pkey, firstname, email FROM public.users
				  WHERE lower(email) = lower($1) AND deleted = false ORDER BY pkey LIMIT 1",
				array($email));
			if ($invitee === null) {
				throw new RgError('no_account', 'No StraboSpot account uses that email. Ask them to create one, then invite them again.');
			}
			$who = (int)$invitee['pkey'];
			if ($who === (int)$me) {
				throw new RgError('self', 'You are already in this group.');
			}
			$row = self::memberRow($db, $g['id'], $who);
			$token = self::uuid4();
			if ($row === null) {
				$db->q(
					"INSERT INTO strabogroups.members (group_id, user_pkey, role, state, invited_by, invite_token)
					 VALUES ($1, $2, $3, 'invited', $4, $5)",
					array($g['id'], $who, $role, $me, $token));
				$status = 'invited';
			} elseif ($row['state'] === 'active') {
				throw new RgError('already_member', 'This person is already a member; change their role instead.');
			} else {
				// A pending invitation as Manager is the owner's to change
				if ($row['state'] === 'invited') {
					self::needReach($g['role'], $row['role']);
				}
				$status = $row['state'] === 'invited' ? 'reinvited' : 'invited';
				$db->q(
					"UPDATE strabogroups.members
					    SET role = $3, state = 'invited', invited_by = $4, invited_at = now(), responded_at = NULL,
					        removed_at = NULL, removed_by = NULL, role_changed_at = NULL, invite_token = $5
					  WHERE group_id = $1 AND user_pkey = $2",
					array($g['id'], $who, $role, $me, $token));
			}
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			throw $e;
		}
		$emailed = self::mailInvitation($db, $invitee, $me, $g['name'], $role);
		$users = self::users($db, array($who));
		return array(
			'status'  => $status,
			'member'  => array('user' => self::user($users, $who), 'role' => $role, 'state' => 'invited'),
			'emailed' => $emailed,
		);
	}

	/** Accept an invitation; answers the group's id, name and my role. */
	public static function accept($db, $me, $gid, $token) {
		$db->begin();
		try {
			// The group's lock, as for every change: a project added meanwhile must see this person
			$db->q("SELECT 1 FROM strabogroups.groups WHERE id = $1 FOR UPDATE", array((int)$gid));
			$inv = self::openInvitation($db, $me, $gid, $token);
			$db->q(
				"UPDATE strabogroups.members SET state = 'active', responded_at = now(), invite_token = NULL
				  WHERE group_id = $1 AND user_pkey = $2 AND state = 'invited'",
				array($inv['id'], (int)$me));
			RgProjects::tellApps($db, $inv['id'], $me);
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			throw $e;
		}
		return array('id' => (int)$inv['id'], 'name' => $inv['name'], 'role' => $inv['role']);
	}

	/** Decline an invitation; answers the group's id and name. */
	public static function decline($db, $me, $gid, $token) {
		$inv = self::openInvitation($db, $me, $gid, $token);
		$db->q(
			"UPDATE strabogroups.members SET state = 'declined', responded_at = now(), invite_token = NULL
			  WHERE group_id = $1 AND user_pkey = $2 AND state = 'invited'",
			array($inv['id'], (int)$me));
		return array('id' => (int)$inv['id'], 'name' => $inv['name']);
	}

	// --------------------------------------------------------------- members

	/**
	 * The member list of a group from self::group(): active and invited
	 * people (the owner and managers also see declined invitations), each
	 * with canChange (the roles I may give them, empty = none) and canRemove.
	 */
	public static function members($db, $g) {
		$manages = self::manages($g['role']);
		$states = $manages ? array('active', 'invited', 'declined') : array('active', 'invited');
		$rows = $db->rows(
			"SELECT user_pkey, role, state, invited_by FROM strabogroups.members
			  WHERE group_id = $1 AND state = ANY($2::varchar[])
			  ORDER BY CASE role WHEN 'owner' THEN 0 WHEN 'manager' THEN 1 ELSE 2 END,
			           CASE state WHEN 'active' THEN 0 WHEN 'invited' THEN 1 ELSE 2 END, id",
			array($g['id'], '{' . implode(',', $states) . '}'));
		$users = self::users($db, array_column($rows, 'user_pkey'));
		$out = array();
		foreach ($rows as $r) {
			$reach = self::reaches($g['role'], $r['role']);
			$out[] = array(
				'user'      => self::user($users, (int)$r['user_pkey']),
				'role'      => $r['role'],
				'state'     => $r['state'],
				'canChange' => $reach && $r['state'] !== 'declined' ? self::assignable($g['role']) : array(),
				'canRemove' => $reach,
			);
		}
		return $out;
	}

	/** Change a member's role; answers the member. */
	public static function changeRole($db, $me, $gid, $pkey, $role) {
		$db->begin();
		try {
			$g = self::group($db, $gid, $me, true);
			self::needAssignable($g['role'], $role);
			$row = self::memberRow($db, $g['id'], (int)$pkey);
			if ($row === null || !in_array($row['state'], array('active', 'invited'), true)) {
				throw new RgError('not_found', 'That person is not in this group.');
			}
			self::needReach($g['role'], $row['role']);
			$db->q(
				"UPDATE strabogroups.members
				    SET role = $3::varchar,
				        role_changed_at = CASE WHEN state = 'active' AND role <> $3::varchar THEN now() ELSE role_changed_at END
				  WHERE group_id = $1 AND user_pkey = $2",
				array($g['id'], (int)$pkey, $role));
			RgProjects::tellApps($db, $g['id'], $me);
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			throw $e;
		}
		$users = self::users($db, array((int)$pkey));
		return array('user' => self::user($users, (int)$pkey), 'role' => $role, 'state' => $row['state']);
	}

	/**
	 * Remove a member, withdraw an invitation, or clear a declined one.
	 * Answers the state the person was in. $copies gets the copies the group
	 * keeps of their projects; pass it to RgProjects::finishCopies().
	 */
	public static function remove($db, $me, $gid, $pkey, &$copies = null) {
		$copies = array();
		$db->begin();
		try {
			$g = self::group($db, $gid, $me, true);
			$row = self::memberRow($db, $g['id'], (int)$pkey);
			if ($row === null || !in_array($row['state'], array('active', 'invited', 'declined'), true)) {
				throw new RgError('not_found', 'That person is not in this group.');
			}
			self::needReach($g['role'], $row['role']);
			$made = self::takeOut($db, $g, (int)$pkey, 'removed', $me);
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			RgProjects::undoFiles();
			throw RgProjects::told($e);
		}
		$copies = $made;
		return $row['state'];
	}

	/** Leave a group (anyone but the owner). $copies as for remove(). */
	public static function leave($db, $me, $gid, &$copies = null) {
		$copies = array();
		$db->begin();
		try {
			$g = self::group($db, $gid, $me, true);
			if ($g['role'] === 'owner') {
				throw new RgError('owner', 'The owner cannot leave the group. Delete the group if it is no longer needed.');
			}
			$made = self::takeOut($db, $g, (int)$me, 'left', null);
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			RgProjects::undoFiles();
			throw RgProjects::told($e);
		}
		$copies = $made;
	}

	/**
	 * $me closes their StraboSpot account: they leave every group, all in one
	 * step, and waiting invitations are withdrawn. Refused ('owner') while
	 * they own a group: it would be left with nobody in charge. $copies as
	 * for remove(). Call before the account itself is marked deleted.
	 */
	public static function closeAccount($db, $me, &$copies = null) {
		$copies = array();
		$made = array();
		$db->begin();
		try {
			$owned = array_column($db->rows(
				"SELECT g.name FROM strabogroups.members m JOIN strabogroups.groups g ON g.id = m.group_id AND g.deleted_at IS NULL
				  WHERE m.user_pkey = $1 AND m.role = 'owner' AND m.state = 'active' ORDER BY lower(g.name)", array((int)$me)), 'name');
			if (count($owned) > 0) {
				throw new RgError('owner', 'You own ' . (count($owned) === 1 ? 'the research group "' . $owned[0] . '"' : 'the research groups "' . implode('", "', $owned) . '"')
					. '. Delete ' . (count($owned) === 1 ? 'it' : 'them') . ' first (on My Research Groups), then delete your account.');
			}
			foreach ($db->rows(
				"SELECT m.group_id, m.state FROM strabogroups.members m JOIN strabogroups.groups g ON g.id = m.group_id AND g.deleted_at IS NULL
				  WHERE m.user_pkey = $1 AND m.state IN ('active', 'invited') ORDER BY m.group_id", array((int)$me)) as $r) {
				if ($r['state'] === 'active') {
					$made = array_merge($made, self::takeOut($db, self::group($db, (int)$r['group_id'], $me, true), (int)$me, 'left', null, 'account'));
				} else {
					$db->q("UPDATE strabogroups.members SET state = 'declined', responded_at = now(), invite_token = NULL WHERE group_id = $1 AND user_pkey = $2",
						array($r['group_id'], (int)$me));
				}
			}
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			RgProjects::undoFiles();
			throw RgProjects::told($e);
		}
		$copies = $made;
	}

	// ----------------------------------------------------------------- rules

	/** Does this role manage people (owner, manager)? */
	public static function manages($role) {
		return $role === 'owner' || $role === 'manager';
	}

	/** The roles someone with $myRole may give. */
	public static function assignable($myRole) {
		if ($myRole === 'owner') {
			return array_merge(array('manager'), self::LEVELS);
		}
		return $myRole === 'manager' ? self::LEVELS : array();
	}

	/** May someone with $myRole change or remove a person whose role is $theirRole? */
	public static function reaches($myRole, $theirRole) {
		if ($myRole === 'owner') {
			return $theirRole !== 'owner';
		}
		return $myRole === 'manager' && in_array($theirRole, self::LEVELS, true);
	}

	public static function roleLabel($role) {
		return isset(self::ROLE_LABEL[$role]) ? self::ROLE_LABEL[$role] : (string)$role;
	}

	// --------------------------------------------------------------- helpers

	private static function needAssignable($myRole, $role) {
		if (!self::manages($myRole)) {
			throw new RgError('forbidden', 'Only the group\'s owner and managers can do this.');
		}
		if (!in_array($role, self::assignable($myRole), true)) {
			if ($role === 'manager') {
				throw new RgError('forbidden', 'Only the group\'s owner can name a manager.');
			}
			throw new RgError('bad_request', 'The role must be Manager, Editor, Contributor or Viewer.');
		}
	}

	private static function needReach($myRole, $theirRole) {
		if (!self::manages($myRole)) {
			throw new RgError('forbidden', 'Only the group\'s owner and managers can do this.');
		}
		if (!self::reaches($myRole, $theirRole)) {
			throw new RgError('forbidden', $theirRole === 'owner'
				? 'The owner cannot be changed or removed.'
				: 'Only the group\'s owner can change or remove a manager.');
		}
	}

	/**
	 * End someone's membership ($g from self::group). Projects they added
	 * leave the group with them (they are theirs) and the group keeps a copy
	 * of each; their per-project levels are cleared. Answers the copies.
	 */
	private static function takeOut($db, $g, $pkey, $state, $by, $how = null) {
		$gid = $g['id'];
		$db->q(
			"UPDATE strabogroups.members
			    SET state = $3, removed_at = now(), removed_by = $4, invite_token = NULL
			  WHERE group_id = $1 AND user_pkey = $2",
			array($gid, $pkey, $state, $by));
		$copies = RgProjects::leaveWith($db, $g, $pkey, $how === null ? $state : $how, $by === null ? $pkey : $by);
		$db->q(
			"DELETE FROM strabogroups.project_access a USING strabogroups.projects p
			  WHERE a.group_project_id = p.id AND p.group_id = $1 AND a.user_pkey = $2",
			array($gid, $pkey));
		RgProjects::tellApps($db, $gid, $by === null ? $pkey : $by);
		return $copies;
	}

	private static function memberRow($db, $gid, $pkey) {
		return $db->row("SELECT role, state FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2",
			array((int)$gid, (int)$pkey));
	}

	/** My invitation to a live group, matched by its token. Throws 'closed'. */
	private static function openInvitation($db, $me, $gid, $token) {
		$inv = is_string($token) && $token !== '' ? $db->row(
			"SELECT g.id, g.name, m.role
			   FROM strabogroups.members m
			   JOIN strabogroups.groups g ON g.id = m.group_id AND g.deleted_at IS NULL
			  WHERE m.group_id = $1 AND m.user_pkey = $2 AND m.state = 'invited' AND m.invite_token = $3",
			array((int)$gid, (int)$me, $token)) : null;
		if ($inv === null) {
			throw new RgError('closed', 'This invitation is no longer open.');
		}
		return $inv;
	}

	private static function cleanText($name, $description) {
		$name = trim(preg_replace('/\s+/', ' ', (string)$name));
		$description = trim((string)$description);
		if ($name === '') {
			throw new RgError('bad_request', 'Please give the group a name.');
		}
		if (mb_strlen($name) > self::NAME_MAX) {
			throw new RgError('bad_request', 'The name can be at most ' . self::NAME_MAX . ' characters.');
		}
		if (mb_strlen($description) > self::DESCRIPTION_MAX) {
			throw new RgError('bad_request', 'The description can be at most ' . self::DESCRIPTION_MAX . ' characters.');
		}
		return array($name, $description);
	}

	/** pkey => (pkey, name, email) for the given accounts. */
	public static function users($db, $pkeys) {
		$pkeys = array_values(array_unique(array_map('intval', $pkeys)));
		if (count($pkeys) === 0) {
			return array();
		}
		$out = array();
		foreach ($db->rows(
			"SELECT pkey, firstname, lastname, email FROM public.users WHERE pkey = ANY($1::int[])",
			array('{' . implode(',', $pkeys) . '}')) as $u) {
			$name = trim($u['firstname'] . ' ' . $u['lastname']);
			$out[(int)$u['pkey']] = array(
				'pkey'  => (int)$u['pkey'],
				'name'  => $name !== '' ? $name : (string)$u['email'],
				'email' => (string)$u['email'],
			);
		}
		return $out;
	}

	public static function user($users, $pkey) {
		return isset($users[$pkey]) ? $users[$pkey] : array('pkey' => (int)$pkey, 'name' => 'A StraboSpot user', 'email' => '');
	}

	/** "Jane Doe (jane@x.edu)" for emails. */
	private static function whoText($db, $pkey) {
		$u = self::user(self::users($db, array($pkey)), (int)$pkey);
		return $u['email'] !== '' && $u['name'] !== $u['email'] ? $u['name'] . ' (' . $u['email'] . ')' : $u['name'];
	}

	private static function uuid4() {
		$b = random_bytes(16);
		$b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
		$b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
		$h = bin2hex($b);
		return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
	}

	/** Email the invitation; true when sent or filed. Never throws. */
	private static function mailInvitation($db, $invitee, $inviterPkey, $groupName, $role) {
		try {
			require_once __DIR__ . '/../../includes/StraboMail.php';
			$who = self::whoText($db, $inviterPkey);
			$first = trim((string)$invitee['firstname']);
			$m = StraboMail::render(array(
				'title'    => 'You are invited to a StraboSpot research group',
				'greeting' => 'Hi ' . ($first !== '' ? $first : 'there') . ',',
				'intro'    => array("$who has invited you to join the research group \"$groupName\" on StraboSpot."),
				'facts'    => array(
					'Research group' => $groupName,
					'Invited by'     => $who,
					'Role'           => self::ROLE_TEXT[$role],
				),
				'button'   => array('Review the invitation', self::SITE . '/my_research_groups'),
				'after'    => array(
					'You can accept or decline it on your My Research Groups page. Nothing changes in your account until you accept.',
					'Once accepted, the group\'s projects appear with your own and you can work in them together with the other members.',
				),
				'site_url' => self::SITE,
				'footer'   => 'You received this because ' . $who . ' invited the StraboSpot account ' . $invitee['email']
					. ' to a research group. If you were not expecting it, you can decline it or simply ignore this message.',
			));
			return StraboMail::send($invitee['email'], "$who invited you to the research group \"$groupName\" on StraboSpot", $m,
				array('to_name' => $first)) !== 'none';
		} catch (Exception $e) {
			error_log('research groups invite: mail to ' . $invitee['email'] . ' failed: ' . $e->getMessage());
			return false;
		}
	}
}

require_once __DIR__ . '/RgProjects.php'; // each needs the other
