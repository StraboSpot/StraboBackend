<?php
/**
 * File: RgFieldLeaving.php
 * Description: A StraboField project leaves its Research Group.
 *
 *              Work done in the field reaches the server only when somebody
 *              uploads it, and the server refuses it once the project has
 *              left. So a project that others can change (or worked in) stays
 *              in the group, shared as before, for another DAYS days; the
 *              people who can change it are told by email to upload their
 *              work. Then, or at once when nobody else can, a background worker
 *              (researchgroups/tools/run_field_leaving.php) makes the group's
 *              copy and puts it in the project's place.
 *
 *              - plan() only writes down that the project leaves, inside the
 *                transaction of what caused it. Nothing else changes until
 *                the copy is complete; when it fails, the project stays in
 *                the group and the worker tries again after an hour.
 *              - An upload that arrives while the copy is being made would be
 *                missing from it: the project is compared before and after,
 *                and copied again if it changed.
 *              - A group that is deleted gets no copy.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/RgField.php';

class RgFieldLeaving {

	const DAYS = 7;

	/** Tests set this to false: no worker is started. */
	public static $start = true;

	const ON = "to_char(leave_at, 'FMMonth FMDD, YYYY')";

	public static function isLeaving($db, $groupProjectId) {
		return $db->val("SELECT 1 FROM strabogroups.projects WHERE id = $1 AND leave_at IS NOT NULL", array((int)$groupProjectId)) !== null;
	}

	/**
	 * Write down that the project leaves: now, or in DAYS days when others may
	 * have work to upload ($wait). $copy null: the group gets a copy only if
	 * somebody else has worked in it by then. Inside the transaction. Answers what finishCopies() and
	 * the messages need; null when it is leaving already (the first plan holds).
	 */
	public static function plan($db, $gp, $g, $copy, $wait, $how, $by) {
		if (self::isLeaving($db, $gp['id'])) {
			return null;
		}
		$days = $wait ? self::DAYS : 0;
		$db->q("UPDATE strabogroups.projects SET leave_at = now() + make_interval(days => $2), leave_copy = $3, leave_reason = $4, leave_by = $5, leave_error = NULL WHERE id = $1",
			array($gp['id'], $days, $copy === null ? null : ($copy ? 't' : 'f'), $how, (int)$by));
		return array('app' => 'field', 'name' => $gp['name'], 'project_id' => $gp['project_id'], 'group' => $g['name'], 'group_id' => $g['id'], 'days' => $days, 'copy' => $copy,
			'on' => $db->val("SELECT " . self::ON . " FROM strabogroups.projects WHERE id = $1", array($gp['id'])));
	}

	/**
	 * The project stays after all: whoever asked for it, or the project's
	 * owner, while that owner is in the group. Answers the project's name.
	 */
	public static function cancel($db, $me, $gid, $groupProjectId) {
		$db->begin();
		try {
			$g = RgGroups::group($db, $gid, $me, true);
			$gp = RgProjects::groupProject($db, $g['id'], $groupProjectId);
			$of = self::of($db, $g, $me);
			if (!isset($of[$gp['id']])) {
				throw new RgError('not_leaving', 'This project is not leaving the group.');
			}
			if (!$of[$gp['id']]['canKeep']) {
				throw new RgError('forbidden', 'You cannot keep this project in the group.');
			}
			$db->q("UPDATE strabogroups.projects SET leave_at = NULL, leave_copy = NULL, leave_reason = NULL, leave_by = NULL, leave_error = NULL WHERE id = $1", array($gp['id']));
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			throw $e;
		}
		return $gp['name'];
	}

	/** The group's projects that are leaving, for its page: id => on (the date), copy (null = if others worked in it by then), due (being copied), failed, canKeep. */
	public static function of($db, $g, $me) {
		$out = array();
		foreach ($db->rows(
			"SELECT p.id, " . self::ON . " AS on_day, p.leave_copy, p.leave_at <= now() AS due, p.leave_error IS NOT NULL AS failed, p.leave_by, p.project_id,
			        EXISTS (SELECT 1 FROM strabogroups.members m WHERE m.group_id = p.group_id AND m.state = 'active'
			                 AND m.user_pkey::text = split_part(p.project_id, '-', 1)) AS owner_in
			   FROM strabogroups.projects p WHERE p.group_id = $1 AND p.app = 'field' AND p.leave_at IS NOT NULL", array($g['id'])) as $r) {
			$owner = RgField::split($r['project_id'])[0];
			$out[(int)$r['id']] = array('on' => $r['on_day'], 'copy' => $r['leave_copy'] === null ? null : MsDb::bool($r['leave_copy']), 'due' => MsDb::bool($r['due']), 'failed' => MsDb::bool($r['failed']),
				'canKeep' => MsDb::bool($r['owner_in']) && ((int)$r['leave_by'] === (int)$me || $owner === (int)$me));
		}
		return $out;
	}

	/** Ask everyone who can change the project, but its owner, to upload their work in time. After the commit; $c from plan(). */
	public static function tell($site, $c) {
		if ($c['days'] === 0) {
			return;
		}
		list($owner, $pid) = RgField::split($c['project_id']);
		require_once __DIR__ . '/../../includes/StraboMail.php';
		foreach ((array)$site->get_results_prepared(
			"SELECT u.email, u.firstname FROM collaborators c JOIN users u ON u.pkey = c.collaborator_user_pkey AND u.deleted = false
			  WHERE c.strabo_project_id = $1 AND c.project_owner_user_pkey = $2 AND c.group_id = $3 AND c.accepted AND NOT c.disabled AND c.collaboration_level <> 'readonly'",
			array((string)$pid, $owner, $c['group_id'])) as $u) {
			if (!is_object($u)) {
				continue;
			}
			$m = StraboMail::render(array(
				'title'    => 'Please upload your StraboField work by ' . $c['on'],
				'greeting' => 'Hi ' . ($u->firstname !== '' ? $u->firstname : 'there') . ',',
				'intro'    => array('The StraboField project "' . $c['name'] . '" leaves the research group "' . $c['group'] . '" on ' . $c['on'] . '.'),
				'facts'    => array('Project' => $c['name'], 'Research group' => $c['group'], 'Leaves on' => $c['on']),
				'button'   => array('Open the group', 'https://strabospot.org/research_group?g=' . (int)$c['group_id']),
				'after'    => array(
					'Until then you can work in it as before. If you have work in this project on a device that is not uploaded yet, please upload it before that day. The server cannot take it afterwards.',
					$c['copy'] !== false ? ($c['copy'] === null ? 'If anyone but its owner has uploaded work to it by then, on that day' : 'On that day') . ' the group gets its own copy of the project, with everything uploaded by then. After that, download the copy and go on working there.'
						: 'The group does not keep a copy. What you uploaded stays in the project, with its owner.',
				),
				'site_url' => 'https://strabospot.org',
				'footer'   => 'You received this because you can change this project through the research group "' . $c['group'] . '".',
			));
			try {
				StraboMail::send($u->email, 'Please upload your work in "' . $c['name'] . '" by ' . $c['on'], $m, array('to_name' => $u->firstname));
			} catch (Exception $e) {
				error_log('research groups: mail about a leaving project failed: ' . $e->getMessage());
			}
		}
	}

	/** Start the worker when a project is due. */
	public static function kick($db) {
		if (self::$start && $db->val("SELECT 1 FROM strabogroups.projects WHERE app = 'field' AND leave_at <= now() LIMIT 1") !== null) {
			exec('nohup ' . escapeshellarg(PHP_BINDIR . '/php') . ' ' . escapeshellarg(dirname(__DIR__) . '/tools/run_field_leaving.php') . ' > /dev/null 2>&1 &');
		}
	}

	// ---------------------------------------------------------- the worker

	/** Every project that is due leaves. $fc: a FieldCopy (tests give one that fails). Answers id => 'copied', 'left', 'failed' or 'skipped'. */
	public static function run($site, $neodb, $fc = null, $only = null) {
		$db = new MsDb($site);
		$out = array();
		foreach ($db->rows("SELECT id FROM strabogroups.projects WHERE app = 'field' AND leave_at <= now() ORDER BY leave_at, id") as $r) {
			$id = (int)$r['id'];
			if ($only !== null && !in_array($id, $only, true)) {
				continue;
			}
			// One worker per project; the lock ends with the worker, however that ends
			if (!MsDb::bool($db->val("SELECT pg_try_advisory_lock(7503, $1)", array($id)))) {
				$out[$id] = 'skipped';
				continue;
			}
			try {
				$out[$id] = self::one($db, $site, $neodb, $id, $fc);
			} catch (Throwable $e) {
				$db->rollback();
				error_log("research groups: StraboField project of group project $id could not leave: " . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
				$db->q("UPDATE strabogroups.projects SET leave_error = $2, leave_at = now() + interval '1 hour' WHERE id = $1 AND leave_at IS NOT NULL", array($id, mb_substr($e->getMessage(), 0, 500)));
				$neodb->reconnect();
				$out[$id] = 'failed';
			}
			$db->val("SELECT pg_advisory_unlock(7503, $1)", array($id));
		}
		return $out;
	}

	private static function due($db, $id, $lock = false) {
		$r = $db->row("SELECT p.*, (SELECT m.user_pkey FROM strabogroups.members m WHERE m.group_id = g.id AND m.role = 'owner' AND m.state = 'active') AS group_owner
			  FROM strabogroups.projects p JOIN strabogroups.groups g ON g.id = p.group_id AND g.deleted_at IS NULL
			 WHERE p.id = $1 AND p.leave_at <= now()" . ($lock ? ' FOR UPDATE OF p' : ''), array($id));
		return $r === null || $r['group_owner'] === null ? null : $r;
	}

	private static function one($db, $site, $neodb, $id, $fc) {
		require_once __DIR__ . '/../../includes/fieldcopy/FieldCopyJob.php';
		require_once __DIR__ . '/../../includes/fieldcamp/FieldCampCopy.php';
		$gp = self::due($db, $id);
		if ($gp === null) {
			return 'skipped';
		}
		list($owner, $pid) = RgField::split($gp['project_id']);
		$fc = $fc ?: new FieldCopy($site, $neodb);
		$fc->onIds = null;
		$to = (int)$gp['group_owner'];
		if ((string)$gp['leave_half'] !== '') {
			self::removeHalf($db, $site, $neodb, $fc, $id, $gp['leave_half']);
		}
		$made = null;
		$copy = $gp['leave_copy'] === null ? RgField::othersWorked($gp['project_id']) : MsDb::bool($gp['leave_copy']);
		if ($copy && $owner !== $to && RgField::project($gp['project_id']) !== null) {
			$sum = $fc->summary($owner, $pid);
			$free = @disk_free_space(dirname(__DIR__, 2) . '/dbimages');
			if ($free !== false && $free < $sum['photo_bytes'] + FieldCopyJob::DISK_MARGIN_BYTES) {
				throw new Exception('not enough room for the photos');
			}
			$fc->onIds = function ($ids) use ($db, $id, $to) {
				$db->q("UPDATE strabogroups.projects SET leave_half = $2 WHERE id = $1", array($id, RgField::key($to, $ids['project_id'])));
			};
			$stamps = new FieldCampCopy($site, $neodb);
			for ($try = 1; $made === null; $try++) {
				$before = $stamps->sourceStamp($owner, $pid);
				$made = $fc->copyProject($owner, $pid, null, $to);
				if ($before !== $stamps->sourceStamp($owner, $pid)) {
					// Somebody uploaded meanwhile
					self::removeHalf($db, $site, $neodb, $fc, $id, RgField::key($to, $made['project_id']));
					$made = null;
					if ($try >= 3) {
						throw new Exception('the project kept changing while it was copied');
					}
				}
			}
		}
		$db->begin();
		$now = self::due($db, $id, true);
		if ($now === null || (int)$now['group_owner'] !== $to) {
			// Kept in the group, or the group is gone
			$db->rollback();
			if ($made !== null) {
				self::removeHalf($db, $site, $neodb, $fc, $id, RgField::key($to, $made['project_id']));
			}
			return 'skipped';
		}
		if ($made === null) {
			$db->q("DELETE FROM strabogroups.projects WHERE id = $1", array($id));
		} else {
			$key = RgField::key($to, $made['project_id']);
			$db->q("UPDATE strabogroups.projects SET project_id = $2, added_by = $3, added_at = now(), others_worked = false, leave_at = NULL, leave_copy = NULL,
				       leave_reason = NULL, leave_by = NULL, leave_error = NULL, leave_half = NULL WHERE id = $1", array($id, $key, $to));
			$db->q("INSERT INTO strabogroups.project_copies (app, source_project_id, source_owner, copy_project_id, copy_owner, group_id, reason, made_by)
				VALUES ('field', $1, $2, $3, $4, $5, $6, $7)", array($gp['project_id'], $owner, $key, $to, $gp['group_id'], $gp['leave_reason'], $gp['leave_by']));
			RgField::refresh($db, $key);
		}
		RgField::refresh($db, $gp['project_id']);
		$db->commit();
		return $made === null ? 'left' : 'copied';
	}

	/** Take out a copy that did not come to be, photo files included. Only what leave_half names, or was just made, and no group has. */
	private static function removeHalf($db, $site, $neodb, $fc, $id, $key) {
		$k = RgField::split($key);
		if ($k !== null && $fc->ownsProject($k[0], $k[1])
				&& $db->val("SELECT 1 FROM strabogroups.project_copies WHERE app = 'field' AND copy_project_id = $1", array($key)) === null) {
			$files = array();
			foreach ($neodb->get_results("MATCH (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(:Spot)-[:HAS_IMAGE]->(i:Image)
				WHERE p.userpkey = {$k[0]} AND p.id = {$k[1]} AND i.filename <> '' RETURN DISTINCT i.filename AS f") ?: array() as $r) {
				if (preg_match('/^\d+$/', (string)$r->get('f'))) {
					$files[] = $r->get('f');
				}
			}
			$strabo = new StraboSpot($neodb, $k[0], $site);
			$strabo->setuuid(new UUID());
			$fc->removeProject($strabo, $k[0], $k[1]);
			foreach ($files as $f) {
				@unlink(dirname(__DIR__, 2) . '/dbimages/' . $f);
			}
		}
		$db->q("UPDATE strabogroups.projects SET leave_half = NULL WHERE id = $1", array($id));
	}
}
