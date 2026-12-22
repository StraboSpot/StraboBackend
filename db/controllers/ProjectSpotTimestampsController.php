<?php
/**
 * File: ProjectSpotTimestampsController.php
 * Description: The ids and modified_timestamps of a project, its datasets and their spots, without
 *              the records themselves (app developers' sync requests, 2026-12-21), so an app sees
 *              in one small request what differs from its own copy and fetches only that:
 *
 *                GET /db/projectSpotTimestamps/{project id}
 *                {"id": ..., "modified_timestamp": ...,
 *                 "datasets": [{"id": ..., "modified_timestamp": ..., "spots": [{"id": ..., "modified_timestamp": ...}]}]}
 *
 *              No "changes since a time": the times come from the clocks of the devices, so a
 *              change made offline can arrive with a time from before the last sync. What was
 *              deleted is what the lists lack; GET /db/projectDeletions tells when.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class ProjectSpotTimestampsController extends MyController
{
	public function getAction($request) {
		$id = isset($request->url_elements[2]) ? (string)$request->url_elements[2] : '';
		if(!preg_match('/^[0-9]{1,18}$/', $id)){
			header("Bad Request", true, 400);
			return ["Error" => "Project ID must be provided."];
		}
		$context = $this->auth->getProjectContext($this->strabo->userpkey, $id);
		if(!$context->canRead()) return $this->notFound("Project not found");
		$project = $this->strabo->getProject($id, $context->effectiveOwner);
		return ['id' => (int)$id, 'modified_timestamp' => isset($project->modified_timestamp) ? (int)$project->modified_timestamp : null,
			'datasets' => $this->strabo->getSpotTimestamps($id, $context->effectiveOwner)];
	}

	public function postAction($request) {
		header("Bad Request", true, 400);
		return ["Error" => "Bad Request."];
	}

	public function deleteAction($request) {
		header("Bad Request", true, 400);
		return ["Error" => "Bad Request."];
	}
}
