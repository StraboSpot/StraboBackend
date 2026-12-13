<?php
/**
 * File: ExperimentController.php
 * Description: GET /expdb/experiment/{pkey}: read-only StraboExperimental experiment
 *              for API clients (the StraboField app follows the experiment_pkey in
 *              a download's strabosamples_linked key), with the list of its files.
 *              .../pdf the experiment as a PDF, .../file/{uuid} one of its files,
 *              .../thumbnail/{uuid} a small JPEG of one of its pictures.
 *              Logic and access rule: experimental/lib/experiment_read.php,
 *              files: experimental/lib/experiment_files.php.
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
		$arg = isset($request->url_elements[4]) ? (string)$request->url_elements[4] : '';
		$takesFile = ($sub === 'file' || $sub === 'thumbnail');
		if (!in_array($sub, array('', 'pdf', 'file', 'thumbnail'), true)) {
			header("Bad Request", true, 400);
			return array("Error" => $sub . " not supported.");
		}
		if ((!$takesFile && $arg !== '') || isset($request->url_elements[5])) {
			header("Bad Request", true, 400);
			return array("Error" => ($takesFile ? $request->url_elements[5] : $arg) . " not supported.");
		}
		if ($takesFile && !preg_match('/^[a-zA-Z0-9\-]{36}$/', $arg)) {
			header("Bad Request", true, 400);
			return array("Error" => "A file's uuid must be provided.");
		}
		require_once __DIR__ . '/../../experimental/lib/experiment_read.php';
		require_once __DIR__ . '/../../experimental/lib/experiment_files.php';
		$e = $this->expclass;
		$data = exp_read_experiment($e->db, $e->neodb, (int)$e->userpkey, (int)$request->url_elements[2]);
		if ($data === null) {
			header("Not Found", true, 404);
			return array("Error" => "Experiment not found.");
		}
		if ($sub === 'pdf') return $this->pdf($data);
		if ($takesFile) return $this->file($data, $arg, $sub === 'thumbnail', $e->db);
		// The experiment's files (data files and documents) with their sizes, so a
		// client knows what it can fetch with .../file/{uuid} and .../thumbnail/{uuid}.
		$data->files = exp_files_list($data->data, $e->db);
		return $data;
	}

	/**
	 * GET /expdb/experiment/{pkey}/file/{uuid}: one file of the experiment as
	 * it was uploaded. GET /expdb/experiment/{pkey}/thumbnail/{uuid}: a small
	 * JPEG of one of its pictures (longest side 480 pixels at most).
	 * For whoever may read the experiment through this API, and only for a
	 * file the experiment's record names; anything else is a 404 in JSON.
	 *
	 * @param object $data what exp_read_experiment() gave
	 */
	private function file($data, $uuid, $thumbnail, $db) {
		$f = exp_files_find($data->data, $uuid, $db);
		if ($f === null || !$f['available'] || ($thumbnail && !$f['has_thumbnail'])) {
			header("Not Found", true, 404);
			return array("Error" => $thumbnail ? "Thumbnail not found." : "File not found.");
		}
		$path = exp_files_path($f['uuid']);
		if ($thumbnail) {
			$bytes = exp_files_thumbnail($path, 480);
			if ($bytes === null) {
				header("Not Found", true, 404);
				return array("Error" => "Thumbnail not found.");
			}
			header('Content-Type: image/jpeg');
			header('Content-Length: ' . strlen($bytes));
			header('Cache-Control: private, max-age=3600');
			echo $bytes;
			exit();
		}
		$finfo = finfo_open(FILEINFO_MIME_TYPE);
		$mime = $finfo ? finfo_file($finfo, $path) : false;
		$name = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $f['filename'] !== null ? $f['filename'] : $f['uuid']);
		if ($name === '' || $name === null) $name = $f['uuid'];
		while (ob_get_level() > 0) ob_end_clean();   // a large file goes straight out, not through a buffer
		header('Content-Type: ' . ($mime ? $mime : 'application/octet-stream'));
		header('Content-Disposition: attachment; filename="' . $name . '"');
		header('Content-Length: ' . filesize($path));
		header('Cache-Control: private, no-store');
		readfile($path);
		exit();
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
