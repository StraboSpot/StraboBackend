<?php
/**
 * File: experimental/lib/experiment_files.php
 * Description: The files of one StraboExperimental experiment (data files and
 *              documents), read from the experiment's own record, for the
 *              /expdb/ REST API (2026-12-13, for showing an experiment in the
 *              Field app without a connection):
 *
 *                GET /expdb/experiment/{pkey}                    "files": [...]
 *                GET /expdb/experiment/{pkey}/file/{uuid}        the file
 *                GET /expdb/experiment/{pkey}/thumbnail/{uuid}   a small JPEG
 *
 *              The record (straboexp.experiment.json) is the source, not the
 *              split tables (straboexp.dataset / document): those stop at
 *              older experiments, so a newer experiment's files are only in
 *              its record.
 *
 *              A file is named in five places of a record:
 *                apparatus.documents[]          "Apparatus document"
 *                daq.devices[].documents[]      "Data acquisition document"
 *                sample.documents[]             "Sample document"
 *                experiment.documents[]         "Protocol document"
 *                data.datasets[]                "Data"
 *              (apparatus.uuid and facility.uuid name the apparatus and the
 *              facility, not a file.)
 *
 *              Who may ask is decided by the caller (exp_read_experiment). A
 *              file is given only when the experiment's record names it.
 *
 * @package    StraboExperimental
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 */

