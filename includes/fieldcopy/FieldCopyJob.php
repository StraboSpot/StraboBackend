<?php
/**
 * File: includes/fieldcopy/FieldCopyJob.php
 * Description: The job around a project copy (My Field Data, "Copy Project").
 *              A copy of a project with many photos takes minutes, so it runs
 *              in the background: start() writes a field_copy row and starts
 *              includes/fieldcopy/run_copy.php, which calls run(); the page
 *              (field_copy.php) shows the row's progress from
 *              field_copy_status.php. The finished row stays as the record of
 *              where the copy came from. Needs sql/field_copy.sql.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/FieldCopy.php';

class FieldCopyJob
{
	/**
	 * A running job that has not reported for this long has died. Generous: the
	 * step after a dataset's spots (map centre, PG mirror, search index) reports
	 * once and can take minutes on a dataset of tens of thousands of spots.
	 */
	const STALE_MINUTES = 30;
	/** Room kept free on the photo disk beyond what the copy needs. */
	const DISK_MARGIN_BYTES = 2147483648;

	public static $stages = array(
		'read'  => 'Reading the project',
		'spots' => 'Copying spots and photos',
		'index' => 'Updating search and maps',
		'done'  => 'Finished',
	);

	// ---- form token ----------------------------------------------------------

	public static function token()
	{
		if (empty($_SESSION['fieldcopy_csrf'])) $_SESSION['fieldcopy_csrf'] = bin2hex(random_bytes(16));
		return $_SESSION['fieldcopy_csrf'];
	}

	public static function tokenOk($given)
	{
		return is_string($given) && !empty($_SESSION['fieldcopy_csrf']) && hash_equals($_SESSION['fieldcopy_csrf'], $given);
	}

	// ---- rows ----------------------------------------------------------------

	public static function tableReady($db)
	{
		return (bool)$db->get_var("select to_regclass('public.field_copy') is not null");
	}

	/** One job of this account, or null. */
	public static function get($db, $pkey, $userpkey)
	{
		$row = $db->get_row_prepared("select *, extract(epoch from (now() - coalesce(heartbeat, created_at))) as quiet_secs,
			extract(epoch from (coalesce(finished_at, now()) - coalesce(started_at, created_at))) as run_secs
			from field_copy where pkey = $1 and user_pkey = $2", array((int)$pkey, (int)$userpkey));
		return $row ?: null;
	}

	/** Is the job still at work (queued or running, and heard from lately)? */
	public static function isActive($row)
	{
		if (!$row || !in_array($row->status, array('queued', 'running'), true)) return false;
		return (float)$row->quiet_secs < self::STALE_MINUTES * 60;
	}

	/** The account's job that is at work now, or null. One copy per account at a time. */
	public static function activeFor($db, $userpkey)
	{
		$rows = $db->get_results_prepared("select *, extract(epoch from (now() - coalesce(heartbeat, created_at))) as quiet_secs,
			0 as run_secs from field_copy where user_pkey = $1 and status in ('queued', 'running') order by pkey desc", array((int)$userpkey));
		if ($rows) foreach ($rows as $r) if (self::isActive($r)) return $r;
		return null;
	}

	/** What the page shows for a job, as a plain array (answered as JSON while it runs). */
	public static function view($row)
	{
		$status = (string)$row->status;
		$message = (string)($row->message ?? '');
		if (in_array($status, array('queued', 'running'), true) && !self::isActive($row)) {
			$status = 'failed';
			$message = "The copy stopped before it finished. Nothing was left behind in your account. Please start it again.";
		}
		$stage = (string)($row->stage ?? '');
		$keys = array_keys(self::$stages);
		$index = array_search($stage, $keys, true);
		$result = $row->result ? json_decode($row->result, true) : null;
		return array(
			'found' => true,
			'job' => (int)$row->pkey,
			'state' => $status,
			'stage' => $stage,
			'stage_index' => $index === false ? 0 : $index,
			'done' => (int)$row->done_count,
			'total' => (int)$row->total_count,
			'elapsed' => (int)round((float)$row->run_secs),
			'error' => $status === 'failed' ? ($message !== '' ? $message : 'The copy could not be made.') : '',
			'source_name' => (string)($row->source_name ?? ''),
			'new_name' => (string)($row->new_name ?? ''),
			'new_project_id' => (string)($row->new_project_id ?? ''),
			'kind' => (string)($row->kind ?? 'project'),
			'new_dataset_id' => (string)($row->new_dataset_id ?? ''),
			'counts' => $result ? array_intersect_key($result, array_flip(array('datasets', 'spots', 'along', 'photos', 'photo_files', 'missing_files', 'tags', 'tags_made'))) : null,
		);
	}

	/**
	 * Ask for a copy of a project and start the worker.
	 *
	 * @return array ['job' => pkey] or ['error' => what is wrong, in words for the user]
	 */
	public static function start($db, $neodb, $userpkey, $projectId)
	{
		$userpkey = (int)$userpkey;
		if (!self::tableReady($db)) return array('error' => "Copying is not set up on this server yet.");
		$fc = new FieldCopy($db, $neodb);
		$summary = $fc->summary($userpkey, $projectId);
		if (!$summary) return array('error' => "That project was not found in your account. Only a project's owner can copy it.");
		$active = self::activeFor($db, $userpkey);
		if ($active) return array('error' => "A copy is being made in your account already. Please wait until it has finished.", 'job' => (int)$active->pkey);
		$free = @disk_free_space(dirname(__DIR__, 2) . '/dbimages');
		if ($free !== false && $free < $summary['photo_bytes'] + self::DISK_MARGIN_BYTES) {
			error_log("FieldCopyJob::start: not enough room for the photos of project $projectId (" . $summary['photo_bytes'] . " bytes, $free free)");
			return array('error' => "The server does not have enough room for this project's photos right now. Please tell the StraboSpot team.");
		}
		// (the database class hands rows back only from a statement that starts with SELECT or WITH)
		$pkey = (int)$db->get_var_prepared("
			with made as (
				insert into field_copy (user_pkey, kind, source_project_id, source_name, status, stage, total_count, heartbeat)
				values ($1, 'project', $2, $3, 'queued', 'read', $4, now()) returning pkey
			) select pkey from made",
			array($userpkey, (string)$projectId, $summary['name'], (int)$summary['spots']));
		if (!$pkey) return array('error' => "The copy could not be started. Please try again.");
		$script = __DIR__ . '/run_copy.php';
		exec('nohup ' . escapeshellarg(PHP_BINDIR . '/php') . ' ' . escapeshellarg($script) . ' ' . $pkey . ' > /dev/null 2>&1 &');
		return array('job' => $pkey);
	}

	/**
	 * Ask for a copy of a dataset into a project of the account (the one it is
	 * in, or another) and start the worker.
	 *
	 * @return array ['job' => pkey] or ['error' => what is wrong, in words for the user]
	 */
	public static function startDataset($db, $neodb, $userpkey, $datasetId, $targetProjectId)
	{
		$userpkey = (int)$userpkey;
		if (!self::tableReady($db)) return array('error' => "Copying is not set up on this server yet.");
		$fc = new FieldCopy($db, $neodb);
		$summary = $fc->summaryDataset($userpkey, $datasetId);
		if (!$summary) return array('error' => "That dataset was not found in your account. Only a project's owner can copy its datasets.");
		if (!$fc->ownsProject($userpkey, $targetProjectId)) return array('error' => "The project to copy into was not found in your account.");
		$active = self::activeFor($db, $userpkey);
		if ($active) return array('error' => "A copy is being made in your account already. Please wait until it has finished.", 'job' => (int)$active->pkey);
		$other = (string)$targetProjectId !== (string)$summary['project_id'];
		$bytes = $summary['photo_bytes'] + ($other ? $summary['along_bytes'] : 0);
		$free = @disk_free_space(dirname(__DIR__, 2) . '/dbimages');
		if ($free !== false && $free < $bytes + self::DISK_MARGIN_BYTES) {
			error_log("FieldCopyJob::startDataset: not enough room for the photos of dataset $datasetId ($bytes bytes, $free free)");
			return array('error' => "The server does not have enough room for this dataset's photos right now. Please tell the StraboSpot team.");
		}
		$pkey = (int)$db->get_var_prepared("
			with made as (
				insert into field_copy (user_pkey, kind, source_project_id, source_dataset_id, source_name, target_project_id, status, stage, total_count, heartbeat)
				values ($1, 'dataset', $2, $3, $4, $5, 'queued', 'read', $6, now()) returning pkey
			) select pkey from made",
			array($userpkey, (string)$summary['project_id'], (string)$datasetId, $summary['name'], (string)$targetProjectId,
				(int)$summary['spots'] + ($other ? (int)$summary['along'] : 0)));
		if (!$pkey) return array('error' => "The copy could not be started. Please try again.");
		$script = __DIR__ . '/run_copy.php';
		exec('nohup ' . escapeshellarg(PHP_BINDIR . '/php') . ' ' . escapeshellarg($script) . ' ' . $pkey . ' > /dev/null 2>&1 &');
		return array('job' => $pkey);
	}

	/**
	 * Run one queued job to its end (the worker's whole task). Only one caller
	 * wins the switch to "running".
	 *
	 * @return bool true when the copy was made
	 */
	public static function run($db, $neodb, $pkey, $fc = null)
	{
		$pkey = (int)$pkey;
		$row = $db->get_row_prepared("
			with won as (
				update field_copy set status = 'running', started_at = now(), heartbeat = now()
				where pkey = $1 and status = 'queued' returning *
			) select * from won", array($pkey));
		if (!$row) return false;
		$fc = $fc ?: new FieldCopy($db, $neodb);
		$progress = function ($stage, $done, $total) use ($db, $pkey) {
			$db->prepare_query("update field_copy set stage = $2, done_count = $3, total_count = greatest(total_count, $4), heartbeat = now() where pkey = $1",
				array($pkey, (string)$stage, (int)$done, (int)$total));
		};
		$isDataset = (string)$row->kind === 'dataset';
		// The copy's id goes into the row before anything is loaded, so a worker that dies
		// (out of memory on very large line work, say) can still take its half-made copy out.
		$fc->onIds = function ($ids) use ($db, $pkey, $isDataset) {
			$db->prepare_query("update field_copy set new_project_id = $2, new_dataset_id = $3 where pkey = $1",
				array($pkey, (string)$ids['project_id'], $isDataset ? (string)$ids['dataset_id'] : null));
		};
		register_shutdown_function(array('FieldCopyJob', 'afterDeath'), $db, $neodb, $pkey);
		try {
			$res = $isDataset
				? $fc->copyDataset((int)$row->user_pkey, (string)$row->source_dataset_id, (string)$row->target_project_id, $progress)
				: $fc->copyProject((int)$row->user_pkey, (string)$row->source_project_id, $progress);
		} catch (\Throwable $e) {
			error_log("FieldCopyJob $pkey (user " . (int)$row->user_pkey . ", project " . $row->source_project_id . ($isDataset ? ", dataset " . $row->source_dataset_id : "") . "): " . $e->getMessage()
				. " at " . basename($e->getFile()) . ":" . $e->getLine());
			$db->prepare_query("update field_copy set status = 'failed', finished_at = now(), heartbeat = now(), new_project_id = null, new_dataset_id = null, message = $2 where pkey = $1",
				array($pkey, "The copy stopped with an error. Nothing was left behind in your account. Please try again."));
			return false;
		}
		$keep = array_intersect_key($res, array_flip(array('datasets', 'spots', 'along', 'photos', 'photo_files', 'missing_files', 'tags', 'tags_made', 'id_map', 'leftovers')));
		$db->prepare_query("
			update field_copy set status = 'done', stage = 'done', finished_at = now(), heartbeat = now(), done_count = $2, total_count = $2,
				new_project_id = $3, new_name = $4, result = $5, new_dataset_id = $6 where pkey = $1",
			array($pkey, (int)$res['spots'], (string)$res['project_id'], (string)$res['name'], json_encode($keep),
				$isDataset ? (string)$res['dataset_id'] : null));
		return true;
	}

	/**
	 * Runs when the worker ends. A job still "running" then died without
	 * reaching its own cleanup (a PHP fatal error): take the half-made copy
	 * out and mark the job failed. A job that finished or failed in the usual
	 * way is left alone.
	 */
	public static function afterDeath($db, $neodb, $pkey)
	{
		try {
			@ini_set('memory_limit', '-1');
			$row = $db->get_row_prepared("select * from field_copy where pkey = $1 and status = 'running'", array((int)$pkey));
			if (!$row) return;
			$user = (int)$row->user_pkey;
			$neodb->reconnect();
			$fc = new FieldCopy($db, $neodb);
			$strabo = new StraboSpot($neodb, $user, $db);
			$strabo->setuuid(new UUID());
			$root = dirname(__DIR__, 2);
			if ((string)$row->kind === 'dataset' && preg_match('/^\d+$/', (string)$row->new_dataset_id)
					&& $fc->projectOfDataset($user, $row->new_dataset_id) !== null) {
				$files = self::photoFiles($neodb, "match (d:Dataset)-[:HAS_SPOT]->(:Spot)-[:HAS_IMAGE]->(i:Image) where d.userpkey = $user and d.id = " . $row->new_dataset_id);
				$fc->removeDataset($strabo, $user, $row->new_dataset_id);
				foreach ($files as $f) @unlink("$root/dbimages/$f");
			} elseif ((string)$row->kind !== 'dataset' && preg_match('/^\d+$/', (string)$row->new_project_id)
					&& $fc->ownsProject($user, $row->new_project_id)) {
				$files = self::photoFiles($neodb, "match (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(:Spot)-[:HAS_IMAGE]->(i:Image) where p.userpkey = $user and p.id = " . $row->new_project_id);
				$fc->removeProject($strabo, $user, $row->new_project_id);
				foreach ($files as $f) @unlink("$root/dbimages/$f");
			}
			error_log("FieldCopyJob " . (int)$pkey . ": the worker died; its half-made copy was removed");
			$db->prepare_query("update field_copy set status = 'failed', finished_at = now(), heartbeat = now(), new_project_id = null, new_dataset_id = null, message = $2 where pkey = $1",
				array((int)$pkey, "The copy stopped with an error. Nothing was left behind in your account. Please try again, and tell the StraboSpot team if it happens again."));
		} catch (\Throwable $e) {
			error_log("FieldCopyJob " . (int)$pkey . ": cleanup after the worker died failed: " . $e->getMessage());
		}
	}

	/** File names of the photos a match names as "i" (numeric names only: the ones copies are given). */
	private static function photoFiles($neodb, $match)
	{
		$out = array();
		foreach ($neodb->get_results("$match and i.filename <> '' return distinct i.filename as f") ?: array() as $r) {
			if (preg_match('/^\d+$/', (string)$r->get('f'))) $out[] = (string)$r->get('f');
		}
		return $out;
	}

	/**
	 * Where the account's copies came from, for My Field Data:
	 * [new project id => ['source_project_id', 'source_name', 'date']].
	 */
	public static function sources($db, $userpkey)
	{
		$out = array();
		if (!self::tableReady($db)) return $out;
		$rows = $db->get_results_prepared("select new_project_id, source_project_id, source_name, to_char(finished_at, 'YYYY-MM-DD') as day
			from field_copy where user_pkey = $1 and status = 'done' and kind = 'project' and new_project_id is not null", array((int)$userpkey));
		if ($rows) {
			foreach ($rows as $r) {
				$out[(string)$r->new_project_id] = array('source_project_id' => (string)$r->source_project_id,
					'source_name' => (string)$r->source_name, 'date' => (string)$r->day);
			}
		}
		return $out;
	}
}
