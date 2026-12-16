<?php
/**
 * File: get_project.php
 * Description: Retrieves a single project with its experiments
 *
 * Query params:
 *   id - Project pkey (required)
 *
 * Returns project details with list of experiments.
 * Readable by the project's owner, its collaborators, the members of its research group (by
 * their level there), site admins, and anyone when the project is public.
 * Access is decided in experimental/lib/exp_access.php.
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

// Validate project ID
$project_pkey = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($project_pkey <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Project ID is required']);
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

// The project, and what the caller may do in it (owner, research group
// member, admin, or anyone for a public project)
require_once(__DIR__ . '/../lib/exp_access.php');
$row = $db->get_row_prepared("
    SELECT
        p.pkey,
        p.userpkey,
        p.uuid,
        p.name,
        p.notes,
        p.ispublic,
        to_char(p.created_timestamp AT TIME ZONE 'UTC', 'Mon DD, YYYY') as created_date,
        to_char(p.modified_timestamp AT TIME ZONE 'UTC', 'Mon DD, YYYY HH24:MI') as modified_date,
        EXTRACT(EPOCH FROM p.created_timestamp)::integer as created_timestamp,
        EXTRACT(EPOCH FROM p.modified_timestamp)::integer as modified_timestamp
    FROM straboexp.project p
    WHERE p.pkey = $1
", array($project_pkey));
$access = !empty($row->pkey) ? exp_access_for_project_row($db, $userpkey, $row, $is_admin) : null;

if ($access === null || !$access['can_read']) {
    http_response_code(404);
    echo json_encode(['error' => 'Project not found']);
    exit;
}

// Build project object
$project = new stdClass();
$project->pkey = (int)$row->pkey;
$project->uuid = $row->uuid;
$project->name = $row->name;
$project->description = $row->notes;
$project->is_public = ($row->ispublic === 't' || $row->ispublic === true);
$project->created_date = $row->created_date;
$project->modified_date = $row->modified_date;
$project->created_timestamp = (int)$row->created_timestamp;
$project->modified_timestamp = (int)$row->modified_timestamp;

// Permission flags
// (can_edit / can_delete are about the project itself: its owner's)
$project->is_owner = $access['is_owner'];
$project->owner_pkey = $access['owner_pkey'];
$project->can_edit = $access['can_manage'];
$project->can_delete = $access['can_manage'] && RgProjects::groupOf(exp_access_db($db), 'experimental', $row->uuid) === null;
// What it was copied from, when it is a research group's copy
require_once(__DIR__ . '/../lib/ExpProjectCopy.php');
$project->origin = ExpProjectCopy::origin($db, $row->uuid);
$project->can_add_experiment = $access['can_add'];
$project->role = $access['role'];
$project->group = $access['group'];
if (!$access['is_owner'] && $access['role'] !== null) {
    $project->owner_name = exp_access_person($db, $access['owner_pkey']);
}

// Get experiments for this project
$exp_rows = $db->get_results_prepared("
    SELECT
        e.pkey,
        e.userpkey,
        e.created_by,
        e.uuid,
        e.json,
        to_char(e.modified_timestamp AT TIME ZONE 'UTC', 'Mon DD, YYYY HH24:MI') as modified_date,
        EXTRACT(EPOCH FROM e.modified_timestamp)::integer as modified_timestamp
    FROM straboexp.experiment e
    WHERE e.project_pkey = $1
    ORDER BY e.modified_timestamp DESC
", array($project_pkey));

$experiments = [];
foreach ($exp_rows as $exp_row) {
    $exp = new stdClass();
    $exp->pkey = (int)$exp_row->pkey;
    $exp->uuid = $exp_row->uuid;
    $exp->modified_date = $exp_row->modified_date;
    $exp->modified_timestamp = (int)$exp_row->modified_timestamp;
    $exp->can_edit = exp_access_can_edit_experiment($access, $exp_row, $userpkey);
    $exp->can_delete = $exp->can_edit && exp_access_delete_refusal($db, $userpkey, $row, $exp_row) === '';
    if (($access['role'] !== null && !$access['is_owner']) || !empty($exp_row->created_by)) {
        $exp->entered_by = exp_access_person($db, exp_access_entered_by($exp_row));
    }

    // Extract useful info from experiment JSON
    if (!empty($exp_row->json)) {
        $json_data = json_decode($exp_row->json);
        if ($json_data) {
            // Overlay strabosamples.* spine edits onto the embedded sample so
            // any sample fields surfaced here reflect Samples-app edits
            // (consistency with download_project.php). Owner is e.userpkey.
            require_once(__DIR__ . '/../lib/sample_overlay.php');
            experimental_sample_overlay_apply($json_data, $db, (int)$exp_row->userpkey);

            // Get experiment ID from JSON
            $exp->id = isset($json_data->experiment_id) ? $json_data->experiment_id : null;

            // Get apparatus type from apparatus section
            if (isset($json_data->apparatus) && isset($json_data->apparatus->apparatus_type)) {
                $exp->apparatus_type = $json_data->apparatus->apparatus_type;
            } else {
                $exp->apparatus_type = null;
            }

            // Get sample name if available
            if (isset($json_data->sample) && isset($json_data->sample->sample_id)) {
                $exp->sample_id = $json_data->sample->sample_id;
            }
        }
    }

    $experiments[] = $exp;
}

$project->experiments = $experiments;

echo json_encode($project, JSON_PRETTY_PRINT);