if (!function_exists('exp_files_list')) {

define('EXP_FILES_THUMB_MAX_PIXELS', 60000000);   // larger pictures are not opened for scaling

/** Where StraboExperimental keeps an uploaded file (by bare uuid), or null for a uuid that is not one. */
function exp_files_path($uuid) {
    if (!is_string($uuid) || !preg_match('/^[a-zA-Z0-9\-]{36}$/', $uuid)) return null;
    return dirname(__DIR__) . "/expimages/$uuid";
}

/**
 * Every file the experiment's record names, in the record's order.
 *
 * @param object|array $data the experiment's record (exp_read_experiment()->data)
 * @param object|null  $db   when given, a file whose record entry has no path
 *                           gets its name from the upload's own row
 *                           (straboexp.file_holdings)
 * @return array of arrays: uuid, group, name, kind, format, description,
 *               filename, link, available, bytes, is_image, has_thumbnail
 */
function exp_files_list($data, $db = null) {
    $data = json_decode(json_encode($data), true);
    if (!is_array($data)) return array();
    $found = array();   // [group, entry]
    $take = function ($list, $group) use (&$found) {
        if (!is_array($list)) return;
        foreach ($list as $entry) if (is_array($entry)) $found[] = array($group, $entry);
    };
    $at = function ($a, $k) { return (is_array($a) && isset($a[$k])) ? $a[$k] : null; };
    $take($at($at($data, 'apparatus'), 'documents'), 'Apparatus document');
    $devices = $at($at($data, 'daq'), 'devices');
    if (is_array($devices)) foreach ($devices as $d) $take($at($d, 'documents'), 'Data acquisition document');
    $take($at($at($data, 'sample'), 'documents'), 'Sample document');
    $take($at($at($data, 'experiment'), 'documents'), 'Protocol document');
    $take($at($at($data, 'data'), 'datasets'), 'Data');

    $t = function ($v) { if (!is_scalar($v)) return null; $v = trim((string)$v); return $v === '' ? null : $v; };
    $files = array();
    $seen = array();
    foreach ($found as $pair) {
        list($group, $e) = $pair;
        $uuid = $t($at($e, 'uuid'));
        $path = $t($at($e, 'path'));
        if ($uuid !== null && exp_files_path($uuid) === null) $uuid = null;
        if ($uuid === null && $path === null) continue;          // an entry without a file
        if ($uuid !== null) {
            if (isset($seen[$uuid])) continue;                   // the same upload named twice
            $seen[$uuid] = true;
        }
        $filename = exp_files_name_of($path);
        if ($filename === null && $uuid !== null && $db !== null) {
            $filename = $t($db->get_var_prepared(
                "SELECT original_filename FROM straboexp.file_holdings WHERE uuid = $1 ORDER BY pkey DESC LIMIT 1", array($uuid)));
        }
        $local = $uuid !== null ? exp_files_path($uuid) : null;
        $available = $local !== null && is_file($local) && filesize($local) > 0;
        $isImage = false;
        $hasThumb = false;
        if ($available) {
            $info = @getimagesize($local);
            if ($info && in_array($info[2], array(IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP), true)) {
                $isImage = true;
                $hasThumb = ($info[0] * $info[1] <= EXP_FILES_THUMB_MAX_PIXELS);
            }
        }
        $type = $t($at($e, 'type'));
        $other = $t($at($e, 'other_type'));
        if ($type !== null && strcasecmp($type, 'Other') === 0 && $other !== null && !ctype_digit($other)) $type = $other;
        $format = $t($at($e, 'format'));
        $otherFormat = $t($at($e, 'other_format'));
        if ($format !== null && strcasecmp($format, 'Other') === 0 && $otherFormat !== null) $format = $otherFormat;
        $name = $t($at($e, 'id'));
        if ($name === null) $name = $filename !== null ? $filename : 'Unnamed file';
        $files[] = array(
            'uuid'          => $uuid,
            'group'         => $group,
            'name'          => $name,
            'kind'          => $type,
            'format'        => $format,
            'description'   => $t($at($e, 'description')),
            'filename'      => $filename,
            // A link the scientist typed in (not an upload): the app can only open it with a connection.
            'link'          => ($uuid === null && $path !== null && preg_match('#^https?://#i', $path)) ? $path : null,
            'available'     => $available,
            'bytes'         => $available ? (int)filesize($local) : null,
            'is_image'      => $isImage,
            'has_thumbnail' => $hasThumb,
        );
    }
    return $files;
}

/**
 * The file's own name out of what a record keeps as its path: either
 * https://.../i/<uuid>/<name> or /experimental/api/view_document.php?uuid=..&filename=<name>.
 */
function exp_files_name_of($path) {
    if (!is_string($path) || trim($path) === '') return null;
    $query = parse_url($path, PHP_URL_QUERY);
    if (is_string($query) && $query !== '') {
        parse_str($query, $q);
        if (isset($q['filename']) && is_string($q['filename']) && trim($q['filename']) !== '') return trim($q['filename']);
    }
    $p = parse_url($path, PHP_URL_PATH);
    if (!is_string($p) || $p === '') return null;
    $name = trim(rawurldecode(basename($p)));
    if ($name === '' || strcasecmp($name, 'view_document.php') === 0) return null;
    return $name;
}

/** One file of the list by its uuid, or null when the record does not name it. */
function exp_files_find($data, $uuid, $db = null) {
    if (exp_files_path($uuid) === null) return null;
    foreach (exp_files_list($data, $db) as $f) {
        if ($f['uuid'] !== null && strcasecmp($f['uuid'], $uuid) === 0) return $f;
    }
    return null;
}

/**
 * A small JPEG of a picture: its longest side at most $max pixels, never
 * enlarged, on white (a transparent PNG would turn black otherwise).
 *
 * @return string|null the JPEG's bytes, or null when the file is not a
 *                     picture this can open
 */
function exp_files_thumbnail($path, $max = 320, $quality = 85) {
    if (!is_file($path) || filesize($path) <= 0) return null;
    $info = @getimagesize($path);
    if (!$info || !in_array($info[2], array(IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP), true)) return null;
    if ($info[0] * $info[1] > EXP_FILES_THUMB_MAX_PIXELS) return null;
    $src = @imagecreatefromstring(file_get_contents($path));
    if (!$src) return null;
    $w = imagesx($src);
    $h = imagesy($src);
    $scale = min(1, $max / max($w, $h));
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    ob_start();
    imagejpeg($dst, null, $quality);
    $bytes = ob_get_clean();
    return ($bytes === false || $bytes === '') ? null : $bytes;
}

}
