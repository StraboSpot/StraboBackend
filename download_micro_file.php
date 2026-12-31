<?php
/**
 * File: download_micro_file.php
 * Description: Downloads a StraboMicro project (.smz). project_id is
 *              - a project number: public projects, and projects the signed-in
 *                person may see on the website (own, member, research group);
 *              - or a ticket the server gave an app (microdb/lib/download_ticket.php).
 *              Anything else is answered 404, so numbers cannot be probed.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("prepare_connections.php");
require_once(__DIR__ . "/microdb/lib/sample_overlay.php");
require_once(__DIR__ . "/microsync/lib/MsSmz.php");

require_once(__DIR__ . "/microdb/lib/landing_access.php");
require_once(__DIR__ . "/microdb/lib/download_ticket.php");

$asked = isset($_GET['project_id']) && is_string($_GET['project_id']) ? $_GET['project_id'] : '';
$byTicket = micro_ticket_shape($asked);
$id = micro_ticket_or_readable($db, $asked, $byTicket ? 0 : micro_landing_session_userpkey());
if ($id === null) micro_landing_not_found();

set_time_limit(0);
header("Cache-Control: private, no-store");

$meta = $db->get_row_prepared("SELECT name, userpkey FROM micro_projectmetadata WHERE id = $1", array($id));
$filename = $meta ? $meta->name : '';
$filename = preg_replace('/[^A-Za-z0-9\-_ ]/', '', $filename);
$filename = trim($filename);
$filename = str_replace(" ", "_", $filename);
$filename = strtolower($filename);
$filename = $filename.".smz";

// Synced projects (collaboration) have no static project.zip: stream one
// assembled from the entity store. The root .htaccess also sends requests
// for a missing straboMicroFiles/<id>/project.zip here, which is how the
// app's getProjectURL / getSharedURL / share-code downloads reach it.
if ($meta && MsSmz::syncedRow($db, $id) !== null) {
	if (!MsSmz::send($db, $id, $filename)) {
		http_response_code(404);
	}
	exit;
}

$srcZip = $_SERVER['DOCUMENT_ROOT']."/straboMicroFiles/".$id."/project.zip";
if (!is_file($srcZip)) {
	http_response_code(404);
	exit;
}

// Overlay the strabosamples.* spine onto the project.json inside the .smz so
// the download reflects any Samples-app edits made after upload. Returns the
// original path (zero rewrite) when the project has no spine edits, or a temp
// overlaid zip otherwise. Never breaks the download: falls back to original.
while (ob_get_level() > 0) ob_end_clean();   // large files must not pass through a buffer
// An app's ticket ("t...") gets the stored file as it is: the app was told its exact size
// (micro_sync_download_bytes), and projectURL / sharedURL have refreshed it already.
$asStored = $byTicket && $asked[0] === 't';
$servePath = ($meta && !$asStored) ? micro_overlay_smz($db, $srcZip, (int)$meta->userpkey) : $srcZip;

header("Content-Type: application/smz");
header("Content-Disposition: attachment; filename=$filename");
header("Content-Length: " . filesize($servePath));

readfile($servePath);
if ($servePath !== $srcZip) @unlink($servePath);
exit;
?>

