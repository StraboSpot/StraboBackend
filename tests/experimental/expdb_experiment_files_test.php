<?php
/**
 * File: tests/experimental/expdb_experiment_files_test.php
 * Description: The files of an experiment through the /expdb/ API (2026-12-13):
 *                GET /expdb/experiment/{pkey}                    "files"
 *                GET /expdb/experiment/{pkey}/file/{uuid}
 *                GET /expdb/experiment/{pkey}/thumbnail/{uuid}
 *              Makes one project with two experiments and four uploaded files,
 *              and removes them at the end.
 *
 *              Needs the test users from tests/collaboration/setup_test_data.php.
 *
 *              Usage:
 *                docker exec strabo-php php /srv/app/www/tests/experimental/expdb_experiment_files_test.php
 */

require_once '/srv/app/www/includes/config.inc.php';
require_once '/srv/app/www/db.php';
require_once '/srv/app/www/experimental/lib/experiment_files.php';

$failures = array();
function check($label, $cond) {
    global $failures;
    echo ($cond ? '  PASS' : '  FAIL') . "  $label\n";
    if (!$cond) $failures[] = $label;
}
function uuid4() {
    $h = bin2hex(random_bytes(16));
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
}
/** @return array status, type, raw, json, disposition */
function get($path, $userPass, $method = 'GET') {
    $f = tempnam(sys_get_temp_dir(), 'expfiles_');
    $h = tempnam(sys_get_temp_dir(), 'expfiles_h_');
    $cmd = "curl -s -o " . escapeshellarg($f) . " -D " . escapeshellarg($h) . " -w '%{http_code}' -X " . escapeshellarg($method) . " ";
    if ($userPass !== null) $cmd .= "-u " . escapeshellarg($userPass) . " ";
    $status = (int)shell_exec($cmd . escapeshellarg("http://localhost" . $path));
    $raw = file_get_contents($f); @unlink($f);
    $head = file_get_contents($h); @unlink($h);
    $one = function ($name) use ($head) { return preg_match('/^' . $name . ':\s*(.*?)\s*$/mi', $head, $m) ? $m[1] : ''; };
    $s = strpos($raw, '{');
    return array('status' => $status, 'type' => $one('Content-Type'), 'length' => $one('Content-Length'), 'disposition' => $one('Content-Disposition'),
        'raw' => $raw, 'json' => $s === false ? null : json_decode(substr($raw, $s), true));
}

