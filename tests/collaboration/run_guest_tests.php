<?php
/**
 * Guests let in with no connection (POST /db/projectGuests, /db/projectGuestJoin,
 * db/services/ProjectGuests.php, sql/project_guests.sql).
 *
 * Makes its own projects (ids 99999999xx under owner@test), and takes them, their collaborators
 * and their guests away again. The fixtures of setup_test_data.php are not touched (the test
 * accounts must exist). owner@test must be on the pilot list in adminkeys.php.
 *
 * Usage: docker exec <php container> php /srv/app/www/tests/collaboration/run_guest_tests.php
 */
chdir(__DIR__ . '/../../');
require_once('includes/config.inc.php');
require_once('db.php');
require_once('neodb.php');
require_once('db/services/CollaborationAuth.php');
require_once('db/services/ProjectGuests.php');

$base = 'http://localhost/db';
$pk = function ($who) use ($db) { return (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1", ["$who@test.strabospot.org"]); };
$owner = $pk('owner'); $editor = $pk('editor'); $readonly = $pk('readonly'); $outsider = $pk('outsider');
if (!$owner || !$editor || !$readonly || !$outsider) die("ERROR: the test accounts are missing (setup_test_data.php).\n");
if (!ProjectGuests::ownerMay($owner)) die("ERROR: add owner@test ($owner) to \$acollaboration_testing_pkeys in adminkeys.php.\n");

$passed = 0; $failed = 0;
function test($name, $ok, $details = '') {
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? "  PASS " : "  FAIL ") . $name . (!$ok && $details !== '' ? "\n       $details" : '') . "\n";
}
function request($method, $path, $who, $data = null) {
    global $base;
    $ch = curl_init("$base/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_USERPWD => "$who@test.strabospot.org:testpass123"]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $raw = curl_exec($ch);
    return ['code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => json_decode($raw, true), 'raw' => $raw];
}
function device() { return sodium_crypto_sign_keypair(); }
function keyOf($pair) { return base64_encode(sodium_crypto_sign_publickey($pair)); }
function nowMs() { return (int)floor(microtime(true) * 1000); }
function proof($pair, $pid) {
    $at = nowMs();
    $msg = ProjectPass::PROOF_PREFIX . $pid . "\n" . keyOf($pair) . "\n" . $at;
    return ['deviceKey' => keyOf($pair), 'at' => $at, 'proof' => base64_encode(sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey($pair)))];
}
function askPass($who, $pid, $pair) { return request('POST', "projectPass/$pid", $who, proof($pair, $pid)); }
/** What the owner's device signs (Lite core/passes.ts signGuest). */
function approval($ownerPair, $guestPair, $pid, $ownerId, $level = 'edit', $issuedAt = null, $change = []) {
    $at = $issuedAt ?? nowMs();
    $g = array_merge(['v' => 1, 'kind' => 'guest', 'projectId' => $pid, 'ownerId' => $ownerId, 'ownerDeviceKey' => keyOf($ownerPair), 'deviceKey' => keyOf($guestPair), 'name' => 'María Álvarez', 'level' => $level, 'issuedAt' => $at, 'expiresAt' => $at + ProjectPass::LIFETIME_MS], $change);
    $text = json_encode($g, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return ['keyId' => 'guest-v1', 'text' => $text, 'sig' => base64_encode(sodium_crypto_sign_detached(ProjectGuests::PREFIX . $text, sodium_crypto_sign_secretkey($ownerPair)))];
}
function join_($who, $pid, $pair, $approval, $ownerPass) { return request('POST', "projectGuestJoin/$pid", $who, proof($pair, $pid) + ['approval' => $approval, 'ownerPass' => $ownerPass]); }
function roster($who, $pid, $pair) { $r = askPass($who, $pid, $pair); return isset($r['body']['roster']) ? json_decode($r['body']['roster']['text'], true) : null; }
function level($roster, $id) { foreach ($roster['people'] ?? [] as $p) if ($p['id'] === $id) return $p['level'] . ($p['halted'] ? ' halted' : ''); return null; }
function refused($r, $code, $why) { return $r['code'] == $code && ($r['body']['why'] ?? null) === $why; }

$pids = [];
function project() {
    global $pids, $owner;
    $pid = (string)(9999999940 + count($pids));
    $pids[] = $pid;
    $r = request('POST', 'project', 'owner', ['id' => (int)$pid, 'modified_timestamp' => nowMs(), 'description' => ['project_name' => 'Guest test ' . $pid]]);
    if ($r['code'] != 201) die("ERROR: no project: {$r['code']} {$r['raw']}\n");
    $ownerPair = device();
    $pass = askPass('owner', $pid, $ownerPair);
    return [$pid, $ownerPair, $pass['body']['devicePass'], $pass];
}
$clean = function () use (&$pids, $db, $neodb) {
    foreach ($pids as $pid) {
        $db->prepare_query("DELETE FROM project_guests WHERE strabo_project_id = $1", [$pid]);
        $db->prepare_query("DELETE FROM collaborators WHERE strabo_project_id = $1", [$pid]);
        request('DELETE', "project/$pid", 'owner');
        request('DELETE', "project/$pid", 'outsider');
        $db->prepare_query("DELETE FROM project WHERE strabo_project_id = $1", [$pid]);
        $db->prepare_query("DELETE FROM vprojects WHERE projectid = $1", [$pid]);
    }
};
register_shutdown_function($clean);
$invite = function ($pid, $who, $level, $accepted, $disabled) use ($db, $owner) {
    $db->prepare_query("INSERT INTO collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, disabled, uuid) VALUES ($1, $2, $3, $4, $5, $6, $7)", [$pid, $owner, $who, $level, $accepted ? 't' : 'f', $disabled ? 't' : 'f', bin2hex(random_bytes(16))]);
};

echo "\nGuests let in with no connection\n\n";

// A: the whole way -------------------------------------------------------------------------------
[$pid, $oPair, $oPass, $first] = project();
$r0 = json_decode($first['body']['roster']['text'], true);
test('A1 the roster says this owner may let guests in, and nobody has joined', $r0['guestsAllowed'] === true && $r0['joined'] === [] && $r0['shared'] === false, $first['body']['roster']['text']);
$maria = device();
$ok = approval($oPair, $maria, $pid, $owner);
test('A2 before joining the guest gets no pass', askPass('outsider', $pid, $maria)['code'] == 404);
$j = join_('outsider', $pid, $maria, $ok, $oPass);
test('A3 the guest joins with the approval', $j['code'] == 200 && $j['body'] === ['joined' => true, 'level' => 'edit'], $j['raw']);
$r = roster('outsider', $pid, $maria);
test('A4 then gets a pass; the roster has them, and which device they are', level($r, $outsider) === 'edit' && $r['joined'] === [['deviceKey' => keyOf($maria), 'id' => $outsider]] && $r['shared'] === true, json_encode($r));
$j = join_('outsider', $pid, $maria, $ok, $oPass);
test('A5 sent again: the same answer, one collaborator row', $j['code'] == 200 && (int)$db->get_var_prepared("SELECT count(*) FROM collaborators WHERE strabo_project_id = $1", [$pid]) === 1, $j['raw']);
$ds = (int)(nowMs() . '11');
$d = request('POST', 'dataset', 'outsider', ['id' => $ds, 'name' => "Maria's spots", 'modified_timestamp' => nowMs()]);
$pd = request('POST', "projectDatasets/$pid", 'outsider', ['id' => $ds]);
$f = request('POST', "datasetspots/$ds", 'outsider', ['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [-105.4, 38.5]], 'properties' => ['id' => $ds + 1, 'name' => 'M1', 'modified_timestamp' => nowMs()]]]]);
$r = roster('owner', $pid, $oPair);
$made = null; foreach ($r['datasets'] as $x) if ($x['id'] === (string)$ds) $made = $x['madeBy'];
test("A6 the guest's dataset goes up and is theirs", $d['code'] == 201 && $pd['code'] == 201 && $made === $outsider, "$d[code] $pd[code] $f[code] " . json_encode($r['datasets']));
test('A7 another account cannot use the same approval and device', refused(join_('editor', $pid, $maria, $ok, $oPass), 403, 'used'));
test('A8 and is not in the project afterwards', level(roster('owner', $pid, $oPair), $editor) === null);

// B: approvals that are not good -----------------------------------------------------------------
[$pid, $oPair, $oPass] = project();
$g = device(); $ok = approval($oPair, $g, $pid, $owner);
$other = device();
test('B1 an approval for another device', refused(join_('outsider', $pid, $other, $ok, $oPass), 400, 'bad'));
$t = $ok; $t['text'] = str_replace('"edit"', '"none"', $t['text']);
test('B2 a changed text', refused(join_('outsider', $pid, $g, $t, $oPass), 400, 'bad'));
$outPass = askPass('editor', '9999999902', $other)['body']['devicePass'] ?? null;
test('B3 signed by a device that is not the owner\'s', refused(join_('outsider', $pid, $g, approval($other, $g, $pid, $owner), $oPass), 400, 'bad'));
test('B4 a collaborator\'s pass in place of the owner\'s', $outPass && refused(join_('outsider', $pid, $g, approval($other, $g, $pid, $owner), $outPass), 400, 'bad'));
$forged = $oPass; $forged['text'] = str_replace(keyOf($oPair), keyOf($other), $forged['text']);
test('B5 a changed owner\'s pass', refused(join_('outsider', $pid, $g, approval($other, $g, $pid, $owner), $forged), 400, 'bad'));
test('B6 an approval of another project', refused(join_('outsider', $pid, $g, approval($oPair, $g, $pids[0], $owner), $oPass), 400, 'bad'));
test('B7 signed after the owner\'s pass had run out', refused(join_('outsider', $pid, $g, approval($oPair, $g, $pid, $owner, 'edit', nowMs() + 31 * 24 * 3600 * 1000), $oPass), 400, 'bad'));
test('B8 nothing of that made a collaborator or a record', (int)$db->get_var_prepared("SELECT count(*) FROM collaborators WHERE strabo_project_id = $1", [$pid]) === 0 && (int)$db->get_var_prepared("SELECT count(*) FROM project_guests WHERE strabo_project_id = $1", [$pid]) === 0);
$bad = proof($g, $pid); $bad['deviceKey'] = keyOf($other);
test('B9 a proof by another device', request('POST', "projectGuestJoin/$pid", 'outsider', $bad + ['approval' => $ok, 'ownerPass' => $oPass])['code'] == 400);
$old = approval($oPair, $g, $pid, $owner, 'edit', nowMs() - 40 * 24 * 3600 * 1000);
test('B10 an approval from 40 days ago still lets the guest in', join_('outsider', $pid, $g, $old, $oPass)['code'] == 200);

// C: the owner hands in approvals ------------------------------------------------------------------
[$pid, $oPair, $oPass] = project();
$g = device(); $t0 = nowMs() - 5000;
$in = approval($oPair, $g, $pid, $owner, 'edit', $t0);
$out = approval($oPair, $g, $pid, $owner, 'none', $t0 + 1000);
$again = approval($oPair, $g, $pid, $owner, 'readonly', $t0 + 2000);
$r = request('POST', "projectGuests/$pid", 'owner', ['approvals' => [$out, $in, ['text' => 'x', 'sig' => 'y'], 7]]);
test('C1 recorded, unreadable ones left out', $r['code'] == 200 && $r['body'] === ['known' => 2], $r['raw']);
test('C2 taken out before signing in: refused with the older approval', refused(join_('outsider', $pid, $g, $in, $oPass), 403, 'taken-out'));
request('POST', "projectGuests/$pid", 'owner', ['approvals' => [$again]]);
$j = join_('outsider', $pid, $g, $in, $oPass);
test('C3 let in again to view: the newest approval is the level', $j['code'] == 200 && $j['body']['level'] === 'readonly', $j['raw']);
request('POST', "projectGuests/$pid", 'owner', ['approvals' => [$in, $out, $again]]);
test('C4 older approvals sent again change nothing', level(roster('owner', $pid, $oPair), $outsider) === 'readonly');
request('POST', "projectGuests/$pid", 'owner', ['approvals' => [approval($oPair, $g, $pid, $owner, 'none', $t0 + 3000)]]);
test('C5 taken out at the outcrop after signing in: out on the server too', level(roster('owner', $pid, $oPair), $outsider) === null && askPass('outsider', $pid, $g)['code'] == 404);
test('C6 and cannot come back with the approval', refused(join_('outsider', $pid, $g, $in, $oPass), 403, 'taken-out'));
test('C7 only the owner hands in approvals', request('POST', "projectGuests/$pid", 'editor', ['approvals' => []])['code'] == 403);
test('C8 no list: refused', request('POST', "projectGuests/$pid", 'owner', [])['code'] == 400);

// D: people the website knows already ---------------------------------------------------------------
[$pid, $oPair, $oPass] = project();
$invite($pid, $outsider, 'readonly', false, false);
$g = device();
$j = join_('outsider', $pid, $g, approval($oPair, $g, $pid, $owner, 'edit', nowMs() + 1000), $oPass);
test('D1 invited but not accepted: accepted, at the level the owner gave later', $j['code'] == 200 && $j['body']['level'] === 'edit', $j['raw']);
$invite($pid, $readonly, 'readonly', true, false);
$g = device();
$j = join_('readonly', $pid, $g, approval($oPair, $g, $pid, $owner, 'edit'), $oPass);
test('D2 in the project to view: the website\'s level stays', $j['code'] == 200 && $j['body']['level'] === 'readonly', $j['raw']);
$invite($pid, $editor, 'readonly', false, true);
$g = device();
test('D3 removed on the website: refused', refused(join_('editor', $pid, $g, approval($oPair, $g, $pid, $owner), $oPass), 403, 'removed'));
$row = $db->get_row_prepared("SELECT joined_user_pkey FROM project_guests WHERE strabo_project_id = $1 AND device_key = $2", [$pid, keyOf($g)]);
test('D4 a refused device stays free', $row && $row->joined_user_pkey === null);
$g = device();
$j = join_('owner', $pid, $g, approval($oPair, $g, $pid, $owner), $oPass);
test('D5 the owner signs in on a device they let in: theirs, no collaborator row', $j['code'] == 200 && $j['body']['level'] === 'owner' && (int)$db->get_var_prepared("SELECT count(*) FROM collaborators WHERE strabo_project_id = $1 AND collaborator_user_pkey = $2", [$pid, $owner]) === 0, $j['raw']);

// E: paused, own copy, gone --------------------------------------------------------------------------
[$pid, $oPair, $oPass] = project();
$invite($pid, $editor, 'edit', true, true);
$g = device();
$j = join_('outsider', $pid, $g, approval($oPair, $g, $pid, $owner), $oPass);
$r = roster('owner', $pid, $oPair);
test('E1 a paused project stays paused; the guest is in it, paused', $j['code'] == 200 && $r['halted'] === true && level($r, $outsider) === 'edit halted', $j['raw'] . json_encode($r['people']));
[$pid, $oPair, $oPass] = project();
$invite($pid, $editor, 'readonly', false, true);
$g = device();
join_('outsider', $pid, $g, approval($oPair, $g, $pid, $owner), $oPass);
$r = roster('owner', $pid, $oPair);
test('E2 a project whose only collaborator was removed is not a paused one', $r['halted'] === false && level($r, $outsider) === 'edit', json_encode($r));
[$pid, $oPair, $oPass] = project();
request('POST', 'project', 'outsider', ['id' => (int)$pid, 'modified_timestamp' => nowMs(), 'description' => ['project_name' => 'Own copy']]);
$g = device();
test('E3 an account with its own copy of the project: refused', refused(join_('outsider', $pid, $g, approval($oPair, $g, $pid, $owner), $oPass), 403, 'own-copy'));
[$pid, $oPair, $oPass] = project();
request('DELETE', "project/$pid", 'owner');
$g = device();
test('E4 the owner no longer has the project: refused', refused(join_('outsider', $pid, $g, approval($oPair, $g, $pid, $owner), $oPass), 403, 'gone'));

// F: an owner who is not on the pilot list -----------------------------------------------------------
$eDev = device();
$auth = new CollaborationAuth($db, $neodb);
test('F1 an account that is not on the list may not', ProjectGuests::ownerMay($editor) === false);

// G: the photos of a guest whose work the owner took in ----------------------------------------------
[$pid, $oPair, $oPass] = project();
$ds = (int)$pid * 10 + 1; $spot = (int)$pid * 10 + 2; $photo = (int)$pid * 10 + 3;
request('POST', 'dataset', 'owner', ['id' => $ds, 'name' => "Maria's spots (guest)", 'modified_timestamp' => nowMs()]);
request('POST', "projectDatasets/$pid", 'owner', ['id' => $ds]);
request('POST', "datasetSpots/$ds", 'owner', ['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [-105, 38]],
    'properties' => ['id' => $spot, 'name' => 'Maria 1', 'modified_timestamp' => nowMs(), 'images' => [['id' => $photo, 'image_type' => 'photo', 'width' => 1, 'height' => 1]]]]]]);
$invite($pid, $editor, 'edit', true, false);
$g = device();
join_('outsider', $pid, $g, approval($oPair, $g, $pid, $owner), $oPass);
$send = function ($who) use ($base, $photo) {
    $f = tempnam(sys_get_temp_dir(), 'photo');
    file_put_contents($f, "photo of $who");
    $ch = curl_init("$base/image");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => "$who@test.strabospot.org:testpass123", CURLOPT_POSTFIELDS => ['id' => $photo, 'modified_timestamp' => nowMs(), 'image_file' => new CURLFile($f, 'image/jpeg', 'p.jpg')]]);
    curl_exec($ch);
    unlink($f);
};
$fileOf = function ($pk) use ($neodb, $photo) { return (string)$neodb->get_var("MATCH (i:Image) WHERE i.id = $photo AND i.userpkey = $pk RETURN i.filename;"); };
$send('editor');
test('G1 another collaborator does not fill a photo in the owner\'s dataset', $fileOf($owner) === '' && $fileOf($editor) !== '', $fileOf($owner));
$send('outsider');
$first = $fileOf($owner);
test('G2 somebody who was a guest here does: the owner has the picture', $first !== '');
$send('outsider');
test('G3 and does not replace one that is there', $fileOf($owner) === $first);
foreach (['editor', 'outsider', 'owner'] as $who) request('DELETE', "image/$photo", $who);

echo "\n  $passed passed, $failed failed\n\n";
exit($failed ? 1 : 0);
