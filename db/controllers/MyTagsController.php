<?php
/**
 * File: MyTagsController.php
 * Description: The geologic units and tags of all the account's projects.
 *
 *   GET /db/myTags
 *   200 {"version": "<32 characters>", "projects": [
 *         {"id": 1234, "name": "Flint Hills", "modified_timestamp": 1765000000000,
 *          "isOwner": true, "tags": [{"id": ..., "type": "geologic_unit", "name": ..., ...}]},
 *         {"id": 5678, ..., "isOwner": false, "owner_name": "Pat Doe", "tags": [...]}]}
 *
 *   GET /db/myTags?version=<the version held>
 *   200 {"version": "<the same>", "unchanged": true}     when nothing changed since
 *
 *   GET /db/myTags?templates=1[&version=...]
 *   The same, each project with its templates when it has any:
 *     "templates": {"measurementTemplates": [{"id":..,"name":..,"values":{..}}],
 *                   "notes": {"templates": [...]}, ...}
 *   and the projects that have templates but no units or tags (their "tags" is []).
 *   The version is of what is asked for: it differs with and without templates.
 *
 * The account's own projects, then the ones shared with it; a project without
 * units and tags is left out. A tag comes as its project stores it, without
 * its spots, features and tags lists and without continuousTagging.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once(__DIR__ . '/../services/MyTags.php');

class MyTagsController extends MyController
{
	public function getAction($request) {
		if (isset($request->url_elements[2]) && $request->url_elements[2] !== '') return $this->refuse();

		$templates = ($request->parameters['templates'] ?? '') === '1';
		$projects = (new MyTags($this->strabo->db, $this->strabo->neodb))->projects((int)$this->strabo->userpkey, $templates);
		$version = MyTags::version($projects);

		$held = $request->parameters['version'] ?? '';
		if (is_string($held) && $held === $version) return array('version' => $version, 'unchanged' => true);
		return array('version' => $version, 'projects' => $projects);
	}

	public function postAction($request) { return $this->refuse(); }
	public function deleteAction($request) { return $this->refuse(); }
	public function optionsAction($request) { return $this->refuse(); }
	public function copyAction($request) { return $this->refuse(); }

	private function refuse() {
		header("Bad Request", true, 400);
		return array("Error" => "Bad Request.");
	}
}
