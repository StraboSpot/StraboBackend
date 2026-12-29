<?php
/**
 * File: check_field.php
 * Description: Compares the collaborator list of every StraboField project that is
 *              (or was) in a research group with the group itself
 *              (researchgroups/lib/RgField.php), and prints each difference.
 *              Reads only, unless --fix is given, which puts the lists right.
 *
 *              Usage: docker exec strabo-php php /srv/app/www/researchgroups/tools/check_field.php [--fix]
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
require_once 'researchgroups/lib/RgField.php';

$db->get_var('SELECT 1');
$ms = new MsDb($db);
$found = RgField::check($ms);
foreach ($found as $f) {
	echo $f['text'] . "\n";
}
if (count($found) > 0 && in_array('--fix', $argv, true)) {
	foreach (array_unique(array_column($found, 'key')) as $key) {
		$ms->begin();
		RgField::refresh($ms, $key);
		$ms->commit();
	}
	$found = RgField::check($ms);
	echo count($found) === 0 ? "All put right.\n" : count($found) . " left.\n";
}
echo count($found) === 0 ? "Lists and groups agree.\n" : count($found) . " difference(s).\n";
exit(count($found) === 0 ? 0 : 1);
