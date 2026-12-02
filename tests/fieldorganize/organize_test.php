<?php
/**
 * File: tests/fieldorganize/organize_test.php
 * Description: Suite for "Organize Datasets" (StraboField data management
 *              tools, phase 2, 2026-12-02): includes/fieldorganize/,
 *              field_organize.php, field_organize_status.php, the My Field
 *              Data entry.
 *
 *              A made-up project of three datasets with the ties a split can
 *              cut: a spot drawn on a photo (in the photo's dataset and in
 *              another one), a sample spot named by its parent, an interval
 *              of a strat section, and a spot that sits in two datasets.
 *              Spots are moved and datasets merged through the class, through
 *              the background job and through the page. After every change:
 *              no spot is lost, no spot sits where it should not, every spot
 *              is stored exactly as before (its "last changed" time
 *              included), and the lists that follow a spot's dataset (PG
 *              mirror, StraboSamples) agree. After every Undo, and after a
 *              change that fails half way, the project is exactly as it was.
 *
 *              Fixture users 94851 and 94852 (emails fotest99-...); everything
 *              the suite makes is removed again.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/fieldorganize/organize_test.php
 *
 * @package    StraboSpot Tests
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
error_reporting(E_ERROR);
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'db/strabospotclass.php';
require_once 'includes/geophp/geoPHP.inc';
require_once 'includes/UUID.php';
require_once 'db/lib/search_sync.php';
require_once 'includes/fieldorganize/FieldOrganizeJob.php';

$OWNER = 94851; $OTHER = 94852;
$FIX = array($OWNER => 'fotest99-owner@example.org', $OTHER => 'fotest99-other@example.org');
$BASE = 'http://localhost';
$SESS = '/var/lib/php/sessions';
$TOKEN = bin2hex(random_bytes(16));
$ROOT = '/srv/app/www';

$P = 94851000000001; $D1 = 94851000000011; $D2 = 94851000000012; $D3 = 94851000000013;
$S1 = 94851000000101; $S2 = 94851000000102; $S3 = 94851000000103; $S4 = 94851000000104; $S5 = 94851000000105;
$S6 = 94851000000106; $S7 = 94851000000107; $S8 = 94851000000108; $S9 = 94851000000109; $S10 = 94851000000110;
$IMG1 = 94851000000201; $IMG3 = 94851000000203; $SMP1 = 94851000000301; $SECTION = 94851000000601;
$XP = 94852000000001; $XD = 94852000000011; $XS = 94852000000101;

$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 1200) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }
function strabo($pk) { global $db, $neodb; $s = new StraboSpot($neodb, $pk, $db); $s->setuuid(new UUID()); return $s; }
$sids = array();
function cleanup() {
	global $db, $neodb, $FIX, $SESS, $sids, $ROOT;
	$in = implode(',', array_keys($FIX));
	foreach ($neodb->get_results("MATCH (i:Image) WHERE i.userpkey IN [$in] RETURN i.id AS id") ?: array() as $r) @unlink("$ROOT/versions/images/" . $r->get('id'));
	$neodb->query("MATCH (n) WHERE n.userpkey IN [$in] DETACH DELETE n");
	$arr = "{" . $in . "}";
	$db->prepare_query("DELETE FROM strabosearch.item_hit WHERE item_userpkey = ANY($1) OR project_userpkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM strabosearch.image_hit WHERE image_userpkey = ANY($1) OR project_userpkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM project WHERE user_pkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM dataset WHERE user_pkey = ANY($1)", array($arr));
	foreach (array('sample_subsystem_links', 'sample_collaborators', 'sample_changelog') as $t) $db->query("delete from strabosamples.$t where sample_userpkey in ($in)");
	$db->query("delete from strabosamples.samples where userpkey in ($in)");
	$rows = $db->get_results_prepared("select uuid from versions where userpkey in ($in)", array());
	if ($rows) foreach ($rows as $r) if (preg_match('/^[0-9a-f-]{36}$/i', (string)$r->uuid)) @unlink("$ROOT/versions/" . $r->uuid);
	$db->query("delete from versions where userpkey in ($in)");
	$db->query("delete from field_organize where user_pkey in ($in)");
	$db->query("delete from field_copy where user_pkey in ($in)");
	$db->query("delete from collaborators where project_owner_user_pkey in ($in)");
	$db->query("delete from users where pkey in ($in)");
	foreach ($sids as $sid) @unlink("$SESS/sess_$sid");
}
function forge($pkey, $email) {
	global $SESS, $sids, $TOKEN;
	$sid = substr(bin2hex(random_bytes(16)), 0, 26);
	file_put_contents("$SESS/sess_$sid", 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';username|s:' . strlen($email) . ':"' . $email . '";LAST_ACTIVITY|i:' . time() . ';'
		. 'fieldorganize_csrf|s:' . strlen($TOKEN) . ':"' . $TOKEN . '";');
	chmod("$SESS/sess_$sid", 0600); @chown("$SESS/sess_$sid", 'www-data'); @chgrp("$SESS/sess_$sid", 'www-data');
	$sids[] = $sid;
	return $sid;
}
/** [code, body, Location]; redirects are not followed. */
function web($path, $sid, $post = null) {
	global $BASE;
	$ch = curl_init($BASE . $path);
	$opts = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $sid ? array('Cookie: PHPSESSID=' . $sid) : array());
	if ($post !== null) { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = http_build_query($post); }
	curl_setopt_array($ch, $opts);
	$raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	$loc = preg_match('/^Location:\s*(.+)$/mi', substr((string)$raw, 0, $hs), $m) ? trim($m[1]) : '';
	return array($code, substr((string)$raw, $hs), $loc);
}
function noisy($body) { return preg_match('~<b>(Warning|Notice|Deprecated|Fatal error|Parse error)</b>~', $body) === 1; }
function pt($x, $y) { return array('type' => 'Point', 'coordinates' => array($x, $y)); }
function feature($geom, $props) { return json_decode(json_encode(array('type' => 'Feature', 'geometry' => $geom, 'properties' => $props))); }
function canon($v) {
	if (is_array($v)) {
		$isList = array_keys($v) === range(0, count($v) - 1);
		foreach ($v as $k => $x) $v[$k] = canon($x);
		if (!$isList) ksort($v, SORT_STRING);
	}
	return $v;
}
/** Which dataset holds which spots: [dataset id => sorted spot ids]. */
function members($pk, $projectId) {
	global $neodb;
	$out = array();
	foreach ($neodb->get_results("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where p.id = $projectId and p.userpkey = $pk optional match (d)-[:HAS_SPOT]->(s:Spot) return d.id as d, collect(s.id) as s") ?: array() as $r) {
		$ids = array_map('strval', (array)$r->get('s')); sort($ids);
		$out[(string)$r->get('d')] = $ids;
	}
	ksort($out);
	return $out;
}
/** Every spot node of the account as stored: [spot id => values]. */
function spotNodes($pk) {
	global $neodb;
	$out = array();
	foreach ($neodb->get_results("match (s:Spot) where s.userpkey = $pk return s") ?: array() as $r) { $v = $r->get('s')->values(); $out[(string)$v['id']] = canon($v); }
	ksort($out);
	return $out;
}
/** The whole state a change may touch or must leave alone. */
function state($pk, $projectId) {
	global $db, $neodb;
	$out = array('members' => members($pk, $projectId), 'spots' => spotNodes($pk));
	$out['project'] = canon($neodb->getNode("match (p:Project) where p.id = $projectId and p.userpkey = $pk return p"));
	$out['datasets'] = array();
	foreach ($neodb->get_results("match (d:Dataset) where d.userpkey = $pk return d, labels(d) as l") ?: array() as $r) {
		$v = $r->get('d')->values(); $l = (array)$r->get('l'); sort($l);
		$out['datasets'][(string)$v['id']] = array('values' => canon($v), 'labels' => $l);
	}
	ksort($out['datasets']);
	$out['links'] = (int)$neodb->get_var("match (d:Dataset)-[r:HAS_SPOT]->(s:Spot) where d.userpkey = $pk return count(r)");
	$out['images'] = (int)$neodb->get_var("match (s:Spot)-[:HAS_IMAGE]->(i:Image) where s.userpkey = $pk return count(i)");
	$out['pg'] = json_decode(json_encode($db->get_results("select d.strabo_dataset_id, d.dataset_name, count(s.spot_pkey) as n, string_agg(s.strabo_spot_id::text, ',' order by s.strabo_spot_id::text) as ids
		from dataset d left join spot s on s.dataset_pkey = d.dataset_pkey where d.user_pkey = $pk group by 1, 2 order by 1")), true);
	$out['samples'] = json_decode(json_encode($db->get_results("select s.id, s.name, l.reference_id, l.reference_metadata::text as meta from strabosamples.samples s
		left join strabosamples.sample_subsystem_links l on l.sample_id = s.id and l.sample_userpkey = s.userpkey where s.userpkey = $pk order by s.id, l.reference_id")), true);
	$out['search'] = (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey = $pk");
	return $out;
}
/** The parts of two states that differ (empty = the same). */
// The search index: spot id => the dataset ids its row names.
function searchSets($pk) {
	global $db;
	$o = array();
	foreach ($db->get_results("select item_id, array_to_string(array(select unnest(dataset_ids) order by 1), ',') as d from strabosearch.item_hit where item_type = 'spot' and item_userpkey = $pk order by item_id") ?: array() as $r) $o[(string)$r->item_id] = (string)$r->d;
	return $o;
}
// ... and what it should say: every dataset the spot is in.
function searchWanted($pk, $projectId) {
	$o = array();
	foreach (members($pk, $projectId) as $d => $ids) foreach ($ids as $id) $o[(string)$id][] = (string)$d;
	foreach ($o as $k => $v) { sort($v); $o[$k] = implode(',', $v); }
	ksort($o); return $o;
}
function differs($a, $b) {
	$out = array();
	foreach ($a as $k => $v) if (json_encode($v) !== json_encode($b[$k] ?? null)) $out[] = $k;
	return $out;
}
function sampleDatasets($pk) {
	global $db;
	$out = array();
	foreach ($db->get_results("select s.name, l.reference_metadata->>'dataset_id' as d from strabosamples.samples s join strabosamples.sample_subsystem_links l
		on l.sample_id = s.id and l.sample_userpkey = s.userpkey where s.userpkey = $pk order by s.name") ?: array() as $r) $out[(string)$r->name] = (string)$r->d;
	return $out;
}
function pgMembers($pk) {
	global $db;
	$out = array();
	foreach ($db->get_results("select d.strabo_dataset_id as d, s.strabo_spot_id as s from dataset d left join spot s on s.dataset_pkey = d.dataset_pkey where d.user_pkey = $pk") ?: array() as $r) {
		if (!isset($out[(string)$r->d])) $out[(string)$r->d] = array();
		if ($r->s !== null) $out[(string)$r->d][] = (string)$r->s;
	}
	foreach ($out as $k => $v) { sort($v); $out[$k] = $v; }
	ksort($out);
	return $out;
}
function waitJob($pkey, $pk, $seconds = 90) {
	global $db;
	for ($i = 0; $i < $seconds * 4; $i++) {
		$row = FieldOrganizeJob::get($db, $pkey, $pk);
		if ($row && in_array($row->status, array('done', 'failed'), true)) return $row;
		usleep(250000);
	}
	return FieldOrganizeJob::get($db, $pkey, $pk);
}

/** A FieldOrganize that fails after the first batch of a move. */
class BrokenOrganize extends FieldOrganize
{
	protected $batch = 2;
	protected function afterBatch($done) { throw new Exception("made-up failure after $done spots"); }
}
/** A FieldOrganize that moves two spots at a time (so several batches run). */
class SmallBatchOrganize extends FieldOrganize
{
	protected $batch = 2;
}

// ---------------------------------------------------------------------------
cleanup();
foreach ($FIX as $pk => $email) {
	$db->prepare_query("insert into users (pkey, firstname, lastname, password, hash, email, active) values ($1, 'FO', 'Test', crypt('fixture-pw', gen_salt('md5')), $2, $3, true)",
		array($pk, 'fotest99hash' . $pk, $email));
	$neodb->query("CREATE (:User {userpkey: $pk, email: '$email', firstname: 'FO', lastname: 'Test'})");
}
$sidO = forge($OWNER, $FIX[$OWNER]); $sidX = forge($OTHER, $FIX[$OTHER]);

section('the made-up project');

$s = strabo($OWNER);
$res = $s->insertProject(json_encode(array(
	'id' => $P, 'date' => '2026-06-01T10:00:00.000Z', 'modified_timestamp' => 1780000000000,
	'description' => array('project_name' => "O'Brien & Co <Field> 2026"),
	'tags' => array(array('id' => 94851000000501, 'name' => 'Fault zone', 'type' => 'concept', 'spots' => array($S1, $S3, $S8))),
)));
check('fixture project saved', isset($res->id) && (int)$res->id === $P, $res);
$sets = array(
	array($D1, 'Mapping', array(
		feature(pt(-105.25, 38.55), array('id' => $S1, 'name' => 'Outcrop', 'modified_timestamp' => 1780000001000, 'date' => '2026-06-01T10:01:00.000Z',
			'images' => array(array('id' => $IMG1, 'title' => 'Face', 'image_type' => 'photo', 'width' => 4000, 'height' => 3000)),
			'samples' => array(array('id' => $SMP1, 'sample_id_name' => 'OB-1', 'material_type' => 'intact_rock', 'label' => 'OB-1'), array('id' => $S4)))),
		feature(array('type' => 'Polygon', 'coordinates' => array(array(array(100, 100), array(900, 100), array(900, 700), array(100, 100)))),
			array('id' => $S2, 'name' => 'Vein', 'modified_timestamp' => 1780000002000, 'image_basemap' => $IMG1)),
		feature(pt(-105.2501, 38.5501), array('id' => $S4, 'name' => 'OB-2', 'isSample' => 1, 'modified_timestamp' => 1780000004000,
			'samples' => array(array('id' => $S4, 'sample_id_name' => 'OB-2', 'material_type' => 'intact_rock')))),
		feature(pt(-105.251, 38.551), array('id' => $S8, 'name' => "It's \"quoted\" \\ here", 'modified_timestamp' => 1780000008000, 'spot_radius' => 0)),
		feature(pt(-105.252, 38.552), array('id' => $S9, 'name' => 'Plain 9', 'modified_timestamp' => 1780000009000)),
	)),
	array($D2, 'Sections', array(
		feature(array('type' => 'LineString', 'coordinates' => array(array(-105.26, 38.56), array(-105.24, 38.57))),
			array('id' => $S3, 'name' => 'Section A', 'modified_timestamp' => 1780000003000,
				'images' => array(array('id' => $IMG3, 'title' => 'Outcrop', 'image_type' => 'photo', 'width' => 2000, 'height' => 1500)),
				'sed' => array('strat_section' => array('strat_section_id' => $SECTION, 'column_profile' => 'clastic')))),
		feature(array('type' => 'Polygon', 'coordinates' => array(array(array(0, 0), array(10, 0), array(10, 20), array(0, 0)))),
			array('id' => $S5, 'name' => 'Interval 1', 'modified_timestamp' => 1780000005000, 'strat_section_id' => $SECTION)),
		feature(pt(450, 320), array('id' => $S6, 'name' => 'Detail', 'modified_timestamp' => 1780000006000, 'image_basemap' => $IMG1)),
		feature(pt(-105.27, 38.54), array('id' => $S7, 'name' => 'Plain 7', 'modified_timestamp' => 1780000007000)),
	)),
	array($D3, "Day 3 'extras'", array(
		feature(pt(-105.28, 38.53), array('id' => $S10, 'name' => 'Plain 10', 'modified_timestamp' => 1780000010000)),
	)),
);
foreach ($sets as $set) {
	list($did, $dname, $spots) = $set;
	$s->insertDataset(json_encode(array('id' => $did, 'name' => $dname, 'date' => '2026-06-01T10:00:00.000Z', 'modified_timestamp' => 1780000000500)), null, $OWNER);
	$s->addDatasetToProject($P, $did, "HAS_DATASET");
	$s->setSampleSyncContext($P, $did);
	foreach ($s->fixIncomingBasemaps($spots) as $spot) {
		$s->insertSpot(json_encode($spot));
		$s->addSpotToDataset($did, $spot->properties->id);
	}
	$s->clearSampleSyncContext();
	$s->setDatasetCenter($did);
	$s->setProjectCenter($P);
	$s->buildPgDataset($did);
	field_search_sync_dataset($db, $neodb, $did, $OWNER);
}
// spot 7 sits in two datasets (two devices uploaded it into both), and dataset 3 has values the load path does not write
$s->addSpotToDataset($D3, $S7);
$s->setDatasetCenter($D3);
$s->buildPgDataset($D3);
$neodb->query("match (d:Dataset) where d.id = $D3 and d.userpkey = $OWNER set d.datasettype = 'shapefile', d.shapefile = 'extras.shp', d.flag = true, d.ratio = 1.5 return d");
// the other account has a project with one spot
$x = strabo($OTHER);
$x->insertProject(json_encode(array('id' => $XP, 'modified_timestamp' => 1780000000000, 'description' => array('project_name' => 'Somebody else'))));
$x->insertDataset(json_encode(array('id' => $XD, 'name' => 'Theirs', 'modified_timestamp' => 1780000000500)), null, $OTHER);
$x->addDatasetToProject($XP, $XD, "HAS_DATASET");
$x->insertSpot(json_encode(feature(pt(1, 1), array('id' => $XS, 'name' => 'Theirs', 'modified_timestamp' => 1780000000900))));
$x->addSpotToDataset($XD, $XS);
$x->setDatasetCenter($XD);
$x->setProjectCenter($XP);
$x->buildPgDataset($XD);

$fo = new FieldOrganize($db, $neodb);
$ORIGINAL = state($OWNER, $P);
$THEIRS = state($OTHER, $XP);
check('the project: 3 datasets, 10 spots, 11 places (spot 7 sits in two)', count($ORIGINAL['members']) === 3 && count($ORIGINAL['spots']) === 10 && $ORIGINAL['links'] === 11, $ORIGINAL['members']);
check('samples OB-1 and OB-2 are in StraboSamples under dataset 1', sampleDatasets($OWNER) == array('OB-1' => (string)$D1, 'OB-2' => (string)$D1), sampleDatasets($OWNER));

// ---------------------------------------------------------------------------
section('who may reorganize');

check('the owner may', $fo->refusal($OWNER, $P) === null, $fo->refusal($OWNER, $P));
check('another account may not', is_string($fo->refusal($OTHER, $P)) && strpos($fo->refusal($OTHER, $P), 'not found') !== false);
check('a bad id is refused', is_string($fo->refusal($OWNER, '12; match (n) detach delete n')) && is_string($fo->refusal($OWNER, '')));
$db->prepare_query("insert into collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, uuid, disabled) values ($1, $2, $3, 'edit', true, $4, false)",
	array((string)$P, $OWNER, $OTHER, 'fotest99-collab-uuid'));
check('a project with an active collaborator is refused', is_string($fo->refusal($OWNER, $P)) && strpos($fo->refusal($OWNER, $P), 'shared') !== false, $fo->refusal($OWNER, $P));
$threw = false;
try { $fo->move($OWNER, $P, array($S9), $D2); } catch (Exception $e) { $threw = true; }
check('... and a move in it changes nothing', $threw && !differs($ORIGINAL, state($OWNER, $P)));
$db->query("update collaborators set disabled = true where project_owner_user_pkey = $OWNER");
check('a collaborator who was removed does not stand in the way', $fo->refusal($OWNER, $P) === null);
$db->query("delete from collaborators where project_owner_user_pkey = $OWNER");

// ---------------------------------------------------------------------------
section('what the page lists, and spots that belong together');

$ds = $fo->datasets($OWNER, $P);
check('datasets by name with their counts', array_column($ds, 'name') === array("Day 3 'extras'", 'Mapping', 'Sections') && array_column($ds, 'spots') === array(2, 5, 4), $ds);
check('no datasets for another account', $fo->datasets($OTHER, $P) === array());
$sp = $fo->spots($OWNER, $P);
check('10 spots listed once each', count($sp) === 10, array_keys($sp));
check('a spot row: name, kind, photos, samples', $sp[(string)$S1]['name'] === 'Outcrop' && $sp[(string)$S1]['photos'] === 1 && $sp[(string)$S1]['samples'] === 2
	&& $sp[(string)$S1]['dataset'] === (string)$D1 && $sp[(string)$S3]['type'] !== '' && $sp[(string)$S1]['date'] === '2026-06-01', $sp[(string)$S1]);
$ties = $fo->ties($sp);
$tied = function ($a) use ($ties) { $k = array_map('strval', array_keys($ties[(string)$a] ?? array())); sort($k); return $k; };
$sorted = function ($a) { $a = array_map('strval', $a); sort($a); return $a; };
check('ties: the photo spot with the spots drawn on it and its sample spot', $tied($S1) == array((string)$S2, (string)$S4, (string)$S6), $tied($S1));
check('ties: the section with its interval', $tied($S3) == array((string)$S5) && $tied($S5) == array((string)$S3), $tied($S3));
check('ties: a plain spot has none', $tied($S9) == array());
check('moving the photo spot would leave behind the spot drawn on it and its sample spot (same dataset only)',
	$sorted($fo->companions($sp, array($S1))) == array((string)$S2, (string)$S4), $fo->companions($sp, array($S1)));
check('moving the spot drawn on the photo brings the photo spot, and with it the sample spot',
	$sorted($fo->companions($sp, array($S2), $D2)) == array((string)$S1, (string)$S4), $fo->companions($sp, array($S2), $D2));
check('moving an interval would leave its section behind', $fo->companions($sp, array($S5)) == array((string)$S3));
check('a spot that is apart from its photo already brings nothing', $fo->companions($sp, array($S6), $D3) == array());
check('choosing all of them leaves nothing behind', $fo->companions($sp, array($S1, $S2, $S4)) == array());
check('a spot already in the target brings nothing', $fo->companions($sp, array($S1), $D1) == array());
check('plain spots bring nothing', $fo->companions($sp, array($S8, $S9, $S10)) == array());

// ---------------------------------------------------------------------------
section('move spots into another dataset');

$nocentre = function ($datasets) { foreach ($datasets as $k => $d) unset($datasets[$k]['values']['centroid']); return $datasets; };
$told = array(); $recorded = 0;
$r = $fo->move($OWNER, $P, array($S8, $S9, $XS, 999, 'x; delete'), $D2, null, function ($st, $d, $t) use (&$told) { $told[] = $st; }, function ($rec) use (&$recorded) { $recorded++; });
$after = state($OWNER, $P);
check('2 moved, the rest passed over (another account\'s spot, an unknown id, text)', $r['moved'] === 2 && $r['skipped'] === 2 && $r['target_name'] === 'Sections' && $r['created'] === false, array_diff_key($r, array('record' => 1)));
check('the record says where each came from', array_keys($r['record']['moves']) == array((string)$D1) && $sorted($r['record']['moves'][(string)$D1]) == array((string)$S8, (string)$S9) && $r['record']['target'] === (string)$D2, $r['record']);
check('the record was written before the move, and progress was told', $recorded >= 1 && in_array('move', $told, true) && in_array('index', $told, true), $told);
check('dataset 1 lost them, dataset 2 has them', !in_array((string)$S8, $after['members'][(string)$D1]) && in_array((string)$S8, $after['members'][(string)$D2])
	&& in_array((string)$S9, $after['members'][(string)$D2]) && count($after['members'][(string)$D1]) === 3 && count($after['members'][(string)$D2]) === 6, $after['members']);
check('no spot lost, none doubled', count($after['spots']) === 10 && $after['links'] === 11);
check('every spot is stored exactly as before (last changed time included)', json_encode($after['spots']) === json_encode($ORIGINAL['spots']));
check('the project, photos, samples and search are untouched', !array_intersect(differs($ORIGINAL, $after), array('project', 'images', 'search', 'samples')), differs($ORIGINAL, $after));
check('the dataset records are unchanged but for their map centre', json_encode($nocentre($after['datasets'])) === json_encode($nocentre($ORIGINAL['datasets'])));
check('the PG mirror listed the datasets before, too', pgMembers($OWNER) != array() && count($ORIGINAL['pg']) === 3, $ORIGINAL['pg']);
check('the PG mirror agrees with the datasets', pgMembers($OWNER) == $after['members'], pgMembers($OWNER));
check('the search index names the new dataset for the moved spots', (searchSets($OWNER)[(string)$S8] ?? '') === (string)$D2 && (searchSets($OWNER)[(string)$S9] ?? '') === (string)$D2, searchSets($OWNER));
check('the other account is untouched', !differs($THEIRS, state($OTHER, $XP)));
$back = $fo->putBack($OWNER, $P, $r['record']);
check('put back: the search index names the old dataset again, and both datasets for the spot that is in two', searchSets($OWNER) == searchWanted($OWNER, $P)
	&& searchSets($OWNER)[(string)$S8] === (string)$D1 && strpos(searchSets($OWNER)[(string)$S7], ',') !== false, searchSets($OWNER));
check('put back: 2 spots returned', $back['back'] === 2 && $back['elsewhere'] === 0 && $back['remade'] === 0 && $back['gone'] === false, $back);
check('put back: the project is exactly as it was', !differs($ORIGINAL, state($OWNER, $P)), differs($ORIGINAL, state($OWNER, $P)));
$again = $fo->putBack($OWNER, $P, $r['record']);
check('putting back twice changes nothing', $again['back'] === 0 && !differs($ORIGINAL, state($OWNER, $P)), $again);

section('split: move spots into a new dataset');

$r = $fo->move($OWNER, $P, array($S1, $S2, $S4, $S7), null, "  Split   off  ");
$ND = $r['target'];
$after = state($OWNER, $P);
check('a new dataset was made with the name given (spaces tidied)', $r['created'] === true && $r['target_name'] === 'Split off' && preg_match('/^\d{14}$/', $ND) === 1
	&& isset($after['datasets'][$ND]) && $after['datasets'][$ND]['values']['name'] === 'Split off', array_diff_key($r, array('record' => 1)));
check('the new dataset is one of the project, stored like the others', $after['datasets'][$ND]['labels'] == $after['datasets'][(string)$D1]['labels']
	&& $after['datasets'][$ND]['values']['datasettype'] === 'app' && (int)$after['datasets'][$ND]['values']['userpkey'] === $OWNER, $after['datasets'][$ND]);
check('4 spots moved into it', $r['moved'] === 4 && $after['members'][$ND] == array((string)$S1, (string)$S2, (string)$S4, (string)$S7), $after['members']);
check('the spot that sat in two datasets is now in the new one only', $after['links'] === 10 && !in_array((string)$S7, $after['members'][(string)$D2]) && !in_array((string)$S7, $after['members'][(string)$D3]));
check('the record names both datasets it came from', in_array((string)$S7, $r['record']['moves'][(string)$D2]) && in_array((string)$S7, $r['record']['moves'][(string)$D3]), $r['record']['moves']);
check('every spot is stored exactly as before', json_encode($after['spots']) === json_encode($ORIGINAL['spots']));
check('the samples of the moved spots are listed under the new dataset in StraboSamples', sampleDatasets($OWNER) == array('OB-1' => $ND, 'OB-2' => $ND), sampleDatasets($OWNER));
check('the PG mirror agrees with the datasets', pgMembers($OWNER) == $after['members'], pgMembers($OWNER));
$threw = '';
try { $fo->move($OWNER, $P, array($S9), null, 'split OFF'); } catch (Exception $e) { $threw = $e->getMessage(); }
check('a second dataset of the same name is refused', strpos($threw, 'exists already') !== false, $threw);
$threw = '';
try { $fo->move($OWNER, $P, array($S9), $XD); } catch (Exception $e) { $threw = $e->getMessage(); }
check('a dataset of another account is no target', strpos($threw, 'not in this project') !== false && !differs($THEIRS, state($OTHER, $XP)), $threw);
$back = $fo->putBack($OWNER, $P, $r['record']);
check('put back: 4 spots returned, the made dataset removed', $back['back'] === 4 && $back['elsewhere'] === 0 && $back['gone'] === true, $back);
check('put back: the project is exactly as it was (spot 7 in both datasets again, samples under dataset 1)', !differs($ORIGINAL, state($OWNER, $P)), differs($ORIGINAL, state($OWNER, $P)));
check('nothing is left of the made dataset', (int)$neodb->get_var("match (d:Dataset) where d.id = $ND return count(d)") === 0
	&& (int)$db->get_var("select count(*) from dataset where strabo_dataset_id = '$ND'") === 0);

section('a put back keeps what was done since');

$r = $fo->move($OWNER, $P, array($S8, $S9), null, 'Later');
$ND = $r['target'];
$s->insertSpot(json_encode(feature(pt(-105.3, 38.5), array('id' => 94851000000199, 'name' => 'Added later', 'modified_timestamp' => 1780000099000))));
$s->addSpotToDataset($ND, 94851000000199);
$fo->move($OWNER, $P, array($S9), $D3);   // somebody moved spot 9 on
$back = $fo->putBack($OWNER, $P, $r['record']);
$m = members($OWNER, $P);
check('only the spot still there goes back; the one moved on stays where it was put', $back['back'] === 1 && $back['elsewhere'] === 1 && in_array((string)$S8, $m[(string)$D1]) && in_array((string)$S9, $m[(string)$D3]), $back);
check('the made dataset stays, since a spot was added to it', $back['gone'] === false && $m[$ND] == array('94851000000199'), $m);
$s->deleteSingleSpot(94851000000199);
$fo->move($OWNER, $P, array($S9), $D1);
$neodb->query("match (d:Dataset) where d.id = $ND and d.userpkey = $OWNER detach delete d");
$db->query("delete from dataset where strabo_dataset_id = '$ND' and user_pkey = $OWNER");
$db->query("delete from strabosearch.item_hit where item_id = '94851000000199'");
check('(the project is as it was for the next part)', !differs($ORIGINAL, state($OWNER, $P)), differs($ORIGINAL, state($OWNER, $P)));

// ---------------------------------------------------------------------------
section('merge datasets');

$small = new SmallBatchOrganize($db, $neodb);
$r = $small->merge($OWNER, $P, array($D1, $D3, $D2), $D2);
$after = state($OWNER, $P);
check('6 spots moved into Sections (5 of Mapping, 1 of the extras; spot 7 was there already)', $r['moved'] === 6, $r['moved']);
check('one dataset is left and holds all 10 spots once', array_keys($after['members']) == array((string)$D2) && count($after['members'][(string)$D2]) === 10 && $after['links'] === 10, $after['members']);
check('the emptied datasets are removed, by name in the result', $r['removed'] == array('Mapping', "Day 3 'extras'") && !isset($after['datasets'][(string)$D1]) && !isset($after['datasets'][(string)$D3]), $r['removed']);
check('every spot is stored exactly as before', json_encode($after['spots']) === json_encode($ORIGINAL['spots']));
check('the project, photos and search are untouched', !array_intersect(differs($ORIGINAL, $after), array('project', 'images', 'search')), differs($ORIGINAL, $after));
check('the kept dataset\'s record is unchanged', json_encode($after['datasets'][(string)$D2]['values']['name']) === json_encode('Sections')
	&& $after['datasets'][(string)$D2]['values']['modified_timestamp'] === $ORIGINAL['datasets'][(string)$D2]['values']['modified_timestamp']);
check('the search index names the one dataset for all 10 spots', searchSets($OWNER) == searchWanted($OWNER, $P) && count(array_unique(searchSets($OWNER))) === 1, searchSets($OWNER));
check('the PG mirror has the one dataset with 10 spots', pgMembers($OWNER) == $after['members'], pgMembers($OWNER));
check('the samples are listed under the kept dataset', sampleDatasets($OWNER) == array('OB-1' => (string)$D2, 'OB-2' => (string)$D2), sampleDatasets($OWNER));
check('the record keeps the removed datasets\' stored values', count($r['record']['removed']) === 2 && in_array((string)$S7, array_map('strval', $r['record']['kept'])), $r['record']);
$record = json_decode(json_encode($r['record']), true);   // as it comes back from the job's row
$back = $small->putBack($OWNER, $P, $record);
check('put back: the search index names every spot\'s datasets again', searchSets($OWNER) == searchWanted($OWNER, $P), searchSets($OWNER));
check('put back: 2 datasets made again, 7 spots returned (spot 7 to its second dataset)', $back['remade'] === 2 && $back['back'] === 7 && $back['elsewhere'] === 0, $back);
$restored = state($OWNER, $P);
check('put back: the project is exactly as it was', !differs($ORIGINAL, $restored), differs($ORIGINAL, $restored));
check('... the remade datasets with every stored value (kind, true/false, a decimal, a quote in the name)',
	json_encode($restored['datasets'][(string)$D3]) === json_encode($ORIGINAL['datasets'][(string)$D3]), $restored['datasets'][(string)$D3]);
$threw = '';
try { $fo->merge($OWNER, $P, array($D2), $D2); } catch (Exception $e) { $threw = $e->getMessage(); }
check('a merge of a dataset into itself is refused', $threw !== '' && !differs($ORIGINAL, state($OWNER, $P)), $threw);
$threw = '';
try { $fo->merge($OWNER, $P, array($XD), $D2); } catch (Exception $e) { $threw = $e->getMessage(); }
check('a dataset of another account cannot be merged', $threw !== '' && !differs($THEIRS, state($OTHER, $XP)), $threw);
// Old data: a dataset whose "spot" link points at something that is not a spot. Its spots move, it stays.
$STRAY = 94851000000901;
$neodb->query("match (d:Dataset) where d.id = $D3 and d.userpkey = $OWNER create (o:Orientation:Strabo {id: $STRAY, userpkey: $OWNER}) create (d)-[:HAS_SPOT]->(o)");
$r = $fo->merge($OWNER, $P, array($D3), $D2);
$after = state($OWNER, $P);
check('a dataset that still holds something that is not a spot is kept, and not called removed',
	$r['removed'] === array() && count($r['record']['removed']) === 0 && isset($after['datasets'][(string)$D3]) && $after['members'][(string)$D3] === array()
	&& (int)$neodb->get_var("match (d:Dataset)-[:HAS_SPOT]->(o:Orientation) where d.id = $D3 and d.userpkey = $OWNER and o.id = $STRAY return count(o)") === 1, $r['removed']);
$back = $fo->putBack($OWNER, $P, json_decode(json_encode($r['record']), true));
$neodb->query("match (o:Orientation) where o.id = $STRAY and o.userpkey = $OWNER detach delete o");
check('... and its put back leaves the project exactly as it was', $back['remade'] === 0 && !differs($ORIGINAL, state($OWNER, $P)), differs($ORIGINAL, state($OWNER, $P)));

// ---------------------------------------------------------------------------
section('the background job');

check('the table is there', FieldOrganizeJob::tableReady($db));
$st = FieldOrganizeJob::startMove($db, $neodb, $OTHER, $P, array($S8), $D2);
check('another account cannot start a change', !empty($st['error']) && empty($st['job']), $st);
$st = FieldOrganizeJob::startMove($db, $neodb, $OWNER, $P, array(), $D2);
check('no spots: asked to choose', !empty($st['error']) && strpos($st['error'], 'choose') !== false, $st);
$st = FieldOrganizeJob::startMove($db, $neodb, $OWNER, $P, array($S8), '', '');
check('a new dataset needs a name', !empty($st['error']) && strpos($st['error'], 'name') !== false, $st);
$st = FieldOrganizeJob::startMove($db, $neodb, $OWNER, $P, array($S8), '', 'MAPPING');
check('a new dataset cannot take a name in use', !empty($st['error']) && strpos($st['error'], 'already') !== false, $st);
$st = FieldOrganizeJob::startMerge($db, $neodb, $OWNER, $P, array($D2), $D2);
check('a merge needs another dataset', !empty($st['error']), $st);
check('nothing was queued or changed by the refusals', (int)$db->get_var("select count(*) from field_organize where user_pkey in ($OWNER, $OTHER)") === 0 && !differs($ORIGINAL, state($OWNER, $P)));

$versionsBefore = (int)$db->get_var("select count(*) from versions where userpkey = $OWNER");
$st = FieldOrganizeJob::startMove($db, $neodb, $OWNER, $P, array($S8, $S9), $D3);
check('a move starts', !empty($st['job']) && empty($st['error']), $st);
$J1 = (int)$st['job'];
$row = waitJob($J1, $OWNER);
$view = FieldOrganizeJob::view($db, $row);
check('the move finished', $row->status === 'done' && $view['state'] === 'done' && $view['result']['moved'] === 2, $view);
check('it says what it did', $view['text'] === "Moved 2 spots into Day 3 'extras'.", $view['text']);
check('a version of the project was saved first', (int)$db->get_var("select count(*) from versions where userpkey = $OWNER") === $versionsBefore + 1 && preg_match('/^[0-9a-f-]{36}$/', (string)$row->version_uuid) === 1
	&& is_file("$ROOT/versions/" . $row->version_uuid), $row->version_uuid);
$saved = json_decode(gzdecode(file_get_contents("$ROOT/versions/" . $row->version_uuid)), true);
$savedCounts = array();
foreach ($saved['versiondatasets'] as $vd) $savedCounts[(string)$vd['id']] = count($vd['versionspots']['features'] ?? array());
ksort($savedCounts);
check('the saved version holds the project as it was before the move', $savedCounts == array((string)$D1 => 5, (string)$D2 => 4, (string)$D3 => 2), $savedCounts);
$m = members($OWNER, $P);
check('the spots are in the dataset', in_array((string)$S8, $m[(string)$D3]) && in_array((string)$S9, $m[(string)$D3]) && count($m[(string)$D1]) === 3, $m);
check('it can be undone', $view['can_undo'] === true && $view['undone'] === false);

$st = FieldOrganizeJob::startMerge($db, $neodb, $OWNER, $P, array($D1, $D3), $D2);
$J2 = (int)$st['job'];
$row = waitJob($J2, $OWNER);
$view = FieldOrganizeJob::view($db, $row);
check('a merge finished', $row->status === 'done' && count(members($OWNER, $P)) === 1 && count(members($OWNER, $P)[(string)$D2]) === 10, $view);
check('it says what it did', $view['text'] === "Merged Mapping, Day 3 'extras' into Sections (6 spots moved).", $view['text']);
check('only the latest change can be undone', $view['can_undo'] === true && FieldOrganizeJob::view($db, FieldOrganizeJob::get($db, $J1, $OWNER))['can_undo'] === false);
$st = FieldOrganizeJob::startUndo($db, $neodb, $OWNER, $J1);
check('undoing the earlier change first is refused', !empty($st['error']) && strpos($st['error'], 'latest') !== false, $st);
$st = FieldOrganizeJob::startUndo($db, $neodb, $OTHER, $J2);
check('another account cannot undo it', !empty($st['error']) && empty($st['job']), $st);
$st = FieldOrganizeJob::startUndo($db, $neodb, $OWNER, $J2);
$row = waitJob((int)$st['job'], $OWNER);
$view = FieldOrganizeJob::view($db, $row);
check('the undo of the merge finished', $row->status === 'done' && $view['result']['remade'] === 2 && $view['result']['back'] === 7, $view);
check('it says what it did', $view['text'] === "Took a change back: 7 spots returned to their datasets, 2 datasets made again.", $view['text']);
$m = members($OWNER, $P);
check('the project is as it was after the move', count($m) === 3 && count($m[(string)$D1]) === 3 && count($m[(string)$D3]) === 4 && count($m[(string)$D2]) === 4, $m);
$v1 = FieldOrganizeJob::view($db, FieldOrganizeJob::get($db, $J1, $OWNER));
$v2 = FieldOrganizeJob::view($db, FieldOrganizeJob::get($db, $J2, $OWNER));
check('the merge is marked taken back; now the move can be undone', $v2['undone'] === true && $v2['can_undo'] === false && $v1['can_undo'] === true, array($v1, $v2));
$st = FieldOrganizeJob::startUndo($db, $neodb, $OWNER, $J2);
check('a change cannot be undone twice', !empty($st['error']), $st);
$st = FieldOrganizeJob::startUndo($db, $neodb, $OWNER, $J1);
$row = waitJob((int)$st['job'], $OWNER);
check('the undo of the move finished', $row->status === 'done');
check('after both undos the project is exactly as it was at the start', !differs($ORIGINAL, state($OWNER, $P)), differs($ORIGINAL, state($OWNER, $P)));
$hist = FieldOrganizeJob::history($db, $OWNER, $P);
check('the history lists the 4 changes, newest first', count($hist) === 4 && $hist[0]['kind'] === 'undo' && $hist[3]['kind'] === 'move' && $hist[3]['undone'] === true, $hist);
check('nothing is left to undo', FieldOrganizeJob::undoable($db, $OWNER, $P) === null);

section('a change that fails half way');

$pkey = (int)$db->get_var_prepared("with made as (insert into field_organize (user_pkey, kind, project_id, project_name, request, status, stage, heartbeat)
	values ($1, 'merge', $2, 'x', $3, 'queued', 'version', now()) returning pkey) select pkey from made",
	array($OWNER, (string)$P, json_encode(array('sources' => array((string)$D1, (string)$D3), 'target' => (string)$D2))));
$ok = FieldOrganizeJob::run($db, $neodb, $pkey, new BrokenOrganize($db, $neodb));
$row = FieldOrganizeJob::get($db, $pkey, $OWNER);
$rec = json_decode((string)$row->record, true);
check('the job failed after its first batch had moved', $ok === false && $row->status === 'failed' && count($rec['moves'][(string)$D1] ?? array()) === 2, $row->record);
check('the project is exactly as it was', !differs($ORIGINAL, state($OWNER, $P)), differs($ORIGINAL, state($OWNER, $P)));
check('the user is told so', strpos((string)$row->message, 'as it was before') !== false, $row->message);
check('a failed change is not offered for Undo', FieldOrganizeJob::undoable($db, $OWNER, $P) === null);

$pkey = (int)$db->get_var_prepared("with made as (insert into field_organize (user_pkey, kind, project_id, project_name, request, status, stage, heartbeat)
	values ($1, 'move', $2, 'x', $3, 'queued', 'version', now()) returning pkey) select pkey from made",
	array($OWNER, (string)$P, json_encode(array('spots' => array((string)$S1, (string)$S2, (string)$S4, (string)$S7), 'target' => null, 'new_name' => 'Never made'))));
$ok = FieldOrganizeJob::run($db, $neodb, $pkey, new BrokenOrganize($db, $neodb));
check('a split that fails half way leaves no new dataset and the project as it was', $ok === false && !differs($ORIGINAL, state($OWNER, $P)), differs($ORIGINAL, state($OWNER, $P)));

// A worker that dies outright (a PHP fatal error): the row is still "running" with part of the record written.
$pkey = (int)$db->get_var_prepared("with made as (insert into field_organize (user_pkey, kind, project_id, project_name, request, status, stage, heartbeat, started_at)
	values ($1, 'move', $2, 'x', '{}', 'running', 'move', now(), now()) returning pkey) select pkey from made", array($OWNER, (string)$P));
$dead = new FieldOrganize($db, $neodb);
$partial = null;
try {
	(new BrokenOrganize($db, $neodb))->move($OWNER, $P, array($S8, $S9, $S2), $D2, null, null, function ($rec) use (&$partial) { $partial = $rec; });
} catch (Exception $e) {}
$db->prepare_query("update field_organize set record = $2 where pkey = $1", array($pkey, json_encode($partial)));
check('(two spots were moved before the worker died)', count(members($OWNER, $P)[(string)$D2]) === 6, members($OWNER, $P));
FieldOrganizeJob::afterDeath($db, $neodb, $pkey);
$row = FieldOrganizeJob::get($db, $pkey, $OWNER);
check('after the worker\'s death the project is put back and the job marked failed', $row->status === 'failed' && !differs($ORIGINAL, state($OWNER, $P)), differs($ORIGINAL, state($OWNER, $P)));

if (!in_array('--no-web', $argv, true)) {
// ---------------------------------------------------------------------------
section('the page');

list($code, $body) = web("/field_organize?p=$P", null);
check('signed out: no page', $code !== 200 || strpos($body, 'fo-') === false, $code);
list($code, $body) = web("/field_organize?p=$P", $sidX);
check('another account: not found, nothing listed', $code === 200 && strpos($body, 'id="fo-none"') !== false && strpos($body, 'Mapping') === false && !noisy($body), $code);
list($code, $body) = web("/field_organize?p=$P", $sidO);
check('the owner is asked first: copy (recommended) or reorganize this project', $code === 200 && strpos($body, 'id="fo-choose"') !== false && strpos($body, "/field_copy?p=$P&amp;then=organize") !== false
	&& strpos($body, "/field_organize?p=$P&amp;go=1") !== false && !noisy($body), $code);
check('the project name is escaped', strpos($body, 'O&#039;Brien &amp; Co &lt;Field&gt; 2026') !== false && strpos($body, '<Field>') === false);
check('the warning names the app and says when the project was last uploaded', strpos($body, 'id="fo-warning"') !== false && strpos($body, 'Last upload') !== false);
// Copy first, then straight on: the copy page is told where the user came from, and a fresh copy is not asked about again.
list($code, $body) = web("/field_copy?p=$P&then=organize", $sidO);
check('the copy page, reached from here, keeps "then organize" and says so', $code === 200 && strpos($body, 'name="then" value="organize"') !== false && strpos($body, 'id="fc-then"') !== false && !noisy($body), $code);
list($code, $body) = web("/field_copy?p=$P", $sidO);
check('... and reached from My StraboField Data it does not', $code === 200 && strpos($body, 'name="then"') === false && strpos($body, 'id="fc-then"') === false, $code);
$up = (int)$neodb->get_var("match (p:Project) where p.id = $P and p.userpkey = $OWNER return p.uploaddate");
$db->prepare_query("insert into field_copy (user_pkey, kind, source_project_id, source_name, status, stage, total_count, heartbeat, started_at, finished_at, new_project_id, new_name)
	values ($1, 'project', '94851000000999', 'The <original>', 'done', 'done', 10, now(), to_timestamp($2), to_timestamp($2), $3, 'Copy of it')", array($OWNER, $up, (string)$P));
$CJ = (int)$db->get_var_prepared("select max(pkey) from field_copy where user_pkey = $1", array($OWNER));
list($code, $body) = web("/field_copy?job=$CJ&then=organize", $sidO);
check('a finished copy made from here offers Continue to Organize Datasets, beside My StraboField Data',
	$code === 200 && strpos($body, 'id="fc-continue"') !== false && strpos($body, 'id="fc-back"') !== false && strpos($body, "'/field_organize?p=' + d.new_project_id + '&go=1'") !== false && !noisy($body), $code);
list($code, $st) = web("/field_copy_status?job=$CJ", $sidO);
check('... and the status names the new project to continue in', (json_decode($st, true)['new_project_id'] ?? '') === (string)$P, substr($st, 0, 200));
list($code, $body) = web("/field_copy?job=$CJ", $sidO);
check('a finished copy made from My StraboField Data does not', $code === 200 && strpos($body, 'id="fc-continue"') === false && strpos($body, 'id="fc-back"') !== false, $code);
list($code, $body) = web("/field_organize?p=$P", $sidO);
check('a copy no device has uploaded to opens the tools at once, and says why', $code === 200 && strpos($body, 'id="fo-choose"') === false && strpos($body, 'id="fo-merge"') !== false
	&& strpos($body, 'id="fo-fresh-copy"') !== false && strpos($body, 'The &lt;original&gt;') !== false && !noisy($body), $code);
$db->prepare_query("update field_copy set finished_at = to_timestamp($2) where pkey = $1", array($CJ, $up - 3600));
list($code, $body) = web("/field_organize?p=$P", $sidO);
check('a copy that was uploaded to since is asked about like any project', $code === 200 && strpos($body, 'id="fo-choose"') !== false && strpos($body, 'id="fo-fresh-copy"') === false, $code);
$db->prepare_query("delete from field_copy where pkey = $1", array($CJ));
list($code, $body) = web("/field_organize?p=$P&go=1", $sidO);
check('the tools: merge and move, with the datasets', $code === 200 && strpos($body, 'id="fo-merge"') !== false && strpos($body, 'id="fo-move"') !== false
	&& strpos($body, 'Mapping') !== false && strpos($body, 'Day 3 &#039;extras&#039;') !== false && !noisy($body), $code);
list($code, $body) = web("/field_organize?p=$P&spots=1", $sidO);
$data = json_decode($body, true);
check('the spot list as JSON: 3 datasets, 10 spots', $code === 200 && is_array($data) && count($data['datasets']) === 3 && array_sum(array_map(function ($d) { return count($d['spots']); }, $data['datasets'])) === 10, substr($body, 0, 300));
list($code, $body) = web("/field_organize?p=$P&spots=1", $sidX);
$data = json_decode($body, true);
check('no spot list for another account', empty($data['datasets']), substr($body, 0, 200));

list($code, $body, $loc) = web("/field_organize", $sidO, array('p' => $P, 'action' => 'move', 'spots' => "$S8,$S9", 'target' => $D2, 'csrf' => 'wrong'));
check('a wrong form token changes nothing', $loc === '' && strpos($body, 'open too long') !== false && !differs($ORIGINAL, state($OWNER, $P)), $code);
list($code, $body, $loc) = web("/field_organize", $sidX, array('p' => $P, 'action' => 'move', 'spots' => "$S8,$S9", 'target' => $D2, 'csrf' => $TOKEN));
check('another account\'s post changes nothing', $loc === '' && !differs($ORIGINAL, state($OWNER, $P)), $code);

list($code, $body, $loc) = web("/field_organize", $sidO, array('p' => $P, 'action' => 'move', 'spots' => "$S1", 'target' => $D2, 'csrf' => $TOKEN));
check('moving the photo spot alone: the page asks about the 2 spots that belong with it', $loc === '' && strpos($body, 'id="fo-together"') !== false && strpos($body, 'Vein') !== false && strpos($body, 'OB-2') !== false
	&& !noisy($body) && !differs($ORIGINAL, state($OWNER, $P)), $code);
list($code, $body, $loc) = web("/field_organize", $sidO, array('p' => $P, 'action' => 'move', 'spots' => "$S1", 'target' => $D2, 'csrf' => $TOKEN, 'together' => 'yes'));
check('"move them together" starts the move', preg_match('~^/field_organize\?job=(\d+)$~', $loc, $mm) === 1, $loc);
$JW = (int)$mm[1];
$row = waitJob($JW, $OWNER);
$m = members($OWNER, $P);
check('the three spots moved together', $row->status === 'done' && in_array((string)$S1, $m[(string)$D2]) && in_array((string)$S2, $m[(string)$D2]) && in_array((string)$S4, $m[(string)$D2]) && count($m[(string)$D1]) === 2, $m);
list($code, $body) = web("/field_organize_status?job=$JW", $sidO);
$j = json_decode($body, true);
check('the status answers for the owner', $j && $j['found'] === true && $j['state'] === 'done' && $j['can_undo'] === true && $j['text'] === 'Moved 3 spots into Sections.', $body);
list($code, $body) = web("/field_organize_status?job=$JW", $sidX);
check('the status answers nothing for another account', json_decode($body, true) == array('found' => false), $body);
list($code, $body) = web("/field_organize?job=$JW", $sidO);
check('the job page offers Undo', $code === 200 && strpos($body, 'id="fo-undo"') !== false && !noisy($body), $code);
list($code, $body) = web("/field_organize?job=$JW", $sidX);
check('the job page shows nothing to another account', strpos($body, 'id="fo-none"') !== false && strpos($body, 'Sections') === false);
list($code, $body, $loc) = web("/field_organize", $sidX, array('action' => 'undo', 'job' => $JW, 'csrf' => $TOKEN));
check('another account cannot undo it through the page', $loc === '' && count(members($OWNER, $P)[(string)$D1]) === 2);
list($code, $body, $loc) = web("/field_organize", $sidO, array('action' => 'undo', 'job' => $JW, 'csrf' => $TOKEN));
check('Undo starts', preg_match('~^/field_organize\?job=(\d+)$~', $loc, $mm) === 1, $loc);
$row = waitJob((int)$mm[1], $OWNER);
check('after Undo the project is exactly as it was', $row->status === 'done' && !differs($ORIGINAL, state($OWNER, $P)), differs($ORIGINAL, state($OWNER, $P)));

list($code, $body, $loc) = web("/field_organize", $sidO, array('p' => $P, 'action' => 'move', 'spots' => "$S1", 'target' => '', 'new_name' => 'Photo only', 'csrf' => $TOKEN, 'together' => 'no'));
check('"move only the chosen spot" into a new dataset starts', preg_match('~^/field_organize\?job=(\d+)$~', $loc, $mm) === 1, $loc . substr($body, 0, 200));
$row = waitJob((int)$mm[1], $OWNER);
$res = json_decode((string)$row->result, true);
$m = members($OWNER, $P);
check('one spot moved, alone, into the new dataset', $row->status === 'done' && $res['moved'] === 1 && $res['created'] === true && $m[$res['target']] == array((string)$S1) && count($m[(string)$D1]) === 4, $m);
list($code, $body, $loc) = web("/field_organize", $sidO, array('action' => 'undo', 'job' => (int)$mm[1], 'csrf' => $TOKEN));
preg_match('~job=(\d+)~', $loc, $mm);
waitJob((int)$mm[1], $OWNER);
check('undone again', !differs($ORIGINAL, state($OWNER, $P)), differs($ORIGINAL, state($OWNER, $P)));

list($code, $body, $loc) = web("/field_organize", $sidO, array('p' => $P, 'action' => 'merge', 'target' => $D1, 'sources' => array($D1), 'csrf' => $TOKEN));
check('a merge with nothing to merge says so', $loc === '' && strpos($body, 'id="fo-error-top"') !== false && !noisy($body));
list($code, $body, $loc) = web("/field_organize", $sidO, array('p' => $P, 'action' => 'merge', 'target' => $D1, 'sources' => array($D1, $D2, $D3), 'csrf' => $TOKEN));
check('a merge through the page starts', preg_match('~^/field_organize\?job=(\d+)$~', $loc, $mm) === 1, $loc);
$JM = (int)$mm[1];
$row = waitJob($JM, $OWNER);
$m = members($OWNER, $P);
check('all 10 spots are in Mapping, the other datasets are gone', $row->status === 'done' && array_keys($m) == array((string)$D1) && count($m[(string)$D1]) === 10, $m);
list($code, $body) = web("/my_field_data", $sidO);
check('My Field Data shows the one dataset with 10 spots and the Organize entry', $code === 200 && strpos($body, 'value="organize"') !== false && strpos($body, 'Sections') === false, $code);
list($code, $body) = web("/field_organize?p=$P&go=1", $sidO);
check('the tools page lists the merge with Undo', strpos($body, 'Merged Sections, Day 3 &#039;extras&#039; into Mapping') !== false && strpos($body, 'id="fo-undo"') !== false && !noisy($body));
list($code, $body, $loc) = web("/field_organize", $sidO, array('action' => 'undo', 'job' => $JM, 'csrf' => $TOKEN));
preg_match('~job=(\d+)~', $loc, $mm);
$row = waitJob((int)$mm[1], $OWNER);
check('after Undo of the merge the project is exactly as it was', $row && $row->status === 'done' && !differs($ORIGINAL, state($OWNER, $P)), differs($ORIGINAL, state($OWNER, $P)));
check('the other account was never touched', !differs($THEIRS, state($OTHER, $XP)));
}

// ---------------------------------------------------------------------------
cleanup();
$left = (int)$neodb->get_var("match (n) where n.userpkey in [$OWNER, $OTHER] return count(n)") + (int)$db->get_var("select count(*) from field_organize where user_pkey in ($OWNER, $OTHER)");
check('nothing of the suite is left', $left === 0, $left);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
