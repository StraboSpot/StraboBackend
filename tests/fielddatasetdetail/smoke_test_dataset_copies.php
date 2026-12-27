<?php
/**
 * File: smoke_test_dataset_copies.php
 * Description: One dataset id can exist under several accounts (copied
 *              projects keep their ids). The dataset landing page must show
 *              one account's copy and never mix in another's.
 *              Read-only: fixtures are DISCOVERED from dev data.
 *
 *                docker exec strabo-php php /srv/app/www/tests/fielddatasetdetail/smoke_test_dataset_copies.php
 *
 * @package    StraboSpot Web Site
 */

chdir('/srv/app/www');
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'StraboFieldDatasetDetail/lib/DatasetCopy.php';

$PAGE = 'http://localhost/StraboFieldDatasetDetail/';
$failures = 0;
function check($label, $cond, $detail = '') {
	global $failures;
	echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($detail !== '' ? "  -- $detail" : '') . PHP_EOL;
	if (!$cond) $failures++;
}
function get($url) { return (string)@file_get_contents($url); }
function pageOwner($html) { return preg_match('/owner_pkey: (\d+),/', $html, $m) ? (int)$m[1] : 0; }
function feedIds($j) {
	$out = array();
	foreach ($j->features as $f) $out[] = (string)$f->properties->id;
	sort($out);
	return $out;
}
/** What the feed should hold for one owner's copy. */
function ownIds($neodb, $did, $o) {
	$out = array();
	$rows = $neodb->get_results("MATCH (d:Dataset)-[:HAS_SPOT]->(s:Spot) WHERE d.id = $did AND d.userpkey = $o AND s.userpkey = $o AND coalesce(s.geometrytype, '') <> 'wwwPoint' RETURN s.id AS id");
	foreach (($rows ?: array()) as $r) $out[] = (string)$r->value('id');
	sort($out);
	return $out;
}

// Ids with a public copy and another account's copy, both with spots.
$rows = $neodb->get_results("
	MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset)
	WITH d.id AS did, collect({o: p.userpkey, pub: toString(p.public) IN ['true','1']}) AS c
	WHERE size(c) > 1 AND any(x IN c WHERE x.pub)
	RETURN did, [x IN c WHERE x.pub | x.o] AS pubs, [x IN c WHERE NOT x.pub | x.o] AS privs
	ORDER BY size([x IN c WHERE NOT x.pub]) DESC LIMIT 12
");
$tested = 0; $private = 0;
foreach (($rows ?: array()) as $r) {
	$did = (int)$r->value('did');
	$pubs = array_map('intval', $r->value('pubs'));
	$privs = array_values(array_diff(array_map('intval', $r->value('privs')), $pubs));
	$owners = array_values(array_unique(array_merge($pubs, $privs)));
	if (count($owners) < 2) continue;
	$tested++;
	echo "dataset $did, public: " . implode(',', $pubs) . ', private: ' . implode(',', $privs) . PHP_EOL;

	$o = pageOwner(get("$PAGE?dataset_id=$did"));
	check('signed out, no owner in the link: a public copy', in_array($o, $pubs, true), "owner $o");
	$j = json_decode(get("{$PAGE}api/spots.php?dataset_id=$did"));
	check('feed without owner: the same copy as the page', $j && (int)$j->dataset->owner_pkey === $o);
	check('feed holds that copy\'s spots only', $j && feedIds($j) === ownIds($neodb, $did, $o), $j ? count($j->features) . ' spots' : 'no JSON');

	foreach ($owners as $w) {
		$j = json_decode(get("{$PAGE}api/spots.php?dataset_id=$did&owner=$w"));
		check("owner=$w: page and feed show that copy only", pageOwner(get("$PAGE?dataset_id=$did&owner=$w")) === $w
			&& $j && (int)$j->dataset->owner_pkey === $w && feedIds($j) === ownIds($neodb, $did, $w));
	}
	check('an owner without a copy is ignored', pageOwner(get("$PAGE?dataset_id=$did&owner=999999999")) === $o);
	check('an owner that is not a number is ignored', pageOwner(get("$PAGE?dataset_id=$did&owner=1%20OR%201=1")) === $o);
	if ($privs) {
		$private++;
		$c = DatasetCopy::find($neodb, $did, 0, $privs[0]);
		check('a signed-in viewer gets their own copy', $c['owner_pkey'] === $privs[0]);
		$c = DatasetCopy::find($neodb, $did, $pubs[0], $privs[0]);
		check('  unless the link names an owner', $c['owner_pkey'] === $pubs[0]);
	}
}
check('ids with several copies were tried', $tested > 0, "$tested");
check('one of them had a private copy', $private > 0, "$private");
check('an unknown dataset gives no copy', DatasetCopy::find($neodb, 999999999999999) === null);

echo $failures ? "$failures FAILURE(S)" . PHP_EOL : 'ALL CHECKS PASSED' . PHP_EOL;
exit($failures ? 1 : 0);
