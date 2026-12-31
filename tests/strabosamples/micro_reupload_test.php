<?php
/**
 * File: micro_reupload_test.php
 * Description: Uploading a StraboMicro project again keeps what the website holds
 *              about its samples (custom fields, external links, IGSN, parent
 *              sample, people, history), through every way a project is replaced:
 *              /microdb, /jwtmicrodb, its older delete-and-recreate path, the
 *              upload in parts, and the rebuild of a synced project.
 *              Own accounts and projects, removed again.
 *
 *   docker exec strabo-php php /srv/app/www/tests/strabosamples/micro_reupload_test.php
 */
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
chdir('/srv/app/www');
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'includes/UUID.php';
require_once 'tests/lib/safe_rm.php';
// "old": the delete-and-recreate path of jwtmicrodb (one process per path: both classes have the same name)
$mode = $argv[1] ?? '';
if ($mode === '') {
	$bad = 0;
	foreach (array('microdb', 'jwt', 'jwt-old', 'parts', 'jwt-parts', 'synced') as $m) { passthru(PHP_BINARY . ' ' . escapeshellarg(__FILE__) . " $m", $x); if ($x) $bad++; }
	echo $bad ? "\n$bad PATHS FAILED\n" : "\nALL PATHS PASSED\n"; exit($bad ? 1 : 0);
}
if ($mode === 'jwt-old') define('MICRO_INPLACE_REBUILD', false);
require_once in_array($mode, array('microdb', 'parts')) ? 'microdb/strabomicroclass.php' : 'jwtmicrodb/strabomicroclass.php';
ini_set('display_errors', 'stderr'); error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);

$bad = 0;
function check($n, $c, $d = '') { global $bad, $mode; if (!$c) $bad++; echo ($c ? '  PASS  ' : '  FAIL  ') . "$mode: $n" . ($c || $d === '' ? '' : '  [' . substr(is_string($d) ? $d : json_encode($d), 0, 300) . ']') . "\n"; }
function one($sql, $p = array()) { global $db; return $db->get_var_prepared($sql, $p); }
function account($n) { $e = "reupload-$n-" . bin2hex(random_bytes(5)) . '@test.strabospot.org'; $pk = (int)one("WITH i AS (INSERT INTO users (firstname,lastname,password,hash,email,active,deleted) VALUES ('Reupload',$1,'x',$2,$3,true,false) RETURNING pkey) SELECT pkey FROM i", array($n, bin2hex(random_bytes(10)), $e)); if ($pk <= 0) { echo "no test account\n"; exit(1); } return $pk; }
$W = sys_get_temp_dir() . '/reupload_' . getmypid(); mkdir($W);
function zip($sid, $samples) {
	global $W; static $n = 0; $f = "$W/p" . (++$n) . '.zip'; $out = array();
	foreach ($samples as $id => $name) $out[] = array('id' => $id, 'label' => $name, 'sampleID' => $name, 'sampleNotes' => "notes of $name", 'latitude' => 44.123456, 'longitude' => -111.5, 'micrographs' => array());
	$z = new ZipArchive(); $z->open($f, ZipArchive::CREATE);
	$z->addFromString("$sid/project.json", json_encode(array('id' => $sid, 'name' => 'Reupload test', 'datasets' => array(array('id' => $sid . '9', 'name' => 'D', 'samples' => $out))))); $z->close(); return $f;
}
function up($sid, $samples) {
	global $db, $U, $mode; $f = zip($sid, $samples);
	$sm = new StraboMicro(null, $U, $db); $sm->setuserpkey($U); $sm->setuuid(new UUID());
	if ($mode === 'parts' || $mode === 'jwt-parts') { copy($f, "/StraboData/bigDriveData/tempFiles/micro_$sid.zip"); $r = $sm->insertProjectWithoutFile(array('project_id' => $sid, 'overwrite' => 'yes')); }
	else $r = $sm->insertProject(array('project_id' => $sid, 'overwrite' => 'yes'), array('tmp_name' => $f, 'name' => 'p.zip'));
	return $r->status ?? json_encode($r);
}
/** The server's rebuild of a synced project (MsWorker::build): row kept, rows deleted, loaded again. */
function rebuild($sid, $samples) {
	global $db, $U; $pid = pid($sid); $z = new ZipArchive(); $z->open(zip($sid, $samples)); $json = $z->getFromName("$sid/project.json"); $z->close();
	$sm = new StraboMicro(null, $U, $db); $sm->deleteProjectRows($sid, true); $r = $sm->loadProjectJSON($json, $pid, 'abc123', true); return isset($r->Error) ? $r->Error : 'success';
}
function pid($sid) { global $U; return (int)one("SELECT id FROM micro_projectmetadata WHERE userpkey=$1 AND strabo_id=$2", array($U, $sid)); }
function sample($id) { global $db, $U; return $db->get_row_prepared("SELECT * FROM strabosamples.samples WHERE id=$1 AND userpkey=$2", array($id, $U)); }
function links($id) { global $db, $U; $o = array(); foreach ((array)$db->get_results_prepared("SELECT reference_id FROM strabosamples.sample_subsystem_links WHERE sample_id=$1 AND sample_userpkey=$2 AND subsystem='micro' ORDER BY 1", array($id, $U)) as $r) $o[] = (int)$r->reference_id; return $o; }
function history($id) { global $U; return (int)one("SELECT count(*) FROM strabosamples.sample_changelog WHERE sample_id=$1 AND sample_userpkey=$2", array($id, $U)); }

