<?php
/**
 * File: tests/fieldcopy/copy_project_test.php
 * Description: Suite for "Copy Project" (StraboField data management tools,
 *              phase 1, 2026-12-01): includes/fieldcopy/, field_copy.php,
 *              field_copy_status.php, the My Field Data menu entry.
 *
 *              A made-up project with every kind of link the survey of real
 *              projects found: tags on spots and on features, a spot drawn on
 *              a photo (same dataset and another dataset), a sample spot with
 *              the entry for it in its parent, an inline sample, photos laid
 *              over a strat section, relationships, reports, nesting, a
 *              feature whose id equals its spot's id, a name that is the id
 *              as text. It is copied through the class and through the page
 *              with its background job; each copy is proven equal to the
 *              original in everything but ids (tests/fieldcopy/lib_verify.php),
 *              the original is shown unchanged, and a copy that fails half
 *              way is shown to leave nothing behind.
 *
 *              Fixture users 94841 and 94842 (emails fctest99-...); everything
 *              the suite makes is removed again.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/fieldcopy/copy_project_test.php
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
require_once 'includes/fieldcopy/FieldCopyJob.php';
require_once 'tests/fieldcopy/lib_verify.php';

$OWNER = 94841; $OTHER = 94842;
$FIX = array($OWNER => 'fctest99-owner@example.org', $OTHER => 'fctest99-other@example.org');
$BASE = 'http://localhost';
$SESS = '/var/lib/php/sessions';
$TOKEN = bin2hex(random_bytes(16));
$ROOT = '/srv/app/www';

// ids of the made-up project
$P = 94841000000001; $D1 = 94841000000011; $D2 = 94841000000012;
$S1 = 94841000000101; $S2 = 94841000000102; $S3 = 94841000000103; $S4 = 94841000000104;
$S5 = 94841000000105; $S6 = 94841000000106; $S7 = 94841000000107;
$IMG1 = 94841000000201; $IMG2 = 94841000000202; $IMG3 = 94841000000203;
$SMP1 = 94841000000301; $O2 = 94841000000401; $T1 = 94841000000501;
$T2 = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeee0001'; $SECTION = 94841000000601;

$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 900) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }
function strabo($pk) { global $db, $neodb; $s = new StraboSpot($neodb, $pk, $db); $s->setuuid(new UUID()); return $s; }
$sids = array();
function cleanup() {
	global $db, $neodb, $FIX, $SESS, $sids, $ROOT;
	$in = implode(',', array_keys($FIX));
	foreach ($neodb->get_results("MATCH (i:Image) WHERE i.userpkey IN [$in] RETURN i.id AS id, i.filename AS f") ?: array() as $r) {
		$f = (string)$r->get('f');
		if (preg_match('/^\d+$/', $f) && file_exists("$ROOT/dbimages/$f")) unlink("$ROOT/dbimages/$f");
		@unlink("$ROOT/versions/images/" . $r->get('id'));
	}
	$neodb->query("MATCH (n) WHERE n.userpkey IN [$in] DETACH DELETE n");
	$arr = "{" . $in . "}";
	$db->prepare_query("DELETE FROM strabosearch.item_hit WHERE item_userpkey = ANY($1) OR project_userpkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM strabosearch.image_hit WHERE image_userpkey = ANY($1) OR project_userpkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM project WHERE user_pkey = ANY($1)", array($arr));
	foreach (array('sample_subsystem_links', 'sample_collaborators', 'sample_changelog') as $t) $db->query("delete from strabosamples.$t where sample_userpkey in ($in)");
	$db->query("delete from strabosamples.samples where userpkey in ($in)");
	$rows = $db->get_results_prepared("select uuid from versions where userpkey in ($in)", array());
	if ($rows) foreach ($rows as $r) if (preg_match('/^[0-9a-f-]{36}$/i', (string)$r->uuid)) @unlink("$ROOT/versions/" . $r->uuid);
	$db->query("delete from versions where userpkey in ($in)");
	$db->query("delete from field_copy where user_pkey in ($in)");
	$db->query("delete from users where pkey in ($in)");
	foreach ($sids as $sid) @unlink("$SESS/sess_$sid");
}
function forge($pkey, $email) {
	global $SESS, $sids, $TOKEN;
	$sid = substr(bin2hex(random_bytes(16)), 0, 26);
	file_put_contents("$SESS/sess_$sid", 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';username|s:' . strlen($email) . ':"' . $email . '";LAST_ACTIVITY|i:' . time() . ';'
		. 'fieldcopy_csrf|s:' . strlen($TOKEN) . ':"' . $TOKEN . '";');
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
/** Everything of an account in Neo4j and the sample tables, as counts: to show that nothing was left behind. */
function holdings($pk) {
	global $db, $neodb;
	$out = array();
	foreach (array('Project', 'Dataset', 'Spot', 'Image', 'Orientation', 'Sample') as $label) {
		$out[$label] = (int)$neodb->get_var("match (n:$label) where n.userpkey = $pk return count(n)");
	}
	$out['spine'] = (int)$db->get_var("select count(*) from strabosamples.samples where userpkey = $pk");
	$out['links'] = (int)$db->get_var("select count(*) from strabosamples.sample_subsystem_links where sample_userpkey = $pk");
	$out['search'] = (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey = $pk");
	$out['pg_projects'] = (int)$db->get_var("select count(*) from project where user_pkey = $pk");
	return $out;
}
function files_in_dbimages() { global $ROOT; return count(scandir("$ROOT/dbimages")); }

cleanup();
foreach ($FIX as $pk => $email) {
	$db->prepare_query("insert into users (pkey, firstname, lastname, password, hash, email, active) values ($1, 'FC', 'Test', crypt('fixture-pw', gen_salt('md5')), $2, $3, true)",
		array($pk, 'fctest99hash' . $pk, $email));
	$neodb->query("CREATE (:User {userpkey: $pk, email: '$email', firstname: 'FC', lastname: 'Test'})");
}
$sidO = forge($OWNER, $FIX[$OWNER]); $sidX = forge($OTHER, $FIX[$OTHER]);

// ---------------------------------------------------------------------------
section('the made-up project');

$s = strabo($OWNER);
$project = array(
	'id' => $P, 'date' => '2026-06-01T10:00:00.000Z', 'modified_timestamp' => 1780000000000,
	'description' => array('project_name' => "O'Brien & Co <Field> 2026", 'notes' => "Spot $S1 is the type locality", 'magnetic_declination' => 0),
	'preferences' => array('public' => true, 'spot_prefix' => 'OB', 'starting_number_for_spot' => 8),
	'other_features' => array('geomorphic', 'other'),
	'rock_units' => array(array('id' => 94841000000701, 'unit_label_abbreviation' => 'Kg', 'map_unit_name' => 'Granite')),
	'tags' => array(
		array('id' => $T1, 'name' => 'Fault zone', 'type' => 'concept', 'spots' => array($S1, $S3),
			'features' => array((string)$S1 => array($S1, $SMP1), (string)$S4 => array($S4))),
		array('id' => $T2, 'name' => 'Granite', 'type' => 'geologic_unit', 'spots' => array($S2), 'tags' => array((string)$T1)),
	),
	'relationships' => array(array('id' => 94841000000801, 'a' => array('spots' => array($S1)), 'b' => array('spots' => array($S2), 'tags' => array($T2)), 'type' => 'cross-cuts')),
	'reports' => array(array('id' => 'bbbbbbbb-bbbb-4ccc-8ddd-eeeeeeee0002', 'subject' => 'Day 1', 'spots' => array($S1, $S7), 'tags' => array($T1))),
	'templates' => array('measurementTemplates' => array()),
);
$res = $s->insertProject(json_encode($project));
check('fixture project saved', isset($res->id) && (int)$res->id === $P, $res);

$d1spots = array(
	// a spot named after its own id, with a feature whose id is the spot's id, two photos and an inline sample
	feature(pt(-105.25, 38.55), array('id' => $S1, 'name' => (string)$S1, 'modified_timestamp' => 1780000001000, 'date' => '2026-06-01T10:01:00.000Z',
		'notes' => "see also $S2", 'FeatID' => (string)$S1,
		'orientation_data' => array(array('id' => $S1, 'type' => 'planar_orientation', 'strike' => 120, 'dip' => 35,
			'associated_orientation' => array(array('id' => $O2, 'type' => 'linear_orientation', 'trend' => 200, 'plunge' => 12)))),
		'images' => array(
			array('id' => $IMG1, 'title' => (string)$IMG1, 'image_type' => 'photo', 'width' => 4000, 'height' => 3000, 'annotated' => true, 'modified_timestamp' => 1780000001500),
			array('id' => $IMG2, 'title' => 'Not uploaded', 'image_type' => 'sketch', 'width' => 800, 'height' => 600)),
		'samples' => array(array('id' => $SMP1, 'sample_id_name' => 'OB-1', 'Sample_IGSN' => 'IEFCT0001', 'material_type' => 'intact_rock', 'label' => 'OB-1'),
			array('id' => $S4)))),
	// drawn on photo 1 (pixel coordinates), in the same dataset as the photo
	feature(array('type' => 'Polygon', 'coordinates' => array(array(array(100, 100), array(900, 100), array(900, 700), array(100, 100)))),
		array('id' => $S2, 'name' => 'Vein', 'modified_timestamp' => 1780000002000, 'image_basemap' => $IMG1, 'nesting' => array($S1))),
	// a sample spot: its id is its sample's id; it claims a StraboSamples link that a copy must not carry
	feature(pt(-105.2501, 38.5501), array('id' => $S4, 'name' => 'OB-2', 'isSample' => 1, 'modified_timestamp' => 1780000004000,
		'samples' => array(array('id' => $S4, 'sample_id_name' => 'OB-2', 'material_type' => 'intact_rock', 'strabosamples_id' => 'no-such-sample-fctest')))),
);
$d2spots = array(
	// a strat section with a photo laid over it
	feature(array('type' => 'LineString', 'coordinates' => array(array(-105.26, 38.56), array(-105.24, 38.57))),
		array('id' => $S3, 'name' => 'Section A', 'modified_timestamp' => 1780000003000,
			'images' => array(array('id' => $IMG3, 'title' => 'Outcrop', 'image_type' => 'photo', 'width' => 2000, 'height' => 1500)),
			'sed' => array('strat_section' => array('strat_section_id' => $SECTION, 'column_profile' => 'clastic',
				'images' => array(array('id' => $IMG3, 'image_origin_x' => 0, 'image_origin_y' => 0, 'image_scale' => 1.5, 'z_index' => 0)))))),
	// an interval inside the section
	feature(array('type' => 'Polygon', 'coordinates' => array(array(array(0, 0), array(10, 0), array(10, 20), array(0, 0)))),
		array('id' => $S5, 'name' => 'Interval 1', 'modified_timestamp' => 1780000005000, 'strat_section_id' => $SECTION, 'surface_feature' => array('surface_feature_type' => 'strat_interval'))),
	// drawn on photo 1, which belongs to a spot in the OTHER dataset
	feature(pt(450, 320), array('id' => $S6, 'name' => 'Detail', 'modified_timestamp' => 1780000006000, 'image_basemap' => $IMG1)),
	// a plain spot with values that must not change
	feature(pt(-105.27, 38.54), array('id' => $S7, 'name' => 'Plain', 'modified_timestamp' => 1780000007000, 'spot_radius' => 0, 'viewed_timestamp' => $S1)),
);
foreach (array(array($D1, 'Mapping', $d1spots), array($D2, 'Sections', $d2spots)) as $set) {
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
	$s->buildPgDataset($did);
	field_search_sync_dataset($db, $neodb, $did, $OWNER);
}
$neodb->query("match (d:Dataset) where d.id = $D2 and d.userpkey = $OWNER set d.datasettype = 'shapefile', d.shapefile = 'sections.shp' return d");
// photos 1 and 3 have been uploaded; photo 2 never was
$files = array();
foreach (array($IMG1 => str_repeat("photo-one-bytes\n", 4000), $IMG3 => random_bytes(30000)) as $img => $bytes) {
	$name = $db->get_var("select nextval('image_seq')");
	file_put_contents("$ROOT/dbimages/$name", $bytes);
	$neodb->query("match (i:Image) where i.id = $img and i.userpkey = $OWNER set i.filename = '$name', i.origfilename = 'IMG_" . $img . ".jpg', i.imagesha1 = '" . sha1($bytes) . "' return i");
	$files[$img] = $name;
}
$fc = new FieldCopy($db, $neodb);
$sum = $fc->summary($OWNER, $P);
check('summary: 2 datasets, 7 spots, 3 photos, 2 files', $sum && $sum['datasets'] === 2 && $sum['spots'] === 7 && $sum['photos'] === 3 && $sum['photo_files'] === 2 && $sum['photo_bytes'] === 94000, $sum);
check('summary: the name', $sum['name'] === "O'Brien & Co <Field> 2026", $sum);
check('summary: nothing for another account', $fc->summary($OTHER, $P) === null);
check('summary: nothing for a bad id', $fc->summary($OWNER, '12; match (n) detach delete n') === null && $fc->summary($OWNER, '') === null);
check('the original\'s samples are in StraboSamples (OB-1 and OB-2)', (int)$db->get_var("select count(*) from strabosamples.samples where userpkey = $OWNER") === 2);

// ---------------------------------------------------------------------------
section('rewriting ids (no database)');

$map = array('100' => 900, '200' => 901, 'abc' => 'new-uuid', '300' => 902);
$node = json_decode(json_encode(array(
	'id' => 100, 'name' => '100', 'title' => '200', 'notes' => '100', 'image_basemap' => '200', 'modified_timestamp' => 100, 'FeatID' => '100',
	'samples' => array(array('id' => '300', 'label' => '300'), array('id' => 100)),
	'tags' => array(array('id' => 'abc', 'spots' => array(100, '100', 555), 'features' => array('100' => array(300, 777), '555' => array(1)), 'tags' => array('abc'))),
	'nesting' => array(100, 200), 'spotId' => 100, 'feature_id' => '100', 'other' => array('deep' => array('id' => 200, 'value' => 200)),
)));
$fc->remap($node, $map);
check('a key named id is rewritten, keeping number or text', $node->id === 900 && $node->samples[0]->id === '902' && $node->samples[1]->id === 900 && $node->other->deep->id === 901);
check('free text and other values stay', $node->name === '100' && $node->title === '200' && $node->notes === '100' && $node->modified_timestamp === 100 && $node->FeatID === '100'
	&& $node->samples[0]->label === '300' && $node->other->deep->value === 200, $node);
check('reference keys are rewritten', $node->image_basemap === '901' && $node->spotId === 900 && $node->feature_id === '900' && $node->nesting === array(900, 901), $node);
check('a tag: its id, its spots, nested tags', $node->tags[0]->id === 'new-uuid' && $node->tags[0]->spots === array(900, '900', 555) && $node->tags[0]->tags === array('new-uuid'), $node->tags);
check('a tag\'s features: spot keys and feature ids', json_encode($node->tags[0]->features) === '{"900":[902,777],"555":[1]}', json_encode($node->tags[0]->features));
$left = $fc->leftovers($node, $map, 'X');
check('leftovers names the text that still equals an old id, and nothing else', array_keys($left) == array('X.name', 'X.title', 'X.notes', 'X.modified_timestamp', 'X.FeatID', 'X.samples[].label', 'X.other.deep.value'), $left);

// ---------------------------------------------------------------------------
section('copy through the class');

$before = fieldcopy_fingerprint($fc, $OWNER, $P);
$holdBefore = holdings($OWNER);
$spineBefore = json_encode($db->get_results("select s.id, s.name, s.igsn, l.reference_id from strabosamples.samples s left join strabosamples.sample_subsystem_links l on l.sample_id = s.id and l.sample_userpkey = s.userpkey where s.userpkey = $OWNER order by s.id"));
$stages = array();
$r = $fc->copyProject($OWNER, $P, function ($stage, $done, $total) use (&$stages) { $stages[] = $stage; });
$NP = $r['project_id'];
check('the result counts', $r['datasets'] === 2 && $r['spots'] === 7 && $r['photos'] === 3 && $r['photo_files'] === 2 && $r['missing_files'] === 1, array_diff_key($r, array('map' => 1)));
check('the name is "Copy of ..."', $r['name'] === "Copy of O'Brien & Co <Field> 2026", $r['name']);
check('progress was told: read first, done last', $stages && $stages[0] === 'read' && end($stages) === 'done' && in_array('index', $stages, true), $stages);
check('every id is new: project, datasets, spots, photos, samples, tags', (function () use ($r, $P, $D1, $D2, $S1, $S2, $S3, $S4, $S5, $S6, $S7, $IMG1, $IMG2, $IMG3, $SMP1, $T1, $T2) {
	foreach (array($P, $D1, $D2, $S1, $S2, $S3, $S4, $S5, $S6, $S7, $IMG1, $IMG2, $IMG3, $SMP1, $T1, $T2) as $id) {
		if (!isset($r['map'][(string)$id]) || (string)$r['map'][(string)$id] === (string)$id) return false;
	}
	return count(array_unique(array_map('strval', $r['map']))) === count($r['map']);
})(), $r['map']);
check('feature and section ids that are nobody\'s id stay', !isset($r['map'][(string)$O2]) && !isset($r['map'][(string)$SECTION]));
check('a text tag id gets a new text id', preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string)$r['map'][$T2]) === 1, $r['map'][$T2]);
check('id_map holds the project and the datasets', $r['id_map'] == array((string)$P => $NP, (string)$D1 => $r['map'][(string)$D1], (string)$D2 => $r['map'][(string)$D2]), $r['id_map']);

