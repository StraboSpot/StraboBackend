<?php
/**
 * File: safe_map_input.php
 * Description: Checks the address values the older map and search pages put into
 *              their database queries (doi, search, fieldland, spotdetails,
 *              publicmaps, eratosthenes). Include it before anything else.
 *              A value that is not what the page expects ends the request.
 *
 *                datasetid, dsets, dsids   numbers, commas and "-" (17, 17,18 or 3-17)
 *                env                       numbers and commas (left,top,right,bottom)
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

foreach (array('datasetid' => '/^[0-9]+(?:[-,][0-9]+)*\z/', 'sdatasetid' => '/^[0-9]+(?:[-,][0-9]+)*\z/', 'dsets' => '/^[0-9]+(?:[-,][0-9]+)*\z/',
	'dsids' => '/^[0-9]+-[0-9]+\z/', 'env' => '/^[-+0-9.eE, ]*\z/') as $safeName => $safePattern) {
	if (!isset($_GET[$safeName]) || $_GET[$safeName] === '') continue;
	if (!is_string($_GET[$safeName]) || !preg_match($safePattern, $_GET[$safeName])) {
		http_response_code(400);
		exit("Invalid $safeName.");
	}
}
unset($safeName, $safePattern);
