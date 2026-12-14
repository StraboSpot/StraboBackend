<?php
/**
 * File: editing.php
 * Description: Who has an experiment open for editing. The edit page calls
 *   this on opening and every half minute while it is open, and once more on
 *   closing.
 *
 * POST body (JSON): pkey (experiment), action "here" (default) or "gone"
 *
 * Answers (to people who may change the experiment only):
 *   others         - the other people who have it open now: name, minutes
 *   save_token, section_tokens - as get_experiment.php gives them now, so the
 *                    page sees that someone saved
 *   section_saved  - per section: who saved it last (name, at)
 *
 * It does not count as activity for the session's idle time: an open page
 * left alone still times out.
 */

chdir('../..');
session_start();
header('Content-type: application/json');
header('Cache-Control: no-store');

$idle = isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY'] > 7200);
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] != "yes" || $idle) {
    http_response_code(401);
    echo json_encode(['error' => 'Authentication required']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}
$userpkey = $_SESSION['userpkey'];
// Nothing below writes to the session
session_write_close();

$input = json_decode(file_get_contents('php://input'), false);
$experiment_pkey = is_object($input) && isset($input->pkey) ? (int)$input->pkey : 0;
$action = is_object($input) && isset($input->action) && $input->action === 'gone' ? 'gone' : 'here';
if ($experiment_pkey <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Experiment pkey is required']);
    exit;
}

include_once("adminkeys.php");
include("prepare_connections.php");
require_once("experimental/lib/exp_access.php");
require_once("experimental/lib/exp_sections.php");

$is_admin = in_array($userpkey, $admin_pkeys);

if ($action === 'gone') {
    // Only ever the caller's own row
    exp_editing_gone($db, $experiment_pkey, $userpkey);
    echo json_encode(['success' => true]);
    exit;
}

$found = exp_access_experiment($db, $userpkey, $experiment_pkey, $is_admin);
if ($found === null || !$found['can_edit']) {
    http_response_code(404);
    echo json_encode(['error' => 'Experiment not found or access denied', 'gone' => true]);
    exit;
}
$row = $found['experiment'];

exp_editing_here($db, $experiment_pkey, $userpkey);

$saved = array();
foreach (exp_sections_names() as $section => $label) {
    $s = exp_sections_saved($row, $section);
    $saved[$section] = array(
        'label' => $label,
        'name'  => exp_access_person($db, $s['by']),
        'mine'  => (int)$s['by'] === (int)$userpkey,
        'at'    => exp_sections_when($db, $s['at']),
    );
}

echo json_encode([
    'others'         => exp_editing_others($db, $experiment_pkey, $userpkey),
    'save_token'     => $row->modified_timestamp,
    'section_tokens' => exp_sections_tokens(exp_sections_doc($row->json)),
    'section_saved'  => $saved,
]);
