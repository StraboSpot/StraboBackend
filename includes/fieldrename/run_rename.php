<?php
/**
 * File: includes/fieldrename/run_rename.php
 * Description: After a project or dataset was renamed on the website: writes the new name into the search text of
 *              every spot (PG mirror keywords and the search index). Command line only; FieldRename starts it in
 *              the background (php run_rename.php <field_rename pkey>). Also the worker after a dataset was moved to
 *              another project (FieldMoveDataset).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

if (php_sapi_name() !== 'cli') { http_response_code(404); exit("Not found."); }

$root = dirname(__DIR__, 2);
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;
set_time_limit(0);
ini_set('memory_limit', '4G');

require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once __DIR__ . '/FieldRename.php';

$pkey = (int)($argv[1] ?? 0);
if ($pkey <= 0) { fwrite(STDERR, "No job given.\n"); exit(1); }
// (a row of kind "move" is a dataset moved to another project: includes/fieldmove/)
$kind = (string)$db->get_var_prepared("select kind from field_rename where pkey = $1", array($pkey));
if ($kind === 'move') {
	require_once dirname(__DIR__) . '/fieldmove/FieldMoveDataset.php';
	$fm = new FieldMoveDataset($db, $neodb);
	$ok = $fm->refresh($pkey);
} else {
	$fr = new FieldRename($db, $neodb);
	$ok = $fr->refresh($pkey);
}
echo $ok ? "OK\n" : "FAILED or not queued\n";
exit($ok ? 0 : 1);
