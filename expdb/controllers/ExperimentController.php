<?php
/**
 * File: ExperimentController.php
 * Description: GET /expdb/experiment/{pkey}: read-only StraboExperimental experiment
 *              for API clients (the StraboField app follows the experiment_pkey in
 *              a download's strabosamples_linked key). Logic and access rule:
 *              experimental/lib/experiment_read.php.
 *
 * @package    StraboExperimental
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 */
class ExperimentController extends MyController
{
	public function getAction($request) {
		if (!isset($request->url_elements[2]) || !ctype_digit((string)$request->url_elements[2])) {
			header("Bad Request", true, 400);
			return array("Error" => "Experiment pkey (a number) must be provided");
		}
		$sub = isset($request->url_elements[3]) ? (string)$request->url_elements[3] : '';
		if (($sub !== '' && $sub !== 'pdf') || isset($request->url_elements[4])) {
			header("Bad Request", true, 400);
			return array("Error" => ($sub !== 'pdf' ? $sub : $request->url_elements[4]) . " not supported.");
		}
		require_once __DIR__ . '/../../experimental/lib/experiment_read.php';
		$e = $this->expclass;
		$data = exp_read_experiment($e->db, $e->neodb, (int)$e->userpkey, (int)$request->url_elements[2]);
		if ($data === null) {
			header("Not Found", true, 404);
			return array("Error" => "Experiment not found.");
		}
		if ($sub === 'pdf') return $this->pdf($data);
		return $data;
	}

	/**
	 * GET /expdb/experiment/{pkey}/pdf: the experiment as a PDF, the same
	 * document the website's Download PDF gives, for whoever may read the
	 * experiment through this API (its owner, anybody when the project is
	 * public, and a person who reaches it through a linked sample).
	 * The PDF is the whole answer (Content-Type: application/pdf); an error
	 * is answered in JSON like every other call.
	 *
	 * @param object $data what exp_read_experiment() gave
	 */
	private function pdf($data) {
		if (!isset($data->data) || !is_object($data->data) || count(get_object_vars($data->data)) === 0) {
			header("Not Found", true, 404);
			return array("Error" => "This experiment has no data to make a PDF from.");
		}
		require_once __DIR__ . '/../../experimental/lib/experiment_pdf.php';
		try {
			list($pdf, $filename) = exp_pdf_experiment($data->data, $data->experiment_id, $data->project_name, (int)$data->owner_pkey);
			$bytes = $pdf->Output('S');
		} catch (Exception $ex) {
			header("Internal Server Error", true, 500);
			return array("Error" => "The PDF could not be made.");
		}
		header('Content-Type: application/pdf');
		header('Content-Disposition: inline; filename="' . $filename . '"');
		header('Content-Length: ' . strlen($bytes));
		header('Cache-Control: private, no-store');
		echo $bytes;
		exit();
	}

	public function postAction($request) {
		header("Bad Request", true, 400);
		return array("Error" => "Read only.");
	}

	public function deleteAction($request) {
		header("Bad Request", true, 400);
		return array("Error" => "Read only.");
	}
}
