<?php
/**
 * Explicit spot deletes (POST /db/projectDeletions, type "spot"; honored by POST /db/datasetspots).
 *
 * A spot is deleted by being left out of its dataset's upload, and nothing remembered that: an
 * older copy of the dataset on another device put the spot back at its next upload. Checks:
 * recording a delete deletes nothing by itself; an upload that still carries an old copy of the
 * spot does not bring it back (and takes it off the server when it was still there); a copy
 * changed after the delete comes back and the delete is forgotten; "restored" forgets a delete;
 * only somebody who may change the spot's dataset records one (collaborators, read-only, halted);
 * a bad id is refused. Cleans up its spots and rows.
 *
 * Needs the fixtures of setup_test_data.php and the table change of sql/field_deletions_spot.sql.
 *
 * Usage: docker exec strabo-php php /srv/app/www/tests/collaboration/run_spot_deletion_tests.php
 */

chdir(__DIR__ . '/../../');

require_once('includes/config.inc.php');
require_once('db.php');

$baseUrl      = 'http://localhost/db';
$jwtBaseUrl   = 'http://localhost/jwtdb';
$loginUrl     = 'http://localhost/jwtauth/login.php';
$testPassword = 'testpass123';

$projectSolo   = '9999999901';
$projectCollab = '9999999902';
$projectHalted = '9999999903';
$datasetSolo1        = 8888888801;
$datasetCollabOwner  = 8888888802;
$datasetCollabEditor = 8888888803;
$datasetHaltedOwner  = 8888888804;

$owner    = 'owner@test.strabospot.org';
$editor   = 'editor@test.strabospot.org';
$readonly = 'readonly@test.strabospot.org';

$ownerPkey = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1", [$owner]);
if (!$ownerPkey) die("ERROR: Test users not found. Run setup_test_data.php first.\n");

$passed = 0;
$failed = 0;

function test($name, $ok, $details = '') {
    global $passed, $failed;
    if ($ok) { $passed++; echo "  \033[32mPASS\033[0m $name\n"; }
    else { $failed++; echo "  \033[31mFAIL\033[0m $name" . ($details !== '' ? "\n       $details" : '') . "\n"; }
}

function request($method, $url, $user, $data = null) {
    global $testPassword;
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    $headers = ['Content-Type: application/json'];
    if (is_array($user)) $headers[] = 'Authorization: Bearer ' . $user['bearer'];
    else curl_setopt($ch, CURLOPT_USERPWD, "$user:$testPassword");
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $response = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => json_decode($response, true), 'raw' => $response];
}

/** The ids of the spots the server holds in a dataset, sorted. */
function spotIds($dataset, $user) {
    global $baseUrl;
    $r = request('GET', "$baseUrl/datasetSpots/$dataset", $user);
    $ids = [];
    foreach ((is_array($r['body']) && isset($r['body']['features']) && is_array($r['body']['features']) ? $r['body']['features'] : []) as $f) $ids[] = (string)$f['properties']['id'];
    sort($ids);
    return $ids;
}

/** One spot as a device holds it: number n, last changed at $ts. */
function spot($n, $ts) {
    return [
        'type' => 'Feature',
        'geometry' => ['type' => 'Point', 'coordinates' => [-100.0 - $n / 1000, 40.0]],
        'properties' => ['id' => 9999999980000 + $n, 'name' => "Spot delete test $n", 'date' => gmdate('Y-m-d\TH:i:s.000\Z'), 'time' => gmdate('Y-m-d\TH:i:s.000\Z'), 'modified_timestamp' => $ts],
    ];
}
function sid($n) { return (string)(9999999980000 + $n); }

/** Uploads a dataset's whole content, as the apps do. */
function upload($dataset, $user, $spots) {
    global $baseUrl;
    return request('POST', "$baseUrl/datasetspots/$dataset", $user, ['type' => 'FeatureCollection', 'features' => $spots]);
}

function recorded($project, $user, $id) {
    global $baseUrl;
    $r = request('GET', "$baseUrl/projectDeletions/$project", $user);
    foreach (($r['body']['deletions'] ?? []) as $d) if ($d['type'] === 'spot' && (string)$d['id'] === (string)$id) return true;
    return false;
}

function deletions($project, $user, $body) {
    global $baseUrl;
    return request('POST', "$baseUrl/projectDeletions/$project", $user, $body);
}

