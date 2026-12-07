<?php
/**
 * File: tests/strabosamples/e2e_my_samples_select.php
 * Description: My Samples, two requests of Ellen Nelson (2026-12-04), over real HTTP:
 *
 *              1. Search by project name. The list carries project_names for every sample (the
 *                 StraboField, StraboMicro and StraboExperimental projects it is used in), the
 *                 page searches them and prints them on the card. A private StraboMicro or
 *                 StraboExperimental project's name goes only to that project's owner; a public
 *                 one, and any StraboField project, to everyone who may read the sample.
 *
 *              2. Select samples. The page carries the Select samples button, the selection bar
 *                 and the Add Collaborators popup. "Export selected" posts ids to
 *                 samples_tabular_download.php (only the caller's own samples come back).
 *                 "Add collaborators" posts invite_bulk to samples_collab.php (only the caller's
 *                 own samples are touched, one email per invited person). The invited person can
 *                 accept all pending invitations at once (samples_invitations.php accept_all).
 *
 *              Fixtures: users 94880-94883, samples "msel-*", graph ids 977988000000001-099,
 *              StraboMicro projects "msel-*", StraboExperimental projects of those users.
 *              Everything is removed at the end. Mail goes to @test.strabospot.org addresses,
 *              which are always filed to mail.log and never sent.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/strabosamples/e2e_my_samples_select.php
 *
 * @package    StraboSpot Tests
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'includes/StraboMail.php';

$OWNER = 94880; $FRIEND = 94881; $SECOND = 94882; $STRANGER = 94883;
$U = array($OWNER, $FRIEND, $SECOND, $STRANGER);
$NEO_MIN = 977988000000001; $NEO_MAX = 977988000000099;
$PROJ = 977988000000001; $DS = 977988000000002; $SPOT = 977988000000003;
$sessionFiles = array();
$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 500) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }

function cleanup() {
	global $db, $neodb, $U, $sessionFiles, $NEO_MIN, $NEO_MAX;
	$in = implode(',', array_map('intval', $U));
	$neodb->query("MATCH (s:Spot) WHERE s.id >= $NEO_MIN AND s.id <= $NEO_MAX DETACH DELETE s");
	$neodb->query("MATCH (d:Dataset) WHERE d.id >= $NEO_MIN AND d.id <= $NEO_MAX DETACH DELETE d");
	$neodb->query("MATCH (p:Project) WHERE p.id >= $NEO_MIN AND p.id <= $NEO_MAX DETACH DELETE p");
	$neodb->query("MATCH (u:User) WHERE u.userpkey IN [$in] DETACH DELETE u");
	$db->query("DELETE FROM strabosamples.sample_collaborators WHERE sample_userpkey IN ($in) OR collaborator_pkey IN ($in)");
	foreach (array('sample_changelog', 'sample_subsystem_links') as $t) {
		if ($db->get_var("select to_regclass('strabosamples.$t')")) $db->query("DELETE FROM strabosamples.$t WHERE sample_userpkey IN ($in)");
	}
	$db->query("DELETE FROM strabosamples.samples WHERE userpkey IN ($in)");
	$db->query("DELETE FROM straboexp.experiment WHERE userpkey IN ($in)");
	$db->query("DELETE FROM straboexp.project WHERE userpkey IN ($in)");
	$db->query("DELETE FROM micro_projectmetadata WHERE strabo_id LIKE 'msel-%'");
	$db->query("DELETE FROM users WHERE pkey IN ($in)");
	foreach ($sessionFiles as $f) @unlink($f);
}
function forgeSession($pkey) {
	global $sessionFiles;
	$sid = substr(bin2hex(random_bytes(16)), 0, 26);
	$path = '/var/lib/php/sessions/sess_' . $sid;
	file_put_contents($path, 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';LAST_ACTIVITY|i:' . time() . ';');
	chmod($path, 0600); @chown($path, 'www-data'); @chgrp($path, 'www-data');
	$sessionFiles[] = $path;
	return $sid;
}
/** $json: array -> JSON body; $form: array -> form post. */
function http($url, $sid = null, $json = null, $form = null) {
	$ch = curl_init('http://localhost' . $url);
	$h = array();
	if ($sid !== null) $h[] = 'Cookie: PHPSESSID=' . $sid;
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false);
	if ($json !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = json_encode($json); $h[] = 'Content-Type: application/json'; }
	if ($form !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($form); }
	$o[CURLOPT_HTTPHEADER] = $h;
	curl_setopt_array($ch, $o);
	$body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
	return array($code, $body);
}
/** My Samples as $sid sees it: the page and its embedded list keyed by sample id. */
function mySamples($sid) {
	list($code, $body) = http('/my_samples', $sid);
	$list = preg_match('#<script type="application/json" id="ms-data">(.*?)</script>#s', $body, $m) ? json_decode($m[1], true) : null;
	$byId = array();
	foreach ((is_array($list) ? $list : array()) as $s) $byId[$s['id']] = $s;
	$inv = preg_match('#<script type="application/json" id="ms-invitations-data">(.*?)</script>#s', $body, $m) ? json_decode($m[1], true) : null;
	return array('status' => $code, 'body' => $body, 'samples' => $byId, 'invitations' => $inv);
}
/** "subsystem: name" strings of one listed sample, sorted. */
function names($sample) {
	$out = array();
	foreach ((isset($sample['project_names']) ? $sample['project_names'] : array()) as $p) $out[] = $p['subsystem'] . ': ' . $p['name'];
	sort($out);
	return $out;
}
function mkSample($id, $owner, $name) {
	global $db;
	$db->prepare_query("INSERT INTO strabosamples.samples (id, userpkey, name, description, created_by, modified_by) VALUES ($1, $2, $3, 'Select fixture', $2, $2)", array($id, $owner, $name));
}
function mkLink($id, $owner, $subsystem, $refId, $meta) {
	global $db;
	$db->prepare_query("INSERT INTO strabosamples.sample_subsystem_links (sample_id, sample_userpkey, subsystem, reference_id, reference_userpkey, reference_metadata)
		VALUES ($1, $2, $3, $4, $2, $5::jsonb)", array($id, $owner, $subsystem, (string)$refId, json_encode($meta)));
}
function grants($collab) {
	global $db, $OWNER;
	$rows = $db->get_results("SELECT sample_id, permission_level, accepted, removed_at FROM strabosamples.sample_collaborators
		WHERE sample_userpkey = $OWNER AND collaborator_pkey = " . (int)$collab . " ORDER BY sample_id, pkey");
	$out = array();
	foreach ((is_array($rows) ? $rows : array()) as $r) {
		$out[] = $r->sample_id . ':' . $r->permission_level . ':' . (($r->accepted === 't' || $r->accepted === true) ? 'accepted' : 'pending') . ($r->removed_at !== null ? ':removed' : '');
	}
	return $out;
}
$logFile = StraboMail::logFile();
clearstatcache();
$logMark = is_file($logFile) ? filesize($logFile) : 0;
/** Mail filed since the last call: array of {to, subject, body}. */
function newMail() {
	global $logFile, $logMark;
	clearstatcache();
	$size = is_file($logFile) ? filesize($logFile) : 0;
	$chunk = $size > $logMark ? file_get_contents($logFile, false, null, $logMark) : '';
	$logMark = $size;
	$out = array();
	foreach (preg_split('/^---$/m', $chunk) as $part) {
		if (preg_match('/^\s*\[[^\]]+\] To: (\S+)\nSubject: ([^\n]*)\n(.*)$/s', $part, $m)) $out[] = array('to' => $m[1], 'subject' => $m[2], 'body' => $m[3]);
	}
	return $out;
}

cleanup();
foreach (array($OWNER => 'Owner', $FRIEND => 'Friend', $SECOND => 'Second', $STRANGER => 'Stranger') as $u => $n) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Select', $2, $3, 'x', 'x', TRUE, FALSE)",
		array($u, $n, "msel$u@test.strabospot.org"));
}
$mail = function ($u) { return "msel$u@test.strabospot.org"; };

