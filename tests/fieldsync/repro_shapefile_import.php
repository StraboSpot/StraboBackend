<?php
/**
 * File: tests/fieldsync/repro_shapefile_import.php
 * Description: What a shapefile / GeoPackage import into an EXISTING project does to the times
 *              an app goes by, and to the project's tags. Runs the shared import
 *              (vectorImportRun) on a throwaway project. Asserts nothing, prints what happened.
 *
 *   docker exec strabo-php php /srv/app/www/tests/fieldsync/repro_shapefile_import.php
 */
chdir(__DIR__ . '/../../');
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'includes/UUID.php';
require_once 'includes/geophp/geoPHP.inc';
require_once 'db/strabospotclass.php';
require_once 'includes/straboClasses/straboModelClass.php';
require_once 'vector_import.php';

$U = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1", array('owner@test.strabospot.org'));
if (!$U) die("No test account.\n");
$_SESSION['userpkey'] = $U;
$strabo = new StraboSpot($neodb, $U, $db);
$strabo->setuuid(new UUID());
$P = (int)(microtime(true) * 1000) * 10 + 1;
$t0 = (int)(microtime(true) * 1000) - 3600000;

function say($label, $value) { echo '  ' . str_pad($label, 58) . ' ' . (is_bool($value) ? ($value ? 'YES' : 'no') : $value) . "\n"; }
function names($p) { $o = array(); foreach (($p->tags ?: array()) as $t) $o[] = $t->name; sort($o); return $o ? implode(', ', $o) : '(none)'; }

try {
	foreach (array('without a tag column' => '', 'with a tag column' => ';unit:tag_name') as $what => $cols) {
		$strabo->insertProject(json_encode(array('id' => $P, 'modified_timestamp' => $t0, 'description' => array('project_name' => 'Import test'),
			'tags' => array(array('id' => $P + 5, 'name' => 'Unit with no spots yet', 'type' => 'geologic_unit')))));
		echo "\nImport into an existing project, $what\n";
		say('tags before', names($strabo->getProject($P)));
		$smodel = new straboModelClass();
		ob_start();
		vectorImportRun($smodel, array('features' => array(array('type' => 'Feature', 'properties' => array('nm' => 'a', 'unit' => 'Granite'),
				'geometry' => array('type' => 'Point', 'coordinates' => array(-105.1, 39.1)))),
			'epsg' => '4326', 'projectid' => $P, 'randnum' => '1', 'datasetname' => 'Imported', 'spotnameprefix' => 's',
			'fixedcolumns' => 'nm:name' . $cols, 'datasetprops' => array('datasettype' => 'shapefile'), 'loadingtitle' => '', 'donetext' => '', 'continuehtml' => ''));
		ob_end_clean();
		$p = $strabo->getProject($P);
		say('tags after', names($p));
		say('project timestamp', (string)($p->modified_timestamp ?? '(missing)') . ' (was ' . $t0 . ')');
		$ts = $neodb->get_var("MATCH (:Project {id:$P, userpkey:$U})-[:HAS_DATASET]->(d:Dataset) RETURN d.modified_timestamp");
		say('new dataset has a timestamp', $ts != '');
		say('spots imported', (int)$neodb->get_var("MATCH (:Project {id:$P, userpkey:$U})-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(s:Spot) RETURN count(s)"));
		$strabo->deleteProject($P);
	}
} finally {
	$strabo->deleteProject($P);
	foreach (($db->get_results_prepared("SELECT uuid FROM versions WHERE projectid=$1 AND userpkey=$2", array((string)$P, $U)) ?: array()) as $r) @unlink('/srv/app/www/versions/' . $r->uuid);
	$db->prepare_query("DELETE FROM versions WHERE projectid=$1 AND userpkey=$2", array((string)$P, $U));
}
echo "\n";
