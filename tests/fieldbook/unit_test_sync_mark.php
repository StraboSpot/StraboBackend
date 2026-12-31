<?php
/**
 * File: tests/fieldbook/unit_test_sync_mark.php
 * Description: StraboField's sync mark (key `rev` on spots, tags, memos and datasets) stays out of
 *              downloads and the Field Book, and stays in what the app downloads (2026-12-28, Jason's
 *              Field Book had "Rev" sections).
 *              Run: docker exec strabo-php php /srv/app/www/tests/fieldbook/unit_test_sync_mark.php
 */
chdir(dirname(__DIR__, 2)); $_SERVER['DOCUMENT_ROOT'] = getcwd(); error_reporting(E_ERROR);
require 'includes/config.inc.php'; require 'db.php'; require 'neodb.php'; include_once 'includes/geophp/geoPHP.inc'; include_once 'includes/UUID.php';
require_once 'db/strabospotclass.php'; require_once 'includes/fieldbook/Fieldbook.php';
$fail = 0; $n = 0;
function check($what, $ok, $more = '') { global $fail, $n; $n++; if (!$ok) $fail++; echo $ok ? '  PASS  ' : '  FAIL  ', $what, $ok ? '' : ' ' . json_encode($more), "\n"; }
$s = new StraboSpot($neodb, 3, $db);

// As in a real book
foreach (array('23pby7oh:14+8u3g1jfw:2@/f1c43b01090be4a7', '23pby7oh:24+6wchvmas:8+8u3g1jfw:24@8u3g1jfw:19/d03f4bae67479e60', '23pby7oh:5@23pby7oh:3/1f7f0fe27f7b944c') as $m) {
	check("taken off: $m", $s->withoutSyncMark(array('id' => 1, 'rev' => $m, 'name' => 'a')) === array('id' => 1, 'name' => 'a'));
}
$t = (object)array('name' => 'Unit A', 'rev' => '23pby7oh:5@23pby7oh:3/1f7f0fe27f7b944c'); $u = $s->withoutSyncMark($t);
check('a tag loses it, and the tag it was read from keeps it', !isset($u->rev) && $u->name === 'Unit A' && isset($t->rev));
foreach (array('B', 'Rev. 2: checked', '', 3, null) as $v) check('something else called rev is kept: ' . json_encode($v), $s->withoutSyncMark(array('rev' => $v)) === array('rev' => $v));
check('without one nothing changes', $s->withoutSyncMark(array('name' => 'a')) === array('name' => 'a'));

$mark = '23pby7oh:14+8u3g1jfw:2@/f1c43b01090be4a7';
check('Field Book: no family of a spot from it', FieldbookProps::families(array('id' => 1, 'rev' => $mark)) === array());
$tags = FieldbookModel::projectTags(array((object)array('id' => 5, 'name' => 'T', 'type' => 'concept', 'rev' => $mark)), array(), array());
check('Field Book: no row of a tag from it', $tags[0]['rows'] === array(), $tags);
$memos = FieldbookModel::memos(array('reports' => array((object)array('id' => 6, 'subject' => 'M', 'rev' => $mark))), array(), array(), array());
check('Field Book: no row of a memo from it', strpos(json_encode($memos), $mark) === false && strpos(json_encode($memos), '"Rev"') === false, $memos);

// A spot of its own on the dev server: the download is clean, what the app gets is not
if (gethostname() && stripos((string)getenv('HOSTNAME'), 'prod') === false) {
	$u = 999999901; $ds = 17999999999901; $sp = 17999999999902; $p = 17999999999900;
	$clean = function () use ($neodb, $u) { $neodb->query("MATCH (x) WHERE x.userpkey = $u AND (x:Project OR x:Dataset OR x:Spot) DETACH DELETE x"); };
	$clean();
	$neodb->query("CREATE (:Project {id: $p, userpkey: $u, desc_project_name: 'mark', json_tags: '" . json_encode(array(array('id' => 7, 'name' => 'T', 'type' => 'concept', 'rev' => $mark, 'spots' => array($sp))), JSON_UNESCAPED_SLASHES) . "'})-[:HAS_DATASET]->(d:Dataset {id: $ds, userpkey: $u, name: 'mark'})-[:HAS_SPOT]->(:Spot {id: $sp, userpkey: $u, name: 'mark', rev: '$mark', wkt: 'POINT(-105 38)', origwkt: 'POINT(-105 38)', geometrytype: 'Point'})");
	$me = new StraboSpot($neodb, $u, $db);
	$d = $me->getDatasetSpotsSearch(null, array('dsids' => (string)$ds, 'userpkey' => $u, 'type' => 'doi'));
	check('a download has the spot, without the mark', count($d['features']) === 1 && $d['features'][0]['properties']['name'] === 'mark' && !isset($d['features'][0]['properties']['rev']), $d);
	$a = $me->getDatasetSpots($ds);
	check('the app still gets the mark', strpos(json_encode($a), str_replace('/', '\\/', $mark)) !== false, $a);
	$pr = json_decode(json_encode($me->getProject($p)), true);
	check('the app still gets the mark of a tag', ($pr['tags'][0]['rev'] ?? '') === $mark, $pr);
	// The landing pages (/fpl, dataset detail), as the browser asks for them (Jason saw "Rev" there 12-31)
	$raw = (string)file_get_contents("http://localhost/StraboFieldDatasetDetail/api/spots.php?dataset_id=$ds&owner=$u"); $l = json_decode($raw, true);
	$lp = $l['features'][0]['properties'] ?? array();
	check('the landing page has the spot and its tag', ($lp['name'] ?? '') === 'mark' && ($lp['tags'][0]['name'] ?? '') === 'T' && !isset($lp['tags'][0]['spots']), $raw);
	check('without the mark on either', $lp && !isset($lp['rev']) && !isset($lp['tags'][0]['rev']), $raw);
	$clean();
}
echo $fail ? "\n$fail of $n FAILED\n" : "\nALL PASS ($n)\n"; exit($fail ? 1 : 0);
