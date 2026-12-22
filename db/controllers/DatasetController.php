<?php
/**
 * File: DatasetController.php
 * Description: DatasetController class
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */


class DatasetController extends MyController
{
	public function getAction($request) {

		if(isset($request->url_elements[2])) {
			$datasetId = $request->url_elements[2];

			if(isset($request->url_elements[3])) {
				// do nothing, this is not a supported action
				header("Bad Request", true, 400);
				$data["Error"] = $request->url_elements[3]." not supported.";

			} else {
				// Check if user has read access to this dataset's project
				$context = $this->auth->getDatasetContext($this->strabo->userpkey, $datasetId);

				// If dataset is linked to a project, check access
				if ($context !== null) {
					if (!$context->canRead()) {
						return $this->notFound("Dataset not found");
					}

					// Use effectiveOwner to get dataset from the correct owner's data
					$originalUserpkey = $this->strabo->userpkey;
					if ($context->effectiveOwner !== $originalUserpkey) {
						$this->strabo->setuserpkey($context->effectiveOwner);
					}

					$data = $this->strabo->getSingleDataset($datasetId);

					// Restore original userpkey if changed
					if ($context->effectiveOwner !== $originalUserpkey) {
						$this->strabo->setuserpkey($originalUserpkey);
					}
				} else {
					// Dataset not linked to project - use current user's context
					$data = $this->strabo->getSingleDataset($datasetId);
				}

				if($data["Error"]!=""){
					header("Dataset not Found", true, 404);
				}

			}
		} else {
			header("Bad Request", true, 400);
			$data["Error"] = "Dataset ID must be provided";
		}
		return $data;
	}

	public function deleteAction($request) {

		if(isset($request->url_elements[2])) {
			$datasetId = (int)$request->url_elements[2];
			if(isset($request->url_elements[3])) {
				// do nothing, this is not a supported action
				header("Bad Request", true, 400);
				$data["Error"] = $request->url_elements[3]." not supported.";
			} else {

				//********************************************************************
				// check for feature with userid and id; delete if exists
				//********************************************************************

				// Check if user has edit access to this dataset
				$context = $this->auth->getDatasetContext($this->strabo->userpkey, $datasetId);

				if ($context !== null) {
					// Dataset is linked to a project - check edit permission
					if (!$this->auth->canEditDataset($context, $context->datasetCreatedBy)) {
						if ($context->permissionLevel === 'none') {
							return $this->notFound("Dataset $datasetId not found.");
						}
						return $this->forbidden("You don't have permission to delete this dataset");
					}

					// Use effectiveOwner for the operation
					$originalUserpkey = $this->strabo->userpkey;
					if ($context->effectiveOwner !== $originalUserpkey) {
						$this->strabo->setuserpkey($context->effectiveOwner);
					}

					if($this->strabo->findDataset($datasetId)){

						$this->strabo->deleteSingleDataset($datasetId);

						header("Dataset deleted", true, 204);
						$data['message']="Dataset $datasetId deleted.";

					}else{
						//Error, feature not found
						header("Bad Request", true, 404);
						$data["Error"] = "Dataset $datasetId not found.";
					}

					// Restore original userpkey if changed
					if ($context->effectiveOwner !== $originalUserpkey) {
						$this->strabo->setuserpkey($originalUserpkey);
					}
				} else {
					// Dataset not linked to project - user can delete their own unlinked datasets
					if($this->strabo->findDataset($datasetId)){

						$this->strabo->deleteSingleDataset($datasetId);

						header("Dataset deleted", true, 204);
						$data['message']="Dataset $datasetId deleted.";

					}else{
						//Error, feature not found
						header("Bad Request", true, 404);
						$data["Error"] = "Dataset $datasetId not found.";
					}
				}

			}
		} else {
			header("Bad Request", true, 400);
			$data["Error"] = "Dataset ID must be provided";
		}
		return $data;
	}

