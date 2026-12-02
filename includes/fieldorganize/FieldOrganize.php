<?php
/**
 * File: includes/fieldorganize/FieldOrganize.php
 * Description: StraboField data management tools, phase 2: reorganize the
 *              datasets of one project (My Field Data, "Organize Datasets").
 *
 *              One operation sits under everything here: move chosen spots
 *              from the dataset they are in to another dataset of the same
 *              project.
 *                move()   moves the spots that were chosen, into a dataset
 *                         that exists or a new one (a split).
 *                merge()  moves every spot of the chosen datasets into one
 *                         of them and removes the datasets it emptied.
 *                putBack() takes a change back, from the record the change
 *                         wrote (Undo, and the cleanup of a change that
 *                         failed half way).
 *
 *              Inside one project a move changes only which dataset holds a
 *              spot. The spot itself, its id, photos, samples and tags are
 *              not touched, and neither is any "last changed" time: a spot a
 *              device changed offline must still win over the server's copy
 *              when that device uploads.
 *
 *              What follows a spot's dataset is brought up to date: the
 *              sample's entry in StraboSamples (it names the dataset), each
 *              dataset's map centre and the PG mirror. The search index holds
 *              the project of a spot, not its dataset, so it needs nothing.
 *
 *              Only the project's owner, and only a project without active
 *              collaborators: in a shared project nobody changes another
 *              person's spots, the owner included.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class FieldOrganize
{
	/** Spots moved by one query. */
	const BATCH = 200;
	/** Longest name of a new dataset. */
	const NAME_MAX = 100;

	protected $db;
	protected $neodb;
	private $webroot;
	/** Spots moved by one query (the suite makes it small). */
	protected $batch = self::BATCH;

	public function __construct($db, $neodb)
	{
		$this->db = $db;
		$this->neodb = $neodb;
		$this->webroot = dirname(__DIR__, 2);
		if (!class_exists('StraboSpot', false)) require_once $this->webroot . '/db/strabospotclass.php';
		if (!class_exists('UUID', false)) require_once $this->webroot . '/includes/UUID.php';
		if (!class_exists('geoPHP', false)) require_once $this->webroot . '/includes/geophp/geoPHP.inc';
		if (!class_exists('FieldCopy', false)) require_once $this->webroot . '/includes/fieldcopy/FieldCopy.php';
		if (!function_exists('field_search_sync_dataset')) require_once $this->webroot . '/db/lib/search_sync.php';
	}

	private function strabo($userpkey)
	{
		$s = new StraboSpot($this->neodb, (int)$userpkey, $this->db);
		$s->setuuid(new UUID());
		return $s;
	}

	private static function isId($id)
	{
		return is_scalar($id) && preg_match('/^\d{1,18}$/', (string)$id) === 1;
	}

	/** A list of ids as text for a query: numbers only, each once. */
	private static function idList(array $ids)
	{
		$out = array();
		foreach ($ids as $id) if (self::isId($id)) $out[(string)$id] = true;
		return array_map('strval', array_keys($out));   // (PHP turns a key that is a number into an int)
	}

	// ---------------------------------------------------------------------
	// what is there

	/**
	 * Why this project cannot be reorganized by this account, in words for
	 * the user; null when it can.
	 */
	public function refusal($userpkey, $projectId)
	{
		$userpkey = (int)$userpkey;
		$notFound = "That project was not found in your account. Only a project's owner can reorganize it.";
		if (!self::isId($projectId)) return $notFound;
		if ((int)$this->neodb->get_var("match (p:Project) where p.id = $projectId and p.userpkey = $userpkey return count(p)") < 1) return $notFound;
		$shared = "This project is shared with collaborators. Reorganizing is not available for shared projects yet: the spots in it belong to the people who made them.";
		$collab = (int)$this->db->get_var_prepared(
			"select count(*) from collaborators where strabo_project_id = $1 and project_owner_user_pkey = $2 and accepted = true and disabled = false",
			array((string)$projectId, $userpkey));
		if ($collab > 0) return $shared;
		$foreign = (int)$this->neodb->get_var("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where p.id = $projectId and p.userpkey = $userpkey and d.userpkey <> $userpkey return count(d)");
		if ($foreign > 0) return $shared;
		return null;
	}

	/** The project's name and when the app last uploaded it (Unix time, 0 when unknown). */
	public function project($userpkey, $projectId)
	{
		$userpkey = (int)$userpkey;
		if (!self::isId($projectId)) return null;
		$rows = $this->neodb->get_results("match (p:Project) where p.id = $projectId and p.userpkey = $userpkey return p.desc_project_name as name, p.uploaddate as up limit 1");
		if (!$rows) return null;
		$up = $rows[0]->get('up');
		return array('id' => (string)$projectId, 'name' => (string)$rows[0]->get('name'), 'uploaded' => is_numeric($up) ? (int)$up : 0);
	}

	/**
	 * The project's datasets by name: [['id', 'name', 'spots']]. A dataset
	 * without a usable id is left out.
	 */
	public function datasets($userpkey, $projectId)
	{
		$userpkey = (int)$userpkey;
		$out = array();
		if (!self::isId($projectId)) return $out;
		$rows = $this->neodb->get_results("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where p.id = $projectId and p.userpkey = $userpkey and d.userpkey = $userpkey
			with distinct d optional match (d)-[:HAS_SPOT]->(s:Spot) return d.id as id, d.name as name, count(distinct s) as n");
		foreach ($rows ?: array() as $r) {
			if (!self::isId($r->get('id'))) continue;
			$name = (string)$r->get('name');
			$out[] = array('id' => (string)$r->get('id'), 'name' => $name === '' ? '(unnamed dataset)' : $name, 'spots' => (int)$r->get('n'));
		}
		usort($out, function ($a, $b) { return strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']); });
		return $out;
	}

	/**
	 * Every spot of the project, with what the page lists and what ties spots
	 * together: [spot id => ['id', 'dataset', 'name', 'date', 'type',
	 * 'photos', 'samples', 'basemap', 'section', 'holds' (photo ids),
	 * 'holds_section', 'section_photos', 'is_sample', 'sample_ids']].
	 * A spot that sits in two datasets is listed under the first one found.
	 */
	public function spots($userpkey, $projectId)
	{
		$userpkey = (int)$userpkey;
		$out = array();
		if (!self::isId($projectId)) return $out;
		$rows = $this->neodb->get_results("match (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)
			where p.id = $projectId and p.userpkey = $userpkey and d.userpkey = $userpkey and s.userpkey = $userpkey
			optional match (s)-[:HAS_IMAGE]->(i:Image)
			return d.id as did, s.id as id, s.name as name, s.date as date, s.geometrytype as type, s.image_basemap as basemap,
				s.strat_section_id as section, s.isSample as issample, s.json_samples as samples, s.sed as sed, collect(distinct i.id) as images");
		foreach ($rows ?: array() as $r) {
			$id = $r->get('id');
			if (!self::isId($id) || !self::isId($r->get('did'))) continue;
			$id = (string)$id;
			if (isset($out[$id])) continue;
			$row = array('id' => $id, 'dataset' => (string)$r->get('did'), 'name' => (string)$r->get('name'),
				'date' => substr((string)$r->get('date'), 0, 10), 'type' => (string)$r->get('type'),
				'photos' => 0, 'samples' => 0, 'basemap' => '', 'section' => '', 'holds' => array(), 'holds_section' => '',
				'section_photos' => array(), 'is_sample' => false, 'sample_ids' => array());
			foreach ((array)$r->get('images') as $img) if (is_scalar($img) && (string)$img !== '') $row['holds'][] = (string)$img;
			$row['photos'] = count($row['holds']);
			if (is_scalar($r->get('basemap'))) $row['basemap'] = (string)$r->get('basemap');
			if (is_scalar($r->get('section'))) $row['section'] = (string)$r->get('section');
			$is = $r->get('issample');
			$row['is_sample'] = ($is === 1 || $is === true || $is === '1' || $is === 'true');
			$samples = is_string($r->get('samples')) ? json_decode($r->get('samples')) : null;
			if (is_array($samples)) {
				$row['samples'] = count($samples);
				foreach ($samples as $s) if (is_object($s) && isset($s->id) && is_scalar($s->id)) $row['sample_ids'][] = (string)$s->id;
			}
			$sed = is_string($r->get('sed')) ? json_decode($r->get('sed')) : null;
			if (is_object($sed) && isset($sed->strat_section) && is_object($sed->strat_section)) {
				$ss = $sed->strat_section;
				if (isset($ss->strat_section_id) && is_scalar($ss->strat_section_id)) $row['holds_section'] = (string)$ss->strat_section_id;
				if (isset($ss->images) && is_array($ss->images)) {
					foreach ($ss->images as $i) if (is_object($i) && isset($i->id) && is_scalar($i->id)) $row['section_photos'][] = (string)$i->id;
				}
			}
			$out[$id] = $row;
		}
		return $out;
	}

	/**
	 * What the filters of the Move spots list ask of each spot (phase 3): the
	 * kinds of data it holds and the tags it carries. Read only; nothing here
	 * decides what a move does.
	 *
	 * Kinds: orientation measurements by type and feature type (a measurement
	 * kept under another one counts for its spot as well), a trace and its
	 * type, and whether the spot holds other features, 3D structures, fabrics,
	 * petrology, sedimentology, tephra or notes. Only kinds some spot of the
	 * project holds are listed. Names are shown as the app's forms label them
	 * (FieldVocab).
	 *
	 * Tags: the project's tags (rock units apart), by the spots they list and
	 * the spots holding a feature they list; and the rock unit older data
	 * keeps on the spot itself.
	 *
	 * @return array ['kinds' => [[key, group, label]], 'tags' => [[key, group, label]],
	 *                'spots' => [spot id => ['kinds' => [index into kinds], 'tags' => [index into tags]]]]
	 *               A spot with neither is left out of 'spots'.
	 */
	public function filterFacts($userpkey, $projectId)
	{
		$userpkey = (int)$userpkey;
		$out = array('kinds' => array(), 'tags' => array(), 'spots' => array());
		if (!self::isId($projectId)) return $out;
		if (!class_exists('FieldVocab', false)) require_once $this->webroot . '/includes/fieldvocab/FieldVocab.php';

		$kinds = array();   // key => [group order, group, label]
		$tags = array();    // key => [group order, group, label]
		$spotKinds = array(); $spotTags = array();
		$groups = array('planar_orientation' => array('planar', 0, 'Planar orientation'), 'linear_orientation' => array('linear', 1, 'Linear orientation'),
			'tabular_orientation' => array('tabular', 2, 'Tabular zone orientation'));
		$text = function ($v) { return is_scalar($v) && !is_bool($v) ? trim((string)$v) : ''; };
		$has = function ($v) { return $v === true || $v === 1 || $v === 'true'; };
		$json = function ($v) { return is_string($v) && $v !== '' ? json_decode($v) : null; };

		$measurement = function ($m, $id) use (&$kinds, &$spotKinds, $groups, $text) {
			if (!is_object($m)) return;
			$type = $text($m->type ?? '');
			if (!isset($groups[$type])) return;
			list($base, $order, $group) = $groups[$type];
			$kinds[$base] = array($order, $group, 'Any ' . strtolower($group));
			$spotKinds[$id][$base] = true;
			$ft = $text($m->feature_type ?? '');
			if ($ft === '') return;
			$key = $base . ':' . $ft;
			if (!isset($kinds[$key])) $kinds[$key] = array($order, $group, (string)FieldVocab::label(FieldVocab::formsFor('orientation', $m), 'feature_type', $ft, 'app'));
			$spotKinds[$id][$key] = true;
		};

		$rows = $this->neodb->get_results("match (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)
			where p.id = $projectId and p.userpkey = $userpkey and d.userpkey = $userpkey and s.userpkey = $userpkey
			return s.id as id, s.json_orientation_data as o1, s.orientation_data as o2, s.orientation as o3,
				s.json_trace as t1, s.trace as t2, s.json_rock_unit as ru,
				exists(s.json_other_features) or exists(s.other_features) as other,
				exists(s.`json__3d_structures`) or exists(s.`_3d_structures`) as threed,
				exists(s.json_fabrics) or exists(s.fabrics) as fabrics,
				exists(s.json_pet) or exists(s.pet) as pet,
				exists(s.json_sed) or exists(s.sed) as sed,
				exists(s.json_tephra) or exists(s.tephra) as tephra,
				exists(s.notes) and s.notes <> '' as notes");
		$plain = array('other' => 'Other features', 'threed' => '3D structures', 'fabrics' => 'Fabrics', 'pet' => 'Petrology (Ig/Met)',
			'sed' => 'Sedimentology', 'tephra' => 'Tephra', 'notes' => 'Notes');
		$known = array();
		foreach ($rows ?: array() as $r) {
			$id = $r->get('id');
			if (!self::isId($id)) continue;
			$id = (string)$id;
			// A spot in two datasets comes twice. (No "distinct" in the query: over these columns
			// Neo4j 3.0 took 215 s for 58,000 spots, against 0.6 s without it.)
			if (isset($known[$id])) continue;
			$known[$id] = true;
			foreach (array('o1', 'o2', 'o3') as $col) {
				$o = $json($r->get($col));
				if (is_object($o)) $o = array($o);
				if (!is_array($o)) continue;
				foreach ($o as $m) {
					$measurement($m, $id);
					if (is_object($m) && isset($m->associated_orientation) && is_array($m->associated_orientation)) {
						foreach ($m->associated_orientation as $a) $measurement($a, $id);
					}
				}
			}
			foreach (array('t1', 't2') as $col) {
				$t = $json($r->get($col));
				if (!is_object($t) || empty($t->trace_feature)) continue;
				$kinds['trace'] = array(3, 'Trace', 'Any trace');
				$spotKinds[$id]['trace'] = true;
				$tt = $text($t->trace_type ?? '');
				if ($tt === '') continue;
				$key = 'trace:' . $tt;
				if (!isset($kinds[$key])) $kinds[$key] = array(3, 'Trace', (string)FieldVocab::label(FieldVocab::formsFor('trace'), 'trace_type', $tt, 'app'));
				$spotKinds[$id][$key] = true;
			}
			foreach ($plain as $col => $label) {
				if (!$has($r->get($col))) continue;
				$kinds[$col] = array(4, 'Other data', $label);
				$spotKinds[$id][$col] = true;
			}
			$ru = $json($r->get('ru'));
			if (is_object($ru)) {
				$name = $text($ru->unit_label_abbreviation ?? '');
				if ($name === '') $name = $text($ru->map_unit_name ?? '');
				if ($name !== '') {
					$key = 'spotunit:' . $name;
					$tags[$key] = array(2, 'Rock units kept on the spot (older data)', $name);
					$spotTags[$id][$key] = true;
				}
			}
		}

		$tagRows = $this->neodb->get_results("match (p:Project) where p.id = $projectId and p.userpkey = $userpkey return p.json_tags as tags limit 1");
		$list = $tagRows ? $json($tagRows[0]->get('tags')) : null;
		foreach (is_array($list) ? $list : array() as $t) {
			if (!is_object($t) || !isset($t->id) || !is_scalar($t->id)) continue;
			$ids = array();
			if (isset($t->spots) && is_array($t->spots)) foreach ($t->spots as $sid) if (is_scalar($sid)) $ids[(string)$sid] = true;
			if (isset($t->features) && is_object($t->features)) foreach ($t->features as $sid => $unused) $ids[(string)$sid] = true;
			$mine = array_intersect_key($ids, $known);
			if (!$mine) continue;
			$unit = $text($t->type ?? '') === 'geologic_unit';
			$name = $text($t->name ?? '');
			$key = 'tag:' . (string)$t->id;
			$tags[$key] = array($unit ? 0 : 1, $unit ? 'Rock units' : 'Tags', $name === '' ? '(unnamed tag)' : $name);
			foreach ($mine as $sid => $unused) $spotTags[$sid][$key] = true;
		}

		// "Any ..." first in its group, then by label; a list's place is what a spot's entry holds.
		$order = function (array $all) {
			$keys = array_keys($all);
			usort($keys, function ($a, $b) use ($all) {
				$x = $all[$a]; $y = $all[$b];
				if ($x[0] !== $y[0]) return $x[0] - $y[0];
				$ax = strpos((string)$a, ':') === false && $x[0] < 4 ? 0 : 1; $ay = strpos((string)$b, ':') === false && $y[0] < 4 ? 0 : 1;
				if ($ax !== $ay) return $ax - $ay;
				return strnatcasecmp($x[2], $y[2]) ?: strcmp((string)$a, (string)$b);
			});
			return $keys;
		};
		$kindAt = array(); $tagAt = array();
		foreach ($order($kinds) as $i => $k) { $kindAt[$k] = $i; $out['kinds'][] = array((string)$k, $kinds[$k][1], $kinds[$k][2]); }
		foreach ($order($tags) as $i => $k) { $tagAt[$k] = $i; $out['tags'][] = array((string)$k, $tags[$k][1], $tags[$k][2]); }
		foreach ($known as $id => $unused) {
			$k = array(); $t = array();
			foreach (isset($spotKinds[$id]) ? $spotKinds[$id] : array() as $key => $u) $k[] = $kindAt[$key];
			foreach (isset($spotTags[$id]) ? $spotTags[$id] : array() as $key => $u) $t[] = $tagAt[$key];
			if (!$k && !$t) continue;
			sort($k); sort($t);
			$out['spots'][(string)$id] = array('kinds' => $k, 'tags' => $t);
		}
		return $out;
	}

	/**
	 * Which spots are tied to which: a spot drawn on a photo and the spot
	 * that holds the photo, a spot of a strat section and the spot that holds
	 * the section (and the spot holding a photo laid over it), a sample spot
	 * and the spot whose sample list names it. Both directions.
	 *
	 * @param array $spots what spots() gave
	 * @return array [spot id => [tied spot id => true]]
	 */
	public function ties(array $spots)
	{
		$photoHolder = array(); $sectionHolder = array();
		foreach ($spots as $id => $s) {
			foreach ($s['holds'] as $img) $photoHolder[$img] = (string)$id;
			if ($s['holds_section'] !== '') $sectionHolder[$s['holds_section']] = (string)$id;
		}
		$ties = array();
		$tie = function ($a, $b) use (&$ties, $spots) {
			$a = (string)$a; $b = (string)$b;
			if ($a === $b || !isset($spots[$a]) || !isset($spots[$b])) return;
			$ties[$a][$b] = true; $ties[$b][$a] = true;
		};
		foreach ($spots as $id => $s) {
			if ($s['basemap'] !== '' && isset($photoHolder[$s['basemap']])) $tie($id, $photoHolder[$s['basemap']]);
			if ($s['section'] !== '' && isset($sectionHolder[$s['section']])) $tie($id, $sectionHolder[$s['section']]);
			foreach ($s['section_photos'] as $img) if (isset($photoHolder[$img])) $tie($id, $photoHolder[$img]);
			foreach ($s['sample_ids'] as $sid) if (isset($spots[$sid]) && $spots[$sid]['is_sample']) $tie($id, $sid);
		}
		return $ties;
	}

	/**
	 * The spots a move would leave behind although they belong with the
	 * chosen ones: spots tied to a chosen spot (see ties()) that sit in the
	 * same dataset now and are not chosen. Followed all the way (the spots
	 * drawn on a photo of a spot that comes along come along too).
	 *
	 * @param array $spots    what spots() gave
	 * @param array $chosen   spot ids
	 * @param mixed $targetId the dataset the chosen spots go to (null: a new one)
	 * @return array spot ids, in the order found
	 */
	public function companions(array $spots, array $chosen, $targetId = null)
	{
		$ties = $this->ties($spots);
		$in = array();
		foreach ($chosen as $id) if (isset($spots[(string)$id])) $in[(string)$id] = true;
		$along = array();
		$queue = array_keys($in);
		while ($queue) {
			$id = (string)array_shift($queue);
			if ($targetId !== null && $spots[$id]['dataset'] === (string)$targetId) continue;   // stays where it is
			foreach (array_keys($ties[$id] ?? array()) as $other) {
				$other = (string)$other;
				if (isset($in[$other])) continue;
				if ($spots[$other]['dataset'] !== $spots[$id]['dataset']) continue;   // apart already
				$in[$other] = true;
				$along[] = $other;
				$queue[] = $other;
			}
		}
		return $along;
	}

	// ---------------------------------------------------------------------
	// the changes

	/**
	 * Move spots into another dataset of the same project.
	 *
	 * @param array         $spotIds  the spots to move
	 * @param mixed         $targetId the dataset they go to; null to make a new one
	 * @param string|null   $newName  the new dataset's name (when $targetId is null)
	 * @param callable|null $tell     progress: ($stage, $done, $total)
	 * @param callable|null $onRecord called with the record so far BEFORE each step is done
	 * @return array ['record' => array, 'moved', 'skipped', 'target', 'target_name', 'created']
	 */
	public function move($userpkey, $projectId, array $spotIds, $targetId, $newName = null, $tell = null, $onRecord = null)
	{
		$userpkey = (int)$userpkey;
		$this->check($userpkey, $projectId);
		$spotIds = self::idList($spotIds);
		if (!$spotIds) throw new Exception("no spots were given");
		$record = $this->blankRecord('move');
		$names = array();
		foreach ($this->datasets($userpkey, $projectId) as $d) $names[$d['id']] = $d['name'];
		if ($targetId === null || $targetId === '') {
			$newName = self::cleanName($newName);
			if ($newName === '') throw new Exception("the new dataset has no name");
			foreach ($names as $n) if (strcasecmp($n, $newName) === 0) throw new Exception("a dataset of that name exists already");
			$targetId = $this->makeDataset($userpkey, $projectId, $newName, $record, $onRecord);
			$names[(string)$targetId] = $newName;
		} elseif (!isset($names[(string)$targetId])) {
			throw new Exception("the dataset to move into is not in this project");
		}
		$record['target'] = (string)$targetId;
		$moved = $this->moveInto($userpkey, $projectId, $spotIds, (string)$targetId, $record, $tell, $onRecord, 0, count($spotIds));
		$this->bringUpToDate($userpkey, $projectId, $record, $tell);
		return array('record' => $record, 'moved' => $moved, 'skipped' => count($spotIds) - $moved,
			'target' => (string)$targetId, 'target_name' => $names[(string)$targetId], 'created' => $record['created']);
	}

	/**
	 * Merge datasets of one project: every spot of the source datasets moves
	 * into the target, and each source it emptied is removed.
	 *
	 * @param array $sourceIds the datasets to empty (the target is ignored if listed)
	 * @return array ['record' => array, 'moved', 'removed' (names), 'target', 'target_name']
	 */
	public function merge($userpkey, $projectId, array $sourceIds, $targetId, $tell = null, $onRecord = null)
	{
		$userpkey = (int)$userpkey;
		$this->check($userpkey, $projectId);
		$names = array(); $counts = array();
		foreach ($this->datasets($userpkey, $projectId) as $d) { $names[$d['id']] = $d['name']; $counts[$d['id']] = $d['spots']; }
		if (!self::isId($targetId) || !isset($names[(string)$targetId])) throw new Exception("the dataset to merge into is not in this project");
		$targetId = (string)$targetId;
		$sources = array();
		foreach (self::idList($sourceIds) as $id) {
			if ($id === $targetId) continue;
			if (!isset($names[$id])) throw new Exception("a dataset to merge is not in this project");
			$elsewhere = (int)$this->neodb->get_var("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where d.id = $id and d.userpkey = $userpkey and not (p.id = $projectId and p.userpkey = $userpkey) return count(p)");
			if ($elsewhere > 0) throw new Exception("a dataset to merge is also part of another project");
			$sources[] = $id;
		}
		if (!$sources) throw new Exception("no datasets to merge were given");
		$record = $this->blankRecord('merge');
		$record['target'] = $targetId;
		$total = 0;
		foreach ($sources as $id) $total += $counts[$id];
		$moved = 0; $removed = array();
		foreach ($sources as $id) {
			$ids = array();
			foreach ($this->neodb->get_results("match (d:Dataset)-[:HAS_SPOT]->(s:Spot) where d.id = $id and d.userpkey = $userpkey and s.userpkey = $userpkey return distinct s.id as id") ?: array() as $r) {
				if (self::isId($r->get('id'))) $ids[] = (string)$r->get('id');
			}
			if ($ids) $moved += $this->moveInto($userpkey, $projectId, $ids, $targetId, $record, $tell, $onRecord, $moved, $total);
		}
		foreach ($sources as $id) {
			if ($this->removeEmptyDataset($userpkey, $projectId, $id, $record, $onRecord)) $removed[] = $names[$id];
		}
		$this->bringUpToDate($userpkey, $projectId, $record, $tell);
		return array('record' => $record, 'moved' => $moved, 'removed' => $removed, 'target' => $targetId, 'target_name' => $names[$targetId]);
	}

	/**
	 * Take a change back, from its record: the datasets it removed are made
	 * again as they were, every spot that is still where the change put it
	 * goes back to the dataset it came from, and a dataset the change made is
	 * removed if nothing is left in it. Safe to run on the record of a change
	 * that stopped half way, and safe to run twice.
	 *
	 * @return array ['back' => spots put back, 'elsewhere' => spots no longer where the change put them,
	 *                'remade' => datasets made again, 'gone' => true when the made dataset was removed]
	 */
	public function putBack($userpkey, $projectId, array $record, $tell = null)
	{
		$userpkey = (int)$userpkey;
		if (!self::isId($projectId) || !self::isId($record['target'] ?? null)) return array('back' => 0, 'elsewhere' => 0, 'remade' => 0, 'gone' => false);
		$target = (string)$record['target'];
		$strabo = $this->strabo($userpkey);
		$out = array('back' => 0, 'elsewhere' => 0, 'remade' => 0, 'gone' => false);
		$touched = array($target => true);

		foreach ((array)($record['removed'] ?? array()) as $props) {
			$props = (array)$props;
			if (!self::isId($props['id'] ?? null)) continue;
			$id = (string)$props['id'];
			if ((int)$this->neodb->get_var("match (d:Dataset) where d.id = $id and d.userpkey = $userpkey return count(d)") > 0) continue;
			$props['userpkey'] = $userpkey;
			$this->neodb->query("match (p:Project) where p.id = $projectId and p.userpkey = $userpkey with p limit 1
				create (d:Dataset:Strabo " . self::literalMap($props) . ") create (p)-[:HAS_DATASET]->(d) return count(d)");
			$out['remade']++;
			$touched[$id] = true;
		}

		// First every spot that is still in the target gets its place back in each dataset it came from
		// (a spot can have sat in two). Then it leaves the target, unless it sat there as well before.
		$kept = array();
		foreach ((array)($record['kept'] ?? array()) as $id) $kept[(string)$id] = true;
		$all = array(); $returned = array();
		$total = 0;
		foreach ((array)($record['moves'] ?? array()) as $ids) $total += count((array)$ids);
		$done = 0;
		foreach ((array)($record['moves'] ?? array()) as $from => $ids) {
			$from = (string)$from;
			if (!self::isId($from) || $from === $target) continue;
			$touched[$from] = true;
			foreach (array_chunk(self::idList((array)$ids), $this->batch) as $chunk) {
				foreach ($chunk as $id) $all[$id] = true;
				$rows = $this->neodb->get_results("match (f:Dataset) where f.id = $from and f.userpkey = $userpkey with f limit 1
					match (t:Dataset)-[:HAS_SPOT]->(s:Spot) where t.id = $target and t.userpkey = $userpkey and s.userpkey = $userpkey and s.id in [" . implode(',', $chunk) . "]
					with distinct f, s merge (f)-[:HAS_SPOT]->(s) return s.id as id");
				foreach ($rows ?: array() as $r) $returned[(string)$r->get('id')] = true;
				$done += count($chunk);
				if ($tell) $tell('move', $done, $total);
			}
		}
		$leave = array();
		foreach (array_keys($returned) as $id) if (!isset($kept[$id])) $leave[] = $id;
		foreach (array_chunk($leave, $this->batch) as $chunk) {
			// only a spot that has a place in another dataset leaves the target: no spot is ever left without one
			$this->neodb->query("match (t:Dataset)-[r:HAS_SPOT]->(s:Spot) where t.id = $target and t.userpkey = $userpkey and s.userpkey = $userpkey and s.id in [" . implode(',', $chunk) . "]
				match (o:Dataset)-[:HAS_SPOT]->(s) where id(o) <> id(t) with distinct r delete r");
		}
		$out['back'] = count($returned);
		$out['elsewhere'] = max(0, count($all) - count($returned));

		if (!empty($record['created'])) {
			$left = (int)$this->neodb->get_var("match (d:Dataset)-[:HAS_SPOT]->(s:Spot) where d.id = $target and d.userpkey = $userpkey return count(s)");
			if ($left === 0) {
				$this->neodb->query("match (d:Dataset) where d.id = $target and d.userpkey = $userpkey optional match (d)-[r]-() delete r, d");
				$strabo->deletePGDataset($target);
				unset($touched[$target]);
				$out['gone'] = true;
			}
		}

		$now = array();   // the spots are in the datasets they came from again
		foreach ((array)($record['moves'] ?? array()) as $from => $ids) $now[(string)$from] = (array)$ids;
		$this->resyncSamples($strabo, $userpkey, $projectId, $now);
		$this->refreshDatasets($strabo, $userpkey, $projectId, array_keys($touched), $tell);
		return $out;
	}

	// ---------------------------------------------------------------------
	// the parts

	private function check($userpkey, $projectId)
	{
		$why = $this->refusal($userpkey, $projectId);
		if ($why !== null) throw new Exception($why);
	}

	private function blankRecord($kind)
	{
		// moves: [dataset a spot came from => [spot ids]]; kept: spots that sat in the target as well;
		// removed: stored values of the datasets a merge removed; created: the target was made by this change.
		return array('kind' => $kind, 'target' => null, 'created' => false, 'moves' => array(), 'kept' => array(), 'removed' => array());
	}

	public static function cleanName($name)
	{
		$name = trim(preg_replace('/\s+/u', ' ', (string)$name));
		return mb_substr($name, 0, self::NAME_MAX);
	}

	/** Make an empty dataset in the project, with an id nothing uses. Returns its id. */
	private function makeDataset($userpkey, $projectId, $name, array &$record, $onRecord)
	{
		$fc = new FieldCopy($this->db, $this->neodb);
		$map = $fc->mapFor($userpkey, array('1'));
		$id = (string)$map['1'];
		$record['target'] = $id;
		$record['created'] = true;
		if ($onRecord) $onRecord($record);
		$strabo = $this->strabo($userpkey);
		$now = microtime(true);
		$strabo->insertDataset(json_encode(array('id' => (int)$id, 'name' => $name,
			'date' => gmdate('Y-m-d\TH:i:s', (int)$now) . '.' . sprintf('%03d', (int)(($now - floor($now)) * 1000)) . 'Z',
			'modified_timestamp' => (int)round($now * 1000))), null, $userpkey);
		$strabo->addDatasetToProject($projectId, $id, "HAS_DATASET");
		if ((int)$this->neodb->get_var("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where p.id = $projectId and p.userpkey = $userpkey and d.id = $id and d.userpkey = $userpkey return count(d)") < 1) {
			throw new Exception("the new dataset could not be made");
		}
		return $id;
	}

	/**
	 * Move spots of the project into the target dataset, a batch at a time.
	 * Each batch is written into the record before it is moved. A spot that
	 * is not in the project, or sits in the target only, is passed over.
	 *
	 * @return int spots moved
	 */
	private function moveInto($userpkey, $projectId, array $spotIds, $target, array &$record, $tell, $onRecord, $doneBefore, $total)
	{
		$moved = 0; $seen = 0;
		foreach (array_chunk($spotIds, $this->batch) as $chunk) {
			$in = implode(',', $chunk);
			$where = array();
			foreach ($this->neodb->get_results("match (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)
				where p.id = $projectId and p.userpkey = $userpkey and d.userpkey = $userpkey and s.userpkey = $userpkey and s.id in [$in]
				return distinct s.id as sid, d.id as did") ?: array() as $r) {
				if (!self::isId($r->get('sid')) || !self::isId($r->get('did'))) continue;
				$where[(string)$r->get('sid')][(string)$r->get('did')] = true;
			}
			$moving = array(); $already = 0;   // $already: spots that sit in the target as well, and only leave the other dataset
			foreach ($where as $sid => $dids) {
				$from = array_diff(array_keys($dids), array($target));
				if (!$from) continue;   // in the target only
				foreach ($from as $did) $record['moves'][(string)$did][] = (string)$sid;
				if (isset($dids[$target])) { $record['kept'][] = (string)$sid; $already++; }
				$moving[] = (string)$sid;
			}
			if ($moving) {
				if ($onRecord) $onRecord($record);
				$n = (int)$this->neodb->get_var("match (t:Dataset) where t.id = $target and t.userpkey = $userpkey with t limit 1
					match (p:Project)-[:HAS_DATASET]->(d:Dataset)-[r:HAS_SPOT]->(s:Spot)
					where p.id = $projectId and p.userpkey = $userpkey and d.userpkey = $userpkey and d.id <> $target and s.userpkey = $userpkey and s.id in [" . implode(',', $moving) . "]
					delete r with distinct t, s merge (t)-[:HAS_SPOT]->(s) return count(s)");
				if ($n !== count($moving)) throw new Exception("a batch of spots did not move as a whole ($n of " . count($moving) . ")");
				$moved += $n - $already;
			}
			$seen += count($chunk);
			if ($tell) $tell('move', $doneBefore + $seen, $total);
			$this->afterBatch($doneBefore + $seen);
		}
		return $moved;
	}

	/** Called after each batch of a move (the suite's hook for a change that fails half way). */
	protected function afterBatch($done)
	{
	}

	/** Remove a dataset of the project that holds no spot; its stored values go into the record first. */
	private function removeEmptyDataset($userpkey, $projectId, $id, array &$record, $onRecord)
	{
		// Anything at all still linked keeps the dataset: old data has datasets whose "spot" links
		// point at nodes that are not spots, and those are not moved.
		$left = (int)$this->neodb->get_var("match (d:Dataset)-[:HAS_SPOT]->(s) where d.id = $id and d.userpkey = $userpkey return count(s)");
		if ($left > 0) return false;
		$props = $this->neodb->getNode("match (d:Dataset) where d.id = $id and d.userpkey = $userpkey return d limit 1");
		if (!is_array($props)) return false;
		$record['removed'][] = $props;
		if ($onRecord) $onRecord($record);
		$this->neodb->query("match (d:Dataset) where d.id = $id and d.userpkey = $userpkey and not (d)-[:HAS_SPOT]->() optional match (d)-[r]-() delete r, d");
		$this->strabo($userpkey)->deletePGDataset($id);
		return true;
	}

	/** After a change: samples, map centres and the PG mirror of every dataset the record names. */
	private function bringUpToDate($userpkey, $projectId, array $record, $tell)
	{
		$strabo = $this->strabo($userpkey);
		$target = (string)$record['target'];
		$all = array();
		foreach ($record['moves'] as $ids) foreach ($ids as $id) $all[(string)$id] = true;
		$this->resyncSamples($strabo, $userpkey, $projectId, array($target => array_keys($all)));
		$removed = array();
		foreach ($record['removed'] as $props) $removed[(string)$props['id']] = true;
		$touched = array($target => true);
		foreach (array_keys($record['moves']) as $from) if (!isset($removed[(string)$from])) $touched[(string)$from] = true;
		$this->refreshDatasets($strabo, $userpkey, $projectId, array_keys($touched), $tell);
	}

	/**
	 * A sample's entry in StraboSamples names the dataset of its spot: bring
	 * it up to date for the spots that changed dataset.
	 *
	 * @param array $byDataset [dataset the spots are in now => [spot ids]]
	 */
	private function resyncSamples($strabo, $userpkey, $projectId, array $byDataset)
	{
		foreach ($byDataset as $datasetId => $ids) {
			if (!self::isId($datasetId)) continue;
			foreach (array_chunk(self::idList((array)$ids), $this->batch) as $chunk) {
				// only the spots that are in that dataset now and hold samples
				$rows = $this->neodb->get_results("match (d:Dataset)-[:HAS_SPOT]->(s:Spot) where d.id = $datasetId and d.userpkey = $userpkey and s.userpkey = $userpkey
					and s.id in [" . implode(',', $chunk) . "] and exists(s.json_samples) return distinct s.id as id");
				foreach ($rows ?: array() as $r) {
					if (self::isId($r->get('id'))) $strabo->resyncSpotSamples((string)$r->get('id'), (string)$projectId, (string)$datasetId);
				}
			}
		}
	}

	/** Map centre and PG mirror of datasets whose spots changed. */
	private function refreshDatasets($strabo, $userpkey, $projectId, array $datasetIds, $tell)
	{
		$n = 0; $total = count($datasetIds);
		foreach ($datasetIds as $id) {
			if ($tell) $tell('index', $n, $total);
			$n++;
			if (!self::isId($id)) continue;
			if ((int)$this->neodb->get_var("match (d:Dataset) where d.id = $id and d.userpkey = $userpkey return count(d)") < 1) continue;
			$strabo->setDatasetCenter($id);
			// The mirror lists a dataset through its spots: one that has none left is taken out of it
			// (its old rows would list spots that are in another dataset now).
			$held = (int)$this->neodb->get_var("match (d:Dataset)-[:HAS_SPOT]->(s:Spot) where d.id = $id and d.userpkey = $userpkey return count(s)");
			if ($held === 0) $strabo->deletePGDataset($id);
			else {
				$strabo->buildPgDataset($id);
				// The search index names the dataset a spot is in (item_hit.dataset_ids) and has the
				// dataset's name in the spot's search text: written again from this dataset, as after an upload.
				if (function_exists('field_search_sync_dataset')) field_search_sync_dataset($this->db, $this->neodb, $id, $userpkey);
			}
		}
		// A dataset's rows name that dataset alone. The few spots that sit in two datasets get both.
		$list = implode(',', array_filter(array_map('strval', $datasetIds), array('FieldOrganize', 'isId')));
		if ($list !== '' && class_exists('StraboSearchSync', false)) {
			$rows = $this->neodb->get_results("match (d:Dataset)-[:HAS_SPOT]->(s:Spot)<-[:HAS_SPOT]-(o:Dataset) where d.id in [$list] and d.userpkey = $userpkey
				and o.userpkey = $userpkey and id(o) <> id(d) and s.userpkey = $userpkey return distinct s.id as id");
			foreach ($rows ?: array() as $r) if (self::isId($r->get('id'))) StraboSearchSync::touchSpot($this->db, $this->neodb, (string)$r->get('id'), $userpkey);
		}
		// The project's own map centre is that of all its spots, which a move inside the project does not change.
		if ($tell) $tell('index', $total, $total);
	}

	// ---------------------------------------------------------------------
	// writing a node's stored values back as they were

	private static function literal($v)
	{
		if (is_bool($v)) return $v ? 'true' : 'false';
		if (is_int($v)) return (string)$v;
		if (is_float($v)) return is_finite($v) ? var_export($v, true) : 'null';
		if (is_array($v)) return '[' . implode(', ', array_map(array('FieldOrganize', 'literal'), array_values($v))) . ']';
		if ($v === null) return 'null';
		return "'" . strtr((string)$v, array("\\" => "\\\\", "'" => "\\'", "\n" => "\\n", "\r" => "\\r", "\t" => "\\t")) . "'";
	}

	/** {`key`: value, ...} for a CREATE; a value that is null has no place on a node and is left out. */
	private static function literalMap(array $props)
	{
		$parts = array();
		foreach ($props as $k => $v) {
			if ($v === null || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string)$k)) continue;
			$parts[] = '`' . $k . '`: ' . self::literal($v);
		}
		return '{' . implode(', ', $parts) . '}';
	}
}
