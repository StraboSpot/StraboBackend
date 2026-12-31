<?php
/**
 * File: samples_field_card.php
 * Description: JSON for the StraboField cards on the Sample Overview
 *              (/samples/{owner}/{id}): the map shape, counts, photos, tags
 *              and same-spot samples of each Field spot the sample is linked
 *              to (samplesdb/lib/field_card.php). The page asks for it after
 *              it has drawn, so a slow graph never holds the page up.
 *
 *              GET ?owner={owner pkey}&id={sample id}
 *              -> { ok: true, cards: { "<spot owner>|<spot id>": {...} } }
 *
 *              Who gets what follows the page itself (samples_detail.php):
 *              a signed-in viewer gets every Field link the page shows them
 *              (sample_access.php: a private sample only when shared);
 *              a logged-out visitor only a public sample, only the links
 *              whose Field project is public, and only same-spot samples
 *              that are public themselves. A missing sample and a private
 *              one answer the same 404.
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
session_write_close();   // read only: do not hold the session while the graph answers

header('Content-Type: application/json');
header('Cache-Control: private, no-store');

include_once $_SERVER['DOCUMENT_ROOT'] . '/includes/config.inc.php';
include       $_SERVER['DOCUMENT_ROOT'] . '/db.php';
include       $_SERVER['DOCUMENT_ROOT'] . '/neodb.php';
include_once  $_SERVER['DOCUMENT_ROOT'] . '/includes/geophp/geoPHP.inc';
require_once  __DIR__ . '/samplesdb/lib/sample_public.php';
require_once  __DIR__ . '/samplesdb/lib/sample_access.php';
require_once  __DIR__ . '/samplesdb/lib/field_card.php';

function sfc_not_found() {
    http_response_code(404);
    echo json_encode(array('ok' => false, 'error' => 'not_found'));
    exit;
}

$ownerPkey = isset($_GET['owner']) ? (int)$_GET['owner'] : 0;
$sampleId  = isset($_GET['id'])    ? trim((string)$_GET['id']) : '';
if ($ownerPkey <= 0 || $sampleId === '') sfc_not_found();

$exists = $db->get_var_prepared(
    "SELECT 1 FROM strabosamples.samples WHERE id = $1 AND userpkey = $2",
    array($sampleId, $ownerPkey)
);
if (!$exists) sfc_not_found();
$access = samples_access($db, $neodb, $sampleId, $ownerPkey, $viewer);
if ($access === 'none' || $access === 'invited') sfc_not_found();
$publicOnly = $anonymous || $access === 'igsn';

$linkRows = $db->get_results_prepared(
    "SELECT reference_id, reference_userpkey
       FROM strabosamples.sample_subsystem_links
      WHERE sample_id = $1 AND sample_userpkey = $2 AND subsystem = 'field'
      ORDER BY reference_id",
    array($sampleId, $ownerPkey)
);

$cards = array();
foreach (is_array($linkRows) ? $linkRows : array() as $l) {
    if ($publicOnly && !samples_public_field_spot($db, $l->reference_id, $l->reference_userpkey)) continue;
    $card = samples_field_card($db, $neodb, $l->reference_id, (int)$l->reference_userpkey, $sampleId, $ownerPkey);
    if ($card === null) continue;
    if ($publicOnly && $card['siblings']) {
        $pairs = array();
        foreach ($card['siblings'] as $s) $pairs[] = array($s['id'], $s['userpkey']);
        $public = samples_public_many($db, $pairs);
        $card['siblings'] = array_values(array_filter($card['siblings'], function ($s) use ($public) {
            return isset($public[$s['id'] . '|' . $s['userpkey']]);
        }));
    }
    $cards[(int)$l->reference_userpkey . '|' . $l->reference_id] = $card;
}

echo json_encode(array('ok' => true, 'cards' => (object)$cards));