$diff = fieldcopy_verify($db, $neodb, $fc, $OWNER, $P, $r);
check('PROOF: the copy equals the original in everything but ids', $diff === array(), $diff);
check('the original did not change', fieldcopy_fingerprint($fc, $OWNER, $P) === $before);
check('the original\'s samples in StraboSamples did not change', json_encode($db->get_results("select s.id, s.name, s.igsn, l.reference_id from strabosamples.samples s left join strabosamples.sample_subsystem_links l on l.sample_id = s.id and l.sample_userpkey = s.userpkey where s.userpkey = $OWNER and s.id in ('$SMP1', '$S4') order by s.id")) === $spineBefore);
check('the original\'s photo files are where they were', is_file("$ROOT/dbimages/" . $files[$IMG1]) && is_file("$ROOT/dbimages/" . $files[$IMG3]));

$m = function ($id) use ($r) { return $r['map'][(string)$id]; };
$copy = $fc->read($OWNER, $NP);
$cp = $copy['project'];
$spot = array();
foreach ($copy['datasets'] as $d) foreach ($d->spots as $f) $spot[(string)$f->properties->id] = $f->properties;
check('the copy has the same number of spots in each dataset', count($copy['datasets']) === 2 && count($spot) === 7);
$t1 = null; $t2 = null;
foreach ($cp->tags as $t) { if ((string)$t->id === (string)$m($T1)) $t1 = $t; if ((string)$t->id === (string)$m($T2)) $t2 = $t; }
check('tag 1 points at the copy\'s spots', $t1 && $t1->spots == array($m($S1), $m($S3)), $t1);
check('tag 1\'s features: the copy\'s spot, its coincident feature id and its sample', $t1 && json_encode($t1->features) === json_encode(array((string)$m($S1) => array($m($S1), $m($SMP1)), (string)$m($S4) => array($m($S4)))), json_encode($t1->features ?? null));
check('tag 2 (text id) points at the copy\'s spot and the copy\'s tag', $t2 && $t2->spots == array($m($S2)) && $t2->tags == array((string)$m($T1)), $t2);
check('the relationship points at the copy\'s spots and tag', $cp->relationships[0]->a->spots == array($m($S1)) && $cp->relationships[0]->b->spots == array($m($S2)) && $cp->relationships[0]->b->tags == array($m($T2)), $cp->relationships);
check('the report points at the copy\'s spots and tag', $cp->reports[0]->spots == array($m($S1), $m($S7)) && $cp->reports[0]->tags == array($m($T1)), $cp->reports);
check('the copy is private; other preferences stay', empty($cp->preferences->public) && $cp->preferences->spot_prefix === 'OB' && $cp->preferences->starting_number_for_spot === 8, $cp->preferences);
check('project text naming a spot id is not touched', $cp->description->notes === "Spot $S1 is the type locality");
$c1 = $spot[(string)$m($S1)];
check('a spot named after its id keeps its name; notes and imported values too', $c1->name === (string)$S1 && $c1->notes === "see also $S2" && $c1->FeatID === (string)$S1, $c1);
check('a feature whose id was the spot\'s id follows the spot', $c1->orientation_data[0]->id === $m($S1) && $c1->orientation_data[0]->associated_orientation[0]->id === $O2, $c1->orientation_data);
check('the inline sample has an id of its own; the entry for the sample spot follows that spot', $c1->samples[0]->id === $m($SMP1) && $c1->samples[0]->sample_id_name === 'OB-1' && $c1->samples[1]->id === $m($S4), $c1->samples);
check('a photo title that was the id as text stays', (function () use ($c1, $m, $IMG1) { foreach ($c1->images as $i) if ($i->id === $m($IMG1)) return $i->title === (string)$IMG1; return false; })(), $c1->images);
$c2 = $spot[(string)$m($S2)];
check('the spot drawn on a photo names the copy\'s photo; nesting names the copy\'s spot', $c2->image_basemap === $m($IMG1) && $c2->nesting == array($m($S1)), $c2);
$c4 = $spot[(string)$m($S4)];
check('the sample spot: spot id = sample id, still a sample spot, link to StraboSamples not carried', $c4->isSample == 1 && $c4->samples[0]->id === $m($S4) && !isset($c4->samples[0]->strabosamples_id), $c4);
$c3 = $spot[(string)$m($S3)];
check('the strat section keeps its section id; its overlay names the copy\'s photo', $c3->sed->strat_section->strat_section_id === $SECTION && $c3->sed->strat_section->images[0]->id === $m($IMG3) && $c3->sed->strat_section->images[0]->image_scale === 1.5, $c3->sed);
check('the interval stays in the section', $spot[(string)$m($S5)]->strat_section_id === $SECTION);
check('a spot drawn on a photo of the other dataset names the copy\'s photo', $spot[(string)$m($S6)]->image_basemap === $m($IMG1));
check('values that only look like ids stay (viewed_timestamp)', $spot[(string)$m($S7)]->viewed_timestamp === $S1, $spot[(string)$m($S7)]);

