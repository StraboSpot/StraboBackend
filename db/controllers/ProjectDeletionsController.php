<?php
/**
 * File: ProjectDeletionsController.php
 * Description: Explicit deletes of a project's memos (reports), tags and spots.
 *
 * A project upload keeps every memo and tag the upload leaves out (one account
 * on several devices looks like a solo user, and a replace let a stale device
 * wipe what the others made), so leaving an item out never deletes it. A client
 * that deleted items says so here:
 *
 *   POST /db/projectDeletions/{project id}
 *   {"deletions": [{"type": "report", "id": "...", "deleted_at": 1763673000000},
 *                  {"type": "tag", "id": 17636..., "deleted_at": ...},
 *                  {"type": "tag_spot", "id": "<tag id>/<spot id>", "deleted_at": ...}],
 *    "restored":  [{"type": "tag_spot", "id": "<tag id>/<spot id>"}]}
 *
 * tag_spot is a spot taken out of a tag or geologic unit (the upload merge
 * unions a tag's spots, so that never sticks either). "restored" forgets
 * earlier deletes the client has undone, such as a spot put back into a unit;
 * it is applied before the deletions. Either list may be empty, not both.
 *
 * The items are recorded (sql/field_deletions.sql) and taken out of the project
 * at once (a version is saved first, as for any project upload). From then on
 * every upload that still carries them drops them, unless that copy of a memo
 * was edited after the delete. A memo can be deleted only by its author (or,
 * for a memo with no author, by the project owner), as memo edits are.
 *
 *   GET /db/projectDeletions/{project id}  lists the recorded deletes, and
 *   the spot delete marks as "spotMarks" (a client sees from that key that the
 *   server keeps them).
 *
 * Spots (2026-11-27): {"type": "spot", "id": <spot id>, "deleted_at": ms}.
 * A spot is deleted by being left out of its dataset's upload, and nothing
 * remembered that, so an older copy of the dataset on another device put the
 * spot back at its next upload. A recorded spot delete is honored by every
 * later dataset upload of the project: a copy of the spot last changed at or
 * before the delete is not taken (and goes from the server if it is still
 * there, as a spot left out does); a copy changed after the delete is taken
 * and the delete forgotten. Nothing is deleted by the record itself. Only
 * somebody who may change every dataset the spot is in can record one; for a
 * spot no longer on the server, anybody who may edit in the project (not a
 * collaborator while the collaboration is halted). "restored" with type spot
 * forgets a delete (the client brought the spot back). GET names the types
 * this server records as "types"; a client sends a spot delete only when
 * "spot" is among them (a server from before 2026-11-27 answers 400 to one).
 *
 * Templates (2026-12-17): {"type": "template", "id": "<template id>",
 * "deleted_at": ms}. A project upload adds back every template it leaves out
 * too. A recorded delete takes the template out of its list and out of the
 * switched-on ("active") copies beside it, of any kind, and keeps it out.
 * Only the project's owner can delete one. "restored" with type template
 * forgets the delete. A client sends one only when "template" is among the
 * "types" GET names.
 *
 * Datasets (2026-12-22): {"type": "dataset", "id": <dataset id>, "deleted_at": ms}.
 * An older copy of a deleted dataset made it again, with all its spots. A copy
 * last changed at or before the recorded delete is now refused (POST /db/dataset,
 * /db/projectdatasetsspots), a newer one is taken and the delete forgotten. The
 * record deletes nothing: DELETE /db/dataset does, and records nothing itself.
 * Both times come from devices; the server's clock is used only when deleted_at
 * is left out.
 *
 * Spot delete marks (sql/spot_delete_marks.sql, 2026-11-24), for clients with
 * nearby sharing: "spotMarks": [{"id": <spot id>, "mark": "<marker>",
 * "deleted_at": ms}] says which versions a spot delete stands on (a deleted
 * spot has no copy left to carry its marker). Recorded only; the spot is
 * deleted by its dataset upload as before. The lists may then be empty.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class ProjectDeletionsController extends MyController
{
	const MAX_ITEMS = 1000;

	public function getAction($request) {
		$projectid = isset($request->url_elements[2]) ? $request->url_elements[2] : '';
		if(!preg_match('/^[0-9]{1,20}$/', (string)$projectid)){
			header("Bad Request", true, 400);
			return ["Error" => "Project ID must be provided."];
		}
		$context = $this->auth->getProjectContext($this->strabo->userpkey, $projectid);
		if (!$context->canRead()) {
			return $this->notFound("Project not found");
		}
		$del = $this->strabo->getFieldDeletions($projectid, $context->effectiveOwner);
		$out = [];
		foreach($del as $type => $items){
			foreach($items as $id => $at){
				$out[] = ['type' => $type, 'id' => (string)$id, 'deleted_at' => $at];
			}
		}
		$marks = [];
		foreach($this->strabo->getSpotDeleteMarks($projectid, $context->effectiveOwner) as $id => $mark){
			$marks[] = ['id' => (string)$id, 'mark' => $mark];
		}
		// ("types": what this server records, so a client knows before it sends.)
		return ['deletions' => $out, 'spotMarks' => $marks, 'types' => ['report', 'tag', 'tag_spot', 'spot', 'template', 'dataset']];
	}

	public function postAction($request) {
		$projectid = isset($request->url_elements[2]) ? $request->url_elements[2] : '';
		if(!preg_match('/^[0-9]{1,20}$/', (string)$projectid)){
			header("Bad Request", true, 400);
			return ["Error" => "Project ID must be provided."];
		}

		$upload = $request->parameters;
		$raw = isset($upload['deletions']) && is_array($upload['deletions']) ? $upload['deletions'] : [];
		$rawRestored = isset($upload['restored']) && is_array($upload['restored']) ? $upload['restored'] : [];
		$rawMarks = isset($upload['spotMarks']) && is_array($upload['spotMarks']) ? $upload['spotMarks'] : [];
		if(count($raw) == 0 && count($rawRestored) == 0 && count($rawMarks) == 0){
			header("Bad Request", true, 400);
			return ["Error" => "No deletions sent."];
		}
		if(count($raw) + count($rawRestored) + count($rawMarks) > self::MAX_ITEMS){
			header("Bad Request", true, 400);
			return ["Error" => "Too many deletions in one request (".self::MAX_ITEMS." at most)."];
		}

		$context = $this->auth->getProjectContext($this->strabo->userpkey, $projectid);
		if (!$context->canRead()) {
			return $this->notFound("Project not found");
		}
		if ($context->permissionLevel === 'readonly') {
			return $this->forbidden("You don't have edit permission on this project");
		}

		$uploaderPkey = (int)$this->strabo->userpkey;
		$ownerPkey = (int)$context->effectiveOwner;
		$now = (int)round(microtime(true) * 1000);

		// Clean the lists: known types, ids as text, a delete time in ms.
		$items = [];
		$restored = [];
		foreach([[$raw, true], [$rawRestored, false]] as [$list, $isDelete]){
			foreach($list as $d){
				$item = $this->cleanItem($d, $now);
				if($item === null){
					header("Bad Request", true, 400);
					return ["Error" => "Each item needs a type (report, tag, tag_spot, spot, template or dataset) and an id (tag_spot: \"<tag id>/<spot id>\"; spot, dataset: its number)."];
				}
				if($isDelete) $items[] = $item;
				else $restored[] = $item;
			}
		}

		$marks = [];
		foreach($rawMarks as $m){
			$mark = $this->cleanMark($m, $now);
			if($mark === null){
				header("Bad Request", true, 400);
				return ["Error" => "Each spot mark needs a spot id and a mark."];
			}
			$marks[] = $mark;
		}

		// The project as stored (under its owner).
		if ($ownerPkey !== $uploaderPkey) $this->strabo->setuserpkey($ownerPkey);
		$project = $this->strabo->getProject($projectid);
		if ($ownerPkey !== $uploaderPkey) $this->strabo->setuserpkey($uploaderPkey);

		// A memo is its author's to delete, as it is to edit (mergeReports).
		$authors = [];
		foreach((isset($project->reports) && is_array($project->reports) ? $project->reports : []) as $r){
			if(isset($r->id)) $authors[(string)$r->id] = isset($r->straboUserId) && $r->straboUserId !== '' ? (int)$r->straboUserId : $ownerPkey;
		}
		$accepted = [];
		$refused = [];
		foreach($items as $item){
			if($item['type'] === 'report' && isset($authors[$item['id']]) && $authors[$item['id']] !== $uploaderPkey){
				$refused[] = ['type' => 'report', 'id' => $item['id'], 'reason' => 'Only the memo\'s author can delete it.'];
				continue;
			}
			// A spot is deleted by somebody who may change its dataset, as its
			// dataset upload is (every dataset, for a spot in several).
			if($item['type'] === 'spot'){
				$makers = $this->strabo->getSpotDatasetMakers($projectid, $item['id'], $ownerPkey);
				$may = !($context->isHalted && !$context->isOwner());
				foreach($makers as $maker){
					if(!$this->auth->canEditDataset($context, (int)$maker)) $may = false;
				}
				if(!$may){
					$refused[] = ['type' => 'spot', 'id' => $item['id'], 'reason' => 'Only somebody who may change the spot\'s dataset can delete it.'];
					continue;
				}
			}
			// A dataset is its maker's to delete, as DELETE /db/dataset has it.
			if($item['type'] === 'dataset'){
				$found = $this->auth->getDatasetContext($uploaderPkey, $item['id']);
				$may = !($context->isHalted && !$context->isOwner());
				if($found !== null && (string)$found->projectId === (string)$projectid && (int)$found->effectiveOwner === $ownerPkey
						&& !$this->auth->canEditDataset($context, (int)$found->datasetCreatedBy)) $may = false;
				if(!$may){
					$refused[] = ['type' => 'dataset', 'id' => $item['id'], 'reason' => 'Only somebody who may change the dataset can delete it.'];
					continue;
				}
			}
			// Templates are part of the project itself, which is its owner's.
			if($item['type'] === 'template' && !$context->isOwner()){
				$refused[] = ['type' => 'template', 'id' => $item['id'], 'reason' => 'Only the project\'s owner can delete a template.'];
				continue;
			}
			$accepted[] = $item;
		}

		$this->strabo->clearFieldDeletions($projectid, $ownerPkey, $restored);
		$this->strabo->recordFieldDeletions($projectid, $ownerPkey, $uploaderPkey, $accepted);
		$marked = count($marks) > 0 ? $this->strabo->recordSpotDeleteMarks($projectid, $ownerPkey, $uploaderPkey, $marks) : 0;

		// Take them out now, through the normal project save (version first),
		// so the website and the next download no longer show them.
		$removed = 0;
		if(count($accepted) > 0 && isset($project->id)){
			$ids = ['report' => [], 'tag' => [], 'tag_spot' => [], 'spot' => [], 'template' => [], 'dataset' => []];
			foreach($accepted as $a) $ids[$a['type']][$a['id']] = true;
			foreach(['reports' => 'report', 'tags' => 'tag'] as $key => $type){
				foreach((isset($project->$key) && is_array($project->$key) ? $project->$key : []) as $x){
					if(!isset($x->id)) continue;
					if(isset($ids[$type][(string)$x->id])){ $removed++; continue; }
					if($type === 'tag' && isset($x->spots) && is_array($x->spots)){
						foreach($x->spots as $sp){
							if(isset($ids['tag_spot'][(string)$x->id.'/'.(is_float($sp) ? sprintf('%.0f', $sp) : (string)$sp)])) $removed++;
						}
					}
				}
			}
			$removed += $this->strabo->dropDeletedTemplates($project, $ids['template']);
			if($removed > 0){
				$isCollaborativeEdit = ($context->permissionLevel === 'edit' && !$context->isOwner());
				if ($ownerPkey !== $uploaderPkey) $this->strabo->setuserpkey($ownerPkey);
				$this->strabo->createVersion($projectid);
				foreach(['isOwner', 'isReadOnly', 'self'] as $k) unset($project->$k);
				$this->strabo->insertProject(json_encode($project), $projectid, $isCollaborativeEdit, $ownerPkey, $uploaderPkey);
				if ($ownerPkey !== $uploaderPkey) $this->strabo->setuserpkey($uploaderPkey);
			}
		}

		return [
			'recorded' => count($accepted),
			'restored' => count($restored),
			'removed' => $removed,
			'refused' => $refused,
			'marked' => $marked,
		];
	}

	/** One spot mark as ['id', 'mark', 'deleted_at'], or null when it is not valid. */
	private function cleanMark($m, $now){
		$m = (array)$m;
		$raw = $m['id'] ?? null;
		if(is_float($raw)) $id = sprintf('%.0f', $raw);
		else if(is_string($raw) || is_int($raw)) $id = (string)$raw;
		else $id = '';
		$mark = isset($m['mark']) && is_string($m['mark']) ? $m['mark'] : '';
		if(!preg_match('/^[0-9]{1,64}$/', $id) || $mark === '' || strlen($mark) > 1024 || !preg_match('#^[A-Za-z0-9:+@]+/[0-9a-f]{16}$#', $mark)) return null;
		$at = isset($m['deleted_at']) && is_numeric($m['deleted_at']) ? (int)$m['deleted_at'] : 0;
		if($at <= 0) $at = $now;
		return ['id' => $id, 'mark' => $mark, 'deleted_at' => $at];
	}

	/** One list entry as ['type', 'id', 'deleted_at'], or null when it is not valid. */
	private function cleanItem($d, $now){
		$d = (array)$d;
		$type = isset($d['type']) ? (string)$d['type'] : '';
		$raw = $d['id'] ?? null;
		if(is_float($raw)) $id = sprintf('%.0f', $raw);
		else if(is_string($raw) || is_int($raw)) $id = (string)$raw;
		else $id = '';
		if(!in_array($type, ['report', 'tag', 'tag_spot', 'spot', 'template', 'dataset'], true) || $id === '' || strlen($id) > 64) return null;
		if(($type === 'spot' || $type === 'dataset') && !preg_match('/^[0-9]{1,18}$/', $id)) return null;
		if($type === 'tag_spot' && !preg_match('#^[^/]+/[^/]+$#', $id)) return null;
		$at = isset($d['deleted_at']) && is_numeric($d['deleted_at']) ? (int)$d['deleted_at'] : 0;
		if($at <= 0) $at = $now;
		return ['type' => $type, 'id' => $id, 'deleted_at' => $at];
	}

	public function deleteAction($request) {
		header("Bad Request", true, 400);
		return ["Error" => "Bad Request."];
	}

	public function putAction($request) {
		header("Bad Request", true, 400);
		return ["Error" => "Bad Request."];
	}
}
