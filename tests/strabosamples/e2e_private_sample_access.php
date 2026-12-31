<?php
/**
 * File: tests/strabosamples/e2e_private_sample_access.php
 * Description: Who opens a private sample's page and cards (samplesdb/lib/sample_access.php): the
 *              owner, the people it is shared with, and the people who share one of the owner's
 *              projects that holds it. Everyone else is told it is private and nothing else.
 *
 *              Run: docker exec -w /srv/app/www strabo-php php tests/strabosamples/e2e_private_sample_access.php
 *              Fixture users 94760 to 94769, everything named privacc-*; removed at the end.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'samplesdb/lib/sample_access.php';

$O = 94760;
$WHO = array('stranger' => 94761, 'reader' => 94762, 'invited' => 94763, 'removed' => 94764, 'field' => 94765,
             'halted' => 94766, 'micro' => 94767, 'exp' => 94768, 'host' => 94769);
$SPOT = 9476000000001; $DS = 9476000000002; $PROJ = 9476000000003; $OLDPROJ = 9476000000004;
$files = array(); $pass = 0; $fail = 0;
function check($name, $ok, $detail = '') {
	global $pass, $fail;
	if ($ok) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? '  [' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 300) . ']' : '') . "\n"; }
}
function cleanup() {
	global $db, $neodb, $files, $O;
	$db->query("DELETE FROM strabomicro.micro_members WHERE user_pkey BETWEEN 94760 AND 94769");
	$db->query("DELETE FROM micro_permalinks WHERE strabo_id LIKE 'privacc-%'");
	$db->query("DELETE FROM strabomicro.micro_projectmetadata WHERE strabo_id LIKE 'privacc-%'");
	$db->query("DELETE FROM straboexp.collaborators WHERE project_uuid LIKE 'privacc-%'");
	$db->query("DELETE FROM straboexp.experiment WHERE uuid LIKE 'privacc-%'");
	$db->query("DELETE FROM straboexp.project WHERE uuid LIKE 'privacc-%'");
	$db->query("DELETE FROM collaborators WHERE project_owner_user_pkey = 94760");
	if (samples_public_has_sesar_table($db)) $db->query("DELETE FROM strabosamples.sesar_registrations WHERE sample_userpkey = 94760");
	$db->query("DELETE FROM strabosamples.samples WHERE userpkey = 94760");
	$db->query("DELETE FROM users WHERE pkey BETWEEN 94760 AND 94769");
	$neodb->query("MATCH (n) WHERE n.userpkey = 94760 AND (n:User OR n:Project OR n:Dataset OR n:Spot) DETACH DELETE n");
	foreach ($files as $f) @unlink($f);
}
function sample($id, $links = array()) {
	global $db, $O;
	$db->prepare_query("INSERT INTO strabosamples.samples (id, userpkey, name, description, notes, custom_data, created_by, modified_by)
		VALUES ($1, $2, $3, 'secret description', $4, '{\"lab_code\":\"secret code\"}'::jsonb, $2, $2)", array($id, $O, "Secret name $id", "secret notes $id"));
	foreach ($links as $l) $db->prepare_query("INSERT INTO strabosamples.sample_subsystem_links (sample_id, sample_userpkey, subsystem, reference_id, reference_userpkey, reference_metadata)
		VALUES ($1, $2, $3, $4, $5, $6::jsonb)", array($id, $O, $l[0], $l[1], $l[2], json_encode($l[3])));
}
function http($path, $who) {
	global $sid;
	$ch = curl_init('http://localhost' . $path);
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30);
	if ($who !== null) $o[CURLOPT_HTTPHEADER] = array('Cookie: PHPSESSID=' . $sid[$who]);
	curl_setopt_array($ch, $o);
	$b = (string)curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
	return array('status' => $c, 'body' => $b, 'j' => json_decode($b, true),
		'p' => preg_match('#<script type="application/json" id="sd-data">(.*?)</script>#s', $b, $m) ? json_decode($m[1], true) : null);
}
/** 'full', 'private', 'invited', 'login' or a description of something unexpected */
function sees($id, $who) {
	$r = http('/samples/94760/' . $id, $who);
	if (preg_match('/(Warning|Notice|Fatal error|Deprecated):/', $r['body'])) return 'PHP message';
	if ($r['status'] === 200 && $r['p'] && $r['p']['sample']['notes'] === "secret notes $id") return 'full';
	if (strpos($r['body'], 'ecret ') !== false || $r['p']) return 'LEAK ' . $r['status'];
	if ($r['status'] === 403 && strpos($r['body'], 'You are invited to it') !== false) return 'invited';
	if ($r['status'] === 403 && strpos($r['body'], 'This sample is private.') !== false) return 'private';
	if ($r['status'] === 404 && strpos($r['body'], 'not found or not public') !== false) return 'login';
	return 'status ' . $r['status'];
}

