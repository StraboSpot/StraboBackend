<?php
/**
 * File: samples_micro_card.php
 * Description: JSON for the StraboMicro cards on the Sample Overview
 *              (/samples/{owner}/{id}): the micrographs made of the sample in
 *              each Micro project, with counts, instruments and the PDF
 *              (samplesdb/lib/micro_card.php). The page asks for it after it
 *              has drawn.
 *
 *              GET ?owner={owner pkey}&id={sample id}
 *              -> { ok: true, cards: { "<project owner>|<link reference id>": {...} } }
 *
 *              A card is sent only for a project the viewer may open in
 *              StraboMicro itself: it is public, or the viewer owns it (the
 *              same rule as the page's "View StraboMicro" button and the
 *              Micro landing pages). Logged out, the sample has to be public
 *              too. A missing sample and a private one answer the same 404.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("softlogincheck.php");
$anonymous = (empty($_SESSION['loggedin']) || $_SESSION['loggedin'] !== 'yes');
$viewer = $anonymous ? 0 : (int)$_SESSION['userpkey'];
session_write_close();   // read only: do not hold the session

header('Content-Type: application/json');
header('Cache-Control: private, no-store');

include_once $_SERVER['DOCUMENT_ROOT'] . '/includes/config.inc.php';
include       $_SERVER['DOCUMENT_ROOT'] . '/db.php';
require_once  __DIR__ . '/samplesdb/lib/sample_public.php';
require_once  __DIR__ . '/samplesdb/lib/sample_access.php';
require_once  __DIR__ . '/samplesdb/lib/micro_card.php';

function smc_not_found() {
    http_response_code(404);
    echo json_encode(array('ok' => false, 'error' => 'not_found'));
    exit;
}

$ownerPkey = isset($_GET['owner']) ? (int)$_GET['owner'] : 0;
$sampleId  = isset($_GET['id'])    ? trim((string)$_GET['id']) : '';
if ($ownerPkey <= 0 || $sampleId === '') smc_not_found();

$exists = $db->get_var_prepared(
    "SELECT 1 FROM strabosamples.samples WHERE id = $1 AND userpkey = $2",
    array($sampleId, $ownerPkey)
);
if (!$exists) smc_not_found();
$access = samples_access($db, function () { include $_SERVER['DOCUMENT_ROOT'] . '/neodb.php'; return $neodb; }, $sampleId, $ownerPkey, $viewer);
if ($access === 'none' || $access === 'invited') smc_not_found();

// Each Micro link with the project it points at NOW (a project keeps its
// strabo_id over uploads, not its row number), and only projects the viewer
// may open.
$linkRows = $db->get_results_prepared(
    "SELECT l.reference_id, l.reference_userpkey, pm.id AS project_pkey
       FROM strabosamples.sample_subsystem_links l
       JOIN micro_projectmetadata pm
         ON pm.strabo_id = l.reference_metadata->>'project_strabo_id' AND pm.userpkey = l.reference_userpkey
      WHERE l.sample_id = $1 AND l.sample_userpkey = $2 AND l.subsystem = 'micro'
        AND (pm.ispublic OR pm.userpkey = $3)
      ORDER BY l.reference_id",
    array($sampleId, $ownerPkey, $viewer)
);

$cards = array();
foreach (is_array($linkRows) ? $linkRows : array() as $l) {
    $cards[(int)$l->reference_userpkey . '|' . $l->reference_id] =
        samples_micro_card($db, (int)$l->project_pkey, $sampleId, $_SERVER['DOCUMENT_ROOT']);
}

echo json_encode(array('ok' => true, 'cards' => (object)$cards));
