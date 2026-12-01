<?php
/**
 * File: tests/projectdelete/delete_batches_test.php
 * Description: Suite for the whole-project and whole-dataset deletes of
 *              StraboSpot (deleteProject, deleteSingleDataset,
 *              deleteDatasetSpots, deleteProjectDatasets) since they remove
 *              spots a few at a time (2026-12-01; one transaction for a whole
 *              project ran Neo4j out of memory on very large line work).
 *
 *              Each delete must remove exactly what it removed before:
 *              the spots and everything that hangs on them, in every batch
 *              (the made-up project has 27 spots, three batches), and nothing
 *              of another project. Also: a spot that sits in a second dataset
 *              and a photo that sits on a second spot stay where they are
 *              still used (before, either one made the whole delete fail).
 *
 *              With an argument "old=<file>" the suite's first part runs
 *              against an older copy of the class in that file (class name
 *              StraboSpotOld) and prints what each delete leaves, to compare
 *              old and new on the same data.
 *
 *              Fixture user 94851 (email pdtest99-...); everything is removed
 *              again at the start and the end.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/projectdelete/delete_batches_test.php
 *
 * @package    StraboSpot Tests
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
error_reporting(E_ERROR);
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'db/strabospotclass.php';
require_once 'includes/geophp/geoPHP.inc';
require_once 'includes/UUID.php';
require_once 'db/lib/search_sync.php';

$U = 94851; $EMAIL = 'pdtest99-owner@example.org';
$CLASS = 'StraboSpot';
foreach ($argv as $a) if (strpos($a, 'old=') === 0) { require_once substr($a, 4); $CLASS = 'StraboSpotOld'; }
$LABELS = array('Project', 'Dataset', 'Spot', 'Image', 'Orientation', 'Sample', 'OtherFeature', '_3DStructure', 'Inference', 'Relationship', 'Trace', 'RockUnit');

$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 900) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }
function strabo() { global $db, $neodb, $U, $CLASS; $s = new $CLASS($neodb, $U, $db); $s->setuuid(new UUID()); return $s; }
function cleanup() {
	global $db, $neodb, $U;
	$neodb->query("MATCH (n) WHERE n.userpkey = $U DETACH DELETE n");
	$db->query("DELETE FROM strabosearch.item_hit WHERE item_userpkey = $U OR project_userpkey = $U");
	$db->query("DELETE FROM strabosearch.image_hit WHERE image_userpkey = $U OR project_userpkey = $U");
	$db->query("DELETE FROM project WHERE user_pkey = $U");
	foreach (array('sample_subsystem_links', 'sample_collaborators', 'sample_changelog') as $t) $db->query("delete from strabosamples.$t where sample_userpkey = $U");
	$db->query("delete from strabosamples.samples where userpkey = $U");
	$rows = $db->get_results("select uuid from versions where userpkey = $U");
	if ($rows) foreach ($rows as $r) if (preg_match('/^[0-9a-f-]{36}$/i', (string)$r->uuid)) @unlink("/srv/app/www/versions/" . $r->uuid);
	$db->query("delete from versions where userpkey = $U");
	$db->query("delete from users where pkey = $U");
}
/** What the account holds: node counts per kind, links, and the mirrors. */
function holdings() {
	global $db, $neodb, $U, $LABELS;
	$out = array();
	foreach ($LABELS as $label) $out[$label] = (int)$neodb->get_var("match (n:$label) where n.userpkey = $U return count(n)");
	$out['links'] = (int)$neodb->get_var("match (n)-[r]->(m) where n.userpkey = $U and m.userpkey = $U return count(r)");
	$out['spine'] = (int)$db->get_var("select count(*) from strabosamples.samples where userpkey = $U");
	$out['search'] = (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey = $U");
	$out['pg_projects'] = (int)$db->get_var("select count(*) from project where user_pkey = $U");
	$out['pg_datasets'] = (int)$db->get_var("select count(*) from dataset where user_pkey = $U");
	return $out;
}
function minus($a, $b) { $o = array(); foreach ($a as $k => $v) $o[$k] = $v - $b[$k]; return $o; }
function spots_of($did) { global $neodb, $U; return (int)$neodb->get_var("match (d:Dataset)-[:HAS_SPOT]->(s:Spot) where d.userpkey = $U and d.id = $did return count(s)"); }
function feature($id, $n, $extra = array()) {
	$p = array('id' => $id, 'name' => "Spot $n", 'modified_timestamp' => 1780000000000 + $n,
		'orientation_data' => array(
			array('id' => $id + 1000, 'type' => 'planar_orientation', 'strike' => 10 + $n, 'dip' => 30,
				'associated_orientation' => array(array('id' => $id + 2000, 'type' => 'linear_orientation', 'trend' => 100, 'plunge' => 5))),
			array('id' => $id + 3000, 'type' => 'linear_orientation', 'trend' => 200, 'plunge' => 15)),
		'samples' => array(array('id' => $id + 4000, 'sample_id_name' => "PD-$n", 'material_type' => 'intact_rock')),
		'other_features' => array(array('id' => $id + 5000, 'label' => 'fossil', 'type' => 'paleontological')),
		'_3d_structures' => array(array('id' => $id + 6000, 'type' => 'fold', 'label' => 'fold 1')),
		'images' => array(array('id' => $id + 7000, 'title' => "Photo $n", 'image_type' => 'photo', 'width' => 100, 'height' => 80)));
	if ($n % 3 === 0) $p['trace'] = array('trace_feature' => true, 'trace_type' => 'contact');
	if ($n % 4 === 0) $p['rock_unit'] = array('id' => $id + 8000, 'unit_label_abbreviation' => 'Kg');
	if ($n % 5 === 0) $p['inferences'] = array('outcrop_in_place' => '5 - definitely in place', 'relationships' => array(array('a' => 1, 'b' => 2, 'type' => 'cross-cuts')));
	return json_decode(json_encode(array('type' => 'Feature', 'geometry' => array('type' => 'Point', 'coordinates' => array(-105 - $n / 1000, 38 + $n / 1000)), 'properties' => $extra + $p)));
}
/** A project with two datasets: $n1 spots in the first, $n2 in the second. Returns [project, dataset 1, dataset 2, first spot id]. */
function build($base, $n1, $n2) {
	global $db, $neodb, $U;
	$s = strabo();
	$P = $base; $D1 = $base + 1; $D2 = $base + 2;
	$s->insertProject(json_encode(array('id' => $P, 'modified_timestamp' => 1780000000000, 'description' => array('project_name' => "Delete test $base"),
		'tags' => array(array('id' => $base + 5, 'name' => 'Tag', 'type' => 'concept', 'spots' => array($base + 100000))))));
	$n = 0;
	foreach (array(array($D1, $n1), array($D2, $n2)) as $set) {
		list($did, $count) = $set;
		$s->insertDataset(json_encode(array('id' => $did, 'name' => "Dataset $did", 'modified_timestamp' => 1780000000500)), null, $U);
		$s->addDatasetToProject($P, $did, "HAS_DATASET");
		$s->setSampleSyncContext($P, $did);
		for ($i = 0; $i < $count; $i++) {
			$n++;
			$id = $base + 100000 * $n;
			$s->insertSpot(json_encode(feature($id, $n)));
			$s->addSpotToDataset($did, $id);
		}
		$s->clearSampleSyncContext();
		$s->setDatasetCenter($did);
		$s->buildPgDataset($did);
		field_search_sync_dataset($db, $neodb, $did, $U);
	}
	return array($P, $D1, $D2, $base + 100000);
}

cleanup();
$db->prepare_query("insert into users (pkey, firstname, lastname, password, hash, email, active) values ($1, 'PD', 'Test', crypt('fixture-pw', gen_salt('md5')), $2, $3, true)", array($U, 'pdtest99hash', $EMAIL));
$neodb->query("CREATE (:User {userpkey: $U, email: '$EMAIL', firstname: 'PD', lastname: 'Test'})");
$empty = holdings();

// ---------------------------------------------------------------------------
section("what each delete removes ($CLASS)");

list($KP, $KD1, $KD2) = build(94851100000000, 3, 2);   // a project that must never be touched
$keep = holdings();
check('the bystander project is built', $keep['Spot'] === 5 && $keep['Project'] === 1 && $keep['Dataset'] === 2 && $keep['spine'] === 5, $keep);

list($P, $D1, $D2) = build(94851200000000, 15, 12);
$full = minus(holdings(), $keep);
check('the made-up project: 27 spots with everything on them', $full['Spot'] === 27 && $full['Orientation'] === 81 && $full['Sample'] === 27 && $full['OtherFeature'] === 27 && $full['_3DStructure'] === 27
	&& $full['Image'] === 27 && $full['Trace'] === 9 && $full['RockUnit'] === 6 && $full['Inference'] === 5 && $full['Relationship'] === 5 && $full['spine'] === 27 && $full['search'] > 0, $full);
strabo()->deleteProject($P);
$left = minus(holdings(), $keep);
echo "  left by deleteProject: " . json_encode(array_filter($left)) . "\n";
check('deleteProject leaves nothing of the project (Neo4j, StraboSamples, search, PG mirror)', array_filter($left) === array(), $left);
check('deleteProject saved a version first', (int)$db->get_var("select count(*) from versions where userpkey = $U and projectid = '$P'") === 1);

list($P, $D1, $D2) = build(94851300000000, 15, 12);
strabo()->deleteSingleDataset($D1);
$left = minus(holdings(), $keep);
echo "  left by deleteSingleDataset: " . json_encode(array_filter($left)) . "\n";
check('deleteSingleDataset removes the dataset with its 15 spots and all on them', $left['Dataset'] === 1 && $left['Spot'] === 12 && $left['Orientation'] === 36 && $left['Sample'] === 12 && $left['Image'] === 12
	&& $left['OtherFeature'] === 12 && $left['_3DStructure'] === 12 && $left['spine'] === 12 && $left['Project'] === 1, $left);
check('the other dataset keeps its 12 spots', spots_of($D2) === 12);

strabo()->deleteDatasetSpots($D2);
$left = minus(holdings(), $keep);
echo "  left by deleteDatasetSpots: " . json_encode(array_filter($left)) . "\n";
check('deleteDatasetSpots empties the dataset and keeps it', $left['Dataset'] === 1 && $left['Spot'] === 0 && $left['Orientation'] === 0 && $left['Sample'] === 0 && $left['Image'] === 0 && $left['Trace'] === 0
	&& $left['RockUnit'] === 0 && $left['Inference'] === 0 && $left['Relationship'] === 0 && $left['spine'] === 0 && $left['Project'] === 1, $left);
strabo()->deleteProject($P);

list($P, $D1, $D2) = build(94851400000000, 15, 12);
strabo()->deleteProjectDatasets($P);
$left = minus(holdings(), $keep);
echo "  left by deleteProjectDatasets: " . json_encode(array_filter($left)) . "\n";
check('deleteProjectDatasets removes the datasets and spots', $left['Dataset'] === 0 && $left['Spot'] === 0 && $left['Orientation'] === 0 && $left['Sample'] === 0 && $left['Image'] === 0 && $left['spine'] === 0, $left);
$neodb->query("MATCH (n) WHERE n.userpkey = $U AND n.id = $P DETACH DELETE n");
$db->query("DELETE FROM project WHERE user_pkey = $U and strabo_project_id = '$P'");
check('the bystander project was never touched', holdings() == $keep, array($keep, holdings()));

if ($CLASS !== 'StraboSpot') { cleanup(); echo "\n(old class: comparison part only) $pass passed, $fail failed\n"; exit($fail ? 1 : 0); }

// ---------------------------------------------------------------------------
section('spots and photos that are still used elsewhere stay');

// a spot of dataset 1 that also sits in dataset 2 (two devices uploading the same spot)
list($P, $D1, $D2, $S1) = build(94851500000000, 12, 3);
strabo()->addSpotToDataset($D2, $S1);
check('one spot sits in both datasets', spots_of($D1) === 12 && spots_of($D2) === 4);
strabo()->deleteSingleDataset($D1);
check('deleting dataset 1 keeps that spot in dataset 2, whole', spots_of($D2) === 4
	&& (int)$neodb->get_var("match (s:Spot)-[:HAS_ORIENTATION]->(o) where s.userpkey = $U and s.id = $S1 return count(o)") === 2
	&& (int)$neodb->get_var("match (s:Spot)-[:HAS_IMAGE]->(i) where s.userpkey = $U and s.id = $S1 return count(i)") === 1
	&& (int)$db->get_var("select count(*) from strabosamples.samples where userpkey = $U and id = '" . ($S1 + 4000) . "'") === 1);
$left = minus(holdings(), $keep);
check('and removes the dataset and its other 11 spots', $left['Dataset'] === 1 && $left['Spot'] === 4 && $left['Sample'] === 4 && $left['spine'] === 4, $left);
strabo()->deleteProject($P);
check('deleteProject then leaves nothing', array_filter(minus(holdings(), $keep)) === array(), minus(holdings(), $keep));

// a spot that also sits in a dataset of another project
list($P, $D1, $D2, $S1) = build(94851600000000, 12, 3);
strabo()->addSpotToDataset($KD1, $S1);
strabo()->deleteProject($P);
check('a spot that also sits in another project stays there when its project is deleted', spots_of($KD1) === 4
	&& (int)$neodb->get_var("match (s:Spot)-[:HAS_SAMPLE]->(o) where s.userpkey = $U and s.id = $S1 return count(o)") === 1);
$left = minus(holdings(), $keep);
check('everything else of the deleted project is gone', $left['Project'] === 0 && $left['Dataset'] === 0 && $left['Spot'] === 1, $left);
strabo()->deleteSingleSpot($S1);
$db->query("delete from strabosamples.sample_subsystem_links where sample_userpkey = $U and sample_id = '" . ($S1 + 4000) . "'");
$db->query("delete from strabosamples.samples where userpkey = $U and id = '" . ($S1 + 4000) . "'");
$db->query("DELETE FROM strabosearch.item_hit WHERE item_userpkey = $U and item_id = '$S1'");

// a photo that sits on a spot of each dataset
list($P, $D1, $D2, $S1) = build(94851700000000, 12, 3);
$other = 94851700000000 + 100000 * 13;   // first spot of dataset 2
$imgNeo = (int)$neodb->get_var("match (s:Spot)-[:HAS_IMAGE]->(i:Image) where s.userpkey = $U and s.id = $S1 return id(i)");
$otherNeo = (int)$neodb->get_var("match (s:Spot) where s.userpkey = $U and s.id = $other return id(s)");
$neodb->addRelationship($otherNeo, $imgNeo, "HAS_IMAGE", "Spot", "Image");
strabo()->deleteSingleDataset($D1);
check('a photo also on a spot of the other dataset stays when its first dataset is deleted', (int)$neodb->get_var("match (s:Spot)-[:HAS_IMAGE]->(i:Image) where s.userpkey = $U and s.id = $other return count(i)") === 2
	&& minus(holdings(), $keep)['Image'] === 4, minus(holdings(), $keep));
strabo()->deleteProject($P);
check('and goes with its last spot', array_filter(minus(holdings(), $keep)) === array(), minus(holdings(), $keep));

// through the site and the API
list($P, $D1, $D2) = build(94851800000000, 12, 3);
$ch = curl_init("http://localhost/db/project/$P");
curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => "$EMAIL:fixture-pw", CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_TIMEOUT => 120));
$body = (string)curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
check('DELETE /db/project removes the project (as the app does)', array_filter(minus(holdings(), $keep)) === array() && $code < 300, array($code, substr($body, 0, 200), minus(holdings(), $keep)));
check('the bystander project is still whole', holdings() == $keep);
strabo()->deleteProject($KP);
check('an empty account after the last delete', array_filter(minus(holdings(), $empty)) === array(), minus(holdings(), $empty));

cleanup();
check('fixtures removed', (int)$db->get_var("select count(*) from users where email like 'pdtest99%'") === 0 && array_sum(holdings()) === 0);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
