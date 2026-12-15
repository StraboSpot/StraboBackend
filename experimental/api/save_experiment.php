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
 *   sections     - (updates, the web app's way, in place of data) only the
 *                  sections that were changed: facility_apparatus {facility,
 *                  apparatus}, daq, sample, setup (experiment without its
 *                  protocol), protocol (the list), data
 *   section_tokens - the section_tokens get_experiment.php gave. A sent
 *                  section that someone else changed since is refused and the
 *                  others are saved: 200 with saved / refused (and partial),
 *                  or 409 when nothing could be saved. See lib/exp_sections.php.
 *
 * An update to an experiment that was deleted meanwhile answers 410 and says
 * who deleted it.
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
include_once("experimental/lib/exp_samples.php");
require_once("experimental/lib/exp_access.php");
require_once("experimental/lib/exp_sections.php");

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
        // Deleted while this person had it open? Say so, and by whom, when
        // the caller can still read the project it was in.
        $gone = $found === null ? $db->get_row_prepared(
            "SELECT l.by_user, l.experiment_id, to_char(l.at AT TIME ZONE 'UTC', 'Mon DD, YYYY HH24:MI') AS at_text, p.pkey AS project_pkey
             FROM straboexp.collab_log l JOIN straboexp.project p ON p.uuid::text = l.project_uuid
             WHERE l.kind = 'deleted' AND l.experiment_pkey = $1 ORDER BY l.id DESC LIMIT 1", array($experiment_pkey)) : null;
        if ($gone && !empty($gone->project_pkey)) {
            $in = exp_access_project($db, $userpkey, (int)$gone->project_pkey, $is_admin);
            if ($in !== null && $in['access']['can_read']) {
                $who = exp_access_person($db, (int)$gone->by_user);
                http_response_code(410);
                echo json_encode([
                    'error'   => 'This experiment was deleted by ' . ($who !== '' ? $who : 'someone else') . ' while you had it open ('
                        . $gone->at_text . ' UTC), so your changes could not be saved. Download your version to keep it.'
                        . ' The project\'s owner can bring the experiment back from the project\'s versions.',
                    'deleted' => true,
                    'deleted_by' => $who,
                ]);
                exit;
            }
        }
        // Or did its project leave the research group, which kept a copy?
        $copy = null;
        if ($found !== null) {
            require_once("experimental/lib/ExpProjectCopy.php");
            $copy = ExpProjectCopy::reachableCopy($db, $userpkey, $found['project']->uuid);
        }
        http_response_code(404);
        echo json_encode($copy === null ? ['error' => 'Experiment not found or access denied'] : [
            'error' => 'This project left the research group while you had the experiment open, so your changes could not be saved here.'
                . ' The group has its own copy of the project, "' . $copy['name'] . '". Download your version to keep it, then open the experiment'
                . ' in the copy (under My StraboExperimental Data) and enter your changes there.',
            'moved' => true,
        ]);
        exit;
    }
    if (!$found['can_edit']) {
        http_response_code(403);
        echo json_encode(['error' => $found['access']['role'] === 'contributor'
            ? 'As a Contributor you can change only the experiments you entered.'
            : 'You do not have permission to change this experiment.']);
        exit;
    }

    // From here to the write, one save at a time on this experiment: the
    // check below and the write are one step. Read the row again under the lock.
    exp_sections_lock($db, $experiment_pkey);
    $row = $db->get_row_prepared("SELECT * FROM straboexp.experiment WHERE pkey = $1", array($experiment_pkey));
    if (!$row || empty($row->pkey)) {
        http_response_code(404);
        echo json_encode(['error' => 'Experiment not found or access denied']);
        exit;
    }
    $log_base = array('project_uuid' => $found['project']->uuid, 'experiment_pkey' => $experiment_pkey,
        'experiment_uuid' => $row->uuid, 'experiment_id' => $row->id, 'by_user' => (int)$userpkey);

    $stored_doc = exp_sections_doc($row->json);
    $tokens_before = exp_sections_tokens($stored_doc);
    $section_names = exp_sections_names();
    $by_section = isset($input->sections) && is_object($input->sections);
    $applied = array();
    $refused = array();

    if ($by_section) {
        // The web app's save: only the sections this person changed, each with
        // the token it had when their page loaded it. A section someone else
        // changed since is refused; the others are saved.
        $base = isset($input->section_tokens) && is_object($input->section_tokens) ? get_object_vars($input->section_tokens) : array();
        foreach ($section_names as $section => $label) {
            if (!property_exists($input->sections, $section)) {
                continue;
            }
            $incoming = $input->sections->$section;
            $same_as_loaded = !isset($base[$section]) || !is_string($base[$section]) || $base[$section] === $tokens_before[$section];
            // Changed by someone else, but to exactly what this save holds: nothing to refuse
            if ($same_as_loaded || md5(exp_sections_canonical($incoming)) === $tokens_before[$section]) {
                $applied[] = $section;
                continue;
            }
            $saved = exp_sections_saved($row, $section);
            $refused[] = array(
                'section'  => $section,
                'label'    => $label,
                'saved_by' => exp_access_person($db, $saved['by']),
                'saved_at' => exp_sections_when($db, $saved['at']),
            );
            exp_collab_log($db, 'collision', $log_base + array('section' => $section, 'other_user' => $saved['by'], 'other_at' => $saved['at']));
        }

        $refused_text = '';
        if (count($refused) > 0) {
            $parts = array();
            foreach ($refused as $r) {
                $parts[] = $r['label'] . ' (saved by ' . ($r['saved_by'] !== '' ? $r['saved_by'] : 'someone else')
                    . ($r['saved_at'] !== '' ? ', ' . $r['saved_at'] . ' UTC' : '') . ')';
            }
            $refused_text = 'Not saved: ' . implode('; ', $parts) . '. '
                . (count($refused) === 1 ? 'That section was' : 'Those sections were')
                . ' changed by someone else after you opened the experiment, and your version was not written over theirs.'
                . ' Download your version to keep it, then open the experiment again and enter your changes there.';
        }

        if (count($applied) === 0) {
            if (count($refused) > 0) {
                http_response_code(409);
                echo json_encode(['error' => $refused_text, 'conflict' => true, 'saved' => array(), 'refused' => $refused,
                    'section_tokens' => $tokens_before]);
                exit;
            }
            // Nothing was sent to save
            echo json_encode(['success' => true, 'pkey' => $experiment_pkey, 'experiment_id' => $row->id, 'uuid' => $row->uuid,
                'project_pkey' => (int)$row->project_pkey, 'saved' => array(), 'refused' => array(),
                'section_tokens' => $tokens_before, 'save_token' => $row->modified_timestamp, 'message' => 'Nothing to save']);
            exit;
        }

        // The stored document with the saved sections put in
        $json_data = $stored_doc;
        foreach ($applied as $section) {
            exp_sections_put($json_data, $section, $input->sections->$section);
        }
        // The experiment's ID is part of the Experimental Setup section
        if (!in_array('setup', $applied, true)) {
            $experiment_id = $row->id;
        } elseif ($experiment_id === '' && isset($json_data->experiment->id) && is_string($json_data->experiment->id)) {
            $experiment_id = pg_escape_string(trim($json_data->experiment->id));
        }
    } elseif (isset($input->save_token) && is_string($input->save_token) && $input->save_token !== '') {
        // A whole-experiment save with a token: someone else saved since this
        // copy was loaded, so refuse and change nothing
        if ($row->modified_timestamp !== $input->save_token) {
            $by = !empty($row->modified_by) ? (int)$row->modified_by : exp_access_entered_by($row);
            $saved_by = exp_access_person($db, $by);
            $when = exp_sections_when($db, $row->modified_timestamp);
            exp_collab_log($db, 'collision', $log_base + array('section' => 'whole', 'other_user' => $by, 'other_at' => $row->modified_timestamp));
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
    // explicit null = unlink (fresh mint), a spine id the user may link
    // (exp_samples.php) = link/relink. Keyed on the experiment OWNER's userpkey (matches
    // delete_experiment.php — admin edits must not re-home the sample or
    // validate links against the admin's spine).
    // A save by section that does not carry the Sample section leaves the
    // sample alone: its rows, and what was changed on its StraboSamples page.
    $owner_userpkey = (int)$row->userpkey;
    if ($by_section && !in_array('sample', $applied, true)) {
        $strabo_id = isset($json_data->sample) && is_object($json_data->sample) && !empty($json_data->sample->strabo_id)
            ? $json_data->sample->strabo_id : null;
    } else {
        $sample_obj = isset($json_data->sample) ? $json_data->sample : null;
        $strabo_id = exp_sample_sync($db, $uuid_gen, $experiment_pkey, $owner_userpkey, $sample_obj, $neodb,
            exp_samples_may_link($db, $userpkey, $found['project'], $found['access']));
        if ($strabo_id !== null && isset($json_data->sample) && is_object($json_data->sample)) {
            $json_data->sample->strabo_id = $strabo_id;
        } elseif (isset($json_data->sample) && is_object($json_data->sample) && isset($json_data->sample->strabo_id)) {
            // Sync judged the sample contentless (rows removed) — drop the
            // round-tripped strabo_id so the stored JSON heals too.
            unset($json_data->sample->strabo_id);
        }
    }

    $json_string = json_encode($json_data);

    // Who saved which section last: every section this save changed
    $stamp = $db->get_var("SELECT clock_timestamp()::text");
    $tokens_after = exp_sections_tokens(exp_sections_doc($json_string));
    $meta = !empty($row->section_meta) ? json_decode($row->section_meta, true) : array();
    $meta = is_array($meta) ? $meta : array();
    foreach ($tokens_after as $section => $token) {
        if ($token !== $tokens_before[$section]) {
            $meta[$section] = array('by' => (int)$userpkey, 'at' => $stamp);
        }
    }

    // Update experiment (access was decided above). clock_timestamp, not
    // NOW(): two saves must never carry the same time, the save_token is it.
    $db->prepare_query("
        UPDATE straboexp.experiment SET
            id = $1,
            json = $2,
            modified_timestamp = $5::timestamptz,
            modified_by = $4,
            section_meta = $6::jsonb
        WHERE pkey = $3
    ", array($experiment_id, $json_string, $experiment_pkey, (int)$userpkey, $stamp, json_encode((object)$meta)));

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
    $result->section_tokens = $tokens_after;
    $result->success = true;
    $result->message = 'Experiment updated successfully';
    if ($by_section) {
        $result->saved = $applied;
        $result->refused = $refused;
        if (count($refused) > 0) {
            $labels = array();
            foreach ($applied as $section) {
                $labels[] = $section_names[$section];
            }
            $result->partial = true;
            $result->message = 'Saved: ' . implode(', ', $labels) . '. ' . $refused_text;
        }
    }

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
    // strabo_id that resolves to a spine sample this user may link is a
    // deliberate link (picker selection, or Load Data carryover of a linked
    // sample) and is preserved instead of overwritten with a fresh mint.
    $sample_obj = isset($json_data->sample) ? $json_data->sample : null;
    $may_link = exp_samples_may_link($db, $userpkey, $found['project'], $found['access']);
    if (exp_sample_has_data($sample_obj)) {
        $target = exp_sample_link_target($db, $sample_obj, $owner_userpkey, $may_link);
        $sample_obj->strabo_id = $target !== null ? $target['id'] : $uuid_gen->v4();
        if ($target !== null && $target['owner'] !== $owner_userpkey) {
            $sample_obj->strabo_owner = $target['owner'];
        } else {
            unset($sample_obj->strabo_owner);
        }
    } elseif (is_object($sample_obj) && isset($sample_obj->strabo_id)) {
        // Contentless sample carrying a round-tripped id (e.g. loaded from
        // a previous experiment's JSON) — don't persist the stale id.
        unset($sample_obj->strabo_id);
        unset($sample_obj->strabo_owner);
    }

    $json_string = json_encode($json_data);

    // Insert new experiment
    $db->prepare_query("
        INSERT INTO straboexp.experiment (pkey, project_pkey, userpkey, id, created_timestamp, modified_timestamp, json, uuid, created_by, modified_by)
        VALUES ($1, $2, $3, $4, NOW(), NOW(), $5, $6, $7, $7)
    ", array($experiment_pkey, $project_pkey, $owner_userpkey, $experiment_id, $json_string, $uuid, (int)$userpkey));

    // Normalized sample rows (straboexp.sample + children + strabosamples spine)
    $strabo_id = exp_sample_sync($db, $uuid_gen, $experiment_pkey, $owner_userpkey, $sample_obj, $neodb, $may_link);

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

// Someone else's project: if it is in a research group, the group will keep a
// copy when the project is taken out
if ((int)$userpkey !== (int)$found['project']->userpkey) {
    try {
        RgProjects::noteWork(exp_access_db($db), 'experimental', $found['project']->uuid);
    } catch (Exception $e) {
        error_log('research groups: work in ' . $found['project']->uuid . ' not noted: ' . $e->getMessage());
    }
}

echo json_encode($result, JSON_PRETTY_PRINT);
