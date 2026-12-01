<?php
/**
 * File: tests/fieldcopy/lib_verify.php
 * Description: Proof that a project copy made by FieldCopy::copyProject equals
 *              its original in everything but ids: the same project settings,
 *              datasets, spots (every value), photo records and photo files
 *              (byte for byte), with every link rewritten to the copy's ids.
 *              Used by the suite and by the soak run over real dev projects.
 */

function fieldcopy_canon($v)
{
	if (is_object($v)) $v = get_object_vars($v);
	if (is_array($v)) {
		$isList = array_keys($v) === range(0, count($v) - 1);
		foreach ($v as $k => $x) $v[$k] = fieldcopy_canon($x);
		if (!$isList) ksort($v, SORT_STRING);
	}
	return $v;
}

function fieldcopy_strip_spot($f)
{
	$p = $f->properties;
	unset($p->self, $p->wkt, $p->origwkt, $p->strabosamples_linked);
	if (isset($p->images) && is_array($p->images)) {
		foreach ($p->images as $i) {
			if (!is_object($i)) continue;
			// The server stamps created_by on a photo record it loads, and does not keep empty values.
			unset($i->self, $i->created_by);
			foreach (get_object_vars($i) as $k => $v) if ($v === '' || $v === null) unset($i->$k);
		}
		usort($p->images, function ($a, $b) { return strcmp((string)($a->id ?? ''), (string)($b->id ?? '')); });
	}
	return $f;
}

/** A stable fingerprint of a whole project as read() gives it (to show the original did not change). */
function fieldcopy_fingerprint(FieldCopy $fc, $userpkey, $projectId)
{
	$d = $fc->read($userpkey, $projectId);
	foreach ($d['datasets'] as $ds) usort($ds->spots, function ($a, $b) { return strcmp((string)$a->properties->id, (string)$b->properties->id); });
	usort($d['datasets'], function ($a, $b) { return strcmp((string)$a->id, (string)$b->id); });
	ksort($d['images'], SORT_STRING);
	return sha1(json_encode(fieldcopy_canon($d)));
}

/**
 * @return array list of differences (empty = the copy is proven)
 */