$wkt = function ($id) use ($neodb, $OWNER) { return (string)$neodb->get_var("match (s:Spot) where s.id = $id and s.userpkey = $OWNER return s.wkt"); };
check('on the map, the spot drawn on a photo sits where the photo\'s spot is', $wkt($m($S2)) === $wkt($m($S1)) && $wkt($m($S2)) === $wkt($S2) && strpos($wkt($m($S2)), 'POINT') === 0, $wkt($m($S2)));
check('each copied spot sits where its original sits', $wkt($m($S6)) === $wkt($S6) && $wkt($m($S3)) === $wkt($S3) && $wkt($m($S7)) === $wkt($S7));
check('the dataset made from a shapefile is still one', (string)$neodb->get_var("match (d:Dataset) where d.id = " . $m($D2) . " and d.userpkey = $OWNER return d.datasettype") === 'shapefile'
	&& (string)$neodb->get_var("match (d:Dataset) where d.id = " . $m($D1) . " and d.userpkey = $OWNER return d.datasettype") === 'app');
check('one photo record per photo, each on its spot', (int)$neodb->get_var("match (i:Image) where i.userpkey = $OWNER and i.id in [" . $m($IMG1) . "," . $m($IMG2) . "," . $m($IMG3) . "] return count(i)") === 3
	&& (int)$neodb->get_var("match (s:Spot)-[:HAS_IMAGE]->(i:Image) where i.userpkey = $OWNER and i.id = " . $m($IMG1) . " and s.id = " . $m($S1) . " return count(i)") === 1);
