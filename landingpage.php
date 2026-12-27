<?php
/**
 * File: landingpage.php
 * Description: The landing page link of a StraboField dataset, to copy into
 *              letters and publications (My Field Data > dataset options >
 *              Get Landing Page Link). ?dsid=<dataset id>&owner=<user pkey>, for
 *              the owner and collaborators. A dataset's page opens for everybody
 *              who has its address, so the project must be public first.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");
include("prepare_connections.php");
require_once("includes/landing_link.php");
require_once("exportjobs/lib/ExportAccess.php");
require_once("StraboFieldDatasetDetail/lib/DatasetCopy.php");

$viewer = (int)$_SESSION['userpkey'];
$dsid = is_string($_GET['dsid'] ?? null) && preg_match('/^[0-9]{1,18}$/', $_GET['dsid']) ? (int)$_GET['dsid'] : 0;
$owner = is_string($_GET['owner'] ?? null) && ctype_digit($_GET['owner']) ? (int)$_GET['owner'] : $viewer;

$copy = $dsid ? DatasetCopy::find($neodb, $dsid, $owner) : null;
if($copy && ($copy['owner_pkey'] !== $owner || !in_array(ExportAccess::level($db, $viewer, $copy['project_id'], $owner), array(ExportAccess::OWNER, ExportAccess::COLLABORATOR), true))) $copy = null;

$link = '';
$note = '';
if($copy && $copy['is_public']){
	// A link made before 2026-12-27 names no owner. It stays the dataset's link as long as it opens this copy.
	$plain = DatasetCopy::find($neodb, $dsid);
	if($plain['owner_pkey'] === $owner) $link = LandingLink::existing($db, (string)$dsid);
	if($link === '') $link = LandingLink::get($db, "dataset:$dsid:$owner");
}elseif($copy){
	$note = '<strong>This project is private.</strong> A dataset link opens for everyone who has it, so set the project to public first. Then you can get the link here.';
}

include("includes/mheader.php");
LandingLink::show('Dataset', $copy ? $copy['dataset_name'] : null, $link, "/StraboFieldDatasetDetail/?dataset_id=$dsid&owner=$owner", $note);
include("includes/mfooter.php");
?>