function fieldcopy_verify($db, $neodb, FieldCopy $fc, $userpkey, $srcId, array $result, $webroot = '/srv/app/www')
{
	$diff = array();
	$map = $result['map'];
	$newId = $result['project_id'];
	$exp = $fc->read($userpkey, $srcId);
	$srcImages = $exp['images'];
	$fc->rewrite($exp, $map);
	$got = $fc->read($userpkey, $newId);

	// project
	$ep = $exp['project']; $gp = $got['project'];
	foreach (FieldCopy::SERVER_KEYS as $k) unset($gp->$k);
	if (!isset($ep->description) || !is_object($ep->description)) $ep->description = new stdClass();
	$srcName = isset($ep->description->project_name) ? trim((string)$ep->description->project_name) : '';
	$ep->description->project_name = "Copy of " . ($srcName === '' ? 'Project' : $srcName);
	if (isset($ep->preferences->public) && $ep->preferences->public) $ep->preferences->public = false;
	// insertProject keeps useContinuousTagging as a flag of its own
	$x = fieldcopy_canon($ep); $y = fieldcopy_canon($gp);
	foreach (array_unique(array_merge(array_keys($x), array_keys($y))) as $k) {
		$a = json_encode($x[$k] ?? null); $b = json_encode($y[$k] ?? null);
		// an empty list and no list are the same thing to the server (it normalizes them on any upload)
		if (in_array($a, array('null', '[]', '""'), true) && in_array($b, array('null', '[]', '""'), true)) continue;
		if ($a !== $b) $diff[] = "project key $k differs: " . substr($a, 0, 300) . " VS " . substr($b, 0, 300);
	}

	// datasets and spots
	$gd = array(); foreach ($got['datasets'] as $d) $gd[(string)$d->id] = $d;
	if (count($gd) !== count($exp['datasets'])) $diff[] = "dataset count " . count($exp['datasets']) . " vs " . count($gd);
	foreach ($exp['datasets'] as $d) {
		$id = (string)$d->id;
		if (!isset($gd[$id])) { $diff[] = "dataset $id missing in the copy"; continue; }
		$g = $gd[$id];
		$es = $d->spots; $gs = $g->spots; unset($d->spots, $g->spots);
		// centroid is worked out again by the server from the copy's spots
		foreach (array_merge(FieldCopy::SERVER_KEYS, array('owner_name', 'owner_email', 'owner_straboUserId', 'centroid')) as $k) unset($g->$k, $d->$k);
		$a = json_encode(fieldcopy_canon($d)); $b = json_encode(fieldcopy_canon($g));
		if ($a !== $b) $diff[] = "dataset $id differs: expected $a got $b";
		$gmap = array(); foreach ($gs as $f) $gmap[(string)$f->properties->id] = $f;
		$emap = array(); foreach ($es as $f) $emap[(string)$f->properties->id] = $f;
		if (count($gmap) !== count($emap)) $diff[] = "dataset $id spot count " . count($emap) . " vs " . count($gmap);
		foreach ($emap as $sid => $f) {
			if (!isset($gmap[$sid])) { $diff[] = "spot $sid missing in the copy"; continue; }
			$a = json_encode(fieldcopy_canon(fieldcopy_strip_spot($f)));
			$b = json_encode(fieldcopy_canon(fieldcopy_strip_spot($gmap[$sid])));
			if ($a !== $b) {
				$x = json_decode($a, true)['properties']; $y = json_decode($b, true)['properties'];
				$keys = array();
				foreach (array_unique(array_merge(array_keys($x), array_keys($y))) as $k) {
					if (json_encode($x[$k] ?? null) !== json_encode($y[$k] ?? null)) $keys[] = $k . ': ' . substr(json_encode($x[$k] ?? null), 0, 160) . ' VS ' . substr(json_encode($y[$k] ?? null), 0, 160);
				}
				if (json_encode(json_decode($a, true)['geometry'] ?? null) !== json_encode(json_decode($b, true)['geometry'] ?? null)) $keys[] = 'geometry';
				$diff[] = "spot $sid differs in " . implode(' | ', $keys);
			}
		}
	}

	// spot nodes: the places the server works with
	$old = array_flip(array_map('strval', $map));   // new => old
	$rows = $neodb->get_results("match (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(s:Spot) where p.userpkey = " . (int)$userpkey . " and p.id = $newId return s.id as id, s.wkt as wkt, s.origwkt as origwkt, s.geometrytype as gt");
	$copyNodes = array(); foreach ($rows as $r) $copyNodes[(string)$r->get('id')] = array($r->get('wkt'), $r->get('origwkt'), $r->get('gt'));
	$rows = $neodb->get_results("match (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(s:Spot) where p.userpkey = " . (int)$userpkey . " and p.id = $srcId return s.id as id, s.wkt as wkt, s.origwkt as origwkt, s.geometrytype as gt");
	foreach ($rows as $r) {
		$oid = (string)$r->get('id'); $nid = (string)($map[$oid] ?? '');
		if (!isset($copyNodes[$nid])) { $diff[] = "spot node $oid has no copy node"; continue; }
		$s = array($r->get('wkt'), $r->get('origwkt'), $r->get('gt'));
		if ($s !== $copyNodes[$nid]) $diff[] = "spot node $oid place differs: " . substr(json_encode($s), 0, 200) . " VS " . substr(json_encode($copyNodes[$nid]), 0, 200);
	}

	// photos: one node per photo, the file copied byte for byte under a name of its own
	$rows = $neodb->get_results("match (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(s:Spot)-[:HAS_IMAGE]->(i:Image) where p.userpkey = " . (int)$userpkey . " and p.id = $newId return distinct i");
	$copyImages = array(); foreach ($rows as $r) { $v = $r->get('i')->values(); $copyImages[(string)$v['id']] = $v; }
	if (count($copyImages) !== count($srcImages)) $diff[] = "photo count " . count($srcImages) . " vs " . count($copyImages);
	$files = 0;
	foreach ($srcImages as $oid => $sv) {
		$nid = (string)($map[(string)$oid] ?? '');
		if (!isset($copyImages[$nid])) { $diff[] = "photo $oid has no copy"; continue; }
		$cv = $copyImages[$nid];
		$sf = (string)($sv['filename'] ?? ''); $cf = (string)($cv['filename'] ?? '');
		$hasFile = $sf !== '' && is_file("$webroot/dbimages/$sf");
		if ($hasFile) {
			$files++;
			if ($cf === '' || $cf === $sf) $diff[] = "photo $oid: the copy has no file of its own ($cf)";
			elseif (!is_file("$webroot/dbimages/$cf")) $diff[] = "photo $oid: the copy's file $cf is not on disk";
			elseif (sha1_file("$webroot/dbimages/$sf") !== sha1_file("$webroot/dbimages/$cf")) $diff[] = "photo $oid: file bytes differ";
		} elseif ($cf !== '' && is_file("$webroot/dbimages/$cf")) {
			$diff[] = "photo $oid: the copy has a file the original has not";
		}
		if ((int)$cv['userpkey'] !== (int)$userpkey) $diff[] = "photo $oid: copy owned by " . $cv['userpkey'];
		foreach (array('id', 'filename', 'userpkey', 'created_by') as $k) unset($sv[$k], $cv[$k]);
		if (!$hasFile) unset($sv['imagesha1'], $cv['imagesha1']);
		foreach ($sv as $k => $x) if ($x === '' || $x === null) unset($sv[$k]);
		foreach ($cv as $k => $x) if ($x === '' || $x === null) unset($cv[$k]);
		// keys naming other things of the project are rewritten in the copy
		foreach ($sv as $k => $x) if (in_array($k, FieldCopy::REF_KEYS, true) && isset($map[(string)$x])) $sv[$k] = is_string($x) ? (string)$map[(string)$x] : $map[(string)$x];
		ksort($sv); ksort($cv);
		if (json_encode($sv) !== json_encode($cv)) $diff[] = "photo $oid record differs: " . substr(json_encode($sv), 0, 300) . " VS " . substr(json_encode($cv), 0, 300);
	}
	if ($files !== (int)$result['photo_files']) $diff[] = "photo files: $files on disk for the original, the copy reports " . $result['photo_files'];

	return $diff;
}

