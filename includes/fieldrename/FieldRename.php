<?php
/**
 * File: includes/fieldrename/FieldRename.php
 * Description: Renames a StraboField project or dataset from the website (My StraboField Data, /field_rename).
 *              A name is stored in several places, and all of them follow:
 *                Neo4j         the Project's json_description (the "description" the API gives the
 *                              app; project_name inside it), desc_project_name (the same name on its
 *                              own) and, on old projects, projectname / the Dataset's name; and the
 *                              record's last-changed time: the record itself was edited
 *                PG mirror     project.project_name and its keywords, dataset.dataset_name,
 *                              and the keywords of every spot (they hold both names)
 *                search index  item_hit.project_name, and the search text of every spot
 *              The name, the mirror's project / dataset row and the index's project name are
 *              changed at once. The per-spot search text is written again by a background
 *              worker (run_rename.php), one dataset at a time, because a large project takes
 *              a minute or two. Saved versions, DOIs and transfer records keep the name the
 *              project had when they were made.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class FieldRename
{
	const NAME_MAX = 200;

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

	// ---- form token ----------------------------------------------------------

	public static function token()
	{
		if (empty($_SESSION['fieldrename_csrf'])) $_SESSION['fieldrename_csrf'] = bin2hex(random_bytes(16));
		return $_SESSION['fieldrename_csrf'];
	}

	public static function tokenOk($given)
	{
		return is_string($given) && !empty($_SESSION['fieldrename_csrf']) && hash_equals($_SESSION['fieldrename_csrf'], $given);
	}

	public static function tableReady($db)
	{
		return (bool)$db->get_var("select to_regclass('public.field_rename') is not null");
	}

	// ---- reading -------------------------------------------------------------

	private static function isId($id)
	{
		return is_scalar($id) && preg_match('/^\d{1,18}$/', (string)$id) === 1;
	}

	/** One space between words, none around, no line breaks, at most NAME_MAX characters. */
	public static function cleanName($name)
	{
		$name = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string)$name) ?? '');
		return mb_substr($name, 0, self::NAME_MAX);
	}

	private function strabo($userpkey)
	{
		$s = new StraboSpot($this->neodb, (int)$userpkey, $this->db);
		$s->setuuid(new UUID());
		return $s;
	}

	private function hasCollaborators($userpkey, $projectId)
	{
		return (int)$this->db->get_var_prepared(
			"select count(*) from collaborators where strabo_project_id = $1 and project_owner_user_pkey = $2 and accepted = true and disabled = false",
			array((string)$projectId, (int)$userpkey)) > 0;
	}

	/**
	 * What is to be renamed, or null when it is not this account's to rename.
	 *
	 * @param string $kind 'project' | 'dataset'
	 * @return array|null ['kind', 'id', 'name', 'project_id', 'project_name', 'datasets' => [ids], 'refusal' => words or null]
	 */
	public function item($userpkey, $kind, $id)
	{
		$userpkey = (int)$userpkey;
		if (!self::isId($id)) return null;
		if ($kind === 'project') {
			$rows = $this->neodb->get_results("match (p:Project) where p.id = $id and p.userpkey = $userpkey return p.desc_project_name as name, p.json_description as des, p.projectname as old limit 1");
			if (!$rows) return null;
			$name = self::projectName($rows[0]->get('des'), $rows[0]->get('name'), $rows[0]->get('old'));
			$out = array('kind' => 'project', 'id' => (string)$id, 'name' => $name, 'project_id' => (string)$id,
				'project_name' => $name, 'datasets' => array(), 'refusal' => null,
				'description' => $rows[0]->get('des'), 'has_old_name' => $rows[0]->get('old') !== null);
			foreach ($this->neodb->get_results("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where p.id = $id and p.userpkey = $userpkey and d.userpkey = $userpkey return distinct d.id as id") ?: array() as $r) {
				if (self::isId($r->get('id'))) $out['datasets'][] = (string)$r->get('id');
			}
			return $out;
		}
		if ($kind !== 'dataset') return null;
		// (a dataset of a project this account owns: the same rule as the upload API)
		$rows = $this->neodb->get_results("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where d.id = $id and d.userpkey = $userpkey and p.userpkey = $userpkey
			return d.name as name, d.created_by as maker, p.id as pid, p.desc_project_name as pname, p.json_description as des, p.projectname as old limit 1");
		if (!$rows || !self::isId($rows[0]->get('pid'))) return null;
		$out = array('kind' => 'dataset', 'id' => (string)$id, 'name' => (string)$rows[0]->get('name'), 'project_id' => (string)$rows[0]->get('pid'),
			'project_name' => self::projectName($rows[0]->get('des'), $rows[0]->get('pname'), $rows[0]->get('old')), 'datasets' => array((string)$id), 'refusal' => null);
		$maker = $rows[0]->get('maker');
		if ($maker !== null && $maker !== '' && (int)$maker !== $userpkey && $this->hasCollaborators($userpkey, $out['project_id'])) {
			$out['refusal'] = "This dataset was made by a collaborator in a shared project. Only the person who made a dataset can rename it.";
		}
		return $out;
	}

	/** A project's name as the app sees it: project_name in its description, else the name kept beside it. */
	private static function projectName($description, $flat, $old)
	{
		$d = is_string($description) && $description !== '' ? json_decode($description) : null;
		if (is_object($d) && isset($d->project_name) && is_scalar($d->project_name) && (string)$d->project_name !== '') return (string)$d->project_name;
		if ($flat !== null && (string)$flat !== '') return (string)$flat;
		return (string)$old;
	}

	// ---- renaming ------------------------------------------------------------

	private static function literal($v)
	{
		return "'" . strtr((string)$v, array("\\" => "\\\\", "'" => "\\'", "\n" => " ", "\r" => " ", "\t" => " ")) . "'";
	}

	/** A Cypher string that keeps every character (for stored JSON text). */
	private static function literalExact($v)
	{
		return "'" . strtr((string)$v, array("\\" => "\\\\", "'" => "\\'", "\n" => "\\n", "\r" => "\\r", "\t" => "\\t")) . "'";
	}

	/**
	 * Give a project or a dataset a new name, everywhere the name is kept.
	 *
	 * @return array ['old', 'new', 'changed' => bool, 'job' => field_rename pkey or 0] or ['error' => words for the user]
	 */
	public function rename($userpkey, $kind, $id, $newName, $background = true)
	{
		$userpkey = (int)$userpkey;
		$item = $this->item($userpkey, $kind, $id);
		if (!$item) return array('error' => $kind === 'dataset' ? "That dataset was not found in your account." : "That project was not found in your account.");
		if ($item['refusal'] !== null) return array('error' => $item['refusal']);
		$name = self::cleanName($newName);
		if ($name === '') return array('error' => "Please type a name.");
		if ($name === $item['name']) return array('old' => $item['name'], 'new' => $name, 'changed' => false, 'job' => 0);

		// 1. Neo4j: the name, and the record's last-changed time (milliseconds, as the app writes it).
		$now = (int)round(microtime(true) * 1000);
		$lit = self::literal($name);
		if ($kind === 'project') {
			// The description is kept as JSON text; only project_name in it changes. One that cannot be read is refused, not overwritten.
			$des = $item['description'];
			if ($des === null || $des === '') $d = new stdClass();
			else { $d = json_decode((string)$des); if (!is_object($d)) return array('error' => "This project's description could not be read, so it was not renamed. Please tell the StraboSpot team."); }
			$d->project_name = $name;
			$set = "p.json_description = " . self::literalExact(json_encode($d)) . ", p.desc_project_name = $lit, p.modified_timestamp = $now";
			if ($item['has_old_name']) $set .= ", p.projectname = $lit";
			$n = (int)$this->neodb->get_var("match (p:Project) where p.id = $id and p.userpkey = $userpkey set $set return count(p)");
		} else {
			$n = (int)$this->neodb->get_var("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where d.id = $id and d.userpkey = $userpkey and p.userpkey = $userpkey
				with distinct d set d.name = $lit, d.modified_timestamp = $now return count(d)");
		}
		if ($n < 1) return array('error' => "The name could not be changed. Please try again.");

		// 2. At once: the mirror's own row, and the project name on the search index's rows.
		$strabo = $this->strabo($userpkey);
		if ($kind === 'project') {
			$strabo->buildPgProject($id);
			field_search_sync_project_meta($this->db, $id, $userpkey);
		} else {
			$this->db->prepare_query("update dataset set dataset_name = $1 where strabo_dataset_id = $2 and user_pkey = $3", array($name, (string)$id, $userpkey));
		}

		// 3. The note of it, and the job: the search text of every spot of the dataset(s).
		$job = 0;
		if (self::tableReady($this->db)) {
			$this->db->prepare_query("insert into field_rename (user_pkey, kind, item_id, project_id, old_name, new_name, total_count) values ($1, $2, $3, $4, $5, $6, $7)",
				array($userpkey, $kind, (string)$id, $item['project_id'], $item['name'], $name, count($item['datasets'])));
			$job = (int)$this->db->get_var_prepared("select max(pkey) from field_rename where user_pkey = $1 and kind = $2 and item_id = $3", array($userpkey, $kind, (string)$id));
		}
		if ($job > 0 && $background) {
			exec('nohup ' . escapeshellarg(PHP_BINDIR . '/php') . ' ' . escapeshellarg(__DIR__ . '/run_rename.php') . ' ' . $job . ' > /dev/null 2>&1 &');
		} elseif ($job > 0) {
			$this->refresh($job);
		}
		return array('old' => $item['name'], 'new' => $name, 'changed' => true, 'job' => $job);
	}

	/**
	 * The worker's part: write the search text of every spot again (PG mirror
	 * keywords, search index), one dataset at a time. Safe to run twice.
	 */
	public function refresh($pkey)
	{
		$pkey = (int)$pkey;
		$claimed = $this->db->get_var_prepared("update field_rename set status = 'running', started_at = now() where pkey = $1 and kind in ('project', 'dataset') and status in ('queued', 'failed') returning pkey", array($pkey));
		$row = $this->db->get_row_prepared("select * from field_rename where pkey = $1 and kind in ('project', 'dataset')", array($pkey));
		if (!$row || (string)$row->status !== 'running') return false;
		$userpkey = (int)$row->user_pkey;
		try {
			$item = $this->item($userpkey, (string)$row->kind, (string)$row->item_id);
			$datasets = $item ? $item['datasets'] : array();
			$strabo = $this->strabo($userpkey);
			$done = 0;
			foreach ($datasets as $did) {
				$has = (int)$this->neodb->get_var("match (d:Dataset)-[:HAS_SPOT]->(s:Spot) where d.id = $did and d.userpkey = $userpkey return count(s)");
				if ($has > 0) {
					$strabo->buildPgDataset($did);
					field_search_sync_dataset($this->db, $this->neodb, $did, $userpkey);
				}
				$done++;
				$this->db->prepare_query("update field_rename set done_count = $2 where pkey = $1", array($pkey, $done));
			}
			// A dataset's index rows name that dataset alone. The few spots that sit in two datasets get both.
			if ($datasets && class_exists('StraboSearchSync', false)) {
				$list = implode(',', $datasets);
				$rows = $this->neodb->get_results("match (d:Dataset)-[:HAS_SPOT]->(s:Spot)<-[:HAS_SPOT]-(o:Dataset) where d.id in [$list] and d.userpkey = $userpkey
					and o.userpkey = $userpkey and id(o) <> id(d) and s.userpkey = $userpkey return distinct s.id as id");
				foreach ($rows ?: array() as $r) if (self::isId($r->get('id'))) StraboSearchSync::touchSpot($this->db, $this->neodb, (string)$r->get('id'), $userpkey);
			}
			$this->db->prepare_query("update field_rename set status = 'done', finished_at = now(), total_count = $2, message = null where pkey = $1", array($pkey, count($datasets)));
			return true;
		} catch (\Throwable $e) {
			error_log("FieldRename $pkey (user $userpkey, " . $row->kind . " " . $row->item_id . "): " . $e->getMessage() . " at " . basename($e->getFile()) . ":" . $e->getLine());
			try { $this->neodb->reconnect(); } catch (\Throwable $e2) {}
			$this->db->prepare_query("update field_rename set status = 'failed', finished_at = now(), message = $2 where pkey = $1", array($pkey, substr($e->getMessage(), 0, 500)));
			return false;
		}
	}
}