cleanup();
try {
	$sid = array();
	foreach (array('owner' => $O) + $WHO as $n => $pk) {
		$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Priv', $2, $3, 'x', 'x', TRUE, FALSE)", array($pk, $n, "privacc$pk@test.strabospot.org"));
		$sid[$n] = substr(bin2hex(random_bytes(16)), 0, 26);
		$f = '/var/lib/php/sessions/sess_' . $sid[$n];
		file_put_contents($f, 'loggedin|s:3:"yes";userpkey|i:' . $pk . ';LAST_ACTIVITY|i:' . time() . ';');
		chmod($f, 0600); chown($f, 'www-data'); chgrp($f, 'www-data'); $files[] = $f;
	}
	// The spot is in $PROJ now; one link row still names the project it was in before.
	$neodb->query("CREATE (u:User {userpkey: $O})-[:HAS_PROJECT]->(p:Project {id: $PROJ, userpkey: $O, desc_project_name: 'privacc'})-[:HAS_DATASET]->(d:Dataset {id: $DS, userpkey: $O, name: 'privacc'})-[:HAS_SPOT]->(s:Spot {id: $SPOT, userpkey: $O, name: 'privacc'})");
	foreach (array(array($PROJ, 'field', 'f', 't'), array($PROJ, 'halted', 't', 't'), array($PROJ, 'invited', 'f', 'f'), array($OLDPROJ, 'stranger', 'f', 't')) as $c)
		$db->prepare_query("INSERT INTO collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, disabled, uuid) VALUES ($1, $2, $3, 'readonly', $4, $5, $6)",
			array((string)$c[0], $O, $WHO[$c[1]], $c[3], $c[2], 'privacc-' . $c[1]));
	foreach (array(array('privacc-m1', $O), array('privacc-m2', $WHO['host'])) as $m) {
		$db->prepare_query("INSERT INTO strabomicro.micro_projectmetadata (strabo_id, userpkey, name, ispublic) VALUES ($1, $2, 'privacc', FALSE)", $m);
		$id = $db->get_var_prepared("SELECT id FROM strabomicro.micro_projectmetadata WHERE strabo_id = $1 AND userpkey = $2", $m);
		foreach (array('micro' => 'active', 'invited' => 'invited', 'removed' => 'removed') as $n => $state)
			$db->prepare_query("INSERT INTO strabomicro.micro_members (project_id, user_pkey, role, state) VALUES ($1, $2, 'viewer', $3)", array((int)$id, $WHO[$n], $state));
	}
	$db->prepare_query("INSERT INTO straboexp.project (userpkey, uuid, name, ispublic) VALUES ($1, 'privacc-e1', 'privacc', FALSE)", array($O));
	foreach (array('exp' => 'active', 'invited' => 'invited') as $n => $state)
		$db->prepare_query("INSERT INTO straboexp.collaborators (project_uuid, user_pkey, role, state, invited_by) VALUES ('privacc-e1', $1, 'viewer', $2, $3)", array($WHO[$n], $state, $O));

	sample('privacc-plain');
	foreach (array('reader' => array('t', null), 'invited' => array('f', null), 'removed' => array('t', '2026-01-01')) as $n => $g)
		$db->prepare_query("INSERT INTO strabosamples.sample_collaborators (sample_id, sample_userpkey, collaborator_pkey, permission_level, uuid, accepted, removed_at, added_by)
			VALUES ('privacc-plain', $1, $2, 'readonly', $3, $4, $5, $1)", array($O, $WHO[$n], 'privacc-' . $n, $g[0], $g[1]));
	sample('privacc-field', array(array('field', (string)$SPOT, $O, array('dataset_id' => (string)$DS, 'project_id' => (string)$OLDPROJ))));
	sample('privacc-micro', array(array('micro', '1', $O, array('project_strabo_id' => 'privacc-m1'))));
	sample('privacc-exp', array(array('experimental', 'privacc-x', $O, array('project_uuid' => 'privacc-e1', 'experiment_uuid' => 'privacc-e1x'))));
	sample('privacc-theirs', array(array('micro', '1', $WHO['host'], array('project_strabo_id' => 'privacc-m2'))));

	echo "\n== who opens the page\n";
	$all = array_merge(array('owner'), array_keys($WHO));
	$open = array('privacc-plain' => array('owner', 'reader'), 'privacc-field' => array('owner', 'field', 'halted'),
		'privacc-micro' => array('owner', 'micro'), 'privacc-exp' => array('owner', 'exp'), 'privacc-theirs' => array('owner'));
	foreach ($open as $id => $may) {
		$wrong = array();
		foreach ($all as $n) {
			$want = in_array($n, $may, true) ? 'full' : (($id === 'privacc-plain' && $n === 'invited') ? 'invited' : 'private');
			$got = sees($id, $n);
			if ($got !== $want) $wrong[] = "$n: $got, expected $want";
		}
		check("$id: only " . implode(', ', $may), !$wrong, $wrong);
		check("$id: signed out, the sign-in page as before", sees($id, null) === 'login');
	}

	echo "\n== the cards follow the page\n";
	foreach (array('field' => 'privacc-field', 'micro' => 'privacc-micro', 'exp' => 'privacc-exp') as $k => $id) {
		$u = "/samples_{$k}_card.php?owner=$O&id=$id";
		$r = http($u, 'stranger');
		check("$k card: a stranger gets the same 404 as for a missing sample", $r['status'] === 404 && $r['body'] === http("/samples_{$k}_card.php?owner=$O&id=nothing", 'stranger')['body'], $r['body']);
		$r = http($u, $k);
		check("$k card: a person who shares the project gets an answer", $r['status'] === 200 && $r['j']['ok'] === true, $r['body']);
	}
	check('field card: the shared spot is in it', isset(http("/samples_field_card.php?owner=$O&id=privacc-field", 'field')['j']['cards']["$O|$SPOT"]));

	echo "\n== the graph is away\n";
	$away = function () { throw new Exception('away'); };
	check('the project named in the link row decides', samples_access($db, $away, 'privacc-field', $O, $WHO['stranger']) === 'full'
		&& samples_access($db, $away, 'privacc-field', $O, $WHO['field']) === 'none');

	if (samples_public_has_sesar_table($db)) {
		echo "\n== public only through its IGSN\n";
		$db->prepare_query("INSERT INTO strabosamples.sesar_registrations (sample_id, sample_userpkey, environment, igsn, origin, state, created_by)
			VALUES ('privacc-plain', $1, 'production', '10.58052/IEXXX9476', 'minted', 'active', $1)", array($O));
		$r = http("/samples/$O/privacc-plain", 'stranger');
		check('a stranger sees name and description, no notes, no own fields, no people', $r['status'] === 200 && $r['p']['sample']['name'] === 'Secret name privacc-plain'
			&& $r['p']['sample']['notes'] === null && $r['p']['sample']['custom_data'] === null && $r['p']['collaborators'] === array()
			&& strpos($r['body'], 'secret notes') === false && strpos($r['body'], 'secret code') === false, $r['status']);
		check('and is not taken for signed out', $r['p']['anonymous'] === false && $r['p']['public_only'] === true && strpos($r['body'], 'sd-wrap sd-public-only') !== false);
		check('the person it is shared with still sees the notes', sees('privacc-plain', 'reader') === 'full');
	}
} catch (Throwable $e) {
	check('the test ran to its end', false, $e->getMessage() . ' line ' . $e->getLine());
} finally {
	cleanup();
}
check('nothing left behind', (int)$db->get_var("SELECT (SELECT count(*) FROM strabosamples.samples WHERE userpkey = 94760) + (SELECT count(*) FROM users WHERE pkey BETWEEN 94760 AND 94769)") === 0);
echo "\n" . ($fail ? 'FAILURES' : 'ALL PASS') . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
