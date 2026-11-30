<?php
/**
 * File: samples_exp_image.php
 * Description: One picture of an experiment (a data file or a document that
 *              is an image) for the StraboExperimental card on the Sample
 *              Overview: a small one for the card (s=t) or the picture itself
 *              for the larger view (s=f).
 *
 *              GET ?e={experiment pkey}&f={file uuid}&s=t|f
 *
 *              Access: the experiment's project is public or the session user
 *              owns the experiment (StraboExperimental's own rule), and the
 *              file is one of that experiment's (samples_exp_owns_file).
 *              Anything else is a 404.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include_once($_SERVER['DOCUMENT_ROOT'] . "/includes/config.inc.php");
include_once($_SERVER['DOCUMENT_ROOT'] . "/db.php");
include_once($_SERVER['DOCUMENT_ROOT'] . "/microdb/lib/landing_access.php");   // session reader + 404 helper
require_once(__DIR__ . "/samplesdb/lib/exp_card.php");

$e     = isset($_GET['e']) ? (string)$_GET['e'] : '';
$uuid  = isset($_GET['f']) ? (string)$_GET['f'] : '';
$thumb = !(isset($_GET['s']) && $_GET['s'] === 'f');

if (!ctype_digit($e) || (int)$e <= 0) micro_landing_not_found();
$path = samples_exp_file_path($_SERVER['DOCUMENT_ROOT'], $uuid);
if ($path === null) micro_landing_not_found();

$viewer = micro_landing_session_userpkey();
$ok = $db->get_var_prepared(
    "SELECT 1 FROM straboexp.experiment e LEFT JOIN straboexp.project p ON p.pkey = e.project_pkey
      WHERE e.pkey = $1 AND (COALESCE(p.ispublic, FALSE) OR e.userpkey = $2)",
    array((int)$e, (int)$viewer)
);
if (!$ok) micro_landing_not_found();
if (!samples_exp_owns_file($db, (int)$e, $uuid)) micro_landing_not_found();
if (!is_file($path) || filesize($path) <= 0) micro_landing_not_found();

$info = @getimagesize($path);
$sendable = array(IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_GIF => 'image/gif', IMAGETYPE_WEBP => 'image/webp');
if (!$info || !isset($sendable[$info[2]])) micro_landing_not_found();

header('Cache-Control: private, max-age=3600');

if (!$thumb) {
    header('Content-Type: ' . $sendable[$info[2]]);
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

if ($info[0] * $info[1] > 60000000) micro_landing_not_found();   // too large to open for scaling
$src = @imagecreatefromstring(file_get_contents($path));
if (!$src) micro_landing_not_found();
$w = imagesx($src);
$h = imagesy($src);
$scale = min(1, 320 / max($w, $h));
$nw = max(1, (int)round($w * $scale));
$nh = max(1, (int)round($h * $scale));
$dst = imagecreatetruecolor($nw, $nh);
imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
header('Content-Type: image/jpeg');
imagejpeg($dst, null, 85);
