<?php
/**
 * File: StraboFieldDatasetDetail/lib/DatasetCopy.php
 * Description: Picks the one copy of a dataset that the landing page shows.
 *              Copied projects keep their dataset ids, so one id can exist
 *              under several accounts, some of them private. A lookup by id
 *              alone mixes their spots.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 */

class DatasetCopy
{
	public static function isPublic($v) {
		return ($v === true || $v === 1 || $v === '1' || $v === 'true');
	}

	/**
	 * The copy to show, or null when the id is unknown. Order: the owner named
	 * in the link, the viewer's own copy, a public copy, any other. Between
	 * equals a copy with spots comes first, then the oldest project.
	 * An owner that holds no copy of the dataset is ignored.
	 *
	 * @return array|null project_node (Neo4j's own node id), owner_pkey, project_id, project_name, dataset_name, is_public
	 */
	public static function find($neodb, $dataset_id, $owner = 0, $viewer = 0) {
		$dataset_id = (int)$dataset_id;
		$owner  = (int)$owner;
		$viewer = (int)$viewer;
		$rows = $neodb->get_results("
			MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset)
			WHERE d.id = $dataset_id AND p.userpkey = d.userpkey
			RETURN id(p) AS project_node,
			       p.userpkey AS owner_pkey,
			       p.id AS project_id,
			       coalesce(p.desc_project_name, p.name, '') AS project_name,
			       coalesce(d.name, '') AS dataset_name,
			       p.public AS is_public,
			       CASE WHEN (d)-[:HAS_SPOT]->() THEN 1 ELSE 0 END AS has_spots
			ORDER BY has_spots DESC, id(p), id(d)
		");
		$best = null;
		$bestRank = 99;
		foreach (($rows ?: array()) as $r) {
			$o   = (int)$r->value('owner_pkey');
			$pub = self::isPublic($r->value('is_public'));
			if ($owner > 0 && $o === $owner)       $rank = $pub ? 0 : 1;
			elseif ($viewer > 0 && $o === $viewer) $rank = 2;
			elseif ($pub)                          $rank = 3;
			else                                   $rank = 4;
			if ($rank < $bestRank) {
				$bestRank = $rank;
				$best = array(
					'project_node' => (int)$r->value('project_node'),
					'owner_pkey'   => $o,
					'project_id'   => $r->value('project_id'),
					'project_name' => (string)$r->value('project_name'),
					'dataset_name' => (string)$r->value('dataset_name'),
					'is_public'    => $pub,
				);
			}
		}
		return $best;
	}
}
