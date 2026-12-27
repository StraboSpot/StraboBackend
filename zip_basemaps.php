<?php
/**
 * File: zip_basemaps.php
 * Description: Creates ZIP archives of basemap files for download
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");
include("prepare_connections.php");
include_once('includes/straboClasses/basemapClass.php');

$credentials = $_SESSION['credentials'];

require_once("includes/dataset_files.php");
session_write_close();
set_time_limit(1800);

$files = DatasetFiles::open($strabo, $neodb, $_GET);
$image_basemaps = $files ? array_values(array_unique(array_column($files->basemaps(), 'id'))) : array();
if(!$image_basemaps) exit("No image basemaps found.");

$zipfolder = $strabo->generateRandomString();

exec("mkdir /srv/app/www/ziptemp/$zipfolder");
exec("mkdir /srv/app/www/ziptemp/$zipfolder/$zipfolder");

foreach($image_basemaps as $ib){
	$base = new straboBasemapClass($strabo, $ib, $files->ids);
	if($base->ok()) $base->saveImage($_SERVER['DOCUMENT_ROOT']."/ziptemp/$zipfolder/$zipfolder/$ib.jpg");
}

$zipfile = $_SERVER['DOCUMENT_ROOT']."/ziptemp/$zipfolder/$zipfolder.zip";
$zipfolder = $_SERVER['DOCUMENT_ROOT']."/ziptemp/$zipfolder/$zipfolder";

exec("/usr/bin/zip -rj $zipfile $zipfolder");

$file_name = basename($zipfile);

header("Content-Type: application/zip");
header("Content-Disposition: attachment; filename=$file_name");
header("Content-Length: " . filesize($zipfile));

readfile($zipfile);

?>