<?php
/**
 * DELETE /db/datasetSpots/{dataset id}: emptying a dataset follows the rule of an upload.
 *
 * Before 2026-11-26 the delete ran under the caller's own key. A collaborator's dataset lives
 * under the project owner's key, so a collaborator emptying their OWN dataset got 204 and nothing
 * was deleted, and an owner could empty a collaborator's dataset.
 *
 * Checks: a collaborator empties their own dataset; the owner, a read-only person and an outsider
 * do not empty it (204 or 404, the spots stay); a collaborator does not empty the owner's dataset;
 * the owner empties their own; while the sharing is halted the owner empties a collaborator's and
 * the collaborator does not; a solo project works as before; an id that is not a number is refused.
 *
 * Needs the fixtures of setup_test_data.php. Leaves the datasets empty, as the fixtures have them.
 *
 * Usage: docker exec strabo-php php /srv/app/www/tests/collaboration/run_datasetspots_delete_tests.php
 */

$baseUrl      = 'http://localhost/db';
$testPassword = 'testpass123';

$datasetSolo1        = 8888888801;
$datasetCollabOwner  = 8888888802;
$datasetCollabEditor = 8888888803;
$datasetHaltedOwner  = 8888888804;
$datasetHaltedEditor = 8888888805;

$owner    = 'owner@test.strabospot.org';
$editor   = 'editor@test.strabospot.org';
$readonly = 'readonly@test.strabospot.org';
$outsider = 'outsider@test.strabospot.org';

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
    curl_setopt($ch, CURLOPT_USERPWD, "$user:$testPassword");
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $response = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => json_decode($response, true), 'raw' => $response];
}

/** How many spots the server holds in a dataset, as this person sees it. */
function spotCount($dataset, $user) {
    global $baseUrl;
    $r = request('GET', "$baseUrl/datasetSpots/$dataset", $user);
    return is_array($r['body']) && isset($r['body']['features']) && is_array($r['body']['features']) ? count($r['body']['features']) : 0;
}

/** Puts one spot into a dataset (the dataset's whole content afterwards). */
function putSpot($dataset, $user, $n) {
    global $baseUrl;
    $now = (int)floor(microtime(true) * 1000);
    $spot = [
        'type' => 'Feature',
        'geometry' => ['type' => 'Point', 'coordinates' => [-100.0 - $n / 1000, 40.0]],
        'properties' => ['id' => 9999999990000 + $n, 'name' => "Delete test $n", 'date' => gmdate('Y-m-d\TH:i:s.000\Z'), 'time' => gmdate('Y-m-d\TH:i:s.000\Z'), 'modified_timestamp' => $now],
    ];
    return request('POST', "$baseUrl/datasetspots/$dataset", $user, ['type' => 'FeatureCollection', 'features' => [$spot]]);
}

echo "\n\033[1mDELETE /db/datasetSpots\033[0m\n\n";

// A collaborator and their own dataset.
$r = putSpot($datasetCollabEditor, $editor, 1);
test('E0 the editor puts a spot into their own dataset', ($r['code'] == 200 || $r['code'] == 201) && spotCount($datasetCollabEditor, $editor) === 1, "HTTP {$r['code']} {$r['raw']}");

$r = request('DELETE', "$baseUrl/datasetSpots/$datasetCollabEditor", $editor);
test('E1 the editor empties their own dataset (was: 204 and nothing deleted)', $r['code'] == 204 && spotCount($datasetCollabEditor, $editor) === 0 && spotCount($datasetCollabEditor, $owner) === 0, "HTTP {$r['code']}, spots " . spotCount($datasetCollabEditor, $editor));

// Nobody else empties it. (Each check puts the spot back first, so one failing does not fail the next.)
putSpot($datasetCollabEditor, $editor, 1);
$r = request('DELETE', "$baseUrl/datasetSpots/$datasetCollabEditor", $owner);
test("O1 the owner does not empty the editor's dataset (204, the spot stays; was: emptied)", $r['code'] == 204 && spotCount($datasetCollabEditor, $editor) === 1, "HTTP {$r['code']}, spots " . spotCount($datasetCollabEditor, $editor));