try {

// ---- Fixture: five samples of the owner, one of the friend, one of the stranger ----
mkSample('msel-field', $OWNER, 'F-1');      // in a StraboField project
mkSample('msel-micro-priv', $OWNER, 'M-1'); // in the owner's private StraboMicro project
mkSample('msel-micro-pub', $OWNER, 'M-2');  // in the owner's public StraboMicro project
mkSample('msel-exp', $OWNER, 'X-1');        // in a private StraboExperimental project, and the same Field project
mkSample('msel-plain', $OWNER, 'P-1');      // in no project
mkSample('msel-theirs', $FRIEND, 'T-1');    // the friend's own, shared with the owner
mkSample('msel-plain', $FRIEND, 'P-1 of the friend');   // same id as the owner's: an invitation to it cannot be accepted
mkSample('msel-far', $STRANGER, 'Far');

$neodb->query("CREATE (u:User {userpkey: $OWNER})");
$neodb->query("MATCH (u:User {userpkey: $OWNER})
	CREATE (p:Project {id: $PROJ, userpkey: $OWNER, desc_project_name: 'Sage Hen Mapping'})
	CREATE (d:Dataset {id: $DS, userpkey: $OWNER, name: 'Week one'})
	CREATE (s:Spot {id: $SPOT, userpkey: $OWNER, name: 'Outcrop'})
	CREATE (u)-[:HAS_PROJECT]->(p) CREATE (p)-[:HAS_DATASET]->(d) CREATE (d)-[:HAS_SPOT]->(s)");
mkLink('msel-field', $OWNER, 'field', $SPOT, array('dataset_id' => (string)$DS));
mkLink('msel-exp', $OWNER, 'field', $SPOT, array('dataset_id' => (string)$DS));

$db->prepare_query("INSERT INTO micro_projectmetadata (strabo_id, userpkey, name, ispublic) VALUES ('msel-priv', $1, 'Private Thin Sections', 'f')", array($OWNER));
$db->prepare_query("INSERT INTO micro_projectmetadata (strabo_id, userpkey, name, ispublic) VALUES ('msel-pub', $1, 'Public Thin Sections', 't')", array($OWNER));
// Another account's upload of the same project file (same strabo_id): its name must not be picked up.
$db->prepare_query("INSERT INTO micro_projectmetadata (strabo_id, userpkey, name, ispublic) VALUES ('msel-priv', $1, 'Somebody elses copy', 't')", array($STRANGER));
mkLink('msel-micro-priv', $OWNER, 'micro', 1, array('project_strabo_id' => 'msel-priv', 'micrograph_count' => 2));
mkLink('msel-micro-pub', $OWNER, 'micro', 2, array('project_strabo_id' => 'msel-pub', 'micrograph_count' => 1));

$db->prepare_query("INSERT INTO straboexp.project (userpkey, uuid, name, ispublic) VALUES ($1, 'msel-xp', 'Creep Runs', 'f')", array($OWNER));
$xp = (int)$db->get_var("SELECT pkey FROM straboexp.project WHERE uuid = 'msel-xp' AND userpkey = $OWNER");
$db->prepare_query("INSERT INTO straboexp.experiment (project_pkey, userpkey, uuid, id) VALUES ($1, $2, 'msel-xp-run', 'RUN-1')", array($xp, $OWNER));
$xe = (int)$db->get_var("SELECT pkey FROM straboexp.experiment WHERE uuid = 'msel-xp-run' AND userpkey = $OWNER");
mkLink('msel-exp', $OWNER, 'experimental', $xe, array('experiment_uuid' => 'msel-xp-run', 'experiment_pkey' => $xe, 'project_pkey' => $xp));

// The friend already reads every sample of the owner; the owner reads the friend's sample.
foreach (array('msel-field', 'msel-micro-priv', 'msel-micro-pub', 'msel-exp') as $i => $id) {
	$db->prepare_query("INSERT INTO strabosamples.sample_collaborators (sample_id, sample_userpkey, collaborator_pkey, permission_level, uuid, accepted, accepted_at, added_by)
		VALUES ($1, $2, $3, 'readonly', $4, TRUE, now(), $2)", array($id, $OWNER, $FRIEND, "msel-seed-$i"));
}
$db->prepare_query("INSERT INTO strabosamples.sample_collaborators (sample_id, sample_userpkey, collaborator_pkey, permission_level, uuid, accepted, accepted_at, added_by)
	VALUES ('msel-theirs', $1, $2, 'edit', 'msel-seed-t', TRUE, now(), $1)", array($FRIEND, $OWNER));

$sOwner = forgeSession($OWNER); $sFriend = forgeSession($FRIEND); $sSecond = forgeSession($SECOND); $sStranger = forgeSession($STRANGER);

section('1. project names on the list');
$o = mySamples($sOwner);
check('the page opens for the owner with six samples (five own, one shared)', $o['status'] === 200 && count($o['samples']) === 6, array($o['status'], array_keys($o['samples'])));
check('a sample in a StraboField project carries the project name', names($o['samples']['msel-field'] ?? array()) === array('field: Sage Hen Mapping'), $o['samples']['msel-field']['project_names'] ?? null);
check('a sample in the owner\'s private StraboMicro project carries its name (the owner\'s copy, not another account\'s)', names($o['samples']['msel-micro-priv'] ?? array()) === array('micro: Private Thin Sections'), $o['samples']['msel-micro-priv']['project_names'] ?? null);
check('a sample in a public StraboMicro project carries its name', names($o['samples']['msel-micro-pub'] ?? array()) === array('micro: Public Thin Sections'), $o['samples']['msel-micro-pub']['project_names'] ?? null);
check('a sample in a Field and an Experimental project carries both names', names($o['samples']['msel-exp'] ?? array()) === array('experimental: Creep Runs', 'field: Sage Hen Mapping'), $o['samples']['msel-exp']['project_names'] ?? null);
check('a sample in no project carries an empty list', ($o['samples']['msel-plain']['project_names'] ?? null) === array(), $o['samples']['msel-plain']['project_names'] ?? null);
check('the list does not carry field_origins (not asked for)', !array_key_exists('field_origins', $o['samples']['msel-field'] ?? array('field_origins' => 1)));

$f = mySamples($sFriend);
check('a collaborator sees the StraboField project name', names($f['samples']['msel-field'] ?? array()) === array('field: Sage Hen Mapping'), $f['samples']['msel-field']['project_names'] ?? null);
check('a collaborator does NOT see a private StraboMicro project\'s name', names($f['samples']['msel-micro-priv'] ?? array('project_names' => array(array('subsystem' => '?', 'name' => '?')))) === array(), $f['samples']['msel-micro-priv']['project_names'] ?? null);
check('a collaborator sees a public StraboMicro project\'s name', names($f['samples']['msel-micro-pub'] ?? array()) === array('micro: Public Thin Sections'), $f['samples']['msel-micro-pub']['project_names'] ?? null);
check('a collaborator does NOT see a private StraboExperimental project\'s name (the Field one stays)', names($f['samples']['msel-exp'] ?? array()) === array('field: Sage Hen Mapping'), $f['samples']['msel-exp']['project_names'] ?? null);
check('no private name anywhere in the collaborator\'s page', strpos($f['body'], 'Private Thin Sections') === false && strpos($f['body'], 'Creep Runs') === false && strpos($f['body'], 'Somebody elses copy') === false);
$x = mySamples($sStranger);
check('a stranger\'s page holds none of it', $x['status'] === 200 && array_keys($x['samples']) === array('msel-far') && strpos($x['body'], 'Sage Hen Mapping') === false, array_keys($x['samples']));
$db->prepare_query("UPDATE straboexp.project SET ispublic = TRUE WHERE pkey = $1", array($xp));
$f2 = mySamples($sFriend);
check('once the StraboExperimental project is public, the collaborator sees its name', names($f2['samples']['msel-exp'] ?? array()) === array('experimental: Creep Runs', 'field: Sage Hen Mapping'), $f2['samples']['msel-exp']['project_names'] ?? null);
$db->prepare_query("UPDATE straboexp.project SET ispublic = FALSE WHERE pkey = $1", array($xp));

section('1. the page searches and shows them');
$b = $o['body'];
check('the search looks in the project names', strpos($b, "projectNames(sample).join(' '),") !== false);
check('the card prints a Project row', strpos($b, "(projects.length === 1 ? 'Project' : 'Projects')") !== false);
check('the search box says so', strpos($b, 'placeholder="Search ID, project, description') !== false);

section('2. the page carries the selection controls');
check('one Select samples button', substr_count($b, 'id="ms-select-btn"') === 1 && strpos($b, '>Select samples</button>') !== false);
check('the selection bar starts hidden and holds its six controls', strpos($b, '<div class="ms-select-bar" id="ms-select-bar" hidden>') !== false
	&& !array_filter(array('ms-select-count', 'ms-select-all', 'ms-select-none', 'ms-select-export', 'ms-select-collab', 'ms-select-done', 'ms-select-note'),
		function ($id) use ($b) { return substr_count($b, 'id="' . $id . '"') !== 1; }));
check('Export selected posts to the download page', (bool)preg_match('~<form id="ms-select-export-form" method="post" action="/samples_tabular_download\.php\?what=export" hidden>\s*<input type="hidden" name="ids"~', $b));
check('the Add Collaborators popup starts hidden, with the email box and the two levels', strpos($b, '<div id="ms-bulk-overlay" class="ms-modal-overlay" hidden>') !== false
	&& substr_count($b, 'id="ms-bulk-emails"') === 1 && (bool)preg_match('~<select id="ms-bulk-level">\s*<option value="edit">Can edit</option>\s*<option value="readonly">Read-only</option>~', $b));
check('no Accept all button without two pending invitations', strpos($b, 'id="ms-invitations-accept-all"') === false);
$newCode = '';
foreach (array('// ---- Select samples ----' => '// ---- Create-sample modal ----', '/* ---- Select samples: checkboxes' => '/* ---- Show: ownership filter tabs') as $from => $to) {
	$a = strpos($b, $from); $z = strpos($b, $to);
	if ($a !== false && $z !== false && $z > $a) $newCode .= substr($b, $a, $z - $a);
}
check('no em dash in the new code', $newCode !== '' && strpos($newCode, "\xE2\x80\x94") === false && strpos($newCode, '&mdash;') === false);

section('2. export selected');
list($code, $csv) = http('/samples_tabular_download.php?what=export&format=csv', $sOwner);
check('the plain export still holds all five own samples and not the shared one', $code === 200 && preg_match_all('/^msel-/m', $csv) === 5 && strpos($csv, 'msel-theirs') === false, array($code, substr($csv, 0, 300)));
list($code, $csv) = http('/samples_tabular_download.php?what=export&format=csv', $sOwner, null, array('ids' => json_encode(array('msel-field', 'msel-plain', 'msel-theirs', 'msel-far', 'no-such-sample'))));
check('a posted selection: only the selected own samples', $code === 200 && strpos($csv, 'msel-field') !== false && strpos($csv, 'msel-plain') !== false && preg_match_all('/^msel-/m', $csv) === 2, array($code, substr($csv, 0, 400)));
check('the shared sample and the stranger\'s sample are not in it', strpos($csv, 'msel-theirs') === false && strpos($csv, 'msel-far') === false && strpos($csv, 'Far') === false);
list($code, $csv0) = http('/samples_tabular_download.php?what=export&format=csv', $sOwner, null, array('ids' => json_encode(array('msel-far'))));
check('a selection with none of the caller\'s own samples: the header row only', $code === 200 && strpos($csv0, 'msel-') === false && substr_count(trim($csv0), "\n") === 0, array($code, $csv0));
list($code, $csv1) = http('/samples_tabular_download.php?what=export&format=csv', $sOwner, null, array('ids' => 'not json'));
check('a posted selection that cannot be read exports nothing (never everything)', $code === 200 && strpos($csv1, 'msel-') === false, array($code, substr($csv1, 0, 200)));
list($code, $xlsx) = http('/samples_tabular_download.php?what=export', $sOwner, null, array('ids' => json_encode(array('msel-field'))));
check('the spreadsheet form of it is a real xlsx file', $code === 200 && substr($xlsx, 0, 2) === 'PK' && strlen($xlsx) > 2000, array($code, strlen($xlsx)));
list($code, $body) = http('/samples_tabular_download.php?what=export&format=csv', null, null, array('ids' => json_encode(array('msel-field'))));
check('signed out: no export', strpos((string)$body, 'msel-field') === false, array($code, substr((string)$body, 0, 120)));

section('2. add collaborators to the selection');
newMail();
$three = array('msel-field', 'msel-micro-priv', 'msel-plain');
list($code, $body) = http('/samples_collab.php', $sOwner, array('action' => 'invite_bulk', 'sample_ids' => array_merge($three, array('msel-theirs', 'no-such-sample')),
	'emails' => array($mail($FRIEND), strtoupper($mail($SECOND)), 'nobody-msel@test.strabospot.org', $mail($OWNER)), 'permission_level' => 'edit'));
$r = json_decode($body, true);
$by = array();
foreach (($r['results'] ?? array()) as $x) $by[$x['email']] = $x;
check('200, three own samples taken, two ids left out (one shared with the caller, one unknown)', $code === 200 && !empty($r['ok']) && ($r['samples'] ?? null) === 3 && ($r['skipped_not_owned'] ?? null) === 2, array($code, $body));
$fr = $by[$mail($FRIEND)] ?? array();
check('the friend (already on two of the three): invited to one, two left as they are', ($fr['status'] ?? '') === 'invited' && $fr['invited'] === 1 && $fr['re_enabled'] === 0 && $fr['already_active'] === 2 && $fr['emailed'] === true, $fr);
$se = $by[$mail($SECOND)] ?? array();
check('the second person (address typed in capitals): invited to all three', ($se['status'] ?? '') === 'invited' && $se['invited'] === 3 && $se['already_active'] === 0 && $se['emailed'] === true, $se);
check('an unknown address and the caller\'s own address: nothing done', ($by['nobody-msel@test.strabospot.org']['status'] ?? '') === 'unknown' && ($by[$mail($OWNER)]['status'] ?? '') === 'is_owner', $by);
check('the friend\'s rows: the two old grants untouched, one new pending edit grant', grants($FRIEND) === array('msel-exp:readonly:accepted', 'msel-field:readonly:accepted', 'msel-micro-priv:readonly:accepted', 'msel-micro-pub:readonly:accepted', 'msel-plain:edit:pending'), grants($FRIEND));
check('the second person\'s rows: three pending edit grants', grants($SECOND) === array('msel-field:edit:pending', 'msel-micro-priv:edit:pending', 'msel-plain:edit:pending'), grants($SECOND));
check('nothing was written on the friend\'s own sample', (int)$db->get_var("SELECT count(*) FROM strabosamples.sample_collaborators WHERE sample_userpkey = $FRIEND AND sample_id = 'msel-theirs'") === 1);
$uu = $db->get_results("SELECT uuid FROM strabosamples.sample_collaborators WHERE sample_userpkey = $OWNER AND collaborator_pkey = $SECOND");
check('each new grant has its own invitation id', count(array_unique(array_map(function ($x) { return $x->uuid; }, $uu))) === 3 && strlen($uu[0]->uuid) >= 32, $uu);
$sent = newMail();
$to = array();
foreach ($sent as $m) $to[$m['to']][] = $m;
check('ONE email per invited person, none to anyone else', count($sent) === 2 && count($to[$mail($FRIEND)] ?? array()) === 1 && count($to[$mail($SECOND)] ?? array()) === 1, array_map(function ($m) { return $m['to'] . ' | ' . $m['subject']; }, $sent));
$m2 = $to[$mail($SECOND)][0] ?? array('subject' => '', 'body' => '');
check('the email for three samples counts them and names them', strpos($m2['subject'], 'invited you to collaborate on 3 samples in StraboSamples') !== false
	&& strpos($m2['body'], 'F-1') !== false && strpos($m2['body'], 'M-1') !== false && strpos($m2['body'], 'P-1') !== false && strpos($m2['body'], 'Can edit') !== false && strpos($m2['body'], '/my_samples') !== false, $m2);
$m1 = $to[$mail($FRIEND)][0] ?? array('subject' => '', 'body' => '');
check('the email for one sample names only that sample', strpos($m1['subject'], 'invited you to collaborate on sample "P-1" in StraboSamples') !== false && strpos($m1['body'], 'F-1') === false, $m1);

list($code, $body) = http('/samples_collab.php', $sOwner, array('action' => 'invite_bulk', 'sample_ids' => $three, 'emails' => array($mail($SECOND)), 'permission_level' => 'readonly'));
$r = json_decode($body, true);
check('asked again: nothing new, no second email, the pending grants keep their level', $code === 200 && ($r['results'][0]['status'] ?? '') === 'nothing_new' && $r['results'][0]['already_active'] === 3 && $r['results'][0]['emailed'] === false
	&& newMail() === array() && grants($SECOND) === array('msel-field:edit:pending', 'msel-micro-priv:edit:pending', 'msel-plain:edit:pending'), array($body, grants($SECOND)));

$db->query("UPDATE strabosamples.sample_collaborators SET removed_at = now() WHERE sample_userpkey = $OWNER AND collaborator_pkey = $SECOND AND sample_id = 'msel-field'");
list($code, $body) = http('/samples_collab.php', $sOwner, array('action' => 'invite_bulk', 'sample_ids' => array('msel-field', 'msel-plain', 'msel-exp'), 'emails' => array($mail($SECOND)), 'permission_level' => 'readonly'));
$r = json_decode($body, true); $x = $r['results'][0] ?? array();
check('a removed grant is offered again, a new sample is added, the waiting one is left', $code === 200 && ($x['status'] ?? '') === 'invited' && $x['re_enabled'] === 1 && $x['invited'] === 1 && $x['already_active'] === 1, $body);
check('rows: the removed one is pending again at the new level, no second row for it', grants($SECOND) === array('msel-exp:readonly:pending', 'msel-field:readonly:pending', 'msel-micro-priv:edit:pending', 'msel-plain:edit:pending'), grants($SECOND));
$sent = newMail();
check('one email for that, naming the two samples', count($sent) === 1 && strpos($sent[0]['subject'], '2 samples') !== false && strpos($sent[0]['body'], 'Read-only') !== false, $sent);

section('2. who may not');
$before = (int)$db->get_var("SELECT count(*) FROM strabosamples.sample_collaborators WHERE sample_userpkey = $OWNER");
list($code, $body) = http('/samples_collab.php', $sStranger, array('action' => 'invite_bulk', 'sample_ids' => $three, 'emails' => array($mail($STRANGER), $mail($SECOND)), 'permission_level' => 'edit'));
check('a stranger naming the owner\'s samples: 403, nothing written, no mail', $code === 403 && (json_decode($body, true)['error'] ?? '') === 'no_owned_samples'
	&& (int)$db->get_var("SELECT count(*) FROM strabosamples.sample_collaborators WHERE sample_userpkey = $OWNER") === $before && newMail() === array(), array($code, $body));
list($code, $body) = http('/samples_collab.php', $sFriend, array('action' => 'invite_bulk', 'sample_ids' => array('msel-field', 'msel-micro-pub'), 'emails' => array($mail($STRANGER)), 'permission_level' => 'edit'));
check('a collaborator (not the owner) naming the shared samples: 403, nothing written', $code === 403 && (int)$db->get_var("SELECT count(*) FROM strabosamples.sample_collaborators WHERE collaborator_pkey = $STRANGER") === 0, array($code, $body));
list($code, $body) = http('/samples_collab.php', null, array('action' => 'invite_bulk', 'sample_ids' => $three, 'emails' => array($mail($SECOND)), 'permission_level' => 'edit'));
check('signed out: 401', $code === 401, $code);
list($code, $body) = http('/samples_collab.php', $sOwner, array('action' => 'invite_bulk', 'sample_ids' => $three, 'emails' => array($mail($SECOND)), 'permission_level' => 'owner'));
check('an unknown level: 400', $code === 400 && (json_decode($body, true)['error'] ?? '') === 'invalid_permission_level', array($code, $body));
list($code, $body) = http('/samples_collab.php', $sOwner, array('action' => 'invite_bulk', 'sample_ids' => array(), 'emails' => array($mail($SECOND)), 'permission_level' => 'edit'));
check('no samples: 400', $code === 400 && (json_decode($body, true)['error'] ?? '') === 'no_samples', array($code, $body));
list($code, $body) = http('/samples_collab.php', $sOwner, array('action' => 'invite_bulk', 'sample_ids' => $three, 'emails' => array(' ', ''), 'permission_level' => 'edit'));
check('no addresses: 400', $code === 400 && (json_decode($body, true)['error'] ?? '') === 'no_emails', array($code, $body));
list($code, $body) = http('/samples_collab.php', $sOwner, array('action' => 'list', 'sample_id' => 'msel-field', 'owner_pkey' => $OWNER));
check('the one-sample calls of the same page still answer', $code === 200 && !empty(json_decode($body, true)['ok']), array($code, substr($body, 0, 200)));

section('2. the invited person accepts all at once');
$s = mySamples($sSecond);
check('the second person has four pending invitations and an Accept all button', count($s['invitations'] ?? array()) === 4 && substr_count($s['body'], 'id="ms-invitations-accept-all"') === 1 && count($s['samples']) === 0, array(count($s['invitations'] ?? array()), array_keys($s['samples'])));
$fb = mySamples($sFriend);
check('the friend has one pending invitation and no Accept all button (one needs none)', count($fb['invitations'] ?? array()) === 1 && strpos($fb['body'], 'id="ms-invitations-accept-all"') === false, count($fb['invitations'] ?? array()));
list($code, $body) = http('/samples_invitations.php', $sSecond, array('action' => 'accept_all'));
$r = json_decode($body, true);
check('accept_all: four accepted', $code === 200 && !empty($r['ok']) && $r['accepted'] === 4 && $r['conflicts'] === 0 && $r['failed'] === 0, array($code, $body));
$s = mySamples($sSecond);
check('they are on the second person\'s list now, shared, and nothing is pending', count($s['samples']) === 4 && ($s['samples']['msel-field']['relationship'] ?? '') === 'shared_with_me' && ($s['invitations'] ?? null) === array(), array(array_keys($s['samples']), $s['invitations']));
list($code, $body) = http('/samples_invitations.php', $sFriend, array('action' => 'accept_all'));
$r = json_decode($body, true);
check('the friend already owns a sample with that id: it stays pending and is counted', $code === 200 && $r['accepted'] === 0 && $r['conflicts'] === 1 && grants($FRIEND)[4] === 'msel-plain:edit:pending', array($body, grants($FRIEND)));
list($code, $body) = http('/samples_invitations.php', $sStranger, array('action' => 'accept_all'));
check('somebody with no invitations: nothing accepted, nothing breaks', $code === 200 && (json_decode($body, true)['accepted'] ?? null) === 0, array($code, $body));
list($code, $body) = http('/samples_invitations.php', null, array('action' => 'accept_all'));
check('signed out: 401', $code === 401, $code);

} finally { cleanup(); }

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
