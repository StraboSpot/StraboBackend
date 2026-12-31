<?php
/**
 * File: upload_stage.php
 * Description: A StraboMicro upload is unpacked and checked in a folder of its
 *              own before the stored project is touched (2026-12-31: a damaged
 *              file used to delete the project and leave nothing). Used by the
 *              delete-and-recreate paths of microdb and jwtmicrodb.
 *
 *              The working folders (_staging_*, _trash_*) are never served
 *              (root .htaccess).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/micro_text.php';

/**
 * Unpack $zip and check it. $straboId must have passed StraboMicro::isProjectId().
 * Returns array(dir, json), project.json at the top of dir and json as it was
 * uploaded, or null (nothing left behind) when the file is not a whole project.
 */
function micro_stage_upload($zip, $straboId) {
	if (!is_string($zip) || !is_file($zip)) return null;
	$dir = $_SERVER['DOCUMENT_ROOT'] . '/straboMicroFiles/_staging_' . bin2hex(random_bytes(8));
	if (!mkdir($dir)) return null;
	$out = array();
	exec('/usr/bin/unzip ' . escapeshellarg($zip) . ' -d ' . escapeshellarg($dir), $out, $exit);
	$inner = "$dir/$straboId";
	if (is_dir($inner)) {
		exec('/bin/mv ' . escapeshellarg($inner) . '/* ' . escapeshellarg($dir));
		exec('/bin/rm -r ' . escapeshellarg($inner));
	}
	$json = is_file("$dir/project.json") ? file_get_contents("$dir/project.json") : false;
	$project = $json === false ? null : json_decode(micro_json_to_utf8($json));
	// unzip answers 0 (fine) or 1 (small warnings); from 2 on the archive is damaged
	if ($exit > 1 || !is_object($project) || !isset($project->id) || $project->id == '') {
		exec('rm -rf ' . escapeshellarg($dir));
		return null;
	}
	return array('dir' => $dir, 'json' => $json);
}

/**
 * Move the files of the stored project out of the way of deleteProject, which
 * removes the project's folder. Returns the new place, or null when there are none.
 */
function micro_set_files_aside($db, $userpkey, $straboId) {
	$pkey = $db->get_var_prepared("SELECT id FROM micro_projectmetadata WHERE userpkey = $1 AND strabo_id = $2", array((int)$userpkey, (string)$straboId));
	if ($pkey === null || $pkey === '') return null;
	$root = $_SERVER['DOCUMENT_ROOT'] . '/straboMicroFiles';
	$from = "$root/" . (int)$pkey;
	$to = "$root/_trash_" . (int)$pkey . '_' . bin2hex(random_bytes(4));
	return (is_dir($from) && rename($from, $to)) ? $to : null;
}

/** The new upload is in: the files set aside can go. */
function micro_drop_set_aside($dir) {
	if ($dir !== null && is_dir($dir) && strpos(basename($dir), '_trash_') === 0) {
		exec('rm -rf ' . escapeshellarg($dir));
	}
}
