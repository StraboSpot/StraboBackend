<?php
/**
 * File: tests/security/photo_zeros_private_memos_test.php
 * Description: Two fixes of 2026-12-31.
 *   A. A photo's 0 (level plunge, trend due north) survives an upload, as a number, on both doors, after
 *      an edit, with the photo's file on the server, and in a restored version.
 *   B. An "only me" memo is sent to its author only: project answers, replies to a save, 409 refusals,
 *      project files, exports' project.json, geoJSON pages. Hiding never deletes: a save from somebody
 *      who was not sent the memo keeps it. Nobody can take over somebody else's memo. A collaborator's
 *      new memo without an author gets one.
 * Hermetic: throwaway accounts and projects, removed at the end. DEV ONLY.
 *   docker exec -w /srv/app/www strabo-php php tests/security/photo_zeros_private_memos_test.php
 */
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www'; chdir('/srv/app/www');
include "includes/config.inc.php"; include "db.php"; include "neodb.php"; include_once "db/strabospotclass.php"; include_once "includes/UUID.php"; include_once "includes/geophp/geoPHP.inc";
include_once "includes/straboClasses/straboOutputClass.php";
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
$pass = 0; $fails = array();
function ok($c, $m, $d = null){ global $pass, $fails; if($c){ $pass++; echo "  PASS  $m\n"; } else { $fails[] = $m; echo "  FAIL  $m" . ($d !== null ? '  [' . substr(is_string($d) ? $d : json_encode($d), 0, 300) . ']' : '') . "\n"; } }
$rand = bin2hex(random_bytes(4)); $users = array();
foreach(array('owner', 'editor', 'viewer') as $t){
	$e = "pzpm-$t-$rand@test.strabospot.org";
	$db->prepare_query("INSERT INTO users (firstname,lastname,password,hash,email,active,deleted) VALUES ('PZ',$1,crypt('testpass123',gen_salt('md5')),$2,$3,true,false)", array($t, substr(md5($e), 0, 21), $e));
	$pk = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email=$1", array($e));
	$neodb->query("CREATE (:User {userpkey: $pk, email: '$e'})");
	$users[$t] = array('pk' => $pk, 'email' => $e);
}
$O = $users['owner']['pk']; $E = $users['editor']['pk']; $V = $users['viewer']['pk'];
function api($m, $path, $who, $j = null, $door = 'db', $multi = null){
	global $users;
	$c = curl_init("http://localhost/$door/$path");
	$h = array();
	curl_setopt_array($c, array(CURLOPT_RETURNTRANSFER => 1, CURLOPT_CUSTOMREQUEST => $m, CURLOPT_TIMEOUT => 60));
	if($who) curl_setopt($c, CURLOPT_USERPWD, $users[$who]['email'] . ':testpass123');
	if($j !== null){ $h[] = 'Content-Type: application/json'; curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($j)); }
	if($multi !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $multi);
	curl_setopt($c, CURLOPT_HTTPHEADER, $h);
	$b = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
	return array($code, json_decode($b, true), $b);
}
$base = 97796800000000 + mt_rand(0, 99999) * 1000;
$P = $base + 1; $D = $base + 2; $S = $base + 3; $I = $base + 4; $t = time() * 1000;
function spot($img){ global $D, $S, $I, $t; $t += 1000;
	return array('type' => 'FeatureCollection', 'features' => array(array('type' => 'Feature', 'geometry' => array('type' => 'Point', 'coordinates' => array(-111.5, 35.2)),
		'properties' => array('id' => $S, 'name' => 's', 'date' => '2026-12-31T12:00:00.000Z', 'modified_timestamp' => $t, 'images' => array(array('id' => $I, 'image_type' => 'photo') + $img))))); }
