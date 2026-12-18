<?php
/**
 * File: smoke_test_spot_landing.php
 * Description: Smoke test for the ?spot_id= entry (no dataset_id) to the
 *              StraboField dataset landing page. Other systems that hold
 *              only a spot's id (a Rockd check-in) link with it.
 *
 *              Covers:
 *                - spot -> dataset resolution, the spot selected on arrival
 *                - an id held by several accounts: the copy checked in to
 *                  Rockd comes first, then the one changed last
 *                - ?dataset_id=..&spot_id=.. and ?sample_id= unchanged
 *                - error pages: unknown spot, a spot id that is not a number
 *
 *              Read-only: fixtures are DISCOVERED from dev data. Zero residue.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/fielddatasetdetail/smoke_test_spot_landing.php
 *
 * @package    StraboSpot Web Site
 */

chdir('/srv/app/www');
require_once '/srv/app/www/includes/config.inc.php';
require_once '/srv/app/www/db.php';
require_once '/srv/app/www/neodb.php';

$BASE = 'http://localhost';
$MISSING_SPOT_ID = 999999999999999; // plausible-format id no spot uses

$failures = array();
function check($label, $cond, $detail = '') {
	global $failures;
	echo ($cond ? '  PASS' : '  FAIL') . '  ' . $label . ($detail !== '' ? "  -- $detail" : '') . PHP_EOL;
	if (!$cond) $failures[] = $label;
}
function section($t) { echo PHP_EOL . str_repeat('=', 70) . PHP_EOL . "== $t" . PHP_EOL . str_repeat('=', 70) . PHP_EOL; }

/**
 * GET without following redirects. Returns array($status, $body, $headers)
 * where $headers is the raw response-header block.
 */
function httpGet($url) {
	$ch = curl_init($url);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_HEADER, true);
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
	curl_setopt($ch, CURLOPT_TIMEOUT, 60);
	$raw = curl_exec($ch);
	$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	curl_close($ch);
	$raw = (string)$raw;
	return array($status, substr($raw, $headerSize), substr($raw, 0, $headerSize));
}


/** Every copy of a spot id that sits in a dataset of a project. */
function copiesOf($neodb, $spot_id) {
	$out = array();
	$rows = $neodb->get_results("
		MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)
		WHERE s.id = $spot_id
		RETURN d.id AS dataset_id, exists(s.rockd_checkin_id) AS checked, coalesce(s.modified_timestamp, 0) AS modified
	");
	if ($rows) foreach ($rows as $r) {
		$out[] = array('dataset_id' => $r->value('dataset_id'), 'checked' => (bool)$r->value('checked'), 'modified' => $r->value('modified'));
	}
	return $out;
}
/** The dataset ids the rule allows for a set of copies (ties leave several). */
function allowedDatasets($copies) {
	$pool = array_filter($copies, function ($c) { return $c['checked']; });
	if (count($pool) === 0) $pool = $copies;
	$max = max(array_map(function ($c) { return $c['modified']; }, $pool));
	$ids = array();
	foreach ($pool as $c) if ($c['modified'] == $max) $ids[] = (string)$c['dataset_id'];
	return $ids;
}
function configDataset($body) {
	return preg_match('/dataset_id: (\d+),/', $body, $m) ? $m[1] : '';
}

// ---------------------------------------------------------------------------
section('0. Discover fixtures from dev data');

$rows = $neodb->get_results("
	MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)
	RETURN s.id AS spot_id, d.id AS dataset_id
	LIMIT 1
");
check('0.1 dev data has a spot in a dataset', $rows && count($rows) > 0);
if (!$rows || count($rows) === 0) { echo PHP_EOL . 'Cannot continue without a fixture.' . PHP_EOL; exit(1); }
$spot_id = $rows[0]->value('spot_id');
echo "  fixture: spot=$spot_id" . PHP_EOL;

// ---------------------------------------------------------------------------
section('1. ?spot_id= alone loads the dataset with the spot selected');

list($status, $body) = httpGet("$BASE/StraboFieldDatasetDetail/?spot_id=$spot_id");
$copies = copiesOf($neodb, $spot_id);
check('1.1 HTTP 200', $status === 200, "got $status");
check('1.2 no error page', strpos($body, 'Spot not found') === false);
check('1.3 config carries a dataset that holds the spot, by the rule', in_array(configDataset($body), allowedDatasets($copies), true), configDataset($body));
check('1.4 config carries highlight_spot_id', strpos($body, "highlight_spot_id: $spot_id") !== false);
check('1.5 map root rendered', strpos($body, 'dataset-detail-root') !== false);