	/**
	 * Create or update a dataset
	 *
	 * NOTE: Datasets are created before being linked to projects, so no
	 * project context is available at creation time. For updates to linked
	 * datasets, we check collaboration permissions.
	 */
	public function postAction($request) {

		$thisid = $request->url_elements[2];
		$upload = $request->parameters;
		unset($upload['apiformat']);

		// The Field client's sync posts datasets to bare /db/dataset with the
		// id only in the JSON body. Resolve it here so the collaboration
		// context check below covers that path too. Without this, a
		// collaborator re-uploading an owner-linked dataset runs insertDataset
		// under their own userpkey, misses the owner-scoped lookup, and
		// creates an ORPHAN copy — which addDatasetToProject then links into
		// the owner's project alongside the original (duplicate dataset).
		// Observed on prod 2026-06-08: dataset 17794144325906 duplicated 4x
		// by exactly this sequence.
		if (!$thisid && isset($upload['id']) && $upload['id'] != "") {
			$thisid = $upload['id'];
		}

		$sent = (object)$upload;
		$context = null;
		$refuse = function($code, $stored, $more = array()) use ($sent, $thisid) {
			// As for an older copy: a normal reply with modified_on_server false, on which
			// StraboField leaves the dataset and goes on with the others.
			$out = clone $sent;
			unset($out->expected_modified_timestamp);
			$out->modified_on_server = false;
			$out->refused = array(array('type' => 'dataset', 'id' => $thisid, 'code' => $code, 'modified_timestamp' => $stored) + $more);
			header("Not saved", true, 200);
			return $out;
		};

		// A dataset deleted on purpose (projectDeletions) stays deleted: a copy last changed at
		// or before the delete is not taken. A copy changed since is, and the delete forgotten.
		$forget = null;
		$locked = null;
		if ($thisid && preg_match('/^[0-9]{1,18}$/', $this->strabo->idKey($thisid))) {
			$context = $this->auth->getDatasetContext($this->strabo->userpkey, $this->strabo->idKey($thisid));
			$linked = $context !== null && $context->permissionLevel !== 'none';
			$deleted = $linked
				? $this->strabo->findDatasetDelete($thisid, $this->strabo->userpkey, $context->projectId, $context->effectiveOwner)
				: $this->strabo->findDatasetDelete($thisid, $this->strabo->userpkey);
			if ($deleted) {
				if ((int)($sent->modified_timestamp ?? 0) <= $deleted->deleted_at) {
					return $refuse('deleted', null, array('deleted_at' => $deleted->deleted_at));
				}
				$forget = $deleted;
			}
			// Optional expected_modified_timestamp: the dataset's time as the sender last got it.
			$expected = $this->strabo->expectedTimestamp($sent);
			if ($expected !== null) {
				$me = $this->strabo->userpkey;
				$locked = $linked ? $context->effectiveOwner : $me;
				// Compare and save are one step (the lock insertDataset uses).
				$this->strabo->lockUpload('dataset', $thisid, $locked);
				$this->strabo->setuserpkey($locked);
				$stored = $this->strabo->getDatasetTimestamp($thisid);
				$this->strabo->setuserpkey($me);
				$code = $stored === null ? 'missing' : ($stored !== $expected ? 'changed' : ($this->strabo->isFarFuture($sent->modified_timestamp ?? 0) ? 'future' : ''));
				if ($code !== '') {
					$this->strabo->unlockUpload('dataset', $thisid, $locked);
					return $refuse($code, $stored);
				}
			}
		}

		// Check if this is an update to an existing linked dataset
		if ($thisid) {
			if ($context === null) $context = $this->auth->getDatasetContext($this->strabo->userpkey, $thisid);

			// Only apply collaboration rules when the requester has a real relationship
			// (owner or collaborator) to the project containing this dataset. getDatasetContext
			// falls back to an unfiltered lookup when the requester has no copy, so $context
			// may describe another user's project with permissionLevel='none' — in that case
			// the requester is a stranger uploading a shared project file and should get their
			// own copy of the dataset (preserves pre-collaboration behavior).
			if ($context !== null && $context->permissionLevel !== 'none') {
				if (!$this->auth->canEditDataset($context, $context->datasetCreatedBy)) {
					if ($locked !== null) $this->strabo->unlockUpload('dataset', $thisid, $locked);
					return $this->forbidden("You don't have permission to edit this dataset");
				}

				// Use effectiveOwner for the operation
				$originalUserpkey = $this->strabo->userpkey;
				if ($context->effectiveOwner !== $originalUserpkey) {
					$this->strabo->setuserpkey($context->effectiveOwner);
				}

				$injson=json_encode($upload);
				// Pass originalUserpkey for created_by tracking on new datasets
				$data = $this->strabo->insertDataset($injson, $thisid, $originalUserpkey);

				// Restore original userpkey if changed
				if ($context->effectiveOwner !== $originalUserpkey) {
					$this->strabo->setuserpkey($originalUserpkey);
				}
			} else {
				// No context, or stranger uploading a shared project file
				$injson=json_encode($upload);
				$data = $this->strabo->insertDataset($injson, $thisid, $this->strabo->userpkey);
			}
		} else {
			// New dataset - anyone can create their own datasets
			$injson=json_encode($upload);
			// User is the creator
			$data = $this->strabo->insertDataset($injson, $thisid, $this->strabo->userpkey);
		}

		if ($locked !== null) $this->strabo->unlockUpload('dataset', $thisid, $locked);

		if($data->Error != ""){
			header("Bad Request", true, 400);
		}else{
			if ($forget) $this->strabo->clearFieldDeletions($forget->project, $forget->owner, array(array('type' => 'dataset', 'id' => $this->strabo->idKey($thisid))));
			header("Dataset created", true, 201);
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