$f1 = (string)$neodb->get_var("match (i:Image) where i.userpkey = $OWNER and i.id = " . $m($IMG1) . " return i.filename");
check('the photo file is a second file with the same bytes and the same original name', $f1 !== '' && $f1 !== $files[$IMG1] && sha1_file("$ROOT/dbimages/$f1") === sha1_file("$ROOT/dbimages/" . $files[$IMG1])
	&& (string)$neodb->get_var("match (i:Image) where i.userpkey = $OWNER and i.id = " . $m($IMG1) . " return i.origfilename") === "IMG_$IMG1.jpg", $f1);
check('the photo never uploaded has a record without a file', (string)$neodb->get_var("match (i:Image) where i.userpkey = $OWNER and i.id = " . $m($IMG2) . " return i.filename") === '');
check('the copy belongs to the account (project, datasets, spots)', $fc->ownsProject($OWNER, $NP)
	&& (int)$neodb->get_var("match (u:User)-[:HAS_PROJECT]->(p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot) where u.userpkey = $OWNER and p.id = $NP and d.userpkey = $OWNER and s.userpkey = $OWNER and d.created_by = $OWNER return count(distinct s)") === 7);
check('the copy has no collaborators and no saved versions', (int)$db->get_var("select count(*) from collaborators where strabo_project_id = '$NP'") === 0
	&& (int)$db->get_var("select count(*) from versions where projectid = '$NP'") === 0);

