<?php
/**
 * File: microdb/lib/viewer_package.php
 * Description: The "viewer package" of a StraboMicro project: only the files
 *              the StraboMicro web viewer reads, for showing a project
 *              offline (the app keeps the unzipped folder and points the
 *              viewer at it). Much smaller than the .smz: the original
 *              images, the PDF and the associated files are left out.
 *
 *              Two kinds of project folder (straboMicroFiles/<pkey>):
 *              - "tiles": StraboMicro2 uploads. The viewer reads
 *                project.json, tiles/, tilesAffine/, compositeThumbnails/.
 *              - "single": StraboMicro version 1 uploads. The viewer reads
 *                project.json, uiImages/ (the 2000 to 2500 px display
 *                copies every v1 coordinate refers to) and
 *                compositeThumbnails/. On the server those live only inside
 *                project.zip (webImages/ are smaller copies the viewer does
 *                not use), so they are taken from it.
 *
 *              Used by GET /microdb/viewerProject/{id} (strabomicroclass.php
 *              getViewerProject). No access rule here: the caller has
 *              already found a project the user may read.
 *
 * @package    StraboSpot Web Site
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

/** The folders of a "tiles" project the viewer reads */
const MICRO_VIEWER_TILE_FOLDERS = array('tiles', 'tilesAffine', 'compositeThumbnails');
/** The folders of a "single" (version 1) project the viewer reads, inside project.zip */
const MICRO_VIEWER_SINGLE_FOLDERS = array('uiImages', 'compositeThumbnails');

/** Bytes and file count of everything under $path (0, 0 when it is missing) */
function micro_viewer_folder_size($path) {
	$bytes = 0; $files = 0;
	if (is_file($path)) return array((int)filesize($path), 1);
	if (!is_dir($path)) return array(0, 0);
	$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
	foreach ($walk as $f) {
		if ($f->isFile()) { $bytes += $f->getSize(); $files++; }
	}
	return array($bytes, $files);
}

/**
 * The entries of project.zip the viewer reads for a version 1 project:
 * <anything>/uiImages/<file> and <anything>/compositeThumbnails/<file>.
 * Returns array(array(name, size, folder, file), ...).
 */
function micro_viewer_single_entries($zipPath) {
	$out = array();
	if (!is_file($zipPath) || !class_exists('ZipArchive')) return $out;
	$zip = new ZipArchive();
	if ($zip->open($zipPath) !== true) return $out;
	for ($i = 0; $i < $zip->numFiles; $i++) {
		$st = $zip->statIndex($i);
		if (!$st) continue;
		if (!preg_match('#^[^/]+/(' . implode('|', MICRO_VIEWER_SINGLE_FOLDERS) . ')/([^/]+)$#', $st['name'], $m)) continue;
		// A file name is one path segment and nothing that climbs out
		if ($m[2] === '.' || $m[2] === '..') continue;
		$out[] = array('name' => $st['name'], 'size' => (int)$st['size'], 'folder' => $m[1], 'file' => $m[2]);
	}
	$zip->close();
	return $out;
}

/**
 * What the package of the project folder $src would hold, or null when the
 * folder has nothing the viewer can show.
 * Returns array('kind' => 'tiles'|'single', 'bytes' => int, 'files' => int).
 */
function micro_viewer_package_info($src) {
	if (!is_file("$src/project.json")) return null;
	list($bytes, $files) = micro_viewer_folder_size("$src/project.json");
	if (is_dir("$src/tiles")) {
		foreach (MICRO_VIEWER_TILE_FOLDERS as $folder) {
			list($b, $n) = micro_viewer_folder_size("$src/$folder");
			$bytes += $b; $files += $n;
		}
		return array('kind' => 'tiles', 'bytes' => $bytes, 'files' => $files);
	}
	$entries = micro_viewer_single_entries("$src/project.zip");
	$images = 0;
	foreach ($entries as $e) {
		$bytes += $e['size']; $files++;
		if ($e['folder'] === 'uiImages') $images++;
	}
	if ($images === 0) return null;
	return array('kind' => 'single', 'bytes' => $bytes, 'files' => $files);
}

/**
 * Build the package: $workDir/$folderName.zip holding one folder,
 * $folderName, laid out as the viewer reads it. project.json carries the
 * StraboSamples overlay (as the other downloads). The images are stored, not
 * compressed again (they are webp / jpg / png already).
 * Returns the zip's path, or null when nothing could be built.
 */
function micro_viewer_package_build($db, $src, $workDir, $folderName, $ownerPkey) {
	$info = micro_viewer_package_info($src);
	if ($info === null) return null;
	$dir = "$workDir/$folderName";
	if (!@mkdir($dir, 0777, true)) return null;

	require_once __DIR__ . '/sample_overlay.php';
	micro_sample_overlay_write_json($db, "$src/project.json", "$dir/project.json", (int)$ownerPkey);

	if ($info['kind'] === 'tiles') {
		// Links, not copies: zip follows them
		foreach (MICRO_VIEWER_TILE_FOLDERS as $folder) {
			if (is_dir("$src/$folder")) @symlink("$src/$folder", "$dir/$folder");
		}
	} else {
		$zip = new ZipArchive();
		if ($zip->open("$src/project.zip") !== true) return null;
		foreach (micro_viewer_single_entries("$src/project.zip") as $e) {
			if (!is_dir("$dir/{$e['folder']}")) @mkdir("$dir/{$e['folder']}", 0777, true);
			$in = $zip->getStream($e['name']);
			if (!$in) continue;
			$outFile = fopen("$dir/{$e['folder']}/{$e['file']}", 'wb');
			if ($outFile) { stream_copy_to_stream($in, $outFile); fclose($outFile); }
			fclose($in);
		}
		$zip->close();
	}

	$zipPath = "$workDir/$folderName.zip";
	exec("cd " . escapeshellarg($workDir) . " && zip -r -q -0 " . escapeshellarg("$folderName.zip") . " " . escapeshellarg($folderName), $o, $rc);
	if ($rc !== 0 || !is_file($zipPath)) return null;
	return $zipPath;
}
