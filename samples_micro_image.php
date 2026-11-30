<?php
/**
 * File: samples_micro_image.php
 * Description: One micrograph picture for the StraboMicro card on the Sample
 *              Overview: a small one for the card (s=t) or a large one for
 *              the larger view (s=f).
 *
 *              GET ?p={project pkey}&id={micrograph id}&s=t|f
 *
 *              Access is the Micro landing pages' rule
 *              (microdb/lib/landing_access.php, as getMicroImage.php): the
 *              project is public or the session user owns it, the micrograph
 *              id cannot carry path pieces, and anything else is a 404.
 *              Where the file is found: samples_micro_image_file()
 *              (samplesdb/lib/micro_card.php).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include_once($_SERVER['DOCUMENT_ROOT'] . "/includes/config.inc.php");
include_once($_SERVER['DOCUMENT_ROOT'] . "/db.php");
include_once($_SERVER['DOCUMENT_ROOT'] . "/microdb/lib/landing_access.php");
require_once(__DIR__ . "/samplesdb/lib/micro_card.php");

$pkey  = isset($_GET['p'])  ? (string)$_GET['p']  : '';
$id    = isset($_GET['id']) ? (string)$_GET['id'] : '';
$which = (isset($_GET['s']) && $_GET['s'] === 'f') ? 'full' : 'thumb';

if (!micro_landing_valid_image_id($id)) micro_landing_not_found();
if (!micro_landing_readable_row($db, $pkey, micro_landing_session_userpkey())) micro_landing_not_found();

$file = samples_micro_image_file($_SERVER['DOCUMENT_ROOT'], (int)$pkey, $id, $which);
if ($file === null) micro_landing_not_found();

// Private: a project's pictures follow its public / private switch.
header('Cache-Control: private, max-age=3600');
header('Content-Type: image/jpeg');

if ($file['ready']) {
    header('Content-Length: ' . $file['bytes']);
    readfile($file['path']);
    exit;
}

// Scale down (card thumbnail), or turn a PNG original into a JPEG.
$maxSide = $which === 'thumb' ? 320 : 2400;
if ($file['w'] * $file['h'] > SAMPLES_MICRO_IMAGE_MAX_PIXELS) micro_landing_not_found();
$src = $file['type'] === IMAGETYPE_PNG ? @imagecreatefrompng($file['path']) : @imagecreatefromjpeg($file['path']);
if (!$src) micro_landing_not_found();
$w = imagesx($src);
$h = imagesy($src);
$scale = min(1, $maxSide / max($w, $h));
$nw = max(1, (int)round($w * $scale));
$nh = max(1, (int)round($h * $scale));
$dst = imagecreatetruecolor($nw, $nh);
imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // behind a see-through PNG
imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
imagejpeg($dst, null, 85);
