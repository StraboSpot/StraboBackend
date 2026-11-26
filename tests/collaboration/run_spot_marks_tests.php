<?php
/**
 * Spot delete marks (POST/GET /db/projectDeletions "spotMarks", sql/spot_delete_marks.sql):
 * which versions a spot delete stands on, for clients with nearby sharing.
 *
 * Checks: GET says the server keeps marks (the key is there), an editor records a mark with
 * empty deletions, a newer mark replaces the older, a bad mark is refused, a read-only person is
 * refused, nothing is deleted by a mark, /jwtdb/ gives the same. Cleans up its rows.
 *
 * Needs the fixtures of setup_test_data.php and the table of sql/spot_delete_marks.sql.
 *
 * Usage: docker exec strabo-php php /srv/app/www/tests/collaboration/run_spot_marks_tests.php
 */

chdir(__DIR__ . '/../../');

require_once('includes/config.inc.php');
require_once('db.php');

$baseUrl      = 'http://localhost/db';
$jwtBaseUrl   = 'http://localhost/jwtdb';
$loginUrl     = 'http://localhost/jwtauth/login.php';
$testPassword = 'testpass123';

$projectCollabId = '9999999902';

$ownerEmail    = 'owner@test.strabospot.org';
$editorEmail   = 'editor@test.strabospot.org';
$readonlyEmail = 'readonly@test.strabospot.org';

$ownerPkey = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1", [$ownerEmail]);
if (!$ownerPkey) die("ERROR: Test users not found. Run setup_test_data.php first.\n");

$passed = 0;
$failed = 0;

function test($name, $ok, $details = '') {
    global $passed, $failed;
    if ($ok) { $passed++; echo "  \033[32mPASS\033[0m $name\n"; }
    else { $failed++; echo "  \033[31mFAIL\033[0m $name" . ($details !== '' ? "\n       $details" : '') . "\n"; }
}

function request($method, $url, $auth, $data = null) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    $headers = ['Content-Type: application/json'];
    if (isset($auth['bearer'])) $headers[] = 'Authorization: Bearer ' . $auth['bearer'];
    else curl_setopt($ch, CURLOPT_USERPWD, $auth['user'] . ':' . $auth['password']);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $response = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => json_decode($response, true), 'raw' => $response];
}

function basic($email) { global $testPassword; return ['user' => $email, 'password' => $testPassword]; }

function markOf($r, $id) {
    foreach (($r['body']['spotMarks'] ?? []) as $m) if ((string)$m['id'] === (string)$id) return $m['mark'];
    return null;
}

$spot = '9999999977001';
$clean = function () use ($db, $projectCollabId, $ownerPkey) {
    $db->prepare_query("DELETE FROM spot_delete_marks WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2", [$projectCollabId, $ownerPkey]);
};
$clean();

echo "\n\033[1mSpot delete marks\033[0m\n\n";

$url = "$baseUrl/projectDeletions/$projectCollabId";
$g = request('GET', $url, basic($editorEmail));
test('G1 GET says the server keeps spot marks', $g['code'] == 200 && isset($g['body']['spotMarks']) && is_array($g['body']['spotMarks']), $g['raw']);

$before = request('GET', "$baseUrl/project/$projectCollabId", basic($ownerEmail));

$p = request('POST', $url, basic($editorEmail), ['deletions' => [], 'restored' => [], 'spotMarks' => [['id' => $spot, 'mark' => 'abc12345:7+def67890:3/0123456789abcdef', 'deleted_at' => 1900000000000]]]);
test('P1 an editor records a mark with empty deletions', $p['code'] == 200 && ($p['body']['marked'] ?? null) === 1, $p['code'] . ' ' . $p['raw']);
test('P2 GET gives it back', markOf(request('GET', $url, basic($ownerEmail)), $spot) === 'abc12345:7+def67890:3/0123456789abcdef');

$p = request('POST', $url, basic($ownerEmail), ['spotMarks' => [['id' => (int)$spot, 'mark' => 'abc12345:9@abc12345:1/fedcba9876543210']]]);
test('P3 a newer mark replaces the older (number id, @ part)', $p['code'] == 200 && markOf(request('GET', $url, basic($editorEmail)), $spot) === 'abc12345:9@abc12345:1/fedcba9876543210', $p['raw']);

$p = request('POST', $url, basic($editorEmail), ['spotMarks' => [['id' => $spot, 'mark' => 'not a mark']]]);
test('B1 a bad mark is refused (400)', $p['code'] == 400, $p['code'] . ' ' . $p['raw']);
$p = request('POST', $url, basic($editorEmail), ['spotMarks' => [['id' => 'x1', 'mark' => 'abc12345:7/0123456789abcdef']]]);
test('B2 a bad spot id is refused (400)', $p['code'] == 400, $p['code'] . ' ' . $p['raw']);
$p = request('POST', $url, basic($editorEmail), ['deletions' => [], 'restored' => []]);
test('B3 nothing at all is still refused (400)', $p['code'] == 400, $p['code'] . ' ' . $p['raw']);

$p = request('POST', $url, basic($readonlyEmail), ['spotMarks' => [['id' => $spot, 'mark' => 'abc12345:7/0123456789abcdef']]]);
test('R1 a read-only person is refused (403)', $p['code'] == 403, $p['code'] . ' ' . $p['raw']);

$after = request('GET', "$baseUrl/project/$projectCollabId", basic($ownerEmail));
test('N1 a mark deletes nothing: the project is as before', $before['code'] == 200 && json_encode($before['body']) === json_encode($after['body']));

// /jwtdb/ (the same controller)
$ch = curl_init($loginUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['email' => $editorEmail, 'password' => $testPassword]));
$token = json_decode(curl_exec($ch), true)['access_token'] ?? null;
curl_close($ch);
if ($token) {
    $r = request('GET', "$jwtBaseUrl/projectDeletions/$projectCollabId", ['bearer' => $token]);
    test('J1 /jwtdb/: GET gives the marks', $r['code'] == 200 && markOf($r, $spot) === 'abc12345:9@abc12345:1/fedcba9876543210', $r['code'] . ' ' . $r['raw']);
} else {
    test('J1 /jwtdb/: login for a token', false, 'no token from jwtauth/login.php');
}

$clean();
echo "\n" . ($failed === 0 ? "\033[32mALL $passed PASS\033[0m" : "\033[31m$failed FAIL\033[0m, $passed pass") . "\n\n";
exit($failed === 0 ? 0 : 1);
