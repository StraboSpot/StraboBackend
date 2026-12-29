<?php
/**
 * File: RgMicro.php
 * Description: What RgProjects needs to know about StraboMicro projects: which
 *              can be added, whether others worked in one, the group's copy,
 *              and what the group's page shows. Who is on a project's member
 *              list is microsync/lib/MsGroups.php.
 *
 *              A StraboMicro project is named in strabogroups.projects by its
 *              row id (micro_projectmetadata.id), which stays the same for a
 *              synced project. Only synced projects can be in a group.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/../../microsync/lib/MsHttp.php';
require_once __DIR__ . '/../../microsync/lib/MsStore.php';
require_once __DIR__ . '/../../microsync/lib/MsGroups.php';

class RgMicro {

	const LIVE_NAME =
		"COALESCE((SELECT e.body->>'name' FROM strabomicro.micro_entities e
		            WHERE e.project_id = p.id AND e.entity_type = 'project' AND e.entity_id = p.strabo_id), p.name, '')";

	/** Synced, its first upload done, not deleted. */
	private static function readySql() {
		return "(p.sync_format = 'entity' AND p.sync_state = 'ready' AND NOT " . MsDelete::deletedSql('p') . ')';
	}

	/** project_id, name, owner_pkey, synced; null when there is no such project. */
	public static function project($db, $projectId) {
		if (!preg_match('/^[1-9]\d{0,8}$/', (string)$projectId)) {
			return null;
		}
		$p = $db->row(
			"SELECT p.id::text AS project_id, " . self::LIVE_NAME . " AS name, p.userpkey AS owner_pkey, " . self::readySql() . " AS synced
			   FROM strabomicro.micro_projectmetadata p WHERE p.id = $1 AND NOT " . MsDelete::deletedSql('p'), array((int)$projectId));
		if ($p !== null) {
			$p['owner_pkey'] = (int)$p['owner_pkey'];
			$p['synced'] = MsDb::bool($p['synced']);
		}
		return $p;
	}

	/** My projects that are in no group: project_id, name, shared (with individual collaborators), synced. */
	public static function addable($db, $me) {
		$rows = $db->rows(
			"SELECT DISTINCT ON (p.strabo_id) p.id AS project_id, " . self::LIVE_NAME . " AS name, " . self::readySql() . " AS synced,
			        EXISTS (SELECT 1 FROM strabomicro.micro_members m
			                 WHERE m.project_id = p.id AND m.role <> 'owner' AND m.state IN ('active', 'invited')) AS shared
			   FROM strabomicro.micro_projectmetadata p
			  WHERE p.userpkey = $1 AND NOT " . MsDelete::deletedSql('p') . "
			    AND NOT EXISTS (SELECT 1 FROM strabogroups.projects gp JOIN strabogroups.groups g ON g.id = gp.group_id AND g.deleted_at IS NULL
			                     WHERE gp.app = 'micro' AND gp.project_id = p.id::text)
			  ORDER BY p.strabo_id, (p.sync_format = 'entity') DESC, p.id", array((int)$me));
		foreach ($rows as &$r) {
			$r['shared'] = MsDb::bool($r['shared']);
			$r['synced'] = MsDb::bool($r['synced']);
		}
		unset($r);
		usort($rows, function ($a, $b) { return strcasecmp($a['name'], $b['name']) ?: (int)$a['project_id'] - (int)$b['project_id']; });
		return $rows;
	}

	/**
	 * Before a project goes into a group: lock it, and refuse one that is not
	 * synced or is shared with single people. (People a group put on its list
	 * do not count: add() then says that it is in a group already.)
	 */
	public static function needAddable($db, $p) {
		MsStore::lockProject($db, (int)$p['project_id']);
		if (!$p['synced']) {
			throw new RgError('not_synced', 'This StraboMicro project does not sync with StraboSpot yet. Turn on sync for it in StraboMicro first, then add it to the group.');
		}
		if ($db->val("SELECT 1 FROM strabomicro.micro_members WHERE project_id = $1 AND role <> 'owner' AND state IN ('active', 'invited') AND group_id IS NULL LIMIT 1",
			array((int)$p['project_id'])) !== null) {
			throw new RgError('shared', 'This project is shared with individual collaborators. Remove them on its Collaborators page first, then add the project to the group.');
		}
	}

	/** Has anyone but the project's owner added or changed something in it? */
	public static function othersWorked($db, $projectId) {
		return $db->val(
			"SELECT 1 FROM strabomicro.micro_changes c JOIN strabomicro.micro_projectmetadata p ON p.id = c.project_id
			  WHERE p.id = $1 AND (c.user_pkey <> p.userpkey OR c.on_behalf_of <> p.userpkey) LIMIT 1", array((int)$projectId)) !== null;
	}

	/** Copy the project to the group's owner and note where the copy came from; answers project_id, pid, name. */
	public static function copy($db, $projectId, $newOwner, $how, $group, $by) {
		require_once __DIR__ . '/../../microsync/lib/MsProjectCopy.php';
		$oldOwner = (int)$db->val("SELECT userpkey FROM strabomicro.micro_projectmetadata WHERE id = $1", array((int)$projectId));
		$made = MsProjectCopy::make($db, (int)$projectId, $newOwner);
		$db->q(
			"INSERT INTO strabogroups.project_copies (app, source_project_id, source_owner, copy_project_id, copy_owner, group_id, reason, made_by)
			 VALUES ('micro', $1, $2, $3, $4, $5, $6, $7)",
			array((string)(int)$projectId, $oldOwner, (string)$made['pid'], (int)$newOwner, (int)$group, $how, (int)$by));
		return array('project_id' => (string)$made['pid'], 'pid' => $made['pid'], 'name' => $made['name']);
	}

	/**
	 * The group's StraboMicro projects for its page: id (in the group),
	 * project_id, name, owner_pkey, project_pkey, item_count (micrographs).
	 */
	public static function rows($db, $gid) {
		return $db->rows(
			"SELECT gp.id, gp.app, gp.project_id, " . self::LIVE_NAME . " AS name, p.userpkey AS owner_pkey, p.id AS project_pkey, p.views_built_at IS NOT NULL AS built,
			        (SELECT count(*) FROM strabomicro.micro_entities e
			          WHERE e.project_id = p.id AND e.entity_type = 'micrograph' AND e.deleted_at IS NULL) AS item_count
			   FROM strabogroups.projects gp JOIN strabomicro.micro_projectmetadata p ON p.id::text = gp.project_id
			  WHERE gp.group_id = $1 AND gp.app = 'micro' AND NOT " . MsDelete::deletedSql('p'), array((int)$gid));
	}

	/**
	 * Other people's StraboMicro projects that $me is in, invited to it or
	 * through a research group, for My StraboMicro Data: id, name, role, owner
	 * (RgGroups::user), group_id and group_name (null without a group), built, micrographs, spots, changed_on.
	 */
	public static function sharedWith($db, $me) {
		$rows = $db->rows(
			"SELECT p.id, " . self::LIVE_NAME . " AS name, m.role, p.userpkey AS owner_pkey, g.id AS group_id, g.name AS group_name,
			        p.views_built_at IS NOT NULL AS built, to_char(p.uploaddate, 'Month DD, YYYY, HH:MI:SS pm TZ') AS changed_on,
			        (SELECT count(*) FROM strabomicro.micro_entities e WHERE e.project_id = p.id AND e.entity_type = 'micrograph' AND e.deleted_at IS NULL) AS micrographs,
			        (SELECT count(*) FROM strabomicro.micro_entities e WHERE e.project_id = p.id AND e.entity_type = 'spot' AND e.deleted_at IS NULL) AS spots
			   FROM strabomicro.micro_members m
			   JOIN strabomicro.micro_projectmetadata p ON p.id = m.project_id AND " . self::readySql() . "
			   LEFT JOIN strabogroups.groups g ON g.id = m.group_id AND g.deleted_at IS NULL
			  WHERE m.user_pkey = $1 AND m.state = 'active' AND m.role <> 'owner'
			  ORDER BY p.uploaddate DESC NULLS LAST, p.id DESC", array((int)$me));
		$users = RgGroups::users($db, array_column($rows, 'owner_pkey'));
		foreach ($rows as &$r) {
			$r['built'] = MsDb::bool($r['built']);
			$r['owner'] = RgGroups::user($users, (int)$r['owner_pkey']);
		}
		unset($r);
		return $rows;
	}

	const ITEM = array('dataset' => 'Dataset', 'sample' => 'Sample', 'micrograph' => 'Micrograph', 'spot' => 'Spot', 'point_count' => 'Point count');

	/** The three items changed last in each of the group's projects: project_pkey, label, saved_by, saved_on. */
	public static function recent($db, $gid) {
		$rows = $db->rows(
			"SELECT * FROM (
			   SELECT e.project_id AS project_pkey, e.entity_type, COALESCE(NULLIF(e.body->>'name', ''), NULLIF(e.body->>'label', ''), NULLIF(e.body->>'sampleID', '')) AS item,
			          COALESCE(e.updated_by, e.created_by) AS saved_by, to_char(e.updated_at AT TIME ZONE 'UTC', 'Mon DD, YYYY') AS saved_on,
			          row_number() OVER (PARTITION BY e.project_id ORDER BY e.updated_at DESC, e.entity_id) AS place
			     FROM strabomicro.micro_entities e
			     JOIN strabogroups.projects gp ON gp.app = 'micro' AND gp.project_id = e.project_id::text AND gp.group_id = $1
			    WHERE e.deleted_at IS NULL AND e.entity_type IN ('dataset', 'sample', 'micrograph', 'spot', 'point_count')
			 ) x WHERE place <= 3 ORDER BY project_pkey, place", array((int)$gid));
		foreach ($rows as &$r) {
			$r['label'] = self::ITEM[$r['entity_type']] . ($r['item'] === null ? '' : ': ' . $r['item']);
		}
		unset($r);
		return $rows;
	}
}
