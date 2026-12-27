<?php
/**
 * File: smoke_test_project_downloads.php
 * Description: Downloads of the StraboField project page: whole projects, whose
 *              copy a file holds, and that strat sections and image basemaps are
 *              only given out for the dataset they belong to (their pages read as
 *              the dataset's owner, whose other projects can be private). Makes
 *              its own fixture (accounts 994591, 994592, 994593), two small
 *              pictures and one export job, and removes them. No email is sent.
 *
 *                docker exec strabo-php php /srv/app/www/tests/fielddatasetdetail/smoke_test_project_downloads.php
 *
 * @package    StraboSpot Web Site
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';

const OWNER = 994591, COPIER = 994592, STRANGER = 994593;
const PUB = '99459100000001', PRIV = '99459100000002';
$failures = 0; $files = array();
function check($label, $cond, $detail = '') {
	global $failures;
	echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($detail !== '' && !$cond ? "  -- $detail" : '') . PHP_EOL;
	if (!$cond) $failures++;
}
function clean() {
	global $db, $neodb, $files;
	foreach (array(OWNER, COPIER, STRANGER) as $u) {
		foreach (array('Image', 'Sample', 'Spot', 'Dataset', 'Project', 'User') as $l) $neodb->query("MATCH (n:$l {userpkey: $u}) DETACH DELETE n");
		$db->prepare_query("DELETE FROM export_jobs WHERE userpkey = $1", array($u));
		$db->prepare_query("DELETE FROM project WHERE user_pkey = $1", array($u));
		$db->prepare_query("DELETE FROM users WHERE pkey = $1", array($u));
	}
	foreach ($files as $f) @unlink($f);
}
function session($pkey) {
	global $files;
	$sid = 'ppdl' . $pkey . bin2hex(random_bytes(6));
	$path = (session_save_path() ?: '/var/lib/php/sessions') . '/sess_' . $sid;
	file_put_contents($path, 'loggedin|s:3:"yes";userpkey|i:' . $pkey . ';LAST_ACTIVITY|i:' . time() . ';');
	chmod($path, 0600); chown($path, 'www-data');
	return $files[] = $path;
}
function page($path, $session, $json = null) {
	$c = curl_init('http://localhost' . $path);
	curl_setopt_array($c, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HEADER => true,
		CURLOPT_HTTPHEADER => $session ? array('Cookie: PHPSESSID=' . substr(basename($session), 5)) : array()));
	if ($json !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($json));
	$r = (string)curl_exec($c); $n = curl_getinfo($c, CURLINFO_HEADER_SIZE);
	return (object)array('code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => substr($r, 0, $n), 'body' => substr($r, $n));
}
function geo($r) {
	$j = json_decode($r->body, true); $n = array();
	foreach (is_array($j) ? $j['features'] ?? array() : array() as $f) $n[] = $f['properties']['name'];
	sort($n);
	return implode(',', $n);
}

foreach (array('dbimages', 'ziptemp') as $d) if (!is_dir($d)) { echo "SKIP: this container has no $d folder\n"; exit(1); }
register_shutdown_function('clean');
clean();
foreach (array(OWNER, COPIER, STRANGER) as $u) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Pat', 'Page', $2, 'x', 'x', TRUE, FALSE)", array($u, "ppdl$u@example.com"));
	$neodb->query("CREATE (:User {userpkey: $u})");
}
// PUB is public under OWNER, and COPIER holds a private copy with the same ids. PRIV is OWNER's private project.
// Each has datasets A and B; A: a strat section, a photo with a spot drawn on it. Names say whose spot it is.
foreach (array(array(PUB, OWNER, true, 'pub'), array(PUB, COPIER, false, 'copy'), array(PRIV, OWNER, false, 'priv')) as $k => $p) {
	list($pid, $u, $public, $tag) = $p;
	$db->prepare_query("INSERT INTO project (strabo_project_id, user_pkey, ispublic, project_name) VALUES ($1, $2, $3, 'ppdl')", array($pid, $u, $public ? 't' : 'f'));
	$neodb->query("MATCH (u:User {userpkey: $u}) CREATE (u)-[:HAS_PROJECT]->(:Project {id: $pid, userpkey: $u, public: " . ($public ? 'true' : 'false') . ", desc_project_name: 'Ppdl $tag'})");
	foreach (array('A', 'B') as $i => $name) {
		$did = (int)($pid . $i); $sid = $did * 10;
		$neodb->query("MATCH (p:Project {id: $pid, userpkey: $u}) CREATE (p)-[:HAS_DATASET]->(:Dataset {id: $did, userpkey: $u, name: '$name $tag'})");
		$sed = $i ? '' : ", sed: '{\"strat_section\":{\"strat_section_id\":\"ss$tag\",\"column_y_axis_units\":\"m\"}}'";
		$neodb->query("MATCH (d:Dataset {id: $did, userpkey: $u}) CREATE (d)-[:HAS_SPOT]->(:Spot {id: $sid, userpkey: $u, name: '$name$tag', geometrytype: 'Point', wkt: 'POINT (-97 38)', origwkt: 'POINT (-97 38)', json_samples: '[{\"id\":$sid,\"sample_id_name\":\"S$name$tag\"}]' $sed})");
		$iid = (int)($pid . '9' . $i);
		$file = "ppdl_{$tag}_$i.jpg"; $path = "/srv/app/www/dbimages/$file"; $files[] = $path;
		$im = imagecreatetruecolor(200, 100); imagejpeg($im, $path);
		// Two photos on one spot with one title: both must arrive.
		foreach (array($iid, $iid + 5) as $id) $neodb->query("MATCH (s:Spot {id: $sid, userpkey: $u}) CREATE (s)-[:HAS_IMAGE]->(:Image {id: $id, userpkey: $u, title: 'same', filename: '$file', width: 200, height: 100})");
		$on = $sid + 1;
		if (!$i) $neodb->query("MATCH (d:Dataset {id: $did, userpkey: $u}) CREATE (d)-[:HAS_SPOT]->(:Spot {id: $on, userpkey: $u, name: 'on$tag', image_basemap: $iid, geometrytype: 'Point', wkt: 'POINT (50 50)', origwkt: 'POINT (50 50)'})");
	}
}
$A = PUB . '0'; $B = PUB . '1'; $PA = PRIV . '0';
$owner = session(OWNER); $copier = session(COPIER); $stranger = session(STRANGER);
$o = '&userpkey=' . OWNER;

echo "Whole project\n";
$r = page("/searchdownload?type=geojson$o&dsids=$A,$B", $stranger);
check('both datasets, for a viewer of a public project', geo($r) === 'Apub,Bpub,onpub', geo($r));
check('the file has the project name', strpos($r->head, 'Ppdl_pub') !== false, $r->head);
$r = page("/searchdownload?type=geojson$o&dsids=$B", $stranger);
check('one dataset: only it, with its own name', geo($r) === 'Bpub' && strpos($r->head, 'B_pub') !== false, geo($r));
check('  no count in the name', strpos(page("/searchdownload?type=geojson$o&dsids=$A,$B", $stranger)->head, 'datasets') === false);
$neodb->query("MATCH (p:Project {id: " . PUB . ", userpkey: " . OWNER . "}) CREATE (p)-[:HAS_DATASET]->(:Dataset {id: " . PUB . "2, userpkey: " . OWNER . ", name: 'C'})");
check('  an empty dataset left out does not matter', strpos(page("/searchdownload?type=geojson$o&dsids=$A,$B", $stranger)->head, 'datasets') === false);
$neodb->query("MATCH (d:Dataset {id: " . PUB . "2, userpkey: " . OWNER . "}) CREATE (d)-[:HAS_SPOT]->(:Spot {id: " . PUB . "20, userpkey: " . OWNER . ", name: 'C'})");
foreach (array('geojson', 'gpkg', 'sample_list') as $t) {
	$r = page("/searchdownload?type=$t$o&dsids=$A,$B", $stranger);
	check("two of three datasets: $t says so in its name", strpos($r->head, 'Ppdl_pub_2_datasets') !== false, $r->head);
}
$neodb->query("MATCH (n {userpkey: " . OWNER . "}) WHERE n.name = 'C' DETACH DELETE n");
$neodb->query("MATCH (s:Spot {id: {$A}0, userpkey: " . OWNER . "}) SET s.json_orientation_data = '[{\"type\":\"planar_orientation\",\"id\":1,\"strike\":10,\"dip\":20}]'");
foreach (array('kml' => '\.kmz', 'xls' => '\.xlsx', 'stereonet' => '_Stereonet.*\.txt', 'shapefile' => '_Shapefile.*\.zip', 'expandedShapefile' => '_Expanded_Shapefile.*\.zip') as $t => $end) {
	foreach (array("$A,$B" => 'Ppdl_pub', $A => 'A_pub') as $ds => $n) {
		$r = page("/searchdownload?type=$t$o&dsids=$ds", $stranger);
		check("$t is named $n", preg_match("/filename=\"?{$n}_[A-Za-z_]*[0-9_]+[^\r\n]*/i", $r->head, $m) === 1 && preg_match("/$end\"?$/", trim($m[0])) === 1, $r->head . substr($r->body, 0, 100));
	}
}
foreach (array('gpkg', 'sample_list') as $t) {
	$r = page("/searchdownload?type=$t$o&projectid=" . PUB, $stranger);
	check("$t of the project", $r->code === 200 && strpos($r->head, 'Ppdl_pub') !== false, substr($r->body, 0, 200));
}
check('gems lists the datasets and keeps the owner', ($r = page("/gems_export?dsids=$A,$B$o", $stranger)) && strpos($r->body, "value=\"$A,$B\"") !== false && strpos($r->body, 'name="userpkey" value="' . OWNER . '"') !== false);
check('the shapefile choice keeps the owner', strpos(page("/chooseshapefile?dsids=$A,$B$o", $stranger)->body, 'userpkey=' . OWNER . "&dsids=$A,$B") !== false);
check('  and takes only ids', strpos(page('/chooseshapefile?dsids=' . rawurlencode("$A,\"><b>x"), $stranger)->body, '><b>x') === false);
check('signed out: the sign-in page', strpos(page("/searchdownload?type=geojson$o&dsids=$A", null)->head, 'login.php') !== false);

