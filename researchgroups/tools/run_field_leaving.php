<?php
/**
 * File: run_field_leaving.php
 * Description: The StraboField projects whose day has come leave their
 *              research groups; the groups get their copies
 *              (researchgroups/lib/RgFieldLeaving.php). Started by the site
 *              when a project may leave at once, and by cron every hour for
 *              those that wait some days:
 *
 *              docker exec -u www-data strabo-php php /srv/app/www/researchgroups/tools/run_field_leaving.php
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
$_SERVER['DOCUMENT_ROOT'] = getcwd();
set_time_limit(0);
ini_set('memory_limit', '4G');
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'researchgroups/lib/RgProjects.php';

$db->get_var('SELECT 1');
foreach (RgFieldLeaving::run($db, $neodb) as $id => $how) {
	echo date('Y-m-d H:i:s') . " group project $id: $how\n";
}
