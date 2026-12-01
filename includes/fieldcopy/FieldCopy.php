<?php
/**
 * File: includes/fieldcopy/FieldCopy.php
 * Description: StraboField data management tools, phase 1: copy a project
 *              inside one account (My Field Data, "Copy Project").
 *
 *              A copy is a second, independent project: the original is only
 *              read, never changed. An account can hold one spot, one photo
 *              and one sample per id (the server finds them by id and
 *              account, photos by id alone), so everything in a copy gets an
 *              id of its own: the project, each dataset, every spot, photo,
 *              sample and tag. Every place that names one of those ids is
 *              rewritten to the new id, so the links inside the copy hold:
 *              a tag's spots and features, a spot drawn on a photo, a sample
 *              spot and the entry for it in its parent spot, photos laid
 *              over a strat section, relationships and reports.
 *
 *              The rule for rewriting: ONE map old id => new id for the whole
 *              project, applied at the places that hold ids (a key named
 *              "id" and the reference keys listed in the class), never to
 *              free text. A spot's name is often its own id as text and stays
 *              as it is. leftovers() reports what still equals an old id.
 *
 *              Samples: a copied sample is a sample of its own in
 *              StraboSamples (new id). A link the original sample had to an
 *              existing StraboSamples sample (strabosamples_id) stays with the
 *              original; the copy does not carry it, since one StraboSamples
 *              sample belongs to one Field spot.
 *
 *              Photo files are copied, not shared.
 *
 *              Reading and loading reuse the site's version code path
 *              (StraboSpot::createVersion / switchVersion), as the Field Camp
 *              Wizard's copy does (includes/fieldcamp/FieldCampCopy.php): the
 *              project is loaded with insertProject, insertDataset and
 *              insertSpot, so the PG mirror, sample sync and search index are
 *              filled the usual way.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class FieldCopy
{
	/** Keys whose value is one id of another thing in the project. */
	const REF_KEYS = array('image_basemap', 'feature_id', 'spotId', 'spot_id', 'related_rosetta_outcrop');
	/** Keys whose value is a list of ids. */
	const REF_LISTS = array('spots', 'tags', 'nesting');
	/** Keys the server adds when it hands a project out; never stored. */
	const SERVER_KEYS = array('self', 'isReadOnly', 'isOwner', 'owner_name', 'owner_email', 'owner_straboUserId',
		'isCollaborativeProject', 'isCollaborationHalted');

	private $db;
	private $neodb;
	private $webroot;
	private $lastId = 0;

	public function __construct($db, $neodb)
	{
		$this->db = $db;
		$this->neodb = $neodb;
		$this->webroot = dirname(__DIR__, 2);
		if (!class_exists('StraboSpot', false)) require_once $this->webroot . '/db/strabospotclass.php';
		if (!class_exists('UUID', false)) require_once $this->webroot . '/includes/UUID.php';
		if (!class_exists('geoPHP', false)) require_once $this->webroot . '/includes/geophp/geoPHP.inc';
	}

	private function strabo($userpkey)
	{
		$s = new StraboSpot($this->neodb, (int)$userpkey, $this->db);
		$s->setuuid(new UUID());
		return $s;
	}

	/** Does this account own the project? (A collaborator does not.) */
	public function ownsProject($userpkey, $projectId)
	{
		if (!preg_match('/^\d{1,18}$/', (string)$projectId)) return false;
		return (int)$this->neodb->get_var("match (p:Project) where p.id = $projectId and p.userpkey = " . (int)$userpkey . " return count(p)") > 0;
	}

	/**
	 * What a copy of the project would hold, for the page that asks before copying.
	 *
	 * @return array|null ['name', 'datasets', 'spots', 'photos', 'photo_files', 'photo_bytes'], null when not the owner's
	 */
	public function summary($userpkey, $projectId)
	{
		$userpkey = (int)$userpkey;
		if (!$this->ownsProject($userpkey, $projectId)) return null;
		$out = array('name' => '', 'datasets' => 0, 'spots' => 0, 'photos' => 0, 'photo_files' => 0, 'photo_bytes' => 0);
		$out['name'] = (string)$this->neodb->get_var("match (p:Project) where p.id = $projectId and p.userpkey = $userpkey return p.desc_project_name limit 1");
		$out['datasets'] = (int)$this->neodb->get_var("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where p.id = $projectId and p.userpkey = $userpkey return count(distinct d)");
		$out['spots'] = (int)$this->neodb->get_var("match (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot) where p.id = $projectId and p.userpkey = $userpkey return count(distinct s)");
		$seen = array();
		foreach ($this->imageNodes($this->strabo($userpkey), $projectId) as $id => $node) {
			$out['photos']++;
			$file = $this->imageFile($node);
			if ($file !== '' && !isset($seen[$file])) {
				$seen[$file] = true;
				$out['photo_files']++;
				$out['photo_bytes'] += (int)@filesize($file);
			}
		}
		return $out;
	}

	/** The project's photo nodes: [image id (string) => node values]. */
	private function imageNodes($strabo, $projectId)
	{
		$out = array();
		$images = $strabo->getProjectImages($projectId);
		if (!empty($images)) {
			foreach ($images as $image) {
				$i = $image->get('i')->values();
				if (isset($i['id'])) $out[(string)$i['id']] = $i;
			}
		}
		return $out;
	}

	/** Full path of a photo node's file, '' when it has none on disk. */
	private function imageFile($node)
	{
		$name = isset($node['filename']) ? (string)$node['filename'] : '';
		if ($name === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $name)) return '';
		$path = $this->webroot . "/dbimages/" . $name;
		return is_file($path) ? $path : '';
	}

	/**
	 * Read a project the way createVersion does.
	 *
	 * @return array ['project' => object, 'datasets' => [object with ->spots = [feature objects]], 'images' => [id => node values]]
	 */
	public function read($userpkey, $projectId)
	{
		$userpkey = (int)$userpkey;
		if (!$this->ownsProject($userpkey, $projectId)) throw new Exception("project $projectId not found for this account");
		$src = $this->strabo($userpkey);
		$project = $src->getProject($projectId);
		if (!$project || !isset($project->id)) throw new Exception("project $projectId not found for this account");
		$datasets = $src->getProjectDatasets($projectId);
		$datasets = $datasets['datasets'] ?? array();
		foreach ($datasets as $n => $d) {
			$spots = $src->getDatasetSpots($d['id']);
			$datasets[$n]['spots'] = ($spots && isset($spots['features'])) ? $spots['features'] : array();
		}
		$project = json_decode(json_encode($project));
		$datasets = json_decode(json_encode(array_values($datasets)));
		foreach ($datasets as $d) if (!isset($d->spots) || !is_array($d->spots)) $d->spots = array();
		return array('project' => $project, 'datasets' => $datasets, 'images' => $this->imageNodes($src, $projectId));
	}

	// ---------------------------------------------------------------------
	// ids

	/**
	 * The map old id => new id for everything a copy renames: the project,
	 * its datasets, spots, photos, samples and tags. Keys are strings. A new
	 * id is a number, or a UUID where the old id was not a number.
	 */
	public function buildMap($userpkey, array $data)
	{
		$old = array();   // old id (string) => true, in the order met
		$old[(string)$data['project']->id] = true;
		foreach ($data['datasets'] as $d) $old[(string)$d->id] = true;
		foreach ($data['datasets'] as $d) {
			foreach ($d->spots as $f) {
				if (isset($f->properties->id)) $old[(string)$f->properties->id] = true;
			}
		}
		foreach ($data['images'] as $id => $node) $old[(string)$id] = true;
		foreach ($data['datasets'] as $d) {
			foreach ($d->spots as $f) {
				$p = $f->properties ?? null;
				if (!is_object($p)) continue;
				if (isset($p->images) && is_array($p->images)) {
					foreach ($p->images as $i) {
						if (is_object($i) && isset($i->id) && is_scalar($i->id)) $old[(string)$i->id] = true;
					}
				}
				if (isset($p->samples) && is_array($p->samples)) {
					foreach ($p->samples as $s) {
						if (is_object($s) && isset($s->id) && is_scalar($s->id) && (string)$s->id !== '') $old[(string)$s->id] = true;
					}
				}
			}
		}
		if (isset($data['project']->tags) && is_array($data['project']->tags)) {
			foreach ($data['project']->tags as $t) {
				if (is_object($t) && isset($t->id) && is_scalar($t->id) && (string)$t->id !== '') $old[(string)$t->id] = true;
			}
		}

		$numbers = 0;
		foreach ($old as $id => $x) if (preg_match('/^\d+$/', (string)$id)) $numbers++;
		$next = $this->freeBlock((int)$userpkey, $numbers);
		$uuid = new UUID();
		$map = array();
		foreach ($old as $id => $x) {
			$id = (string)$id;
			$map[$id] = preg_match('/^\d+$/', $id) ? $next++ : $uuid->v4();
		}
		return $map;
	}

	/**
	 * First id of a run of $n ids in the app's format (milliseconds x 10, 14
	 * digits) that nothing uses: no project, dataset or spot of the account,
	 * no photo of anybody (photos are found by id alone), no sample of the
	 * account in StraboSamples. The run ends at the present moment, so no
	 * device can make one of these ids later.
	 */
	private function freeBlock($userpkey, $n)
	{
		$n = max(1, (int)$n);
		$end = max((int)floor(microtime(true) * 10000), $this->lastId + $n + 1);
		for ($try = 0; $try < 50; $try++) {
			$start = $end - $n + 1;
			$used = 0;
			foreach (array('Project', 'Dataset', 'Spot') as $label) {
				$used += (int)$this->neodb->get_var("match (n:$label) where n.userpkey = $userpkey and n.id >= $start and n.id <= $end return count(n)");
			}
			$used += (int)$this->neodb->get_var("match (n:Image) where n.id >= $start and n.id <= $end return count(n)");
			$used += (int)$this->db->get_var_prepared(
				"select count(*) from strabosamples.samples where userpkey = $1 and id ~ '^[0-9]{1,18}$' and id::bigint between $2 and $3",
				array($userpkey, $start, $end));
			if ($used === 0) {
				$this->lastId = $end;
				return $start;
			}
			$end = $end - $n - mt_rand(1, 1000);   // step back to an earlier run
		}
		throw new Exception("no free ids found for the copy");
	}

	/** The new value for one id, in the kind (number or text) it was written in; unchanged when it is not in the map. */
	private function mapValue($value, array $map)
	{
		if (!is_int($value) && !is_string($value)) return $value;
		$key = (string)$value;
		if ($key === '' || !isset($map[$key])) return $value;
		$new = $map[$key];
		return (is_string($value) && is_int($new)) ? (string)$new : $new;
	}

	/**
	 * Rewrite the ids in a piece of project or spot data, in place: keys named
	 * "id", the reference keys, the id lists, and a tag's "features" (spot id
	 * => list of feature ids). Everything else is left as it is.
	 */
	public function remap(&$node, array $map)
	{
		if (is_object($node)) {
			foreach (array_keys(get_object_vars($node)) as $key) {
				$key = (string)$key;
				$value = $node->$key;
				if ($key === 'id' || in_array($key, self::REF_KEYS, true)) {
					if (is_scalar($value)) { $node->$key = $this->mapValue($value, $map); continue; }
				} elseif (in_array($key, self::REF_LISTS, true) && is_array($value)) {
					foreach ($value as $n => $item) {
						if (is_scalar($item)) $value[$n] = $this->mapValue($item, $map);
						else $this->remap($value[$n], $map);
					}
					$node->$key = $value;
					continue;
				} elseif ($key === 'features' && is_object($value)) {
					$fresh = new stdClass();
					foreach (get_object_vars($value) as $spotId => $list) {
						if (is_array($list)) {
							foreach ($list as $n => $item) {
								if (is_scalar($item)) $list[$n] = $this->mapValue($item, $map);
							}
						}
						$newKey = (string)$this->mapValue((string)$spotId, $map);
						$fresh->$newKey = $list;
					}
					$node->$key = $fresh;
					continue;
				}
				if (is_object($value) || is_array($value)) {
					$this->remap($value, $map);
					$node->$key = $value;
				}
			}
		} elseif (is_array($node)) {
			foreach ($node as $n => $value) {
				if (is_object($value) || is_array($value)) {
					$this->remap($value, $map);
					$node[$n] = $value;
				}
			}
		}
	}

	/**
	 * Where data still holds a value or key equal to an old id, after remap():
	 * [path => count]. A spot's name or a photo's title is often the id as text
	 * and shows up here; that is as it should be. Anything else is a link the
	 * copy does not know.
	 */
	public function leftovers($node, array $map, $path = '', array &$found = array())
	{
		if (is_object($node) || is_array($node)) {
			foreach ($node as $key => $value) {
				$isIndex = is_array($node) && is_int($key);
				if (!$isIndex && isset($map[(string)$key])) {
					$p = $path . '.{id as key}';
					$found[$p] = ($found[$p] ?? 0) + 1;
				}
				$this->leftovers($value, $map, $isIndex ? $path . '[]' : $path . '.' . (preg_match('/^\d{10,}$/', (string)$key) ? '{number}' : $key), $found);
			}
		} elseif ((is_int($node) || is_string($node)) && $node !== '' && isset($map[(string)$node])) {
			$found[$path] = ($found[$path] ?? 0) + 1;
		}
		return $found;
	}

	/**
	 * Turn what read() gave into the copy: new ids everywhere, the server's own
	 * keys removed, sample links to StraboSamples dropped.
	 */
	public function rewrite(array &$data, array $map)
	{
		$project = $data['project'];
		foreach (self::SERVER_KEYS as $k) unset($project->$k);
		$this->remap($project, $map);
		foreach ($data['datasets'] as $d) {
			$spots = $d->spots;
			unset($d->spots);
			foreach (self::SERVER_KEYS as $k) unset($d->$k);
			unset($d->owner_name, $d->owner_email, $d->owner_straboUserId);
			$this->remap($d, $map);
			foreach ($spots as $f) {
				if (!isset($f->properties) || !is_object($f->properties)) continue;
				unset($f->properties->self);
				if (isset($f->properties->images) && is_array($f->properties->images)) {
					foreach ($f->properties->images as $i) if (is_object($i)) unset($i->self);
				}
				if (isset($f->properties->samples) && is_array($f->properties->samples)) {
					foreach ($f->properties->samples as $s) if (is_object($s)) unset($s->strabosamples_id);
				}
				unset($f->properties->strabosamples_linked);
				$props = $f->properties;
				$this->remap($props, $map);
				$f->properties = $props;
			}
			$d->spots = $spots;
		}
	}

	/**
	 * Give each spot of the copy the place its original has on the server: the
	 * wkt and origwkt of the original's node, as they are. (wkt is where the
	 * server puts the spot on the map; for a spot drawn on a photo that is the
	 * place of the spot holding the photo. The upload path works it out from
	 * the spots sent together, StraboSpot::fixIncomingBasemaps; a copy takes
	 * the answer the original already has instead of working it out again.)
	 */
	private function carryPlaces($userpkey, $projectId, array $datasets, array $map)
	{
		$place = array();   // new spot id => [wkt, origwkt]
		$rows = $this->neodb->get_results("match (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(s:Spot)
			where p.userpkey = " . (int)$userpkey . " and p.id = $projectId return s.id as id, s.wkt as wkt, s.origwkt as origwkt");
		if ($rows) {
			foreach ($rows as $r) {
				$old = (string)$r->get('id');
				if (isset($map[$old])) $place[(string)$map[$old]] = array((string)$r->get('wkt'), (string)$r->get('origwkt'));
			}
		}
		foreach ($datasets as $d) {
			foreach ($d->spots as $f) {
				$p = $f->properties ?? null;
				if (!is_object($p) || !isset($p->id)) continue;
				unset($p->wkt, $p->origwkt);
				$at = $place[(string)$p->id] ?? null;
				if ($at === null) continue;
				if ($at[0] !== '') $p->wkt = $at[0];
				if ($at[1] !== '') $p->origwkt = $at[1];
			}
		}
	}

	// ---------------------------------------------------------------------
	// copy

	/**
	 * Copy one project inside an account. The original is only read. Throws
	 * when anything goes wrong, after removing what was loaded so far.
	 *
	 * @param callable|null $progress function(string $stage, int $done, int $total), called as the copy moves on
	 * @return array ['project_id', 'name', 'datasets', 'spots', 'photos', 'photo_files', 'missing_files',
	 *                'id_map' (project and datasets), 'map' (everything), 'leftovers']
	 */
	public function copyProject($userpkey, $projectId, $progress = null)
	{
		$userpkey = (int)$userpkey;
		$tell = function ($stage, $done = 0, $total = 0) use ($progress) {
			if ($progress) call_user_func($progress, $stage, (int)$done, (int)$total);
		};

		$tell('read');
		$data = $this->read($userpkey, $projectId);
		$sourceImages = $data['images'];
		$map = $this->buildMap($userpkey, $data);
		$this->rewrite($data, $map);
		$this->carryPlaces($userpkey, $projectId, $data['datasets'], $map);
		$project = $data['project'];
		$datasets = $data['datasets'];
		$newProjectId = $map[(string)$projectId];

		$name = isset($project->description->project_name) ? trim((string)$project->description->project_name) : '';
		$name = "Copy of " . ($name === '' ? 'Project' : $name);
		if (!isset($project->description) || !is_object($project->description)) $project->description = new stdClass();
		$project->description->project_name = $name;
		// A copy starts private, whatever the original is.
		if (isset($project->preferences) && is_object($project->preferences) && !empty($project->preferences->public)) {
			$project->preferences->public = false;
		}

		$leftovers = array();
		$this->leftovers($project, $map, 'PROJECT', $leftovers);
		$totalSpots = 0;
		foreach ($datasets as $d) {
			$totalSpots += count($d->spots);
			foreach ($d->spots as $f) $this->leftovers($f->properties ?? null, $map, 'SPOT', $leftovers);
		}

		// new photo id (string) => the original's node
		$newImages = array();
		foreach ($sourceImages as $oldId => $node) $newImages[(string)$map[(string)$oldId]] = $node;

		require_once $this->webroot . '/db/lib/search_sync.php';
		$dst = $this->strabo($userpkey);
		$counts = array('datasets' => 0, 'spots' => 0, 'photos' => 0, 'photo_files' => 0, 'missing_files' => 0);
		$madeFiles = array();
		$madeImages = array();
		try {
			$dst->insertProject(json_encode($project));
			if (!$this->ownsProject($userpkey, $newProjectId)) throw new Exception("the copy's project was not saved");
			$this->carryNodeExtras('Project', $userpkey, $projectId, $newProjectId,
				array('id', 'userpkey', 'uploaddate', 'centroid', 'public'), array('projecttype'));

			foreach ($datasets as $dataset) {
				$spots = $dataset->spots;
				unset($dataset->spots);
				$datasetId = $dataset->id;

				$dst->insertDataset(json_encode($dataset), null, $userpkey);
				$this->carryNodeExtras('Dataset', $userpkey, array_search($datasetId, $map, true), $datasetId,
					array('id', 'userpkey', 'created_by', 'collaboratorpkey', 'datecreated', 'centroid'), array('datasettype'));
				$dst->addDatasetToProject($newProjectId, $datasetId, "HAS_DATASET");
				$dst->setSampleSyncContext($newProjectId, $datasetId);
				field_search_sync_suppress();
				try {
					foreach ($spots as $spot) {
						if (!isset($spot->properties) || !is_object($spot->properties) || !isset($spot->properties->id)) continue;
						if (!empty($spot->properties->images) && is_array($spot->properties->images)) {
							foreach ($spot->properties->images as $i) {
								if (!is_object($i) || !isset($i->id)) continue;
								$imageId = (string)$i->id;
								if (isset($madeImages[$imageId])) continue;   // the same photo on two spots
								$madeImages[$imageId] = true;
								$counts['photos']++;
								$node = $newImages[$imageId] ?? null;
								if ($node === null) continue;   // a photo entry without a record of its own: insertSpot makes one
								// The photo's record is copied whole, before the spot is loaded: the spot's
								// own load would drop values that are 0 (StraboSpot::loadImages).
								$source = $this->imageFile($node);
								$node['id'] = is_numeric($i->id) ? (int)$i->id : $i->id;
								$node['userpkey'] = $userpkey;
								unset($node['filename']);
								if ($source === '') {
									// Never uploaded: the copy keeps the photo's record, without a file.
									$counts['missing_files']++;
									unset($node['imagesha1']);
								} else {
									$filename = $this->db->get_var("select nextval('image_seq')");
									if (!copy($source, $this->webroot . "/dbimages/$filename")) throw new Exception("a photo could not be copied");
									$madeFiles[] = $filename;
									$node['filename'] = "$filename";
									if (empty($node['imagesha1'])) $node['imagesha1'] = sha1_file($source);
									if (empty($node['origfilename'])) $node['origfilename'] = "image.jpeg";
									$counts['photo_files']++;
								}
								foreach ($node as $k => $v) {
									if (in_array($k, self::REF_KEYS, true)) $node[$k] = $this->mapValue($v, $map);
								}
								$this->neodb->createNode(json_encode($node), "Image");
							}
						}
						$dst->insertSpot(json_encode($spot));
						$dst->addSpotToDataset($datasetId, $spot->properties->id);
						$counts['spots']++;
						if ($counts['spots'] % 25 === 0) $tell('spots', $counts['spots'], $totalSpots);
					}
				} finally {
					$dst->clearSampleSyncContext();
					field_search_sync_resume();
				}
				$tell('index', $counts['spots'], $totalSpots);
				$dst->setDatasetCenter($datasetId);
				$dst->setProjectCenter($newProjectId);
				$dst->buildPgDataset($datasetId);
				field_search_sync_dataset($this->db, $this->neodb, $datasetId, $userpkey);
				$counts['datasets']++;
				$this->afterDataset($datasetId);
			}
		} catch (\Throwable $e) {
			// Take the half-loaded copy out again with the site's own project delete. That delete
			// first saves a version of what it removes; a version of a failed copy is of no use
			// to anyone, so it is dropped again. The id is new, so only this copy can match.
			try {
				$this->removeProject($dst, $userpkey, $newProjectId);
			} catch (\Throwable $ignored) { }
			foreach ($madeFiles as $f) @unlink($this->webroot . "/dbimages/$f");
			foreach (array_keys($madeImages) as $id) {
				if (preg_match('/^\d+$/', (string)$id)) @unlink($this->webroot . "/versions/images/$id");
			}
			throw $e;
		}

		$idMap = array((string)$projectId => $newProjectId);
		foreach ($datasets as $d) {
			$oldId = array_search($d->id, $map, true);
			if ($oldId !== false) $idMap[(string)$oldId] = $d->id;
		}
		$tell('done', $counts['spots'], $totalSpots);
		return array('project_id' => $newProjectId, 'name' => $name) + $counts
			+ array('id_map' => $idMap, 'map' => $map, 'leftovers' => $leftovers);
	}

	/**
	 * What the load path does not write but the original's node has: the kind
	 * of project or dataset (the load path always writes "app"; a dataset made
	 * from a shapefile or on the website says so) and properties the load path
	 * does not know. Copied onto the copy's node as they are.
	 *
	 * @param array $never  properties that are the copy's own
	 * @param array $always properties taken from the original even when the copy has a value
	 */
	private function carryNodeExtras($label, $userpkey, $oldId, $newId, array $never, array $always)
	{
		$userpkey = (int)$userpkey;
		if (!preg_match('/^\d+$/', (string)$oldId) || !preg_match('/^\d+$/', (string)$newId)) return;
		$src = $this->neodb->getNode("match (n:$label) where n.id = $oldId and n.userpkey = $userpkey return n limit 1");
		$dst = $this->neodb->getNode("match (n:$label) where n.id = $newId and n.userpkey = $userpkey return n limit 1");
		if (!is_array($src) || !is_array($dst)) return;
		$extra = array();
		foreach ($src as $key => $value) {
			if (in_array($key, $never, true) || !is_scalar($value) || $value === '' || $value === false) continue;
			if (in_array($key, $always, true) ? (!array_key_exists($key, $dst) || $dst[$key] !== $value) : !array_key_exists($key, $dst)) {
				$extra[$key] = $value;
			}
		}
		if (!$extra) return;
		$this->neodb->query("match (n:$label) where n.id = $newId and n.userpkey = $userpkey set n += " . $this->neodb->escape(json_encode($extra)) . " return id(n)");
	}

	/**
	 * Remove a project this class made: a copy that failed half way, or one a
	 * test made. Spots go first, a few at a time: the site's project delete
	 * removes everything in one Neo4j transaction, which a project with very
	 * large line work can run out of memory on. What is left (the project, its
	 * datasets and tags, the PG mirror, sample and search rows) goes through
	 * that delete, with the version it saves dropped again: a version of a
	 * failed copy is of no use to anyone. Photo files are the caller's to remove.
	 */
	public function removeProject($strabo, $userpkey, $projectId)
	{
		$userpkey = (int)$userpkey;
		if (!preg_match('/^\d{1,18}$/', (string)$projectId)) return;
		require_once $this->webroot . '/db/lib/sample_sync.php';
		require_once $this->webroot . '/db/lib/search_sync.php';
		// while the spots are still there to be read
		field_sample_sync_remove_project($this->db, $this->neodb, $projectId, $userpkey);
		field_search_sync_remove_project($this->db, $projectId, $userpkey);
		// as StraboSpot::deleteProject does first
		$this->neodb->query("match ()-[r:IS_RELATED_TO {projectid:$projectId,userpkey:$userpkey}]-() delete r");
		$this->neodb->query("match ()-[r:IS_TAGGED {projectid:$projectId,userpkey:$userpkey}]-() delete r");
		$images = array();   // node ids of the photos, removed once no spot holds them
		for ($round = 0; $round < 100000; $round++) {
			$rows = $this->neodb->get_results("match (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(sp:Spot)
				where p.userpkey = $userpkey and p.id = $projectId return distinct id(sp) as n limit 10");
			if (empty($rows)) break;
			$ids = array();
			foreach ($rows as $r) $ids[] = (int)$r->get('n');
			$in = implode(',', $ids);
			$rows = $this->neodb->get_results("match (sp:Spot)-[:HAS_IMAGE]->(img:Image) where id(sp) in [$in] return distinct id(img) as n");
			if ($rows) foreach ($rows as $r) $images[(int)$r->get('n')] = true;
			// What StraboSpot::deleteProject removes for a spot, as small plain queries: first what hangs
			// two steps away, then what hangs on the spot, then the spot. A photo's record waits until
			// every spot holding it is gone.
			$this->neodb->query("match (sp:Spot)-[:HAS_ORIENTATION]->(:Orientation)-[r:HAS_ASSOCIATED_ORIENTATION]->(x) where id(sp) in [$in] delete r, x");
			$this->neodb->query("match (sp:Spot)-[:HAS_INFERENCE]->(:Inference)-[r:HAS_RELATIONSHIP]->(x) where id(sp) in [$in] delete r, x");
			foreach (array('HAS_ORIENTATION' => 'Orientation', 'HAS_ROCK_UNIT' => 'RockUnit', 'HAS_TRACE' => 'Trace', 'HAS_SAMPLE' => 'Sample',
				'HAS_OTHER_FEATURE' => 'OtherFeature', 'HAS_3D_STRUCTURE' => '_3DStructure', 'HAS_INFERENCE' => 'Inference') as $rel => $label) {
				$this->neodb->query("match (sp:Spot)-[r:$rel]->(x:$label) where id(sp) in [$in] delete r, x");
			}
			$this->neodb->query("match (sp:Spot)-[r]-() where id(sp) in [$in] delete r");
			$this->neodb->query("match (sp:Spot) where id(sp) in [$in] delete sp");
		}
		foreach (array_chunk(array_keys($images), 200) as $chunk) {
			$this->neodb->query("match (img:Image) where id(img) in [" . implode(',', $chunk) . "] and not (img)--() delete img");
		}
		$strabo->deleteProject($projectId);
		$rows = $this->db->get_results_prepared(
			"select uuid from versions where projectid = $1 and userpkey = $2", array((string)$projectId, $userpkey));
		if ($rows) {
			foreach ($rows as $r) {
				if (preg_match('/^[0-9a-f-]{36}$/i', (string)$r->uuid)) @unlink($this->webroot . "/versions/" . $r->uuid);
			}
		}
		$this->db->prepare_query("delete from versions where projectid = $1 and userpkey = $2", array((string)$projectId, $userpkey));
	}

	/** Called after each dataset of a copy is loaded. Does nothing; tests override it to fail mid-copy. */
	protected function afterDataset($datasetId)
	{
	}
}
