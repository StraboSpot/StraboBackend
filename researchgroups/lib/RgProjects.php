<?php
/**
 * File: RgProjects.php
 * Description: Research Groups: the projects in a group and what each member
 *              may do in them.
 *
 *              The rules:
 *                - Every member but a Viewer adds projects, and only projects
 *                  they own. A project sits in one group at most and keeps its
 *                  own owner.
 *                - A project shared with individual collaborators
 *                  (experimental/lib/ExpCollab.php) cannot be added, and one in
 *                  a group cannot be shared that way.
 *                - The project's owner takes it out again; so does the
 *                  group's owner. A member who leaves takes theirs along.
 *                - The group may keep a copy, owned by the group's owner, in
 *                  the project's place (experimental/lib/ExpProjectCopy.php):
 *                  always when the member leaves, is removed or closes their
 *                  account; when they take the project out but stay, only if
 *                  someone else worked in it; when the group's owner takes it
 *                  out, as that person chooses. Never of the group owner's
 *                  own project, and not when the group is deleted.
 *                - Every active member has a level in each project: their
 *                  role in the group (owner and managers count as editor),
 *                  unless the project's owner or the group's owner set a
 *                  different level for them on that project: editor,
 *                  contributor, viewer, or none (the project is hidden from
 *                  them). The latest change counts; who made it and when is
 *                  kept, also for a change back to the group role.
 *              level() is the one question every application asks. The
 *              project's own owner is not answered here: each application
 *              knows its owners.
 *
 *              Applications: 'experimental' (project id = straboexp.project
 *              uuid), 'micro' (project id = micro_projectmetadata id; its
 *              side is in RgMicro.php) and 'field' (project id =
 *              "<owner's pkey>-<id>"; RgField.php).
 *
 *              StraboExperimental asks level() on every request. StraboMicro
 *              and StraboField read their own lists, so each change here is
 *              written to that list in the same transaction
 *              (microsync/lib/MsGroups.php, RgField::refresh).
 *
 *              A StraboField project that others in the group can change leaves
 *              some days later, so that unsent field work can still be
 *              uploaded, and its copy is made in the background
 *              (RgFieldLeaving.php).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/RgGroups.php';
require_once __DIR__ . '/RgMicro.php';
require_once __DIR__ . '/RgField.php';
require_once __DIR__ . '/RgFieldLeaving.php';

class RgProjects {

	const APPS = array('field', 'micro', 'experimental');

	const APP_LABEL = array('experimental' => 'StraboExperimental', 'field' => 'StraboField', 'micro' => 'StraboMicro');

	/** What the project's owner and the group's owner may set for one member on one project. */
	const ACCESS = array('editor', 'contributor', 'viewer', 'none');

	const ACCESS_LABEL = array('editor' => 'Editor', 'contributor' => 'Contributor', 'viewer' => 'Viewer', 'none' => 'No access');

	// ------------------------------------------------------------ the answer

	/**
	 * What $user may do in a project through a research group: null, or
	 * level ('editor', 'contributor' or 'viewer'), group_id, group_name.
	 */
	public static function level($db, $user, $app, $projectId) {
		$levels = self::levels($db, $user, $app, array((string)$projectId));
		return isset($levels[(string)$projectId]) ? $levels[(string)$projectId] : null;
	}

	/**
	 * level() for many projects at once: project id => level, group_id,
	 * group_name. With $projectIds null, every project of the application
	 * that $user reaches through a group.
	 */
	public static function levels($db, $user, $app, $projectIds = null) {
		$user = (int)$user;
		if ($user <= 0 || ($projectIds !== null && count($projectIds) === 0)) {
			return array();
		}
		$params = array($user, $app);
		$only = '';
		if ($projectIds !== null) {
			$params[] = self::textArray($projectIds);
			$only = ' AND gp.project_id = ANY($3::varchar[])';
		}
		$out = array();
		foreach ($db->rows(
			"SELECT gp.project_id, g.id AS group_id, g.name AS group_name,
			        CASE WHEN m.role IN ('owner', 'manager') THEN 'editor' ELSE COALESCE(NULLIF(a.access, 'default'), m.role) END AS level
			   FROM strabogroups.projects gp
			   JOIN strabogroups.groups g ON g.id = gp.group_id AND g.deleted_at IS NULL
			   JOIN strabogroups.members m ON m.group_id = g.id AND m.user_pkey = $1 AND m.state = 'active'
			   LEFT JOIN strabogroups.project_access a ON a.group_project_id = gp.id AND a.user_pkey = m.user_pkey
			  WHERE gp.app = $2" . $only, $params) as $r) {
			if (in_array($r['level'], RgGroups::LEVELS, true)) {
				$out[$r['project_id']] = array('level' => $r['level'], 'group_id' => (int)$r['group_id'], 'group_name' => $r['group_name']);
			}
		}
		return $out;
	}

	/** The group a project sits in (id, name, owner_pkey), or null. For the project's own pages. */
	public static function groupOf($db, $app, $projectId) {
		$g = $db->row(
			"SELECT g.id, g.name,
			        (SELECT o.user_pkey FROM strabogroups.members o WHERE o.group_id = g.id AND o.role = 'owner' AND o.state = 'active') AS owner_pkey
			   FROM strabogroups.projects gp
			   JOIN strabogroups.groups g ON g.id = gp.group_id AND g.deleted_at IS NULL
			  WHERE gp.app = $1 AND gp.project_id = $2",
			array($app, (string)$projectId));
		return $g === null ? null : array('id' => (int)$g['id'], 'name' => $g['name'], 'owner_pkey' => (int)$g['owner_pkey']);
	}

	// ------------------------------------------------------- add and remove

	/**
	 * Projects of $me that could go into a group: their own, in no group yet.
	 * shared = with individual collaborators, so not until that ends;
	 * synced (StraboMicro only) = false when it cannot be added for that reason.
	 */
	public static function addable($db, $me, $app) {
		self::needApp($app);
		if ($app === 'micro') {
			return RgMicro::addable($db, $me);
		}
		if ($app === 'field') {
			return RgField::addable($db, $me);
		}
		$rows = $db->rows(
			"SELECT p.uuid AS project_id, p.name,
			        EXISTS (SELECT 1 FROM straboexp.collaborators c WHERE c.project_uuid = p.uuid AND c.state IN ('active', 'invited')) AS shared
			   FROM straboexp.project p
			  WHERE p.userpkey = $1
			    AND NOT EXISTS (SELECT 1 FROM strabogroups.projects gp JOIN strabogroups.groups g ON g.id = gp.group_id AND g.deleted_at IS NULL
			                     WHERE gp.app = $2 AND gp.project_id = p.uuid)
			  ORDER BY lower(p.name), p.pkey",
			array((int)$me, $app));
		foreach ($rows as &$r) {
			$r['shared'] = MsDb::bool($r['shared']);
		}
		return $rows;
	}

	/** May someone with this role in the group add projects they own? */
	public static function mayAdd($role) {
		return RgGroups::manages($role) || $role === 'editor' || $role === 'contributor';
	}

	/** Add one of my projects to the group (anyone but a viewer); answers the project's name. */
	public static function add($db, $me, $gid, $app, $projectId) {
		self::needApp($app);
		$db->begin();
		try {
			$g = RgGroups::group($db, $gid, $me, true);
			if (!self::mayAdd($g['role'])) {
				throw new RgError('forbidden', 'Viewers cannot add projects to the group.');
			}
			$p = self::project($db, $app, $projectId);
			if ($p === null || $p['owner_pkey'] !== (int)$me) {
				throw new RgError('not_yours', 'You can add only projects that you own.');
			}
			// Shared one way only (the other half is in ExpCollab::invite)
			if ($app === 'micro') {
				RgMicro::needAddable($db, $p);
			} elseif ($app === 'field') {
				RgField::needAddable($db, $me, $g['id'], $p);
			} else {
				require_once __DIR__ . '/../../experimental/lib/ExpCollab.php';
				ExpCollab::lockProject($db, $p['project_id']);
				if (ExpCollab::isShared($db, $p['project_id'])) {
					throw new RgError('shared', 'This project is shared with individual collaborators. Remove them on its Collaborators page first, then add the project to the group.');
				}
			}
			$there = $db->row(
				"SELECT gp.id, gp.group_id, g.deleted_at FROM strabogroups.projects gp
				   JOIN strabogroups.groups g ON g.id = gp.group_id
				  WHERE gp.app = $1 AND gp.project_id = $2",
				array($app, $p['project_id']));
			if ($there !== null && $there['deleted_at'] === null) {
				throw new RgError('in_group', (int)$there['group_id'] === $g['id']
					? 'This project is already in the group.'
					: 'This project is already in another research group. Take it out of that group first.');
			}
			if ($there !== null) {
				// What a deleted group left behind
				$db->q("DELETE FROM strabogroups.projects WHERE id = $1", array($there['id']));
			}
			$db->q("INSERT INTO strabogroups.projects (group_id, app, project_id, added_by) VALUES ($1, $2, $3, $4)",
				array($g['id'], $app, $p['project_id'], $me));
			self::tellApp($db, $app, $p['project_id'], $me);
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			throw $e;
		}
		return $p['name'];
	}

	/**
	 * Take a project out of the group (its owner, or the group's owner);
	 * answers its name. $keepCopy is the group owner's choice about someone
	 * else's project. $copies gets the copy that was made, if one was; pass
	 * it to finishCopies().
	 */
	public static function remove($db, $me, $gid, $groupProjectId, $keepCopy = false, &$copies = null) {
		$copies = array();
		$db->begin();
		try {
			$g = RgGroups::group($db, $gid, $me, true);
			$gp = self::groupProject($db, $g['id'], $groupProjectId);
			if ($gp['owner_pkey'] !== (int)$me && $g['role'] !== 'owner') {
				throw new RgError('forbidden', 'Only the project\'s owner and the group\'s owner can take a project out of the group.');
			}
			if ($gp['app'] === 'field' && RgFieldLeaving::isLeaving($db, $gp['id'])) {
				throw new RgError('leaving', 'This project is leaving the group already.');
			}
			if ($gp['owner_pkey'] === $g['owner_pkey']) {
				$copy = false;
			} elseif ($gp['owner_pkey'] === (int)$me) {
				$copy = self::othersWorked($db, $gp['project_id'], $gp['app']);
			} else {
				$copy = (bool)$keepCopy;
			}
			$made = self::takeAway($db, $gp, $g, $copy, $gp['owner_pkey'] === (int)$me ? 'taken_out' : 'released', $me);
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			self::undoFiles();
			throw self::told($e);
		}
		$copies = $made === null ? array() : array($made);
		return $gp['name'];
	}

	/**
	 * The projects of $owner leave the group with them, and the group keeps a
	 * copy of each. $how: left, removed or account. Inside the caller's
	 * transaction; answers the copies.
	 */
	public static function leaveWith($db, $g, $owner, $how, $by) {
		$copies = array();
		foreach ($db->rows("SELECT id FROM strabogroups.projects WHERE group_id = $1 AND added_by = $2 ORDER BY id", array($g['id'], (int)$owner)) as $r) {
			try {
				$gp = self::groupProject($db, $g['id'], $r['id']);
			} catch (RgError $e) {
				// Its project no longer exists
				$db->q("DELETE FROM strabogroups.projects WHERE id = $1", array($r['id']));
				continue;
			}
			$copies[] = self::takeAway($db, $gp, $g, true, $how, $by);
		}
		return array_values(array_filter($copies));
	}

	/**
	 * The original leaves the group. With $copy, the copy takes its place, so
	 * the levels set for single people stay as they are.
	 */
	private static function takeAway($db, $gp, $g, $copy, $how, $by) {
		if ($gp['app'] === 'field') {
			$wait = RgField::othersCanEdit($db, $gp['project_id']) || self::othersWorked($db, $gp['project_id'], 'field');
			if ($copy || $wait) {
				// Taken out by its owner before anyone uploaded: known only when the day has come
				$later = !$copy && $how === 'taken_out' && $gp['owner_pkey'] !== $g['owner_pkey'];
				return RgFieldLeaving::plan($db, $gp, $g, $later ? null : $copy, $wait, $how, $by);
			}
		}
		if (!$copy) {
			$db->q("DELETE FROM strabogroups.projects WHERE id = $1", array($gp['id']));
			self::tellApp($db, $gp['app'], $gp['project_id'], $by);
			return null;
		}
		if ($gp['app'] === 'micro') {
			$made = RgMicro::copy($db, $gp['project_id'], $g['owner_pkey'], $how, $g['id'], $by);
		} else {
			require_once __DIR__ . '/../../experimental/lib/ExpProjectCopy.php';
			$made = ExpProjectCopy::make($db, $gp['project_id'], $g['owner_pkey'], $how, $g['id'], $by);
			$made['project_id'] = $made['uuid'];
		}
		$made['app'] = $gp['app'];
		$db->q("UPDATE strabogroups.projects SET project_id = $2, added_by = $3, added_at = now(), others_worked = false WHERE id = $1",
			array($gp['id'], $made['project_id'], $g['owner_pkey']));
		self::tellApp($db, $gp['app'], $gp['project_id'], $by);
		self::tellApp($db, $gp['app'], $made['project_id'], $by);
		return $made;
	}

	/** Who may work in this project changed: StraboMicro and StraboField keep their own lists. Inside the transaction. */
	private static function tellApp($db, $app, $projectId, $by) {
		if ($app === 'micro') {
			MsGroups::refresh($db, (int)$projectId, $by);
		} elseif ($app === 'field') {
			RgField::refresh($db, $projectId);
		}
	}

	/** The same for every project of a group: someone joined, left or got another role, or the group was deleted. */
	public static function tellApps($db, $gid, $by) {
		MsGroups::refreshGroup($db, $gid, $by);
		RgField::refreshGroup($db, $gid);
	}

	/** After the commit: build what the website and the search show of the copies. $site is the site's $db wrapper. */
	public static function finishCopies($site, $copies) {
		$exp = array();
		foreach ((array)$copies as $c) {
			if ($c['app'] === 'micro') {
				MsProjectCopy::finish($c['pid']);
			} elseif ($c['app'] === 'field') {
				RgFieldLeaving::tell($site, $c);
			} else {
				$exp[] = $c;
			}
		}
		if (count($exp) > 0) {
			require_once __DIR__ . '/../../experimental/lib/ExpProjectCopy.php';
			ExpProjectCopy::finish($site, $exp);
		}
		RgFieldLeaving::kick(new MsDb($site));
	}

	/** After a rollback: the files of copies that did not come to be. */
	public static function undoFiles() {
		if (class_exists('MsProjectCopy', false)) {
			MsProjectCopy::undoFiles();
		}
	}

	/** What to tell the person: a refusal as it is, anything else as a copy that could not be made. */
	public static function told($e) {
		if ($e instanceof RgError) {
			return $e;
		}
		error_log('research groups: ' . $e->getMessage());
		return new RgError('failed', 'This could not be done, because the group\'s copy of a project could not be made. Nothing was changed. Please try again, or contact us if it happens again.');
	}

	/** Someone other than the project's owner saved something in it: if it is in a group, the group remembers. */
	public static function noteWork($db, $app, $projectId) {
		$db->q("UPDATE strabogroups.projects SET others_worked = true WHERE app = $1 AND project_id = $2 AND NOT others_worked", array($app, (string)$projectId));
	}

	/** Has anyone but the project's owner entered or changed something in it? */
	public static function othersWorked($db, $projectId, $app = 'experimental') {
		if ($app === 'micro') {
			return RgMicro::othersWorked($db, $projectId);
		}
		if ($app === 'field') {
			return RgField::othersWorked($projectId);
		}
		return MsDb::bool($db->val(
			"SELECT EXISTS (SELECT 1 FROM strabogroups.projects gp WHERE gp.app = 'experimental' AND gp.project_id = $1 AND gp.others_worked)
			     OR EXISTS (
			        SELECT 1 FROM straboexp.experiment e JOIN straboexp.project p ON p.pkey = e.project_pkey
			         WHERE p.uuid = $1
			           AND (COALESCE(e.created_by, p.userpkey) <> p.userpkey OR COALESCE(e.modified_by, p.userpkey) <> p.userpkey
			                OR EXISTS (SELECT 1 FROM jsonb_each(CASE WHEN jsonb_typeof(e.section_meta) = 'object' THEN e.section_meta END) s
			                            WHERE s.value->>'by' <> p.userpkey::text)))", array((string)$projectId)));
	}

	/** A project is being deleted for good: it leaves its group. */
	public static function forget($db, $app, $projectId) {
		$db->q("DELETE FROM strabogroups.projects WHERE app = $1 AND project_id = $2", array($app, (string)$projectId));
	}

	// ------------------------------------------------------------ exceptions

	/**
	 * Set one member's level on one project (the project's owner, or the
	 * group's owner). $access: editor, contributor, viewer, none, or 'default'
	 * for their role in the group. Answers the member (user, role), the
	 * project's name and note (who set it and when, '' = never set).
	 */
	public static function setAccess($db, $me, $gid, $groupProjectId, $pkey, $access) {
		if ($access !== 'default' && !in_array($access, self::ACCESS, true)) {
			throw new RgError('bad_request', 'The level must be Editor, Contributor, Viewer, No access or the group role.');
		}
		$db->begin();
		try {
			$g = RgGroups::group($db, $gid, $me, true);
			$gp = self::groupProject($db, $g['id'], $groupProjectId);
			if ($gp['owner_pkey'] !== (int)$me && $g['role'] !== 'owner') {
				throw new RgError('forbidden', 'Only the project\'s owner and the group\'s owner can change who may do what in it.');
			}
			if ($gp['owner_pkey'] === (int)$pkey) {
				throw new RgError('forbidden', 'This person owns the project and can always change it.');
			}
			$m = $db->row(
				"SELECT role, state FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2 AND state IN ('active', 'invited')",
				array($g['id'], (int)$pkey));
			if ($m === null) {
				throw new RgError('not_found', 'That person is not in this group.');
			}
			if (!in_array($m['role'], RgGroups::LEVELS, true)) {
				throw new RgError('forbidden', 'The group\'s owner and managers can always change every project in the group.');
			}
			$new = $access === $m['role'] ? 'default' : $access;
			$was = $db->val("SELECT access FROM strabogroups.project_access WHERE group_project_id = $1 AND user_pkey = $2",
				array($gp['id'], (int)$pkey));
			// Choosing what already holds changes nothing, and not who set it either
			if ($new !== ($was === null ? 'default' : $was)) {
				$db->q(
					"INSERT INTO strabogroups.project_access (group_project_id, user_pkey, access, set_by) VALUES ($1, $2, $3, $4)
					 ON CONFLICT (group_project_id, user_pkey) DO UPDATE SET access = EXCLUDED.access, set_by = EXCLUDED.set_by, set_at = now()",
					array($gp['id'], (int)$pkey, $new, $me));
				self::tellApp($db, $gp['app'], $gp['project_id'], $me);
			}
			$row = $db->row("SELECT access, set_by, " . self::SET_ON . " AS set_on FROM strabogroups.project_access a WHERE group_project_id = $1 AND user_pkey = $2",
				array($gp['id'], (int)$pkey));
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			throw $e;
		}
		$users = RgGroups::users($db, $row === null ? array((int)$pkey) : array((int)$pkey, $row['set_by']));
		return array('user' => RgGroups::user($users, (int)$pkey), 'role' => $m['role'], 'project' => $gp['name'],
			'access' => $access === 'default' ? $m['role'] : $access, 'note' => $row === null ? '' : self::setNote($row, $users, $me));
	}

	const SET_ON = "to_char(a.set_at, 'Mon DD, YYYY')";

	/** "Set by Maria Lopez, Dec 15, 2026", as $me reads it. */
	private static function setNote($row, $users, $me) {
		$who = (int)$row['set_by'] === (int)$me ? 'you' : RgGroups::user($users, (int)$row['set_by'])['name'];
		return ($row['access'] === 'default' ? 'Set back to the group role by ' : 'Set by ') . $who . ', ' . $row['set_on'];
	}

	// ---------------------------------------------------------------- lists

	/**
	 * The group's projects as $g's member (from RgGroups::group) sees them:
	 * id, app, projectId, name, owner, mine, myLevel ('owner', a level, or
	 * null when hidden from me: those are left out), canRemove, canSetLevels
	 * (the project's owner and the group's owner), othersWorked (someone but
	 * its owner worked in it), origin (what it was copied from, '' = not a
	 * copy), viewable (false: its website pages are not built yet), leftOut (StraboMicro, StraboField: people of the group who cannot open it
	 * because they have their own copy), waits, leaving and guests (StraboField:
	 * it would leave after some days only, RgFieldLeaving::of, and people in this one project only) and for those two:
	 * exceptions (user pkey => access) and setNotes (user pkey => who set the
	 * level and when).
	 */
	public static function listing($db, $g, $me) {
		$me = (int)$me;
		$rows = $db->rows(
			"SELECT gp.id, gp.app, gp.project_id, p.name, p.userpkey AS owner_pkey, p.pkey AS project_pkey,
			        (SELECT count(*) FROM straboexp.experiment e WHERE e.project_pkey = p.pkey) AS item_count
			   FROM strabogroups.projects gp
			   JOIN straboexp.project p ON gp.app = 'experimental' AND p.uuid = gp.project_id
			  WHERE gp.group_id = $1",
			array($g['id']));
		$rows = array_merge($rows, RgMicro::rows($db, $g['id']), RgField::rows($db, $g['id']));
		usort($rows, function ($a, $b) {
			return strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])) ?: (int)$a['id'] - (int)$b['id'];
		});
		if (count($rows) === 0) {
			return array();
		}
		$exceptions = array();
		$setRows = array();
		$people = array_column($rows, 'owner_pkey');
		foreach ($db->rows(
			"SELECT a.group_project_id, a.user_pkey, a.access, a.set_by, " . self::SET_ON . " AS set_on FROM strabogroups.project_access a
			   JOIN strabogroups.projects gp ON gp.id = a.group_project_id
			  WHERE gp.group_id = $1", array($g['id'])) as $a) {
			if ($a['access'] !== 'default') {
				$exceptions[(int)$a['group_project_id']][(int)$a['user_pkey']] = $a['access'];
			}
			$setRows[(int)$a['group_project_id']][(int)$a['user_pkey']] = $a;
			$people[] = $a['set_by'];
		}
		// For the cards: each project's three most recently saved experiments
		$recent = array();
		foreach ($db->rows(
			"SELECT * FROM (
			   SELECT e.pkey, e.project_pkey, e.id AS experiment_id, COALESCE(e.modified_by, e.created_by, e.userpkey) AS saved_by,
			          to_char(e.modified_timestamp AT TIME ZONE 'UTC', 'Mon DD, YYYY') AS saved_on,
			          row_number() OVER (PARTITION BY e.project_pkey ORDER BY e.modified_timestamp DESC, e.pkey DESC) AS place
			     FROM straboexp.experiment e
			     JOIN straboexp.project p ON p.pkey = e.project_pkey
			     JOIN strabogroups.projects gp ON gp.app = 'experimental' AND gp.project_id = p.uuid AND gp.group_id = $1
			 ) x WHERE place <= 3 ORDER BY project_pkey, place", array($g['id'])) as $e) {
			$e['label'] = (string)$e['experiment_id'] !== '' ? $e['experiment_id'] : 'Experiment';
			$recent['experimental'][(int)$e['project_pkey']][] = $e;
			$people[] = $e['saved_by'];
		}
		foreach (RgMicro::recent($db, $g['id']) as $e) {
			$recent['micro'][(int)$e['project_pkey']][] = $e;
			$people[] = $e['saved_by'];
		}
		$leftOut = array();
		$guests = array();
		foreach ($rows as $r) {
			if ($r['app'] === 'micro') {
				$leftOut[(int)$r['id']] = MsGroups::leftOut($db, (int)$r['project_pkey']);
			} elseif ($r['app'] === 'field') {
				$leftOut[(int)$r['id']] = RgField::leftOut($db, $r['project_id']);
				$guests[(int)$r['id']] = RgField::guests($db, $r['project_id']);
				$recent['field'][(int)$r['project_pkey']] = RgField::recent($r['project_id']);
				$people = array_merge($people, array_keys($guests[(int)$r['id']]), array_column($recent['field'][(int)$r['project_pkey']], 'saved_by'));
			} else {
				continue;
			}
			$people = array_merge($people, $leftOut[(int)$r['id']]);
		}
		$leaving = RgFieldLeaving::of($db, $g, $me);
		$users = RgGroups::users($db, $people);
		require_once __DIR__ . '/../../experimental/lib/ExpProjectCopy.php';
		$origins = array();
		foreach (self::APPS as $app) {
			$origins[$app] = ExpProjectCopy::origins($db, array_column(array_filter($rows, function ($r) use ($app) { return $r['app'] === $app; }), 'project_id'), $app);
		}
		$out = array();
		foreach ($rows as $r) {
			$id = (int)$r['id'];
			$mine = (int)$r['owner_pkey'] === $me;
			$ex = isset($exceptions[$id]) ? $exceptions[$id] : array();
			if ($mine) {
				$level = 'owner';
			} elseif (RgGroups::manages($g['role'])) {
				$level = 'editor';
			} else {
				$level = isset($ex[$me]) ? $ex[$me] : $g['role'];
			}
			if ($level === 'none') {
				continue;
			}
			$sets = $mine || $g['role'] === 'owner';
			$notes = array();
			foreach ($sets && isset($setRows[$id]) ? $setRows[$id] : array() as $pkey => $a) {
				$notes[$pkey] = self::setNote($a, $users, $me);
			}
			$out[] = array(
				'id'         => $id,
				'app'        => $r['app'],
				'projectId'  => $r['project_id'],
				'projectKey' => (int)$r['project_pkey'],
				'name'       => $r['name'],
				'itemCount'  => (int)$r['item_count'],
				'viewable'   => !isset($r['built']) || MsDb::bool($r['built']),
				'owner'      => RgGroups::user($users, (int)$r['owner_pkey']),
				'mine'       => $mine,
				'myLevel'    => $level,
				'canRemove'  => $mine || $g['role'] === 'owner',
				'canSetLevels' => $sets,
				'othersWorked' => $mine && $g['role'] !== 'owner' && self::othersWorked($db, $r['project_id'], $r['app']),
				'origin'     => isset($origins[$r['app']][$r['project_id']]) ? $origins[$r['app']][$r['project_id']] : '',
				'leftOut'    => array_map(function ($pkey) use ($users) { return RgGroups::user($users, $pkey); }, isset($leftOut[$id]) ? $leftOut[$id] : array()),
				'waits'      => $r['app'] === 'field' && ($mine || $g['role'] === 'owner') && (RgField::othersCanEdit($db, $r['project_id']) || RgField::othersWorked($r['project_id'])),
				'leaving'    => isset($leaving[$id]) ? $leaving[$id] : null,
				'guests'     => array_map(function ($pkey, $lv) use ($users) { return array('user' => RgGroups::user($users, $pkey), 'level' => $lv); },
					array_keys($guests[$id] ?? array()), array_values($guests[$id] ?? array())),
				'exceptions' => $sets ? $ex : array(),
				'setNotes'   => $notes,
				'recent'     => array_map(function ($e) use ($users) {
					return array('pkey' => isset($e['pkey']) ? (int)$e['pkey'] : null, 'label' => (string)$e['label'], 'savedOn' => $e['saved_on'],
						'savedBy' => RgGroups::user($users, (int)$e['saved_by'])['name']);
				}, isset($recent[$r['app']][(int)$r['project_pkey']]) ? $recent[$r['app']][(int)$r['project_pkey']] : array()),
			);
		}
		return $out;
	}

	/** For each member: how many of the group's projects have a level of their own for them. */
	public static function exceptionCounts($db, $gid) {
		$out = array();
		foreach ($db->rows(
			"SELECT a.user_pkey, count(*) AS n FROM strabogroups.project_access a
			   JOIN strabogroups.projects gp ON gp.id = a.group_project_id
			  WHERE gp.group_id = $1 AND a.access <> 'default' GROUP BY a.user_pkey", array((int)$gid)) as $r) {
			$out[(int)$r['user_pkey']] = (int)$r['n'];
		}
		return $out;
	}

	/** How many members have a level of their own on this project. */
	public static function setCount($db, $groupProjectId) {
		return (int)$db->val("SELECT count(*) FROM strabogroups.project_access WHERE group_project_id = $1 AND access <> 'default'", array((int)$groupProjectId));
	}

	public static function accessLabel($access) {
		return isset(self::ACCESS_LABEL[$access]) ? self::ACCESS_LABEL[$access] : (string)$access;
	}

	/** Take a guest out of one StraboField project (its owner, or the group's owner); answers the project's name. */
	public static function removeGuest($db, $me, $gid, $groupProjectId, $pkey) {
		$db->begin();
		try {
			$g = RgGroups::group($db, $gid, $me, true);
			$gp = self::groupProject($db, $g['id'], $groupProjectId);
			if ($gp['owner_pkey'] !== (int)$me && $g['role'] !== 'owner') {
				throw new RgError('forbidden', 'Only the project\'s owner and the group\'s owner can remove a guest.');
			}
			if ($gp['app'] !== 'field' || !RgField::removeGuest($db, $gp['project_id'], $pkey)) {
				throw new RgError('not_found', 'That person is not a guest in this project.');
			}
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			throw $e;
		}
		return $gp['name'];
	}

	/** The email address of a guest in one of the group's projects, to invite them to the group. */
	public static function guestEmail($db, $me, $gid, $groupProjectId, $pkey) {
		$g = RgGroups::group($db, $gid, $me);
		$gp = self::groupProject($db, $g['id'], $groupProjectId);
		if ($gp['app'] !== 'field' || !isset(RgField::guests($db, $gp['project_id'])[(int)$pkey])) {
			throw new RgError('not_found', 'That person is not a guest in this project.');
		}
		return (string)$db->val("SELECT email FROM public.users WHERE pkey = $1 AND deleted = false", array((int)$pkey));
	}

	// --------------------------------------------------------------- helpers

	private static function needApp($app) {
		if (!in_array($app, self::APPS, true)) {
			throw new RgError('bad_request', 'Projects of that kind cannot be added to a research group yet.');
		}
	}

	/** A project of an application: project_id, name, owner_pkey; null when missing. */
	private static function project($db, $app, $projectId) {
		if ($app === 'micro') {
			return RgMicro::project($db, $projectId);
		}
		if ($app === 'field') {
			return RgField::project($projectId);
		}
		$p = $db->row("SELECT uuid AS project_id, name, userpkey AS owner_pkey FROM straboexp.project WHERE uuid = $1",
			array((string)$projectId));
		if ($p !== null) {
			$p['owner_pkey'] = (int)$p['owner_pkey'];
		}
		return $p;
	}

	/** A project's row in this group with its name and owner. Throws not_found. */
	public static function groupProject($db, $gid, $groupProjectId) {
		$gp = $db->row("SELECT id, app, project_id FROM strabogroups.projects WHERE id = $1 AND group_id = $2",
			array((int)$groupProjectId, (int)$gid));
		$p = $gp === null ? null : self::project($db, $gp['app'], $gp['project_id']);
		if ($p === null) {
			throw new RgError('not_found', 'That project is not in this group.');
		}
		return array('id' => (int)$gp['id'], 'app' => $gp['app'], 'project_id' => $p['project_id'], 'name' => $p['name'], 'owner_pkey' => $p['owner_pkey']);
	}

	private static function textArray($values) {
		$quoted = array();
		foreach ($values as $v) {
			$quoted[] = '"' . str_replace(array('\\', '"'), array('\\\\', '\\"'), (string)$v) . '"';
		}
		return '{' . implode(',', $quoted) . '}';
	}
}