// StraboSamples
$rows = $db->get_results("select s.id, s.name, s.igsn, l.reference_id, l.reference_metadata->>'project_id' as pid from strabosamples.samples s join strabosamples.sample_subsystem_links l on l.sample_id = s.id and l.sample_userpkey = s.userpkey and l.subsystem = 'field' where s.userpkey = $OWNER order by s.name, s.id");
$by = array(); foreach ($rows as $row) $by[(string)$row->id] = $row;
check('StraboSamples: four samples now, two of the original and two of the copy', count($by) === 4, array_keys($by));
check('StraboSamples: the copy\'s inline sample is its own, on the copy\'s spot and project', isset($by[(string)$m($SMP1)]) && $by[(string)$m($SMP1)]->name === 'OB-1' && $by[(string)$m($SMP1)]->igsn === 'IEFCT0001'
	&& $by[(string)$m($SMP1)]->reference_id === (string)$m($S1) && $by[(string)$m($SMP1)]->pid === (string)$NP, $by[(string)$m($SMP1)] ?? null);
check('StraboSamples: the copy\'s sample spot is its own', isset($by[(string)$m($S4)]) && $by[(string)$m($S4)]->name === 'OB-2' && $by[(string)$m($S4)]->reference_id === (string)$m($S4));
check('StraboSamples: the original\'s samples still belong to the original\'s spots', $by[(string)$SMP1]->reference_id === (string)$S1 && $by[(string)$S4]->reference_id === (string)$S4 && $by[(string)$SMP1]->pid === (string)$P);

