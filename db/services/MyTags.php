<?php
/**
 * File: MyTags.php
 * Description: The geologic units and tags of every project an account can
 *              read (its own, then the ones shared with it), for copying them
 *              into another project (db/controllers/MyTagsController.php).
 *
 *              Definitions only: which spots, which single measurements and
 *              which other tags a tag is tied to stays out, as does the
 *              "add to every new spot" switch. Read only.
 *
 *              When asked (templates=1), each project's templates come with
 *              it, and a project that has templates but no units or tags is
 *              listed too. Definitions only here as well: which templates
 *              are switched on in the app stays out.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class MyTags
{
	/** What ties a tag to its own project. */
	const LEFT_OUT = array('spots', 'features', 'tags', 'continuousTagging');

	private $db;
	private $neodb;
	private $withTemplates = false;

	public function __construct($db, $neodb) {
		$this->db = $db;
		$this->neodb = $neodb;
	}

	/**
	 * @param bool $withTemplates each project's templates too, and the projects that have only templates
	 * @return array projects holding at least one unit or tag (or template), the account's own first, each newest first
	 */
	public function projects(int $userpkey, bool $withTemplates = false): array {
		$this->withTemplates = $withTemplates;
		$own = $this->read("MATCH (p:Project) WHERE p.userpkey = $userpkey", null);

		$shared = array();
		$rows = $this->db->get_results_prepared(
			"SELECT c.strabo_project_id AS id, c.project_owner_user_pkey AS owner, u.firstname, u.lastname
			 FROM collaborators c JOIN users u ON u.pkey = c.project_owner_user_pkey
			 WHERE c.collaborator_user_pkey = $1 AND c.accepted AND c.disabled IS FALSE",
			array($userpkey)
		);
		foreach ((array)$rows as $r) {
			// Project ids are not unique: the owner is part of the key.
			if (!ctype_digit((string)$r->id)) continue;
			$owner = (int)$r->owner;
			$shared = array_merge($shared, $this->read(
				"MATCH (p:Project) WHERE p.id = {$r->id} AND p.userpkey = $owner",
				trim($r->firstname . ' ' . $r->lastname)
			));
		}
		$newest = function ($a, $b) { return $b['modified_timestamp'] <=> $a['modified_timestamp']; };
		usort($own, $newest);
		usort($shared, $newest);
		return array_merge($own, $shared);
	}

	/** Changes whenever anything in the list does. */
	public static function version(array $projects): string {
		return md5(json_encode($projects));
	}

	private function read(string $match, ?string $ownerName): array {
		$out = array();
		$more = $this->withTemplates ? ', p.json_templates AS templates' : '';
		$rows = $this->neodb->get_results("$match RETURN p.id AS id, p.desc_project_name AS name, p.modified_timestamp AS modified, p.json_tags AS tags$more;");
		foreach ((array)$rows as $row) {
			$tags = $this->definitions($row->get('tags'));
			$templates = $this->withTemplates ? $this->templates($row->get('templates')) : null;
			if (!$tags && !$templates) continue;
			$p = array(
				'id' => $row->get('id'),
				'name' => (string)$row->get('name'),
				'modified_timestamp' => (int)$row->get('modified'),
				'isOwner' => $ownerName === null,
			);
			if ($ownerName !== null) $p['owner_name'] = $ownerName;
			$p['tags'] = $tags;
			if ($templates) $p['templates'] = $templates;
			$out[] = $p;
		}
		return $out;
	}

	/**
	 * A project's templates as the app keeps them, the definitions alone:
	 * {"measurementTemplates": [...], "notes": {"templates": [...]}, "<kind>": {"templates": [...]}}.
	 * Null when there is none.
	 */
	private function templates($json): ?array {
		$box = is_string($json) ? json_decode($json) : null;
		if (!is_object($box)) return null;
		$out = array();
		foreach (get_object_vars($box) as $key => $v) {
			if ($key === 'measurementTemplates') {
				$list = $this->templateList($v);
				if ($list) $out[$key] = $list;
			} else if (is_object($v) && isset($v->templates)) {
				$list = $this->templateList($v->templates);
				if ($list) $out[$key] = array('templates' => $list);
			}
		}
		return $out ? $out : null;
	}

	private function templateList($list): array {
		$out = array();
		if (!is_array($list)) return $out;
		foreach ($list as $t) if (is_object($t) && isset($t->id)) $out[] = $t;
		return $out;
	}

	private function definitions($json): array {
		$tags = is_string($json) ? json_decode($json) : null;
		$out = array();
		if (!is_array($tags)) return $out;
		foreach ($tags as $t) {
			if (!is_object($t) || !isset($t->id)) continue;
			foreach (self::LEFT_OUT as $k) unset($t->$k);
			$out[] = $t;
		}
		return $out;
	}
}