echo "Whose copy\n";
check('the copier gets the copy on the page', geo(page("/searchdownload?type=geojson$o&dsids=$A,$B", $copier)) === 'Apub,Bpub,onpub');
check('  and their own when the link names them', geo(page('/searchdownload?type=geojson&userpkey=' . COPIER . "&dsids=$A,$B", $copier)) === 'Acopy,Bcopy,oncopy');
check('  and their own when nobody is named', geo(page("/searchdownload?type=geojson&dsids=$B", $copier)) === 'Bcopy');
check('naming the private copy gives a stranger the public one', geo(page('/searchdownload?type=geojson&userpkey=' . COPIER . "&dsids=$B", $stranger)) === 'Bpub');
check('a private project gives a stranger nothing', geo(page("/searchdownload?type=geojson$o&dsids=$PA", $stranger)) === '');

echo "Strat sections\n";
$w = '&owner=' . OWNER;
$r = page("/dataset_strat_sections?dataset_ids=$A,$B$w", $stranger);
check('listed for the project', substr_count($r->body, 'strat_section_csv?') === 1 && strpos($r->body, 'Apub') !== false);
check('nothing of a private project', strpos(page("/dataset_strat_sections?dataset_ids=$PA$w", $stranger)->body, 'Apriv') === false);
check('the old link still works for the owner', strpos(page("/dataset_strat_sections?dataset_id=$PA", $owner)->body, 'Apriv') !== false);
foreach (array('strat_section', 'strat_section_csv') as $p) {
	check("$p opens", page("/$p?id={$A}0&did=$A$w", $stranger)->code === 200);
	check('  not the private one through the public dataset', page("/$p?id={$PA}0&did=$A$w", $stranger)->code === 404);
	check('  not through its own dataset', page("/$p?id={$PA}0&did=$PA$w", $stranger)->code === 404);
	check('  the owner may', page("/$p?id={$PA}0&did=$PA", $owner)->code === 200);
}