// the PG mirror and search
check('the copy is in the PG mirror with its datasets', (int)$db->get_var("select count(*) from project p join dataset d on d.project_pkey = p.project_pkey where p.user_pkey = $OWNER and p.strabo_project_id = '$NP'") === 2);
echo "  search rows: original " . (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey = $OWNER and project_id = '$P'") . ", copy " . (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey = $OWNER and project_id = '$NP'") . "\n";
check('the copy is in the search index, as many rows as the original', (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey = $OWNER and project_id = '$NP'") === (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey = $OWNER and project_id = '$P'")
	&& (int)$db->get_var("select count(*) from strabosearch.item_hit where project_userpkey = $OWNER and project_id = '$NP'") > 0);

// the app's way in
$ch = curl_init("$BASE/db/project/$NP");
curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => $FIX[$OWNER] . ':fixture-pw', CURLOPT_TIMEOUT => 60));
$api = json_decode((string)curl_exec($ch), true);
check('the app can download the copy (GET /db/project)', is_array($api) && ($api['description']['project_name'] ?? '') === "Copy of O'Brien & Co <Field> 2026" && count($api['tags'] ?? array()) === 2, $api);
$ch = curl_init("$BASE/db/datasetSpots/" . $m($D1));
curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => $FIX[$OWNER] . ':fixture-pw', CURLOPT_TIMEOUT => 60));
$api = json_decode((string)curl_exec($ch), true);
check('the app can download the copy\'s spots (GET /db/datasetSpots)', is_array($api) && count($api['features'] ?? array()) === 3, is_array($api) ? array_keys($api) : $api);
$ch = curl_init("$BASE/db/image/" . $m($IMG1));
curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => $FIX[$OWNER] . ':fixture-pw', CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => true));
$bytes = (string)curl_exec($ch);
check('the app can download the copy\'s photo (GET /db/image)', sha1($bytes) === sha1_file("$ROOT/dbimages/" . $files[$IMG1]), strlen($bytes) . ' bytes, HTTP ' . curl_getinfo($ch, CURLINFO_HTTP_CODE));

// a copy of the copy, and a second copy of the original
$r2 = $fc->copyProject($OWNER, $NP);
check('a copy of a copy is proven too', fieldcopy_verify($db, $neodb, $fc, $OWNER, $NP, $r2) === array() && $r2['name'] === "Copy of Copy of O'Brien & Co <Field> 2026");
$r3 = $fc->copyProject($OWNER, $P);
check('a second copy of the original shares no id with the first', fieldcopy_verify($db, $neodb, $fc, $OWNER, $P, $r3) === array()
	&& count(array_intersect(array_map('strval', $r3['map']), array_map('strval', $r['map']))) === 0);
check('who may copy: not another account, not a bad id', (function () use ($fc, $OTHER, $P) {
	try { $fc->copyProject($OTHER, $P); return false; } catch (\Throwable $e) { }
	try { $fc->copyProject($OTHER, "$P or 1=1"); return false; } catch (\Throwable $e) { }
	return true;
})());
check('nothing was made for the other account', array_sum(holdings($OTHER)) === 0, holdings($OTHER));

// ---------------------------------------------------------------------------
section('a copy that fails half way leaves nothing behind');

class BrokenCopy extends FieldCopy {
	public $after = 1; private $n = 0;
	protected function afterDataset($datasetId) { if (++$this->n >= $this->after) throw new Exception("made to fail"); }
}
$hold = holdings($OWNER); $nfiles = files_in_dbimages();
$versions = (int)$db->get_var("select count(*) from versions where userpkey = $OWNER");
$broken = new BrokenCopy($db, $neodb);
$threw = false;
try { $broken->copyProject($OWNER, $P); } catch (\Throwable $e) { $threw = $e->getMessage() === 'made to fail'; }
check('the failure is reported', $threw);
check('nothing is left in Neo4j, StraboSamples, search or the PG mirror', holdings($OWNER) === $hold, array('before' => $hold, 'after' => holdings($OWNER)));
check('no photo file is left', files_in_dbimages() === $nfiles);
check('no saved version is left', (int)$db->get_var("select count(*) from versions where userpkey = $OWNER") === $versions);
check('the original is still unchanged', fieldcopy_fingerprint($fc, $OWNER, $P) === $before);

// ---------------------------------------------------------------------------
section('the page and its background job');