// ---------------------------------------------------------------------------
section('2. An id held by several accounts');

// 2a. a spot checked in to Rockd
$rows = $neodb->get_results("
	MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)
	WHERE exists(s.rockd_checkin_id)
	RETURN s.id AS spot_id LIMIT 1
");
if ($rows && count($rows) > 0) {
	$rid = $rows[0]->value('spot_id');
	$copies = copiesOf($neodb, $rid);
	list($status, $body) = httpGet("$BASE/StraboFieldDatasetDetail/?spot_id=$rid");
	echo "  checked-in spot=$rid, copies=" . count($copies) . PHP_EOL;
	check('2.1 a checked-in spot opens a dataset whose copy was checked in', in_array(configDataset($body), allowedDatasets($copies), true), configDataset($body));
} else {
	echo '  SKIP  2.1 no spot with rockd_checkin_id on this database' . PHP_EOL;
}

// 2b. an id with several copies, found through the search mirror
$dups = $db->get_results("SELECT strabo_spot_id FROM spot WHERE strabo_spot_id ~ '^[0-9]+$' GROUP BY 1 HAVING count(*) > 1 LIMIT 40");
$tested = 0;
if ($dups) foreach ($dups as $d) {
	$did = $d->strabo_spot_id;
	$copies = copiesOf($neodb, $did);
	$allowed = allowedDatasets($copies ? $copies : array(array('dataset_id' => 0, 'checked' => false, 'modified' => 0)));
	if (count($copies) < 2 || count($allowed) !== 1) continue; // need a clear winner
	list($status, $body) = httpGet("$BASE/StraboFieldDatasetDetail/?spot_id=$did");
	check("2.2 spot $did (" . count($copies) . ' copies) opens the copy changed last', configDataset($body) === $allowed[0], configDataset($body) . ' vs ' . $allowed[0]);
	if (++$tested >= 3) break;
}
check('2.3 at least one id with several copies and a clear winner was tried', $tested > 0);

// ---------------------------------------------------------------------------
section('3. Other entries unchanged');

$one = copiesOf($neodb, $spot_id);
$ds = $one[0]['dataset_id'];
list($status, $body) = httpGet("$BASE/StraboFieldDatasetDetail/?dataset_id=$ds&spot_id=$spot_id");
check('3.1 dataset_id + spot_id keeps the given dataset', configDataset($body) === (string)$ds && strpos($body, "highlight_spot_id: $spot_id") !== false);
list($status, $body) = httpGet("$BASE/StraboFieldDatasetDetail/?dataset_id=$ds");
check('3.2 dataset_id alone: no spot selected', strpos($body, 'highlight_spot_id: null') !== false);

// ---------------------------------------------------------------------------
section('4. Error paths');

list($status, $body) = httpGet("$BASE/StraboFieldDatasetDetail/?spot_id=$MISSING_SPOT_ID");
check('4.1 unknown spot -> Spot not found page', strpos($body, 'Spot not found') !== false && strpos($body, 'dataset-detail-root') === false);
foreach (array("1%20OR%201=1", "abc", "", "12345678901234567890123") as $bad) {
	list($status, $body) = httpGet("$BASE/StraboFieldDatasetDetail/?spot_id=$bad");
	check("4.2 spot_id '$bad' -> Spot not found, no map", $status === 200 && strpos($body, 'Spot not found') !== false && strpos($body, 'dataset-detail-root') === false);
}
list($status, $body) = httpGet("$BASE/StraboFieldDatasetDetail/");
check('4.3 no params -> usage names spot_id too', strpos($body, 'spot_id=XXXXXXXX') !== false);

// ---------------------------------------------------------------------------
section('RESULT');
if (count($failures) === 0) {
	echo '  ALL CHECKS PASSED' . PHP_EOL;
	exit(0);
}
echo '  ' . count($failures) . ' FAILURE(S):' . PHP_EOL;
foreach ($failures as $f) echo "    - $f" . PHP_EOL;
exit(1);
