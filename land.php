<?php
/**
 * File: land.php
 * Description: Application landing page
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include_once("prepare_connections.php");

$hash = $_GET['h'] ?? '';
$hash = preg_replace('/[^a-zA-Z0-9]/', '', $hash);

$datasetid = $db->get_var_prepared("SELECT datasetid FROM landing_pages WHERE hash=$1", array($hash));

if(preg_match('/^project:([0-9]+):([0-9]+)$/', (string)$datasetid, $m)){
	header("Location: /fpl/$m[1]?owner=$m[2]");   // a project's link (field_project_link.php)
}elseif(preg_match('/^dataset:([0-9]+):([0-9]+)$/', (string)$datasetid, $m)){
	header("Location: /StraboFieldDatasetDetail/?dataset_id=$m[1]&owner=$m[2]");   // landingpage.php
}elseif($datasetid != ""){
	header("Location: /StraboFieldDatasetDetail/?dataset_id=" . rawurlencode($datasetid));
}else{
	header("Location: /d404");
}

?>