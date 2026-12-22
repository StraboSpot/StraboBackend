<?php
/**
 * File: tests/fieldsync/concurrency_test.php
 * Description: Saves sent at the same moment with the same expected_modified_timestamp: exactly one
 *              may win. Then the time a save of many spots takes on each server given, to compare
 *              old and new code. Removes what it makes.
 *
 *   docker exec strabo-php php /srv/app/www/tests/fieldsync/concurrency_test.php [host to time ...]
 */
chdir(__DIR__ . '/../../');
require_once 'includes/config.inc.php'; require_once 'db.php'; require_once 'neodb.php';
require_once 'includes/UUID.php'; require_once 'includes/geophp/geoPHP.inc'; require_once 'db/strabospotclass.php';
$WHO = 'owner@test.strabospot.org';
$U = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1", array($WHO));
if (!$U) die("No test accounts.\n");
$strabo = new StraboSpot($neodb, $U, $db); $strabo->setuuid(new UUID());
$t0 = (int)(microtime(true) * 1000) - 3600000; $made = array(); $bad = 0;
function ids($n) { global $made; $b = ((int)(microtime(true) * 1000) - random_int(1, 900000000)) * 1000; $made[] = $b; return range($b, $b + $n); }
function handle($host, $path, $body) { global $WHO; $ch = curl_init("http://$host/db/$path");
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_USERPWD => "$WHO:testpass123", CURLOPT_HTTPHEADER => array('Content-Type: application/json'), CURLOPT_POSTFIELDS => json_encode($body))); return $ch; }
function together($reqs) { $m = curl_multi_init(); $hs = array(); foreach ($reqs as $r) { $h = handle('localhost', $r[0], $r[1]); curl_multi_add_handle($m, $h); $hs[] = $h; }
	do { curl_multi_exec($m, $on); curl_multi_select($m, 0.05); } while ($on);
	return array_map(function ($h) { return array(curl_getinfo($h, CURLINFO_HTTP_CODE), json_decode(curl_multi_getcontent($h))); }, $hs); }
function send($host, $path, $body) { $h = handle($host, $path, $body); $out = curl_exec($h); return array(curl_getinfo($h, CURLINFO_HTTP_CODE), json_decode($out)); }
function project($id, $ts, $more = array()) { return array('id' => $id, 'modified_timestamp' => $ts, 'description' => array('project_name' => 'Concurrency test')) + $more; }
function spot($id, $ts, $more = array()) { return array('type' => 'Feature', 'geometry' => array('type' => 'Point', 'coordinates' => array(-110.5, 40.5)), 'properties' => array('id' => $id, 'name' => "S$id", 'modified_timestamp' => $ts) + $more); }
function ds($id, $ts, $spots) { return array('id' => $id, 'name' => 'D', 'modified_timestamp' => $ts, 'spots' => array('type' => 'FeatureCollection', 'features' => $spots)); }
function check($l, $ok, $i = '') { global $bad; if (!$ok) $bad++; echo ($ok ? '  PASS  ' : '  FAIL  ') . $l . ($ok ? '' : '  ' . json_encode($i)) . "\n"; }
try {
	for ($round = 1; $round <= 4; $round++) {
		list($p, $d, $s) = ids(3);
		send('localhost', 'project', project($p, $t0));
		send('localhost', 'projectdatasetsspots', array('project' => project($p, $t0, array('datasets' => array(ds($d, $t0, array(spot($s, $t0))))))));
		$r = array(); for ($i = 1; $i <= 5; $i++) $r[] = array("project/$p", project($p, $t0 + $i, array('expected_modified_timestamp' => $t0)));
		$codes = array_count_values(array_column(together($r), 0));
		check("round $round: 5 project saves at once, one 201 and four 409", ($codes[201] ?? 0) === 1 && ($codes[409] ?? 0) === 4, $codes);
		$r = array(); for ($i = 1; $i <= 5; $i++) $r[] = array('projectdatasetsspots', array('project' => project($p, $t0, array('datasets' => array(ds($d, $t0, array(spot($s, $t0 + $i, array('expected_modified_timestamp' => $t0)))))))));
		$won = 0; foreach (together($r) as $x) { $ref = 0; foreach (($x[1]->refused ?? array()) as $y) if ($y->type === 'spot') $ref++; if (!$ref && $x[0] < 300) $won++; }
		check("round $round: 5 saves of one spot at once, one is taken", $won === 1, $won);
		$dt = (int)$neodb->get_var("MATCH (d:Dataset {id:$d}) RETURN d.modified_timestamp");
		$r = array(); for ($i = 1; $i <= 5; $i++) $r[] = array('dataset', array('id' => $d, 'name' => 'D', 'modified_timestamp' => $dt + $i, 'expected_modified_timestamp' => $dt));
		$won = 0; foreach (together($r) as $x) if (!empty($x[1]->modified_on_server)) $won++;
		check("round $round: 5 dataset saves at once, one is taken", $won === 1, $won);
		$n = (int)$neodb->get_var("MATCH (:Dataset {id:$d})-[r:HAS_SPOT]->(:Spot {id:$s}) RETURN count(r)");
		check("round $round: the spot is there once", $n === 1, $n);
	}
	foreach (array_slice($argv, 1) as $host) {
		$i = ids(250); $p = $i[0]; $d = $i[1]; $spots = array(); foreach (array_slice($i, 2, 200) as $k) $spots[] = spot($k, $t0);
		send($host, 'project', project($p, $t0)); $times = array();
		foreach (array(0, 10, 20) as $plus) { foreach ($spots as $k => $x) $spots[$k]['properties']['modified_timestamp'] = $t0 + $plus;
			$a = microtime(true); send($host, 'projectdatasetsspots', array('project' => project($p, $t0, array('datasets' => array(ds($d, $t0 + $plus, $spots)))))); $times[] = round(microtime(true) - $a, 2); }
		$one = array(); for ($k = 0; $k < 5; $k++) { $a = microtime(true); send($host, 'projectdatasetsspots', array('project' => project($p, $t0, array('datasets' => array(ds($d, $t0 + 30 + $k, array(spot($i[2], $t0 + 30 + $k))))))));  $one[] = round(microtime(true) - $a, 3); }
		sort($one); echo "$host: 200 spots new / again / again: " . implode(' / ', $times) . " s; one spot (median of 5): {$one[2]} s\n";
	}
} finally {
	foreach ($made as $b) { $strabo->deleteProject($b); $e = $b + 999;
		$neodb->query("MATCH (n:Spot) WHERE n.userpkey=$U AND n.id>=$b AND n.id<=$e DETACH DELETE n"); $neodb->query("MATCH (n:Dataset) WHERE n.userpkey=$U AND n.id>=$b AND n.id<=$e DETACH DELETE n");
		foreach (($db->get_results_prepared("SELECT uuid FROM versions WHERE projectid=$1 AND userpkey=$2", array((string)$b, $U)) ?: array()) as $v) @unlink('/srv/app/www/versions/' . $v->uuid);
		foreach (array('versions', 'verlog') as $t) $db->prepare_query("DELETE FROM $t WHERE projectid=$1 AND userpkey=$2", array((string)$b, $U)); }
}
echo $bad ? "$bad FAILED\n" : "ALL PASS\n"; exit($bad ? 1 : 0);
