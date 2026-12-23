<?php
/**
 * File: tests/sesar/smoke_test_sesar_compare.php
 * Description: "Compare with SESAR" (SesarCompare): scan (which samples, the
 *              other copies, other accounts' and unknown IGSNs, likely
 *              records by name and location, the differences and the side
 *              each can go, reads only) and apply (link, move a link, add a
 *              missing IGSN, send / copy only what was chosen, values that
 *              changed since, refusals), plus the endpoint's refusals.
 *
 *              Unit part talks ONLY to FakeSesar. Fixture users 94790-94791,
 *              samples "sesarcmp-*".
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/sesar/smoke_test_sesar_compare.php
 *
 * @package    StraboSpot Tests
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'includes/sesar/SesarCompare.php';
require_once 'includes/sesar/SesarCompareProgress.php';
require_once 'searchdb/sync/StraboSearchSync.php';
require_once __DIR__ . '/FakeSesar.php';

$U = array(94790, 94791);
$STATE = '/tmp/fake_sesar_compare.json';
$KEY = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);

$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 600) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }
function err($fn) {
	try { $fn(); return null; }
	catch (SesarError $e) { return $e; }
}
function cleanup() {
	global $db, $U;
	$in = implode(',', array_map('intval', $U));
	$rows = $db->get_results("SELECT id, userpkey FROM strabosamples.samples WHERE userpkey IN ($in)");
	foreach ((is_array($rows) ? $rows : array()) as $r) StraboSearchSync::removeSample($db, $r->id, (int)$r->userpkey);
	$db->query("DELETE FROM strabosamples.sesar_registrations WHERE sample_userpkey IN ($in)");
	$db->query("DELETE FROM strabosamples.samples WHERE userpkey IN ($in)");
	$db->query("DELETE FROM strabosamples.sesar_connections WHERE userpkey IN ($in)");
	$db->query("DELETE FROM users WHERE pkey IN ($in)");
}
function mk($id, $owner, $igsn, $name = null) {
	global $db;
	$db->prepare_query(
		"INSERT INTO strabosamples.samples (id, userpkey, name, igsn, latitude, longitude, created_by, modified_by)
		 VALUES ($1, $2, $3, $4, 38.95, -95.25, $2, $2)",
		array($id, $owner, $name !== null ? $name : $id, $igsn)
	);
}
function spine($id, $owner) {
	global $db;
	return $db->get_row_prepared("SELECT * FROM strabosamples.samples WHERE id = $1 AND userpkey = $2", array($id, $owner));
}
function reg($id, $owner) {
	global $db;
	return $db->get_row_prepared("SELECT * FROM strabosamples.sesar_registrations WHERE sample_id = $1 AND sample_userpkey = $2 AND active", array($id, $owner));
}
function ids(array $rows) { $x = array_column($rows, 'sample_id'); sort($x); return $x; }

cleanup();
foreach ($U as $u) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Compare', 'Fixture', $2, 'x', 'x', TRUE, FALSE)",
		array($u, "sesarcmp$u@test.strabospot.org"));
}

try {
	SesarAccess::setEnvironmentForTests('sandbox');
	$fake = new FakeSesar($STATE, true);
	$client = new SesarClient('sandbox', $fake);
	$conn = new SesarConnection($db, $client, $KEY);
	$views = new SesarSampleView($db, null, function () { return null; });
	$pull = new SesarPull($db, $client, $conn, $views, null);

	$A = $U[0]; $B = $U[1];
	$ORCID_A = '0000-0001-0000-0090';
	$fake->addOrcidUser('idtok-A', $ORCID_A, true, array('IEFAK'));
	$conn->connectWithOrcid($A, 'idtok-A', $ORCID_A);
	$ORCID_B = '0000-0001-0000-0091';
	$fake->addOrcidUser('idtok-B', $ORCID_B, true, array('IEFAK'));
	$conn->connectWithOrcid($B, 'idtok-B', $ORCID_B);

	$mint = new SesarMint($db, $client, $conn, new SesarVocab($db, $client), $views, SesarMint::serviceSpineWriter($db, null));
	$cmp = new SesarCompare($db, $client, $conn, $views, $mint, $pull, new SesarPush($db, $client, $conn, $views, $mint, $pull));
	$writes = function ($from) use ($fake) { return array_values(array_filter(array_slice($fake->calls(''), $from), function ($c) { return $c['method'] !== 'GET'; })); };
	$rec = function ($igsn) use ($fake) { $s = $fake->state(); return $s['samples'][$igsn]; };
	$set = function ($id, array $f) use ($db, $A) {
		foreach ($f as $k => $v) $db->prepare_query("UPDATE strabosamples.samples SET $k = $1 WHERE id = $2 AND userpkey = $3", array($v, $id, $A));
	};
	$field = function ($id, $fd = null) use ($db, $A) {
		$db->prepare_query("INSERT INTO strabosamples.sample_subsystem_links (sample_id, sample_userpkey, subsystem, reference_id, reference_userpkey, reference_metadata)
			VALUES ($1, $2, 'field', 'x' || $1, $2, '{}'::jsonb)", array($id, $A));
		if ($fd !== null) $db->prepare_query("UPDATE strabosamples.samples SET field_data = $1::jsonb WHERE id = $2 AND userpkey = $3", array(json_encode($fd), $id, $A));
	};

	$base = array('_owner' => $ORCID_A, 'sesar_code' => 'IEFAK', 'latitude' => '38.95000000', 'longitude' => '-95.25000000', 'external_sample_id' => null,
		'object_type' => 'General sample types > Individual sample', 'last_update_date' => '2026-12-01T12:00:00Z', 'is_draft' => false, 'is_pending_review' => false);
	$n = 900100;
	$seed = function ($tail, array $f) use ($fake, $base, &$n) { $fake->seedSample('10.58052/' . $tail, $f + array('_sample_id' => ++$n) + $base); };
	$seed('IEFAK0D01', array('name' => 'Same'));
	$seed('IEFAK0D02', array('name' => 'SESAR name', 'sample_description' => 'SESAR text', 'purpose' => 'undefined'));
	$seed('IEFAK0D03', array('name' => 'Pair'));
	$seed('IEFAK0D04', array('name' => 'Moved'));
	$seed('IEFAK0D05', array('name' => 'CR24-021B', 'latitude' => '38.95010000'));
	$seed('IEFAK0D06', array('name' => 'cr24-21b', 'latitude' => '38.95100000'));
	$seed('IEFAK0D07', array('name' => 'CR24-021B', 'latitude' => '41.00000000'));
	$seed('IEFAK0D08', array('name' => 'Field sample', 'latitude' => '38.96000000', 'purpose' => 'geochemistry', 'general_material_type' => 'Biological material', 'sample_description' => 'theirs'));
	$seed('IEFAK0D09', array('name' => 'Parent rec'));
	$seed('IEFAK0D10', array('name' => 'Child rec', 'parent_sample' => '10.58052/IEFAK0D09'));
	$seed('IEZZZ0D01', array('_owner' => 'someone-else', 'name' => 'Loan', 'sample_description' => 'Owner text', 'general_material_type' => 'Granite'));
	$seed('IEZZZ0D02', array('_owner' => 'someone-else', '_private' => true, 'name' => 'Hidden'));
	$seed('IEZZZ0D03', array('_owner' => 'someone-else', 'name' => 'Gone'));
	$fake->markDeactivated('10.58052/IEZZZ0D03');
	$seed('IETEM0D01', array('_owner' => 'team', '_editors' => array($ORCID_A), 'owner_display' => 'Team fake-geoarray', 'name' => 'Team rec', 'sample_description' => 'Team text'));
	$seed('IETEM0D02', array('_owner' => 'team', 'owner_display' => 'Team fake-geoarray', 'name' => 'Read only rec', 'sample_description' => 'Team text'));
	$seed('IETEM0D03', array('_owner' => 'team', '_editors' => array($ORCID_A), '_private' => true, 'owner_display' => 'Team fake-geoarray', 'name' => 'Team private'));

	mk('sesarcmp-same', $A, '10.58052/IEFAK0D01', 'Same');
	mk('sesarcmp-diff', $A, 'iefak0d02', 'Our name');
	mk('sesarcmp-new', $A, '10.58052/IEFAK0D03', 'Pair');
	mk('sesarcmp-old', $A, 'IEFAK0D03', 'Pair');
	mk('sesarcmp-mnew', $A, '10.58052/IEFAK0D04', 'Moved');
	mk('sesarcmp-mold', $A, '10.58052/IEFAK0D04', 'Moved');
	mk('sesarcmp-likely', $A, null, 'CR24-21b');
	mk('sesarcmp-nothing', $A, null, 'Quite another name');
	mk('sesarcmp-field', $A, '10.58052/IEFAK0D08', 'Field sample');
	mk('sesarcmp-parent', $A, '10.58052/IEFAK0D09', 'Parent rec');
	mk('sesarcmp-child', $A, '10.58052/IEFAK0D10', 'Child rec');
	mk('sesarcmp-loan', $A, '10.58052/IEZZZ0D01', 'Loan');
	mk('sesarcmp-hidden', $A, '10.58052/IEZZZ0D02', 'Hidden');
	mk('sesarcmp-gone', $A, '10.58052/IEZZZ0D03', 'Gone');
	mk('sesarcmp-unknown', $A, '10.58052/IEFAK0D99', 'Typo');
	mk('sesarcmp-team', $A, '10.58052/IETEM0D01', 'Our team name');
	mk('sesarcmp-teamro', $A, '10.58052/IETEM0D02', 'Read only rec');
	mk('sesarcmp-teampriv', $A, '10.58052/IETEM0D03', 'Team private');
	mk('sesarcmp-b', $B, '10.58052/IEFAK0D01', 'B copy');
	$set('sesarcmp-diff', array('display_sample_purpose' => 'geochronology'));
	$set('sesarcmp-loan', array('description' => 'Our text'));
	$field('sesarcmp-field', array('collection_date' => '2024-07-25T10:30:00.000Z'));
	$set('sesarcmp-field', array('display_sample_type' => 'intact_rock', 'display_sample_purpose' => 'geochronology', 'description' => 'ours'));
	$pull->apply($A, 'sesarcmp-mold', array('mode' => 'review', 'accept' => array()));

	$all = array();
	foreach ($db->get_results("SELECT id FROM strabosamples.samples WHERE userpkey = $A") as $r) $all[] = $r->id;
	$scan = function (array $ids) use ($cmp, $A) {
		$s = $cmp->scan($A, $ids);
		$s['by'] = array_column($s['rows'], null, 'sample_id');
		foreach ($s['by'] as &$r) $r['d'] = array_column($r['diffs'], null, 'field');
		return $s;
	};
	$pick = function (array $row, $field, $side) { $d = array_column($row['diffs'], null, 'field')[$field]; return array('side' => $side, 'ours' => $d['ours'], 'theirs' => $d['theirs']); };

	section('scan: samples and IGSNs');
	$from = count($fake->calls(''));
	$regsBefore = $db->get_var("SELECT md5(string_agg(r::text, '' ORDER BY pkey)) FROM strabosamples.sesar_registrations r WHERE sample_userpkey = $A");
	$s = $scan($all);
	check('reads only at SESAR', $writes($from) === array(), $writes($from));
	check('writes nothing here', $regsBefore === $db->get_var("SELECT md5(string_agg(r::text, '' ORDER BY pkey)) FROM strabosamples.sesar_registrations r WHERE sample_userpkey = $A"));
	check('where each IGSN lives', array_map(function ($r) { return $r['at']; }, array_intersect_key($s['by'], array_flip(array('sesarcmp-same', 'sesarcmp-loan', 'sesarcmp-hidden', 'sesarcmp-gone', 'sesarcmp-unknown'))))
		== array('sesarcmp-same' => 'own', 'sesarcmp-loan' => 'other', 'sesarcmp-hidden' => 'private', 'sesarcmp-gone' => 'gone', 'sesarcmp-unknown' => 'missing'), array_column($s['rows'], 'at', 'sample_id'));
	check("another user's copy is never listed", !isset($s['by']['sesarcmp-b']));
	check('a bare lower case IGSN is recognized', $s['by']['sesarcmp-diff']['igsn'] === '10.58052/IEFAK0D02');
	check('the linked copy is marked, the other is not', $s['by']['sesarcmp-mold']['linked'] && !$s['by']['sesarcmp-mold']['minted'] && !$s['by']['sesarcmp-mnew']['linked']);
	$one = $scan(array('sesarcmp-new'));
	check('one chosen sample: its other copy comes along, nothing else', ids($one['rows']) === array('sesarcmp-new', 'sesarcmp-old'), ids($one['rows']));
	check("B may not scan A's samples", $cmp->scan($B, array('sesarcmp-diff'))['rows'] === array());

	section('scan: likely records');
	$lk = array_column($s['likely'], null, 'sample_id');
	check('only the sample with a like-named record', array_keys($lk) === array('sesarcmp-likely'), array_keys($lk));
	check('same name first, then the nearest; 228 km away is left out', array_column($lk['sesarcmp-likely']['options'], 'igsn') === array('10.58052/IEFAK0D06', '10.58052/IEFAK0D05'), $lk);
	check('distance in meters, differences along', $lk['sesarcmp-likely']['options'][1]['distance_m'] === 11 && array_column($lk['sesarcmp-likely']['options'][1]['diffs'], 'field') === array('name', 'location'), $lk['sesarcmp-likely']['options'][1]);
	check('name keys: case, separators, leading zeros', SesarCompare::nameKey('CR24-021B') === SesarCompare::nameKey('cr24 21b') && SesarCompare::nameKey('CR24-21') !== SesarCompare::nameKey('CR242-1'));
	$rr = array(array('igsn' => 'X', 'name' => '1'), array('igsn' => 'Y', 'name' => 'Ridge 4'));
	check('no location: a name that says nothing is no match, a real one is', SesarCompare::likely(array(array('id' => 'a', 'name' => '1', 'lat' => null, 'lon' => null)), $rr) === array()
		&& count(SesarCompare::likely(array(array('id' => 'a', 'name' => 'ridge 4', 'lat' => null, 'lon' => null)), $rr)) === 1);
	check('no names at all: no match', SesarCompare::likely(array(array('id' => 'a', 'name' => '', 'lat' => 1.0, 'lon' => 1.0)), array(array('igsn' => 'X', 'name' => '', 'latitude' => 1, 'longitude' => 1))) === array());

	section('scan: differences');
	check('equal sample: none', $s['by']['sesarcmp-same']['diffs'] === array(), $s['by']['sesarcmp-same']['diffs']);
	$d = $s['by']['sesarcmp-diff']['d'];
	check('name both ways, empty description from SESAR only', $d['name']['can'] === 'ot' && $d['description']['can'] === 't' && $d['description']['ours'] === null, $d);
	check('the word "undefined" at SESAR counts as empty', $d['purpose']['theirs'] === null && $d['purpose']['can'] === 'o', $d['purpose']);
	$d = $s['by']['sesarcmp-field']['d'];
	check('StraboField sample: location and purpose can only be sent, with a reason', $d['location']['can'] === 'o' && $d['purpose']['can'] === 'o' && $d['location']['note'] !== null && $d['purpose']['note'] !== null, $d);
	check('material that cannot fit: shown, no choice', isset($d['material']) && $d['material']['can'] === '' && $d['material']['note'] !== null, $d);
	check('description both ways, collection date only to SESAR', $d['description']['can'] === 'ot' && $d['date']['can'] === 'o' && $d['date']['ours'] === '2024-07-25 10:30 UTC', $d);
	$d = $s['by']['sesarcmp-loan']['d'];
	check("another account's record: never to SESAR; its wrapped material is read", $d['description']['can'] === 't' && $d['material']['can'] === 't' && $d['material']['theirs'] === 'Granite', $d);
	$d = $s['by']['sesarcmp-child']['d'];
	check('parent: SESAR names one of my samples', $d['parent']['can'] === 't' && $d['parent']['theirs'] === 'Parent rec (10.58052/IEFAK0D09)', $d);

	section("a SESAR team's records");
	$t = $s['by']['sesarcmp-team'];
	check('a team record this account may edit: own, with the team named', $t['at'] === 'own' && $t['owner'] === 'Team fake-geoarray', $t);
	check('its differences can go both ways', $t['d']['name']['can'] === 'ot' && $t['d']['name']['note'] === null, $t['d']);
	$t = $s['by']['sesarcmp-teamro'];
	check('one it may not edit: read-only, and the owner is named', $t['at'] === 'other' && $t['owner'] === 'Team fake-geoarray'
		&& $t['d']['description']['can'] === 't' && strpos($t['d']['description']['note'], 'Team fake-geoarray owns this record') === 0, $t);
	check('a private team record this account may edit is found', $s['by']['sesarcmp-teampriv']['at'] === 'own', $s['by']['sesarcmp-teampriv']);
	check('own records name no owner', $s['by']['sesarcmp-same']['owner'] === null);
	check("an owner's name without the ORCID iD", SesarPull::ownerName(array('owner_display' => 'Ann Lee (0009-0009-5925-186X)')) === 'Ann Lee' && SesarPull::ownerName(array()) === null);
	$row = $s['by']['sesarcmp-team'];
	$r = $cmp->apply($A, 'sesarcmp-team', array('igsn' => $row['igsn'], 'choices' => array('name' => $pick($row, 'name', 'o'), 'description' => $pick($row, 'description', 't'))));
	check('apply: linked with edit rights, sent and copied', $r['linked'] && $r['access'] === 'managed' && $r['sent'] === array('Name') && $r['copied'] === array('Description') && $r['skipped'] === array(), $r);
	check('SESAR has the name', $rec('10.58052/IETEM0D01')['name'] === 'Our team name');
	$s2 = $scan(array('sesarcmp-team'));
	check('compared again: linked, nothing differs', $s2['by']['sesarcmp-team']['linked'] && $s2['by']['sesarcmp-team']['diffs'] === array(), $s2['rows']);
	$fake->expireAccessTokens();
	$s2 = $scan(array('sesarcmp-teamro'));
	$e = err(function () use ($client) { $client->getSamples('not-a-token', array('10.58052/IETEM0D02')); });
	check('a refused token is an auth error, never a missing record', $e !== null && $e->kind === 'auth');
	check('an expired token is renewed on the way', $s2['by']['sesarcmp-teamro']['at'] === 'other', $s2['rows']);

	section('apply: link, send, copy');
	$from = count($fake->calls(''));
	$row = $s['by']['sesarcmp-diff'];
	$r = $cmp->apply($A, 'sesarcmp-diff', array('igsn' => $row['igsn'], 'choices' => array('name' => $pick($row, 'name', 'o'), 'description' => $pick($row, 'description', 't'))));
	check('linked, name sent, description copied, StraboSpot link added', $r['linked'] && $r['sent'] === array('Name') && $r['copied'] === array('Description') && $r['link_back_added'] && $r['skipped'] === array(), $r);
	check('SESAR has the name; the purpose that was not chosen was not sent', $rec('10.58052/IEFAK0D02')['name'] === 'Our name' && $rec('10.58052/IEFAK0D02')['purpose'] === 'undefined');
	$x = spine('sesarcmp-diff', $A);
	check('the sample has the description and kept its name', $x->description === 'SESAR text' && $x->name === 'Our name');
	check('one record read serves the whole run', count(array_filter(array_slice($fake->calls(''), $from), function ($c) { return $c['method'] === 'GET' && preg_match('#/samples/10\.#', $c['url']); })) === 1);
	$s2 = $scan(array('sesarcmp-diff'));
	check('compared again: linked, only the purpose is left', $s2['by']['sesarcmp-diff']['linked'] && array_column($s2['by']['sesarcmp-diff']['diffs'], 'field') === array('purpose') && $s2['by']['sesarcmp-diff']['link_back'], $s2['rows']);
	$from = count($fake->calls(''));
	$snap = json_decode(reg('sesarcmp-diff', $A)->snapshot, true);
	check('the list names the same difference from the stored record, without SESAR', $cmp->storedDiffs($A, $views->build('sesarcmp-diff', $A, true), $snap, true) === array('Purpose')
		&& count($fake->calls('')) === $from);
	$r = $cmp->apply($A, 'sesarcmp-diff', array('igsn' => '10.58052/IEFAK0D02', 'choices' => array()));
	check('again without choices: nothing changes at SESAR', !$r['linked'] && $r['sent'] === array() && !$r['link_back_added'] && $writes($from) === array(), $r);

	section('apply: values that changed since');
	$row = $s['by']['sesarcmp-field'];
	$fake->editAtSesar('10.58052/IEFAK0D08', array('sample_description' => 'edited meanwhile'));
	$r = $cmp->apply($A, 'sesarcmp-field', array('igsn' => $row['igsn'], 'choices' => array('description' => $pick($row, 'description', 'o'), 'purpose' => $pick($row, 'purpose', 'o'),
		'location' => array('side' => 't') + $pick($row, 'location', 't'), 'material' => $pick($row, 'material', 'o'))));
	check('changed at SESAR: left alone and named', array_column($r['skipped'], 'field') === array('Description', 'Location', 'Material') && $rec('10.58052/IEFAK0D08')['sample_description'] === 'edited meanwhile', $r);
	check('the other choice still went through', $r['sent'] === array('Purpose') && $r['linked'], $r);
	check('a side that is not allowed changes nothing', abs((float)spine('sesarcmp-field', $A)->latitude - 38.95) < 1e-9 && spine('sesarcmp-field', $A)->display_sample_type === 'intact_rock');
	$s2 = $scan(array('sesarcmp-field'));
	$row = $s2['by']['sesarcmp-field'];
	$set('sesarcmp-field', array('description' => 'edited here meanwhile'));
	$r = $cmp->apply($A, 'sesarcmp-field', array('igsn' => $row['igsn'], 'choices' => array('description' => $pick($row, 'description', 't'), 'date' => $pick($row, 'date', 'o'))));
	check('changed here: not overwritten', spine('sesarcmp-field', $A)->description === 'edited here meanwhile' && array_column($r['skipped'], 'field') === array('Description') && count($r['sent']) === 2, $r);

	section('apply: only upper and lower case');
	$fake->editAtSesar('10.58052/IEFAK0D01', array('name' => 'SAME'));
	$s2 = $scan(array('sesarcmp-same'));
	$row = $s2['by']['sesarcmp-same'];
	check('shown as a difference', array_column($row['diffs'], 'field') === array('name'));
	$r = $cmp->apply($A, 'sesarcmp-same', array('igsn' => $row['igsn'], 'choices' => array('name' => $pick($row, 'name', 't'))));
	check('and can be taken from SESAR', spine('sesarcmp-same', $A)->name === 'SAME' && $r['copied'] === array('Name'), $r);

	section('apply: copies');
	$r = $cmp->apply($A, 'sesarcmp-new', array('igsn' => '10.58052/IEFAK0D03'));
	check('the chosen copy is linked, the other is not', $r['linked'] && reg('sesarcmp-new', $A) !== null && reg('sesarcmp-old', $A) === null);
	$e = err(function () use ($cmp, $A) { $cmp->apply($A, 'sesarcmp-old', array('igsn' => '10.58052/IEFAK0D03')); });
	check('the other copy is refused without asking to move', $e !== null && $e->status === 409 && reg('sesarcmp-new', $A) !== null);
	$push1 = $cmp->apply($A, 'sesarcmp-mold', array('igsn' => '10.58052/IEFAK0D04'));
	$oldRr = (string)reg('sesarcmp-mold', $A)->related_resource_id;
	$r = $cmp->apply($A, 'sesarcmp-mnew', array('igsn' => '10.58052/IEFAK0D04', 'move_from' => 'sesarcmp-mold'));
	$newRr = (string)reg('sesarcmp-mnew', $A)->related_resource_id;
	$st = $fake->state();
	$sid = $rec('10.58052/IEFAK0D04')['_sample_id'];
	check('moved: new copy linked, old one unlinked', $push1['link_back_added'] && $r['moved'] && reg('sesarcmp-mold', $A) === null && reg('sesarcmp-mnew', $A)->igsn === '10.58052/IEFAK0D04', $r);
	check('SESAR now points at the new copy only', !in_array($sid, $st['related'][$oldRr]['_samples'], true) && in_array($sid, $st['related'][$newRr]['_samples'], true), $st['related']);
	$fake->set('fail_next', array('unlink-samples' => 500));
	$e = err(function () use ($cmp, $A) { $cmp->apply($A, 'sesarcmp-mold', array('igsn' => '10.58052/IEFAK0D04', 'move_from' => 'sesarcmp-mnew')); });
	check('SESAR refuses to take the old link off: nothing moves', $e !== null && reg('sesarcmp-mnew', $A) !== null && reg('sesarcmp-mold', $A) === null, $e ? $e->getMessage() : null);
	$db->query("UPDATE strabosamples.sesar_registrations SET origin = 'minted' WHERE sample_id = 'sesarcmp-mnew' AND sample_userpkey = $A AND active");
	$e = err(function () use ($cmp, $A) { $cmp->apply($A, 'sesarcmp-mold', array('igsn' => '10.58052/IEFAK0D04', 'move_from' => 'sesarcmp-mnew')); });
	check('an IGSN registered from the other copy never moves', $e !== null && $e->status === 409 && reg('sesarcmp-mnew', $A) !== null);

	section('apply: an IGSN missing here');
	$e = err(function () use ($cmp, $A) { $cmp->apply($A, 'sesarcmp-likely', array('igsn' => '10.58052/IEFAK0D06')); });
	check('not without saying so', $e !== null && spine('sesarcmp-likely', $A)->igsn === null);
	$e = err(function () use ($cmp, $A) { $cmp->apply($A, 'sesarcmp-likely', array('igsn' => '10.58052/IEZZZ0D01', 'add' => true)); });
	check("never another account's", $e !== null && $e->status === 403 && spine('sesarcmp-likely', $A)->igsn === null);
	$e = err(function () use ($cmp, $A) { $cmp->apply($A, 'sesarcmp-likely', array('igsn' => '10.58052/IEFAK0D09', 'add' => true)); });
	check('never one that another sample holds', $e !== null && $e->status === 409 && spine('sesarcmp-likely', $A)->igsn === null);
	$r = $cmp->apply($A, 'sesarcmp-likely', array('igsn' => '10.58052/IEFAK0D06', 'add' => true));
	check('added and linked', $r['added'] && $r['linked'] && spine('sesarcmp-likely', $A)->igsn === '10.58052/IEFAK0D06' && reg('sesarcmp-likely', $A) !== null, $r);

	section('apply: others');
	$row = $s['by']['sesarcmp-loan'];
	$from = count($fake->calls(''));
	$r = $cmp->apply($A, 'sesarcmp-loan', array('igsn' => $row['igsn'], 'choices' => array('description' => $pick($row, 'description', 't'), 'material' => $pick($row, 'material', 't'))));
	check("another account's record: linked read-only, values copied, nothing written there", $r['access'] === 'readonly' && $r['copied'] === array('Description', 'Material type') && $writes($from) === array() && !$r['link_back_added'], $r);
	$row = $s['by']['sesarcmp-child'];
	$r = $cmp->apply($A, 'sesarcmp-child', array('igsn' => $row['igsn'], 'choices' => array('parent' => $pick($row, 'parent', 't'))));
	check('parent set from SESAR', spine('sesarcmp-child', $A)->parent_sample_id === 'sesarcmp-parent' && $r['copied'] === array('Parent sample'), $r);
	$e = err(function () use ($cmp, $B) { $cmp->apply($B, 'sesarcmp-parent', array('igsn' => '10.58052/IEFAK0D09')); });
	check("not one's own sample -> 404", $e !== null && $e->status === 404);
	$e = err(function () use ($cmp, $A) { $cmp->apply($A, 'sesarcmp-parent', array('igsn' => '10.58052/IEFAK0D10')); });
	check('an IGSN the sample does not hold is refused', $e !== null && $e->status === 409 && reg('sesarcmp-parent', $A) === null);
	$s2 = $scan(array('sesarcmp-parent'));
	$set('sesarcmp-parent', array('name' => 'Ours'));
	$row = $scan(array('sesarcmp-parent'))['by']['sesarcmp-parent'];
	$fake->set('fail_next', array('samples/10.58052/IEFAK0D09/' => 200));
	$e = err(function () use ($cmp, $A, $row, $pick) { $cmp->apply($A, 'sesarcmp-parent', array('igsn' => $row['igsn'], 'choices' => array('name' => $pick($row, 'name', 'o')))); });
	check('SESAR answers without a record: nothing linked', $e !== null && reg('sesarcmp-parent', $A) === null, $e ? $e->getMessage() : null);

	section('saved choices (SesarCompareProgress)');
	$prog = new SesarCompareProgress($db, 'sandbox');
	$bad = err(function () use ($prog, $A) { $prog->save($A, array('evil' => 1)); });
	check('an unknown item is refused and nothing is saved', $bad !== null && $bad->status === 400 && $prog->load($A) === array());
	check('nothing left off yet', $prog->left($A) === null);
	$text = "It's \"quoted\" \\ caf\u{e9}\nline two";
	$first = array('at' => array('scope' => 'sel', 'ids' => array('sesarcmp-a', 'b|c'), 'step' => 3), 'skip|likely' => true, 'off|sesarcmp-a' => '10.58052/IEFAK0D01',
		'add|sesarcmp-a' => '10.58052/IEFAK0D01', 'pick|10.58052/IEFAK0D01' => array('id' => 'sesarcmp-a', 'held' => ''),
		'ch|sesarcmp-a|name' => array('v' => 'o', 'ours' => $text, 'theirs' => null), 'ch|sesarcmp-a|location' => array('v' => 'l', 'ours' => '1, 2', 'theirs' => '3, 4'),
		'ch|sesarcmp-ab|name' => array('v' => 't', 'ours' => 'x', 'theirs' => 'y'));
	$prog->save($A, $first);
	check('every value comes back exactly as it was saved', $prog->load($A) == $first && $prog->load($A)['ch|sesarcmp-a|name']['ours'] === $text, $prog->load($A));
	$at = $prog->left($A);
	check('where they left off, with a time', $at !== null && $at['step'] === 3 && $at['ids'] === array('sesarcmp-a', 'b|c') && strtotime($at['saved_at']) > time() - 60, $at);
	check('nobody else sees them, nor the other SESAR site', $prog->load($B) === array() && (new SesarCompareProgress($db, 'production'))->load($A) === array());
	$prog->save($A, array('ch|sesarcmp-ab|name' => array('v' => 'o', 'ours' => 'x', 'theirs' => 'y'), 'skip|likely' => null));
	$x = $prog->load($A);
	check('a later save changes only what it names', count($x) === count($first) - 1 && $x['ch|sesarcmp-ab|name']['v'] === 'o' && !isset($x['skip|likely']));
	$prog->applied($A, 'sesarcmp-a', '10.58052/iefak0d01', false);
	$x = $prog->load($A);
	check('applied, but a value was left alone: the link choices go, the value choices stay',
		!isset($x['off|sesarcmp-a'], $x['pick|10.58052/IEFAK0D01']) && !isset($x['add|sesarcmp-a']) && isset($x['ch|sesarcmp-a|name'], $x['ch|sesarcmp-a|location']), $x);
	$prog->applied($A, 'sesarcmp-a', '10.58052/IEFAK0D01', true);
	$x = $prog->load($A);
	check('applied: "Change neither" stays, another sample with a similar id too', !isset($x['ch|sesarcmp-a|name']) && isset($x['ch|sesarcmp-a|location'], $x['ch|sesarcmp-ab|name'], $x['at']), $x);
	$prog->clear($A);
	check('start over keeps only "Change neither"', array_keys($prog->load($A)) === array('ch|sesarcmp-a|location'), $prog->load($A));

	section('sesar_compare.php refusals');
	foreach (array('scan' => array('sample_ids' => array('sesarcmp-old')), 'apply' => array('sample_id' => 'sesarcmp-old', 'igsn' => '10.58052/IEFAK0D03'),
		'left' => array(), 'save' => array('set' => array('skip|ask' => true)), 'clear' => array()) as $act => $extra) {
		$ch = curl_init('http://localhost/sesar_compare.php');
		curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
			CURLOPT_POSTFIELDS => json_encode(array('action' => $act) + $extra)));
		curl_exec($ch);
		check("$act: no session -> 401", curl_getinfo($ch, CURLINFO_HTTP_CODE) === 401);
		curl_close($ch);
	}
	check('refused calls wrote nothing', reg('sesarcmp-old', $A) === null);

} finally {
	SesarAccess::setEnvironmentForTests(null);
	cleanup();
	@unlink($STATE);
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
