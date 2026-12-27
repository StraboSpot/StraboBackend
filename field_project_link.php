<?php
/**
 * File: field_project_link.php
 * Description: The landing page link of a StraboField project, to copy into
 *              letters and publications (My Field Data > project options >
 *              Get Landing Page Link). ?p=<project id>&owner=<user pkey>, for
 *              the project's owner and collaborators. A project
 *              keeps one link for good (includes/landing_link.php).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");
include("prepare_connections.php");
require_once("includes/landing_link.php");
require_once("StraboFieldProjectDetail/lib/FieldProject.php");

$viewer = (int)$_SESSION['userpkey'];
$pid = is_string($_GET['p'] ?? null) ? $_GET['p'] : '';
$owner = is_string($_GET['owner'] ?? null) && ctype_digit($_GET['owner']) ? (int)$_GET['owner'] : $viewer;

$level = ctype_digit($pid) ? ExportAccess::level($db, $viewer, $pid, $owner) : null;
$project = in_array($level, array(ExportAccess::OWNER, ExportAccess::COLLABORATOR), true)
	? FieldProject::load($neodb, $pid, $owner) : null;

$link = $project ? LandingLink::get($db, "project:$pid:$owner") : '';
$note = $project && !$project['is_public']
	? "<strong>This project is private.</strong> For now the link opens only for the project's owner and collaborators, after signing in. Once the project is set to public, the same link opens for everyone."
	: '';

include("includes/mheader.php");
LandingLink::show('Project', $project ? $project['name'] : null, $link, '/fpl/' . $pid . '?owner=' . $owner, $note);
include("includes/mfooter.php");
?>
