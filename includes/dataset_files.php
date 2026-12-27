<?php
/**
 * File: includes/dataset_files.php
 * Description: The strat sections and image basemaps of one or several
 *              datasets, for their download pages. open() takes the request's
 *              ?dataset_id= or ?dataset_ids= (and ?owner=, whose copy is
 *              meant), keeps the datasets this session may export and lets
 *              $strabo read as their owner. Because of that, every section or
 *              image named in a request must be checked with section() or
 *              hasBasemap(): the owner's other projects can be private.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 */

class DatasetFiles
{
	public $owner;
	public $ids = '';        // "1,2,3", integers only
	private $neodb;

	/** @return DatasetFiles|null  null = nothing here this session may read */
	public static function open($strabo, $neodb, array $get)
	{
		$asked = $get['dataset_ids'] ?? ($get['dataset_id'] ?? ($get['did'] ?? ''));
		$owner = $get['owner'] ?? 0;
		if (!is_string($asked)) return null;
		$access = $strabo->exportDatasetParams($asked, is_string($owner) ? (int)$owner : 0);
		if ($access['dsids'] === '0') return null;
		$f = new self();
		$f->neodb = $neodb;
		$f->owner = (int)$access['userpkey'];
		$f->ids = $access['dsids'];
		$strabo->setuserpkey($f->owner);
		return $f;
	}

	/** For the links of a page: which datasets, whose copy. */
	public function query() { return 'dataset_ids=' . $this->ids . '&owner=' . $this->owner; }

	/** @return array of {dataset_id, dataset, id, name} */
	public function sections($spotId = null)
	{
		$one = $spotId === null ? '' : 'AND s.id = ' . (int)$spotId;
		$out = array();
		foreach ($this->neodb->get_results("
			MATCH (d:Dataset {userpkey: $this->owner})-[:HAS_SPOT]->(s:Spot)
			WHERE d.id IN [$this->ids] AND s.sed CONTAINS '\"strat_section\"' $one
			RETURN d.id AS did, d.name AS dataset, s.id AS id, s.name AS name, s.sed AS sed") as $r) {
			$sed = json_decode((string)$r->value('sed'));
			if (empty($sed->strat_section)) continue;
			$out[] = array('dataset_id' => (string)$r->value('did'), 'dataset' => (string)$r->value('dataset'),
				'id' => (string)$r->value('id'), 'name' => (string)$r->value('name'));
		}
		return self::sorted($out);
	}

	/** The section on this spot, or null when these datasets do not hold it. */
	public function section($spotId)
	{
		$found = $this->sections($spotId);
		return $found ? $found[0] : null;
	}

	/** @return array of {dataset_id, dataset, id, name, filename}: images spots were drawn on */
	public function basemaps()
	{
		$out = array(); $images = array();
		foreach ($this->neodb->get_results("
			MATCH (d:Dataset {userpkey: $this->owner})-[:HAS_SPOT]->(s:Spot)
			WHERE d.id IN [$this->ids] AND exists(s.image_basemap)
			RETURN DISTINCT d.id AS did, d.name AS dataset, s.image_basemap AS id") as $r) {
			$id = (string)$r->value('id');
			if (!preg_match('/^[0-9]{1,18}$/', $id)) continue;
			$images[$id] = array('', '');
			$out[] = array('dataset_id' => (string)$r->value('did'), 'dataset' => (string)$r->value('dataset'), 'id' => $id);
		}
		if (!$out) return array();
		foreach ($this->neodb->get_results("MATCH (i:Image) WHERE i.id IN [" . implode(',', array_keys($images)) . "] AND i.userpkey = $this->owner
			RETURN i.id AS id, i.title AS title, i.filename AS filename") as $r) {
			$images[(string)$r->value('id')] = array((string)$r->value('title'), basename((string)$r->value('filename')));
		}
		foreach ($out as &$b) list($b['name'], $b['filename']) = $images[$b['id']];
		unset($b);
		// An image whose file never arrived cannot be drawn.
		return self::sorted(array_filter($out, function ($b) {
			return $b['filename'] !== '' && is_file(dirname(__DIR__) . '/dbimages/' . $b['filename']);
		}));
	}

	public function hasBasemap($imageId)
	{
		return in_array((string)$imageId, array_column($this->basemaps(), 'id'), true);
	}

	private static function sorted(array $rows)
	{
		usort($rows, function ($a, $b) {
			return strnatcasecmp($a['dataset'], $b['dataset']) ?: strcmp($a['dataset_id'], $b['dataset_id'])
				?: strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']);
		});
		return array_values($rows);
	}

	/** Heading rows of the lists: the dataset's name, once, and only when there are several. */
	public static function heading(array $rows, $i, $columns)
	{
		if (count(array_unique(array_column($rows, 'dataset_id'))) < 2) return '';
		if ($i > 0 && $rows[$i - 1]['dataset_id'] === $rows[$i]['dataset_id']) return '';
		return '<tr><td colspan="' . (int)$columns . '"><strong>' . htmlspecialchars($rows[$i]['dataset'] ?: 'Untitled dataset') . '</strong></td></tr>';
	}
}
