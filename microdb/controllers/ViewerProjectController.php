<?php
/**
 * File: ViewerProjectController.php
 * Description: GET /microdb/viewerProject/{project_id}[?owner=][&info=1]
 *              The files the StraboMicro web viewer reads for one project,
 *              as a zip (microdb/lib/viewer_package.php), for showing the
 *              project offline in the Field app. With info=1: what the zip
 *              would hold (its size), as JSON, without building it.
 *
 * @package    StraboSpot Web Site
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class ViewerProjectController extends MyController
{
	public function getAction($request) {
		if (!isset($request->url_elements[2]) || $request->url_elements[2] === '') {
			header("Bad Request", true, 400);
			return array("Error" => "Project ID must be provided");
		}
		if (isset($request->url_elements[3])) {
			header("Bad Request", true, 400);
			return array("Error" => $request->url_elements[3] . " not supported.");
		}
		$owner = isset($request->parameters['owner']) ? $request->parameters['owner'] : null;
		$infoOnly = isset($request->parameters['info']) && (string)$request->parameters['info'] === '1';
		$data = $this->sm->getViewerProject($request->url_elements[2], $owner, $infoOnly);
		if (isset($data->Error) && $data->Error != "") {
			header("Project not Found", true, 404);
		}
		return $data;
	}

	public function deleteAction($request) {
		header("Bad Request", true, 400);
		return array("Error" => "Bad Request.");
	}

	public function postAction($request) {
		header("Bad Request", true, 400);
		return array("Error" => "Bad Request.");
	}

	public function optionsAction($request) {
		header("Bad Request", true, 400);
		return array("Error" => "Bad Request.");
	}

	public function copyAction($request) {
		header("Bad Request", true, 400);
		return array("Error" => "Bad Request.");
	}
}
