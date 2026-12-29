<?php
/**
 * File: ExpProjectCopy.php
 * Description: The group's copy of a StraboExperimental project. When a
 *              member's project leaves a research group and the group keeps
 *              it, the group's owner gets a full copy (RgProjects::takeAway
 *              decides when). The copy:
 *                - holds every experiment as it is now, with who entered and
 *                  who last saved it, and each section's last saver
 *                - links to the same samples: no sample is made or changed
 *                - names the same uploaded files (they are not stored twice)
 *                - is private, has no DOI and starts its own versions
 *              make() only writes, inside the caller's transaction, and throws
 *              when anything fails, so the caller can undo the whole step.
 *              finish() does what follows the commit (keywords, search).
 *              Where a copy comes from is kept in strabogroups.project_copies;
 *              origin() words it for the pages.
 *
 * @package    StraboExperimental
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 */

require_once __DIR__ . '/../../microsync/lib/MsDb.php';

class ExpProjectCopy {

	/** Tests only: fail after the copy is written, to prove that all of it is undone. */
	public static $failForTest = false;

	/**
	 * Copy the project to $newOwner. $how: left, removed, account, taken_out
	 * (its owner took it out) or released (the group's owner did). Answers
	 * array(uuid, pkey, name, count). Needs an open transaction.
	 */
	public static function make($db, $projectUuid, $newOwner, $how, $group, $by) {
		if (!$db->inTransaction()) {
			throw new Exception('ExpProjectCopy::make needs a transaction');
		}
		$newOwner = (int)$newOwner;
		// Locked, so that no experiment is added to it meanwhile
		$p = $db->row("SELECT pkey, userpkey, name, notes FROM straboexp.project WHERE uuid = $1 FOR UPDATE", array((string)$projectUuid));
		if ($p === null) {
			throw new Exception("no project $projectUuid to copy");
		}
		$oldOwner = (int)$p['userpkey'];
		$uuid = $db->val("SELECT gen_random_uuid()::text");
		$pkey = (int)$db->val(
			"INSERT INTO straboexp.project (pkey, userpkey, uuid, name, notes, ispublic, keywords)
			 SELECT nextval('straboexp.project_pkey_seq'), $2, $3, name, notes, false, keywords FROM straboexp.project WHERE pkey = $1 RETURNING pkey",
			array($p['pkey'], $newOwner, $uuid));

		$count = 0;
		foreach ($db->rows("SELECT pkey, json, created_by FROM straboexp.experiment WHERE project_pkey = $1 ORDER BY pkey FOR UPDATE", array($p['pkey'])) as $e) {
			$count++;
			$old = (int)$e['pkey'];
			$newUuid = $db->val("SELECT gen_random_uuid()::text");
			$sample = $db->row("SELECT pkey, strabo_id, json, COALESCE(sample_owner, userpkey) AS owner FROM straboexp.sample WHERE experiment_pkey = $1", array($old));
			$owner = $sample === null ? null : (int)$sample['owner'];
			// created_by empty = the project's owner: in the copy that is someone else, so it is filled in
			$new = (int)$db->val(
				"INSERT INTO straboexp.experiment (pkey, project_pkey, userpkey, id, created_timestamp, modified_timestamp, json, uuid, created_by, modified_by, section_meta)
				 SELECT nextval('straboexp.experiment_pkey_seq'), $2, $3, id, created_timestamp, modified_timestamp, $4, $5,
				        COALESCE(created_by, userpkey), COALESCE(modified_by, created_by, userpkey), section_meta
				   FROM straboexp.experiment WHERE pkey = $1 RETURNING pkey",
				array($old, $pkey, $newOwner, $sample === null ? $e['json'] : self::ownerNamed($e['json'], true, $owner, $newOwner), $newUuid));
			if ($sample === null) {
				continue;
			}
			$newSample = self::copyRows($db, 'sample', 'pkey', $sample['pkey'], array(
				'experiment_pkey' => $new, 'userpkey' => $newOwner, 'sample_owner' => $owner === $newOwner ? null : $owner,
				'json' => self::ownerNamed($sample['json'], false, $owner, $newOwner)));
			foreach (array('sample_composition', 'sample_parameter', 'document') as $table) {
				self::copyRows($db, $table, 'sample_pkey', $sample['pkey'], array('sample_pkey' => $newSample, 'userpkey' => $newOwner));
			}
			// The link, and nothing in the sample itself. A sample that no longer exists has none.
			$db->q(
				"INSERT INTO strabosamples.sample_subsystem_links (sample_id, sample_userpkey, subsystem, reference_id, reference_userpkey, reference_metadata)
				 SELECT s.id, s.userpkey, 'experimental', $3, $4, $5 FROM strabosamples.samples s WHERE s.id = $1 AND s.userpkey = $2",
				array($sample['strabo_id'], $owner, (string)$new, $newOwner, json_encode(array(
					'experiment_pkey' => $new,
					'experiment_id'   => $db->val("SELECT id FROM straboexp.experiment WHERE pkey = $1", array($new)),
					'experiment_uuid' => $newUuid,
					'project_pkey'    => $pkey,
					'project_uuid'    => $uuid,
				))));
		}

		$db->q(
			"INSERT INTO strabogroups.project_copies (app, source_project_id, source_owner, copy_project_id, copy_owner, group_id, reason, made_by)
			 VALUES ('experimental', $1, $2, $3, $4, $5, $6, $7)",
			array((string)$projectUuid, $oldOwner, $uuid, $newOwner, (int)$group, $how, (int)$by));
		if (self::$failForTest) {
			throw new Exception('copy failed on purpose (test)');
		}
		return array('uuid' => $uuid, 'pkey' => $pkey, 'name' => $p['name'], 'count' => $count);
	}

