<?php
/**
 * File: samplesdb/tools/sesar_compare_worker.php
 * Description: Works through one background run of "Compare with SESAR"
 *              (includes/sesar/SesarCompareRun.php). CLI only; started by
 *              sesar_compare.php, and again by exportjobs/worker.php --sweep
 *              when it died.
 *
 *                php samplesdb/tools/sesar_compare_worker.php --run=<uuid>
 *
 *              Log: sesar_compare.log beside the export worker's log.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(__DIR__ . '/../..');
$_SERVER['DOCUMENT_ROOT'] = getcwd();
if (!isset($argv[1]) || !preg_match('/^--run=([0-9a-f-]{36})$/i', $argv[1], $m)) {
	fwrite(STDERR, "Usage: php samplesdb/tools/sesar_compare_worker.php --run=<uuid>\n");
	exit(2);
}
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'includes/sesar/SesarCompareRun.php';

$log = function ($text) { echo '[' . date('Y-m-d H:i:s') . '] ' . $text . "\n"; };
try {
	$client = new SesarClient();
	$compare = SesarCompareRun::compare($db, $neodb, $client, new SesarConnection($db, $client));
	(new SesarCompareRun($db, $client->environment()))->work(strtolower($m[1]), array($compare, 'apply'), $log);
} catch (Throwable $e) {
	$log('worker error, run ' . $m[1] . ': ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
	exit(1);
}