echo "Image basemaps\n";
$img = PUB . '90'; $pimg = PRIV . '90';
$r = page("/image_basemaps?dataset_ids=$A,$B$w", $stranger);
check('listed for the project, once', substr_count($r->body, "download_basemap?i=$img") === 1);
check('nothing of a private project', strpos(page("/image_basemaps?dataset_ids=$PA$w", $stranger)->body, 'download_basemap?') === false);
foreach (array('image_basemap', 'download_basemap', 'basemap_image') as $p) {
	check("$p opens", page("/$p?i=$img&dataset_id=$A$w", $stranger)->code === 200);
	check('  not the private one through the public dataset', page("/$p?i=$pimg&dataset_id=$A$w", $stranger)->code === 404);
	check('  the old link still works for the owner', page("/$p?i=$pimg", $owner)->code === 200);
}
$r = page("/zip_basemaps?dataset_ids=$A,$B$w", $stranger);
check('download all is a zip', substr($r->body, 0, 2) === 'PK', substr($r->body, 0, 100));

echo "Spots drawn on the image basemaps\n";
// The photos are black, 200 x 100. Is something drawn near a place (counted from the bottom left, as spots are)?
$drawn = function ($jpeg, $x, $y, $r = 5) {
	$im = @imagecreatefromstring($jpeg); if (!$im) return null;
	for ($i = max(0, $x - $r); $i <= min(199, $x + $r); $i++) for ($j = max(0, 100 - $y - $r); $j <= min(99, 100 - $y + $r); $j++) {
		$c = imagecolorsforindex($im, imagecolorat($im, $i, $j)); if ($c['red'] + $c['green'] + $c['blue'] > 60) return true;
	}
	return false;
};
$put = function ($did, $u, $n, $wkt, $image, $more = '') use ($neodb) {
	$neodb->query("MATCH (d:Dataset {id: $did, userpkey: $u}) CREATE (d)-[:HAS_SPOT]->(:Spot {id: " . PUB . "77$n, userpkey: $u, name: '', image_basemap: $image, geometrytype: '" . strtok($wkt, ' ') . "', wkt: '$wkt', origwkt: '$wkt'$more})");
};
$get = function ($d) use (&$img, $w, $stranger) { return page("/download_basemap?i=$img&dataset_id=$d$w", $stranger)->body; };
check('the spot on the photo is drawn, the rest is left alone', $drawn($get($A), 50, 50) === true && $drawn($get($A), 150, 80) === false);
$put($B, OWNER, 1, 'POINT (150 80)', $img);
check('so is a spot of another dataset of the project', $drawn($get($A), 150, 80) === true);
check('  and through that dataset', $drawn($get($B), 150, 80) === true && $drawn($get($B), 50, 50) === true);
$put($A, COPIER, 2, 'POINT (150 20)', $img);
check('not one of another account\'s copy', $drawn($get($A), 150, 20) === false);
$put($PA, OWNER, 3, 'POINT (100 20)', $img);
check('not one of another project of the owner', $drawn($get($A), 100, 20) === false);
$put($B, OWNER, 4, 'MULTILINESTRING ((10 10, 40 10), (170 50, 190 50))', $img);
$put($B, OWNER, 5, 'POLYGON ((100 60, 120 60, 120 80, 100 80, 100 60))', $img);
$j = $get($A);
check('both parts of a line', $drawn($j, 25, 10, 2) === true && $drawn($j, 180, 50, 2) === true);
check('an area, filled', $drawn($j, 110, 72, 2) === true);
$t = page("/basemap_thumbnail?i=$img&dataset_id=$A$w", $stranger);
check('the list shows it drawn', $drawn($t->body, 150, 80) === true && strpos(page("/image_basemaps?dataset_ids=$A,$B$w", $stranger)->body, "/basemap_thumbnail?i=$img") !== false);
check('  not the private one through the public dataset', page("/basemap_thumbnail?i=$pimg&dataset_id=$A$w", $stranger)->code === 404);
$zf = tempnam('/tmp', 'pp'); $files[] = $zf; file_put_contents($zf, page("/zip_basemaps?dataset_ids=$A$w", $stranger)->body);
$z = new ZipArchive();
check('Download All has them drawn', $z->open($zf) === true && $drawn($z->getFromName("$img.jpg"), 150, 80) === true);
$neodb->query("MATCH (s:Spot) WHERE s.id IN [" . implode(',', array_map(function ($n) { return PUB . "77$n"; }, range(1, 5))) . "] DETACH DELETE s");