$clean = function () use ($db, $ownerPkey, $baseUrl, $owner, $editor, $datasetSolo1, $datasetCollabOwner, $datasetCollabEditor, $datasetHaltedOwner) {
    $db->prepare_query("DELETE FROM field_deletions WHERE project_owner_user_pkey = $1 AND item_type = 'spot' AND item_id LIKE '99999999800%'", [$ownerPkey]);
    foreach ([[$datasetSolo1, $owner], [$datasetCollabOwner, $owner], [$datasetCollabEditor, $editor], [$datasetHaltedOwner, $owner]] as [$ds, $who]) request('DELETE', "$baseUrl/datasetSpots/$ds", $who);
};
$clean();

echo "\n\033[1mExplicit spot deletes\033[0m\n\n";

$t0 = (int)floor(microtime(true) * 1000) - 100000;

// One person, two devices (a project nobody shares).
$r = upload($datasetSolo1, $owner, [spot(1, $t0), spot(2, $t0)]);
test('S0 two spots go up', ($r['code'] == 200 || $r['code'] == 201) && spotIds($datasetSolo1, $owner) === [sid(1), sid(2)], "HTTP {$r['code']} {$r['raw']}");

$r = deletions($projectSolo, $owner, ['deletions' => [['type' => 'spot', 'id' => 9999999980001, 'deleted_at' => $t0 + 10]]]);
test('S1 the delete of spot 1 is recorded (a number id)', $r['code'] == 200 && ($r['body']['recorded'] ?? null) === 1 && ($r['body']['refused'] ?? null) === [], "HTTP {$r['code']} {$r['raw']}");
test('S2 GET lists it', recorded($projectSolo, $owner, sid(1)));
$g = request('GET', "$baseUrl/projectDeletions/$projectSolo", $owner);
test('S2b GET says the server records spot deletes ("types")', in_array('spot', $g['body']['types'] ?? [], true), $g['raw']);
test('S3 the record deletes nothing by itself', spotIds($datasetSolo1, $owner) === [sid(1), sid(2)]);

$r = upload($datasetSolo1, $owner, [spot(1, $t0), spot(2, $t0)]);
test('S4 an upload with the old copy takes spot 1 off the server and keeps spot 2', spotIds($datasetSolo1, $owner) === [sid(2)], "HTTP {$r['code']}, spots " . implode(',', spotIds($datasetSolo1, $owner)));

$r = upload($datasetSolo1, $owner, [spot(1, $t0 + 10), spot(2, $t0)]);
test('S5 a second device with an old copy does not bring it back (changed at the delete time counts as old)', spotIds($datasetSolo1, $owner) === [sid(2)], 'spots ' . implode(',', spotIds($datasetSolo1, $owner)));

$r = upload($datasetSolo1, $owner, [spot(1, $t0 + 20), spot(2, $t0)]);
test('S6 a copy changed after the delete comes back', spotIds($datasetSolo1, $owner) === [sid(1), sid(2)], 'spots ' . implode(',', spotIds($datasetSolo1, $owner)));
test('S7 and the delete is forgotten', !recorded($projectSolo, $owner, sid(1)));

deletions($projectSolo, $owner, ['deletions' => [['type' => 'spot', 'id' => sid(1), 'deleted_at' => $t0 + 30]]]);
$r = deletions($projectSolo, $owner, ['deletions' => [], 'restored' => [['type' => 'spot', 'id' => sid(1)]]]);
test('S8 "restored" forgets a delete', $r['code'] == 200 && ($r['body']['restored'] ?? null) === 1 && !recorded($projectSolo, $owner, sid(1)), "HTTP {$r['code']} {$r['raw']}");
upload($datasetSolo1, $owner, [spot(1, $t0 + 20), spot(2, $t0)]);
test('S9 the spot then goes up as any other', spotIds($datasetSolo1, $owner) === [sid(1), sid(2)]);

$r = deletions($projectSolo, $owner, ['deletions' => [['type' => 'spot', 'id' => sid(3), 'deleted_at' => $t0 + 10]]]);
upload($datasetSolo1, $owner, [spot(1, $t0 + 20), spot(2, $t0), spot(3, $t0)]);
test('S10 a delete recorded for a spot no longer on the server keeps an old copy out', $r['code'] == 200 && ($r['body']['recorded'] ?? null) === 1 && spotIds($datasetSolo1, $owner) === [sid(1), sid(2)], 'spots ' . implode(',', spotIds($datasetSolo1, $owner)));

