<?php
/**
 * GET /db/projectImages/{id} lists the images on the project's memos too (2026-12-08, Jessica).
 *
 * The app wants to decide what to upload by comparing each image's modified_timestamp with the
 * server's. projectImages listed only the images on spots; an image on a memo (a "report", kept as
 * JSON on the project; its Image node is linked to no spot and belongs to whoever uploaded it) was
 * missing, uploaded or not.
 *
 * Drives the real endpoints with Basic Auth. Hermetic: seeds throwaway users,
 * projects, datasets and collaborators rows, removes everything (nodes, rows, image files) at the end.
 *
 *   docker exec strabo-php php /srv/app/www/tests/collaboration/project_images_memo_test.php
 */

include "/srv/app/www/includes/config.inc.php";
include "/srv/app/www/db.php";
include "/srv/app/www/neodb.php";
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);

$BASE = "http://localhost/db";
$PASS = "testpass123";
$rand = substr(bin2hex(random_bytes(4)), 0, 8);
$pass = 0; $fail = 0; $fails = array();

function ok($c, $m){ global $pass, $fail, $fails; if($c){ $pass++; echo "  PASS  $m\n"; } else { $fail++; $fails[] = $m; echo "  FAIL  $m\n"; } }
function section($t){ echo "\n== $t ==\n"; }

$users = array();
function seedUser($tag){
	global $db, $neodb, $PASS, $rand, $users;
	$email = "pimemo-$tag-$rand@test.strabospot.org";
	$db->prepare_query("INSERT INTO users (firstname,lastname,password,hash,email,active,deleted) VALUES ($1,$2,crypt($3,gen_salt('md5')),$4,$5,true,false)",
		array("PM", $tag, $PASS, substr(md5($email), 0, 21), $email));
	$pk = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email=$1", array($email));
	$neodb->query("CREATE (:User {userpkey: $pk, email: '$email'})");
	$users[$tag] = array('pk' => $pk, 'email' => $email);
	return $pk;
}

function api($method, $path, $who, $json = null, $multipart = null){
	global $BASE, $PASS, $users;
	$ch = curl_init("$BASE/$path");
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_USERPWD, $users[$who]['email'] . ":$PASS");
	curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
	if($json !== null){
		curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
		curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
	}
	if($multipart !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart);
	$body = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	return array($code, json_decode($body, true), $body);
}

$tmpimg = tempnam(sys_get_temp_dir(), 'pm') . '.jpg';
$im = imagecreatetruecolor(8, 8); imagejpeg($im, $tmpimg); imagedestroy($im);

function upload($who, $imageId, $ts){
	global $tmpimg;
	return api('POST', 'image', $who, null, array(
		'id' => (string)$imageId, 'modified_timestamp' => (string)$ts,
		'image_file' => new CURLFile($tmpimg, 'image/jpeg', "photo_$imageId.jpg")));
}

// POST /db/datasetspots replaces the dataset's spots: every spot of the dataset goes in one call.
function saveSpots($who, $datasetId, $spots){
	$features = array();
	foreach($spots as $spotId => $imageId) $features[] = array(
		'type' => 'Feature', 'geometry' => array('type' => 'Point', 'coordinates' => array(-111.5, 35.2)),
		'properties' => array('id' => $spotId, 'name' => "spot $spotId", 'date' => '2026-12-08T12:00:00.000Z',
			'modified_timestamp' => time() * 1000, 'images' => array(array('id' => $imageId, 'image_type' => 'photo'))));
	return api('POST', "datasetspots/$datasetId", $who, array('type' => 'FeatureCollection', 'features' => $features));
}

// The memos of a project, written the way an upload stores them (json_reports on the project).
function setMemos($projectId, $owner, $memos){
	global $neodb;
	$json = str_replace(array('\\', "'"), array('\\\\', "\\'"), json_encode($memos));
	$neodb->query("MATCH (p:Project {id: $projectId, userpkey: $owner}) SET p.json_reports = '$json'");
}
function memo($n, $imageIds){
	$images = array();
	foreach($imageIds as $id) $images[] = array('id' => $id, 'height' => 8, 'width' => 8);
	return array('id' => 97796900000000 + $n, 'report_type' => 'general', 'subject' => "memo $n", 'images' => $images, 'spots' => array(), 'tags' => array());
}

