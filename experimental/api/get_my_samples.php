<?php
/**
 * File: get_my_samples.php
 * Description: StraboSamples picker list for "Link Sample From
 *              StraboSamples" (Exp_StraboSamples_Linking.md §5.4). Returns
 *              the session user's spine samples (own + accepted
 *              collaborator-on) with the flags the picker needs: slice
 *              presence (lock rule) + experimental link count. The Exp web
 *              app uses session auth, not the JWT /samplesjwtdb/ routes the
 *              desktop apps call.
 *
 *              With project=<project pkey> for a project that belongs to
 *              someone else (a research group's project, where the caller
 *              may add or change experiments): the samples of the project's
 *              OWNER, since every sample of that project is theirs. The
 *              answer then carries viewer_pkey = the owner and owner_name.
 *
 * Returns: { "samples": [...], "count": N }
 * Requires login.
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

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$userpkey = (int)$_SESSION['userpkey'];

include("prepare_connections.php");
require_once("samplesdb/services/StraboSamplesService.php");

// A project of someone else that the caller works in: its owner's samples
$listFor = $userpkey;
$ownerName = null;
$projectPkey = isset($_GET['project']) ? (int)$_GET['project'] : 0;
if ($projectPkey > 0) {
    include_once("adminkeys.php");
    require_once("experimental/lib/exp_access.php");
    $found = exp_access_project($db, $userpkey, $projectPkey, in_array($userpkey, $admin_pkeys));
    if ($found === null || !$found['access']['can_add']) {
        http_response_code(404);
        echo json_encode(['error' => 'Project not found or access denied']);
        exit;
    }
    if (!$found['access']['is_owner']) {
        $listFor = (int)$found['access']['owner_pkey'];
        $ownerName = exp_access_person($db, $listFor);
    }
}

$svc = new StraboSamplesService($db, $neodb);
$svc->setUserpkey($listFor);

$samples = $svc->listMySamples(array('include_subsystem_flags' => true));
if ($listFor !== $userpkey) {
    // The owner's own samples only, not the ones others share with them
    $samples = array_values(array_filter($samples, function ($s) use ($listFor) {
        return (int)$s['userpkey'] === $listFor;
    }));
}

// viewer_pkey lets the picker distinguish own vs collaborated samples (the
// Exp Vue app has no client-side auth store to compare against). For a
// project of someone else it is the owner: their samples are the linkable ones.
$out = array(
    'samples'     => $samples,
    'count'       => count($samples),
    'viewer_pkey' => $listFor,
);
if ($ownerName !== null) {
    $out['owner_name'] = $ownerName;
}
echo json_encode($out, JSON_PRETTY_PRINT);
