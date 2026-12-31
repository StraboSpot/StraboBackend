<?php
/**
 * File: doi_project.php
 * Description: Reads the frozen copy of a published (DOI) StraboExperimental project.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

/**
 * The dois row and the saved project of one published project, or null.
 * Only rows of type "experimental": the other apps have pages of their own.
 */
function exp_doi_project($db, $uuid) {
	if (!is_string($uuid) || !preg_match('/^[0-9A-Za-z][0-9A-Za-z\-]*$/D', $uuid)) return null;
	$row = $db->get_row_prepared("SELECT pkey, uuid, doi, user_pkey, project_name FROM dois WHERE uuid = $1 AND doi_type = 'experimental'", array($uuid));
	if (empty($row->pkey)) return null;
	$file = dirname(__DIR__, 2) . "/doi/doiFiles/$uuid/project.json";
	if (!is_file($file)) return null;
	$project = json_decode((string)file_get_contents($file));
	if (!is_object($project)) return null;
	if (!isset($project->experiments) || !is_array($project->experiments)) $project->experiments = array();
	return (object)array('row' => $row, 'project' => $project);
}

/** The DOI as a web address, or an empty text when what was typed in is not a DOI. */
function exp_doi_link($doi) {
	return preg_match('#\b(10\.\d{4,9}/[^\s"<>]+)#', (string)$doi, $m) ? 'https://doi.org/' . $m[1] : '';
}
