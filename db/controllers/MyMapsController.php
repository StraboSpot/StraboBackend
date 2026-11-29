<?php
/**
 * File: MyMapsController.php
 * Description: The My Maps of an account, for an app that lets a person pick a custom map by name
 *              instead of typing its id.
 *
 *   GET /db/myMaps          (also /jwtdb/)
 *     {"maps": [{"id": "5b7597c754016", "name": "USGS_B-1221-D.tif", "title": "USGS B-1221-D",
 *                "uploaded": "2026-11-04", "bbox": "west,south,east,north", "zoom": 16,
 *                "mine": true, "public": false}, ...]}
 *     The account's own maps, newest first. "bbox" is from the extent saved at upload ('' when it
 *     has none); "zoom" is the deepest zoom worth saving for offline (past it the map's own pixels
 *     are only magnified).
 *
 *   GET /db/myMaps/{id}
 *     {"map": {...}} for any map that exists, the account's or not: a map's tiles, its bbox
 *     (/geotiff/bbox/{id}) and the check that it exists (/strabo_mymaps_check/{id}) are already
 *     open to anybody who holds the id. "bbox" is what /geotiff/bbox/{id} answers. 404 otherwise.
 *
 * Read only: nothing else is taken.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once(__DIR__ . '/../../includes/fieldcamp/FieldCampPackage.php');
require_once(__DIR__ . '/../../includes/fieldcamp/FieldCampTiles.php');

class MyMapsController extends MyController
{
	/** One geotiffs row as the app gets it. $exact: read the bbox from the file, as /geotiff/bbox does. */
	private function entry($row, $me, $exact) {
		$bbox = '';
		if ($exact) {
			$bbox = FieldCampPackage::bboxString($row->hash, $row->gdalinfo);
		} else {
			$e = FieldCampPackage::extentFromGdalinfo($row->gdalinfo);
			if ($e !== null) $bbox = round($e['west'], 7) . ',' . round($e['south'], 7) . ',' . round($e['east'], 7) . ',' . round($e['north'], 7);
		}
		return [
			'id' => (string)$row->hash,
			'name' => (string)$row->name,
			'title' => FieldCampPackage::titleFromFileName($row->name),
			'uploaded' => substr((string)$row->uploaddate, 0, 10),
			'bbox' => (string)$bbox,
			'zoom' => FieldCampTiles::nativeZoom($row->gdalinfo),
			'mine' => (int)$row->userpkey === $me,
			'public' => ($row->ispublic === true || $row->ispublic === 't'),
		];
	}

	public function getAction($request) {
		$db = $this->strabo->db;
		$me = (int)$this->strabo->userpkey;

		if (!isset($request->url_elements[2]) || $request->url_elements[2] === '') {
			$rows = $db->get_results_prepared(
				"select hash, name, gdalinfo, uploaddate, userpkey, ispublic from geotiffs where userpkey = $1 order by uploaddate desc, pkey desc",
				array($me));
			$maps = [];
			foreach (($rows ? $rows : array()) as $r) $maps[] = $this->entry($r, $me, false);
			return ['maps' => $maps];
		}

		$hash = (string)$request->url_elements[2];
		if (isset($request->url_elements[3]) || !preg_match('/^[A-Za-z0-9]{1,50}$/', $hash)) {
			header("Bad Request", true, 400);
			return ["Error" => "A map id is letters and digits only."];
		}
		$row = $db->get_row_prepared(
			"select hash, name, gdalinfo, uploaddate, userpkey, ispublic from geotiffs where hash = $1 order by pkey limit 1",
			array($hash));
		if (!$row) return $this->notFound("Map not found");
		return ['map' => $this->entry($row, $me, true)];
	}

	private function badRequest() {
		header("Bad Request", true, 400);
		return ["Error" => "Bad Request."];
	}

	public function postAction($request) { return $this->badRequest(); }
	public function putAction($request) { return $this->badRequest(); }
	public function deleteAction($request) { return $this->badRequest(); }
	public function optionsAction($request) { return $this->badRequest(); }
	public function copyAction($request) { return $this->badRequest(); }
}