/**
 * Proof for a dataset copy made by FieldCopy::copyDataset: the new dataset
 * holds the original's spots (and, in another project, the spots that came
 * along), equal in everything but ids, each at its original's place, photo
 * files byte for byte.
 *
 * @return array list of differences (empty = the copy is proven)
 */
function fieldcopy_verify_dataset($db, $neodb, FieldCopy $fc, $userpkey, $srcDatasetId, array $result, $webroot = '/srv/app/www')
{
	$diff = array();
	$map = $result['map'];
	$srcProject = $fc->projectOfDataset($userpkey, $srcDatasetId);
	$same = (string)$srcProject === (string)$result['project_id'];
	$data = $fc->read($userpkey, $srcProject);
	$plan = $fc->datasetPlan($data, $srcDatasetId);
	$features = $same ? $plan['own'] : $plan['own'] + $plan['along'];
	if (count($features) !== (int)$result['spots']) $diff[] = "expected " . count($features) . " spots, the copy reports " . $result['spots'];
	$exp = array();
	foreach ($features as $f) {
		$f = json_decode(json_encode($f));
		if (isset($f->properties->samples) && is_array($f->properties->samples)) foreach ($f->properties->samples as $s) if (is_object($s)) unset($s->strabosamples_id);
		$props = $f->properties; $fc->remap($props, $map); $f->properties = $props;
		$exp[(string)$f->properties->id] = $f;
	}
	$got = array();
	$target = $fc->read($userpkey, $result['project_id']);
	foreach ($target['datasets'] as $d) if ((string)$d->id === (string)$result['dataset_id']) foreach ($d->spots as $f) $got[(string)$f->properties->id] = $f;
	if (count($got) !== count($exp)) $diff[] = "spot count " . count($exp) . " vs " . count($got);
	foreach ($exp as $sid => $f) {
		if (!isset($got[$sid])) { $diff[] = "spot $sid missing in the copy"; continue; }
		$a = json_encode(fieldcopy_canon(fieldcopy_strip_spot($f)));
		$b = json_encode(fieldcopy_canon(fieldcopy_strip_spot($got[$sid])));
		if ($a !== $b) $diff[] = "spot $sid differs: " . substr($a, 0, 400) . " VS " . substr($b, 0, 400);
	}
	// places and photos
	$place = function ($id) use ($neodb, $userpkey) {
		$r = $neodb->get_results("match (s:Spot) where s.userpkey = " . (int)$userpkey . " and s.id = $id return s.wkt as w, s.origwkt as o limit 1");
		return $r ? array($r[0]->get('w'), $r[0]->get('o')) : null;
	};
	$files = 0;
	foreach ($features as $oid => $f) {
		$nid = $map[(string)$oid] ?? null;
		if ($nid === null) { $diff[] = "spot $oid has no new id"; continue; }
		if ($place($oid) !== $place($nid)) $diff[] = "spot $oid place differs";
		foreach (($f->properties->images ?? array()) as $i) {
			$sv = $data['images'][(string)$i->id] ?? null;
			if (!$sv) continue;
			$cf = (string)$neodb->get_var("match (i:Image) where i.userpkey = " . (int)$userpkey . " and i.id = " . $map[(string)$i->id] . " return i.filename");
			$sf = (string)($sv['filename'] ?? '');
			if ($sf !== '' && is_file("$webroot/dbimages/$sf")) {
				$files++;
				if ($cf === '' || $cf === $sf || !is_file("$webroot/dbimages/$cf") || sha1_file("$webroot/dbimages/$sf") !== sha1_file("$webroot/dbimages/$cf")) $diff[] = "photo " . $i->id . ": the copy's file is missing or differs";
			} elseif ($cf !== '') $diff[] = "photo " . $i->id . ": the copy has a file the original has not";
		}
	}
	return $diff;
}
