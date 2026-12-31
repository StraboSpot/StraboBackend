<?php
/**
 * File: ProjectController.php
 * Description: ProjectController class
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */


class ProjectController extends MyController
{
	public function getAction($request) {

		if(isset($request->url_elements[2])) {
			$projectId = $request->url_elements[2];

			if(isset($request->url_elements[3])) {
				// do nothing, this is not a supported action
				header("Bad Request", true, 400);
				$data["Error"] = $request->url_elements[3]." not supported.";

			} else {

				// Check if user has read access to this project
				$context = $this->auth->getProjectContext($this->strabo->userpkey, $projectId);

				if (!$context->canRead()) {
					return $this->notFound("Project not found");
				}

				// Use effectiveOwner to get project from the correct owner's data
				$originalUserpkey = $this->strabo->userpkey;
				if ($context->effectiveOwner !== $originalUserpkey) {
					$this->strabo->setuserpkey($context->effectiveOwner);
				}

				$data = $this->strabo->getProject($projectId);
				$this->strabo->hideOthersMemos($data, $originalUserpkey, $context->effectiveOwner);

				// Restore original userpkey if changed
				if ($context->effectiveOwner !== $originalUserpkey) {
					$this->strabo->setuserpkey($originalUserpkey);
				}

				// Correct the isOwner and isReadOnly flags based on actual context
				// (getProject uses swapped userpkey so its values may be incorrect)
				$data->isOwner = $context->isOwner();
				$data->isReadOnly = ($context->permissionLevel === 'readonly');

				if($data->Error!=""){
					header("Project not Found", true, 404);
				}
			}
		} else {
			header("Bad Request", true, 400);
			$data["Error"] = "Project ID must be provided";
		}
		return $data;
	}

	public function deleteAction($request) {

		if(isset($request->url_elements[2])) {

			//********************************************************************
			// check for feature with userid and id; delete if exists
			//********************************************************************

			$projectId = (int)$request->url_elements[2];

			// Check if user is owner of this project (only owner can delete)
			$context = $this->auth->getProjectContext($this->strabo->userpkey, $projectId);

			if (!$context->isOwner()) {
				// Return 404 to hide existence of project from non-owners
				return $this->notFound("Project $projectId not found.");
			}

			// In a research group other people work in it: it has to leave the group first
			require_once __DIR__ . '/../../researchgroups/lib/RgField.php';
			$inGroup = RgField::refusal($this->strabo->db, $this->strabo->userpkey, $projectId, RgField::TAKE_OUT_FIRST . ' Then it can be deleted.');
			if ($inGroup !== '') {
				header("Conflict", true, 409);
				$data["Error"] = $inGroup;
				return $data;
			}

			if($this->strabo->findProject($projectId)){

				$this->strabo->deleteProject($projectId);

				header("Project deleted", true, 204);
				$data['message']="Project $projectId deleted.";

			}else{
				//Error, feature not found
				header("Bad Request", true, 404);
				$data["Error"] = "Project $projectId not found.";
			}

		} else {
			header("Bad Request", true, 400);
			$data["Error"] = "Dataset ID must be provided";
		}
		return $data;
	}

	/** 409: the project was not saved (expected_modified_timestamp). */
	private function projectRefused($refused) {
		header("Conflict", true, 409);
		return array('Error' => $refused['code'] === 'missing' ? "The project is not on the server." : ($refused['code'] === 'future'
			? "The project's modified_timestamp is more than a day in the future." : "The project was changed on the server since.")) + $refused;
	}

	public function postAction($request) {

		$thisid = $request->url_elements[2];

		$upload = $request->parameters;

		unset($upload['apiformat']);

		$projectname = $upload['description']->project_name;
		$projectid = $upload['id'];

		if($projectname==""){

			// bad body sent, error
			header("Bad Request", true, 400);
			$data["Error"] = "Invalid body JSON sent.";

		}else{

			// Check project authorization
			// Note: insertProject() handles both create and update
			// For updates, check if user has permission (owner or edit collaborator)
			$context = $this->auth->getProjectContext($this->strabo->userpkey, $projectid);

			if ($context->canRead()) {
				// Project exists - check if user can edit
				if ($context->permissionLevel === 'readonly') {
					return $this->forbidden("You don't have edit permission on this project");
				}

				// Determine if this is a collaborative edit (user is collaborator, not owner)
				$originalUserpkey = $this->strabo->userpkey;
				$isCollaborativeEdit = ($context->permissionLevel === 'edit' && !$context->isOwner());
				$ownerPkey = $context->effectiveOwner;

				// Set effective owner for the operation
				if ($ownerPkey !== $originalUserpkey) {
					$this->strabo->setuserpkey($ownerPkey);
				}

				// Optional expected_modified_timestamp: the project's time as the sender last
				// got it from the server. Saved only while that is still the stored one; else
				// 409 with the server's copy, and nothing is saved.
				$sent = (object)$upload;
				if($this->strabo->expectedTimestamp($sent) !== null){
					$sent->id = $projectid;
					$saved = $this->strabo->saveProjectChecked($sent, $isCollaborativeEdit, $ownerPkey, $originalUserpkey, true);
					if ($ownerPkey !== $originalUserpkey) {
						$this->strabo->setuserpkey($originalUserpkey);
					}
					if(isset($saved['refused'])) return $this->projectRefused($saved['refused']);
					if($saved['data']->Error != "") header("Bad Request", true, 404);
					else header("Feature created", true, 201);
					return $saved['data'];
				}

				if($uuid = $this->strabo->createVersion($projectid)){
					$this->strabo->logToFile("Version created: $uuid.");
				}else{
					$this->strabo->logToFile("Version creation failed.");
				}

				$injson = json_encode($upload);

				// Pass collaborative edit flag and owner pkey
				$data = $this->strabo->insertProject($injson, $thisid, $isCollaborativeEdit, $ownerPkey, $originalUserpkey);
				$this->strabo->hideOthersMemos($data, $originalUserpkey, $ownerPkey);

				// Restore original userpkey if changed
				if ($ownerPkey !== $originalUserpkey) {
					$this->strabo->setuserpkey($originalUserpkey);
				}
			} else {
				// The sender got this project from the server, and it is gone: said, not made again.
				if($this->strabo->expectedTimestamp((object)$upload) !== null){
					return $this->projectRefused(array('type' => 'project', 'id' => $projectid, 'code' => 'missing', 'modified_timestamp' => null));
				}

				// New project - anyone can create their own project

				if($uuid = $this->strabo->createVersion($projectid)){
					$this->strabo->logToFile("Version created: $uuid.");
				}else{
					$this->strabo->logToFile("Version creation failed.");
				}

				$injson = json_encode($upload);

				// New project - not a collaborative edit
				$data = $this->strabo->insertProject($injson, $thisid, false, null);
			}

			//valid JSON found. Look for id or self and update if exists

			if($data->Error!=""){
				header("Bad Request", true, 404);
			}else{
				header("Feature created", true, 201);
			}

		}

		return $data;

	}    public function optionsAction($request) {

		header("Bad Request", true, 400);
		$data["Error"] = "Bad Request.";

		return $data;
	}    public function copyAction($request) {

		header("Bad Request", true, 400);
		$data["Error"] = "Bad Request.";

		return $data;
	}}
