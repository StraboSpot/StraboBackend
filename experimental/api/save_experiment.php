<?php
/**
 * File: save_experiment.php
 * Description: Creates or updates an experiment
 *
 * POST body (JSON):
 *   project_pkey - Parent project pkey (required for new experiments)
 *   pkey         - Experiment pkey (optional - if provided, updates existing)
 *   experiment_id - Experiment ID string (optional)
 *   data         - Full LAPS data object with sections: facility, apparatus, daq, sample, experiment, data
 *   save_token   - (updates) the save_token get_experiment.php gave. When someone
 *                  else saved the experiment since, the save is refused with
 *                  409 and nothing is changed. Without it there is no check.
 *
 * Who may save is decided in experimental/lib/exp_access.php: the project's
 * owner, an Editor of its research group, a Contributor for a new experiment
 * or one they entered, and site admins. The experiment always belongs to the
 * project's owner.
 *
 * Returns the saved experiment data on success.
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

// Require login
if ($_SESSION['loggedin'] != "yes") {
    http_response_code(401);
    echo json_encode(['error' => 'Authentication required']);
    exit;
}

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$userpkey = $_SESSION['userpkey'];

// Parse JSON body
$input = json_decode(file_get_contents('php://input'), false);
if (!$input) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON body']);
    exit;
}

include_once("adminkeys.php");
include("prepare_connections.php");
include_once("includes/UUID.php");
include_once("experimental/api/update_keywords.php");
include_once("experimental/lib/sample_sync.php");
require_once("experimental/lib/exp_access.php");

$is_admin = in_array($userpkey, $admin_pkeys);
$uuid_gen = new UUID();

// Get experiment ID from input or from data section
$experiment_id = '';
if (!empty($input->experiment_id)) {
    $experiment_id = pg_escape_string(trim($input->experiment_id));
} elseif (!empty($input->data->experiment->id)) {
    $experiment_id = pg_escape_string(trim($input->data->experiment->id));
}

// Prepare JSON data for storage
$json_data = new stdClass();

// Copy LAPS sections if provided
if (!empty($input->data)) {
    if (isset($input->data->facility)) $json_data->facility = $input->data->facility;
    if (isset($input->data->apparatus)) $json_data->apparatus = $input->data->apparatus;
    if (isset($input->data->daq)) $json_data->daq = $input->data->daq;
    if (isset($input->data->sample)) $json_data->sample = $input->data->sample;
    if (isset($input->data->experiment)) $json_data->experiment = $input->data->experiment;
    if (isset($input->data->data)) $json_data->data = $input->data->data;
}

// Check if updating existing experiment
if (!empty($input->pkey)) {
    $experiment_pkey = (int)$input->pkey;

    // The experiment, and whether the caller may change it
    $found = exp_access_experiment($db, $userpkey, $experiment_pkey, $is_admin);
    if ($found === null || !$found['can_read']) {
        http_response_code(404);
        echo json_encode(['error' => 'Experiment not found or access denied']);
        exit;
    }
    if (!$found['can_edit']) {
        http_response_code(403);
        echo json_encode(['error' => $found['access']['role'] === 'contributor'
            ? 'As a Contributor you can change only the experiments you entered.'
            : 'You do not have permission to change this experiment.']);
        exit;
    }
    $row = $found['experiment'];

    // Someone else saved since this copy was loaded: refuse, change nothing
    if (isset($input->save_token) && is_string($input->save_token) && $input->save_token !== '') {
        $current_token = $db->get_var_prepared(
            "SELECT modified_timestamp::text FROM straboexp.experiment WHERE pkey = $1", array($experiment_pkey));
        if ($current_token !== $input->save_token) {
            $saved_by = exp_access_person($db, !empty($row->modified_by) ? $row->modified_by : exp_access_entered_by($row));
            $when = $db->get_var_prepared(
                "SELECT to_char(modified_timestamp AT TIME ZONE 'UTC', 'Mon DD, YYYY HH24:MI') FROM straboexp.experiment WHERE pkey = $1",
                array($experiment_pkey));
            http_response_code(409);
            echo json_encode([
                'error'    => 'This experiment was saved by ' . ($saved_by !== '' ? $saved_by : 'someone else')
                    . ' after you opened it (' . $when . ' UTC). Your changes were not saved, so that theirs are not lost.'
                    . ' Download your version to keep it, then open the experiment again and enter your changes there.',
                'conflict' => true,
                'saved_by' => $saved_by,
                'saved_at' => $when,
            ]);
            exit;
        }
    }

    // Version snapshot BEFORE overwriting the experiment (restores the
    // pre-Vue-rewrite inEditExperiment behavior). Log-and-continue: a
    // snapshot failure must not block the save.
    try {
        include_once("expdb/straboexpclass.php");
        $exp = new StraboExp($neodb, $userpkey, $db);
        $exp->setuuid($uuid_gen);
        $exp->createProjectVersion((int)$row->project_pkey);
    } catch (Exception $e) {
        error_log("Failed to create version backup before updating experiment $experiment_pkey: " . $e->getMessage());
    }

    // Sync the normalized sample rows (one per experiment, anchored on
    // experiment_pkey). The incoming sample.strabo_id expresses LINK INTENT
    // (Exp_StraboSamples_Linking.md D3): absent = keep current identity,
    // explicit null = unlink (fresh mint), a spine id the user owns =
    // link/relink. Keyed on the experiment OWNER's userpkey (matches
    // delete_experiment.php — admin edits must not re-home the sample or
    // validate links against the admin's spine).
    $owner_userpkey = (int)$row->userpkey;
    $sample_obj = isset($json_data->sample) ? $json_data->sample : null;
    $strabo_id = exp_sample_sync($db, $uuid_gen, $experiment_pkey, $owner_userpkey, $sample_obj, $neodb);
    if ($strabo_id !== null && is_object($json_data->sample)) {
        $json_data->sample->strabo_id = $strabo_id;
    } elseif (is_object($json_data->sample) && isset($json_data->sample->strabo_id)) {
        // Sync judged the sample contentless (rows removed) — drop the
        // round-tripped strabo_id so the stored JSON heals too.
        unset($json_data->sample->strabo_id);
    }

    $json_string = json_encode($json_data);

    // Update experiment (access was decided above). clock_timestamp, not
    // NOW(): two saves must never carry the same time, the save_token is it.
    $db->prepare_query("
        UPDATE straboexp.experiment SET
            id = $1,
            json = $2,
            modified_timestamp = clock_timestamp(),
            modified_by = $4
        WHERE pkey = $3
    ", array($experiment_id, $json_string, $experiment_pkey, (int)$userpkey));

    // Update parent project's full-text search keywords
    updateExpProjectKeywords($db, (int)$row->project_pkey);

    // StraboSearch live-sync (§5.3): re-extract this experiment's index row
    // AFTER the UPDATE commits. Keys on the experiment OWNER from the source
    // row (never the session user — admin edits must land under e.userpkey).
    require_once __DIR__ . '/../../searchdb/sync/StraboSearchSync.php';
    StraboSearchSync::touchExperiment($db, $experiment_pkey);

    // Return updated experiment
    $result = new stdClass();
    $result->pkey = $experiment_pkey;
    $result->experiment_id = $experiment_id;
    $result->uuid = $row->uuid;
    $result->project_pkey = (int)$row->project_pkey;
    $result->strabo_id = $strabo_id;
    $result->save_token = $db->get_var_prepared(
        "SELECT modified_timestamp::text FROM straboexp.experiment WHERE pkey = $1", array($experiment_pkey));
    $result->success = true;
    $result->message = 'Experiment updated successfully';

} else {
    // Create new experiment - project_pkey is required
    if (empty($input->project_pkey)) {
        http_response_code(400);
        echo json_encode(['error' => 'Project pkey is required for new experiments']);
        exit;
    }

    $project_pkey = (int)$input->project_pkey;

    // The project, and whether the caller may add to it
    $found = exp_access_project($db, $userpkey, $project_pkey, $is_admin);
    if ($found === null || !$found['access']['can_read']) {
        http_response_code(404);
        echo json_encode(['error' => 'Project not found or access denied']);
        exit;
    }
    if (!$found['access']['can_add']) {
        http_response_code(403);
        echo json_encode(['error' => 'You do not have permission to add experiments to this project.']);
        exit;
    }
    $project_row = $found['project'];
    // The new experiment belongs to the project's owner, whoever enters it
    // (a research group member, or an admin); created_by keeps who did.
    $owner_userpkey = (int)$project_row->userpkey;

    // Version snapshot BEFORE adding the experiment (restores the
    // pre-Vue-rewrite inNewExperiment behavior). Log-and-continue.
    try {
        include_once("expdb/straboexpclass.php");
        $exp = new StraboExp($neodb, $userpkey, $db);
        $exp->setuuid($uuid_gen);
        $exp->createProjectVersion($project_pkey);
    } catch (Exception $e) {
        error_log("Failed to create version backup before adding experiment to project $project_pkey: " . $e->getMessage());
    }

    // Generate new pkey and uuid
    $experiment_pkey = (int)$db->get_var("SELECT nextval('straboexp.experiment_pkey_seq')");
    $uuid = $uuid_gen->v4();

    // Pre-mint the strabo_id and embed it in the JSON, but do NOT write the
    // normalized sample rows yet: straboexp.sample.experiment_pkey has an FK
    // to straboexp.experiment, so the experiment row must be inserted first.
    // exp_sample_sync() reuses the embedded id instead of minting its own.
    // Only when actual sample metadata was entered — the Vue Add page always
    // sends a sample key (empty {} when untouched), and PHP's empty() is
    // false for ANY object, so an object-presence check alone would mint a
    // junk sample for every experiment saved without sample data.
    //
    // LINK INTENT exception (Exp_StraboSamples_Linking.md D3): an incoming
    // strabo_id that resolves to a spine sample this user owns is a
    // deliberate link (picker selection, or Load Data carryover of a linked
    // sample) and is preserved instead of overwritten with a fresh mint.
    $sample_obj = isset($json_data->sample) ? $json_data->sample : null;
    if (exp_sample_has_data($sample_obj)) {
        $intent = exp_sample_link_intent($db, $sample_obj, $owner_userpkey);
        if (!($intent['mode'] === 'id' && $intent['spine_owned'])) {
            $sample_obj->strabo_id = $uuid_gen->v4();
        }
    } elseif (is_object($sample_obj) && isset($sample_obj->strabo_id)) {
        // Contentless sample carrying a round-tripped id (e.g. loaded from
        // a previous experiment's JSON) — don't persist the stale id.
        unset($sample_obj->strabo_id);
    }

    $json_string = json_encode($json_data);

    // Insert new experiment
    $db->prepare_query("
        INSERT INTO straboexp.experiment (pkey, project_pkey, userpkey, id, created_timestamp, modified_timestamp, json, uuid, created_by, modified_by)
        VALUES ($1, $2, $3, $4, NOW(), NOW(), $5, $6, $7, $7)
    ", array($experiment_pkey, $project_pkey, $owner_userpkey, $experiment_id, $json_string, $uuid, (int)$userpkey));

    // Normalized sample rows (straboexp.sample + children + strabosamples spine)
    $strabo_id = exp_sample_sync($db, $uuid_gen, $experiment_pkey, $owner_userpkey, $sample_obj, $neodb);

    // Update parent project's full-text search keywords
    updateExpProjectKeywords($db, $project_pkey);

    // StraboSearch live-sync (§5.3): index the new experiment.
    require_once __DIR__ . '/../../searchdb/sync/StraboSearchSync.php';
    StraboSearchSync::touchExperiment($db, $experiment_pkey);

    // Return created experiment
    $result = new stdClass();
    $result->pkey = (int)$experiment_pkey;
    $result->experiment_id = $experiment_id;
    $result->uuid = $uuid;
    $result->project_pkey = $project_pkey;
    $result->strabo_id = $strabo_id;
    $result->success = true;
    $result->message = 'Experiment created successfully';
}

echo json_encode($result, JSON_PRETTY_PRINT);