putSpot($datasetCollabEditor, $editor, 1);
$r = request('DELETE', "$baseUrl/datasetSpots/$datasetCollabEditor", $readonly);
test('R1 a read-only person does not empty it', spotCount($datasetCollabEditor, $editor) === 1, "HTTP {$r['code']}");

putSpot($datasetCollabEditor, $editor, 1);
$r = request('DELETE', "$baseUrl/datasetSpots/$datasetCollabEditor", $outsider);
test('X1 an outsider does not empty it', spotCount($datasetCollabEditor, $editor) === 1, "HTTP {$r['code']}");

$r = request('DELETE', "$baseUrl/datasetSpots/$datasetCollabEditor", $editor);
test('E3 the editor empties it again at the end', spotCount($datasetCollabEditor, $editor) === 0, "HTTP {$r['code']}");

// The owner's dataset.
$r = putSpot($datasetCollabOwner, $owner, 2);
test('O0 the owner puts a spot into their own dataset', ($r['code'] == 200 || $r['code'] == 201) && spotCount($datasetCollabOwner, $owner) === 1, "HTTP {$r['code']} {$r['raw']}");

$r = request('DELETE', "$baseUrl/datasetSpots/$datasetCollabOwner", $editor);
test("E2 the editor does not empty the owner's dataset", $r['code'] == 204 && spotCount($datasetCollabOwner, $owner) === 1, "HTTP {$r['code']}");

$r = request('DELETE', "$baseUrl/datasetSpots/$datasetCollabOwner", $owner);
test('O2 the owner empties their own dataset', $r['code'] == 204 && spotCount($datasetCollabOwner, $owner) === 0, "HTTP {$r['code']}");

// Halted sharing: the owner changes everything, the others nothing.
$r = putSpot($datasetHaltedEditor, $owner, 3);
test("H0 halted: the owner puts a spot into the editor's dataset", ($r['code'] == 200 || $r['code'] == 201) && spotCount($datasetHaltedEditor, $owner) === 1, "HTTP {$r['code']} {$r['raw']}");

$r = request('DELETE', "$baseUrl/datasetSpots/$datasetHaltedEditor", $editor);
test('H1 halted: the editor does not empty their dataset', spotCount($datasetHaltedEditor, $owner) === 1, "HTTP {$r['code']}");

$r = request('DELETE', "$baseUrl/datasetSpots/$datasetHaltedEditor", $owner);
test('H2 halted: the owner empties it', $r['code'] == 204 && spotCount($datasetHaltedEditor, $owner) === 0, "HTTP {$r['code']}");

// A project nobody shares: as before.
$r = putSpot($datasetSolo1, $owner, 4);
test('S0 solo project: the owner puts a spot', ($r['code'] == 200 || $r['code'] == 201) && spotCount($datasetSolo1, $owner) === 1, "HTTP {$r['code']} {$r['raw']}");

$r = request('DELETE', "$baseUrl/datasetSpots/$datasetSolo1", $editor);
test('S1 solo project: another person does not empty it', spotCount($datasetSolo1, $owner) === 1, "HTTP {$r['code']}");

$r = request('DELETE', "$baseUrl/datasetSpots/$datasetSolo1", $owner);
test('S2 solo project: the owner empties it', $r['code'] == 204 && spotCount($datasetSolo1, $owner) === 0, "HTTP {$r['code']}");

$r = request('DELETE', "$baseUrl/datasetSpots/12%7D)%20return%201", $owner);
test('B1 an id that is not a number is refused (400)', $r['code'] == 400, "HTTP {$r['code']} {$r['raw']}");

echo "\n" . ($failed === 0 ? "\033[32mALL $passed PASS\033[0m" : "\033[31m$failed FAIL\033[0m, $passed pass") . "\n\n";
exit($failed === 0 ? 0 : 1);