$U = account('owner'); $F = account('friend'); $S = '8' . random_int(1000000000, 9999999999); $S2 = '8' . random_int(1000000000, 9999999999); $pids = array();
$A = $S . '1'; $P = $S . '2'; $X = $S . '3'; $B = $S . '4'; $N = $S . '5';	// A edited on the website, P its parent, X removed, B in two projects, N new
$again = $mode === 'synced' ? 'rebuild' : 'up';
try {
	$r = up($S, array($A => 'A', $P => 'P', $X => 'X', $B => 'B')); $pids[] = $old = pid($S);
	check('first upload', $r === 'success' && $old > 0 && sample($A) && sample($X), $r);
	$r = up($S2, array($B => 'B')); $pids[] = $two = pid($S2);
	check('one sample is in two projects', links($B) === array($old, $two) || links($B) === array($two, $old), links($B));

	$db->prepare_query("UPDATE strabosamples.samples SET custom_data=$3, external_links=$4, igsn='10.58052/TEST', parent_sample_id=$5, parent_userpkey=$2 WHERE id=$1 AND userpkey=$2", array($A, $U, '{"thin section":"yes"}', '[{"url":"https://example.org","label":"x"}]', $P));
	$db->prepare_query("INSERT INTO strabosamples.sample_collaborators (sample_id, sample_userpkey, collaborator_pkey, permission_level, uuid, accepted, added_by) VALUES ($1,$2,$3,'edit',$4,true,$2)", array($A, $U, $F, bin2hex(random_bytes(16))));
	$db->prepare_query("INSERT INTO strabosamples.sample_changelog (sample_id, sample_userpkey, changed_by, change_type, source_subsystem, changes) VALUES ($1,$2,$2,'update','samples','{}')", array($A, $U));
	$a = sample($A); $h = history($A);
	check('fixture: the website data is stored', $a->igsn === '10.58052/TEST' && $a->parent_sample_id === $P && strpos($a->custom_data, 'thin section') !== false && strpos((string)$a->external_links, 'example.org') !== false, $a);

	$r = $again($S, array($A => 'A', $P => 'P', $B => 'B', $N => 'N')); $pids[] = $new = pid($S); $b = sample($A);
	check('uploaded again', $r === 'success' && $new > 0, $r);
	foreach (array('custom_data' => 'custom fields', 'external_links' => 'external links', 'igsn' => 'IGSN', 'parent_sample_id' => 'parent sample', 'created_at' => 'date it was made') as $c => $what) check("$what kept", $b && $b->$c === $a->$c, $b->$c ?? null);
	check('person it is shared with kept', (int)one("SELECT count(*) FROM strabosamples.sample_collaborators WHERE sample_id=$1 AND sample_userpkey=$2 AND collaborator_pkey=$3 AND accepted", array($A, $U, $F)) === 1);
	check('history kept, no line for an upload that changed nothing', history($A) === $h, history($A) . " / $h");
	check('linked once, to the project as it is now', links($A) === array($new), links($A));
	check('a sample removed from the project is gone', !sample($X));
	check('a new sample is there', sample($N) && links($N) === array($new));
	$want = array($new, $two); sort($want); $got = links($B); sort($got); check('the sample in two projects keeps both links', $got === $want, $got);

	$again($S, array($A => 'A new name', $P => 'P')); $pids[] = pid($S); $c = sample($A);
	check('a change made in StraboMicro arrives, the custom fields stay', $c->name === 'A new name' && $c->custom_data === $a->custom_data);
	$log = (string)one("SELECT changes::text FROM strabosamples.sample_changelog WHERE sample_id=$1 AND sample_userpkey=$2 ORDER BY pkey DESC LIMIT 1", array($A, $U)); $d = json_decode($log, true)['spine_diff'] ?? array();
	check('and it is in the history with the old value', history($A) === $h + 1 && ($d['name']['old'] ?? '') === 'A' && array_keys($d) === array('name', 'notes'), $log);
	check('removed here, still used by the other project: stays', sample($B) && links($B) === array($two), links($B));

	// deleting: a sample the other project uses stays, with its details; the last delete takes it
	$again($S, array($A => 'A', $P => 'P', $B => 'B')); $pids[] = pid($S);
	$db->prepare_query("UPDATE strabosamples.samples SET custom_data=$3 WHERE id=$1 AND userpkey=$2", array($B, $U, '{"k":"v"}'));
	$sm = new StraboMicro(null, $U, $db); $sm->deleteProject($S); $b = sample($B);
	check('project deleted: the sample another project uses stays, with its custom fields', $b && links($B) === array($two) && strpos((string)$b->custom_data, '"v"') !== false && $b->micro_data !== null, links($B));
	check('project deleted: its own samples are gone', !sample($A) && !sample($P) && pid($S) === 0);
	$sm = new StraboMicro(null, $U, $db); $sm->deleteProject($S2);
	check('deleting the projects removes their samples', (int)one("SELECT count(*) FROM strabosamples.samples WHERE userpkey=$1", array($U)) === 0 && pid($S) === 0);
} finally {
	foreach (array($S, $S2) as $s) { if (pid($s)) { $sm = new StraboMicro(null, $U, $db); $sm->deleteProject($s); } }
	foreach (array_unique(array_filter($pids)) as $p) if (is_dir("/srv/app/www/straboMicroFiles/$p")) safe_rm("/srv/app/www/straboMicroFiles/$p");
	foreach (array($U, $F) as $pk) foreach (array('strabosamples.samples' => 'userpkey', 'strabosamples.sample_changelog' => 'sample_userpkey', 'up_down_stats' => 'userpkey', 'vprojects' => 'userpkey', 'micro_permalinks' => 'userpkey', 'users' => 'pkey') as $t => $c) $db->prepare_query("DELETE FROM $t WHERE $c = $1", array($pk));
	foreach (glob("$W/*") as $f) unlink($f); rmdir($W);
}
exit($bad ? 1 : 0);
