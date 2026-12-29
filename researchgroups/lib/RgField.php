<?php
/**
 * File: RgField.php
 * Description: StraboField projects in a Research Group.
 *
 *              The group fills in the project's collaborator list
 *              (public.collaborators), which is all the StraboField API, the
 *              apps and the website look at. refresh() is the one place that
 *              does so: it works out who should be on the list and makes it
 *              so, inside the transaction of the change that caused it.
 *
 *                - A project is named "<owner's pkey>-<project id>" (key()):
 *                  StraboField project ids are unique per account only.
 *                - Rows it writes carry group_id. When the group's access
 *                  ends, the row is left as Delete on the Collaborators page
 *                  leaves it (not accepted, disabled): the person's app must
 *                  not be able to upload the project as their own.
 *                - Levels: Viewer = readonly, everyone else = edit. In
 *                  StraboField only the maker of a dataset changes it, so
 *                  Editor and Contributor are the same there.
 *                - One person can work in one project of an id only (the API
 *                  finds a project by its id and the person). Someone who owns
 *                  a project with the same id, or works in another person's,
 *                  is left out; leftOut() names them for the group's page.
 *                - Guests let in from StraboField Lite are the one exception to
 *                  "a group or single collaborators, never both": they are in
 *                  that one project only. One who joins the group becomes an
 *                  ordinary member of it here.
 *                - While a project is in a group its people are managed on the
 *                  group's page. The other ways ask groupOf() and refuse.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/../../microsync/lib/MsDb.php';

class RgField {

	const TAKE_OUT_FIRST = 'Take it out of the group first, on the group\'s page (My Research Groups).';

	// ------------------------------------------------------------ the name

	public static function key($owner, $pid) {
		return (int)$owner . '-' . (int)$pid;
	}

	/** array(owner pkey, project id) as integers, or null when $key is not a name of this kind. */
	public static function split($key) {
		return preg_match('/^([1-9]\d{0,8})-([1-9]\d{0,17})$/', (string)$key, $m) ? array((int)$m[1], (int)$m[2]) : null;
	}

	/** The site's Neo4j connection. */
	public static function neo() {
		if (!isset($GLOBALS['neodb'])) {
			global $neousername, $neopassword, $neohost, $neoport, $neomode;
			require_once __DIR__ . '/../../strabo_db_neo4j.php';
			$GLOBALS['neodb'] = new StraboDbNeo4j($neousername, $neopassword, $neohost, $neoport, $neomode);
		}
		return $GLOBALS['neodb'];
	}

	private static function neoRows($cypher) {
		$rows = self::neo()->get_results($cypher);
		return $rows ? $rows : array();
	}

	// ----------------------------------------------------------- questions

	/** The research group this account's project is in (id, name, owner_pkey), or null. $db: MsDb or the site's wrapper. */
	public static function groupOf($db, $owner, $pid) {
		$db = $db instanceof MsDb ? $db : new MsDb($db);
		$g = $db->row(
			"SELECT g.id, g.name,
			        (SELECT o.user_pkey FROM strabogroups.members o WHERE o.group_id = g.id AND o.role = 'owner' AND o.state = 'active') AS owner_pkey
			   FROM strabogroups.projects gp
			   JOIN strabogroups.groups g ON g.id = gp.group_id AND g.deleted_at IS NULL
			  WHERE gp.app = 'field' AND gp.project_id = $1", array(self::key($owner, $pid)));
		return $g === null ? null : array('id' => (int)$g['id'], 'name' => $g['name'], 'owner_pkey' => (int)$g['owner_pkey']);
	}

	/** The group of each of my projects, and of each I am in through a group: key => id, name. For My StraboField Data. */
	public static function groupsOfMine($db, $me) {
		$out = array();
		foreach ($db->rows(
			"SELECT gp.project_id, g.id, g.name FROM strabogroups.projects gp
			   JOIN strabogroups.groups g ON g.id = gp.group_id AND g.deleted_at IS NULL
			  WHERE gp.app = 'field' AND (gp.project_id LIKE $1 OR gp.project_id IN (
			        SELECT c.project_owner_user_pkey || '-' || c.strabo_project_id FROM public.collaborators c
			         WHERE c.collaborator_user_pkey = $2 AND c.group_id IS NOT NULL))", array((int)$me . '-%', (int)$me)) as $r) {
			$out[$r['project_id']] = array('id' => (int)$r['id'], 'name' => $r['name']);
		}
		return $out;
	}

	/** A sentence for the pages and the API that cannot do $what to a project in a group; '' when it is in none. */
	public static function refusal($db, $owner, $pid, $then = self::TAKE_OUT_FIRST) {
		$g = self::groupOf($db, $owner, $pid);
		return $g === null ? '' : 'This project is in the research group "' . $g['name'] . '". ' . $then;
	}

	/** project_id (the key), name, owner_pkey; null when there is no such project. */
	public static function project($key) {
		$k = self::split($key);
		if ($k === null) {
			return null;
		}
		$rows = self::neoRows("MATCH (p:Project) WHERE p.id = {$k[1]} AND p.userpkey = {$k[0]} RETURN p.desc_project_name AS name LIMIT 1");
		return count($rows) === 0 ? null : array('project_id' => self::key($k[0], $k[1]), 'name' => (string)$rows[0]->get('name'), 'owner_pkey' => $k[0]);
	}

	/** May this person add StraboField projects? The list of the website's Invite Collaborators, until StraboField opens (its own switch). */
	public static function mayAdd($me) {
		require_once __DIR__ . '/RgPilot.php';
		require_once __DIR__ . '/../../db/services/ProjectGuests.php';
		return RgPilot::fieldIsOpen() || ProjectGuests::ownerMay((int)$me);
	}

	/** Rows of single people on the list: live or waiting, not through a group, and not a guest. Needs alias c. */
	const BY_HAND =
		"(c.group_id IS NULL AND (c.accepted OR NOT c.disabled) AND NOT (c.accepted AND NOT c.disabled AND EXISTS (
		    SELECT 1 FROM public.project_guests pg WHERE pg.strabo_project_id = c.strabo_project_id
		       AND pg.project_owner_user_pkey = c.project_owner_user_pkey AND pg.joined_user_pkey = c.collaborator_user_pkey)))";

	/** My projects that are in no group: project_id (the key), name, shared (with single collaborators). */
	public static function addable($db, $me) {
		$me = (int)$me;
		if (!self::mayAdd($me)) {
			return array();
		}
		$in = array_flip(array_column($db->rows(
			"SELECT gp.project_id FROM strabogroups.projects gp JOIN strabogroups.groups g ON g.id = gp.group_id AND g.deleted_at IS NULL
			  WHERE gp.app = 'field' AND gp.project_id LIKE $1", array($me . '-%')), 'project_id'));
		$shared = array_flip(array_column($db->rows(
			"SELECT DISTINCT c.strabo_project_id AS pid FROM public.collaborators c WHERE c.project_owner_user_pkey = $1 AND " . self::BY_HAND, array($me)), 'pid'));
		$out = array();
		foreach (self::neoRows("MATCH (p:Project) WHERE p.userpkey = $me RETURN DISTINCT p.id AS id, p.desc_project_name AS name") as $r) {
			$key = self::key($me, $r->get('id'));
			if (self::split($key) === null || isset($in[$key])) {
				continue;
			}
			$out[$key] = array('project_id' => $key, 'name' => (string)$r->get('name'), 'shared' => isset($shared[(string)(int)$r->get('id')]));
		}
		$out = array_values($out);
		usort($out, function ($a, $b) { return strcasecmp($a['name'], $b['name']) ?: strcmp($a['project_id'], $b['project_id']); });
		return $out;
	}

	/**
	 * Before a project goes into a group: refuse one shared with single people,
	 * and one whose id the group already holds from someone else (two copies of
	 * one class project, say): nobody could work in both.
	 */
	public static function needAddable($db, $me, $gid, $p) {
		list($owner, $pid) = self::split($p['project_id']);
		if (!self::mayAdd($me)) {
			throw new RgError('forbidden', 'Sharing StraboField projects is not available for your account yet.');
		}
		self::lock($db, $pid);
		if ($db->val("SELECT 1 FROM public.collaborators c WHERE c.strabo_project_id = $1 AND c.project_owner_user_pkey = $2 AND " . self::BY_HAND . " LIMIT 1",
			array((string)$pid, $owner)) !== null) {
			throw new RgError('shared', 'This project is shared with individual collaborators. Remove them on its Collaborators page first, then add the project to the group.');
		}
		if ($db->val("SELECT 1 FROM strabogroups.projects WHERE group_id = $1 AND app = 'field' AND project_id LIKE $2 AND project_id <> $3 LIMIT 1",
			array((int)$gid, '%-' . $pid, $p['project_id'])) !== null) {
			throw new RgError('same_id', 'The group already has another person\'s copy of this same project, and the app cannot hold both. Use Copy Project on My StraboField Data first, then add the copy.');
		}
	}

	/** Has anyone but the project's owner made a dataset in it? */
	public static function othersWorked($key) {
		$k = self::split($key);
		return $k !== null && (int)self::neo()->get_var(
			"MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset) WHERE p.id = {$k[1]} AND p.userpkey = {$k[0]} AND d.created_by <> {$k[0]} RETURN count(d)") > 0;
	}

	/** Can anyone but the project's owner change it through the group now? They may have work on a device that the server has not seen. */
	public static function othersCanEdit($db, $key) {
		$k = self::split($key);
		return $k !== null && $db->val("SELECT 1 FROM public.collaborators WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2
			   AND group_id IS NOT NULL AND accepted AND NOT disabled AND collaboration_level <> 'readonly' LIMIT 1", array((string)$k[1], $k[0])) !== null;
	}

	// ------------------------------------------------------------ the list

	/** One change at a time for all projects of an id: whether someone may be on one list depends on the others. */
	private static function lock($db, $pid) {
		$db->q("SELECT pg_advisory_xact_lock(7502, hashtext($1))", array((string)$pid));
	}

	/** Active people of the project's group but its owner: user pkey => level, group_id. */
	private static function people($db, $key, $owner) {
		$out = array();
		foreach ($db->rows(
			"SELECT m.user_pkey, g.id AS group_id,
			        CASE WHEN m.role IN ('owner', 'manager') THEN 'editor' ELSE COALESCE(NULLIF(a.access, 'default'), m.role) END AS level
			   FROM strabogroups.projects gp
			   JOIN strabogroups.groups g ON g.id = gp.group_id AND g.deleted_at IS NULL
			   JOIN strabogroups.members m ON m.group_id = g.id AND m.state = 'active'
			   JOIN public.users u ON u.pkey = m.user_pkey AND u.deleted = false
			   LEFT JOIN strabogroups.project_access a ON a.group_project_id = gp.id AND a.user_pkey = m.user_pkey
			  WHERE gp.app = 'field' AND gp.project_id = $1 AND m.user_pkey <> $2", array($key, $owner)) as $r) {
			$out[(int)$r['user_pkey']] = array('level' => $r['level'], 'group_id' => (int)$r['group_id']);
		}
		return $out;
	}

	/** Of these people, those who own a project with this id or work in another account's: pkey => true. */
	private static function busy($db, $owner, $pid, $pkeys) {
		$pkeys = array_map('intval', $pkeys);
		if (count($pkeys) === 0) {
			return array();
		}
		$out = array();
		foreach (self::neoRows("MATCH (p:Project) WHERE p.id = $pid AND p.userpkey IN [" . implode(',', $pkeys) . "] RETURN DISTINCT p.userpkey AS u") as $r) {
			$out[(int)$r->get('u')] = true;
		}
		foreach ($db->rows(
			"SELECT DISTINCT collaborator_user_pkey AS u FROM public.collaborators
			  WHERE strabo_project_id = $1 AND project_owner_user_pkey <> $2 AND accepted AND collaborator_user_pkey = ANY($3::int[])",
			array((string)$pid, $owner, '{' . implode(',', $pkeys) . '}')) as $r) {
			$out[(int)$r['u']] = true;
		}
		return $out;
	}

	private static function rowsOf($db, $owner, $pid) {
		$out = array();
		foreach ($db->rows("SELECT collaborator_user_pkey AS u, collaboration_level AS level, accepted AND NOT disabled AS live, group_id
			  FROM public.collaborators WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2", array((string)$pid, $owner)) as $r) {
			$out[(int)$r['u']] = array('level' => $r['level'], 'live' => MsDb::bool($r['live']), 'group_id' => $r['group_id'] === null ? null : (int)$r['group_id']);
		}
		return $out;
	}

	/** The people a change is needed for: array(put => pkey => level, group_id; end => pkeys). */
	public static function difference($db, $key) {
		$k = self::split($key);
		if ($k === null) {
			return array('put' => array(), 'end' => array());
		}
		list($owner, $pid) = $k;
		$people = self::people($db, $key, $owner);
		$have = self::rowsOf($db, $owner, $pid);
		$want = array_filter($people, function ($p) { return in_array($p['level'], array('editor', 'contributor', 'viewer'), true); });
		$busy = self::busy($db, $owner, $pid, array_keys($want));
		$put = array();
		foreach ($want as $pkey => $w) {
			$want[$pkey]['level'] = $w['level'] === 'viewer' ? 'readonly' : 'edit';
			$h = isset($have[$pkey]) ? $have[$pkey] : null;
			if (isset($busy[$pkey])) {
				unset($want[$pkey]);
			} elseif ($h === null || !$h['live'] || $h['level'] !== $want[$pkey]['level'] || $h['group_id'] !== $w['group_id']) {
				$put[$pkey] = $want[$pkey];
			}
		}
		$end = array();
		foreach ($have as $pkey => $h) {
			// (Also a guest who is in the group, but was given No access to this project)
			if (!isset($want[$pkey]) && ($h['group_id'] !== null || ($h['live'] && isset($people[$pkey]) && !isset($busy[$pkey])))) {
				$end[] = $pkey;
			}
		}
		return array('put' => $put, 'end' => $end);
	}

	/** Make the project's list match its group. Needs the caller's transaction. Answers the number of people changed. */
	public static function refresh($db, $key) {
		if (!$db->inTransaction()) {
			throw new Exception('RgField::refresh needs a transaction');
		}
		$k = self::split($key);
		if ($k === null) {
			return 0;
		}
		list($owner, $pid) = $k;
		self::lock($db, $pid);
		$d = self::difference($db, $key);
		foreach ($d['put'] as $pkey => $w) {
			$db->q(
				"INSERT INTO public.collaborators AS o (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level,
				                                        accepted, accepted_date, disabled, uuid, group_id)
				 VALUES ($1, $2, $3, $4, true, now(), false, $5, $6)
				 ON CONFLICT (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey) DO UPDATE
				    SET collaboration_level = EXCLUDED.collaboration_level, group_id = EXCLUDED.group_id,
				        accepted_date = CASE WHEN o.accepted THEN o.accepted_date ELSE now() END, accepted = true, disabled = false",
				array((string)$pid, $owner, $pkey, $w['level'], self::uuid4(), $w['group_id']));
		}
		foreach ($d['end'] as $pkey) {
			self::endRow($db, $owner, $pid, $pkey);
		}
		return count($d['put']) + count($d['end']);
	}

	private static function endRow($db, $owner, $pid, $pkey) {
		$db->q(
			"UPDATE public.collaborators SET accepted = false, disabled = true, collaboration_level = 'readonly', group_id = NULL
			  WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 AND collaborator_user_pkey = $3", array((string)$pid, $owner, (int)$pkey));
	}

	/** The group's StraboField projects (their keys), always in the same order. */
	public static function projectsOf($db, $gid) {
		return array_column($db->rows("SELECT project_id FROM strabogroups.projects WHERE group_id = $1 AND app = 'field'
			  ORDER BY split_part(project_id, '-', 2), project_id", array((int)$gid)), 'project_id');
	}

	public static function refreshGroup($db, $gid) {
		foreach (self::projectsOf($db, $gid) as $key) {
			self::refresh($db, $key);
		}
	}

	/**
	 * For the group's page: put right what changed outside the group, such as
	 * someone deleting their own copy of a project. Never throws.
	 */
	public static function catchUp($db, $gid) {
		foreach (self::projectsOf($db, $gid) as $key) {
			try {
				$d = self::difference($db, $key);
				if (count($d['put']) + count($d['end']) > 0) {
					$db->begin();
					self::refresh($db, $key);
					$db->commit();
				}
			} catch (Throwable $e) {
				$db->rollback();
				error_log("research group $gid, StraboField project $key: " . $e->getMessage());
			}
		}
	}

	/** People of the group who cannot be in this project because they have, or work in, another one with its id: pkeys. */
	public static function leftOut($db, $key) {
		list($owner, $pid) = self::split($key);
		$people = array_filter(self::people($db, $key, $owner), function ($p) { return $p['level'] !== 'none'; });
		return array_keys(self::busy($db, $owner, $pid, array_keys($people)));
	}

	/** Compare every list with its group (the check tool and the tests): one line per difference. */
	public static function check($db) {
		$keys = array_unique(array_merge(
			array_column($db->rows("SELECT DISTINCT project_owner_user_pkey || '-' || strabo_project_id AS k FROM public.collaborators WHERE group_id IS NOT NULL"), 'k'),
			array_column($db->rows("SELECT project_id AS k FROM strabogroups.projects WHERE app = 'field'"), 'k')));
		sort($keys);
		$out = array();
		foreach ($keys as $key) {
			$d = self::difference($db, $key);
			foreach ($d['put'] as $pkey => $w) {
				$out[] = array('key' => $key, 'user' => $pkey, 'text' => "project $key: person $pkey should be " . $w['level'] . ' through group ' . $w['group_id']);
			}
			foreach ($d['end'] as $pkey) {
				$out[] = array('key' => $key, 'user' => $pkey, 'text' => "project $key: person $pkey should no longer be on the list");
			}
		}
		return $out;
	}

	// -------------------------------------------------------------- guests

	/** Guests in the project who are not in through the group: user pkey => 'edit' or 'readonly'. */
	public static function guests($db, $key) {
		list($owner, $pid) = self::split($key);
		$out = array();
		foreach ($db->rows("SELECT c.collaborator_user_pkey AS u, c.collaboration_level AS level FROM public.collaborators c
			  WHERE c.strabo_project_id = $1 AND c.project_owner_user_pkey = $2 AND c.group_id IS NULL AND c.accepted AND NOT c.disabled ORDER BY c.pkey",
			array((string)$pid, $owner)) as $r) {
			$out[(int)$r['u']] = $r['level'] === 'edit' ? 'edit' : 'readonly';
		}
		return $out;
	}

	/** Take a guest out of the project. Inside the caller's transaction; false when that person is no guest here. */
	public static function removeGuest($db, $key, $pkey) {
		list($owner, $pid) = self::split($key);
		self::lock($db, $pid);
		if (!isset(self::guests($db, $key)[(int)$pkey])) {
			return false;
		}
		self::endRow($db, $owner, $pid, $pkey);
		return true;
	}

	// ---------------------------------------------------------- for pages

	/** The group's StraboField projects for its page; item_count = datasets, project_pkey = its id in strabogroups.projects. */
	public static function rows($db, $gid) {
		$out = array();
		foreach ($db->rows("SELECT id, app, project_id FROM strabogroups.projects WHERE group_id = $1 AND app = 'field'", array((int)$gid)) as $r) {
			$k = self::split($r['project_id']);
			$n = $k === null ? array() : self::neoRows("MATCH (p:Project) WHERE p.id = {$k[1]} AND p.userpkey = {$k[0]}
				OPTIONAL MATCH (p)-[:HAS_DATASET]->(d:Dataset) RETURN p.desc_project_name AS name, count(DISTINCT d) AS n LIMIT 1");
			if (count($n) > 0) {
				$out[] = $r + array('name' => (string)$n[0]->get('name'), 'owner_pkey' => $k[0], 'project_pkey' => (int)$r['id'], 'item_count' => (int)$n[0]->get('n'));
			}
		}
		return $out;
	}

	/** The three datasets changed last in one project: label, saved_by, saved_on. */
	public static function recent($key) {
		list($owner, $pid) = self::split($key);
		$out = array();
		foreach (self::neoRows("MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset) WHERE p.id = $pid AND p.userpkey = $owner
			WITH DISTINCT d RETURN d.name AS name, d.created_by AS who, d.modified_timestamp AS t ORDER BY coalesce(d.modified_timestamp, 0) DESC, d.id LIMIT 3") as $r) {
			$t = $r->get('t');
			$name = trim((string)$r->get('name'));
			$out[] = array('label' => 'Dataset' . ($name === '' ? '' : ': ' . $name), 'saved_by' => (int)($r->get('who') ?: $owner),
				'saved_on' => is_numeric($t) && $t > 0 ? gmdate('M d, Y', (int)($t / 1000)) : '');
		}
		return $out;
	}

	private static function uuid4() {
		$b = random_bytes(16);
		$b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
		$b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
	}
}