	/** After the commit: search keywords and the search index. $site is the site's $db wrapper. Never throws. */
	public static function finish($site, $copies) {
		foreach ((array)$copies as $c) {
			try {
				require_once __DIR__ . '/../api/update_keywords.php';
				updateExpProjectKeywords($site, $c['pkey']);
				require_once __DIR__ . '/../../searchdb/sync/StraboSearchSync.php';
				StraboSearchSync::touchExpProject($site, $c['pkey']);
			} catch (\Throwable $e) {
				error_log('group copy ' . $c['uuid'] . ': ' . $e->getMessage());
			}
		}
	}

	/**
	 * For each of these projects that is a group's copy: one sentence, such as
	 * "Group copy of Maria Lopez's project, made Dec 15, 2026 when Maria Lopez
	 * left the group". uuid => text. A copy of a copy names both. Also for the
	 * copies of other applications' projects ($app).
	 */
	public static function origins($db, $uuids, $app = 'experimental') {
		$uuids = array_values(array_filter(array_map('strval', (array)$uuids), function ($u) { return preg_match('/^[0-9a-fA-F-]{1,64}$/', $u); }));
		if (count($uuids) === 0) {
			return array();
		}
		$out = array();
		foreach ($db->rows(
			"SELECT c.copy_project_id, c.source_project_id, c.reason, to_char(c.made_at, 'Mon DD, YYYY') AS made_on,
			        COALESCE(NULLIF(btrim(concat_ws(' ', u.firstname, u.lastname)), ''), 'a former member') AS who
			   FROM strabogroups.project_copies c LEFT JOIN public.users u ON u.pkey = c.source_owner
			  WHERE c.app = $2 AND c.copy_project_id = ANY($1::varchar[])", array('{' . implode(',', $uuids) . '}', $app)) as $r) {
			$text = 'Group copy of ' . $r['who'] . "'s project, made " . $r['made_on'] . ' when '
				. (in_array($r['reason'], array('taken_out', 'released'), true) ? 'the project was taken out of the group' : $r['who'] . ' left the group');
			$before = self::origins($db, array($r['source_project_id']), $app);
			$out[$r['copy_project_id']] = $text . (count($before) > 0 ? '. That project was itself a g' . substr(reset($before), 1) : '');
		}
		return $out;
	}

	/** origins() for one project, '' when it is not a copy. $site is the site's $db wrapper. */
	public static function origin($site, $uuid) {
		$o = self::origins(new MsDb($site), array($uuid));
		return count($o) > 0 ? reset($o) : '';
	}

	/**
	 * The group's copy of a project that $user can open, for someone who had
	 * the original open: array(pkey, name) or null.
	 */
	public static function reachableCopy($site, $user, $sourceUuid) {
		$db = new MsDb($site);
		foreach ($db->rows(
			"SELECT p.pkey, p.uuid, p.name, p.userpkey FROM strabogroups.project_copies c
			   JOIN straboexp.project p ON p.uuid = c.copy_project_id
			  WHERE c.app = 'experimental' AND c.source_project_id = $1 ORDER BY c.id DESC", array((string)$sourceUuid)) as $p) {
			if ((int)$p['userpkey'] === (int)$user || RgProjects::level($db, (int)$user, 'experimental', $p['uuid']) !== null) {
				return array('pkey' => (int)$p['pkey'], 'name' => $p['name']);
			}
		}
		return null;
	}

	/**
	 * The document with the sample's owner named as the copy needs it: not at
	 * all when that is the copy's owner. $whole: the experiment's document
	 * (sample inside); else the sample's own.
	 */
	private static function ownerNamed($json, $whole, $owner, $newOwner) {
		$doc = json_decode((string)$json);
		$sample = $whole ? (is_object($doc) && isset($doc->sample) ? $doc->sample : null) : $doc;
		if (!is_object($sample)) {
			return $json;
		}
		if ($owner === $newOwner) {
			unset($sample->strabo_owner);
		} else {
			$sample->strabo_owner = $owner;
		}
		$text = json_encode($doc, JSON_PRESERVE_ZERO_FRACTION);
		if ($text === false) {
			throw new Exception('an experiment could not be written: ' . json_last_error_msg());
		}
		return $text;
	}

	/** Copy the rows of a straboexp table where $key = $value, with $set in place of those columns; answers the last new pkey. */
	private static function copyRows($db, $table, $key, $value, $set) {
		static $columns = array();
		if (!isset($columns[$table])) {
			$columns[$table] = array_column($db->rows(
				"SELECT column_name FROM information_schema.columns WHERE table_schema = 'straboexp' AND table_name = $1 AND column_name <> 'pkey' ORDER BY ordinal_position",
				array($table)), 'column_name');
		}
		$params = array($value);
		$take = array();
		foreach ($columns[$table] as $c) {
			if (array_key_exists($c, $set)) {
				$params[] = $set[$c];
				$take[] = '$' . count($params);
			} else {
				$take[] = '"' . $c . '"';
			}
		}
		$rows = $db->rows("INSERT INTO straboexp.$table (\"" . implode('", "', $columns[$table]) . "\") SELECT " . implode(', ', $take)
			. " FROM straboexp.$table WHERE $key = $1 ORDER BY pkey RETURNING pkey", $params);
		return count($rows) > 0 ? (int)end($rows)['pkey'] : null;
	}
}