list($code, $body) = web("/field_copy?p=$P", null);
check('signed out: sent to the login page', $code === 302 || strpos($body, 'login') !== false, $code);
list($code, $body) = web("/field_copy?p=$P", $sidO);
check('the asking page opens for the owner', $code === 200 && !noisy($body) && strpos($body, 'id="fc-ask"') !== false && strpos($body, 'id="fc-go"') !== false, $code);
check('it names the project (escaped) and what the copy holds', strpos($body, "O&#039;Brien &amp; Co &lt;Field&gt; 2026") !== false && preg_match('~2 datasets,\s+7 spots,\s+3 photos~', $body) === 1 && strpos($body, '<Field>') === false);
check('it says one photo was never uploaded', strpos($body, '1 photo has not been uploaded') !== false);
list($code, $body) = web("/field_copy?p=$P", $sidX);
check('another account: not found, no button', $code === 200 && strpos($body, 'id="fc-none"') !== false && strpos($body, 'id="fc-go"') === false && strpos($body, 'Brien') === false);
list($code, $body) = web("/field_copy?p=abc", $sidO);
check('a bad id: not found', $code === 200 && strpos($body, 'id="fc-none"') !== false && !noisy($body));
list($code, $body) = web("/field_copy", $sidO);
check('no id: not found', $code === 200 && strpos($body, 'id="fc-none"') !== false && !noisy($body));

$jobs = (int)$db->get_var("select count(*) from field_copy where user_pkey in ($OWNER, $OTHER)");
list($code, $body, $loc) = web("/field_copy", $sidO, array('p' => $P, 'csrf' => 'wrong'));
check('a post with a wrong token starts nothing', $loc === '' && strpos($body, 'id="fc-error-top"') !== false && (int)$db->get_var("select count(*) from field_copy where user_pkey in ($OWNER, $OTHER)") === $jobs);
list($code, $body, $loc) = web("/field_copy", $sidX, array('p' => $P, 'csrf' => $TOKEN));
check('a post by another account starts nothing', $loc === '' && strpos($body, 'id="fc-error-top"') !== false && (int)$db->get_var("select count(*) from field_copy where user_pkey in ($OWNER, $OTHER)") === $jobs, $body === '' ? $code : '');

list($code, $body, $loc) = web("/field_copy", $sidO, array('p' => $P, 'csrf' => $TOKEN));
check('the button starts a job and goes to its page', $code === 302 && preg_match('~^/field_copy\?job=(\d+)$~', $loc, $mm) === 1, array($code, $loc, preg_match('~id="fc-error-top"><p>(.*?)</p>~s', $body, $em) ? $em[1] : ''));
$job = (int)($mm[1] ?? 0);
list($code, $body) = web("/field_copy_status?job=$job", $sidX);
check('the job\'s status is not shown to another account', json_decode($body, true) === array('found' => false), $body);
list($code, $body) = web("/field_copy?job=$job", $sidX);
check('nor is its page', strpos($body, 'id="fc-none"') !== false);
$st = null;
for ($i = 0; $i < 120; $i++) {
	list($code, $body) = web("/field_copy_status?job=$job", $sidO);
	$st = json_decode($body, true);
	if (is_array($st) && in_array($st['state'] ?? '', array('done', 'failed'), true)) break;
	usleep(500000);
}
check('the background job finishes', is_array($st) && $st['state'] === 'done', $st);
check('the status tells the new name and the counts', ($st['new_name'] ?? '') === "Copy of O'Brien & Co <Field> 2026" && ($st['counts'] ?? null) == array('datasets' => 2, 'spots' => 7, 'photos' => 3, 'photo_files' => 2, 'missing_files' => 1), $st);
$JP = (string)($st['new_project_id'] ?? '');
check('the job\'s copy is in the account with its 7 spots', preg_match('/^\d+$/', $JP) === 1 && $fc->ownsProject($OWNER, $JP)
	&& (int)$neodb->get_var("match (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(s:Spot) where p.userpkey = $OWNER and p.id = $JP return count(distinct s)") === 7);
$row = $db->get_row("select * from field_copy where pkey = $job");
$resj = json_decode((string)$row->result, true);
check('the row records where the copy came from', $row->source_project_id === (string)$P && $row->new_project_id === $JP && $row->source_name === "O'Brien & Co <Field> 2026" && $row->status === 'done' && $row->finished_at != '');
check('the row keeps the project and dataset id map; nothing unexpected still names an old id', isset($resj['id_map'][(string)$P]) && count($resj['id_map']) === 3
	&& array_diff(array_keys($resj['leftovers']), array('PROJECT.description.notes', 'SPOT.name', 'SPOT.notes', 'SPOT.FeatID', 'SPOT.images[].title', 'SPOT.viewed_timestamp')) === array(), $resj);
check('the files written by the web server\'s job are readable copies', (function () use ($neodb, $OWNER, $JP, $ROOT) {
	$n = 0;
	foreach ($neodb->get_results("match (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(:Spot)-[:HAS_IMAGE]->(i:Image) where p.userpkey = $OWNER and p.id = $JP and i.filename <> '' return distinct i.filename as f, i.imagesha1 as h") as $r) {
		if (sha1_file("$ROOT/dbimages/" . $r->get('f')) !== (string)$r->get('h')) return false;
		$n++;
	}
	return $n === 2;
})());
list($code, $body) = web("/field_copy?job=$job", $sidO);
check('the job page opens and holds the finished state', $code === 200 && !noisy($body) && strpos($body, 'id="fc-done"') !== false && strpos($body, '"state":"done"') !== false);
list($code, $body) = web("/my_field_data", $sidO);
check('My Field Data lists the copies and offers Copy Project', $code === 200 && !noisy($body) && substr_count($body, '<option value="copy">Copy Project</option>') >= 2
	&& strpos($body, "Copy of O'Brien") !== false, $code);
