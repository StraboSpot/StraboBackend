<?php
/**
 * File: includes/sesar/SesarCompareRun.php
 * Description: Applies a finished "Compare with SESAR" in the background
 *              (Claire + Christine, 12-23): the browser hands over what the
 *              user chose, samplesdb/tools/sesar_compare_worker.php goes
 *              through it one sample at a time with SesarCompare::apply(),
 *              and an email says when it is finished. The page only watches.
 *
 *              One open run per user and SESAR site. The worker holds an
 *              advisory lock while it lives, so "open, but nobody holds the
 *              lock" means it died; recover() (every minute, from
 *              exportjobs/worker.php --sweep, and whenever the user looks)
 *              starts it again at the sample it was at. Doing that sample
 *              twice is safe: apply() reads both sides again and leaves
 *              alone what is done.
 *
 *              A run ends early when SESAR refuses the connection or stops
 *              answering; what is left can be tried again (retry()).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/SesarCompare.php';
require_once __DIR__ . '/SesarCompareProgress.php';
require_once __DIR__ . '/SesarEndpoint.php';
require_once __DIR__ . '/../UUID.php';
require_once __DIR__ . '/../StraboMail.php';
require_once __DIR__ . '/../../exportjobs/lib/export_config.php';

class SesarCompareRun
{
	const LOCK_NS = 7272;

	const MAX_JOBS = 2000;

	/** Starts of the worker on one sample before that sample is given up. */
	const MAX_ATTEMPTS = 3;

	/** Samples in a row that SESAR did not answer before the run ends. */
	const MAX_SILENT = 3;

	private $db;
	private $env;

	public function __construct($db, $environment)
	{
		$this->db = $db;
		$this->env = (string)$environment;
	}

	/** SesarCompare with everything it needs (the endpoint and the worker). */
	public static function compare($db, $neodb, SesarClient $client, SesarConnection $conn)
	{
		$views = new SesarSampleView($db, $neodb);
		$mint = new SesarMint($db, $client, $conn, new SesarVocab($db, $client), $views, SesarMint::serviceSpineWriter($db, $neodb));
		$pull = new SesarPull($db, $client, $conn, $views, $neodb);
		return new SesarCompare($db, $client, $conn, $views, $mint, $pull, new SesarPush($db, $client, $conn, $views, $mint, $pull));
	}

	// =======================================================================
	// The page
	// =======================================================================

	/**
	 * @param array $jobs {sample_id, igsn, move_from, add, choices} as SesarCompare::apply() takes them
	 * @return string the run's uuid (kick() starts it)
	 * @throws SesarError 400 nothing (usable) to do, 409 when a run is open
	 */
	public function start($userpkey, array $jobs, $email)
	{
		$clean = array();
		foreach ($jobs as $j) {
			$j = self::job($j);
			if ($j === null) throw new SesarError(400, 'Bad request.');
			$clean[$j['sample_id']] = $j;
		}
		if (empty($clean)) throw new SesarError(400, 'There is nothing to change.');
		if (count($clean) > self::MAX_JOBS) throw new SesarError(400, 'That is more than ' . self::MAX_JOBS . ' samples at once. Please choose one project at a time.');
		$uuid = UUID::v4();
		$made = $this->db->get_var_prepared(
			"WITH n AS (INSERT INTO strabosamples.sesar_compare_runs (uuid, userpkey, environment, jobs, total, email_on_done)
			            VALUES ($1, $2, $3, $4::jsonb, $5, $6)
			            ON CONFLICT (userpkey, environment) WHERE status IN ('queued', 'running') DO NOTHING RETURNING uuid)
			 SELECT uuid FROM n",
			array($uuid, (int)$userpkey, $this->env, json_encode(array_values($clean)), count($clean), $email ? 't' : 'f')
		);
		if ($made === null) {
			if ($this->open($userpkey)) throw new SesarError(409, 'StraboSpot is still working on your last changes. Please wait until they are finished.');
			throw new SesarError(500, 'StraboSpot could not start. Nothing was changed.');
		}
		$this->db->prepare_query("UPDATE strabosamples.sesar_compare_runs SET seen_at = now() WHERE userpkey = $1 AND environment = $2 AND uuid <> $3 AND seen_at IS NULL",
			array((int)$userpkey, $this->env, $uuid));
		return $uuid;
	}

	/** One job from the browser with known keys only, or null. */
	private static function job($j)
	{
		if (!is_array($j)) return null;
		$str = function ($k) use ($j) { return isset($j[$k]) && is_scalar($j[$k]) ? (string)$j[$k] : ''; };
		if ($str('sample_id') === '' || $str('igsn') === '') return null;
		$choices = array();
		foreach (isset($j['choices']) && is_array($j['choices']) ? $j['choices'] : array() as $field => $c) {
			if (!isset(SesarCompare::LABELS[$field]) || !is_array($c) || !isset($c['side']) || !in_array($c['side'], array('o', 't'), true)) return null;
			$v = array('side' => $c['side']);
			foreach (array('ours', 'theirs') as $k) {
				if (!array_key_exists($k, $c) || !($c[$k] === null || is_string($c[$k]))) return null;
				$v[$k] = $c[$k];
			}
			$choices[$field] = $v;
		}
		return array('sample_id' => $str('sample_id'), 'igsn' => $str('igsn'), 'move_from' => $str('move_from'), 'add' => !empty($j['add']), 'choices' => $choices);
	}

	private function open($userpkey)
	{
		return $this->db->get_var_prepared("SELECT 1 FROM strabosamples.sesar_compare_runs WHERE userpkey = $1 AND environment = $2 AND status IN ('queued', 'running')",
			array((int)$userpkey, $this->env)) !== null;
	}

	/**
	 * The run the user should know about: an open one, or a finished one
	 * they have not closed yet.
	 * @return array|null {uuid, status, pos, total, email, stopping, message, seconds,
	 *   (when finished) items[] {id, igsn, ok: true|false|null (not done), result|message}}
	 */
	public function view($userpkey, $items = true)
	{
		$r = $this->db->get_row_prepared(
			"SELECT pkey, uuid, status, pos, total, email_on_done, stop_requested, message,
			        extract(epoch FROM COALESCE(finished_at, now()) - started_at)::int AS seconds
			   FROM strabosamples.sesar_compare_runs
			  WHERE userpkey = $1 AND environment = $2 AND seen_at IS NULL ORDER BY pkey DESC LIMIT 1",
			array((int)$userpkey, $this->env)
		);
		if ($r === null) return null;
		$out = array('uuid' => $r->uuid, 'status' => $r->status, 'pos' => (int)$r->pos, 'total' => (int)$r->total, 'email' => $r->email_on_done === 't',
			'stopping' => $r->stop_requested === 't', 'message' => $r->message, 'seconds' => $r->seconds === null ? 0 : (int)$r->seconds);
		if (!$items || in_array($r->status, array('queued', 'running'), true)) return $out;
		$out['items'] = array();
		foreach ($this->items((int)$r->pkey) as $it) {
			$out['items'][] = array('id' => $it['job']['sample_id'], 'igsn' => $it['job']['igsn'], 'ok' => $it['ok'], 'result' => $it['result'], 'message' => $it['message']);
		}
		return $out;
	}

	/** Every job of a run with its outcome: {job, ok: true|false|null, result|null, message|null}. */
	private function items($pkey)
	{
		$r = $this->db->get_row_prepared("SELECT jobs::text AS jobs, results::text AS results FROM strabosamples.sesar_compare_runs WHERE pkey = $1", array((int)$pkey));
		$results = json_decode($r->results, true);
		$out = array();
		foreach (json_decode($r->jobs, true) as $i => $j) {
			$x = isset($results[$i]) ? $results[$i] : null;
			$out[] = array('job' => $j, 'ok' => $x === null ? null : $x['ok'], 'result' => $x !== null && isset($x['result']) ? $x['result'] : null,
				'message' => $x !== null && isset($x['message']) ? $x['message'] : null);
		}
		return $out;
	}

	/** Stops before the next sample. */
	public function stop($userpkey) { $this->set($userpkey, 'stop_requested = TRUE', array()); }

	public function email($userpkey, $on) { $this->set($userpkey, 'email_on_done = $3', array($on ? 't' : 'f')); }

	private function set($userpkey, $what, array $more)
	{
		$this->db->prepare_query("UPDATE strabosamples.sesar_compare_runs SET $what WHERE userpkey = $1 AND environment = $2 AND status IN ('queued', 'running')",
			array_merge(array((int)$userpkey, $this->env), $more));
	}

	/** The user has read the result. */
	public function seen($userpkey)
	{
		$this->db->prepare_query("UPDATE strabosamples.sesar_compare_runs SET seen_at = now()
			WHERE userpkey = $1 AND environment = $2 AND seen_at IS NULL AND status NOT IN ('queued', 'running')", array((int)$userpkey, $this->env));
	}

	/** A new run with what the last one did not do. @return string uuid */
	public function retry($userpkey)
	{
		$r = $this->db->get_row_prepared("SELECT pkey, email_on_done FROM strabosamples.sesar_compare_runs
			WHERE userpkey = $1 AND environment = $2 AND status NOT IN ('queued', 'running') ORDER BY pkey DESC LIMIT 1", array((int)$userpkey, $this->env));
		$jobs = array();
		if ($r !== null) foreach ($this->items((int)$r->pkey) as $it) if ($it['ok'] !== true) $jobs[] = $it['job'];
		return $this->start($userpkey, $jobs, $r !== null && $r->email_on_done === 't');
	}

	// =======================================================================
	// Starting the worker
	// =======================================================================

	/** Starts the worker for one run without waiting for it (as the Export Builder does). */
	public static function kick($uuid)
	{
		if (!UUID::is_valid($uuid)) return;
		$cfg = export_config();
		export_ensure_dirs($cfg);
		@exec('cd ' . escapeshellarg($cfg['web_root']) . ' && nohup ' . escapeshellcmd($cfg['php_binary'])
			. ' samplesdb/tools/sesar_compare_worker.php --run=' . $uuid
			. ' >> ' . escapeshellarg(rtrim($cfg['log_root'], '/') . '/sesar_compare.log') . ' 2>&1 < /dev/null &');
	}

	/** Starts open runs again that no worker is on. @return string[] their uuids */
	public static function recover($db, $userpkey = null)
	{
		$rows = $db->get_results_prepared(
			"SELECT uuid FROM strabosamples.sesar_compare_runs r
			  WHERE status IN ('queued', 'running') AND COALESCE(heartbeat_at, created_at) < now() - interval '20 seconds'
			    AND ($1::int IS NULL OR userpkey = $1::int)
			    AND NOT EXISTS (SELECT 1 FROM pg_locks l WHERE l.locktype = 'advisory' AND l.classid = $2::int::oid AND l.objid = r.pkey::int::oid AND l.granted
			                       AND l.database = (SELECT oid FROM pg_database WHERE datname = current_database()))
			  ORDER BY pkey LIMIT 5",
			array($userpkey === null ? null : (int)$userpkey, self::LOCK_NS)
		);
		$out = array();
		foreach ((is_array($rows) ? $rows : array()) as $r) { self::kick($r->uuid); $out[] = $r->uuid; }
		return $out;
	}

	// =======================================================================
	// The worker
	// =======================================================================

	/**
	 * Works on one run until it is finished, stopped or cannot go on.
	 * @param callable $apply fn($userpkey, $sampleId, array $job): result (SesarCompare::apply)
	 * @param callable $log   fn($text)
	 * @param int $pause seconds before a sample that SESAR did not answer is tried once more
	 * @return string|null the status it ended with; null = not ours to run
	 */
	public function work($uuid, callable $apply, callable $log, $pause = 5)
	{
		$pkey = $this->db->get_var_prepared("SELECT pkey FROM strabosamples.sesar_compare_runs WHERE uuid = $1 AND environment = $2 AND status IN ('queued', 'running')",
			array($uuid, $this->env));
		if ($pkey === null) return null;
		$pkey = (int)$pkey;
		if ($this->db->get_var_prepared("SELECT pg_try_advisory_lock($1, $2)", array(self::LOCK_NS, $pkey)) !== 't') return null;   // another worker has it
		$silent = 0;
		try {
			while (true) {
				$r = $this->db->get_row_prepared(
					"WITH u AS (UPDATE strabosamples.sesar_compare_runs
					               SET status = 'running', started_at = COALESCE(started_at, now()), heartbeat_at = now(), attempt = attempt + 1
					             WHERE pkey = $1 AND status IN ('queued', 'running')
					         RETURNING userpkey, pos, total, attempt, stop_requested, (jobs->pos)::text AS job)
					 SELECT * FROM u", array($pkey));
				if ($r === null) return null;
				$u = (int)$r->userpkey;
				if ((int)$r->pos >= (int)$r->total) return $this->finish($pkey, $u, 'done', null, $log);
				if ($r->stop_requested === 't') return $this->finish($pkey, $u, 'stopped', null, $log);
				$job = json_decode($r->job, true);
				if ((int)$r->attempt > self::MAX_ATTEMPTS) {
					$this->record($pkey, array('ok' => false, 'message' => 'StraboSpot had a problem with this sample. Please compare it again.'));
					$log("run $uuid: gave up on {$job['sample_id']} after " . self::MAX_ATTEMPTS . ' starts');
					continue;
				}
				$t0 = microtime(true);
				try {
					try {
						$res = $apply($u, $job['sample_id'], $job);
					} catch (SesarError $e) {
						if (!self::noAnswer($e)) throw $e;
						sleep($pause);
						$res = $apply($u, $job['sample_id'], $job);
					}
					$silent = 0;
					$out = array('ok' => true, 'result' => $res);
				} catch (SesarError $e) {
					if (in_array($e->kind, SesarEndpoint::SETUP_KINDS, true)) {
						$log("run $uuid: connection refused: " . $e->getMessage());
						return $this->finish($pkey, $u, 'failed', 'SESAR did not accept your connection any more. Go back to IGSNs, connect again, then open Compare with SESAR and continue.', $log);
					}
					$silent = self::noAnswer($e) ? $silent + 1 : 0;
					$out = array('ok' => false, 'message' => SesarEndpoint::timeout($e)->getMessage());
				} catch (Throwable $e) {
					$log("run $uuid: {$job['sample_id']}: " . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
					$out = array('ok' => false, 'message' => 'StraboSpot had a problem with this sample. Please compare it again.');
				}
				$out['ms'] = (int)round((microtime(true) - $t0) * 1000);
				$this->record($pkey, $out);
				if ($out['ok']) {
					(new SesarCompareProgress($this->db, $this->env))->applied($u, $job['sample_id'], $res['igsn'], empty($res['skipped']));
				}
				if ($silent >= self::MAX_SILENT) return $this->finish($pkey, $u, 'failed', 'SESAR stopped answering. Please try the rest again later.', $log);
			}
		} finally {
			$this->db->get_var_prepared("SELECT pg_advisory_unlock($1, $2)", array(self::LOCK_NS, $pkey));
		}
	}

	/** SESAR was silent or broken. Not StraboSpot's own refusals (409 ...), which have kind 'server' too. */
	private static function noAnswer(SesarError $e) { return $e->status === 0 || $e->status >= 500; }

	private function record($pkey, array $out)
	{
		$n = $this->db->prepare_query("UPDATE strabosamples.sesar_compare_runs SET results = results || jsonb_build_array($2::jsonb), pos = pos + 1, attempt = 0, heartbeat_at = now()
			WHERE pkey = $1", array($pkey, json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE)));
		if ($n !== 1) throw new RuntimeException('the result could not be saved');   // the worker ends; recover() starts another
	}

	private function finish($pkey, $userpkey, $status, $message, callable $log)
	{
		$mail = $this->db->get_var_prepared(
			"WITH u AS (UPDATE strabosamples.sesar_compare_runs SET status = $2, message = $3, finished_at = now(), heartbeat_at = now() WHERE pkey = $1 RETURNING email_on_done)
			 SELECT email_on_done FROM u", array($pkey, $status, $message));
		$n = array('ok' => 0, 'bad' => 0, 'left' => 0, 'linked' => 0, 'sent' => 0, 'copied' => 0, 'ms' => 0);
		$items = $this->items($pkey);
		foreach ($items as $it) {
			$n[$it['ok'] === true ? 'ok' : ($it['ok'] === false ? 'bad' : 'left')]++;
			if ($it['ok'] !== true) continue;
			if ($it['result']['linked']) $n['linked']++;
			if (!empty($it['result']['sent'])) $n['sent']++;
			if (!empty($it['result']['copied'])) $n['copied']++;
		}
		if ($status === 'done' && $n['bad'] === 0) (new SesarCompareProgress($this->db, $this->env))->finished($userpkey);
		$log("run of user $userpkey: $status, {$n['ok']} done, {$n['bad']} failed, {$n['left']} left" . ($message === null ? '' : " ($message)"));
		if ($mail === 't') {
			try { $this->mail($userpkey, $status, $message, $n, count($items)); $log("run of user $userpkey: email sent"); }
			catch (Throwable $e) { $log("run of user $userpkey: email FAILED: " . $e->getMessage()); }
		}
		return $status;
	}

	private function mail($userpkey, $status, $message, array $n, $total)
	{
		$u = $this->db->get_row_prepared("SELECT email, firstname FROM users WHERE pkey = $1 AND (deleted IS NULL OR deleted = FALSE)", array((int)$userpkey));
		if ($u === null) throw new Exception('no such user');
		$site = rtrim(export_config()['site_url'], '/');
		$all = $status === 'done' && $n['bad'] === 0;
		$facts = array('Samples done' => $n['ok'] . ' of ' . $total, 'IGSNs linked' => $n['linked'], 'SESAR records updated' => $n['sent'], 'Samples updated in StraboSpot' => $n['copied']);
		if ($n['bad']) $facts['Could not be done'] = $n['bad'];
		$intro = array($all ? 'StraboSpot has finished the changes you chose in Compare with SESAR.'
			: ($status === 'done' ? 'StraboSpot has finished the changes you chose in Compare with SESAR, but some samples could not be done.'
				: ($status === 'stopped' ? 'The changes you chose in Compare with SESAR were stopped before the end.' : 'StraboSpot could not finish the changes you chose in Compare with SESAR.')));
		if ($message !== null) $intro[] = $message;
		$m = StraboMail::render(array(
			'title'    => $all ? 'Your samples and SESAR are up to date' : 'Compare with SESAR needs another look',
			'greeting' => 'Hi ' . (trim((string)$u->firstname) !== '' ? $u->firstname : 'there') . ',',
			'intro'    => $intro,
			'facts'    => array_map('strval', $facts),
			'button'   => array('See the result', "$site/samples_igsn.php?compare=1"),
			'after'    => $all ? array() : array('What was done stays done. You can try the rest again from that page.'),
			'site_url' => $site,
			'footer'   => 'You asked to be emailed when Compare with SESAR finished.',
		));
		StraboMail::send($u->email, $all ? 'Compare with SESAR is finished' : 'Compare with SESAR: some samples are not done', $m);
	}
}