// [HTTP code, id => modified_timestamp, how many times each id is listed, raw body]
function listed($who, $projectId, $door = 'db'){
	global $BASE;
	$keep = $BASE; $BASE = "http://localhost/$door";
	list($c, $j, $raw) = api('GET', "projectImages/$projectId", $who);
	$BASE = $keep;
	$map = array(); $times = array();
	foreach(is_array($j) && isset($j['images']) ? $j['images'] : array() as $i){
		$map[(string)$i['id']] = $i['modified_timestamp'];
		$times[(string)$i['id']] = (isset($times[(string)$i['id']]) ? $times[(string)$i['id']] : 0) + 1;
	}
	return array($c, $map, $times, $raw, $j);
}
function has($map, $id){ return array_key_exists((string)$id, $map); }
function at($map, $id){ return has($map, $id) ? $map[(string)$id] : 'NOT LISTED'; }

// ---- seed -------------------------------------------------------------------------------------
$owner = seedUser('owner'); $editor = seedUser('editor'); $ro = seedUser('readonly'); $out = seedUser('outsider');
$base = 97796000000000 + mt_rand(0, 99999) * 1000;
$P = $base + 1; $D = $base + 2; $PS = $base + 4; $DS = $base + 5; $PE = $base + 6; $PN = $base + 7;
$ts = time() * 1000;
$neodb->query("CREATE (p:Project {id: $P, desc_project_name: 'PM collab', userpkey: $owner, modified_timestamp: $ts})
	CREATE (p)-[:HAS_DATASET]->(:Dataset {id: $D, name: 'owner ds', userpkey: $owner, created_by: $owner, modified_timestamp: $ts})");
$neodb->query("CREATE (p:Project {id: $PS, desc_project_name: 'PM solo', userpkey: $owner, modified_timestamp: $ts})
	CREATE (p)-[:HAS_DATASET]->(:Dataset {id: $DS, name: 'solo ds', userpkey: $owner, created_by: $owner, modified_timestamp: $ts})");
$neodb->query("CREATE (:Project {id: $PE, desc_project_name: 'PM empty', userpkey: $owner, modified_timestamp: $ts})");
$neodb->query("CREATE (:Project {id: $PN, desc_project_name: 'PM memo only', userpkey: $owner, modified_timestamp: $ts})");
foreach(array(array($editor, 'edit'), array($ro, 'readonly')) as $c){
	$db->prepare_query("INSERT INTO collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, uuid, disabled)
		VALUES ($1,$2,$3,$4,true,$5,false)", array((string)$P, $owner, $c[0], $c[1], "pm-$rand-" . $c[0]));
}
$I = function($n) use ($base){ return $base + 100 + $n; };   // image ids
$S = function($n) use ($base){ return $base + 200 + $n; };   // spot ids
$T = 1796000000000;                                           // an upload time, in milliseconds

try {

section("1. a project of one person: spot images as before, memo images added");
saveSpots('owner', $DS, array($S(1) => $I(1), $S(2) => $I(2)));          // I(2): on a spot, file not uploaded
upload('owner', $I(1), $T + 1);
upload('owner', $I(3), $T + 3);                                         // on a memo, uploaded
setMemos($PS, $owner, array(memo(1, array($I(3), $I(4))), memo(2, array()), memo(3, array($I(1)))));   // I(4): not uploaded; I(1): also on a spot
list($c, $m, $times, $raw) = listed('owner', $PS);
ok($c == 200, "HTTP 200 (HTTP $c)");
ok(at($m, $I(1)) == $T + 1, "spot image: the timestamp of its upload (" . json_encode(at($m, $I(1))) . ")");
ok(has($m, $I(2)) && $m[(string)$I(2)] === null, "spot image without a file: null, as before (" . json_encode(at($m, $I(2))) . ")");
ok(at($m, $I(3)) == $T + 3, "memo image, uploaded: listed with the timestamp of its upload (" . json_encode(at($m, $I(3))) . ")");
ok(has($m, $I(4)) && $m[(string)$I(4)] === null, "memo image, not uploaded yet: listed with null (" . json_encode(at($m, $I(4))) . ")");
ok($times[(string)$I(1)] === 1, "an image on a spot AND on a memo is listed once");
ok(count($m) == 4, "four images in all (" . count($m) . ")");
ok(strpos($raw, '"id":' . $I(3) . ',') !== false, "a memo image's id is a number, like a spot image's");
$spotForm = null; $memoForm = null;
foreach(json_decode($raw, true)['images'] as $i){ if($i['id'] == $I(1)) $spotForm = $i; if($i['id'] == $I(3)) $memoForm = $i; }
ok(array_keys($spotForm) === array_keys($memoForm) && gettype($spotForm['modified_timestamp']) === gettype($memoForm['modified_timestamp']),
	"same form for both: " . json_encode($spotForm) . " / " . json_encode($memoForm));

section("2. a memo image drawn on and uploaded again keeps its id, the timestamp is replaced");
upload('owner', $I(3), $T + 30);
list($c, $m) = listed('owner', $PS);
ok(at($m, $I(3)) == $T + 30, "the newer timestamp is listed (" . json_encode(at($m, $I(3))) . ")");
$n = $neodb->get_var("MATCH (i:Image) WHERE i.id = " . $I(3) . " RETURN count(i)");
ok($n == 1, "still one Image node for it ($n)");
upload('owner', $I(4), $T + 4);
list($c, $m) = listed('owner', $PS);
ok(at($m, $I(4)) == $T + 4, "the image that had no file is listed with its timestamp once uploaded");

section("3. a project with memo images only, and one with no images");
upload('owner', $I(5), $T + 5);
setMemos($PN, $owner, array(memo(4, array($I(5)))));
list($c, $m) = listed('owner', $PN);
ok($c == 200 && count($m) == 1 && at($m, $I(5)) == $T + 5, "memo images only: listed");
list($c, $m, $times, $raw) = listed('owner', $PE);
ok($c == 200 && trim($raw) === 'null', "no images at all: the answer is what it was before (HTTP $c, $raw)");
setMemos($PE, $owner, array(memo(5, array())));
list($c, $m, $times, $raw) = listed('owner', $PE);
ok($c == 200 && trim($raw) === 'null', "memos without images: the same");

section("4. a shared project: memo images uploaded by the owner and by collaborators");
saveSpots('owner', $D, array($S(10) => $I(10))); upload('owner', $I(10), $T + 10);
upload('owner', $I(11), $T + 11);          // owner's memo image
upload('editor', $I(12), $T + 12);         // editor's memo image (stored under the editor)
upload('readonly', $I(13), $T + 13);       // a view-only collaborator may write memos too
setMemos($P, $owner, array(memo(10, array($I(11))), memo(11, array($I(12), $I(13), $I(14)))));
foreach(array('owner', 'editor', 'readonly') as $who){
	list($c, $m) = listed($who, $P);
	ok($c == 200 && count($m) == 5 && at($m, $I(10)) == $T + 10 && at($m, $I(11)) == $T + 11 && at($m, $I(12)) == $T + 12 && at($m, $I(13)) == $T + 13
		&& has($m, $I(14)) && $m[(string)$I(14)] === null, "$who sees the spot image, the three memo images and the one not uploaded (" . json_encode($m) . ")");
}
list($c, $m) = listed('outsider', $P);
ok($c == 404 && !$m, "somebody outside the project: not found (HTTP $c)");

section("5. two people uploaded the same memo image: the newest counts");
upload('editor', $I(11), $T + 110);        // the editor drew on the owner's memo image
foreach(array('owner', 'editor') as $who){ list($c, $m, $times) = listed($who, $P); ok(at($m, $I(11)) == $T + 110 && $times[(string)$I(11)] === 1, "$who: the editor's newer upload, listed once (" . json_encode(at($m, $I(11))) . ")"); }
upload('owner', $I(11), $T + 111);
list($c, $m) = listed('editor', $P);
ok(at($m, $I(11)) == $T + 111, "then the owner's, newer still");

section("6. an image with the same id that belongs to nobody in the project does not count");
upload('outsider', $I(14), $T + 999);
list($c, $m) = listed('owner', $P);
ok(has($m, $I(14)) && $m[(string)$I(14)] === null, "the outsider's upload of that id is not the project's: still null (" . json_encode(at($m, $I(14))) . ")");
$neodb->query("CREATE (:Image {id: " . $I(15) . ", userpkey: $out, filename: 'pm-none-$rand', modified_timestamp: " . ($T + 15) . "})");
list($c, $m) = listed('owner', $P);
ok(!has($m, $I(15)), "an image no memo of the project names is not listed");

section("7. a collaboration that is halted");
$db->prepare_query("UPDATE collaborators SET disabled = true WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2", array((string)$P, $owner));
list($c, $m) = listed('owner', $P);
ok($c == 200 && at($m, $I(12)) == $T + 12 && at($m, $I(13)) == $T + 13, "the owner still sees what the collaborators uploaded");
$db->prepare_query("UPDATE collaborators SET disabled = false WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2", array((string)$P, $owner));

section("8. odd memo data does no harm");
$neodb->query("MATCH (p:Project {id: $PN, userpkey: $owner}) SET p.json_reports = 'not json'");
list($c, $m, $times, $raw) = listed('owner', $PN);
ok($c == 200 && trim($raw) === 'null' && strpos($raw, '<b>') === false, "json_reports that is not JSON: no images, no error (HTTP $c)");
setMemos($PN, $owner, array(array('id' => 1, 'images' => 'x'), 'text', array('id' => 2, 'images' => array(array('nothing' => 1), array('id' => 'abc'), array('id' => (string)$I(5))))));
list($c, $m) = listed('owner', $PN);
ok($c == 200 && count($m) == 1 && at($m, $I(5)) == $T + 5, "bad entries skipped, an id written as text still found");
list($c, $m, $times, $raw) = listed('owner', "$PN%20or%201=1");
ok(!$m && strpos($raw, '<b>') === false, "a project id that is not a number: nothing listed (HTTP $c)");

} finally {
	section("cleanup");
	$pks = implode(',', array_map(function($u){ return (int)$u['pk']; }, $users));
	$files = array();
	foreach($neodb->get_results("MATCH (i:Image) WHERE i.userpkey IN [$pks] RETURN i.filename AS f") ?: array() as $r){
		if($r->get('f') != '') $files[] = (string)$r->get('f');
	}
	foreach(array_unique($files) as $f){ if(preg_match('/^\d+$/', $f) && file_exists("/srv/app/www/dbimages/$f")) unlink("/srv/app/www/dbimages/$f"); }
	$neodb->query("MATCH (n) WHERE n.userpkey IN [$pks] DETACH DELETE n");
	// spot uploads also write the PG mirror (project, dataset cascades) and the StraboSearch index
	$arr = "{" . $pks . "}";
	$db->prepare_query("DELETE FROM strabosearch.item_hit WHERE item_userpkey = ANY($1) OR project_userpkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM strabosearch.image_hit WHERE image_userpkey = ANY($1) OR project_userpkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM project WHERE user_pkey = ANY($1)", array($arr));
	foreach($users as $u){
		$db->prepare_query("DELETE FROM collaborators WHERE project_owner_user_pkey = $1 OR collaborator_user_pkey = $1", array($u['pk']));
		$db->prepare_query("DELETE FROM users WHERE pkey = $1", array($u['pk']));
	}
	@unlink($tmpimg);
	$left = $neodb->get_var("MATCH (n) WHERE n.userpkey IN [$pks] RETURN count(n)");
	echo "  residue nodes: $left, image files removed: " . count(array_unique($files)) . "\n";
}

echo "\n" . ($fail ? "FAILED $fail / " . ($pass + $fail) . ":\n  - " . implode("\n  - ", $fails) : "ALL PASS ($pass)") . "\n";
exit($fail ? 1 : 0);
