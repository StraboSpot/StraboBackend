<?php
/**
 * File: ProjectDatasetsSpotsController.php
 * Description: Saves a project with some of its datasets and spots (every spot save of the
 *              StraboField web app):
 *                POST /db/projectdatasetsspots
 *                {"project": {<project>, "datasets": [{<dataset>, "spots": {FeatureCollection}}]}}
 *
 *              What is left out is kept. The reply is the upload, plus "refused": a list of
 *              what was not saved, each entry with type (project, dataset, spot), id, code and
 *              the server's modified_timestamp. The codes are listed at
 *              StraboSpot::saveDatasetSpot(); for a dataset also "deleted", for a spot also
 *              "dataset_deleted" and "not_allowed". Everything else in the upload is saved.
 *
 *              expected_modified_timestamp (optional, in the project, a dataset or a spot's
 *              properties): the record's time as the sender last got it from the server. The
 *              record is refused when the server's copy has another one. A project of only id
 *              and modified_timestamp leaves the stored project as it is.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */


class ProjectDatasetsSpotsController extends MyController
{

	public function getAction($request) {

		header("Bad Request", true, 400);
		$data["Error"] = "Bad Request.";

		return $data;
	}

	public function postAction($request) {

		$upload = $request->parameters;
		unset($upload['apiformat']);

		$projectid = $upload['project']->id;
		if($projectid != ""){
			
		}else{
			$errors.="No Project ID Provided. ";
		}



		$showout = json_decode(json_encode($upload));


		// Use CollaborationAuth to check project access (new authorization model)
		$context = $this->auth->getProjectContext($this->strabo->userpkey, $projectid);

		if (!$context->canRead()) {
			return $this->notFound("Project not found");
		}

		// Reading is not enough. With an empty dataset list a read-only collaborator got
		// past the dataset check below and replaced the owner's project (2026-12-22).
		if ($context->permissionLevel === 'readonly') {
			return $this->forbidden("You don't have edit permission on this project");
		}

		$refused = array();

		// Save original uploader for image ownership tracking (before any swaps)
		$originalUploader = $this->strabo->userpkey;

		// Determine owner for side-effect functions
		$ownerPkey = $context->effectiveOwner;

		// Build list of datasets user is authorized to edit
		$authorizeddatasets = [];

		foreach($upload['project']->datasets as $d){
			$datasetid = $d->id;

			if($datasetid == ""){
				continue;
			}

			// Get dataset context to check created_by
			$datasetContext = $this->auth->getDatasetContext($this->strabo->userpkey, $datasetid);

			if ($datasetContext) {
				// Check if user can edit this dataset using new authorization model
				if ($this->auth->canEditDataset($datasetContext, $datasetContext->datasetCreatedBy)) {
					$authorizeddatasets[] = $datasetid;
				}
			} else {
				// New dataset being created - check if user can create datasets in this project
				if ($this->auth->canCreateDataset($context)) {
					$authorizeddatasets[] = $datasetid;
				}
			}
		}

		// If user has no edit permissions on any dataset, deny
		if (count($authorizeddatasets) == 0 && !empty($upload['project']->datasets)) {
			return $this->forbidden("You don't have permission to edit any datasets in this project");
		}

		// Set effective owner for strabo methods that still need it
		if ($context->effectiveOwner !== $this->strabo->userpkey) {
			$this->strabo->setuserpkey($context->effectiveOwner);
		}




		if(!$errors){

			$userpkey = $this->strabo->userpkey;
			$pcount = $this->strabo->db->get_var_prepared("SELECT count(*) FROM vprojects WHERE userpkey=$1 AND projectid=$2", array($userpkey, $projectid));
			if($pcount > 0){
				$this->strabo->createVersion($projectid);
				$this->strabo->db->prepare_query("DELETE FROM vprojects WHERE userpkey=$1 AND projectid=$2", array($userpkey, $projectid));
			}

			$datasets = $upload['project']->datasets;

			unset($upload['project']->datasets);

			// Determine if this is a collaborative edit (user is collaborator, not owner)
			$isCollaborativeEdit = ($context->permissionLevel === 'edit' && !$context->isOwner());
			$saved = $this->strabo->saveProjectChecked($upload['project'], $isCollaborativeEdit, $ownerPkey, $originalUploader);
			if(isset($saved['refused'])) $refused[] = $saved['refused'];

			// The sender uses expected_modified_timestamp, so it reads "refused" (see saveDatasetSpot).
			$checked = $this->strabo->expectedTimestamp($upload['project']) !== null;
			$deletes = $this->strabo->getFieldDeletions($projectid, $ownerPkey);
			$mayEdit = function($maker) use ($context) { return $this->auth->canEditDataset($context, (int)$maker); };
			$movedInto = array();
			$lastsaved = "";

			if($datasets != ""){
				foreach($datasets as $dataset){

					$datasetid = $dataset->id;

					if(in_array($datasetid, $authorizeddatasets)){
					
						$spots = $dataset->spots ?? null;

						unset($dataset->spots);

						// A dataset deleted on purpose (projectDeletions) stays deleted: a copy
						// last changed at or before the delete is refused with its spots. A
						// newer dataset or a newer spot in it is a change made since: taken,
						// and the delete forgotten.
						$datasetkey = $this->strabo->idKey($datasetid);
						if(isset($deletes['dataset'][$datasetkey])){
							$deletedat = $deletes['dataset'][$datasetkey];
							$newest = (int)($dataset->modified_timestamp ?? 0);
							foreach(($spots->features ?? array()) as $spot) $newest = max($newest, (int)($spot->properties->modified_timestamp ?? 0));
							if($newest <= $deletedat){
								$refused[] = array('type' => 'dataset', 'id' => $datasetid, 'code' => 'deleted', 'modified_timestamp' => null, 'deleted_at' => $deletedat);
								foreach(($spots->features ?? array()) as $spot) $refused[] = array('type' => 'spot', 'id' => $spot->properties->id ?? null, 'code' => 'dataset_deleted', 'modified_timestamp' => null, 'dataset_id' => $datasetid);
								continue;
							}
							$this->strabo->clearFieldDeletions($projectid, $ownerPkey, array(array('type' => 'dataset', 'id' => $datasetkey)));
							unset($deletes['dataset'][$datasetkey]);
						}
	
						if($datasetid!=""){
							//first, delete dataset relationships
							//$this->strabo->deleteDatasetRelationships($datasetid);
							$injson = json_encode($dataset, JSON_PRETTY_PRINT);

							$this->strabo->setuserpkey((int)$userpkey);

							// Pass originalUploader for created_by tracking
							$this->strabo->lockUpload('dataset', $datasetid, $userpkey);
							$stored = $this->strabo->getDatasetTimestamp($datasetid);
							$expected = $this->strabo->expectedTimestamp($dataset);
							$code = $expected !== null && $stored === null ? 'missing' : ($expected !== null && $stored !== $expected ? 'changed'
								: ($expected !== null && $this->strabo->isFarFuture($dataset->modified_timestamp ?? 0) ? 'future'
								: ($stored !== null && $stored > (int)($dataset->modified_timestamp ?? 0) ? 'older' : '')));
							if($code !== '') $refused[] = array('type' => 'dataset', 'id' => $datasetid, 'code' => $code, 'modified_timestamp' => $stored);
							// (An older copy leaves the server's as it is inside insertDataset.)
							if($code === '' || $code === 'older') $this->strabo->insertDataset($injson, null, $originalUploader);
							$this->strabo->unlockUpload('dataset', $datasetid, $userpkey);
							if($code === 'missing'){
								foreach(($spots->features ?? array()) as $spot) $refused[] = array('type' => 'spot', 'id' => $spot->properties->id ?? null, 'code' => 'dataset_deleted', 'modified_timestamp' => null, 'dataset_id' => $datasetid);
								continue;
							}
							$lastsaved = $datasetid;

							$this->strabo->setuserpkey((int)$userpkey);
							$this->strabo->addDatasetToProject($projectid, $datasetid, "HAS_DATASET", $ownerPkey, $originalUploader);
	
							//Check if this user is able to edit this dataset
							
							//if(user is able to edit) {
							
								if($spots->features != ""){

									$this->strabo->setuserpkey((int)$ownerPkey);
									// StraboSearch live-sync (§5.3.4): suppress
									// per-spot touches; per-dataset batch sync below.
									require_once __DIR__ . '/../lib/search_sync.php';
									field_search_sync_suppress();

									foreach($spots->features as $spot){

										$spotid = $spot->properties->id;

										if($spotid!=""){

											$how = array('projectid' => $projectid, 'datasetid' => $datasetid, 'uploader' => $originalUploader,
												'checked' => $checked, 'deleted' => $deletes['spot'], 'mayEdit' => $mayEdit);
											$result = $this->strabo->saveDatasetSpot($spot, $how);
											$deletes['spot'] = $how['deleted'];
											if(isset($result['refused'])) $refused[] = $result['refused'];
											elseif($result['dataset'] !== (int)$datasetid) $movedInto[$result['dataset']] = true;

										}

									}
								}
							
							//}
	
							$spotcount = count($spots->features ?? array());
							$userpkey = $this->strabo->userpkey;
							$this->strabo->db->prepare_query("
								INSERT INTO up_down_stats
									(
										userpkey,
										upload_download,
										data_type,
										count_type,
										count
									) VALUES (
										$1,
										$2,
										$3,
										$4,
										$5
									)
							", array($userpkey, 'upload', 'field app data', 'spot', $spotcount));
	
						}
	
						if($datasetid!=""){
							//$this->strabo->buildDatasetRelationships($datasetid);
							$this->strabo->setDatasetCenter($datasetid, $ownerPkey);

							//also add dataset to Postgres Database here.

							// StraboSearch live-sync (§5.3.4): per-dataset
							// batch sync at end of this dataset's spot loop.
							require_once __DIR__ . '/../lib/search_sync.php';
							field_search_sync_resume();
							field_search_sync_dataset($this->strabo->db, $this->strabo->neodb, $datasetid, $ownerPkey);
						}
					}else{
						// The sender may not change this dataset: nothing of it is saved.
						foreach(($dataset->spots->features ?? array()) as $spot) $refused[] = array('type' => 'spot', 'id' => $spot->properties->id ?? null, 'code' => 'not_allowed', 'modified_timestamp' => null, 'dataset_id' => $datasetid);
					}

				}

			}

			// Datasets that got an edit sent under another one (saveDatasetSpot).
			foreach(array_keys($movedInto) as $into){
				$this->strabo->setDatasetCenter($into, $ownerPkey);
				$this->strabo->buildPgDataset($into, $ownerPkey);
				require_once __DIR__ . '/../lib/search_sync.php';
				field_search_sync_dataset($this->strabo->db, $this->strabo->neodb, $into, $ownerPkey);
			}

			$this->strabo->setProjectCenter($projectid, $ownerPkey);

			if($lastsaved!=""){
				$this->strabo->setDatasetCenter($lastsaved, $ownerPkey);
				$this->strabo->buildPgDataset($lastsaved, $ownerPkey);
			}

			$data = $showout;
			$data->refused = $refused;
		}else{
			header("Bad Request", true, 400);
			$data["Error"] = $errors;
		}

		return $data;
	}

	public function deleteAction($request) {

		header("Bad Request", true, 400);
		$data["Error"] = "Bad Request.";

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
