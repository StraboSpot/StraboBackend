<?php
/**
 * File: includes/fieldorganize/FieldOrganizeJob.php
 * Description: The job around a change made with "Organize Datasets" on My
 *              Field Data: a merge of datasets, a move of chosen spots, or
 *              the undo of one of those. Saving a version of a large project
 *              and rebuilding the lists of a large dataset take a while, so
 *              the change runs in the background: start...() writes a
 *              field_organize row and starts run_organize.php, which calls
 *              run(); the page (field_organize.php) shows the row's progress
 *              from field_organize_status.php. The finished row keeps the
 *              record of what was changed, which is what Undo works from.
 *              Needs sql/field_organize.sql.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/FieldOrganize.php';
require_once dirname(__DIR__) . '/fieldcopy/FieldCopyJob.php';

class FieldOrganizeJob
{
	/** A running job that has not reported for this long has died (one large dataset's lists can take minutes). */
	const STALE_MINUTES = 30;

	public static $stages = array(
		'version' => 'Saving a version of the project first',
		'move'    => 'Moving spots',
		'index'   => 'Updating maps and lists',
		'done'    => 'Finished',
	);

	// ---- form token ----------------------------------------------------------

	public static function token()
	{
		if (empty($_SESSION['fieldorganize_csrf'])) $_SESSION['fieldorganize_csrf'] = bin2hex(random_bytes(16));
		return $_SESSION['fieldorganize_csrf'];
	}

	public static function tokenOk($given)
	{
		return is_string($given) && !empty($_SESSION['fieldorganize_csrf']) && hash_equals($_SESSION['fieldorganize_csrf'], $given);
	}

	// ---- rows ----------------------------------------------------------------

	const COLUMNS = "*, extract(epoch from (now() - coalesce(heartbeat, created_at))) as quiet_secs,
		extract(epoch from (coalesce(finished_at, now()) - coalesce(started_at, created_at))) as run_secs,
		to_char(coalesce(finished_at, created_at), 'YYYY-MM-DD HH24:MI') as day";

	public static function tableReady($db)
	{
		return (bool)$db->get_var("select to_regclass('public.field_organize') is not null");
	}

	/** One job of this account, or null. */
	public static function get($db, $pkey, $userpkey)
	{
		$row = $db->get_row_prepared("select " . self::COLUMNS . " from field_organize where pkey = $1 and user_pkey = $2", array((int)$pkey, (int)$userpkey));
		return $row ?: null;
	}

	/** Is the job still at work (queued or running, and heard from lately)? */
	public static function isActive($row)
	{
		if (!$row || !in_array($row->status, array('queued', 'running'), true)) return false;
		return (float)$row->quiet_secs < self::STALE_MINUTES * 60;
	}

	/** The account's job that is at work now, or null. One change per account at a time. */
	public static function activeFor($db, $userpkey)
	{
		$rows = $db->get_results_prepared("select " . self::COLUMNS . " from field_organize where user_pkey = $1 and status in ('queued', 'running') order by pkey desc", array((int)$userpkey));
		if ($rows) foreach ($rows as $r) if (self::isActive($r)) return $r;
		return null;
	}

	/**
	 * The change of this project that Undo would take back: its latest merge
	 * or move that finished and has not been taken back. Null when there is none.
	 */
	public static function undoable($db, $userpkey, $projectId)
	{
		$row = $db->get_row_prepared("select " . self::COLUMNS . " from field_organize
			where user_pkey = $1 and project_id = $2 and kind in ('merge', 'move') and status = 'done' and undone_by is null
			order by pkey desc limit 1", array((int)$userpkey, (string)$projectId));
		return $row ?: null;
	}

	/** The project's finished changes, newest first, as the page lists them. */
	public static function history($db, $userpkey, $projectId, $limit = 10)
	{
		$out = array();
		$rows = $db->get_results_prepared("select " . self::COLUMNS . " from field_organize
			where user_pkey = $1 and project_id = $2 and status = 'done' order by pkey desc limit " . (int)$limit, array((int)$userpkey, (string)$projectId));
		foreach ($rows ?: array() as $r) {
			$out[] = array('job' => (int)$r->pkey, 'kind' => (string)$r->kind, 'day' => (string)$r->day,
				'text' => self::sentence((string)$r->kind, $r->result ? json_decode($r->result, true) : array()),
				'undone' => $r->undone_by !== null && $r->undone_by !== '');
		}
		return $out;
	}

	/** One finished change in a sentence. */
	public static function sentence($kind, $res)
	{
		$res = is_array($res) ? $res : array();
		$n = function ($k) use ($res) { return (int)($res[$k] ?? 0); };
		$spots = function ($c) { return number_format($c) . ($c == 1 ? ' spot' : ' spots'); };
		$target = (string)($res['target_name'] ?? '');
		if ($kind === 'merge') {
			$removed = (array)($res['removed'] ?? array());
			return "Merged " . (count($removed) ? implode(', ', $removed) : 'datasets') . " into " . $target . " (" . $spots($n('moved')) . " moved).";
		}
		if ($kind === 'move') {
			return "Moved " . $spots($n('moved')) . " into " . (!empty($res['created']) ? "the new dataset " : "") . $target . ".";
		}
		$t = "Took a change back: " . $spots($n('back')) . " returned to " . ($n('back') == 1 ? "its dataset" : "their datasets");
		if ($n('remade') > 0) $t .= ", " . number_format($n('remade')) . ($n('remade') == 1 ? " dataset" : " datasets") . " made again";
		return $t . ".";
	}

	/** What the page shows for a job, as a plain array (answered as JSON while it runs). */
	public static function view($db, $row)
	{
		$status = (string)$row->status;
		$message = (string)($row->message ?? '');
		if (in_array($status, array('queued', 'running'), true) && !self::isActive($row)) {
			$status = 'failed';
			$message = "The change stopped before it finished. Please look at the project on My StraboField Data and tell the StraboSpot team.";
		}
		$stage = (string)($row->stage ?? '');
		$result = $row->result ? json_decode($row->result, true) : null;
		$canUndo = false;
		if ($status === 'done' && in_array((string)$row->kind, array('merge', 'move'), true)) {
			$u = self::undoable($db, (int)$row->user_pkey, (string)$row->project_id);
			$canUndo = $u && (int)$u->pkey === (int)$row->pkey;
		}
		return array(
			'found' => true,
			'job' => (int)$row->pkey,
			'kind' => (string)$row->kind,
			'state' => $status,
			'stage' => $stage,
			'done' => (int)$row->done_count,
			'total' => (int)$row->total_count,
			'elapsed' => (int)round((float)$row->run_secs),
			'error' => $status === 'failed' ? ($message !== '' ? $message : 'The change could not be made.') : '',
			'project_id' => (string)$row->project_id,
			'project_name' => (string)($row->project_name ?? ''),
			'text' => $status === 'done' ? self::sentence((string)$row->kind, $result) : '',
			'result' => $result,
			'can_undo' => $canUndo,
			'undone' => $row->undone_by !== null && $row->undone_by !== '',
		);
	}

	// ---- asking for a change ---------------------------------------------------

	/** What stands in the way of any change to this project right now, in words for the user; null when nothing does. */
	public static function obstacle($db, $neodb, $userpkey, $projectId)
	{
		if (!self::tableReady($db)) return "Organizing datasets is not set up on this server yet.";
		$fo = new FieldOrganize($db, $neodb);
		$why = $fo->refusal($userpkey, $projectId);
		if ($why !== null) return $why;
		if (self::activeFor($db, $userpkey)) return "A change to your datasets is being made already. Please wait until it has finished.";
		if (FieldCopyJob::tableReady($db) && FieldCopyJob::activeFor($db, $userpkey)) return "A copy is being made in your account. Please wait until it has finished.";
		return null;
	}

	private static function queue($db, $neodb, $userpkey, $projectId, $kind, array $request, $total, $undoOf = null)
	{
		$fo = new FieldOrganize($db, $neodb);
		$project = $fo->project($userpkey, $projectId);
		// (the database class hands rows back only from a statement that starts with SELECT or WITH)
		$pkey = (int)$db->get_var_prepared("
			with made as (
				insert into field_organize (user_pkey, kind, project_id, project_name, request, status, stage, total_count, undo_of, heartbeat)
				values ($1, $2, $3, $4, $5, 'queued', 'version', $6, $7, now()) returning pkey
			) select pkey from made",
			array((int)$userpkey, $kind, (string)$projectId, (string)($project['name'] ?? ''), json_encode($request), (int)$total, $undoOf));
		if (!$pkey) return array('error' => "The change could not be started. Please try again.");
		$script = __DIR__ . '/run_organize.php';
		exec('nohup ' . escapeshellarg(PHP_BINDIR . '/php') . ' ' . escapeshellarg($script) . ' ' . $pkey . ' > /dev/null 2>&1 &');
		return array('job' => $pkey);
	}

	/**
	 * Ask for chosen spots to be moved into a dataset of the project (an
	 * existing one, or a new one of the given name) and start the worker.
	 *
	 * @return array ['job' => pkey] or ['error' => what is wrong, in words for the user]
	 */
	public static function startMove($db, $neodb, $userpkey, $projectId, array $spotIds, $targetId, $newName = '')
	{
		$why = self::obstacle($db, $neodb, $userpkey, $projectId);
		if ($why !== null) return array('error' => $why);
		$ids = array();
		foreach ($spotIds as $id) if (preg_match('/^\d{1,18}$/', (string)$id)) $ids[(string)$id] = true;
		$ids = array_keys($ids);
		if (!$ids) return array('error' => "Please choose the spots to move.");
		$fo = new FieldOrganize($db, $neodb);
		$names = array();
		foreach ($fo->datasets($userpkey, $projectId) as $d) $names[$d['id']] = $d['name'];
		$targetId = (string)$targetId;
		$newName = FieldOrganize::cleanName($newName);
		if ($targetId === '') {
			if ($newName === '') return array('error' => "Please give the new dataset a name.");
			foreach ($names as $n) if (strcasecmp($n, $newName) === 0) return array('error' => "This project already has a dataset named " . $newName . ". Please choose it from the list, or give the new dataset another name.");
		} elseif (!isset($names[$targetId])) {
			return array('error' => "The dataset to move the spots into was not found in this project.");
		}
		return self::queue($db, $neodb, $userpkey, $projectId, 'move',
			array('spots' => $ids, 'target' => $targetId === '' ? null : $targetId, 'new_name' => $targetId === '' ? $newName : null), count($ids));
	}

	/**
	 * Ask for datasets to be merged into one of the project's datasets and
	 * start the worker.
	 *
	 * @return array ['job' => pkey] or ['error' => what is wrong, in words for the user]
	 */
	public static function startMerge($db, $neodb, $userpkey, $projectId, array $sourceIds, $targetId)
	{
		$why = self::obstacle($db, $neodb, $userpkey, $projectId);
		if ($why !== null) return array('error' => $why);
		$fo = new FieldOrganize($db, $neodb);
		$counts = array();
		foreach ($fo->datasets($userpkey, $projectId) as $d) $counts[$d['id']] = $d['spots'];
		$targetId = (string)$targetId;
		if (!isset($counts[$targetId])) return array('error' => "Please choose the dataset to merge into.");
		$sources = array(); $total = 0;
		foreach ($sourceIds as $id) {
			$id = (string)$id;
			if ($id === $targetId || isset($sources[$id])) continue;
			if (!isset($counts[$id])) return array('error' => "A dataset to merge was not found in this project.");
			$sources[$id] = true;
			$total += $counts[$id];
		}
		if (!$sources) return array('error' => "Please choose at least one other dataset to merge into it.");
		return self::queue($db, $neodb, $userpkey, $projectId, 'merge', array('sources' => array_keys($sources), 'target' => $targetId), $total);
	}

	/**
	 * Ask for the project's latest change to be taken back and start the
	 * worker. Only the latest merge or move that has not been taken back can be.
	 *
	 * @return array ['job' => pkey] or ['error' => what is wrong, in words for the user]
	 */
	public static function startUndo($db, $neodb, $userpkey, $jobPkey)
	{
		if (!self::tableReady($db)) return array('error' => "Organizing datasets is not set up on this server yet.");
		$row = self::get($db, (int)$jobPkey, $userpkey);
		if (!$row) return array('error' => "That change was not found in your account.");
		$why = self::obstacle($db, $neodb, $userpkey, (string)$row->project_id);
		if ($why !== null) return array('error' => $why);
		$latest = self::undoable($db, $userpkey, (string)$row->project_id);
		if (!$latest || (int)$latest->pkey !== (int)$row->pkey) return array('error' => "Only the latest change to a project can be taken back, and this one is not the latest or was taken back already.");
		$record = $row->record ? json_decode($row->record, true) : null;
		$total = 0;
		foreach ((array)($record['moves'] ?? array()) as $ids) $total += count((array)$ids);
		return self::queue($db, $neodb, $userpkey, (string)$row->project_id, 'undo', array('job' => (int)$row->pkey), $total, (int)$row->pkey);
	}

	// ---- the worker --------------------------------------------------------------

	/**
	 * Run one queued job to its end (the worker's whole task). Only one caller
	 * wins the switch to "running".
	 *
	 * @return bool true when the change was made
	 */
	public static function run($db, $neodb, $pkey, $fo = null)
	{
		$pkey = (int)$pkey;
		$row = $db->get_row_prepared("
			with won as (
				update field_organize set status = 'running', started_at = now(), heartbeat = now()
				where pkey = $1 and status = 'queued' returning *
			) select * from won", array($pkey));
		if (!$row) return false;
		$fo = $fo ?: new FieldOrganize($db, $neodb);
		$user = (int)$row->user_pkey;
		$projectId = (string)$row->project_id;
		$kind = (string)$row->kind;
		$request = json_decode((string)$row->request, true) ?: array();
		$tell = function ($stage, $done, $total) use ($db, $pkey) {
			$db->prepare_query("update field_organize set stage = $2, done_count = $3, total_count = greatest($4, 0), heartbeat = now() where pkey = $1",
				array($pkey, (string)$stage, (int)$done, (int)$total));
		};
		// What is about to be changed goes into the row first, so a worker that dies can be put right.
		$onRecord = function ($record) use ($db, $pkey) {
			$db->prepare_query("update field_organize set record = $2, heartbeat = now() where pkey = $1", array($pkey, json_encode($record)));
		};
		register_shutdown_function(array('FieldOrganizeJob', 'afterDeath'), $db, $neodb, $pkey);
		try {
			$strabo = new StraboSpot($neodb, $user, $db);
			$strabo->setuuid(new UUID());
			$uuid = $strabo->createVersion($projectId);
			if (!$uuid) throw new Exception("no version of the project could be saved");
			$db->prepare_query("update field_organize set version_uuid = $2, heartbeat = now() where pkey = $1", array($pkey, (string)$uuid));

			if ($kind === 'move') {
				$res = $fo->move($user, $projectId, (array)($request['spots'] ?? array()), $request['target'] ?? null, $request['new_name'] ?? null, $tell, $onRecord);
			} elseif ($kind === 'merge') {
				$res = $fo->merge($user, $projectId, (array)($request['sources'] ?? array()), $request['target'] ?? null, $tell, $onRecord);
			} elseif ($kind === 'undo') {
				$of = $db->get_row_prepared("select * from field_organize where pkey = $1 and user_pkey = $2 and status = 'done' and undone_by is null", array((int)$row->undo_of, $user));
				if (!$of) throw new Exception("the change to take back is not there any more");
				$res = $fo->putBack($user, $projectId, json_decode((string)$of->record, true) ?: array(), $tell);
				$db->prepare_query("update field_organize set undone_by = $2 where pkey = $1", array((int)$of->pkey, $pkey));
			} else {
				throw new Exception("unknown kind of change");
			}
		} catch (\Throwable $e) {
			error_log("FieldOrganizeJob $pkey (user $user, project $projectId, $kind): " . $e->getMessage() . " at " . basename($e->getFile()) . ":" . $e->getLine());
			$db->prepare_query("update field_organize set status = 'failed', finished_at = now(), heartbeat = now(), message = $2 where pkey = $1",
				array($pkey, self::putRight($db, $neodb, $pkey)));
			return false;
		}
		$record = $res['record'] ?? null;
		unset($res['record']);
		$count = (int)($res['moved'] ?? ($res['back'] ?? 0));
		$db->prepare_query("update field_organize set status = 'done', stage = 'done', finished_at = now(), heartbeat = now(), done_count = $2, total_count = $2,
			result = $3, record = coalesce($4, record) where pkey = $1",
			array($pkey, $count, json_encode($res), $record === null ? null : json_encode($record)));
		return true;
	}

	/**
	 * After a change stopped half way: put the project back as it was, from
	 * what the row recorded. Returns the message for the user. An undo that
	 * stopped is left as it is: running it again finishes it.
	 */
	private static function putRight($db, $neodb, $pkey)
	{
		$row = $db->get_row_prepared("select * from field_organize where pkey = $1", array((int)$pkey));
		if ($row && (string)$row->kind === 'undo') {
			return "Taking the change back stopped before it finished. Please start it again: it carries on where it stopped.";
		}
		try {
			$record = ($row && $row->record) ? json_decode((string)$row->record, true) : null;
			if (is_array($record) && !empty($record['target'])) {
				$neodb->reconnect();   // after a failed query the connection is dead
				$fo = new FieldOrganize($db, $neodb);
				$fo->putBack((int)$row->user_pkey, (string)$row->project_id, $record);
			}
			return "The change stopped with an error. Your project is as it was before. Please try again, and tell the StraboSpot team if it happens again.";
		} catch (\Throwable $e) {
			error_log("FieldOrganizeJob " . (int)$pkey . ": putting the project back failed: " . $e->getMessage());
			return "The change stopped with an error and may be half done. Please tell the StraboSpot team: a version of the project was saved before the change.";
		}
	}

	/**
	 * Runs when the worker ends. A job still "running" then died without
	 * reaching its own cleanup (a PHP fatal error): put the project back and
	 * mark the job failed. A job that finished or failed in the usual way is
	 * left alone.
	 */
	public static function afterDeath($db, $neodb, $pkey)
	{
		try {
			@ini_set('memory_limit', '-1');
			$row = $db->get_row_prepared("select pkey from field_organize where pkey = $1 and status = 'running'", array((int)$pkey));
			if (!$row) return;
			$message = self::putRight($db, $neodb, $pkey);
			error_log("FieldOrganizeJob " . (int)$pkey . ": the worker died; " . $message);
			$db->prepare_query("update field_organize set status = 'failed', finished_at = now(), heartbeat = now(), message = $2 where pkey = $1", array((int)$pkey, $message));
		} catch (\Throwable $e) {
			error_log("FieldOrganizeJob " . (int)$pkey . ": cleanup after the worker died failed: " . $e->getMessage());
		}
	}
}
