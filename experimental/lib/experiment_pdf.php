<?php
/**
 * File: experimental/lib/experiment_pdf.php
 * Description: One experiment as a PDF, for every door that serves it: the
 *              website download (experimental/api/download_pdf.php) and the
 *              API (GET /expdb/experiment/{pkey}/pdf). Who may read the
 *              experiment is decided by the caller before this is reached.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

if (!function_exists('exp_pdf_experiment')) {

require_once __DIR__ . '/sample_overlay.php';
require_once __DIR__ . '/ExperimentPDF.php';

/**
 * Build the PDF of one experiment.
 *
 * @param object $experimentData the experiment's stored JSON, decoded, with
 *                               the StraboSamples overlay already applied
 * @param string $experimentId   the experiment's own id (its name in the lab)
 * @param string $projectName
 * @param int    $ownerPkey      the experiment's owner (the linked sample is
 *                               kept under the owner)
 * @return array [ExperimentPDF ready for Output(), file name]
 * @throws Exception when the PDF cannot be made
 */
function exp_pdf_experiment($experimentData, $experimentId, $projectName, $ownerPkey)
{
    $pdf = new ExperimentPDF();
    $pdf->setExperimentData($experimentData, $experimentId, $projectName);
    // Clickable drill-down into the linked StraboSamples record (keyed on
    // the experiment OWNER: the spine PK is composite (id, userpkey)).
    if (!empty($experimentData->sample->strabo_id)) {
        $pdf->setSamplesLink(experimental_samples_detail_url(experimental_sample_owner($experimentData->sample, $ownerPkey), $experimentData->sample->strabo_id));
    }
    $pdf->generate();

    $filename = 'experiment';
    if (!empty($experimentId)) {
        $filename = preg_replace('/[^a-zA-Z0-9_-]/', '_', $experimentId);
    }
    $filename .= '_' . date('Y-m-d') . '.pdf';
    return array($pdf, $filename);
}

} // function_exists guard
