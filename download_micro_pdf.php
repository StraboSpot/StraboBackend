<?php
/**
 * File: download_micro_pdf.php
 * Description: PDF document generation handler
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

// Access check (2026-11-29): this script used to send any project's PDF to anyone who
// knew or guessed its number, private projects included, and the same file could be
// fetched as straboMicroFiles/<number>/project.pdf. Now: the rule of the pages that
// offer the download (microproject, straboMicroView, microview: the project is public,
// or the session user owns it; microdb/lib/landing_access.php), and the root .htaccess
// sends the direct file paths here. Anything else answers 404, so a private project's
// existence is not revealed.
include_once($_SERVER['DOCUMENT_ROOT']."/includes/config.inc.php");
include_once($_SERVER['DOCUMENT_ROOT']."/db.php");
require_once(__DIR__ . "/microdb/lib/landing_access.php");
require_once(__DIR__ . "/microdb/lib/MicroProjectPDF.php");

$id = (isset($_GET['project_id']) && ctype_digit((string)$_GET['project_id'])) ? (int)$_GET['project_id'] : 0;
if ($id <= 0 || !micro_landing_readable_row($db, (string)$id, micro_landing_session_userpkey())) micro_landing_not_found();

$meta = $db->get_row_prepared("SELECT name, userpkey FROM micro_projectmetadata WHERE id = $1", array($id));
if (!$meta) micro_landing_not_found();
$filename = $meta->name;
$filename = preg_replace('/[^A-Za-z0-9\-_ ]/', '', $filename);
$filename = trim($filename);
$filename = str_replace(" ", "_", $filename);
$filename = strtolower($filename);
$filename = $filename.".pdf";

// Regenerate project.pdf with the strabosamples.* spine overlay when a
// Samples-app edit has marked it dirty, so the website PDF download reflects
// those edits (the app/REST download paths already do this). No-op + never
// fatal when clean, see micro_regenerate_pdf_if_dirty.
micro_regenerate_pdf_if_dirty($db, $id, (int)$meta->userpkey);

$pdfPath = $_SERVER['DOCUMENT_ROOT']."/straboMicroFiles/".$id."/project.pdf";
if (!is_file($pdfPath)) micro_landing_not_found();

header("Content-Type: application/pdf");
header("Content-Disposition: attachment; filename=$filename");
header("Content-Length: " . filesize($pdfPath));

readfile($pdfPath);
exit;
?>
