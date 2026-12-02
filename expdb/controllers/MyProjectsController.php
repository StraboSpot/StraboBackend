<?php
/**
 * File: MyProjectsController.php
 * Description: GET /expdb/myProjects: the caller's own StraboExperimental
 *              projects, newest change first, each with the number of
 *              experiments it holds. The experiments of one project are read
 *              with GET /expdb/project/{pkey}. Logic:
 *              experimental/lib/experiment_read.php.
 *
 *              (Until 2026-12-02 this class sat in MyFacilitiesController.php
 *              as a copy of the StraboMicro controller that could not run.)
 *
 * @package    StraboExperimental
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 */
class MyProjectsController extends MyController
{
	public function getAction($request) {
		if (isset($request->url_elements[2]) && $request->url_elements[2] !== '') {
			header("Bad Request", true, 400);
			return array("Error" => $request->url_elements[2] . " not supported.");
		}
		require_once __DIR__ . '/../../experimental/lib/experiment_read.php';
		$e = $this->expclass;
		return array('projects' => exp_read_my_projects($e->db, (int)$e->userpkey));
	}

	public function postAction($request) {
		header("Bad Request", true, 400);
		return array("Error" => "Bad Request.");
	}

	public function putAction($request) {
		header("Bad Request", true, 400);
		return array("Error" => "Bad Request.");
	}

	public function deleteAction($request) {
		header("Bad Request", true, 400);
		return array("Error" => "Bad Request.");
	}
}
