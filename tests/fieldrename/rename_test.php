<?php
/**
 * File: tests/fieldrename/rename_test.php
 * Description: Rename Project / Rename Dataset on My StraboField Data (includes/fieldrename/, /field_rename).
 *              A made-up project is renamed, then one of its datasets, and every place a name is kept is
 *              read back: the Neo4j record, what the API gives the app, the PG mirror (project row and
 *              keywords, dataset row, every spot's keywords) and the search index (project name, every
 *              spot's search text, the dataset ids). Everything else must stay exactly as it was.
 *
 *              Fixture users 94861 and 94862 (emails frtest99-...); everything the suite makes is removed again.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/fieldrename/rename_test.php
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
require_once 'includes/fieldrename/FieldRename.php';

$OWNER = 94861; $OTHER = 94862;
$FIX = array($OWNER => 'frtest99-owner@example.org', $OTHER => 'frtest99-other@example.org');
$BASE = 'http://localhost'; $SESS = '/var/lib/php/sessions'; $TOKEN = bin2hex(random_bytes(16)); $ROOT = '/srv/app/www';
$P = 94861000000001; $D1 = 94861000000011; $D2 = 94861000000012;
$S1 = 94861000000101; $S2 = 94861000000102; $S3 = 94861000000103; $S4 = 94861000000104; $S5 = 94861000000105;
$XP = 94862000000001; $XD = 94862000000011; $XS = 94862000000101;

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
		. 'fieldrename_csrf|s:' . strlen($TOKEN) . ':"' . $TOKEN . '";');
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
/** Everything a rename must leave alone, and the two records it may change (without name and last-changed time). */
function state($pk) {
	global $db, $neodb;
	$o = array('spots' => array(), 'datasets' => array(), 'projects' => array(), 'links' => array());
	foreach ($neodb->get_results("match (s:Spot) where s.userpkey = $pk return s") ?: array() as $r) { $v = $r->get('s')->values(); $o['spots'][(string)$v['id']] = canon($v); }
	foreach ($neodb->get_results("match (d:Dataset) where d.userpkey = $pk return d") ?: array() as $r) { $v = $r->get('d')->values(); unset($v['name'], $v['modified_timestamp']); $o['datasets'][(string)$v['id']] = canon($v); }
	foreach ($neodb->get_results("match (p:Project) where p.userpkey = $pk return p") ?: array() as $r) {
		$v = $r->get('p')->values(); unset($v['desc_project_name'], $v['projectname'], $v['modified_timestamp']);
		$d = json_decode((string)($v['json_description'] ?? ''), true); if (is_array($d)) { unset($d['project_name']); $v['json_description'] = canon($d); }   // the description but for the name
		$o['projects'][(string)$v['id']] = canon($v);
	}
	foreach ($neodb->get_results("match (a)-[r]->(b) where a.userpkey = $pk return a.id as a, type(r) as t, b.id as b") ?: array() as $r) $o['links'][] = $r->get('a') . ' ' . $r->get('t') . ' ' . $r->get('b');
	sort($o['links']); ksort($o['spots']); ksort($o['datasets']); ksort($o['projects']);
	$o['mirror_spots'] = json_decode(json_encode($db->get_results("select s.strabo_spot_id, d.strabo_dataset_id, p.strabo_project_id, s.spotjson::text as j, st_astext(s.location) as loc
		from spot s join dataset d on d.dataset_pkey = s.dataset_pkey join project p on p.project_pkey = s.project_pkey where s.user_pkey = $pk order by 1, 2")), true);
	$o['index_rows'] = json_decode(json_encode($db->get_results("select item_type, item_id, project_id, array_to_string(array(select unnest(dataset_ids) order by 1), ',') as d, rock_types::text as rt, tag_names::text as tn
		from strabosearch.item_hit where project_userpkey = $pk order by 1, 2")), true);
	$o['versions'] = (int)$db->get_var("select count(*) from versions where userpkey = $pk");
	return $o;
}
function differs($a, $b) { $out = array(); foreach ($a as $k => $v) if (json_encode($v) !== json_encode($b[$k] ?? null)) $out[] = $k; return $out; }
function names($pk) {
	global $neodb;
	$o = array();
	foreach ($neodb->get_results("match (p:Project) where p.userpkey = $pk return p.id as id, p.desc_project_name as n, p.modified_timestamp as m, p.json_description as j, p.projectname as o") ?: array() as $r) {
		$j = json_decode((string)$r->get('j'));
		// one name only when every place agrees
		$n = (string)$r->get('n'); if (!is_object($j) || (string)($j->project_name ?? '') !== $n || ($r->get('o') !== null && (string)$r->get('o') !== $n)) $n = 'DISAGREE: ' . $r->get('n') . ' / ' . $r->get('j') . ' / ' . $r->get('o');
		$o['p' . $r->get('id')] = array($n, $r->get('m'));
	}
	foreach ($neodb->get_results("match (d:Dataset) where d.userpkey = $pk return d.id as id, d.name as n, d.modified_timestamp as m") ?: array() as $r) $o['d' . $r->get('id')] = array($r->get('n'), $r->get('m'));
	return $o;
}
/** How many of the account's rows find a word: [mirror project, mirror spots, index spot rows]. */
function finds($pk, $word, $datasetId = null) {
	global $db;
	$w = pg_escape_string($word);
	$ds = $datasetId === null ? '' : " and dataset_pkey in (select dataset_pkey from dataset where strabo_dataset_id = '$datasetId' and user_pkey = $pk)";
	$ix = $datasetId === null ? '' : " and '$datasetId' = any(dataset_ids)";
	return array(
		(int)$db->get_var("select count(*) from project where user_pkey = $pk and keywords @@ plainto_tsquery('$w')"),
		(int)$db->get_var("select count(*) from spot where user_pkey = $pk and keywords @@ plainto_tsquery('$w')$ds"),
		(int)$db->get_var("select count(*) from strabosearch.item_hit where item_type = 'spot' and item_userpkey = $pk and searchtext_tsv @@ plainto_tsquery('simple', '$w')$ix")
			+ (int)$db->get_var("select count(*) from strabosearch.item_hit where item_type = 'spot' and item_userpkey = $pk and searchtext_tsv @@ plainto_tsquery('english', '$w')$ix
				and not searchtext_tsv @@ plainto_tsquery('simple', '$w')"),
	);
}
function waitRename($pkey, $seconds = 60) {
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
	$db->prepare_query("insert into users (pkey, firstname, lastname, password, hash, email, active) values ($1, 'FR', 'Test', crypt('fixture-pw', gen_salt('md5')), $2, $3, true)", array($pk, 'frtest99hash' . $pk, $email));
	$neodb->query("CREATE (:User {userpkey: $pk, email: '$email', firstname: 'FR', lastname: 'Test'})");
}
$sidO = forge($OWNER, $FIX[$OWNER]); $sidX = forge($OTHER, $FIX[$OTHER]);

section('the made-up project');
$s = strabo($OWNER);
$res = $s->insertProject(json_encode(array('id' => $P, 'date' => '2026-06-01T10:00:00.000Z', 'modified_timestamp' => 1780000000000,
	'description' => array('project_name' => 'Zebrafell survey', 'notes' => 'Kept notes'),
	'tags' => array(array('id' => 94861000000501, 'name' => 'Fault zone', 'type' => 'concept', 'spots' => array($S1))))));
check('fixture project saved', isset($res->id) && (int)$res->id === $P, $res);
$sets = array(
	array($D1, 'Mapplethwaite', array(
		feature(pt(-105.25, 38.55), array('id' => $S1, 'name' => 'Outcrop', 'modified_timestamp' => 1780000001000, 'notes' => 'granite here')),
		feature(pt(-105.251, 38.551), array('id' => $S2, 'name' => 'Plain 2', 'modified_timestamp' => 1780000002000)),
		feature(pt(-105.252, 38.552), array('id' => $S3, 'name' => 'Plain 3', 'modified_timestamp' => 1780000003000)),
	)),
	array($D2, 'Sectionby', array(
		feature(pt(-105.26, 38.56), array('id' => $S4, 'name' => 'Plain 4', 'modified_timestamp' => 1780000004000)),
		feature(pt(-105.27, 38.57), array('id' => $S5, 'name' => 'Plain 5', 'modified_timestamp' => 1780000005000)),
	)),
);
foreach ($sets as $set) {
	list($did, $dname, $spots) = $set;
	$s->insertDataset(json_encode(array('id' => $did, 'name' => $dname, 'date' => '2026-06-01T10:00:00.000Z', 'modified_timestamp' => 1780000000500)), null, $OWNER);
	$s->addDatasetToProject($P, $did, "HAS_DATASET");
	foreach ($spots as $spot) { $s->insertSpot(json_encode($spot)); $s->addSpotToDataset($did, $spot->properties->id); }
	$s->setDatasetCenter($did); $s->setProjectCenter($P); $s->buildPgDataset($did);
	field_search_sync_dataset($db, $neodb, $did, $OWNER);
}
$neodb->query("match (p:Project) where p.id = $P and p.userpkey = $OWNER set p.projectname = 'Zebrafell survey'");   // old projects keep the name a third time
$s->addSpotToDataset($D2, $S3);   // spot 3 sits in both datasets
$s->buildPgDataset($D2); StraboSearchSync::touchSpot($db, $neodb, $S3, $OWNER);
$x = strabo($OTHER);
$x->insertProject(json_encode(array('id' => $XP, 'modified_timestamp' => 1780000000000, 'description' => array('project_name' => 'Somebody else'))));
$x->insertDataset(json_encode(array('id' => $XD, 'name' => 'Theirs', 'modified_timestamp' => 1780000000500)), null, $OTHER);
$x->addDatasetToProject($XP, $XD, "HAS_DATASET");
$x->insertSpot(json_encode(feature(pt(-100, 40), array('id' => $XS, 'name' => 'Their spot', 'modified_timestamp' => 1780000001000))));
$x->addSpotToDataset($XD, $XS); $x->setDatasetCenter($XD); $x->setProjectCenter($XP); $x->buildPgDataset($XD);
field_search_sync_dataset($db, $neodb, $XD, $OTHER);

$ORIGINAL = state($OWNER); $THEIRS = state($OTHER); $THEIRNAMES = names($OTHER); $N0 = names($OWNER);
check('the fixture: 5 spots, 2 datasets, in the mirror and in the search index', count($ORIGINAL['spots']) === 5 && count($ORIGINAL['datasets']) === 2 && count($ORIGINAL['mirror_spots']) === 6 && count($ORIGINAL['index_rows']) === 5, array(count($ORIGINAL['mirror_spots']), count($ORIGINAL['index_rows'])));
check('before: the old project name is found everywhere', finds($OWNER, 'Zebrafell') == array(1, 6, 5), finds($OWNER, 'Zebrafell'));
check('before: the old dataset name is found on its spots', finds($OWNER, 'Mapplethwaite', $D1) == array(0, 3, 3), finds($OWNER, 'Mapplethwaite', $D1));

// ---------------------------------------------------------------------------
section('what may be renamed');
$fr = new FieldRename($db, $neodb);
$it = $fr->item($OWNER, 'project', $P);
check('the owner\'s project', $it && $it['name'] === 'Zebrafell survey' && $it['refusal'] === null && count($it['datasets']) === 2, $it);
$it = $fr->item($OWNER, 'dataset', $D1);
check('the owner\'s dataset, with its project', $it && $it['name'] === 'Mapplethwaite' && $it['project_id'] === (string)$P && $it['project_name'] === 'Zebrafell survey', $it);
check('not another account\'s project or dataset, not text', $fr->item($OWNER, 'project', $XP) === null && $fr->item($OWNER, 'dataset', $XD) === null && $fr->item($OWNER, 'project', '1 or 1=1') === null && $fr->item($OWNER, 'spot', $P) === null);
$r = $fr->rename($OWNER, 'project', $XP, 'Mine now', false);
$r2 = $fr->rename($OWNER, 'dataset', $XD, 'Mine now', false);
check('another account\'s project and dataset cannot be renamed', !empty($r['error']) && !empty($r2['error']) && names($OTHER) == $THEIRNAMES && !differs($THEIRS, state($OTHER)), array($r, $r2));
$r = $fr->rename($OWNER, 'project', $P, "  \n\t ", false);
check('an empty name is refused, nothing changes', !empty($r['error']) && names($OWNER) == $N0 && (int)$db->get_var("select count(*) from field_rename where user_pkey = $OWNER") === 0, $r);
$r = $fr->rename($OWNER, 'project', $P, '  Zebrafell   survey ', false);
check('the same name (but for spaces) changes nothing, not even the last-changed time', empty($r['error']) && $r['changed'] === false && names($OWNER) == $N0 && (int)$db->get_var("select count(*) from field_rename where user_pkey = $OWNER") === 0, $r);

// ---------------------------------------------------------------------------
section('rename a project');
$before = time();
$r = $fr->rename($OWNER, 'project', $P, "  Quillmoor   mapping\n2026 ", false);
$n = names($OWNER);
check('renamed, spaces tidied', empty($r['error']) && $r['changed'] === true && $r['old'] === 'Zebrafell survey' && $r['new'] === 'Quillmoor mapping 2026' && $n["p$P"][0] === 'Quillmoor mapping 2026', $r);
check('the project\'s last-changed time is now, in milliseconds', is_numeric($n["p$P"][1]) && $n["p$P"][1] >= $before * 1000 && $n["p$P"][1] <= (time() + 2) * 1000, $n["p$P"][1]);
check('the datasets keep their names and last-changed times', $n["d$D1"] == $N0["d$D1"] && $n["d$D2"] == $N0["d$D2"], $n);
$after = state($OWNER);
check('nothing else changed: spots, datasets, the rest of the project record, links, versions', !array_intersect(differs($ORIGINAL, $after), array('spots', 'datasets', 'projects', 'links', 'versions')), differs($ORIGINAL, $after));
check('the mirror\'s spots and the index rows are the same rows (spot JSON, places, dataset ids, tags)', !differs($ORIGINAL, $after), differs($ORIGINAL, $after));
$api = json_encode(strabo($OWNER)->getProject($P));
$pn = $neodb->getNode("match (p:Project) where p.id = $P and p.userpkey = $OWNER return p");
check('all three places of the name in the project record agree (description, the name beside it, the old-style name)', json_decode($pn['json_description'])->project_name === 'Quillmoor mapping 2026'
	&& $pn['desc_project_name'] === 'Quillmoor mapping 2026' && $pn['projectname'] === 'Quillmoor mapping 2026' && json_decode($pn['json_description'])->notes === 'Kept notes', $pn);
check('the API gives the app the new name, and still the notes and the tag', strpos($api, 'Quillmoor mapping 2026') !== false && strpos($api, 'Zebrafell') === false && strpos($api, 'Kept notes') !== false && strpos($api, 'Fault zone') !== false, substr($api, 0, 400));
check('PG mirror: the project row has the new name', (string)$db->get_var("select project_name from project where user_pkey = $OWNER and strabo_project_id = '$P'") === 'Quillmoor mapping 2026');
check('search index: every row of the project has the new name', (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey = $OWNER and project_id = '$P' and project_name = 'Quillmoor mapping 2026'") === 5
	&& (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey = $OWNER and project_name <> 'Quillmoor mapping 2026'") === 0);
check('the new name is found everywhere: mirror project, all 6 mirror spot rows, all 5 index rows', finds($OWNER, 'Quillmoor') == array(1, 6, 5), finds($OWNER, 'Quillmoor'));
check('the old name is found nowhere', finds($OWNER, 'Zebrafell') == array(0, 0, 0), finds($OWNER, 'Zebrafell'));
check('a spot\'s own words are still found', finds($OWNER, 'granite')[1] === 1 && finds($OWNER, 'granite')[2] === 1, finds($OWNER, 'granite'));
$row = $db->get_row_prepared("select * from field_rename where pkey = $1", array($r['job']));
check('the rename is noted, with both names, and its refresh is done', $row && $row->status === 'done' && $row->kind === 'project' && $row->old_name === 'Zebrafell survey' && $row->new_name === 'Quillmoor mapping 2026' && (int)$row->done_count === 2, $row);
check('the other account is untouched', !differs($THEIRS, state($OTHER)) && names($OTHER) == $THEIRNAMES);

// ---------------------------------------------------------------------------
section('rename a dataset');
$N1 = names($OWNER); $before = time();
$r = $fr->rename($OWNER, 'dataset', $D1, 'Harrowgate traverse', false);
$n = names($OWNER);
check('renamed', empty($r['error']) && $r['changed'] === true && $r['old'] === 'Mapplethwaite' && $n["d$D1"][0] === 'Harrowgate traverse', $r);
check('the dataset\'s last-changed time is now; the project and the other dataset are as they were', $n["d$D1"][1] >= $before * 1000 && $n["p$P"] == $N1["p$P"] && $n["d$D2"] == $N1["d$D2"], $n);
check('nothing else changed anywhere', !differs($ORIGINAL, state($OWNER)), differs($ORIGINAL, state($OWNER)));
check('PG mirror: the dataset row has the new name, the other keeps its own', (string)$db->get_var("select dataset_name from dataset where user_pkey = $OWNER and strabo_dataset_id = '$D1'") === 'Harrowgate traverse'
	&& (string)$db->get_var("select dataset_name from dataset where user_pkey = $OWNER and strabo_dataset_id = '$D2'") === 'Sectionby');
check('the new dataset name is found on its 3 spots (mirror and index)', finds($OWNER, 'Harrowgate') == array(0, 3, 3), finds($OWNER, 'Harrowgate'));
check('the old dataset name is found nowhere', finds($OWNER, 'Mapplethwaite') == array(0, 0, 0), finds($OWNER, 'Mapplethwaite'));
check('the other dataset\'s name is still found on its spots', finds($OWNER, 'Sectionby')[1] === 3 && finds($OWNER, 'Sectionby')[2] === 3, finds($OWNER, 'Sectionby'));
check('the project name is still found everywhere', finds($OWNER, 'Quillmoor') == array(1, 6, 5), finds($OWNER, 'Quillmoor'));
$sets3 = (string)$db->get_var("select array_to_string(array(select unnest(dataset_ids) order by 1), ',') from strabosearch.item_hit where item_type = 'spot' and item_userpkey = $OWNER and item_id = '$S3'");
check('the spot that is in both datasets is still listed under both in the index', $sets3 === "$D1,$D2", $sets3);
$api = json_encode(strabo($OWNER)->getProject($P)) . json_encode(strabo($OWNER)->getSingleDataset($D1));
check('the API gives the app the new dataset name', strpos($api, 'Harrowgate traverse') !== false && strpos($api, 'Mapplethwaite') === false, substr($api, 0, 300));

// ---------------------------------------------------------------------------
section('names with awkward characters');
$odd = "O'Brien & \"Co\" \\ <b>Feld</b> Grüße 日本 100%";
$r = $fr->rename($OWNER, 'project', $P, $odd, false);
check('quotes, a backslash, tags and other alphabets are stored exactly', empty($r['error']) && names($OWNER)["p$P"][0] === $odd && strabo($OWNER)->getProject($P)->description->project_name === $odd
	&& (string)$db->get_var("select project_name from project where user_pkey = $OWNER and strabo_project_id = '$P'") === $odd
	&& (int)$db->get_var_prepared("select count(*) from strabosearch.item_hit where project_userpkey = $1 and project_name = $2", array($OWNER, $odd)) === 5, names($OWNER)["p$P"]);
check('... and nothing else changed', !differs($ORIGINAL, state($OWNER)), differs($ORIGINAL, state($OWNER)));
$r = $fr->rename($OWNER, 'dataset', $D2, "It's \"day\" 2 \\ <i>x</i>", false);
check('the same for a dataset', empty($r['error']) && names($OWNER)["d$D2"][0] === "It's \"day\" 2 \\ <i>x</i>"
	&& (string)$db->get_var("select dataset_name from dataset where user_pkey = $OWNER and strabo_dataset_id = '$D2'") === "It's \"day\" 2 \\ <i>x</i>" && !differs($ORIGINAL, state($OWNER)), names($OWNER)["d$D2"]);
$r = $fr->rename($OWNER, 'project', $P, str_repeat('abcde ', 80), false);
check('a very long name is cut at ' . FieldRename::NAME_MAX . ' characters', empty($r['error']) && mb_strlen(names($OWNER)["p$P"][0]) <= FieldRename::NAME_MAX && mb_strlen(names($OWNER)["p$P"][0]) >= FieldRename::NAME_MAX - 1, mb_strlen(names($OWNER)["p$P"][0]));

// ---------------------------------------------------------------------------
section('a shared project');
$db->prepare_query("insert into collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, uuid, disabled) values ($1, $2, $3, 'edit', true, $4, false)",
	array((string)$P, $OWNER, $OTHER, 'frtest99-collab-uuid'));
$maker2 = $neodb->get_var("match (d:Dataset) where d.id = $D2 and d.userpkey = $OWNER return d.created_by");
$neodb->query("match (d:Dataset) where d.id = $D2 and d.userpkey = $OWNER set d.created_by = $OTHER");
$N2 = names($OWNER);
$r = $fr->rename($OWNER, 'dataset', $D2, 'Owner renamed it', false);
check('the owner cannot rename a dataset a collaborator made', !empty($r['error']) && strpos($r['error'], 'collaborator') !== false && names($OWNER) == $N2, $r);
$r = $fr->rename($OTHER, 'dataset', $D2, 'Collaborator renamed it', false);
check('nor can the collaborator from their own account page (the dataset is kept under the owner)', !empty($r['error']) && names($OWNER) == $N2, $r);
$r = $fr->rename($OWNER, 'dataset', $D1, 'Owner made this one', false);
check('the owner renames a dataset they made', empty($r['error']) && names($OWNER)["d$D1"][0] === 'Owner made this one', $r);
$r = $fr->rename($OWNER, 'project', $P, 'Shared Quillmoor', false);
check('the owner renames the shared project', empty($r['error']) && names($OWNER)["p$P"][0] === 'Shared Quillmoor', $r);
$db->query("delete from collaborators where project_owner_user_pkey = $OWNER");
$neodb->query("match (d:Dataset) where d.id = $D2 and d.userpkey = $OWNER set d.created_by = " . ($maker2 === null ? 'null' : (int)$maker2));
$r = $fr->rename($OWNER, 'dataset', $D2, 'Sectionby', false);
check('once the sharing has ended the owner renames any dataset', empty($r['error']) && names($OWNER)["d$D2"][0] === 'Sectionby', $r);

// ---------------------------------------------------------------------------
if (!in_array('--no-web', $argv, true)) {
section('the pages');
list($code, $body) = web("/field_rename?p=$P", null);
check('signed out: no page', $code !== 200 || strpos($body, 'fr-') === false, $code);
list($code, $body) = web("/field_rename?p=$P", $sidX);
check('another account: not found, no name shown', $code === 200 && strpos($body, 'id="fr-none"') !== false && strpos($body, 'Quillmoor') === false && !noisy($body), $code);
list($code, $body) = web("/field_rename?d=$D1", $sidX);
check('... the same for a dataset', $code === 200 && strpos($body, 'id="fr-none"') !== false && strpos($body, 'Owner made') === false && !noisy($body), $code);
$fr->rename($OWNER, 'project', $P, "O'Brien <Field>", false);
list($code, $body) = web("/field_rename?p=$P", $sidO);
check('the owner is asked for the new name, the current one filled in and escaped', $code === 200 && strpos($body, 'id="fr-form"') !== false && strpos($body, 'value="O&#039;Brien &lt;Field&gt;"') !== false
	&& strpos($body, '<Field>') === false && strpos($body, 'Rename Project') !== false && strpos($body, 'id="fr-devices"') !== false && !noisy($body), $code);
list($code, $body) = web("/field_rename?d=$D1", $sidO);
check('... and for a dataset, with its project named', $code === 200 && strpos($body, 'Rename Dataset') !== false && strpos($body, 'value="Owner made this one"') !== false && strpos($body, 'O&#039;Brien &lt;Field&gt;') !== false && !noisy($body), $code);
$N3 = names($OWNER);
list($code, $body) = web("/field_rename", $sidO, array('p' => $P, 'name' => 'No token', 'csrf' => 'wrong'));
check('a post without the page\'s token changes nothing', $code === 200 && strpos($body, 'id="fr-error"') !== false && names($OWNER) == $N3, $code);
list($code, $body) = web("/field_rename", $sidX, array('p' => $P, 'name' => 'Stolen', 'csrf' => $TOKEN));
check('another account\'s post changes nothing', $code === 200 && strpos($body, 'id="fr-error"') !== false && names($OWNER) == $N3, $code);
list($code, $body) = web("/field_rename", $sidO, array('p' => $P, 'name' => '   ', 'csrf' => $TOKEN));
check('an empty name comes back to the form with the reason', $code === 200 && strpos($body, 'Please type a name') !== false && strpos($body, 'id="fr-form"') !== false && names($OWNER) == $N3, $code);
list($code, $body, $loc) = web("/field_rename", $sidO, array('p' => $P, 'name' => 'Wexcombe field season', 'csrf' => $TOKEN));
check('the button renames the project and returns to My StraboField Data', $code === 302 && $loc === '/my_field_data' && names($OWNER)["p$P"][0] === 'Wexcombe field season', "$code $loc");
$job = (int)$db->get_var("select max(pkey) from field_rename where user_pkey = $OWNER and kind = 'project'");
$row = waitRename($job);
check('the web server\'s background job finishes', $row && $row->status === 'done', $row);
check('... after it the new name is found everywhere and the last one nowhere', finds($OWNER, 'Wexcombe') == array(1, 6, 5) && finds($OWNER, 'Brien') == array(0, 0, 0), array(finds($OWNER, 'Wexcombe'), finds($OWNER, 'Brien')));
list($code, $body, $loc) = web("/field_rename", $sidO, array('d' => $D1, 'name' => 'Yarrowby transect', 'csrf' => $TOKEN));
check('the button renames a dataset', $code === 302 && $loc === '/my_field_data' && names($OWNER)["d$D1"][0] === 'Yarrowby transect', "$code $loc");
$row = waitRename((int)$db->get_var("select max(pkey) from field_rename where user_pkey = $OWNER and kind = 'dataset'"));
check('... and its background job finishes; the name is found on its 3 spots', $row && $row->status === 'done' && finds($OWNER, 'Yarrowby') == array(0, 3, 3), finds($OWNER, 'Yarrowby'));
check('after all of it: spots, links, mirror rows and index rows are exactly as at the start', !differs($ORIGINAL, state($OWNER)), differs($ORIGINAL, state($OWNER)));
list($code, $body) = web("/my_field_data", $sidO);
check('My StraboField Data shows the new names, and offers Rename Project and Rename on the dataset', $code === 200 && strpos($body, 'Wexcombe field season') !== false && strpos($body, 'Yarrowby transect') !== false
	&& strpos($body, '<option value="rename">Rename Project</option>') !== false && !noisy($body), $code);
check('... a dataset\'s Options menu holds the downloads, then Rename, Copy, Move and Delete; the old links beside it are gone',
	preg_match('~<select class="myDataSelect" id="dl-' . $D1 . '" data-name="Yarrowby transect"[^>]*>\s*<option value="" style="display:none;">Options\.\.\.</option>\s*<optgroup label="Download">.*?<option value="shapefile">.*?</optgroup>\s*'
		. '<optgroup label="Dataset">\s*<option value="rename">Rename Dataset</option>\s*<option value="copy">Copy Dataset</option>\s*<option value="move">Move Dataset</option>\s*<option value="delete">Delete Dataset</option>\s*</optgroup>\s*</select>~s', $body) === 1
	&& strpos($body, 'href="delete_dataset') === false && strpos($body, 'mfd-copy-dataset') === false && strpos($body, "window.location='/field_rename?d='+id") !== false
	&& strpos($body, "window.location='delete_dataset?id='+id") !== false, $code);
$neodb->query("match (d:Dataset) where d.id = $D2 and d.userpkey = $OWNER set d.name = 'It\\'s \"x\" <b>'");
list($code, $body) = web("/my_field_data", $sidO);
check('... a name with quotes and tags is safe in the menu (the delete question reads it from there)', strpos($body, 'data-name="It&#039;s &quot;x&quot; &lt;b&gt;"') !== false, $code);
$neodb->query("match (d:Dataset) where d.id = $D2 and d.userpkey = $OWNER set d.name = 'Sectionby'");
list($code, $body) = web("/includes/fieldrename/run_rename.php", null);
check('the job script is not open to the web', $code === 404 || $code === 403, $code);
}
check('the other account was never touched', !differs($THEIRS, state($OTHER)) && names($OTHER) == $THEIRNAMES);

// ---------------------------------------------------------------------------
cleanup();
$left = (int)$neodb->get_var("match (n) where n.userpkey in [$OWNER, $OTHER] return count(n)") + (int)$db->get_var("select count(*) from field_rename where user_pkey in ($OWNER, $OTHER)")
	+ (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey in ($OWNER, $OTHER)") + (int)$db->get_var("select count(*) from spot where user_pkey in ($OWNER, $OTHER)");
check('nothing of the suite is left', $left === 0, $left);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