function photo($door = 'db'){ global $D; $r = api('GET', "datasetspots/$D", 'owner', null, $door); return $r[1]['features'][0]['properties']['images'][0] ?? array(); }
function stored(){ global $neodb, $P, $O; $out = array(); foreach(json_decode((string)$neodb->get_var("match (p:Project {id:$P,userpkey:$O}) return p.json_reports"), true) ?: array() as $r) $out[$r['id']] = $r; return $out; }
function setMemos($memos){ global $neodb, $P, $O; $j = str_replace(array('\\', "'"), array('\\\\', "\\'"), json_encode($memos)); $neodb->query("MATCH (p:Project {id: $P, userpkey: $O}) SET p.json_reports = '$j'"); }
function ids($body){ $o = array(); foreach($body['reports'] ?? array() as $r) $o[] = $r['id']; sort($o); return $o; }
function memo($id, $privacy, $author, $text = 'x'){ $m = array('id' => $id, 'report_type' => 'general', 'subject' => "SUBJ-$id", 'notes' => $text, 'spots' => array(), 'tags' => array()); if($privacy) $m['report_privacy'] = $privacy; if($author) $m['straboUserId'] = $author; return $m; }
$tmp = tempnam(sys_get_temp_dir(), 'pz') . '.jpg'; $g = imagecreatetruecolor(8, 8); imagejpeg($g, $tmp);
$versions = array();
try {
	api('POST', 'project', 'owner', array('id' => $P, 'description' => array('project_name' => 'pzpm'), 'modified_timestamp' => $t));
	api('POST', 'dataset', 'owner', array('id' => $D, 'name' => 'd', 'modified_timestamp' => $t));
	api('POST', "projectDatasets/$P", 'owner', array('id' => $D));
	foreach(array(array($E, 'edit'), array($V, 'readonly')) as $c) $db->prepare_query("INSERT INTO collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, uuid, disabled) VALUES ($1,$2,$3,$4,true,$5,false)", array((string)$P, $O, $c[0], $c[1], "pz-$rand-$c[0]"));

	echo "== A. zeros of a photo\n";
	api('POST', "datasetspots/$D", 'owner', spot(array('view_angle_plunge' => 0, 'view_azimuth_trend' => 0.0, 'title' => 'a', 'caption' => '', 'annotated' => false, 'x' => null)));
	$p = photo();
	ok(($p['view_angle_plunge'] ?? 'gone') === 0, 'plunge 0 comes back as the number 0', $p);
	ok(($p['view_azimuth_trend'] ?? 'gone') === 0, 'trend 0 comes back as the number 0', $p);
	ok(!array_key_exists('caption', $p) && !array_key_exists('x', $p) && $p['annotated'] === false, 'empty, null and false: as before', $p);
	api('POST', 'image', 'owner', null, 'db', array('id' => (string)$I, 'modified_timestamp' => (string)$t, 'image_file' => new CURLFile($tmp, 'image/jpeg', 'p.jpg')));
	$p = photo(); ok(($p['view_angle_plunge'] ?? 'gone') === 0, 'still there after the photo file is uploaded', $p);
	api('POST', "datasetspots/$D", 'owner', spot(array('view_angle_plunge' => 5, 'view_azimuth_trend' => 20)));
	$p = photo(); echo "        (edit to 5 / 20 with a file on the server gives " . json_encode(array($p['view_angle_plunge'] ?? null, $p['view_azimuth_trend'] ?? null)) . ")\n";
	api('POST', "datasetspots/$D", 'owner', spot(array('view_angle_plunge' => 0, 'view_azimuth_trend' => 0)));
	$p = photo(); ok(($p['view_angle_plunge'] ?? 'gone') === 0 && ($p['view_azimuth_trend'] ?? 'gone') === 0, 'an edit back to 0 is kept', $p);
	ok($neodb->get_var("match (i:Image {id:$I,userpkey:$O}) return i.filename") != '', 'the photo file is still linked');
	$st = new StraboSpot($neodb, $O, $db); $st->setuuid(new UUID()); $uuid = $st->createVersion($P); ok((bool)$uuid, 'a version is made');
	$v = json_decode((string)gzdecode((string)file_get_contents("versions/$uuid")), true);
	ok(strpos(json_encode($v), '"view_angle_plunge":0') !== false, 'the version holds the 0');

	echo "== B. who is sent an \"only me\" memo\n";
	$all = array(memo(1, 'only_me', $O), memo(2, 'only_me', $E), memo(3, 'only_me', null), memo(4, 'collaborators', $O), memo(5, 'anyone', $E), memo(6, null, null));
	setMemos($all);
	$want = array('owner' => array(1, 3, 4, 5, 6), 'editor' => array(2, 4, 5, 6), 'viewer' => array(4, 5, 6));
	foreach($want as $who => $w){ $r = api('GET', "project/$P", $who); ok($r[0] == 200 && ids($r[1]) === $w, "GET project, $who: memos " . implode(',', $w), ids($r[1])); }
	$r = api('GET', "project/$P", 'viewer'); ok(array_keys($r[1]['reports']) === range(0, 2), 'the list is still a list');
	ok(count(stored()) === 6, 'reading changes nothing in the store');
	setMemos(array(memo(1, 'only_me', $O)));
	$r = api('GET', "project/$P", 'viewer'); ok(!isset($r[1]['reports']), 'none left: sent like a project without memos', $r[1]['reports'] ?? null);

	echo "== C. a save from somebody who was not sent a memo\n";
	foreach(array('owner', 'editor') as $who){
		setMemos($all); $got = api('GET', "project/$P", $who)[1]; $before = stored();
		$t += 1000; $got['modified_timestamp'] = $t; unset($got['self'], $got['isOwner'], $got['isReadOnly']);
		$r = api('POST', 'project', $who, $got);
		ok($r[0] == 201 && ids($r[1]) === $want[$who], "$who saves: the reply has no memo of others", ids($r[1]));
		ok(array_keys(stored()) == array_keys($before) || count(array_diff_key($before, stored())) === 0, "$who saves: all six memos are still stored", array_keys(stored()));
	}
	$cur = (int)$neodb->get_var("match (p:Project {id:$P,userpkey:$O}) return p.modified_timestamp");
	$r = api('POST', 'project', 'editor', array('id' => $P, 'description' => array('project_name' => 'pzpm'), 'modified_timestamp' => $t + 5, 'expected_modified_timestamp' => 5));
	ok($r[0] == 409 && ids($r[1]['project']) === $want['editor'], '409: the server copy in it hides them too', $r[1]);
	$r = api('POST', 'project', 'editor', array('id' => $P, 'description' => array('project_name' => 'pzpm'), 'modified_timestamp' => $t + 6, 'expected_modified_timestamp' => $cur));
	ok($r[0] == 201 && ids($r[1]) === $want['editor'] && count(stored()) === 6, 'a checked save the same', array($r[0], ids($r[1])));

	echo "== D. whose memo it is\n";
	setMemos($all); $take = memo(4, 'collaborators', $E, 'TAKEN');
	api('POST', 'project', 'editor', array('id' => $P, 'description' => array('project_name' => 'pzpm'), 'modified_timestamp' => $t + 7, 'reports' => array($take)));
	$s = stored(); ok((int)$s[4]['straboUserId'] === $O && $s[4]['notes'] === 'x', "an upload cannot claim somebody else's memo", $s[4]);
	api('POST', 'project', 'editor', array('id' => $P, 'description' => array('project_name' => 'pzpm'), 'modified_timestamp' => $t + 8, 'reports' => array(memo(5, 'only_me', $E, 'MINE'), memo(7, 'only_me', null, 'NEW'))));
	$s = stored(); ok($s[5]['notes'] === 'MINE' && $s[5]['report_privacy'] === 'only_me', 'an author still changes the own memo', $s[5]);
	ok(($s[7]['straboUserId'] ?? null) === $E, "a collaborator's new memo without an author gets one", $s[7] ?? null);
	ok(in_array(7, ids(api('GET', "project/$P", 'editor')[1])) && !in_array(7, ids(api('GET', "project/$P", 'owner')[1])), 'and is sent to its writer, not to the owner');
	api('POST', 'project', 'owner', array('id' => $P, 'description' => array('project_name' => 'pzpm'), 'modified_timestamp' => $t + 9, 'reports' => array(memo(8, 'only_me', null))));
	$s = stored(); ok(!isset($s[8]['straboUserId']), "the owner's own upload is stored as sent", $s[8] ?? null);

	echo "== E. files and pages\n";
	setMemos($all);
	$file = function($user, $reader) use ($neodb, $db, $P){ $o = new straboOutputClass(new StraboSpot($neodb, $user, $db), array()); if($reader !== null) $o->readerUserpkey = $reader; return ids(json_decode(json_encode($o->doiDataOut($P)->projectDb->project), true)); };
	ok($file($O, null) === $want['owner'], 'project file, the owner');
	ok($file($O, 0) === array(4, 5, 6), 'project file for publishing: no "only me" memo');
	ok($file($O, $E) === $want['editor'], 'project.json of an export by a collaborator', $file($O, $E));
	ok($file($E, null) === $want['editor'], 'project file asked for by a collaborator', $file($E, null));
	ok(count(stored()) === 6, 'the store is unchanged');
	foreach(array('doi', 'search', 'fieldland', 'spotdetails') as $d){ $r = api('GET', "geoJSON.php?datasetid=$D", null, null, $d); ok($r[0] == 200 && ($r[1]['type'] ?? '') === 'FeatureCollection' && strpos($r[2], 'SUBJ-') === false, "$d/geoJSON.php: the spots, no memos", substr($r[2], 0, 100)); }
	$u0 = '00000000-0000-0000-0000-000000000000';
	foreach(array('doidata', 'debug', 'download_images', 'doi', 'sample_list', 'devkml') as $ty){ $r = api('GET', "doisearchdownload?type=$ty&u=$u0&projectid=$P&dsids=$D&userpkey=$O", null, null, 'doi'); ok($r[0] == 404 && $r[2] === 'Not found.', "published files page, type=$ty: not found", $r[0] . ' ' . substr($r[2], 0, 80)); }
} finally {
	echo "== cleanup\n";
	$pks = "$O,$E,$V"; $arr = "{" . $pks . "}";
	foreach($neodb->query("MATCH (i:Image) WHERE i.userpkey IN [$pks] RETURN i.filename AS f") as $r){ $f = (string)$r->value('f'); if(preg_match('/^\d+$/', $f) && is_file("dbimages/$f")) unlink("dbimages/$f"); }
	foreach($db->get_results_prepared("SELECT uuid FROM versions WHERE userpkey = ANY($1)", array($arr)) ?: array() as $r) if(preg_match('/^[0-9a-f-]{36}$/', $r->uuid) && is_file("versions/$r->uuid")) unlink("versions/$r->uuid");
	$neodb->query("MATCH (n) WHERE n.userpkey IN [$pks] DETACH DELETE n");
	foreach(array("DELETE FROM strabosearch.item_hit WHERE item_userpkey = ANY($1) OR project_userpkey = ANY($1)", "DELETE FROM strabosearch.image_hit WHERE image_userpkey = ANY($1) OR project_userpkey = ANY($1)",
		"DELETE FROM versions WHERE userpkey = ANY($1)", "DELETE FROM project WHERE user_pkey = ANY($1)", "DELETE FROM collaborators WHERE project_owner_user_pkey = ANY($1)", "DELETE FROM users WHERE pkey = ANY($1)") as $q) $db->prepare_query($q, array($arr));
	@unlink($tmp); echo "  nodes left: " . $neodb->get_var("MATCH (n) WHERE n.userpkey IN [$pks] RETURN count(n)") . "\n";
}
echo "\n" . ($fails ? 'FAILED ' . count($fails) . ' / ' . ($pass + count($fails)) . ":\n  - " . implode("\n  - ", $fails) : "ALL PASS ($pass)") . "\n";
exit($fails ? 1 : 0);
