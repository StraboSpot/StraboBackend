<?php
/**
 * File: sql_injection_test.php
 * Description: Nothing a visitor or an app sends becomes part of a database query (audit of 2026-12-31).
 *              Every probe is harmless: a small sum or a two second wait. When the database works it out,
 *              the value was run instead of stored.
 *                A. the older map and search pages, signed out
 *                B. the request log of /db/ and /jwtdb/
 *                C. ids and times sent to the StraboField API
 *                D. uploaded text on its way into the search copy in PostgreSQL
 *                E. the StraboExperimental API
 *              Real HTTP requests against this server; own accounts and project, removed again.
 *
 *   docker exec strabo-php php /srv/app/www/tests/security/sql_injection_test.php
 */
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
chdir('/srv/app/www');
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';

$pass = 0; $fail = 0;
function check($n, $c, $d = '') { global $pass, $fail; if ($c) $pass++; else $fail++; echo ($c ? '  PASS  ' : '  FAIL  ') . $n . ($c || $d === '' ? '' : '  [' . substr(preg_replace('/\s+/', ' ', (string)$d), 0, 220) . ']') . "\n"; }
function http($path, $o = array()) { $c = curl_init('http://localhost' . $path); curl_setopt_array($c, $o + array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40)); $t = microtime(true); $b = (string)curl_exec($c); $r = array(curl_getinfo($c, CURLINFO_HTTP_CODE), $b, json_decode($b), microtime(true) - $t); curl_close($c); return $r; }
function send($path, $auth, $body) { $o = $auth; $o[CURLOPT_HTTPHEADER] = array_merge($auth[CURLOPT_HTTPHEADER] ?? array(), array('Content-Type: application/json')); return http($path, $o + array(CURLOPT_POSTFIELDS => json_encode($body))); }
function user() {
	global $db; $e = 'sqltest-' . bin2hex(random_bytes(4)) . '@test.strabospot.org';
	$pk = (int)$db->get_var_prepared("WITH i AS (INSERT INTO users (firstname,lastname,password,hash,email,active,deleted) VALUES ('Sql','Test',crypt('Pw-sql-1',gen_salt('md5')),$1,$2,true,false) RETURNING pkey) SELECT pkey FROM i", array(bin2hex(random_bytes(10)), $e));
	if ($pk <= 0) { echo "no test account\n"; exit(1); }
	return array($pk, $e);
}
list($u, $mail) = user();
$neodb->query("CREATE (n:User:Strabo {userpkey: $u, email: '$mail'})");
$r = send('/jwtauth/login.php', array(), array('email' => $mail, 'password' => 'Pw-sql-1')); $tok = '';
foreach (array('access_token', 'accessToken', 'token') as $k) if (isset($r[2]->$k)) $tok = $r[2]->$k;
$apis = array('db' => array(CURLOPT_USERPWD => "$mail:Pw-sql-1"), 'jwtdb' => array(CURLOPT_HTTPHEADER => array("Authorization: Bearer $tok")));
$mark = 'SQ' . bin2hex(random_bytes(4));
try {
	check('fixture: account and token', $u > 0 && $tok !== '');
	echo "== A. map and search pages, signed out\n";
	$body = array(CURLOPT_POSTFIELDS => '{"params":[]}');
	foreach (array('doi', 'search', 'fieldland') as $d) {
		$r = http("/$d/interfacesearch.php?dsids=" . rawurlencode("3-1' and (select 1 from pg_sleep(2)) is not null and '1'='1"), $body);
		check("$d/interfacesearch: refused at once", $r[0] === 400 && $r[3] < 1.5, "$r[0] " . round($r[3], 1) . ' s');
		check("$d/interfacesearch: an ordinary request works", http("/$d/interfacesearch.php?dsids=3-1", $body)[0] === 200);
	}
	$bad = rawurlencode('1 or 1=2'); $n = 0;
	foreach (array('doi', 'search', 'fieldland', 'spotdetails') as $d) {
		foreach (array("geoJSON.php?datasetid=$bad", "newsearch.php?datasetid=$bad", "searchspotsjson.php?dsets=$bad&env=1,2,3,1", 'searchspotsjson.php?dsets=1&env=' . rawurlencode('1,2,3,1}) x'), 'geoJSON.php?datasetid[]=1') as $q) {
			$r = http("/$d/$q"); check("$d/$q: refused", $r[0] === 400, "$r[0] $r[1]");
		}
	}
	foreach (array('search/index.php?datasetid=', 'fieldland/index.php?datasetid=', 'doi/newsearchspotsjson.php?dsets=', 'search/newsearchspotsjson.php?dsets=', 'fieldland/newsearchspotsjson.php?dsets=', 'doi/searchspotsjsonb.php?dsets=', 'publicmaps/searchspotsjson.php?dsets=', 'publicmaps/searchspotsjsonb.php?dsets=', 'eratosthenes/searchspotsjson.php?dsets=') as $q) {
		$r = http("/$q$bad"); check("$q: refused", $r[0] === 400, "$r[0] $r[1]");
	}

	// The search filters of the four search pages: a value that waits must not wait, and an ordinary one must work.
	$wait = "x' or (select 1 from pg_sleep(2)) is not null or '1'='2";
	foreach (array('doi', 'search', 'fieldland', 'spotdetails') as $d) {
		foreach (array('minYear', 'maxYear', 'imageType', 'rockType', 'metFacies', 'keyword', 'owner', 'sampleID', 'tectonicProvince') as $type) {
			$ask = function ($v) use ($d, $type) { return http("/$d/interfacesearch.php" . ($d === 'spotdetails' ? '' : '?dsids=3-1'), array(CURLOPT_POSTFIELDS => json_encode(array('params' => array(array('qualifier' => 'and', 'constraints' => array(array('constraintType' => $type, 'constraintValue' => $v)))))))); };
			$r = $ask($type === 'owner' ? '0 or (select 1 from pg_sleep(2)) is not null' : $wait); $quiet = $ask('1');
			check("$d filter $type: the value is not run", $r[3] < 1.8 + $quiet[3], round($r[3], 1) . ' s, plain ' . round($quiet[3], 1) . ' s');
		}
	}
	foreach (array('owner' => 'owner=1', 'sampleID' => "O'Neil") as $type => $v) {
		$r = http('/spotdetails/interfacesearch.php', array(CURLOPT_POSTFIELDS => json_encode(array('params' => array(array('constraints' => array(array('constraintType' => $type, 'constraintValue' => $v))))))));
		check("spotdetails filter $type: answers", $r[0] === 200 && !preg_match('/Fatal|syntax error/', $r[1]), "$r[0] $r[1]");
	}

	echo "== B. request log\n";
	foreach ($apis as $api => $auth) {
		$m = $mark . $api . 'A'; $ua = "$m'||(6*7)||'";
		$r = http("/$api/myProjects", $auth + array(CURLOPT_USERAGENT => $ua));
		check("/$api/: the browser name is stored as sent", $r[0] === 200 && $db->get_var_prepared('SELECT user_agent FROM rawcache WHERE user_agent LIKE $1', array("$m%")) === $ua, $db->get_var_prepared('SELECT user_agent FROM rawcache WHERE user_agent LIKE $1', array("$m%")));
		$m = $mark . $api . 'B'; http("/$api/myProjects?$m'||(6*7)||'", $auth);
		check("/$api/: the address is stored as sent", (string)$db->get_var_prepared('SELECT request_uri FROM rawcache WHERE request_uri LIKE $1', array("%$m%")) === "/$api/myProjects?$m'||(6*7)||'", $db->get_var_prepared('SELECT request_uri FROM rawcache WHERE request_uri LIKE $1', array("%$m%")));
		$m = $mark . $api . 'C'; http("/$api/x$m'||(6*7)||'", $auth);
		check("/$api/: the part after /$api/ is stored as sent", $db->get_var_prepared('SELECT request FROM rawcache WHERE request LIKE $1', array("x$m%")) === "x$m'||(6*7)||'", $db->get_var_prepared('SELECT request FROM rawcache WHERE request LIKE $1', array("x$m%")));
	}

	echo "== C and D. StraboField API\n";
	$base = (int)(microtime(true) * 10000); $now = (int)(microtime(true) * 1000); $x = "||(6*7)||";
	foreach ($apis as $api => $auth) {
		$p = $base += 10; $d = $p + 1; $s = $p + 2; $i = $p + 3; $smp = $p + 4; $t = $p + 5; $q = "O'Neil '$x'";
		$r = send("/$api/project", $auth, array('id' => $p, 'date' => gmdate('c'), 'modified_timestamp' => $now, 'description' => array('project_name' => "P $q", 'notes' => "N $q"),
			'tags' => array(array('id' => $t, 'name' => "T $q", 'type' => 'geologic_unit', 'rock_type' => 'metamorphic', 'metamorphic_rock_types' => "gneiss'$x'", 'metamorphic_grade' => "g'$x'", 'spots' => array($s)))));
		check("/$api/: project saved", $r[0] < 300, "$r[0] $r[1]");
		send("/$api/dataset", $auth, array('id' => $d, 'name' => "D $q", 'date' => gmdate('c'), 'modified_timestamp' => $now));
		send("/$api/projectDatasets/$p", $auth, array('id' => $d));
		$r = send("/$api/datasetspots/$d", $auth, array('type' => 'FeatureCollection', 'features' => array(array('type' => 'Feature', 'geometry' => array('type' => 'Point', 'coordinates' => array(-95.2, 38.9)),
			'properties' => array('id' => $s, 'name' => "S $q", 'date' => gmdate('c'), 'time' => gmdate('c'), 'modified_timestamp' => $now, 'images' => array(array('id' => $i, 'title' => "I $q", 'image_type' => "photo'$x'")),
				'samples' => array(array('id' => $smp, 'label' => "L $q", 'material_type' => "rock'$x'")))))));
		check("/$api/: spot saved", $r[0] < 300, "$r[0] $r[1]");
		$one = function ($sql) use ($db, $s, $u) { return $db->get_var_prepared($sql, array((string)$s, $u)); };
		check("/$api/: the spot is in the search copy", (int)$one('SELECT count(*) FROM spot WHERE strabo_spot_id = $1 AND user_pkey = $2') === 1);
		foreach (array('image type' => array("photo'$x'", 'SELECT image_type FROM image JOIN spot USING (spot_pkey) WHERE strabo_spot_id = $1 AND spot.user_pkey = $2'),
			'rock type' => array("metamorphic:gneiss'$x'", 'SELECT strabo_rock_type FROM rock_type JOIN spot USING (spot_pkey) WHERE strabo_spot_id = $1 AND spot.user_pkey = $2'),
			'metamorphic grade' => array("g'$x'", 'SELECT metamorphic_facies FROM rock_type JOIN spot USING (spot_pkey) WHERE strabo_spot_id = $1 AND spot.user_pkey = $2')) as $n => list($want, $sql)) check("/$api/: $n is stored as sent", $one($sql) === $want, $one($sql));
		check("/$api/: the project name is stored as sent", $db->get_var_prepared('SELECT project_name FROM project WHERE strabo_project_id = $1 AND user_pkey = $2', array((string)$p, $u)) === "P $q");

		// An id of "0+123" finds 123 only when the database does the sum.
		foreach (array("dataset/0+$d", "feature/0+$s", "projectDatasets/0+$p", "project/0+$p", "datasetspots/0+$d") as $q2) { $r = http("/$api/$q2", $auth); check("/$api/$q2: not found, no database error", strpos($r[1], (string)$d) === false && strpos($r[1], (string)$s) === false && !preg_match('/Neo4j|Fatal|Exception|Warning/', $r[1]), "$r[0] $r[1]"); }
		foreach (array("dataset/$d", "feature/$s", "projectDatasets/$p", "project/$p", "datasetspots/$d") as $q2) { $r = http("/$api/$q2", $auth); check("/$api/$q2: the real id works", $r[0] === 200 && strpos($r[1], 'Error') === false, "$r[0] $r[1]"); }
		$mt = function ($label, $id) use ($neodb, $u) { return $neodb->get_var("MATCH (n:$label {id: $id, userpkey: $u}) RETURN n.modified_timestamp"); };
		send("/$api/projectTimestamp/$p", $auth, array('timestamp' => '0+42')); check("/$api/projectTimestamp: a sum is not worked out, the old time stays", (int)$mt('Project', $p) > 1000000000000, $mt('Project', $p));
		send("/$api/datasetTimestamp/$d", $auth, array('timestamp' => '0+42')); check("/$api/datasetTimestamp: a sum is not worked out, the old time stays", (int)$mt('Dataset', $d) > 1000000000000, $mt('Dataset', $d));
		send("/$api/projectTimestamp/$p", $auth, array('timestamp' => $now + 5)); check("/$api/projectTimestamp: a real time is saved", (int)$mt('Project', $p) === $now + 5, $mt('Project', $p));
		send("/$api/datasetTimestamp/$d", $auth, array('timestamp' => $now + 6)); check("/$api/datasetTimestamp: a real time is saved", (int)$mt('Dataset', $d) === $now + 6, $mt('Dataset', $d));
		$d2 = $p + 6; send("/$api/dataset", $auth, array('id' => $d2, 'name' => 'Second', 'date' => gmdate('c'), 'modified_timestamp' => $now)); send("/$api/projectDatasets/$p", $auth, array('id' => $d2));
		send("/$api/moveSpotToDataset", $auth, array('spot_id' => $s, 'dataset_id' => $d2, 'modified_timestamp' => '0+42')); check("/$api/moveSpotToDataset: a sum is not worked out, the old time stays", (int)$mt('Spot', $s) > 1000000000000, $mt('Spot', $s));
		$r = send("/$api/moveSpotToDataset", $auth, array('spot_id' => $s, 'dataset_id' => $d, 'modified_timestamp' => $now + 7)); check("/$api/moveSpotToDataset: a real move works", (int)$mt('Spot', $s) === $now + 7 && (int)$neodb->get_var("MATCH (d:Dataset)-[:HAS_SPOT]->(s:Spot {id: $s, userpkey: $u}) RETURN d.id") === $d, "$r[0] $r[1]");
	}

	echo "== E. StraboExperimental API\n";
	$r = http('/expdb/facility/' . rawurlencode("x' or '1'='1"), $apis['db']);
	check('expdb/facility: no facility for an invented id', strpos($r[1], 'not found') !== false, "$r[0] $r[1]");
} finally {
	foreach ($db->get_results_prepared('SELECT uuid FROM versions WHERE userpkey = $1', array($u)) ?: array() as $v) if (preg_match('/^[0-9a-f-]{36}$/i', $v->uuid)) @unlink("/srv/app/www/versions/$v->uuid");
	$neodb->query("MATCH (n {userpkey: $u}) DETACH DELETE n");
	$db->prepare_query('DELETE FROM rawcache WHERE username = $1 OR user_agent LIKE $2 OR request_uri LIKE $2', array($mail, "%$mark%"));
	foreach (array('strabosearch.image_hit' => 'image_userpkey', 'strabosearch.item_hit' => 'item_userpkey', 'strabosamples.samples' => 'userpkey', 'project' => 'user_pkey', 'dataset' => 'user_pkey', 'versions' => 'userpkey', 'verlog' => 'userpkey', 'refresh_tokens' => 'userpkey', 'up_down_stats' => 'userpkey', 'users' => 'pkey') as $t => $c) $db->prepare_query("DELETE FROM $t WHERE $c = $1", array($u));
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
