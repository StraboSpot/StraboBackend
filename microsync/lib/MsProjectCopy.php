<?php
/**
 * File: MsProjectCopy.php
 * Description: A copy of a synced StraboMicro project, made on the server,
 *              owned by someone else (or by the same person). Research groups
 *              use it to keep a copy when a project leaves
 *              (researchgroups/lib/RgProjects.php).
 *
 *              The copy is a project of its own from then on:
 *                - a new project id, private, no members but its new owner,
 *                  no join link, no chat, no changes waiting for review;
 *                - every item with who made it and who changed it last, so a
 *                  Contributor can go on with what they added;
 *                - the whole history (who changed what, the project as of a
 *                  date), and deleted items, so they can still be restored;
 *                - every image and file. They are hard links to the
 *                  original's (their names are their content's hash and they
 *                  are never written to again), so they take no extra room;
 *                  deleting either project leaves the other's in place.
 *
 *              Item ids stay as they are: they only have to be unique inside
 *              a project. Two are replaced, everywhere they are named: the
 *              project's own id (a person can be in only one project with an
 *              id), and the id of any sample the new owner already has in
 *              StraboSamples. The worker writes a project's samples into its
 *              owner's StraboSamples, and that must never overwrite a sample
 *              of theirs.
 *
 *              Changes the old owner made to a sample in StraboSamples live
 *              only there and are laid over the project when it is read; the
 *              copy gets them as a change of its own, by the old owner.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/MsHttp.php';
require_once __DIR__ . '/MsDb.php';
require_once __DIR__ . '/MsModel.php';
require_once __DIR__ . '/MsStore.php';
require_once __DIR__ . '/MsWorker.php';

class MsProjectCopy {

	/** Tests only: fail after the copy is written, to prove that all of it is undone. */
	public static $failForTest = false;

	/** Folders made in this request whose transaction may still fail. */
	private static $folders = array();

	/**
	 * Copy project $pid to $newOwner. Answers array(pid, strabo_id, name).
	 * Needs an open transaction. If that is rolled back, call undoFiles();
	 * once it is committed, call finish().
	 */
	public static function make($db, $pid, $newOwner) {
		if (!$db->inTransaction()) {
			throw new Exception('MsProjectCopy::make needs a transaction');
		}
		$pid = (int)$pid;
		$newOwner = (int)$newOwner;
		// Nobody's changes arrive while it is copied
		MsStore::lockProject($db, $pid);
		$p = $db->row(
			"SELECT id, strabo_id, userpkey, name FROM strabomicro.micro_projectmetadata p
			  WHERE id = $1 AND sync_format = 'entity' AND sync_state = 'ready' AND NOT " . MsDelete::deletedSql('p'), array($pid));
		if ($p === null) {
			throw new Exception("no synced project $pid to copy");
		}
		$oldOwner = (int)$p['userpkey'];
		$straboId = MsHttp::uuid4();
		$new = (int)$db->val(
			"INSERT INTO strabomicro.micro_projectmetadata (strabo_id, userpkey, name, ispublic, uploaddate, sync_format, sync_state, views_dirty_since)
			 SELECT $2, $3, name, false, uploaddate, 'entity', 'ready', now() FROM strabomicro.micro_projectmetadata WHERE id = $1 RETURNING id",
			array($pid, $straboId, $newOwner));
		$db->q(
			"INSERT INTO strabomicro.micro_members (project_id, user_pkey, role, state, invited_by, responded_at)
			 VALUES ($1, $2, 'owner', 'active', $2, now())", array($new, $newOwner));

		self::copyRows($db, $pid, $new, $oldOwner);

		// The two kinds of id that would clash, old => new
		$ids = array($p['strabo_id'] => $straboId);
		foreach ($db->rows(
			"SELECT e.entity_id FROM strabomicro.micro_entities e
			   JOIN strabosamples.samples s ON s.id = e.entity_id AND s.userpkey = $2
			  WHERE e.project_id = $1 AND e.entity_type = 'sample' ORDER BY e.entity_id", array($new, $newOwner)) as $r) {
			$ids[$r['entity_id']] = MsHttp::uuid4();
		}
		foreach ($ids as $from => $to) {
			self::replaceId($db, $new, (string)$from, $to);
		}

		$db->q("UPDATE strabomicro.micro_projectmetadata
		           SET head_seq = COALESCE((SELECT max(seq) FROM strabomicro.micro_changes WHERE project_id = $1), 0)
		         WHERE id = $1", array($new));
		self::keepSampleEdits($db, $new, $oldOwner, array_flip($ids));

		self::linkFiles($db, $pid, $new);
		if (self::$failForTest) {
			throw new Exception('copy failed on purpose (test)');
		}
		return array('pid' => $new, 'strabo_id' => $straboId, 'name' => MsDelete::liveName($db, $new));
	}

	/** The transaction was committed: build what the website reads (in the background). */
	public static function finish($pid) {
		unset(self::$folders[(int)$pid]);
		MsWorker::kick((int)$pid);
	}

	/** The transaction was rolled back: the files of its copies go too. */
	public static function undoFiles() {
		foreach (array_keys(self::$folders) as $pid) {
			$dir = MsDelete::liveFolder($pid);
			foreach ((array)@scandir("$dir/blobs") as $f) {
				if ($f !== '.' && $f !== '..') {
					@unlink("$dir/blobs/$f");
				}
			}
			@rmdir("$dir/blobs");
			@rmdir($dir);
		}
		self::$folders = array();
	}

	// -----------------------------------------------------------------------

	private static function copyRows($db, $pid, $new, $oldOwner) {
		$db->q(
			"INSERT INTO strabomicro.micro_entities (project_id, entity_type, entity_id, parent_type, parent_id, body, child_order, version,
			        created_by, created_at, updated_by, updated_at, deleted_at, deleted_by, deleted_root)
			 SELECT $2, entity_type, entity_id, parent_type, parent_id, body, child_order, version,
			        COALESCE(created_by, $3), created_at, COALESCE(updated_by, created_by, $3), updated_at, deleted_at, deleted_by, deleted_root
			   FROM strabomicro.micro_entities WHERE project_id = $1", array($pid, $new, $oldOwner));
		// In the original's order: the new seqs are given out in the order of the rows
		$db->q(
			"INSERT INTO strabomicro.micro_changes (project_id, push_id, entity_type, entity_id, op, version, changed_paths, before, after, user_pkey, on_behalf_of, at)
			 SELECT $2, push_id, entity_type, entity_id, op, version, changed_paths, before, after, user_pkey, on_behalf_of, at
			   FROM (SELECT * FROM strabomicro.micro_changes WHERE project_id = $1 ORDER BY seq) c", array($pid, $new));
		$db->q(
			"INSERT INTO strabomicro.micro_blobs (project_id, sha256, size, kind, uploaded_by, uploaded_at)
			 SELECT $2, sha256, size, kind, uploaded_by, uploaded_at FROM strabomicro.micro_blobs WHERE project_id = $1", array($pid, $new));
		$db->q(
			"INSERT INTO strabomicro.micro_blob_refs (project_id, sha256, entity_type, entity_id, role)
			 SELECT $2, sha256, entity_type, entity_id, role FROM strabomicro.micro_blob_refs WHERE project_id = $1", array($pid, $new));
	}

	/**
	 * Give one id a new value everywhere in the copy: the rows' own columns,
	 * and wherever it stands as a whole text value in the stored JSON (the
	 * text is changed, not decoded, so the order of the keys stays).
	 */
	private static function replaceId($db, $new, $from, $to) {
		$db->q("UPDATE strabomicro.micro_entities SET entity_id = $3 WHERE project_id = $1 AND entity_id = $2", array($new, $from, $to));
		$db->q("UPDATE strabomicro.micro_entities SET parent_id = $3 WHERE project_id = $1 AND parent_id = $2", array($new, $from, $to));
		$db->q(
			"UPDATE strabomicro.micro_entities SET deleted_root = split_part(deleted_root, ':', 1) || ':' || $3::text
			  WHERE project_id = $1 AND deleted_root = split_part(deleted_root, ':', 1) || ':' || $2::text", array($new, $from, $to));
		$db->q("UPDATE strabomicro.micro_blob_refs SET entity_id = $3 WHERE project_id = $1 AND entity_id = $2", array($new, $from, $to));
		$db->q("UPDATE strabomicro.micro_changes SET entity_id = $3 WHERE project_id = $1 AND entity_id = $2", array($new, $from, $to));
		$text = array(MsHttp::encode($from), MsHttp::encode($to));
		foreach (array('micro_entities' => array('body', 'child_order'), 'micro_changes' => array('before', 'after')) as $table => $columns) {
			foreach ($columns as $c) {
				$db->q("UPDATE strabomicro.$table SET $c = replace($c::text, $2, $3)::json WHERE project_id = $1 AND strpos($c::text, $2) > 0",
					array($new, $text[0], $text[1]));
			}
		}
	}

	/**
	 * What the old owner changed about these samples in StraboSamples, as
	 * changes in the copy. $was: new id => id in the original.
	 */
	private static function keepSampleEdits($db, $new, $oldOwner, $was) {
		require_once dirname(__DIR__, 2) . '/microdb/lib/sample_overlay.php';
		$rows = array();
		$list = array();
		foreach ($db->rows(
			"SELECT entity_id FROM strabomicro.micro_entities WHERE project_id = $1 AND entity_type = 'sample' AND deleted_at IS NULL ORDER BY entity_id",
			array($new)) as $r) {
			$row = MsStore::entity($db, $new, 'sample', $r['entity_id']);
			$body = json_decode(MsHttp::encode($row['body']));
			$body->id = isset($was[$r['entity_id']]) ? (string)$was[$r['entity_id']] : $r['entity_id'];
			$rows[] = $row;
			$list[] = $body;
		}
		if (count($list) === 0) {
			return;
		}
		// The overlay reads through the site's wrapper; here it must see this transaction
		$reader = new class($db) {
			private $db;
			public function __construct($db) { $this->db = $db; }
			public function get_results_prepared($sql, $params) {
				return array_map(function ($r) { return (object)$r; }, $this->db->rows($sql, $params));
			}
		};
		micro_sample_overlay_apply((object)array('datasets' => array((object)array('samples' => $list))), $reader, $oldOwner);
		$ctx = (object)array('db' => $db, 'me' => $oldOwner, 'pushId' => null);
		foreach ($rows as $i => $row) {
			$body = $list[$i];
			$body->id = $row['entity_id'];
			$paths = array();
			foreach (get_object_vars($body) as $k => $v) {
				$old = property_exists($row['body'], $k) ? $row['body']->$k : null;
				// 12 and 12.0 are the same coordinate
				if (is_int($old) || is_float($old) ? !is_numeric($v) || (float)$old !== (float)$v : $old !== $v && json_encode($old) !== json_encode($v)) {
					$paths[] = $k;
				}
			}
			if (count($paths) === 0) {
				continue;
			}
			$before = MsStore::state($db, $new, $row);
			$version = $row['version'] + 1;
			$db->q(
				"UPDATE strabomicro.micro_entities SET body = $4::json, version = $5, updated_by = $6, updated_at = now()
				  WHERE project_id = $1 AND entity_type = $2 AND entity_id = $3",
				array($new, 'sample', $row['entity_id'], MsHttp::encode($body), $version, $oldOwner));
			$seq = MsStore::logChange($db, $ctx, $new, 'sample', $row['entity_id'], 'update', $version, $paths, $before,
				MsStore::state($db, $new, MsStore::entity($db, $new, 'sample', $row['entity_id'])));
			$db->q("UPDATE strabomicro.micro_projectmetadata SET head_seq = $2 WHERE id = $1", array($new, $seq));
		}
	}

	/** Every stored file, as a hard link (or a real copy where that is not possible). */
	private static function linkFiles($db, $pid, $new) {
		$rows = $db->rows("SELECT sha256 FROM strabomicro.micro_blobs WHERE project_id = $1 ORDER BY sha256", array($pid));
		if (count($rows) === 0) {
			return;
		}
		$dir = MsDelete::liveFolder($new);
		if (is_dir($dir)) {
			throw new Exception("the folder $dir is already there");
		}
		self::$folders[$new] = true;
		if (!@mkdir("$dir/blobs", 0775, true)) {
			throw new Exception("cannot create $dir/blobs");
		}
		foreach ($rows as $r) {
			$from = MsStore::blobPath($pid, $r['sha256']);
			$to = MsStore::blobPath($new, $r['sha256']);
			if (!is_file($from)) {
				// Missing in the original too: nothing more is lost by the copy
				error_log("group copy: project $pid has no file for " . $r['sha256']);
				continue;
			}
			if (!@link($from, $to) && !@copy($from, $to)) {
				throw new Exception("cannot copy $from to $to");
			}
		}
	}
}
