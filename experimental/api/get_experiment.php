<?php
/**
 * File: get_experiment.php
 * Description: Retrieves a single experiment with all its data
 *
 * Query params:
 *   id - Experiment pkey (required)
 *
 * Returns experiment JSON with all LAPS sections.
 * Access: the project's owner, its collaborators, the members of its research group (by their
 * level there), site admins, and anyone when the parent project is public
 * (public experiments are served to anonymous visitors too). Decided in
 * experimental/lib/exp_access.php.
 */

// Change to root directory for proper include path resolution
chdir('../..');

session_start();

// Check session timeout
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY'] > 7200)) {
    $_SESSION['loggedin'] = "no";
}
$_SESSION['LAST_ACTIVITY'] = time();

header('Content-type: application/json');

// Validate experiment ID
$experiment_pkey = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($experiment_pkey <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Experiment ID is required']);
    exit;
}

// Anonymous or expired sessions proceed with no identity; prepare_connections.php
// maps that to the no-user sentinel (99999) and the access-control query below
// (owner OR public project) decides visibility. See softlogincheck.php.
if ($_SESSION['loggedin'] != "yes") {
    $_SESSION['userpkey'] = "";
}

$userpkey = $_SESSION['userpkey'];

include_once("adminkeys.php");
include("prepare_connections.php");

$is_admin = in_array($userpkey, $admin_pkeys);

// The experiment, and what the caller may do with it
require_once(__DIR__ . '/../lib/exp_access.php');
$row = $db->get_row_prepared("
    SELECT
        e.pkey,
        e.project_pkey,
        e.userpkey,
        e.created_by,
        e.modified_by,
        e.id as experiment_id,
        e.uuid,
        e.json,
        to_char(e.created_timestamp AT TIME ZONE 'UTC', 'Mon DD, YYYY') as created_date,
        to_char(e.modified_timestamp AT TIME ZONE 'UTC', 'Mon DD, YYYY HH24:MI') as modified_date,
        EXTRACT(EPOCH FROM e.created_timestamp)::integer as created_timestamp,
        EXTRACT(EPOCH FROM e.modified_timestamp)::integer as modified_timestamp,
        e.modified_timestamp::text as save_token,
        p.name as project_name,
        p.ispublic as project_is_public,
        p.userpkey as project_owner,
        p.uuid as project_uuid
    FROM straboexp.experiment e
    JOIN straboexp.project p ON e.project_pkey = p.pkey
    WHERE e.pkey = $1
", array($experiment_pkey));
$access = null;
if (!empty($row->pkey)) {
    $access = exp_access_for_project_row($db, $userpkey, (object)array(
        'userpkey' => $row->project_owner, 'uuid' => $row->project_uuid, 'ispublic' => $row->project_is_public), $is_admin);
}

if ($access === null || !$access['can_read']) {
    http_response_code(404);
    echo json_encode(['error' => 'Experiment not found']);
    exit;
}

// Build experiment object
$experiment = new stdClass();
$experiment->pkey = (int)$row->pkey;
$experiment->project_pkey = (int)$row->project_pkey;
$experiment->project_name = $row->project_name;
$experiment->experiment_id = $row->experiment_id;
$experiment->uuid = $row->uuid;
$experiment->created_date = $row->created_date;
$experiment->modified_date = $row->modified_date;
$experiment->created_timestamp = (int)$row->created_timestamp;
$experiment->modified_timestamp = (int)$row->modified_timestamp;

// Owner pkey: needed by the SPA to build the StraboSamples drill-down URL
// (/samples/{owner}/{id} — the spine PK is composite). Pkeys are already
// public in those URLs, so exposing it here leaks nothing new.
$experiment->owner_pkey = (int)$row->userpkey;

// Permission flags
$experiment->is_owner = $access['is_owner'];
$experiment->can_edit = exp_access_can_edit_experiment($access, $row, $userpkey);
$experiment->can_delete = $experiment->can_edit
    && exp_access_delete_refusal($db, $userpkey, (object)array('userpkey' => $access['owner_pkey'], 'uuid' => $row->project_uuid), $row) === '';
// What the project was copied from, when it is a research group's copy
require_once(__DIR__ . '/../lib/ExpProjectCopy.php');
$experiment->project_origin = ExpProjectCopy::origin($db, $row->project_uuid);
$experiment->role = $access['role'];
$experiment->group = $access['group'];
// Linking to an existing sample picks from the samples of the project's
// owner (get_my_samples.php?project=), for everyone who may change this
$experiment->can_link_sample = $experiment->can_edit;
if (!$access['is_owner']) {
    $experiment->project_owner_name = exp_access_person($db, $access['owner_pkey']);
}
// Sent back with a save, so a save over someone else's newer save is refused
$experiment->save_token = $row->save_token;
if (($access['role'] !== null && !$access['is_owner']) || !empty($row->created_by) || !empty($row->modified_by)) {
    $experiment->entered_by = exp_access_person($db, exp_access_entered_by($row));
    $experiment->saved_by = exp_access_person($db, !empty($row->modified_by) ? $row->modified_by : exp_access_entered_by($row));
}
$experiment->project_is_public = ($row->project_is_public === 't' || $row->project_is_public === true);

// One token per section of the stored document, sent back with a save by
// section (lib/exp_sections.php). From the document as stored, before the
// sample overlay below.
require_once(__DIR__ . '/../lib/exp_sections.php');
$experiment->section_tokens = exp_sections_tokens(exp_sections_doc($row->json));

// Parse and include the full JSON data (LAPS sections)
if (!empty($row->json)) {
    $json_data = json_decode($row->json);
    if ($json_data) {
        // Overlay strabosamples.* spine edits onto the embedded sample so the
        // SPA's primary read reflects Samples-app edits (same as
        // download_experiment.php). Owner pkey is e.userpkey.
        require_once(__DIR__ . '/../lib/sample_overlay.php');
        experimental_sample_overlay_apply($json_data, $db, (int)$row->userpkey);
        $experiment->data = $json_data;
    } else {
        $experiment->data = new stdClass();
    }
} else {
    $experiment->data = new stdClass();
}

echo json_encode($experiment, JSON_PRETTY_PRINT);
