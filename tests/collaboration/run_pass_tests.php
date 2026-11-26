<?php
/**
 * Signed project passes for nearby sharing (POST /db/projectPass/{id},
 * db/services/ProjectPass.php).
 *
 * Checks: every level gets a pass and the same roster, signatures hold and a changed text
 * fails, the roster's facts match CollaborationAuth (levels, a halted person, a halted
 * project, dataset makers), an outsider and a bad proof are refused, /jwtdb/ works too.
 *
 * Needs the fixtures of setup_test_data.php and $strabo_pass_key_file set up.
 *
 * Usage: docker exec strabo-php php /srv/app/www/tests/collaboration/run_pass_tests.php
 */

chdir(__DIR__ . '/../../');

require_once('includes/config.inc.php');
require_once('db.php');
require_once('neodb.php');
require_once('db/services/ProjectPass.php');

$baseUrl      = 'http://localhost/db';
$jwtBaseUrl   = 'http://localhost/jwtdb';
$loginUrl     = 'http://localhost/jwtauth/login.php';
$testPassword = 'testpass123';

$projectSoloId   = '9999999901';
$projectCollabId = '9999999902';
$projectHaltedId = '9999999903';

$ownerEmail    = 'owner@test.strabospot.org';
$editorEmail   = 'editor@test.strabospot.org';
$readonlyEmail = 'readonly@test.strabospot.org';
$outsiderEmail = 'outsider@test.strabospot.org';

