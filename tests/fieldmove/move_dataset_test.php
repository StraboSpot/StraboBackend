<?php
/**
 * File: tests/fieldmove/move_dataset_test.php
 * Description: Move Dataset on My StraboField Data (includes/fieldmove/, /field_move): a dataset of a made-up
 *              project is moved into another project of the account, and every place that says which
 *              project a spot is in is read back: Neo4j, the tags, the PG mirror (dataset row, spot rows,
 *              keywords), the search index (spot rows, photo rows, sample rows) and the StraboSamples
 *              links. Spots, the dataset record and everything not moved must stay exactly as they were.
 *
 *              Fixture users 94871 and 94872 (emails fmtest99-...); everything the suite makes is removed again.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/fieldmove/move_dataset_test.php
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
require_once 'includes/fieldmove/FieldMoveDataset.php';

$OWNER = 94871; $OTHER = 94872;
$FIX = array($OWNER => 'fmtest99-owner@example.org', $OTHER => 'fmtest99-other@example.org');
$BASE = 'http://localhost'; $SESS = '/var/lib/php/sessions'; $TOKEN = bin2hex(random_bytes(16)); $ROOT = '/srv/app/www';
$P = 94871000000001; $D1 = 94871000000011; $D2 = 94871000000012;   // project A: the dataset to move, and one that stays
$S1 = 94871000000101; $S2 = 94871000000102; $S3 = 94871000000103; $S4 = 94871000000104; $S5 = 94871000000105;
$Q = 94871000000002; $DQ = 94871000000021; $SQ = 94871000000121;   // project B: where it goes
$R = 94871000000003;                                                // project C: shared with a collaborator
$IMG = 94871000000201; $SMP = 94871000000301; $T1 = 94871000000501; $T2 = 94871000000502; $T3 = 94871000000503;
$XP = 94872000000001; $XD = 94872000000011; $XS = 94872000000101;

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
	global $db, $neodb, $FIX, $SESS, $sids;
	$in = implode(',', array_keys($FIX));
	$neodb->query("MATCH (n) WHERE n.userpkey IN [$in] DETACH DELETE n");
	$arr = "{" . $in . "}";
	$db->prepare_query("DELETE FROM strabosearch.item_hit WHERE item_userpkey = ANY($1) OR project_userpkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM strabosearch.image_hit WHERE image_userpkey = ANY($1) OR project_userpkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM spot WHERE user_pkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM dataset WHERE user_pkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM project WHERE user_pkey = ANY($1)", array($arr));
	foreach (array('sample_subsystem_links', 'sample_collaborators', 'sample_changelog') as $t) $db->query("delete from strabosamples.$t where sample_userpkey in ($in)");
	$db->query("delete from strabosamples.samples where userpkey in ($in)");
	foreach ($db->get_results("select uuid from versions where userpkey in ($in)") ?: array() as $r) if (preg_match('/^[0-9a-f-]{36}$/i', (string)$r->uuid)) @unlink("/srv/app/www/versions/" . $r->uuid);
	$db->query("delete from versions where userpkey in ($in)");
	$db->query("delete from field_rename where user_pkey in ($in)");
	$db->query("delete from collaborators where project_owner_user_pkey in ($in)");
	$db->query("delete from users where pkey in ($in)");
	foreach ($sids as $sid) @unlink("$SESS/sess_$sid");
}
function forge($pkey, $email) {
	global $SESS, $sids, $TOKEN;
	$sid = substr(bin2hex(random_bytes(16)), 0, 26);
	file_put_contents("$SESS/sess_$sid", 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';username|s:' . strlen($email) . ':"' . $email . '";LAST_ACTIVITY|i:' . time() . ';'
		. 'fieldmove_csrf|s:' . strlen($TOKEN) . ':"' . $TOKEN . '";');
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
function canon($v) { if (is_array($v)) { $l = array_keys($v) === range(0, count($v) - 1); foreach ($v as $k => $x) $v[$k] = canon($x); if (!$l) ksort($v, SORT_STRING); } return $v; }
/** Everything the account holds, by the place it is kept. */
function state($pk) {
	global $db, $neodb;
	$o = array('spots' => array(), 'datasets' => array(), 'projects' => array(), 'tags' => array(), 'in' => array(), 'members' => array());
	foreach ($neodb->get_results("match (s:Spot) where s.userpkey = $pk return s") ?: array() as $r) { $v = $r->get('s')->values(); $o['spots'][(string)$v['id']] = canon($v); }
	foreach ($neodb->get_results("match (d:Dataset) where d.userpkey = $pk return d") ?: array() as $r) { $v = $r->get('d')->values(); $o['datasets'][(string)$v['id']] = canon($v); }
	foreach ($neodb->get_results("match (p:Project) where p.userpkey = $pk return p") ?: array() as $r) {
		$v = $r->get('p')->values(); $o['tags'][(string)$v['id']] = json_decode((string)($v['json_tags'] ?? '[]'), true);
		unset($v['json_tags'], $v['centroid']); $o['projects'][(string)$v['id']] = canon($v);
	}
	foreach ($neodb->get_results("match (p:Project)-[:HAS_DATASET]->(d:Dataset) where p.userpkey = $pk return p.id as p, d.id as d order by d.id") ?: array() as $r) $o['in'][(string)$r->get('d')][] = (string)$r->get('p');
	foreach ($neodb->get_results("match (d:Dataset)-[:HAS_SPOT]->(s:Spot) where d.userpkey = $pk return d.id as d, s.id as s order by s.id") ?: array() as $r) $o['members'][(string)$r->get('d')][] = (string)$r->get('s');
	$o['images'] = (int)$neodb->get_var("match (s:Spot)-[:HAS_IMAGE]->(i:Image) where s.userpkey = $pk return count(i)");
	ksort($o['spots']); ksort($o['datasets']); ksort($o['projects']); ksort($o['tags']); ksort($o['in']); ksort($o['members']);
	return $o;
}
function differs($a, $b) { $out = array(); foreach ($a as $k => $v) if (json_encode($v) !== json_encode($b[$k] ?? null)) $out[] = $k; return $out; }
/** The PG mirror: [dataset id => [project id, sorted spot ids]], and which project each spot row says. */
function mirror($pk) {
	global $db;
	$o = array();
	foreach ($db->get_results("select d.strabo_dataset_id as d, p.strabo_project_id as p, string_agg(s.strabo_spot_id::text || '@' || sp.strabo_project_id, ',' order by s.strabo_spot_id::text) as s
		from dataset d join project p on p.project_pkey = d.project_pkey left join spot s on s.dataset_pkey = d.dataset_pkey left join project sp on sp.project_pkey = s.project_pkey
		where d.user_pkey = $pk group by 1, 2 order by 1") ?: array() as $r) $o[(string)$r->d] = array((string)$r->p, (string)$r->s);
	return $o;
}
/** The search index: ["spot id@project id" => "project name | dataset ids"], photo rows and sample rows by project. */
function index($pk) {
	global $db;
	$o = array('spots' => array(), 'photos' => array(), 'samples' => array());
	foreach ($db->get_results("select item_id, project_id, project_name, project_ispublic, array_to_string(array(select unnest(dataset_ids) order by 1), ',') as d from strabosearch.item_hit
		where item_type = 'spot' and item_userpkey = $pk order by 1, 2") ?: array() as $r) $o['spots'][$r->item_id . '@' . $r->project_id] = $r->project_name . ' | ' . $r->d;
	foreach ($db->get_results("select image_id, project_id, parent_spot_id from strabosearch.image_hit where image_userpkey = $pk order by 1") ?: array() as $r) $o['photos'][(string)$r->image_id] = $r->project_id . ' spot ' . $r->parent_spot_id;
	foreach ($db->get_results("select sample_name, project_id, project_name from strabosearch.item_hit where item_type = 'sample' and project_userpkey = $pk and project_subsystem = 'field' order by 1, 2") ?: array() as $r) $o['samples'][] = $r->sample_name . '@' . $r->project_id . ' ' . $r->project_name;
	return $o;
}
function sampleLinks($pk) {
	global $db;
	$o = array();
	foreach ($db->get_results("select s.name, l.reference_metadata->>'project_id' as p, l.reference_metadata->>'dataset_id' as d from strabosamples.samples s
		join strabosamples.sample_subsystem_links l on l.sample_id = s.id and l.sample_userpkey = s.userpkey where s.userpkey = $pk order by 1") ?: array() as $r) $o[(string)$r->name] = $r->p . '/' . $r->d;
	return $o;
}
function finds($pk, $word, $datasetId) {
	global $db;
	$w = pg_escape_string($word);
	return array(
		(int)$db->get_var("select count(*) from spot where user_pkey = $pk and keywords @@ plainto_tsquery('$w') and dataset_pkey in (select dataset_pkey from dataset where strabo_dataset_id = '$datasetId' and user_pkey = $pk)"),
		(int)$db->get_var("select count(*) from strabosearch.item_hit where item_type = 'spot' and item_userpkey = $pk and (searchtext_tsv @@ plainto_tsquery('simple', '$w') or searchtext_tsv @@ plainto_tsquery('english', '$w')) and '$datasetId' = any(dataset_ids)"),
	);
}
function waitJob($pkey, $seconds = 60) {
	global $db;
	for ($i = 0; $i < $seconds * 4; $i++) {
		$row = $db->get_row_prepared("select * from field_rename where pkey = $1", array((int)$pkey));
		if ($row && in_array($row->status, array('done', 'failed'), true)) return $row;
		usleep(250000);
	}
	return $row ?? null;
}

// ---------------------------------------------------------------------------
cleanup();
foreach ($FIX as $pk => $email) {
	$db->prepare_query("insert into users (pkey, firstname, lastname, password, hash, email, active) values ($1, 'FM', 'Test', crypt('fixture-pw', gen_salt('md5')), $2, $3, true)", array($pk, 'fmtest99hash' . $pk, $email));
	$neodb->query("CREATE (:User {userpkey: $pk, email: '$email', firstname: 'FM', lastname: 'Test'})");
}
$sidO = forge($OWNER, $FIX[$OWNER]); $sidX = forge($OTHER, $FIX[$OTHER]);

section('the made-up projects');
$s = strabo($OWNER);
$s->insertProject(json_encode(array('id' => $P, 'date' => '2026-06-01T10:00:00.000Z', 'modified_timestamp' => 1780000000000, 'description' => array('project_name' => 'Aldermoor origin'),
	'tags' => array(
		array('id' => $T1, 'name' => 'Fault zone', 'type' => 'concept', 'spots' => array($S1, $S4)),      // holds a moved spot and one that stays; project B has this tag too
		array('id' => $T2, 'name' => 'Granite unit', 'type' => 'geologic_unit', 'spots' => array($S2)),   // holds a moved spot; new to project B
		array('id' => $T3, 'name' => 'Stays behind', 'type' => 'concept', 'spots' => array($S5)),         // holds no moved spot
	))));
$s->insertProject(json_encode(array('id' => $Q, 'date' => '2026-06-02T10:00:00.000Z', 'modified_timestamp' => 1780000000001, 'description' => array('project_name' => "Brackenfield 'target'"),
	'tags' => array(array('id' => $T1, 'name' => 'Fault zone', 'type' => 'concept', 'spots' => array($SQ))))));
$s->insertProject(json_encode(array('id' => $R, 'date' => '2026-06-03T10:00:00.000Z', 'modified_timestamp' => 1780000000002, 'description' => array('project_name' => 'Shared one'))));
$sets = array(
	array($P, $D1, 'Moving set', array(
		feature(pt(-105.25, 38.55), array('id' => $S1, 'name' => 'Outcrop', 'modified_timestamp' => 1780000001000, 'notes' => 'granite here',
			'images' => array(array('id' => $IMG, 'title' => 'Face', 'image_type' => 'photo', 'width' => 4000, 'height' => 3000)),
			'samples' => array(array('id' => $SMP, 'sample_id_name' => 'MV-1', 'material_type' => 'intact_rock', 'label' => 'MV-1')))),
		feature(pt(-105.251, 38.551), array('id' => $S2, 'name' => 'Plain 2', 'modified_timestamp' => 1780000002000)),
		feature(pt(-105.252, 38.552), array('id' => $S3, 'name' => 'Plain 3', 'modified_timestamp' => 1780000003000)),
	)),
	array($P, $D2, 'Staying set', array(
		feature(pt(-105.26, 38.56), array('id' => $S4, 'name' => 'Plain 4', 'modified_timestamp' => 1780000004000)),
		feature(pt(-105.27, 38.57), array('id' => $S5, 'name' => 'Plain 5', 'modified_timestamp' => 1780000005000)),
	)),
	array($Q, $DQ, 'Already there', array(
		feature(pt(-100.5, 40.5), array('id' => $SQ, 'name' => 'Target spot', 'modified_timestamp' => 1780000006000)),
	)),
);
foreach ($sets as $set) {
	list($pid, $did, $dname, $spots) = $set;
	$s->insertDataset(json_encode(array('id' => $did, 'name' => $dname, 'date' => '2026-06-01T10:00:00.000Z', 'modified_timestamp' => 1780000000500)), null, $OWNER);
	$s->addDatasetToProject($pid, $did, "HAS_DATASET");
	$s->setSampleSyncContext($pid, $did);
	foreach ($spots as $spot) { $s->insertSpot(json_encode($spot)); $s->addSpotToDataset($did, $spot->properties->id); }
	$s->clearSampleSyncContext();
	$s->setDatasetCenter($did); $s->setProjectCenter($pid); $s->buildPgDataset($did);
	field_search_sync_dataset($db, $neodb, $did, $OWNER);
}
$s->addSpotToDataset($D2, $S3);   // spot 3 sits in the moving dataset AND in the one that stays
$s->buildPgDataset($D2); StraboSearchSync::touchSpot($db, $neodb, $S3, $OWNER);
$db->prepare_query("insert into collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, uuid, disabled) values ($1, $2, $3, 'edit', true, $4, false)",
	array((string)$R, $OWNER, $OTHER, 'fmtest99-collab-uuid'));
$x = strabo($OTHER);
$x->insertProject(json_encode(array('id' => $XP, 'modified_timestamp' => 1780000000000, 'description' => array('project_name' => 'Somebody else'))));
$x->insertDataset(json_encode(array('id' => $XD, 'name' => 'Theirs', 'modified_timestamp' => 1780000000500)), null, $OTHER);
$x->addDatasetToProject($XP, $XD, "HAS_DATASET");
$x->insertSpot(json_encode(feature(pt(-100, 40), array('id' => $XS, 'name' => 'Their spot', 'modified_timestamp' => 1780000001000))));
$x->addSpotToDataset($XD, $XS); $x->setDatasetCenter($XD); $x->setProjectCenter($XP); $x->buildPgDataset($XD);
field_search_sync_dataset($db, $neodb, $XD, $OTHER);

$db->prepare_query("insert into strabosearch.image_hit (image_id, image_subsystem, image_userpkey, image_type, parent_spot_id, project_id, project_userpkey, project_subsystem, project_ispublic)
	values ($1, 'field', $2, 'photo', $3, $4, $2, 'field', false)", array((string)$IMG, $OWNER, (string)$S1, (string)$P));
$tagset = function ($tags) { $o = array(); foreach ((array)$tags as $t) { $sp = array_map('strval', (array)$t['spots']); sort($sp); $o[(string)$t['id']] = $t['name'] . '/' . $t['type'] . ': ' . implode(',', $sp); } ksort($o); return $o; };
$ORIGINAL = state($OWNER); $THEIRS = state($OTHER); $THEIRINDEX = index($OTHER); $THEIRMIRROR = mirror($OTHER);
$i0 = index($OWNER); $m0 = mirror($OWNER);
check('the fixture: 6 spots, 3 datasets, project A holds two of them', count($ORIGINAL['spots']) === 6 && $ORIGINAL['in'] == array((string)$D1 => array((string)$P), (string)$D2 => array((string)$P), (string)$DQ => array((string)$Q)), $ORIGINAL['in']);
check('before: the mirror and the index list the moving dataset\'s spots under project A', $m0[(string)$D1][0] === (string)$P && isset($i0['spots']["$S1@$P"], $i0['spots']["$S2@$P"], $i0['spots']["$S3@$P"]) && !isset($i0['spots']["$S1@$Q"]), array($m0, $i0['spots']));
check('before: the photo and the sample are listed under project A', ($i0['photos'][(string)$IMG] ?? '') === "$P spot $S1" && sampleLinks($OWNER) == array('MV-1' => "$P/$D1"), array($i0['photos'], sampleLinks($OWNER), $i0['samples']));
$versions0 = (int)$db->get_var("select count(*) from versions where userpkey = $OWNER");

// ---------------------------------------------------------------------------
section('what may be moved, and where to');
$fm = new FieldMoveDataset($db, $neodb);
$it = $fm->item($OWNER, $D1);
check('the dataset with its project and 3 spots; project B is offered, the shared project and its own are not', $it && $it['name'] === 'Moving set' && $it['project_id'] === (string)$P && $it['spots'] === 3 && $it['refusal'] === null
	&& $it['targets'] == array(array('id' => (string)$Q, 'name' => "Brackenfield 'target'")) && $it['shared_targets'] === 1, $it);
check('not another account\'s dataset, not text', $fm->item($OWNER, $XD) === null && $fm->item($OWNER, '1 or 1=1') === null && $fm->item($OTHER, $D1) === null);
$tries = array(
	'another account\'s dataset' => $fm->move($OWNER, $XD, $Q, false),
	'into another account\'s project' => $fm->move($OWNER, $D1, $XP, false),
	'by another account' => $fm->move($OTHER, $D1, $XP, false),
	'into the project it is in' => $fm->move($OWNER, $D1, $P, false),
	'into a shared project' => $fm->move($OWNER, $D1, $R, false),
	'into nothing' => $fm->move($OWNER, $D1, '', false),
	'into text' => $fm->move($OWNER, $D1, "$Q or 1=1", false),
);
$bad = array(); foreach ($tries as $k => $r) if (empty($r['error'])) $bad[] = $k;
check('refused: another account\'s dataset or project, the same project, a shared project, no project, text', !$bad, $bad);
check('... and none of it changed anything, saved a version or queued a job', !differs($ORIGINAL, state($OWNER)) && !differs($THEIRS, state($OTHER)) && index($OWNER) == $i0 && mirror($OWNER) == $m0
	&& (int)$db->get_var("select count(*) from versions where userpkey = $OWNER") === $versions0 && (int)$db->get_var("select count(*) from field_rename where user_pkey in ($OWNER, $OTHER)") === 0, differs($ORIGINAL, state($OWNER)));
$neodb->query("match (p:Project) where p.id = $Q and p.userpkey = $OWNER match (d:Dataset) where d.id = $D2 and d.userpkey = $OWNER create (p)-[:HAS_DATASET]->(d)");
$r = $fm->move($OWNER, $D2, $Q, false);
check('a dataset that is in two projects is refused', !empty($r['error']) && strpos($r['error'], 'more than one project') !== false, $r);
$neodb->query("match (p:Project)-[r:HAS_DATASET]->(d:Dataset) where p.id = $Q and p.userpkey = $OWNER and d.id = $D2 delete r");
check('(fixture as before)', !differs($ORIGINAL, state($OWNER)), differs($ORIGINAL, state($OWNER)));

// ---------------------------------------------------------------------------
section('the move, before the background job has run');
$r = $fm->move($OWNER, $D1, $Q, 'hold');
$after = state($OWNER);
check('moved: 3 spots, 2 tags went along', empty($r['error']) && $r['from'] === (string)$P && $r['to'] === (string)$Q && $r['spots'] === 3 && $r['tags'] === 2 && $r['job'] > 0, $r);
check('Neo4j: the dataset hangs under project B only; the other datasets are where they were', $after['in'] == array((string)$D1 => array((string)$Q), (string)$D2 => array((string)$P), (string)$DQ => array((string)$Q)), $after['in']);
check('every spot, every dataset record and both project records are stored exactly as before; the spots are in the same datasets', !array_intersect(differs($ORIGINAL, $after), array('spots', 'datasets', 'projects', 'members', 'images')), differs($ORIGINAL, $after));
$tq = array(); foreach ($after['tags'][(string)$Q] as $t) $tq[(string)$t['id']] = $t;
check('tags: project B\'s own tag gained the moved spot (not the spot that stays in A); the tag new to B came over with its moved spot', $tagset($after['tags'][(string)$Q]) == array(
	(string)$T1 => "Fault zone/concept: $S1,$SQ", (string)$T2 => "Granite unit/geologic_unit: $S2"), $tagset($after['tags'][(string)$Q]));
check('tags: project A\'s tags let go of the spots that left, keep the others, and are all still there', $tagset($after['tags'][(string)$P]) == array(
	(string)$T1 => "Fault zone/concept: $S4", (string)$T2 => "Granite unit/geologic_unit: ", (string)$T3 => "Stays behind/concept: $S5"), $tagset($after['tags'][(string)$P]));
check('a version of both projects was saved first', (int)$db->get_var("select count(*) from versions where userpkey = $OWNER and projectid = '$P'") === 1 && (int)$db->get_var("select count(*) from versions where userpkey = $OWNER and projectid = '$Q'") === 1
	&& (int)$db->get_var("select datasetcount from versions where userpkey = $OWNER and projectid = '$P'") === 2);
$m = mirror($OWNER); $i = index($OWNER);
check('at once, PG mirror: the dataset row and its 3 spot rows say project B', $m[(string)$D1] == array((string)$Q, "$S1@$Q,$S2@$Q,$S3@$Q") && $m[(string)$D2] == $m0[(string)$D2] && $m[(string)$DQ] == $m0[(string)$DQ], $m);
check('at once, search index: spots 1 and 2 are under project B with its name, none under A', isset($i['spots']["$S1@$Q"], $i['spots']["$S2@$Q"]) && !isset($i['spots']["$S1@$P"]) && !isset($i['spots']["$S2@$P"])
	&& strpos($i['spots']["$S1@$Q"], "Brackenfield 'target' | ") === 0, $i['spots']);
check('at once, search index: the photo is under project B', ($i['photos'][(string)$IMG] ?? '') === "$Q spot $S1", $i['photos']);
check('at once: spots that did not move are listed as before', $i['spots']["$S4@$P"] === $i0['spots']["$S4@$P"] && $i['spots']["$S5@$P"] === $i0['spots']["$S5@$P"] && $i['spots']["$SQ@$Q"] === $i0['spots']["$SQ@$Q"], $i['spots']);
$row = $db->get_row_prepared("select * from field_rename where pkey = $1", array($r['job']));
check('the move is noted (dataset, from, to, both names) and its job waits', $row && $row->kind === 'move' && $row->status === 'queued' && $row->item_id === (string)$D1 && $row->from_project_id === (string)$P && $row->project_id === (string)$Q
	&& $row->old_name === 'Aldermoor origin' && $row->new_name === "Brackenfield 'target'", $row);

// ---------------------------------------------------------------------------
section('after the background job');
check('the job runs', $fm->refresh($r['job']) === true && $db->get_var_prepared("select status from field_rename where pkey = $1", array($r['job'])) === 'done');
$after2 = state($OWNER); $m = mirror($OWNER); $i = index($OWNER);
check('Neo4j is as right after the move: spots, datasets, tags, where everything hangs', !array_intersect(differs($after, $after2), array('spots', 'datasets', 'tags', 'in', 'members', 'images')), differs($after, $after2));
check('the project records changed in nothing (their map centres aside)', !array_intersect(differs($ORIGINAL, $after2), array('projects')), differs($ORIGINAL, $after2));
check('PG mirror: the dataset and its 3 spots under project B; spot 3 also still in the dataset that stayed, under A', $m[(string)$D1] == array((string)$Q, "$S1@$Q,$S2@$Q,$S3@$Q") && $m[(string)$D2] == array((string)$P, "$S3@$P,$S4@$P,$S5@$P"), $m);
check('PG mirror: the spots are found by project B\'s name and no longer by A\'s', finds($OWNER, 'Brackenfield', $D1)[0] === 3 && finds($OWNER, 'Aldermoor', $D1)[0] === 0 && finds($OWNER, 'Aldermoor', $D2)[0] === 3, array(finds($OWNER, 'Brackenfield', $D1), finds($OWNER, 'Aldermoor', $D1)));
check('search index: spots 1 and 2 once, under project B, with the dataset', array_keys(array_filter($i['spots'], function ($k) use ($S1, $S2) { return strpos($k, "$S1@") === 0 || strpos($k, "$S2@") === 0; }, ARRAY_FILTER_USE_KEY)) == array("$S1@$Q", "$S2@$Q")
	&& $i['spots']["$S1@$Q"] === "Brackenfield 'target' | $D1", $i['spots']);
check('search index: the spot that is in both projects has a row in each, with that project\'s dataset', ($i['spots']["$S3@$Q"] ?? '') === "Brackenfield 'target' | $D1" && ($i['spots']["$S3@$P"] ?? '') === "Aldermoor origin | $D2", $i['spots']);
check('search index: the spots are found by project B\'s name, not by A\'s; a spot\'s own words and the name of the tag that came along still find them', finds($OWNER, 'Brackenfield', $D1)[1] === 3 && finds($OWNER, 'Aldermoor', $D1)[1] === 0 && finds($OWNER, 'granite', $D1)[1] === 2, array(finds($OWNER, 'Brackenfield', $D1), finds($OWNER, 'Aldermoor', $D1), finds($OWNER, 'granite', $D1), $db->get_var("select searchtext_tsv::text from strabosearch.item_hit where item_type='spot' and item_userpkey=$OWNER and item_id='$S1'")));
check('search index: the tag that came along is on its spot\'s row', (int)$db->get_var("select count(*) from strabosearch.item_hit where item_type = 'spot' and item_userpkey = $OWNER and item_id = '$S2' and project_id = '$Q' and 'Granite unit' = any(tag_names)") === 1);
check('search index: the photo is under project B', ($i['photos'][(string)$IMG] ?? '') === "$Q spot $S1", $i['photos']);
check('StraboSamples: the sample\'s link names project B (and the same dataset)', sampleLinks($OWNER) == array('MV-1' => "$Q/$D1"), sampleLinks($OWNER));
$bad = array(); foreach ($i['samples'] as $row) if (strpos($row, "MV-1@$P") === 0) $bad[] = $row;
check('search index: no sample row is left under project A', !$bad, $i['samples']);
check('search index: nothing at all of the account names a project its spot is not in', (int)$db->get_var("select count(*) from strabosearch.item_hit where item_type = 'spot' and item_userpkey = $OWNER") === 7, $i['spots']);
check('the other account is untouched', !differs($THEIRS, state($OTHER)) && index($OTHER) == $THEIRINDEX && mirror($OTHER) == $THEIRMIRROR);
check('the job is safe to run twice', $db->prepare_query("update field_rename set status = 'failed' where pkey = $1", array($r['job'])) !== null && $fm->refresh($r['job']) === true && index($OWNER) == $i && mirror($OWNER) == $m && !differs($after2, state($OWNER)));

// ---------------------------------------------------------------------------
section('moving it back');
$r = $fm->move($OWNER, $D1, $P, false);
$back = state($OWNER);
check('the dataset is back under project A', empty($r['error']) && $back['in'] == $ORIGINAL['in'], $back['in']);
check('spots, datasets, memberships and both project records are exactly as at the start', !array_intersect(differs($ORIGINAL, $back), array('spots', 'datasets', 'projects', 'members', 'images', 'in')), differs($ORIGINAL, $back));
check('the mirror is exactly as at the start', mirror($OWNER) == $m0, mirror($OWNER));
check('the index\'s spot rows and photo row are exactly as at the start', index($OWNER)['spots'] == $i0['spots'] && index($OWNER)['photos'] == $i0['photos'], index($OWNER));
check('the sample\'s link names project A again', sampleLinks($OWNER) == array('MV-1' => "$P/$D1"), sampleLinks($OWNER));
check('project A\'s tags hold their spots again; project B\'s tags let them go and hold only its own spot', $tagset($back['tags'][(string)$P]) == $tagset($ORIGINAL['tags'][(string)$P])
	&& $tagset($back['tags'][(string)$Q]) == array((string)$T1 => "Fault zone/concept: $SQ", (string)$T2 => "Granite unit/geologic_unit: "), array($tagset($back['tags'][(string)$P]), $tagset($back['tags'][(string)$Q])));

// ---------------------------------------------------------------------------
if (!in_array('--no-web', $argv, true)) {
section('the pages');
list($code, $body) = web("/field_move?d=$D1", null);
check('signed out: no page', $code !== 200 || strpos($body, 'fm-') === false, $code);
list($code, $body) = web("/field_move?d=$D1", $sidX);
check('another account: not found, nothing named', $code === 200 && strpos($body, 'id="fm-none"') !== false && strpos($body, 'Moving set') === false && strpos($body, 'Brackenfield') === false && !noisy($body), $code);
list($code, $body) = web("/field_move?d=$D1", $sidO);
check('the owner is asked where to: the dataset, its project, and the projects it can go to (escaped; the shared one left out, with a note)', $code === 200 && strpos($body, 'id="fm-form"') !== false && strpos($body, 'Moving set') !== false
	&& strpos($body, 'Aldermoor origin') !== false && strpos($body, '<option value="' . $Q . '">Brackenfield &#039;target&#039;</option>') !== false && strpos($body, 'Shared one') === false
	&& strpos($body, 'id="fm-shared-note"') !== false && strpos($body, 'id="fm-notes"') !== false && !noisy($body), $code);
$st = state($OWNER);
list($code, $body) = web("/field_move", $sidO, array('d' => $D1, 'target' => $Q, 'csrf' => 'wrong'));
check('a post without the page\'s token moves nothing', $code === 200 && strpos($body, 'id="fm-error"') !== false && !differs($st, state($OWNER)), $code);
list($code, $body) = web("/field_move", $sidX, array('d' => $D1, 'target' => $Q, 'csrf' => $TOKEN));
check('another account\'s post moves nothing', $code === 200 && strpos($body, 'id="fm-error"') !== false && !differs($st, state($OWNER)), $code);
list($code, $body) = web("/field_move", $sidO, array('d' => $D1, 'target' => '', 'csrf' => $TOKEN));
check('no project chosen: back to the form with the reason', $code === 200 && strpos($body, 'Please choose the project') !== false && strpos($body, 'id="fm-form"') !== false && !differs($st, state($OWNER)), $code);
list($code, $body, $loc) = web("/move_dataset?did=$D1&pid=$Q", $sidO);
check('the old Move To address moves nothing and sends on to the new page', $code === 302 && $loc === "/field_move?d=$D1" && !differs($st, state($OWNER)), "$code $loc");
list($code, $body, $loc) = web("/move_dataset?did=1%20or%201=1&pid=$Q", $sidO);
check('... and with text for an id it goes to My StraboField Data', $code === 302 && $loc === '/my_field_data', "$code $loc");
list($code, $body, $loc) = web("/field_move", $sidO, array('d' => $D1, 'target' => $Q, 'csrf' => $TOKEN));
check('the button moves the dataset and returns to My StraboField Data', $code === 302 && $loc === '/my_field_data' && state($OWNER)['in'][(string)$D1] == array((string)$Q), "$code $loc");
$row = waitJob((int)$db->get_var("select max(pkey) from field_rename where user_pkey = $OWNER and kind = 'move'"));
$i = index($OWNER);
check('the web server\'s background job finishes; mirror, index and sample link say project B', $row && $row->status === 'done' && mirror($OWNER)[(string)$D1][0] === (string)$Q && isset($i['spots']["$S1@$Q"]) && !isset($i['spots']["$S1@$P"])
	&& sampleLinks($OWNER) == array('MV-1' => "$Q/$D1") && finds($OWNER, 'Brackenfield', $D1) == array(3, 3), array($row, $i['spots'], sampleLinks($OWNER)));
list($code, $body) = web("/my_field_data", $sidO);
check('My StraboField Data: Move Dataset is in the dataset\'s Options menu, the old Move To dropdown is gone', $code === 200 && !noisy($body)
	&& preg_match('~<select class="myDataSelect" id="dl-' . $D1 . '"[^>]*>.*?<optgroup label="Dataset">\s*<option value="rename">Rename Dataset</option>\s*<option value="copy">Copy Dataset</option>\s*<option value="move">Move Dataset</option>\s*<option value="delete">Delete Dataset</option>\s*</optgroup>\s*</select>~s', $body) === 1
	&& strpos($body, 'Move To') === false && strpos($body, 'moveDataset') === false && strpos($body, "window.location='/field_move?d='+id") !== false, $code);
check('... every dataset row has as many cells as the table has headings', (function ($body) {
	if (!preg_match_all('~<table class="myDataTable">(.*?)</table>~s', $body, $tables)) return false;
	foreach ($tables[1] as $t) { $h = preg_match_all('~<th[\s>]~', explode('</thead>', $t)[0]); foreach (array_slice(explode('<tr', explode('</thead>', $t)[1] ?? ''), 1) as $tr) if (substr_count($tr, '<td') !== $h) return false; }
	return true; })($body));
}
check('the other account was never touched', !differs($THEIRS, state($OTHER)) && index($OTHER) == $THEIRINDEX && mirror($OTHER) == $THEIRMIRROR);

// ---------------------------------------------------------------------------
cleanup();
$left = (int)$neodb->get_var("match (n) where n.userpkey in [$OWNER, $OTHER] return count(n)") + (int)$db->get_var("select count(*) from field_rename where user_pkey in ($OWNER, $OTHER)")
	+ (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey in ($OWNER, $OTHER) or item_userpkey in ($OWNER, $OTHER)") + (int)$db->get_var("select count(*) from spot where user_pkey in ($OWNER, $OTHER)")
	+ (int)$db->get_var("select count(*) from strabosamples.samples where userpkey in ($OWNER, $OTHER)") + (int)$db->get_var("select count(*) from versions where userpkey in ($OWNER, $OTHER)");
check('nothing of the suite is left', $left === 0, $left);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
