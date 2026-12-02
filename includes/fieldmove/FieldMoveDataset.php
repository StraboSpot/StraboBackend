<?php
/**
 * File: includes/fieldmove/FieldMoveDataset.php
 * Description: Moves a StraboField dataset, with its spots, into another project of the same account
 *              (My StraboField Data, "Move Dataset", /field_move). It replaces the old move_dataset.php,
 *              which moved the dataset in Neo4j but left the search index, the mirror's spot rows and
 *              the sample links with the old project.
 *              What follows the dataset:
 *                Neo4j         the dataset hangs under the new project; tags follow their spots (a tag
 *                              of the old project that holds spots of the dataset is in the new one
 *                              too, with those spots; the old project's tags let go of spots that
 *                              left it). Spots and the dataset record are not changed.
 *                PG mirror     the dataset row and its spot rows under the new project; every spot's
 *                              keywords (they hold the project's name); both projects' map centres.
 *                search index  every spot row and photo row under the new project (id, name, public
 *                              or not), none left under the old one; the spots' search text.
 *                StraboSamples the sample links name the new project.
 *              A version of both projects is saved first. The move and the coarse part (which project
 *              a row belongs to) are done at once; a background worker (includes/fieldrename/
 *              run_rename.php, a field_rename row of kind "move") rewrites the per-spot rows.
 *              Owner only; not for projects with active collaborators.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class FieldMoveDataset
{
	private $db;
	private $neodb;
	private $webroot;

	public function __construct($db, $neodb)
	{
		$this->db = $db;
		$this->neodb = $neodb;
		$this->webroot = dirname(__DIR__, 2);
		if (!class_exists('StraboSpot', false)) require_once $this->webroot . '/db/strabospotclass.php';
		if (!class_exists('UUID', false)) require_once $this->webroot . '/includes/UUID.php';
		if (!class_exists('geoPHP', false)) require_once $this->webroot . '/includes/geophp/geoPHP.inc';
		if (!function_exists('field_search_sync_dataset')) require_once $this->webroot . '/db/lib/search_sync.php';
	}

	public static function token()
	{
		if (empty($_SESSION['fieldmove_csrf'])) $_SESSION['fieldmove_csrf'] = bin2hex(random_bytes(16));
		return $_SESSION['fieldmove_csrf'];
	}

	public static function tokenOk($given)
	{
		return is_string($given) && !empty($_SESSION['fieldmove_csrf']) && hash_equals($_SESSION['fieldmove_csrf'], $given);
	}

	private static function isId($id)
	{
		return is_scalar($id) && preg_match('/^\d{1,18}$/', (string)$id) === 1;
	}

	private function strabo($userpkey)
	{
		$s = new StraboSpot($this->neodb, (int)$userpkey, $this->db);
		$s->setuuid(new UUID());
		return $s;
	}

	private function shared($userpkey, $projectId)
	{
		return (int)$this->db->get_var_prepared(
			"select count(*) from collaborators where strabo_project_id = $1 and project_owner_user_pkey = $2 and accepted = true and disabled = false",
			array((string)$projectId, (int)$userpkey)) > 0;
	}

	private static function projectName($description, $flat, $old)
	{
		$d = is_string($description) && $description !== '' ? json_decode($description) : null;
		if (is_object($d) && isset($d->project_name) && is_scalar($d->project_name) && (string)$d->project_name !== '') return (string)$d->project_name;
		if ($flat !== null && (string)$flat !== '') return (string)$flat;
		return (string)$old;
	}

	/** A Cypher string that keeps every character (for stored JSON text). */
	private static function literalExact($v)
	{
		return "'" . strtr((string)$v, array("\\" => "\\\\", "'" => "\\'", "\n" => "\\n", "\r" => "\\r", "\t" => "\\t")) . "'";
	}

	/**
	 * The dataset, the project it is in and the projects it can go to; null
	 * when it is not this account's.
	 *
	 * @return array|null ['id', 'name', 'spots', 'project_id', 'project_name', 'refusal' => words or null,
	 *                     'targets' => [['id', 'name']], 'shared_targets' => how many projects are left out as shared]
	 */
	public function item($userpkey, $datasetId)
	{
		$userpkey = (int)$userpkey;
		if (!self::isId($datasetId)) return null;
		$rows = $this->neodb->get_results("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where d.id = $datasetId and d.userpkey = $userpkey and p.userpkey = $userpkey
			return d.name as name, p.id as pid, p.desc_project_name as pname, p.json_description as des, p.projectname as old");
		if (!$rows || !self::isId($rows[0]->get('pid'))) return null;
		$out = array('id' => (string)$datasetId, 'name' => (string)$rows[0]->get('name'), 'project_id' => (string)$rows[0]->get('pid'),
			'project_name' => self::projectName($rows[0]->get('des'), $rows[0]->get('pname'), $rows[0]->get('old')), 'refusal' => null, 'targets' => array(), 'shared_targets' => 0);
		$out['spots'] = (int)$this->neodb->get_var("match (d:Dataset)-[:HAS_SPOT]->(s:Spot) where d.id = $datasetId and d.userpkey = $userpkey return count(distinct s)");
		if (count($rows) > 1) $out['refusal'] = "This dataset is part of more than one project, so it cannot be moved here. Please tell the StraboSpot team.";
		elseif ($this->shared($userpkey, $out['project_id'])) $out['refusal'] = "This dataset is in a project shared with collaborators. Moving it away would take it from them, so it is not available for shared projects.";
		foreach ($this->neodb->get_results("match (p:Project) where p.userpkey = $userpkey return p.id as id, p.desc_project_name as name, p.json_description as des, p.projectname as old") ?: array() as $r) {
			$pid = $r->get('id');
			if (!self::isId($pid) || (string)$pid === $out['project_id']) continue;
			if ($this->shared($userpkey, $pid)) { $out['shared_targets']++; continue; }
			$name = self::projectName($r->get('des'), $r->get('name'), $r->get('old'));
			$out['targets'][] = array('id' => (string)$pid, 'name' => $name === '' ? '(unnamed project)' : $name);
		}
		usort($out['targets'], function ($a, $b) { return strcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']); });
		return $out;
	}

	/** The dataset's spot ids; with $stayIn, only those that are ALSO in another dataset of that project. */
	private function spotIds($userpkey, $datasetId, $stayIn = null)
	{
		$q = $stayIn === null
			? "match (d:Dataset)-[:HAS_SPOT]->(s:Spot) where d.id = $datasetId and d.userpkey = $userpkey and s.userpkey = $userpkey return distinct s.id as id"
			: "match (d:Dataset)-[:HAS_SPOT]->(s:Spot)<-[:HAS_SPOT]-(o:Dataset)<-[:HAS_DATASET]-(p:Project) where d.id = $datasetId and d.userpkey = $userpkey and s.userpkey = $userpkey
				and id(o) <> id(d) and p.id = $stayIn and p.userpkey = $userpkey return distinct s.id as id";
		$out = array();
		foreach ($this->neodb->get_results($q) ?: array() as $r) if (self::isId($r->get('id'))) $out[] = (string)$r->get('id');
		return $out;
	}

	/**
	 * Move the dataset into another project of the account.
	 *
	 * @param mixed $background true: start the worker; false: do its part here; 'hold': leave the job queued (tests)
	 * @return array ['from', 'to', 'spots', 'tags' => tags added to or merged in the new project, 'job'] or ['error' => words for the user]
	 */
	public function move($userpkey, $datasetId, $targetProjectId, $background = true)
	{
		$userpkey = (int)$userpkey;
		$item = $this->item($userpkey, $datasetId);
		if (!$item) return array('error' => "That dataset was not found in your account.");
		if ($item['refusal'] !== null) return array('error' => $item['refusal']);
		if (!self::isId($targetProjectId)) return array('error' => "Please choose the project to move the dataset into.");
		$targetProjectId = (string)$targetProjectId;
		if ($targetProjectId === $item['project_id']) return array('error' => "The dataset is in that project already.");
		$target = null;
		foreach ($item['targets'] as $t) if ($t['id'] === $targetProjectId) $target = $t;
		if (!$target) {
			$mine = (int)$this->neodb->get_var("match (p:Project) where p.id = $targetProjectId and p.userpkey = $userpkey return count(p)");
			return array('error' => $mine > 0 ? "That project is shared with collaborators. A dataset cannot be moved into a shared project here." : "That project was not found in your account.");
		}
		$from = $item['project_id'];
		$strabo = $this->strabo($userpkey);

		// 0. A version of both projects, as they are now.
		$strabo->createVersion($from);
		$strabo->createVersion($targetProjectId);

		$spots = $this->spotIds($userpkey, $datasetId);
		$staying = array_flip($this->spotIds($userpkey, $datasetId, $from));   // also in another dataset of the old project
		$gone = array(); foreach ($spots as $id) if (!isset($staying[$id])) $gone[] = $id;

		// 1. Tags follow their spots. A tag of the old project that holds spots of the dataset is in the new
		//    project as well, holding THOSE spots (same tag id there: they are added to it; else the tag is
		//    made there with them). The old project's tags let go of the spots that leave it; a spot that
		//    stays in it through another dataset stays in its tags too. Other spots of a tag are not touched.
		$tagsMoved = 0;
		$fromRaw = $this->neodb->get_var("match (p:Project) where p.id = $from and p.userpkey = $userpkey return p.json_tags");
		$fromTags = ($fromRaw === null || $fromRaw === '') ? array() : json_decode((string)$fromRaw);
		if (is_array($fromTags) && $fromTags && $spots) {
			$has = array_flip($spots); $leaving = array_flip($gone);
			$raw = $this->neodb->get_var("match (p:Project) where p.id = $targetProjectId and p.userpkey = $userpkey return p.json_tags");
			$toTags = ($raw === null || $raw === '') ? array() : json_decode((string)$raw);
			if (is_array($toTags)) {
				$fromChanged = false;
				foreach ($fromTags as $tag) {
					if (!is_object($tag) || !isset($tag->spots) || !is_array($tag->spots)) continue;
					$mine = array(); $rest = array();
					foreach ($tag->spots as $sid) {
						if (isset($has[(string)$sid])) $mine[] = $sid;
						if (!isset($leaving[(string)$sid])) $rest[] = $sid;
					}
					if (!$mine) continue;
					$found = false;
					foreach ($toTags as $tt) {
						if (!is_object($tt) || !isset($tt->id, $tag->id) || (string)$tt->id !== (string)$tag->id) continue;
						$found = true;
						$there = array(); foreach ((array)($tt->spots ?? array()) as $sid) $there[(string)$sid] = true;
						$list = array_values((array)($tt->spots ?? array()));
						foreach ($mine as $sid) if (!isset($there[(string)$sid])) { $list[] = $sid; $there[(string)$sid] = true; }
						$tt->spots = $list;
					}
					if (!$found) { $copy = clone $tag; $copy->spots = $mine; $toTags[] = $copy; }
					if (count($rest) !== count($tag->spots)) { $tag->spots = $rest; $fromChanged = true; }
					$tagsMoved++;
				}
				if ($tagsMoved > 0) {
					$this->neodb->query("match (p:Project) where p.id = $targetProjectId and p.userpkey = $userpkey set p.json_tags = " . self::literalExact(json_encode($toTags)) . " return count(p)");
					if ($fromChanged) $this->neodb->query("match (p:Project) where p.id = $from and p.userpkey = $userpkey set p.json_tags = " . self::literalExact(json_encode($fromTags)) . " return count(p)");
				}
			}
		}

		// 2. The dataset hangs under the new project.
		$n = (int)$this->neodb->get_var("match (t:Project) where t.id = $targetProjectId and t.userpkey = $userpkey with t limit 1
			match (p:Project)-[r:HAS_DATASET]->(d:Dataset) where d.id = $datasetId and d.userpkey = $userpkey and p.userpkey = $userpkey
			delete r with distinct t, d merge (t)-[:HAS_DATASET]->(d) return count(d)");
		if ($n < 1) return array('error' => "The dataset could not be moved. Please try again.");

		// 3. At once, the coarse part: which project the mirror's and the index's rows belong to.
		$strabo->buildPgProject($targetProjectId);
		$tp = $this->db->get_row_prepared("select project_pkey, project_name, ispublic from project where user_pkey = $1 and strabo_project_id = $2 limit 1", array($userpkey, $targetProjectId));
		if ($tp) {
			$dp = (int)$this->db->get_var_prepared("select dataset_pkey from dataset where user_pkey = $1 and strabo_dataset_id = $2 limit 1", array($userpkey, (string)$datasetId));
			if ($dp > 0) {
				$this->db->prepare_query("update dataset set project_pkey = $1 where dataset_pkey = $2", array((int)$tp->project_pkey, $dp));
				$this->db->prepare_query("update spot set project_pkey = $1 where dataset_pkey = $2", array((int)$tp->project_pkey, $dp));
			}
			$pub = ($tp->ispublic === 't' || $tp->ispublic === true) ? 'true' : 'false';
			foreach (array_chunk($gone, 1000) as $chunk) {
				$in = "'" . implode("','", $chunk) . "'";
				// (a spot that is in the new project already, through another dataset, has its row there)
				$this->db->prepare_query("delete from strabosearch.item_hit o where o.item_type = 'spot' and o.project_subsystem = 'field' and o.item_userpkey = $1 and o.project_id = $2 and o.item_id in ($in)
					and exists (select 1 from strabosearch.item_hit n where n.item_type = 'spot' and n.project_subsystem = 'field' and n.item_userpkey = $1 and n.project_id = $3 and n.item_id = o.item_id)",
					array($userpkey, $from, $targetProjectId));
				$this->db->prepare_query("update strabosearch.item_hit set project_id = $3, project_name = $4, project_ispublic = $pub, last_synced = now()
					where item_type = 'spot' and project_subsystem = 'field' and item_userpkey = $1 and project_id = $2 and item_id in ($in)", array($userpkey, $from, $targetProjectId, (string)$tp->project_name));
				$this->db->prepare_query("update strabosearch.image_hit set project_id = $3, project_ispublic = $pub, last_synced = now()
					where image_subsystem = 'field' and image_userpkey = $1 and project_id = $2 and parent_spot_id in ($in)", array($userpkey, $from, $targetProjectId));
			}
		}

		// 4. The note of it, and the job: the per-spot rows.
		$this->db->prepare_query("insert into field_rename (user_pkey, kind, item_id, project_id, from_project_id, old_name, new_name, total_count) values ($1, 'move', $2, $3, $4, $5, $6, $7)",
			array($userpkey, (string)$datasetId, $targetProjectId, $from, $item['project_name'], $target['name'], count($spots)));
		$job = (int)$this->db->get_var_prepared("select max(pkey) from field_rename where user_pkey = $1 and kind = 'move' and item_id = $2", array($userpkey, (string)$datasetId));
		if ($job > 0 && $background === true) {
			exec('nohup ' . escapeshellarg(PHP_BINDIR . '/php') . ' ' . escapeshellarg(dirname(__DIR__) . '/fieldrename/run_rename.php') . ' ' . $job . ' > /dev/null 2>&1 &');
		} elseif ($job > 0 && $background === false) {
			$this->refresh($job);
		}
		return array('from' => $from, 'to' => $targetProjectId, 'spots' => count($spots), 'tags' => $tagsMoved, 'job' => $job);
	}

	/**
	 * The worker's part: the dataset's mirror rows, search rows and sample
	 * links written again for the project it is in now. Safe to run twice.
	 */
	public function refresh($pkey)
	{
		$pkey = (int)$pkey;
		$this->db->prepare_query("update field_rename set status = 'running', started_at = now() where pkey = $1 and kind = 'move' and status in ('queued', 'failed')", array($pkey));
		$row = $this->db->get_row_prepared("select * from field_rename where pkey = $1 and kind = 'move'", array($pkey));
		if (!$row || (string)$row->status !== 'running') return false;
		$userpkey = (int)$row->user_pkey; $did = (string)$row->item_id; $from = (string)$row->from_project_id;
		try {
			if (!self::isId($did) || !self::isId($from)) throw new Exception("the job's ids cannot be read");
			$strabo = $this->strabo($userpkey);
			// (the project the dataset is in NOW: a second move may have followed)
			$now = (string)$this->neodb->get_var("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where d.id = $did and d.userpkey = $userpkey and p.userpkey = $userpkey return p.id limit 1");
			if (self::isId($now)) {
				$spots = $this->spotIds($userpkey, $did);
				if ($spots) {
					$strabo->buildPgDataset($did);
					field_search_sync_dataset($this->db, $this->neodb, $did, $userpkey);
					// sample links name the project and the dataset of their spot
					foreach (array_chunk($spots, 200) as $chunk) {
						$rows = $this->neodb->get_results("match (s:Spot) where s.userpkey = $userpkey and s.id in [" . implode(',', $chunk) . "] and exists(s.json_samples) return distinct s.id as id");
						foreach ($rows ?: array() as $r) if (self::isId($r->get('id'))) $strabo->resyncSpotSamples((string)$r->get('id'), $now, $did);
					}
					// nothing of these spots stays in the index under the old project, unless the spot is still in it
					if ($now !== $from) {
						$staying = array_flip($this->spotIds($userpkey, $did, $from));
						$gone = array(); foreach ($spots as $id) if (!isset($staying[$id])) $gone[] = $id;
						foreach (array_chunk($gone, 1000) as $chunk) {
							$in = "'" . implode("','", $chunk) . "'";
							$this->db->prepare_query("delete from strabosearch.item_hit where item_type = 'spot' and project_subsystem = 'field' and item_userpkey = $1 and project_id = $2 and item_id in ($in)", array($userpkey, $from));
						}
					}
					// a dataset's rows name that dataset alone: a spot that is in another dataset as well (of this
					// project or of the old one) gets a row per project, each with all its datasets there
					if (class_exists('StraboSearchSync', false)) {
						$rows = $this->neodb->get_results("match (d:Dataset)-[:HAS_SPOT]->(s:Spot)<-[:HAS_SPOT]-(o:Dataset) where d.id = $did and d.userpkey = $userpkey and o.userpkey = $userpkey
							and id(o) <> id(d) and s.userpkey = $userpkey return distinct s.id as id");
						foreach ($rows ?: array() as $r) if (self::isId($r->get('id'))) StraboSearchSync::touchSpot($this->db, $this->neodb, (string)$r->get('id'), $userpkey);
					}
				}
				$strabo->setProjectCenter($now); $strabo->buildPgProject($now);
			}
			if ((int)$this->neodb->get_var("match (p:Project) where p.id = $from and p.userpkey = $userpkey return count(p)") > 0) { $strabo->setProjectCenter($from); $strabo->buildPgProject($from); }
			$this->db->prepare_query("update field_rename set status = 'done', finished_at = now(), done_count = total_count, message = null where pkey = $1", array($pkey));
			return true;
		} catch (\Throwable $e) {
			error_log("FieldMoveDataset $pkey (user $userpkey, dataset $did): " . $e->getMessage() . " at " . basename($e->getFile()) . ":" . $e->getLine());
			try { $this->neodb->reconnect(); } catch (\Throwable $e2) {}
			$this->db->prepare_query("update field_rename set status = 'failed', finished_at = now(), message = $2 where pkey = $1", array($pkey, substr($e->getMessage(), 0, 500)));
			return false;
		}
	}
}