$pk = function ($email) use ($db) { return (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1", [$email]); };
$ownerPkey = $pk($ownerEmail);
$editorPkey = $pk($editorEmail);
$readonlyPkey = $pk($readonlyEmail);
if (!$ownerPkey || !$editorPkey || !$readonlyPkey) {
    die("ERROR: Test users not found. Run setup_test_data.php first.\n");
}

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

/** A device: its key pair. */
function device() { return sodium_crypto_sign_keypair(); }

/** The body a device sends: its key and its proof. */
function proofBody($pair, $projectId, $at = null) {
    $key = base64_encode(sodium_crypto_sign_publickey($pair));
    $at = $at ?? (int)floor(microtime(true) * 1000);
    $msg = ProjectPass::PROOF_PREFIX . $projectId . "\n" . $key . "\n" . $at;
    return ['deviceKey' => $key, 'at' => $at, 'proof' => base64_encode(sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey($pair)))];
}

function askPass($email, $projectId, $pair = null, $base = null) {
    global $baseUrl;
    $pair = $pair ?? device();
    return request('POST', ($base ?? $baseUrl) . "/projectPass/$projectId", basic($email), proofBody($pair, $projectId));
}

/** The roster and device pass of a 200 answer, checked against the server's public key. */
function readPass($r, $publicKey) {
    $b = $r['body'];
    if (!is_array($b) || !isset($b['roster']['text'], $b['devicePass']['text'])) return null;
    return [
        'rosterOk' => ProjectPass::verify($b['roster']['text'], $b['roster']['sig'], $publicKey),
        'deviceOk' => ProjectPass::verify($b['devicePass']['text'], $b['devicePass']['sig'], $publicKey),
        'roster' => json_decode($b['roster']['text'], true),
        'device' => json_decode($b['devicePass']['text'], true),
        'raw' => $b,
    ];
}

function person($roster, $id) {
    foreach ($roster['people'] as $p) if ($p['id'] === $id) return $p;
    return null;
}

echo "\n\033[1mSigned project passes\033[0m\n\n";

// --- the key ---
$k = request('GET', "$baseUrl/projectPass", basic($ownerEmail));
test('K1 GET /db/projectPass gives the key id and public key', $k['code'] == 200 && !empty($k['body']['keyId']) && !empty($k['body']['publicKey']), $k['raw']);
$publicKey = $k['body']['publicKey'] ?? '';
$keyId = $k['body']['keyId'] ?? '';

// --- owner on the shared project ---
$ownerDevice = device();
$r = askPass($ownerEmail, $projectCollabId, $ownerDevice);
$p = readPass($r, $publicKey);
test('O1 owner gets a pass (200)', $r['code'] == 200 && $p !== null, $r['code'] . ' ' . $r['raw']);
if ($p) {
    $roster = $p['roster'];
    test('O2 roster and device pass signatures hold', $p['rosterOk'] && $p['deviceOk']);
    test('O3 key id named in the answer', $p['raw']['keyId'] === $keyId);
    test('O4 roster: kind, project, owner, shared, not halted',
        $roster['kind'] === 'roster' && $roster['projectId'] === $projectCollabId && $roster['ownerId'] === $ownerPkey
        && $roster['shared'] === true && $roster['halted'] === false, json_encode($roster));
    test('O5 roster: 30 days from issue', $roster['expiresAt'] - $roster['issuedAt'] === 30 * 24 * 3600 * 1000);
    test('O6 issued at the server clock (within a minute)', abs($roster['issuedAt'] - microtime(true) * 1000) < 60000);
    $o = person($roster, $ownerPkey); $e = person($roster, $editorPkey); $ro = person($roster, $readonlyPkey);
    test('O7 people: owner, editor (edit), readonly (readonly), none halted',
        $o && $o['level'] === 'owner' && $e && $e['level'] === 'edit' && $ro && $ro['level'] === 'readonly'
        && !$o['halted'] && !$e['halted'] && !$ro['halted'] && count($roster['people']) === 3, json_encode($roster['people']));
    test('O8 people carry names, no email', $o['name'] !== '' && strpos($p['raw']['roster']['text'], '@') === false);
    $makers = [];
    foreach ($roster['datasets'] as $d) $makers[$d['id']] = $d['madeBy'];
    $want = [];
    foreach ($neodb->get_results("MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset) WHERE p.id = $projectCollabId AND p.userpkey = $ownerPkey RETURN d.id AS id, d.created_by AS cb") ?: [] as $rec) {
        $want[(string)$rec->get('id')] = $rec->get('cb') ? (int)$rec->get('cb') : $ownerPkey;
    }
    ksort($makers); ksort($want);
    test('O9 every dataset with its maker (an editor-made one among them)', $makers === $want && in_array($editorPkey, $makers, true), json_encode($makers) . ' vs ' . json_encode($want));
    $dev = $p['device'];
    test('O10 device pass: this person, this key, this project, 30 days',
        $dev['kind'] === 'device' && $dev['personId'] === $ownerPkey && $dev['ownerId'] === $ownerPkey
        && $dev['projectId'] === $projectCollabId && $dev['deviceKey'] === base64_encode(sodium_crypto_sign_publickey($ownerDevice))
        && $dev['expiresAt'] - $dev['issuedAt'] === 30 * 24 * 3600 * 1000, json_encode($dev));
    $tampered = str_replace('"level":"readonly"', '"level":"edit"', $p['raw']['roster']['text']);
    test('O11 a changed roster text fails the signature', $tampered !== $p['raw']['roster']['text'] && !ProjectPass::verify($tampered, $p['raw']['roster']['sig'], $publicKey));
    test('O12 the roster signature does not pass for the device pass text', !ProjectPass::verify($p['raw']['devicePass']['text'], $p['raw']['roster']['sig'], $publicKey));
    $ownerRoster = $roster;
}

// --- collaborators ---
foreach ([['E', $editorEmail, $editorPkey], ['R', $readonlyEmail, $readonlyPkey]] as [$tag, $email, $pkey]) {
    $r = askPass($email, $projectCollabId);
    $p = readPass($r, $publicKey);
    test("{$tag}1 $email gets a pass", $r['code'] == 200 && $p && $p['rosterOk'] && $p['deviceOk'], $r['code'] . ' ' . $r['raw']);
    if ($p && isset($ownerRoster)) {
        $a = $p['roster']; $b = $ownerRoster;
        unset($a['issuedAt'], $a['expiresAt'], $b['issuedAt'], $b['expiresAt']);
        test("{$tag}2 same roster as the owner's", $a === $b);
        test("{$tag}3 device pass names them and the owner", $p['device']['personId'] === $pkey && $p['device']['ownerId'] === $ownerPkey);
    }
}

// --- refused ---
$r = askPass($outsiderEmail, $projectCollabId);
test('X1 outsider: 404, no pass', $r['code'] == 404 && !isset($r['body']['roster']), $r['code'] . ' ' . $r['raw']);
$r = askPass($ownerEmail, '99999999999999');
test('X2 a project nobody has: 404', $r['code'] == 404, $r['code'] . ' ' . $r['raw']);
$r = request('POST', "$baseUrl/projectPass/abc", basic($ownerEmail), proofBody(device(), 'abc'));
test('X3 a bad project id: 400', $r['code'] == 400);
$r = request('POST', "$baseUrl/projectPass/$projectCollabId", basic($ownerEmail), []);
test('X4 no key or proof: 400', $r['code'] == 400, $r['raw']);
$body = proofBody(device(), $projectCollabId);
$body['deviceKey'] = base64_encode(sodium_crypto_sign_publickey(device()));
$r = request('POST', "$baseUrl/projectPass/$projectCollabId", basic($ownerEmail), $body);
test('X5 a proof by another key: 400', $r['code'] == 400 && strpos($r['raw'], 'does not match') !== false, $r['raw']);
$r = request('POST', "$baseUrl/projectPass/$projectCollabId", basic($ownerEmail), proofBody(device(), $projectCollabId, (int)(microtime(true) * 1000) - 20 * 60000));
test('X6 a proof 20 minutes old: 400', $r['code'] == 400 && strpos($r['raw'], 'clock') !== false, $r['raw']);
$r = request('POST', "$baseUrl/projectPass/$projectCollabId", basic($ownerEmail), proofBody(device(), $projectSoloId));
test('X7 a proof made for another project: 400', $r['code'] == 400, $r['raw']);
$r = request('POST', "$baseUrl/projectPass/$projectCollabId", ['user' => $ownerEmail, 'password' => 'wrong'], proofBody(device(), $projectCollabId));
test('X8 wrong password: no pass', $r['code'] != 200 && !isset($r['body']['roster']), $r['code'] . ' ' . $r['raw']);

// --- halts ---
$r = askPass($ownerEmail, $projectHaltedId);
$p = readPass($r, $publicKey);
test('H1 halted project: owner gets a pass, roster halted, editor halted', $r['code'] == 200 && $p && $p['roster']['shared'] === true && $p['roster']['halted'] === true
    && person($p['roster'], $editorPkey)['halted'] === true, $r['raw']);
$r = askPass($editorEmail, $projectHaltedId);
test('H2 halted project: the halted editor still gets a pass (read-only, as the server reads)', $r['code'] == 200 && readPass($r, $publicKey)['roster']['halted'] === true, $r['raw']);

$db->prepare_query("UPDATE collaborators SET disabled = true WHERE strabo_project_id = $1 AND collaborator_user_pkey = $2", [$projectCollabId, $readonlyPkey]);
try {
    $r = askPass($ownerEmail, $projectCollabId);
    $p = readPass($r, $publicKey);
    test('H3 one person halted: they are halted, the project is not, the editor is not',
        $p && person($p['roster'], $readonlyPkey)['halted'] === true && $p['roster']['halted'] === false
        && person($p['roster'], $editorPkey)['halted'] === false, $r['raw']);
} finally {
    $db->prepare_query("UPDATE collaborators SET disabled = false WHERE strabo_project_id = $1 AND collaborator_user_pkey = $2", [$projectCollabId, $readonlyPkey]);
}

$db->prepare_query("UPDATE collaborators SET accepted = false WHERE strabo_project_id = $1 AND collaborator_user_pkey = $2", [$projectCollabId, $readonlyPkey]);
try {
    $r = askPass($ownerEmail, $projectCollabId);
    $p = readPass($r, $publicKey);
    test('H4 an invite not accepted: not in the roster', $p && person($p['roster'], $readonlyPkey) === null && count($p['roster']['people']) === 2, $r['raw']);
    $r = askPass($readonlyEmail, $projectCollabId);
    test('H5 ... and gets no pass', $r['code'] == 404, $r['code'] . ' ' . $r['raw']);
} finally {
    $db->prepare_query("UPDATE collaborators SET accepted = true WHERE strabo_project_id = $1 AND collaborator_user_pkey = $2", [$projectCollabId, $readonlyPkey]);
}

// --- a project nobody shares ---
$r = askPass($ownerEmail, $projectSoloId);
$p = readPass($r, $publicKey);
test('S1 solo project: a pass, not shared, owner alone', $p && $p['roster']['shared'] === false && $p['roster']['halted'] === false && count($p['roster']['people']) === 1, $r['raw']);

// --- /jwtdb/ ---
$ch = curl_init($loginUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['email' => $editorEmail, 'password' => $testPassword]));
$token = json_decode(curl_exec($ch), true)['access_token'] ?? null;
curl_close($ch);
if ($token) {
    $r = request('POST', "$jwtBaseUrl/projectPass/$projectCollabId", ['bearer' => $token], proofBody(device(), $projectCollabId));
    $p = readPass($r, $publicKey);
    test('J1 /jwtdb/: editor gets a pass', $r['code'] == 200 && $p && $p['rosterOk'] && $p['device']['personId'] === $editorPkey, $r['code'] . ' ' . $r['raw']);
} else {
    test('J1 /jwtdb/: login for a token', false, 'no token from jwtauth/login.php');
}

echo "\n" . ($failed === 0 ? "\033[32mALL $passed PASS\033[0m" : "\033[31m$failed FAIL\033[0m, $passed pass") . "\n\n";
exit($failed === 0 ? 0 : 1);
