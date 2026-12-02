<?php
/**
 * File: includes/fieldorganize/run_organize.php
 * Description: Makes one change to the datasets of a project (merge, move or undo). Command line only; FieldOrganizeJob
 *              starts it in the background (php run_organize.php <field_organize pkey>).
 *              Progress and the result go into the field_organize row, which
 *              field_organize.php shows.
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
require_once __DIR__ . '/FieldOrganizeJob.php';

$pkey = (int)($argv[1] ?? 0);
if ($pkey <= 0) { fwrite(STDERR, "No job given.\n"); exit(1); }
$ok = FieldOrganizeJob::run($db, $neodb, $pkey);
echo $ok ? "OK\n" : "FAILED or not queued\n";
exit($ok ? 0 : 1);
