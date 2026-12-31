<?php
/**
 * safe_rm.php: the only way a test should delete a folder.
 *
 * A path built from a value that came back empty turns "rm -rf" on one project
 * into "rm -rf" on the whole site (this happened on 2026-12-31). So: the path
 * must name something strictly inside one of the folders below, with no empty
 * part, no "." or ".." and no slash at the end. Anything else is refused.
 */
function safe_rm_allowed($path) {
	if (!is_string($path) || !preg_match('#^(/[A-Za-z0-9_][A-Za-z0-9_.\-]*)+$#D', $path)) return false;
	$w = '/srv/app/www/';
	foreach (array('/tmp/', $w . 'straboMicroFiles/', $w . 'ziptemp/', $w . 'ogrtemp/', $w . 'fieldZips/', $w . 'doi/doiFiles/',
		$w . 'straboMicroView/smzFiles/', $w . 'microsync_data/') as $parent) {
		if (strncmp($path, $parent, strlen($parent)) !== 0) continue;
		// The folders the server keeps for itself are not one test's to remove.
		return !in_array(substr($path, strlen($parent)), array('_archive', '_deleted', '_staging', '0'), true);
	}
	return false;
}
function safe_rm($path) {
	if (!safe_rm_allowed($path)) {
		echo "  REFUSED to delete " . var_export($path, true) . "\n";
		return false;
	}
	if (is_dir($path)) exec('rm -rf ' . escapeshellarg($path));
	return true;
}
