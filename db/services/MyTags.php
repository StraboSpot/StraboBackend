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

	public function __construct($db, $neodb) {
		$this->db = $db;
		$this->neodb = $neodb;
	}

	/**
	 * @return array projects holding at least one unit or tag, the account's own first, each newest first
	 */
	public function projects(int $userpkey): array {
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
		$rows = $this->neodb->get_results("$match RETURN p.id AS id, p.desc_project_name AS name, p.modified_timestamp AS modified, p.json_tags AS tags;");
		foreach ((array)$rows as $row) {
			$tags = $this->definitions($row->get('tags'));
			if (!$tags) continue;
			$p = array(
				'id' => $row->get('id'),
				'name' => (string)$row->get('name'),
				'modified_timestamp' => (int)$row->get('modified'),
				'isOwner' => $ownerName === null,
			);
			if ($ownerName !== null) $p['owner_name'] = $ownerName;
			$p['tags'] = $tags;
			$out[] = $p;
		}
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
