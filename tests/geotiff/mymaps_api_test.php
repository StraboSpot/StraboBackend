<?php
/**
 * File: tests/geotiff/mymaps_api_test.php
 * Description: Suite for GET /db/myMaps and GET /db/myMaps/{id} (db/controllers/MyMapsController.php):
 *              an account lists its own My Maps only, newest first, with bbox and deepest useful
 *              zoom; one map by id answers for any map that exists; nothing but GET is taken.
 *
 *              Fixture users 94861 and 94862 and maps with ids starting "mymapsapitest";
 *              everything the suite makes is removed again. No GeoTIFF files are needed (the
 *              bbox falls back to the extent saved at upload).
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/geotiff/mymaps_api_test.php
 *
 * @package    StraboSpot Tests
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';

$A = 94861; $B = 94862;
$FIX = array($A => 'mymapsapitest-a@example.org', $B => 'mymapsapitest-b@example.org');
$BASE = 'http://localhost';

$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 700) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }
function cleanup() {
	global $db, $FIX;
	$in = implode(',', array_keys($FIX));
	$db->query("delete from geotiffs where hash like 'mymapsapitest%'");
	$db->query("delete from users where pkey in ($in)");
}
function api($method, $path, $email, $pw = 'fixture-pw') {
	global $BASE;
	$ch = curl_init("$BASE/db/$path");
	$opts = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 60);
	if ($email !== null) $opts[CURLOPT_USERPWD] = "$email:$pw";
	if ($method === 'POST') { $opts[CURLOPT_HTTPHEADER] = array('Content-Type: application/json'); $opts[CURLOPT_POSTFIELDS] = '{}'; }
	curl_setopt_array($ch, $opts);
	$body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	return array($code, json_decode((string)$body, true), (string)$body);
}
/** gdalinfo text as geotiffs.gdalinfo holds it, for a map with these corners and this many pixels. */
function gdalinfo_text($w, $s, $e, $n, $px = 100) {
	$dms = function ($v, $pos, $neg) {
		$h = $v < 0 ? $neg : $pos; $v = abs($v);
		$d = floor($v); $m = floor(($v - $d) * 60); $sec = ($v - $d - $m / 60) * 3600;
		return sprintf("%3dd%2d'%5.2f\"%s", $d, $m, $sec, $h);
	};
	$corner = function ($label, $x, $y) use ($dms) {
		return sprintf("%-11s (%12.7f,%12.7f) (%s, %s)", $label, $x, $y, $dms($x, 'E', 'W'), $dms($y, 'N', 'S'));
	};
	return "Driver: GTiff/GeoTIFF\nSize is $px, $px\nCorner Coordinates:\n" . $corner('Upper Left', $w, $n) . "\n" . $corner('Lower Left', $w, $s) . "\n"
		. $corner('Upper Right', $e, $n) . "\n" . $corner('Lower Right', $e, $s) . "\n" . $corner('Center', ($w + $e) / 2, ($s + $n) / 2) . "\nBand 1 Block=100x1 Type=Byte\n";
}

cleanup();
foreach ($FIX as $pk => $email) {
	$db->prepare_query("insert into users (pkey, firstname, lastname, password, hash, email, active) values ($1, 'My', 'Maps', crypt('fixture-pw', gen_salt('md5')), $2, $3, true)",
		array($pk, 'mymapsapihash' . $pk, $email));
}
$maps = array(
	// id => [owner, file name, gdalinfo, uploaded, public]
	'mymapsapitest0001' => array($A, 'Canon_City_geology.tif', gdalinfo_text(-105.33, 38.50, -105.20, 38.56, 4000), '2026-11-01', false),
	'mymapsapitest0002' => array($A, 'USGS_B-1221-D.zip', gdalinfo_text(-105.40, 38.40, -105.38, 38.60), '2026-11-04', true),
	'mymapsapitest0003' => array($A, 'no_corners.tif', "Driver: GTiff/GeoTIFF\nSize is 10, 10\n", '2026-11-02', false),
	'mymapsapitest0004' => array($B, 'someone_elses.tif', gdalinfo_text(-90.0, 40.0, -89.0, 41.0), '2026-11-05', false),
);
foreach ($maps as $hash => $m) {
	$db->prepare_query("insert into geotiffs (userpkey, hash, name, gdalinfo, uploaddate, filesize, ispublic) values ($1, $2, $3, $4, $5, 1000, $6)",
		array($m[0], $hash, $m[1], $m[2], $m[3], $m[4] ? 't' : 'f'));
}

