<?php
/**
 * File: DatasetSpotTimestampsController.php
 * Description: The ids and modified_timestamps of a dataset's spots, and some of its spots by id
 *              (app developers' sync requests, 2026-12-21). An app compares the list with its own
 *              copy and fetches the spots that differ instead of the whole dataset:
 *
 *                GET  /db/datasetSpotTimestamps/{dataset id}
 *                     {"id": ..., "modified_timestamp": ..., "spots": [{"id": ..., "modified_timestamp": ...}]}
 *                POST /db/datasetSpotTimestamps/{dataset id}  {"ids": [...]}   (1000 at most)
 *                     the spots, as GET /db/datasetSpots gives them; ids not in the dataset are left out
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class DatasetSpotTimestampsController extends MyController
{
	const MAX_IDS = 1000;

	/** The dataset's context, or null when the caller may not read it. */
	private function readable($request) {
		$id = isset($request->url_elements[2]) ? (string)$request->url_elements[2] : '';
		if(!preg_match('/^[0-9]{1,18}$/', $id)) return null;
		$context = $this->auth->getDatasetContext($this->strabo->userpkey, $id);
		return $context !== null && $context->canRead() ? $context : null;
	}

	public function getAction($request) {
		$context = $this->readable($request);
		if(!$context) return $this->notFound("Dataset not found");
		$found = $this->strabo->getSpotTimestamps($context->projectId, $context->effectiveOwner, $request->url_elements[2]);
		return $found ? $found[0] : $this->notFound("Dataset not found");
	}

	public function postAction($request) {
		$context = $this->readable($request);
		if(!$context) return $this->notFound("Dataset not found");
		$ids = isset($request->parameters['ids']) && is_array($request->parameters['ids']) ? $request->parameters['ids'] : array();
		foreach($ids as $i => $id){
			$ids[$i] = is_scalar($id) ? $this->strabo->idKey($id) : '';
			if(!preg_match('/^[0-9]{1,18}$/', $ids[$i])) $ids = array();
			if(!$ids) break;
		}
		if(!$ids || count($ids) > self::MAX_IDS){
			header("Bad Request", true, 400);
			return ["Error" => "\"ids\" must be a list of spot ids (".self::MAX_IDS." at most)."];
		}
		$data = $this->strabo->getSomeDatasetSpots($request->url_elements[2], $context->effectiveOwner, $ids);
		if(!is_array($data)) return ['type' => 'FeatureCollection', 'features' => array()];
		require_once __DIR__ . '/../../samplesdb/lib/field_linked_data.php';
		field_linked_attach($this->strabo->db, $data, (int)$context->effectiveOwner);
		return $data;
	}

	public function deleteAction($request) {
		header("Bad Request", true, 400);
		return ["Error" => "Bad Request."];
	}
}
