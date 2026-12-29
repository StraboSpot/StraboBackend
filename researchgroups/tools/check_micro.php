<?php
/**
 * File: check_micro.php
 * Description: Compares the member list of every StraboMicro project that is
 *              (or was) in a research group with the group itself
 *              (microsync/lib/MsGroups.php), and prints each difference.
 *              Reads only, unless --fix is given, which puts the lists right.
 *
 *              Usage: docker exec strabo-php php /srv/app/www/researchgroups/tools/check_micro.php [--fix]
 *              Exits 0 when there is no difference (left), 1 otherwise.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(404);
	exit;
}
chdir(dirname(__DIR__, 2));
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'microsync/lib/MsGroups.php';

$db->get_var('SELECT 1');
$ms = new MsDb($db);
$found = MsGroups::check($ms);
foreach ($found as $f) {
	echo $f['text'] . "\n";
}
if (count($found) > 0 && in_array('--fix', $argv, true)) {
	foreach (array_unique(array_column($found, 'pid')) as $pid) {
		$ms->begin();
		MsGroups::refresh($ms, $pid, null);
		$ms->commit();
	}
	$found = MsGroups::check($ms);
	echo count($found) === 0 ? "All put right.\n" : count($found) . " left.\n";
}
echo count($found) === 0 ? "Lists and groups agree.\n" : count($found) . " difference(s).\n";
exit(count($found) === 0 ? 0 : 1);
