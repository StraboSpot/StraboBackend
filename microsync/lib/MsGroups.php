<?php
/**
 * File: MsGroups.php
 * Description: StraboMicro projects in a Research Group (researchgroups/).
 *
 *              The group fills in the project's member list (micro_members),
 *              which is all the sync API and the app look at. refresh() is
 *              the one place that does so: it works out who should be on the
 *              list and makes it so, inside the transaction of the change
 *              that caused it (someone joined or left, a level changed, the
 *              project was added or taken out, the group was deleted).
 *
 *                - Rows it writes carry group_id. Rows made by hand (the
 *                  owner's, removed collaborators) stay as they are, except
 *                  that an ended one becomes the group's when that person is
 *                  in the group.
 *                - Levels: RgProjects::level's rule. The group's owner and
 *                  managers are Editors; the project's owner stays its Owner.
 *                - A person who has their own project with the same id on
 *                  StraboSpot cannot be on the list (P0-14, as for an
 *                  invitation). leftOut() names them for the group's page.
 *                - While a project is in a group its list is changed there
 *                  only: refuse() stops the other ways (the app's
 *                  Collaborators, the website page, join links, leaving,
 *                  transfer, deleting the project).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/MsHttp.php';
require_once __DIR__ . '/MsDb.php';
require_once __DIR__ . '/MsStore.php';

class MsGroups {

	/** The research group the project is in (id, name), or null. */
	public static function groupOf($db, $pid) {
		$g = $db->row(
			"SELECT g.id, g.name FROM strabogroups.projects gp
			   JOIN strabogroups.groups g ON g.id = gp.group_id AND g.deleted_at IS NULL
			  WHERE gp.app = 'micro' AND gp.project_id = $1",
			array((string)(int)$pid));
		return $g === null ? null : array('id' => (int)$g['id'], 'name' => $g['name']);
	}

	/**
	 * Throw 409 in_group while the project is in a research group. $what
	 * finishes the message. Rolls back an open transaction.
	 */
	public static function refuse($db, $pid, $what) {
		$g = self::groupOf($db, $pid);
		if ($g === null) {
			return;
		}
		$db->rollback();
		throw new MsHttpError(409, 'in_group', 'This project is in the research group "' . $g['name'] . '". ' . $what,
			array('group' => $g));
	}

	const ON_THE_GROUP_PAGE = 'Its people and their roles are managed on the group\'s page on strabospot.org (My Research Groups).';

	/**
	 * Who should be on the project's list through its group: user pkey =>
	 * array(role, group_id, invited_by). Leaves out people with their own
	 * copy, unless they are already on the list through the group.
	 */
	private static function wanted($db, $pid) {
		$out = array();
		foreach ($db->rows(self::PEOPLE . ' AND (NOT ' . self::HAS_COPY . ' OR EXISTS (
				SELECT 1 FROM strabomicro.micro_members x WHERE x.project_id = p.id AND x.user_pkey = m.user_pkey
				   AND x.state = \'active\' AND x.group_id = g.id))', array((int)$pid)) as $r) {
			if (in_array($r['level'], array('editor', 'contributor', 'viewer'), true)) {
				$out[(int)$r['user_pkey']] = array('role' => $r['level'], 'group_id' => (int)$r['group_id'], 'invited_by' => (int)$r['added_by']);
			}
		}
		return $out;
	}

	/** Active people of the project's group but its owner, with their level; $1 = pid. */
	const PEOPLE =
		"SELECT m.user_pkey, g.id AS group_id, gp.added_by,
		        CASE WHEN m.role IN ('owner', 'manager') THEN 'editor' ELSE COALESCE(NULLIF(a.access, 'default'), m.role) END AS level
		   FROM strabomicro.micro_projectmetadata p
		   JOIN strabogroups.projects gp ON gp.app = 'micro' AND gp.project_id = p.id::text
		   JOIN strabogroups.groups g ON g.id = gp.group_id AND g.deleted_at IS NULL
		   JOIN strabogroups.members m ON m.group_id = g.id AND m.state = 'active'
		   JOIN public.users u ON u.pkey = m.user_pkey AND u.deleted = false
		   LEFT JOIN strabogroups.project_access a ON a.group_project_id = gp.id AND a.user_pkey = m.user_pkey
		  WHERE p.id = $1 AND m.user_pkey <> p.userpkey";

	const HAS_COPY =
		"EXISTS (SELECT 1 FROM strabomicro.micro_projectmetadata q
		          WHERE q.userpkey = m.user_pkey AND q.strabo_id = p.strabo_id AND q.id <> p.id)";

	/** The people a change is needed for: array(put => pkey => wanted, end => pkeys). */
	public static function difference($db, $pid) {
		$want = self::wanted($db, $pid);
		$have = array();
		foreach ($db->rows("SELECT user_pkey, role, state, group_id FROM strabomicro.micro_members WHERE project_id = $1", array((int)$pid)) as $r) {
			$have[(int)$r['user_pkey']] = $r;
		}
		$put = array();
		foreach ($want as $pkey => $w) {
			$h = isset($have[$pkey]) ? $have[$pkey] : null;
			if ($h !== null && $h['state'] === 'active' && $h['group_id'] === null) {
				continue; // on the list by hand: not the group's to change
			}
			if ($h === null || $h['state'] !== 'active' || $h['role'] !== $w['role'] || (int)$h['group_id'] !== $w['group_id']) {
				$put[$pkey] = $w;
			}
		}
		$end = array();
		foreach ($have as $pkey => $h) {
			if ($h['group_id'] !== null && !isset($want[$pkey])) {
				$end[] = $pkey;
			}
		}
		return array('put' => $put, 'end' => $end);
	}

	/**
	 * Make the project's list match its group. $by: who caused the change
	 * (the app tells a removed person who removed them; themselves = they
	 * left), or null. Needs the caller's transaction; takes the project's lock.
	 * Answers the number of people changed.
	 */
	public static function refresh($db, $pid, $by) {
		if (!$db->inTransaction()) {
			throw new Exception('MsGroups::refresh needs a transaction');
		}
		$pid = (int)$pid;
		MsStore::lockProject($db, $pid);
		$d = self::difference($db, $pid);
		foreach ($d['put'] as $pkey => $w) {
			$db->q(
				"INSERT INTO strabomicro.micro_members AS o (project_id, user_pkey, role, state, invited_by, responded_at, group_id)
				 VALUES ($1, $2, $3, 'active', $4, now(), $5)
				 ON CONFLICT (project_id, user_pkey) DO UPDATE
				    SET role = EXCLUDED.role, group_id = EXCLUDED.group_id, invited_by = EXCLUDED.invited_by,
				        role_changed_at = CASE WHEN o.state <> 'active' THEN NULL
				                               WHEN o.role <> EXCLUDED.role THEN now() ELSE o.role_changed_at END,
				        responded_at = CASE WHEN o.state <> 'active' THEN now() ELSE o.responded_at END,
				        state = 'active', removed_at = NULL, removed_by = NULL, invite_token = NULL",
				array($pid, $pkey, $w['role'], $w['invited_by'], $w['group_id']));
		}
		foreach ($d['end'] as $pkey) {
			$db->q(
				"UPDATE strabomicro.micro_members SET state = 'removed', removed_at = now(), removed_by = $3, group_id = NULL
				  WHERE project_id = $1 AND user_pkey = $2",
				array($pid, $pkey, $by === null ? null : (int)$by));
		}
		$n = count($d['put']) + count($d['end']);
		if ($n > 0) {
			MsLive::members($db, $pid);
		}
		return $n;
	}

	/** refresh() for every StraboMicro project of a group (always in the same order, so two changes cannot block each other). */
	public static function refreshGroup($db, $gid, $by) {
		foreach (self::projectsOf($db, $gid) as $pid) {
			self::refresh($db, $pid, $by);
		}
	}

	/**
	 * For the group's page: put right what changed outside the group, such as
	 * someone deleting their own copy of a project. Writes only when needed;
	 * never throws.
	 */
	public static function catchUp($db, $gid) {
		foreach (self::projectsOf($db, $gid) as $pid) {
			try {
				$d = self::difference($db, $pid);
				if (count($d['put']) + count($d['end']) > 0) {
					$db->begin();
					self::refresh($db, $pid, null);
					$db->commit();
				}
			} catch (Exception $e) {
				$db->rollback();
				error_log("research group $gid, StraboMicro project $pid: " . $e->getMessage());
			}
		}
	}

	public static function projectsOf($db, $gid) {
		return array_map('intval', array_column($db->rows(
			"SELECT p.id FROM strabogroups.projects gp JOIN strabomicro.micro_projectmetadata p ON p.id::text = gp.project_id
			  WHERE gp.group_id = $1 AND gp.app = 'micro' ORDER BY p.id", array((int)$gid)), 'id'));
	}

	/** People of the group who are not on this project's list because they have their own copy of it: pkeys. */
	public static function leftOut($db, $pid) {
		$rows = $db->rows(
			self::PEOPLE . ' AND ' . self::HAS_COPY . " AND NOT EXISTS (SELECT 1 FROM strabomicro.micro_members x
			                    WHERE x.project_id = p.id AND x.user_pkey = m.user_pkey AND x.state = 'active')", array((int)$pid));
		return array_map('intval', array_column(array_filter($rows, function ($r) { return $r['level'] !== 'none'; }), 'user_pkey'));
	}

	/**
	 * Compare every list with its group (the check tool and the tests): one
	 * line per difference, empty when all is as it should be.
	 */
	public static function check($db) {
		$pids = array_unique(array_map('intval', array_merge(
			array_column($db->rows("SELECT DISTINCT project_id AS id FROM strabomicro.micro_members WHERE group_id IS NOT NULL"), 'id'),
			array_column($db->rows(
				"SELECT p.id FROM strabogroups.projects gp JOIN strabomicro.micro_projectmetadata p ON p.id::text = gp.project_id WHERE gp.app = 'micro'"), 'id'))));
		sort($pids);
		$out = array();
		foreach ($pids as $pid) {
			$d = self::difference($db, $pid);
			foreach ($d['put'] as $pkey => $w) {
				$out[] = array('pid' => $pid, 'user' => $pkey, 'text' => "project $pid: person $pkey should be " . $w['role'] . ' through group ' . $w['group_id']);
			}
			foreach ($d['end'] as $pkey) {
				$out[] = array('pid' => $pid, 'user' => $pkey, 'text' => "project $pid: person $pkey should no longer be on the list");
			}
		}
		return $out;
	}
}
