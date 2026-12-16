<?php
/**
 * File: activate_version.php
 * Description: Restores (activates) a saved project version. Rebuilds the
 *              pre-Vue-rewrite experimental/activate_version.php deleted in
 *              7df1cfc. Link-navigated from versioning.php, so it responds
 *              with a redirect rather than JSON.
 *
 * Query params:
 *   p - straboexp.versions pkey (required; must belong to the session user)
 *
 * Snapshots the CURRENT project state first (so activation is undoable),
 * then restores the selected version. restoreVersion() handles the
 * strabosamples-spine teardown for samples that don't come back.
 */

// Change to root directory for proper include path resolution
chdir('../..');

session_start();

// Check session timeout
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY'] > 7200)) {
    $_SESSION['loggedin'] = "no";
}
$_SESSION['LAST_ACTIVITY'] = time();

// Require login
if ($_SESSION['loggedin'] != "yes") {
    header("Location: /login");
    exit;
}

$userpkey = $_SESSION['userpkey'];

$version_pkey = isset($_GET['p']) ? (int)$_GET['p'] : 0;
if ($version_pkey <= 0) {
    http_response_code(400);
    exit("version not specified.");
}

include("prepare_connections.php");
include_once("includes/UUID.php");
include_once("expdb/straboexpclass.php");

$exp = new StraboExp($neodb, $userpkey, $db);
$uuid_gen = new UUID();
$exp->setuuid($uuid_gen);

$uuid = $db->get_var_prepared(
    "SELECT uuid FROM straboexp.versions WHERE pkey = $1 AND userpkey = $2",
    array($version_pkey, $userpkey)
);
if (empty($uuid)) {
    http_response_code(404);
    exit("version not found on server.");
}

// Snapshot the CURRENT state before restoring, so the activation itself
// can be undone from versioning.php.
$project_pkey = $db->get_var_prepared(
    "SELECT pkey FROM straboexp.project WHERE uuid = $1 AND userpkey = $2",
    array($uuid, $userpkey)
);
// While the project is in someone else's research group, a restore may not
// drop experiments that others entered (the same rule as deleting them)
require_once("experimental/lib/exp_access.php");
$in_group = empty($project_pkey) ? null : exp_access_others_group($db, $userpkey, $uuid);
if ($in_group !== null) {
    $snapshot = json_decode((string)$db->get_var_prepared(
        "SELECT json FROM straboexp.versions WHERE pkey = $1 AND userpkey = $2", array($version_pkey, $userpkey)));
    $kept = array();
    foreach ((isset($snapshot->experiments) && is_array($snapshot->experiments) ? $snapshot->experiments : array()) as $x) {
        $key = (int)(isset($x->created_by) ? $x->created_by : 0) . '|' . (isset($x->experimentid) ? $x->experimentid : '');
        $kept[$key] = (isset($kept[$key]) ? $kept[$key] : 0) + 1;
    }
    $lost = array();
    foreach ((array)$db->get_results_prepared("SELECT id, userpkey, created_by FROM straboexp.experiment WHERE project_pkey = $1", array((int)$project_pkey)) as $x) {
        $by = exp_access_entered_by($x);
        $key = $by . '|' . $x->id;
        if ($by === (int)$userpkey) continue;
        if (!empty($kept[$key])) {
            $kept[$key]--;
        } else {
            $lost[] = '"' . $x->id . '" (entered by ' . exp_access_person($db, $by) . ')';
        }
    }
    if (count($lost) > 0) {
        $_SESSION['rg_result'] = array('gid' => -1, 'ok' => false, 'text' => 'This version was not restored: it does not contain '
            . implode(', ', $lost) . '. While the project is in the research group "' . $in_group['name']
            . '", only the group\'s owner, ' . exp_access_person($db, $in_group['owner_pkey']) . ', can agree to delete what others entered.');
        header("Location: /my_experimental_data");
        exit;
    }
}

if (!empty($project_pkey)) {
    $exp->createProjectVersion((int)$project_pkey);
}

if (!$exp->restoreVersion($version_pkey)) {
    http_response_code(404);
    exit("version not found on server.");
}

// StraboSearch live-sync (§5.3): the restore replaced the project's whole
// experiment set (and its samples fan-out) — rebuild the index slice. The
// project row was recreated with a NEW pkey; re-resolve it by uuid.
$restored_pkey = $db->get_var_prepared(
    "SELECT pkey FROM straboexp.project WHERE uuid = $1 AND userpkey = $2",
    array($uuid, $userpkey)
);
if (!empty($restored_pkey)) {
    require_once __DIR__ . '/../../searchdb/sync/StraboSearchSync.php';
    StraboSearchSync::touchExpProject($db, (int)$restored_pkey);
}

header("Location: /my_experimental_data");