check('My Field Data says where the job\'s copy came from', strpos($body, 'class="mfd-copy-note">Copied from O&#039;Brien &amp; Co &lt;Field&gt; 2026 on ' . date('Y-m-d')) !== false
	|| strpos($body, 'class="mfd-copy-note">Copied from O&#039;Brien &amp; Co &lt;Field&gt; 2026 on ' . gmdate('Y-m-d')) !== false);
list($code, $body) = web("/my_field_data", $sidX);
check('My Field Data of an account without projects is not disturbed', $code === 200 && !noisy($body) && strpos($body, 'mfd-copy-note">') === false);

// one copy at a time; a job that died
$db->query("insert into field_copy (user_pkey, kind, source_project_id, source_name, status, stage, heartbeat) values ($OWNER, 'project', '$P', 'x', 'running', 'spots', now())");
$busy = (int)$db->get_var("select max(pkey) from field_copy where user_pkey = $OWNER");
$started = FieldCopyJob::start($db, $neodb, $OWNER, $P);
check('a second copy is refused while one is being made', isset($started['error']) && (int)($started['job'] ?? 0) === $busy, $started);
list($code, $body) = web("/field_copy?p=$P", $sidO);
check('the asking page says so and offers no button', strpos($body, 'id="fc-busy"') !== false && strpos($body, 'id="fc-go"') === false);
$db->query("update field_copy set heartbeat = now() - interval '11 minutes' where pkey = $busy");
$v = FieldCopyJob::view(FieldCopyJob::get($db, $busy, $OWNER));
check('a job not heard from for ten minutes is shown as stopped', $v['state'] === 'failed' && strpos($v['error'], 'stopped before it finished') !== false, $v);
check('and no longer blocks a new copy', FieldCopyJob::activeFor($db, $OWNER) === null);
check('a job is run once only', FieldCopyJob::run($db, $neodb, $job) === false && FieldCopyJob::run($db, $neodb, $busy) === false);

// a job whose copy fails
$hold = holdings($OWNER);
$db->query("insert into field_copy (user_pkey, kind, source_project_id, source_name, status, stage, heartbeat) values ($OWNER, 'project', '$P', 'x', 'queued', 'read', now())");
$bad = (int)$db->get_var("select max(pkey) from field_copy where user_pkey = $OWNER");
$ok = FieldCopyJob::run($db, $neodb, $bad, new BrokenCopy($db, $neodb));
$v = FieldCopyJob::view(FieldCopyJob::get($db, $bad, $OWNER));
check('a failed job says so in words, without the error text', $ok === false && $v['state'] === 'failed' && strpos($v['error'], 'made to fail') === false && strpos($v['error'], 'Nothing was left behind') !== false, $v);
check('and left nothing behind', holdings($OWNER) === $hold);
$db->query("insert into field_copy (user_pkey, kind, source_project_id, source_name, status, stage, heartbeat) values ($OWNER, 'project', '99999999999999', 'gone', 'queued', 'read', now())");
$gone = (int)$db->get_var("select max(pkey) from field_copy where user_pkey = $OWNER");
check('a job for a project that is gone fails cleanly', FieldCopyJob::run($db, $neodb, $gone) === false && FieldCopyJob::view(FieldCopyJob::get($db, $gone, $OWNER))['state'] === 'failed');

// ---------------------------------------------------------------------------
section('removing a copy');

$hold = holdings($OWNER);
$copyFiles = array();
foreach ($neodb->get_results("match (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(:Spot)-[:HAS_IMAGE]->(i:Image) where p.userpkey = $OWNER and p.id = " . $r3['project_id'] . " and i.filename <> '' return distinct i.filename as f") as $row) $copyFiles[] = (string)$row->get('f');
$fc->removeProject(strabo($OWNER), $OWNER, $r3['project_id']);
$after = holdings($OWNER);
check('removeProject takes one copy out: its project, datasets, spots, photos, samples', $after['Project'] === $hold['Project'] - 1 && $after['Dataset'] === $hold['Dataset'] - 2 && $after['Spot'] === $hold['Spot'] - 7
	&& $after['Image'] === $hold['Image'] - 3 && $after['spine'] === $hold['spine'] - 2 && $after['pg_projects'] === $hold['pg_projects'] - 1, array($hold, $after));
check('the other copies and the original are untouched', fieldcopy_fingerprint($fc, $OWNER, $P) === $before && fieldcopy_verify($db, $neodb, $fc, $OWNER, $P, $r) === array());
foreach ($copyFiles as $f) @unlink("$ROOT/dbimages/$f");
// the site's own Delete Project on a copy
list($code, $body, $loc) = web("/delete_project?id=$JP", $sidO);
check('Delete Project on My Field Data removes a copy', !$fc->ownsProject($OWNER, $JP) && fieldcopy_fingerprint($fc, $OWNER, $P) === $before, array($code, $loc));

cleanup();
check('fixtures removed', (int)$db->get_var("select count(*) from users where email like 'fctest99%'") === 0 && array_sum(holdings($OWNER)) === 0 && (int)$db->get_var("select count(*) from field_copy where user_pkey in ($OWNER, $OTHER)") === 0);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