echo "Photos in the background\n";
$recipe = array('scope' => array('projects' => array(array('id' => PUB, 'owner' => OWNER)), 'datasets' => array()), 'formats' => array('images'), 'layout' => 'split_dataset');
$make = function ($s, $rec) { return page('/exportjobs/api.php?action=create', $s, array('recipe' => $rec, 'summary' => 'Ppdl', 'email_on_done' => false)); };
check('signed out: refused', $make(null, $recipe)->code === 401);
$bad = $recipe; $bad['scope']['projects'][0]['id'] = PRIV;
check('a private project: refused', $make($stranger, $bad)->code === 400);
$j = json_decode($make($stranger, $recipe)->body);
check('a public project: started', !empty($j->ok), json_encode($j));
$uuid = $j->uuid ?? '';
for ($i = 0, $st = null; $i < 40 && $uuid && !in_array($st, array('done', 'failed')); $i++) {
	usleep(500000);
	$st = $db->get_var_prepared("SELECT status FROM export_jobs WHERE uuid = $1", array($uuid));
}
check('it finishes', $st === 'done', "status $st " . $db->get_var_prepared("SELECT error_text FROM export_jobs WHERE uuid = $1", array($uuid)));
$r = page("/exportjobs/download.php?j=$uuid", $stranger);
$zipfile = tempnam('/tmp', 'pp'); $files[] = $zipfile; file_put_contents($zipfile, $r->body);
$z = new ZipArchive(); $names = array();
if ($z->open($zipfile) === true) for ($i = 0; $i < $z->numFiles; $i++) if (preg_match('/\.jpg$/', $z->getNameIndex($i))) $names[] = $z->getNameIndex($i);
sort($names);
check('4 photos, 2 in each dataset, none replaced by its namesake', count($names) === 4 && count(array_unique(array_map('dirname', $names))) === 2, implode(' | ', $names));
page('/exportjobs/api.php?action=clear', $stranger, array('which' => 'finished'));
require_once 'exportjobs/lib/export_config.php';
foreach (glob(rtrim(export_config()['results_root'], '/') . "/*$uuid*") ?: array() as $f) if ($uuid && is_file($f)) unlink($f);

echo $failures ? "$failures FAILURE(S)" . PHP_EOL : 'ALL CHECKS PASSED' . PHP_EOL;
exit($failures ? 1 : 0);
