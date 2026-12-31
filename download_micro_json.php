<?php
/**
 * File: download_micro_json.php
 * Description: straboMicroFiles/<number>/project.json for the web viewers (root
 *              .htaccess): public projects, and projects the signed-in person may
 *              see. The same rule as the viewer pages and the PDF. 404 otherwise.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include_once($_SERVER['DOCUMENT_ROOT']."/includes/config.inc.php");
include_once($_SERVER['DOCUMENT_ROOT']."/db.php");
require_once(__DIR__ . "/microdb/lib/landing_access.php");

$id = isset($_GET['project_id']) && is_string($_GET['project_id']) && preg_match('/^[0-9]{1,9}$/D', $_GET['project_id']) ? (int)$_GET['project_id'] : 0;
if ($id <= 0 || !micro_landing_readable_row($db, (string)$id, micro_landing_session_userpkey())) micro_landing_not_found();

$root = (($_GET['place'] ?? '') === 'straboMicroView/smzFiles') ? 'straboMicroView/smzFiles' : 'straboMicroFiles';
$path = $_SERVER['DOCUMENT_ROOT'] . "/$root/$id/project.json";
if (!is_file($path)) micro_landing_not_found();

$etag = '"' . md5($id . '-' . filemtime($path) . '-' . filesize($path)) . '"';
header('Cache-Control: private, no-cache');
header("ETag: $etag");
if (strpos((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), trim($etag, '"')) !== false) {
	http_response_code(304);
	exit;
}
header('Content-Type: application/json');
while (ob_get_level() > 0) ob_end_clean();
readfile($path);
