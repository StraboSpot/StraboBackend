<?php
/**
 * File: download_doi_experiment.php
 * Description: One experiment of a published (DOI) StraboExperimental project, as JSON.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

chdir($_SERVER['DOCUMENT_ROOT']);

include("softlogincheck.php");
include("prepare_connections.php");
require_once(__DIR__ . '/lib/doi_project.php');

$found = exp_doi_project($db, $_GET['p'] ?? '');
$want = $_GET['e'] ?? '';
$out = null;
if ($found !== null && is_string($want) && $want !== '') {
	foreach ($found->project->experiments as $e) {
		if (($e->metadata->uuid ?? null) === $want) { $out = $e; break; }
	}
}
if ($out === null) {
	http_response_code(404);
	die("Experiment not found.");
}

$name = preg_replace('/[^A-Za-z0-9\-_]/', '', str_replace(' ', '_', (string)($out->metadata->name ?? '')));
unset($out->metadata);
$out = json_encode($out, JSON_PRETTY_PRINT);
header("Content-Type: application/json");
header("Content-Disposition: attachment; filename=" . ($name !== '' ? $name : 'experiment') . ".json");
header("Content-Length: " . strlen($out));
echo $out;
