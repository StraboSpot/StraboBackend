<?php
/**
 * File: StraboFieldProjectDetail/lib/FieldProject.php
 * Description: Finds the StraboField project behind /fpl/<project id>, for
 *              someone who may see it: its owner, a collaborator, or anyone
 *              when it is public. Project ids repeat across accounts (copies
 *              keep them), so a project is always an id plus its owner.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 */

require_once __DIR__ . '/../../exportjobs/lib/ExportAccess.php';

class FieldProject
{
	/**
	 * The owner whose copy of the project to show, or 0. An owner named in the
	 * link is the only one tried. Without one: the viewer's own copy, a public
	 * copy, then one the viewer collaborates on.
	 */
	public static function owner($db, $project_id, $viewer, $wanted = 0) {
		$rows = $db->get_results_prepared(
			"SELECT user_pkey FROM project WHERE strabo_project_id = $1 GROUP BY user_pkey ORDER BY min(project_pkey)",
			array((string)$project_id));
		$rank = array(ExportAccess::OWNER => 0, ExportAccess::PUBLIC_PROJECT => 1, ExportAccess::COLLABORATOR => 2);
		$best = 0;
		$bestRank = 99;
		foreach (($rows ?: array()) as $r) {
			$o = (int)$r->user_pkey;
			if ($wanted > 0 && $o !== (int)$wanted) continue;
			$level = ExportAccess::level($db, $viewer, $project_id, $o);
			if ($level !== null && $rank[$level] < $bestRank) {
				$bestRank = $rank[$level];
				$best = $o;
			}
		}
		return $best;
	}

	/**
	 * @return array|null name, is_public, datasets (id, name, spots), by name
	 */
	public static function load($neodb, $project_id, $owner) {
		$owner = (int)$owner;
		$pid = (string)$project_id;
		if (preg_match('/^[0-9]{1,18}$/', $pid)) $idlit = $pid;
		elseif (preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $pid)) $idlit = "'" . $pid . "'";
		else return null;

		$rows = $neodb->get_results("
			MATCH (p:Project {id: $idlit})
			WHERE p.userpkey = $owner
			OPTIONAL MATCH (p)-[:HAS_DATASET]->(d:Dataset)
			WHERE d.userpkey = $owner
			WITH p, d
			RETURN coalesce(p.desc_project_name, p.name, '') AS project_name,
			       p.public AS is_public,
			       d.id AS dataset_id,
			       coalesce(d.name, '') AS dataset_name,
			       size((d)-[:HAS_SPOT]->()) AS spots,
			       size((d)-[:HAS_SPOT]->()-[:HAS_IMAGE]->()) AS photos
			ORDER BY id(p)
		");
		if (!$rows || !count($rows)) return null;

		$pub = $rows[0]->value('is_public');
		$out = array(
			'name'      => (string)$rows[0]->value('project_name'),
			'is_public' => ($pub === true || $pub === 1 || $pub === '1' || $pub === 'true'),
			'datasets'  => array(),
		);
		// A spot can sit in two datasets: the project's totals count it, and its photos, once.
		$totals = $neodb->get_results("
			MATCH (p:Project {id: $idlit})-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)
			WHERE p.userpkey = $owner AND d.userpkey = $owner
			OPTIONAL MATCH (s)-[:HAS_IMAGE]->(i:Image)
			RETURN count(DISTINCT s) AS spots, count(DISTINCT i) AS photos");
		$out['spots'] = (int)$totals[0]->value('spots');
		$out['photos'] = (int)$totals[0]->value('photos');
		$seen = array();
		foreach ($rows as $r) {
			$id = $r->value('dataset_id');
			if ($id === null || isset($seen[(string)$id])) continue;
			$seen[(string)$id] = true;
			$name = trim((string)$r->value('dataset_name'));
			$out['datasets'][] = array(
				'id'    => (string)$id,
				'name'  => $name !== '' ? $name : 'Untitled dataset',
				'spots' => (int)$r->value('spots'),
				'photos' => (int)$r->value('photos'),
			);
		}
		usort($out['datasets'], function ($a, $b) { return strnatcasecmp($a['name'], $b['name']); });
		return $out;
	}
}