$password = 'testpass123';
$pk = function ($email) use ($db) { return (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email=$1 AND active=TRUE AND deleted=FALSE", array($email)); };
$ownerPkey = $pk('owner@test.strabospot.org');
if ($ownerPkey <= 0 || $pk('outsider@test.strabospot.org') <= 0) { echo "Test users not found. Run tests/collaboration/setup_test_data.php first.\n"; exit(1); }
$OWNER = "owner@test.strabospot.org:$password";
$OUTSIDER = "outsider@test.strabospot.org:$password";

$stamp = time();
$projectName = 'expdb files test ' . $stamp;
$dir = '/srv/app/www/experimental/expimages';
$made = array();
$projectPkey = 0;

try {
    // ---- Files on disk: a large picture, a small transparent PNG, a text data file, a file that is not a picture but is called .jpg.
    $uJpg = uuid4(); $uPng = uuid4(); $uCsv = uuid4(); $uFake = uuid4(); $uMissing = uuid4(); $uOther = uuid4();
    $im = imagecreatetruecolor(1600, 900);
    imagefill($im, 0, 0, imagecolorallocate($im, 40, 90, 160));
    imagefilledrectangle($im, 200, 200, 900, 600, imagecolorallocate($im, 230, 200, 40));
    imagejpeg($im, "$dir/$uJpg", 92); $made[] = "$dir/$uJpg";
    $im = imagecreatetruecolor(100, 60); imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imagepng($im, "$dir/$uPng"); $made[] = "$dir/$uPng";
    $csv = "time,load\n" . str_repeat("1.0,2.0\n", 500);
    file_put_contents("$dir/$uCsv", $csv); $made[] = "$dir/$uCsv";
    file_put_contents("$dir/$uFake", "this is not a picture"); $made[] = "$dir/$uFake";
    file_put_contents("$dir/$uOther", "another experiment's file"); $made[] = "$dir/$uOther";

    // ---- One project, two experiments. The records use both path forms real records have.
    $projectPkey = (int)$db->get_var("SELECT nextval('straboexp.project_pkey_seq')");
    $db->prepare_query("INSERT INTO straboexp.project (pkey, userpkey, uuid, name) VALUES ($1,$2,$3,$4)", array($projectPkey, $ownerPkey, uuid4(), $projectName));
    $record = array(
        'facility'  => array('name' => 'Test lab', 'uuid' => uuid4()),
        'apparatus' => array('name' => 'Rig', 'uuid' => uuid4(), 'documents' => array(
            array('type' => 'Picture', 'other_type' => '', 'format' => 'jpg', 'other_format' => '', 'id' => 'Rig photo', 'uuid' => $uJpg,
                'path' => "https://strabospot.org/i/$uJpg/rig%20photo.jpg", 'description' => 'the rig'),
            array('type' => 'Other', 'other_type' => 'Drawing', 'format' => 'png', 'id' => '', 'uuid' => $uPng,
                'path' => "/experimental/api/view_document.php?uuid=$uPng&filename=drawing.png", 'description' => ''),
        )),
        'daq' => array('devices' => array(array('name' => 'LVDT', 'documents' => array(
            array('type' => 'Manual', 'format' => 'pdf', 'id' => 'Manual', 'uuid' => $uMissing, 'path' => "https://strabospot.org/i/$uMissing/manual.pdf"),
        )))),
        'sample' => array('name' => 'S1', 'documents' => array(
            array('type' => 'Picture', 'format' => 'jpg', 'id' => 'Not a picture', 'uuid' => $uFake, 'path' => "https://strabospot.org/i/$uFake/thin.jpg"),
            array('type' => 'Website', 'id' => 'Typed link', 'uuid' => '', 'path' => 'https://example.org/sample-notes'),
            array('type' => '', 'id' => '', 'uuid' => '', 'path' => ''),
        )),
        'experiment' => array('id' => 'FILES-1', 'documents' => array(
            array('type' => 'Picture', 'format' => 'jpg', 'id' => 'Rig photo again', 'uuid' => $uJpg, 'path' => "https://strabospot.org/i/$uJpg/rig%20photo.jpg"),
        )),
        'data' => array('datasets' => array(
            array('data' => 'Time Series', 'type' => 'Data', 'format' => 'csv', 'id' => '', 'uuid' => $uCsv,
                'path' => "/experimental/api/view_document.php?uuid=$uCsv&filename=UC0104.csv", 'rating' => '', 'description' => 'run 1'),
        )),
    );
    $ins = function ($id, $rec) use ($db, $projectPkey, $ownerPkey) {
        $pkey = (int)$db->get_var("SELECT nextval('straboexp.experiment_pkey_seq')");
        $db->prepare_query("INSERT INTO straboexp.experiment (pkey, project_pkey, userpkey, id, uuid, json) VALUES ($1,$2,$3,$4,$5,$6)",
            array($pkey, $projectPkey, $ownerPkey, $id, uuid4(), json_encode($rec)));
        return $pkey;
    };
    $exp1 = $ins('FILES-1', $record);
    $exp2 = $ins('FILES-2', array('experiment' => array('id' => 'FILES-2'), 'data' => array('datasets' => array(
        array('type' => 'Data', 'format' => 'txt', 'id' => 'Other', 'uuid' => $uOther, 'path' => "https://strabospot.org/i/$uOther/other.txt")))));
    // A data file whose record entry has no path: its name is in the upload's own row.
    $uBare = uuid4();
    file_put_contents("$dir/$uBare", "bare"); $made[] = "$dir/$uBare";
    $db->prepare_query("INSERT INTO straboexp.file_holdings (userpkey, uuid, original_filename) VALUES ($1,$2,$3)", array($ownerPkey, $uBare, 'run 7.mat'));
    $exp3 = $ins('FILES-3', array('experiment' => array('id' => 'FILES-3')));
    $exp4 = $ins('FILES-4', array('experiment' => array('id' => 'FILES-4'), 'data' => array('datasets' => array(array('type' => 'Data', 'id' => '', 'uuid' => $uBare, 'path' => '')))));
    $g4 = get("/expdb/experiment/$exp4", $OWNER);
    check("list: an entry without a path takes its name from the upload's row; the file goes out under it", ($g4['json']['files'][0]['filename'] ?? '') === 'run 7.mat'
        && $g4['json']['files'][0]['name'] === 'run 7.mat' && strpos(get("/expdb/experiment/$exp4/file/$uBare", $OWNER)['disposition'], 'run_7.mat') !== false);

    // ---- The list.
    $g = get("/expdb/experiment/$exp1", $OWNER);
    $files = isset($g['json']['files']) && is_array($g['json']['files']) ? $g['json']['files'] : array();
    $by = array(); foreach ($files as $f) $by[$f['name']] = $f;
    check("list: the read still gives the experiment, with a files list", $g['status'] === 200 && $g['json']['pkey'] === $exp1 && isset($g['json']['data']['apparatus']) && isset($g['json']['files']));
    check("list: six files, in the record's order; a file named twice once; an empty entry left out; apparatus / facility uuids are not files",
        array_column($files, 'name') === array('Rig photo', 'drawing.png', 'Manual', 'Not a picture', 'Typed link', 'UC0104.csv'));
    check("list: groups", array_column($files, 'group') === array('Apparatus document', 'Apparatus document', 'Data acquisition document', 'Sample document', 'Sample document', 'Data'));
    $j = $by['Rig photo'] ?? array();
    check("list: a picture has its uuid, file name (decoded), size, is_image and has_thumbnail", ($j['uuid'] ?? '') === $uJpg && $j['filename'] === 'rig photo.jpg'
        && $j['bytes'] === filesize("$dir/$uJpg") && $j['available'] === true && $j['is_image'] === true && $j['has_thumbnail'] === true && $j['kind'] === 'Picture' && $j['description'] === 'the rig');
    $p = $by['drawing.png'] ?? array();
    check("list: the view_document path form gives the name; 'Other' type shows the typed one", ($p['filename'] ?? '') === 'drawing.png' && $p['kind'] === 'Drawing' && $p['is_image'] === true);
    $m = $by['Manual'] ?? array();
    check("list: a file that is not on the server says so (available false, no size)", ($m['uuid'] ?? '') === $uMissing && $m['available'] === false && $m['bytes'] === null && $m['is_image'] === false);
    $n = $by['Not a picture'] ?? array();
    check("list: a .jpg that is not a picture is a file, not an image", ($n['available'] ?? null) === true && $n['is_image'] === false && $n['has_thumbnail'] === false);
    $l = $by['Typed link'] ?? array();
    check("list: a typed link has no uuid and keeps its link", array_key_exists('uuid', $l) && $l['uuid'] === null && $l['link'] === 'https://example.org/sample-notes' && $l['available'] === false);
    $c = $by['UC0104.csv'] ?? array();
    check("list: a data file", ($c['uuid'] ?? '') === $uCsv && $c['group'] === 'Data' && $c['bytes'] === strlen($csv) && $c['format'] === 'csv' && $c['description'] === 'run 1');
    $g3 = get("/expdb/experiment/$exp3", $OWNER);
    check("list: an experiment without files has an empty list", $g3['status'] === 200 && $g3['json']['files'] === array());

    // ---- The file.
    $f = get("/expdb/experiment/$exp1/file/$uCsv", $OWNER);
    check("file: the data file comes whole, with its name and length", $f['status'] === 200 && $f['raw'] === $csv && (int)$f['length'] === strlen($csv)
        && strpos($f['disposition'], 'UC0104.csv') !== false);
    $f = get("/expdb/experiment/$exp1/file/$uJpg", $OWNER);
    check("file: the picture comes whole, as image/jpeg", $f['status'] === 200 && strpos($f['type'], 'image/jpeg') === 0 && md5($f['raw']) === md5_file("$dir/$uJpg")
        && strpos($f['disposition'], 'rig_photo.jpg') !== false);
    check("file: one that is not on the server = 404 in JSON", ($r = get("/expdb/experiment/$exp1/file/$uMissing", $OWNER))['status'] === 404 && $r['json']['Error'] === 'File not found.');
    check("file: another experiment's file = 404, although the owner may read both", get("/expdb/experiment/$exp1/file/$uOther", $OWNER)['status'] === 404
        && get("/expdb/experiment/$exp2/file/$uOther", $OWNER)['status'] === 200);
    check("file: the apparatus uuid is not a file (404)", get("/expdb/experiment/$exp1/file/" . $record['apparatus']['uuid'], $OWNER)['status'] === 404);
    check("file: a uuid that is not one = 400, none = 400, more after it = 400", get("/expdb/experiment/$exp1/file/not-a-uuid", $OWNER)['status'] === 400
        && get("/expdb/experiment/$exp1/file", $OWNER)['status'] === 400 && get("/expdb/experiment/$exp1/file/$uCsv/x", $OWNER)['status'] === 400);
    // Apache itself turns away an encoded slash (404) before the API sees it.
    $r = get("/expdb/experiment/$exp1/file/..%2F..%2Findex.php", $OWNER);
    check("file: a path in place of the uuid is refused and gives no file", in_array($r['status'], array(400, 404), true) && strpos($r['raw'], '<?php') === false);

    // ---- The thumbnail.
    $t = get("/expdb/experiment/$exp1/thumbnail/$uJpg", $OWNER);
    $size = $t['status'] === 200 ? @getimagesizefromstring($t['raw']) : false;
    check("thumbnail: a JPEG 480 wide, the picture's shape kept, far smaller than the picture", $size && $size[2] === IMAGETYPE_JPEG && $size[0] === 480 && $size[1] === 270
        && strlen($t['raw']) < filesize("$dir/$uJpg") && strpos($t['type'], 'image/jpeg') === 0);
    $t = get("/expdb/experiment/$exp1/thumbnail/$uPng", $OWNER);
    $size = $t['status'] === 200 ? @getimagesizefromstring($t['raw']) : false;
    $px = $size ? imagecolorat(imagecreatefromstring($t['raw']), 5, 5) : 0;
    check("thumbnail: a small picture is not enlarged, and a transparent one comes on white", $size && $size[0] === 100 && $size[1] === 60 && (($px >> 16) & 255) > 240 && ($px & 255) > 240);
    check("thumbnail: none for a data file, a non-picture, a missing file, another experiment's file (404)", get("/expdb/experiment/$exp1/thumbnail/$uCsv", $OWNER)['status'] === 404
        && get("/expdb/experiment/$exp1/thumbnail/$uFake", $OWNER)['status'] === 404 && get("/expdb/experiment/$exp1/thumbnail/$uMissing", $OWNER)['status'] === 404
        && get("/expdb/experiment/$exp1/thumbnail/$uOther", $OWNER)['status'] === 404);

    // ---- Who may ask: the experiment read's rule.
    check("access: an outsider gets 404 for the read, the file and the thumbnail, and no bytes of the file", get("/expdb/experiment/$exp1", $OUTSIDER)['status'] === 404
        && ($r = get("/expdb/experiment/$exp1/file/$uCsv", $OUTSIDER))['status'] === 404 && strpos($r['raw'], 'time,load') === false
        && get("/expdb/experiment/$exp1/thumbnail/$uJpg", $OUTSIDER)['status'] === 404);
    check("access: no credentials = 401, wrong password = 401", get("/expdb/experiment/$exp1/file/$uCsv", null)['status'] === 401
        && get("/expdb/experiment/$exp1/thumbnail/$uJpg", 'owner@test.strabospot.org:not-the-password')['status'] === 401);
    $db->prepare_query("UPDATE straboexp.project SET ispublic = true WHERE pkey = $1", array($projectPkey));
    $r = get("/expdb/experiment/$exp1", $OUTSIDER);
    check("access: a public project's experiment, its file and thumbnail are open to an outsider", $r['status'] === 200 && count($r['json']['files']) === 6
        && get("/expdb/experiment/$exp1/file/$uCsv", $OUTSIDER)['raw'] === $csv && get("/expdb/experiment/$exp1/thumbnail/$uJpg", $OUTSIDER)['status'] === 200);
    $db->prepare_query("UPDATE straboexp.project SET ispublic = false WHERE pkey = $1", array($projectPkey));
    check("access: private again, refused again", get("/expdb/experiment/$exp1/file/$uCsv", $OUTSIDER)['status'] === 404);
    check("write verbs are refused, the file is still there", get("/expdb/experiment/$exp1/file/$uCsv", $OWNER, 'DELETE')['status'] === 400
        && get("/expdb/experiment/$exp1/file/$uCsv", $OWNER, 'POST')['status'] === 400 && is_file("$dir/$uCsv"));

    // ---- Calls that were there before.
    $pdf = get("/expdb/experiment/$exp1/pdf", $OWNER);
    check("the PDF call still answers a PDF; /pdf/extra and an unknown word are still 400", $pdf['status'] === 200 && substr($pdf['raw'], 0, 5) === '%PDF-'
        && get("/expdb/experiment/$exp1/pdf/extra", $OWNER)['status'] === 400 && get("/expdb/experiment/$exp1/json", $OWNER)['status'] === 400);

    // ---- The name out of a path.
    check("name of a path", exp_files_name_of('https://strabospot.org/i/abc/Red%20Perthite.pdf') === 'Red Perthite.pdf'
        && exp_files_name_of('/experimental/api/view_document.php?uuid=x&filename=All_pol copy.png') === 'All_pol copy.png'
        && exp_files_name_of('/experimental/api/view_document.php?uuid=x') === null && exp_files_name_of('') === null && exp_files_name_of(null) === null);
} finally {
    foreach ($made as $f) @unlink($f);
    if (!empty($uBare)) $db->prepare_query("DELETE FROM straboexp.file_holdings WHERE uuid = $1 AND userpkey = $2", array($uBare, $ownerPkey));
    if ($projectPkey > 0) {
        $db->prepare_query("DELETE FROM straboexp.experiment WHERE project_pkey = $1 AND userpkey = $2", array($projectPkey, $ownerPkey));
        $db->prepare_query("DELETE FROM straboexp.project WHERE pkey = $1 AND userpkey = $2", array($projectPkey, $ownerPkey));
    }
}

echo "\n" . (count($failures) === 0 ? "ALL PASS" : count($failures) . " FAILED:\n  - " . implode("\n  - ", $failures)) . "\n";
exit(count($failures) === 0 ? 0 : 1);