section('The list');
list($code, $j, $raw) = api('GET', 'myMaps', $FIX[$A]);
check('200 for a signed-in account', $code === 200, $raw);
$list = is_array($j) && isset($j['maps']) && is_array($j['maps']) ? $j['maps'] : array();
$ids = array_map(function ($m) { return $m['id'] ?? ''; }, $list);
check('the account\'s own three maps, newest first', $ids === array('mymapsapitest0002', 'mymapsapitest0003', 'mymapsapitest0001'), $ids);
check('nobody else\'s map is listed', !in_array('mymapsapitest0004', $ids, true));
$byId = array(); foreach ($list as $m) $byId[$m['id']] = $m;
$one = $byId['mymapsapitest0001'] ?? array();
check('the keys of an entry', array_keys($one) === array('id', 'name', 'title', 'uploaded', 'bbox', 'zoom', 'mine', 'public'), array_keys($one));
check('name is the file name, title is it made readable', ($one['name'] ?? '') === 'Canon_City_geology.tif' && ($one['title'] ?? '') === 'Canon City geology', $one);
check('uploaded is a day', ($one['uploaded'] ?? '') === '2026-11-01', $one);
$b = array_map('floatval', explode(',', (string)($one['bbox'] ?? '')));
check('bbox is west,south,east,north', count($b) === 4 && abs($b[0] + 105.33) < 1e-4 && abs($b[1] - 38.50) < 1e-4 && abs($b[2] + 105.20) < 1e-4 && abs($b[3] - 38.56) < 1e-4, $one['bbox'] ?? null);
check('zoom is a whole number from 10 to 22', is_int($one['zoom'] ?? null) && $one['zoom'] >= 10 && $one['zoom'] <= 22, $one['zoom'] ?? null);
check('a finer map has a deeper zoom than a coarse one', ($one['zoom'] ?? 0) > ($byId['mymapsapitest0002']['zoom'] ?? 99), array($one['zoom'] ?? null, $byId['mymapsapitest0002']['zoom'] ?? null));
check('mine is true, public as stored', ($one['mine'] ?? null) === true && ($one['public'] ?? null) === false && ($byId['mymapsapitest0002']['public'] ?? null) === true);
check('a map with no corners saved has an empty bbox', ($byId['mymapsapitest0003']['bbox'] ?? null) === '', $byId['mymapsapitest0003'] ?? null);
check('a title drops .zip too', ($byId['mymapsapitest0002']['title'] ?? '') === 'USGS B-1221-D', $byId['mymapsapitest0002'] ?? null);

list($code, $j) = api('GET', 'myMaps', $FIX[$B]);
$ids = array_map(function ($m) { return $m['id']; }, $j['maps'] ?? array());
check('the other account sees only its own', $code === 200 && $ids === array('mymapsapitest0004'), $ids);

$db->query("delete from geotiffs where hash = 'mymapsapitest0004'");
list($code, $j, $raw) = api('GET', 'myMaps', $FIX[$B]);
check('an account with no maps gets an empty list', $code === 200 && ($j['maps'] ?? null) === array() && strpos($raw, '"maps":[]') !== false, $raw);

section('One map');
list($code, $j, $raw) = api('GET', 'myMaps/mymapsapitest0001', $FIX[$A]);
check('200 with the same entry', $code === 200 && ($j['map']['id'] ?? '') === 'mymapsapitest0001' && ($j['map']['title'] ?? '') === 'Canon City geology' && ($j['map']['mine'] ?? null) === true, $raw);
check('its bbox is filled', count(explode(',', (string)($j['map']['bbox'] ?? ''))) === 4, $j['map']['bbox'] ?? null);
list($code, $j, $raw) = api('GET', 'myMaps/mymapsapitest0001', $FIX[$B]);
check('another account gets it too, not as its own', $code === 200 && ($j['map']['id'] ?? '') === 'mymapsapitest0001' && ($j['map']['mine'] ?? null) === false, $raw);
list($code, $j, $raw) = api('GET', 'myMaps/mymapsapitestnone', $FIX[$A]);
check('404 for an id that is no map', $code === 404 && isset($j['Error']), $raw);
list($code, $j, $raw) = api('GET', 'myMaps/bad%27id', $FIX[$A]);
check('400 for an id with other characters', $code === 400 && isset($j['Error']), $raw);
list($code, $j, $raw) = api('GET', 'myMaps/mymapsapitest0001/extra', $FIX[$A]);
check('400 for more after the id', $code === 400, $raw);

section('Who and how');
list($code, , $raw) = api('GET', 'myMaps', null);
check('401 with no sign-in', $code === 401, "$code $raw");
list($code, , $raw) = api('GET', 'myMaps', $FIX[$A], 'wrong-password');
check('401 with a wrong password', $code === 401, "$code $raw");
foreach (array('POST', 'DELETE') as $verb) {
	list($code, , $raw) = api($verb, 'myMaps', $FIX[$A]);
	check("$verb is refused", $code === 400, "$code $raw");
}
check('nothing was changed', (int)$db->get_var("select count(*) from geotiffs where hash like 'mymapsapitest%'") === 3);

cleanup();
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
