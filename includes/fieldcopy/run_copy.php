<?php
/**
 * File: includes/fieldcopy/run_copy.php
 * Description: Makes one project copy. Command line only; FieldCopyJob::start()
 *              starts it in the background (php run_copy.php <field_copy pkey>).
 *              Progress and the result go into the field_copy row, which
 *              field_copy.php shows.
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
require_once __DIR__ . '/FieldCopyJob.php';

$pkey = (int)($argv[1] ?? 0);
if ($pkey <= 0) { fwrite(STDERR, "No job given.\n"); exit(1); }
$ok = FieldCopyJob::run($db, $neodb, $pkey);
echo $ok ? "OK\n" : "FAILED or not queued\n";
exit($ok ? 0 : 1);