// A shared project: the spot's dataset decides.
upload($datasetCollabOwner, $owner, [spot(11, $t0)]);
upload($datasetCollabEditor, $editor, [spot(12, $t0)]);
$r = deletions($projectCollab, $editor, ['deletions' => [['type' => 'spot', 'id' => sid(11), 'deleted_at' => $t0 + 10]]]);
test("C1 an editor does not record a delete of a spot in the owner's dataset", $r['code'] == 200 && ($r['body']['recorded'] ?? null) === 0 && count($r['body']['refused'] ?? []) === 1 && !recorded($projectCollab, $owner, sid(11)), "HTTP {$r['code']} {$r['raw']}");
$r = deletions($projectCollab, $owner, ['deletions' => [['type' => 'spot', 'id' => sid(12), 'deleted_at' => $t0 + 10]]]);
test("C2 the owner does not record one of a spot in the editor's dataset", $r['code'] == 200 && ($r['body']['recorded'] ?? null) === 0 && count($r['body']['refused'] ?? []) === 1, "HTTP {$r['code']} {$r['raw']}");
$r = deletions($projectCollab, $editor, ['deletions' => [['type' => 'spot', 'id' => sid(12), 'deleted_at' => $t0 + 10]]]);
test('C3 the editor records one of their own spot', $r['code'] == 200 && ($r['body']['recorded'] ?? null) === 1 && recorded($projectCollab, $owner, sid(12)), "HTTP {$r['code']} {$r['raw']}");
upload($datasetCollabEditor, $editor, [spot(12, $t0), spot(13, $t0)]);
test("C4 and the editor's old copy no longer brings it back", spotIds($datasetCollabEditor, $editor) === [sid(13)], 'spots ' . implode(',', spotIds($datasetCollabEditor, $editor)));
test("C5 the owner's spot is untouched", spotIds($datasetCollabOwner, $owner) === [sid(11)]);
$r = deletions($projectCollab, $readonly, ['deletions' => [['type' => 'spot', 'id' => sid(11), 'deleted_at' => $t0 + 10]]]);
test('R1 a read-only person is refused (403)', $r['code'] == 403, "HTTP {$r['code']} {$r['raw']}");

// Halted sharing: only the owner.
$r = deletions($projectHalted, $editor, ['deletions' => [['type' => 'spot', 'id' => sid(21), 'deleted_at' => $t0 + 10]]]);
test('H1 halted: an editor records nothing, also for a spot not on the server', ($r['code'] == 403) || (($r['body']['recorded'] ?? null) === 0 && !recorded($projectHalted, $owner, sid(21))), "HTTP {$r['code']} {$r['raw']}");
$r = deletions($projectHalted, $owner, ['deletions' => [['type' => 'spot', 'id' => sid(21), 'deleted_at' => $t0 + 10]]]);
test('H2 halted: the owner does', $r['code'] == 200 && ($r['body']['recorded'] ?? null) === 1, "HTTP {$r['code']} {$r['raw']}");

// Bad input.
$r = deletions($projectSolo, $owner, ['deletions' => [['type' => 'spot', 'id' => '12}) return 1', 'deleted_at' => $t0]]]);
test('B1 a spot id that is not a number is refused (400)', $r['code'] == 400, "HTTP {$r['code']} {$r['raw']}");

// /jwtdb/ (the same controllers)
$ch = curl_init($loginUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['email' => $owner, 'password' => $testPassword]));
$token = json_decode(curl_exec($ch), true)['access_token'] ?? null;
curl_close($ch);
if ($token) {
    $r = request('POST', "$jwtBaseUrl/projectDeletions/$projectSolo", ['bearer' => $token], ['deletions' => [['type' => 'spot', 'id' => sid(2), 'deleted_at' => $t0 + 10]]]);
    request('POST', "$jwtBaseUrl/datasetspots/$datasetSolo1", ['bearer' => $token], ['type' => 'FeatureCollection', 'features' => [spot(1, $t0 + 20), spot(2, $t0)]]);
    test('J1 /jwtdb/: recorded and honored the same way', $r['code'] == 200 && ($r['body']['recorded'] ?? null) === 1 && spotIds($datasetSolo1, $owner) === [sid(1)], "HTTP {$r['code']} {$r['raw']}, spots " . implode(',', spotIds($datasetSolo1, $owner)));
} else {
    test('J1 /jwtdb/: login for a token', false, 'no token from jwtauth/login.php');
}

$clean();
echo "\n" . ($failed === 0 ? "\033[32mALL $passed PASS\033[0m" : "\033[31m$failed FAIL\033[0m, $passed pass") . "\n\n";
exit($failed === 0 ? 0 : 1);
