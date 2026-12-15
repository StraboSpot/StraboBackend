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
 *              With project=<project pkey>: the samples that may be linked in
 *              that project, for anyone who may add or change experiments in
 *              it (experimental/lib/exp_samples.php has the rule). In a
 *              research group's project: the caller's own and the ones used
 *              in the group's projects; otherwise the project owner's.
 *              Each sample says linkable, and owner_name when it is someone
 *              else's; group = the research group or null; owner_name = the
 *              project's owner when that is not the caller.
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

$projectPkey = isset($_GET['project']) ? (int)$_GET['project'] : 0;
if ($projectPkey > 0) {
    include_once("adminkeys.php");
    require_once("experimental/lib/exp_samples.php");
    $found = exp_access_project($db, $userpkey, $projectPkey, in_array($userpkey, $admin_pkeys));
    if ($found === null || !$found['access']['can_add']) {
        http_response_code(404);
        echo json_encode(['error' => 'Project not found or access denied']);
        exit;
    }
    $list = exp_samples_list($db, $neodb, $userpkey, $found['project'], $found['access']);
    $out = array('samples' => $list['samples'], 'count' => count($list['samples']), 'viewer_pkey' => $userpkey,
        'project_owner' => $found['access']['owner_pkey'], 'group' => $list['group']);
    if (!$found['access']['is_owner']) {
        $out['owner_name'] = exp_access_person($db, $found['access']['owner_pkey']);
    }
    echo json_encode($out, JSON_PRETTY_PRINT);
    exit;
}

$svc = new StraboSamplesService($db, $neodb);
$svc->setUserpkey($userpkey);
$samples = $svc->listMySamples(array('include_subsystem_flags' => true));
foreach ($samples as &$s) {
    $s['linkable'] = (int)$s['userpkey'] === $userpkey;
}
unset($s);
$out = array('samples' => $samples, 'count' => count($samples), 'viewer_pkey' => $userpkey);
echo json_encode($out, JSON_PRETTY_PRINT);
