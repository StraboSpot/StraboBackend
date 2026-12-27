<?php
/**
 * File: basemapClass.php
 * Description: straboBasemapClass: a photo with the spots drawn on it (image
 *              basemap), as a JPEG. Symbols and colors follow the map viewer
 *              (StraboFieldDatasetDetail/js/symbology.js and spots.js). Marks
 *              are sized to the photo, with a light edge for dark rock.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */


class straboBasemapClass
{
	private $strabo;
	private $image_id;
	private $datasetids;
	private $maxside;
	private $font;
	private $symbology;
	private $baseimage = null;
	private $basewidth;
	private $baseheight;
	private $sizeratio;      // photo pixels per pixel of the size the app reported: spots are in the latter
	private $unit;           // 1 on a photo of 1200 pixels: every mark is sized in this
	private $symbols = array();
	private $black;
	private $white;

	/**
	 * $strabo reads as the photo's owner.
	 * $datasetids "1,2": spots of the projects holding these datasets; '' = any of the owner's.
	 * $maxside: shrink the photo to this many pixels first (0 = leave it).
	 */
	public function __construct($strabo, $image_id, $datasetids = '', $maxside = 0){

		$this->font = $_SERVER['DOCUMENT_ROOT']."/includes/symbology/avenirlight.ttf";
		$this->symbology = $_SERVER['DOCUMENT_ROOT']."/includes/symbology/";

		$this->strabo = $strabo;
		$this->image_id = (int)$image_id;
		$this->datasetids = $datasetids;
		$this->maxside = (int)$maxside;

		$this->buildImage();

	}

	/** false = the photo is missing or cannot be read; nothing to send. */
	public function ok(){
		return $this->baseimage !== null;
	}

	private function buildImage(){

		$imageinfo = $this->strabo->getImageInfo($this->image_id);
		$path = $_SERVER['DOCUMENT_ROOT']."/dbimages/".basename((string)$imageinfo->filename);
		if((string)$imageinfo->filename === '' || !is_file($path)) return;

		$image = @imagecreatefromstring((string)file_get_contents($path));
		if(!$image) return;

		$reportedwidth = (float)$imageinfo->width;
		$reportedheight = (float)$imageinfo->height;

		// A photo stored lying down with a "turn me" note: the app drew on it upright.
		if($reportedwidth > 0 && $reportedheight > 0 && ($reportedwidth > $reportedheight) !== (imagesx($image) > imagesy($image)) && function_exists('exif_read_data')){
			$exif = @exif_read_data($path);
			$turn = array(6 => -90, 8 => 90)[$exif['Orientation'] ?? 0] ?? 0;
			if($turn) $image = imagerotate($image, $turn, 0);
		}

		$longest = max(imagesx($image), imagesy($image));
		if($this->maxside > 0 && $longest > $this->maxside){
			$image = imagescale($image, max(1, (int)round(imagesx($image) * $this->maxside / $longest)));
		}
		imagepalettetotruecolor($image);

		$this->baseimage = $image;
		$this->basewidth = imagesx($image);
		$this->baseheight = imagesy($image);
		$this->sizeratio = $reportedwidth > 0 ? $this->basewidth / $reportedwidth : 1;
		$this->unit = max($this->basewidth, $this->baseheight) / 1200;

		$this->black = imagecolorallocate($image, 0, 0, 0);
		$this->white = imagecolorallocate($image, 255, 255, 255);

		imageinterlace($image, true);
		imagealphablending($image, true);

		// Areas at the bottom, then lines, then points.
		$layers = array('polygon' => array(), 'linestring' => array(), 'point' => array());
		foreach($this->strabo->getImageBasemapSpots($this->image_id, $this->datasetids) as $f){
			foreach($this->parts($f['geometry'] ?? null) as $part) $layers[$part[0]][] = array($f, $part[1]);
		}
		foreach($layers['polygon'] as $p) $this->drawPolygon($p[0], $p[1]);
		foreach($layers['linestring'] as $p) $this->drawLine($p[0], $p[1]);
		foreach($layers['point'] as $p) $this->drawPoint($p[0], $p[1]);

	}

	/** A geometry as simple shapes: array of (kind, coordinates). Multi shapes are taken apart. */
	private function parts($g){

		if(is_array($g)) $g = json_decode(json_encode($g));
		if(!is_object($g)) return array();
		$type = strtolower((string)($g->type ?? ''));
		$out = array();

		if($type == 'geometrycollection'){
			foreach(($g->geometries ?? array()) as $one) $out = array_merge($out, $this->parts($one));
			return $out;
		}

		$coords = json_decode(json_encode($g->coordinates ?? null), true);
		if(!is_array($coords) || !$coords) return array();
		if(strpos($type, 'multi') === 0){ $type = substr($type, 5); } else { $coords = array($coords); }

		foreach($coords as $c){
			$first = $type == 'polygon' ? ($c[0][0] ?? null) : ($type == 'linestring' ? ($c[0] ?? null) : $c);
			if(in_array($type, array('polygon', 'linestring', 'point'), true) && is_array($first) && count($first) > 1) $out[] = array($type, $c);
		}
		return $out;

	}

	/** Spots count upward from the bottom left, the photo downward from the top left. */
	private function xy($c){
		return array($c[0] * $this->sizeratio, $this->baseheight - ($c[1] * $this->sizeratio));
	}

	/** Text with a light edge, its middle left at x, y. Kept inside the photo. */
	private function drawText($text, $x, $y){

		$text = (string)$text;
		if($text === '') return;
		$size = 20 * $this->unit;
		$b = imagettfbbox($size, 0, $this->font, $text);
		$width = abs($b[4] - $b[0]);
		$x = max(0, min($x, $this->basewidth - $width - 4 * $this->unit));
		$y = $y + $size / 2;

		$edge = max(1, 2 * $this->unit);
		for($a = 0; $a < 360; $a += 45){
			imagettftext($this->baseimage, $size, 0, (int)round($x + $edge * cos(deg2rad($a))), (int)round($y + $edge * sin(deg2rad($a))), $this->white, $this->font, $text);
		}
		imagettftext($this->baseimage, $size, 0, (int)round($x), (int)round($y), $this->black, $this->font, $text);

	}

	private function textWidth($text){
		$b = imagettfbbox(20 * $this->unit, 0, $this->font, (string)$text);
		return abs($b[4] - $b[0]);
	}

	/** The symbol's file: as getSymbolPath() of symbology.js, and overturned bedding. */
	private function symbolFile($o){

		$type = preg_replace('/[^a-z_]/', '', (string)($o->feature_type ?? ''));
		$angle = is_numeric($o->dip ?? null) ? (float)$o->dip : (is_numeric($o->plunge ?? null) ? (float)$o->plunge : 0);

		$names = array();
		if($type != ''){
			if($type == 'bedding' && ($o->facing ?? '') == 'overturned') $names[] = 'bedding_overturned';
			if($angle == 0) $names[] = $type.'_horizontal';
			if($angle >= 0 && $angle < 90) $names[] = $type.'_inclined';
			if($angle == 90) $names[] = $type.'_vertical';
			$names[] = $type;
		}
		$names[] = ($o->type ?? '') == 'linear_orientation' ? 'lineation_general' : 'point';

		foreach($names as $n) if(is_file($this->symbology.$n.'.png')) return $this->symbology.$n.'.png';
		return $this->symbology.'point.png';

	}

	/** Clockwise from up, in degrees. */
	private function rotation($o){
		if(is_numeric($o->strike ?? null)) return (float)$o->strike;
		if(is_numeric($o->dip_direction ?? null)) return $o->dip_direction - 90;
		if(is_numeric($o->trend ?? null)) return (float)$o->trend;
		return 0;
	}

	private function drawSymbol($file, $rotation, $x, $y){

		$size = max(12, (int)round(100 * $this->unit));
		if(!isset($this->symbols[$file])){
			$symbol = imagecreatefrompng($file);
			imagepalettetotruecolor($symbol);
			imagealphablending($symbol, false);
			$symbol = imagescale($symbol, $size, $size);
			imagealphablending($symbol, false);
			// The files have an almost clear haze around the symbol; drawn with an edge it adds up to a visible square.
			$clear = imagecolorallocatealpha($symbol, 255, 255, 255, 127);
			for($i = 0; $i < $size; $i++) for($j = 0; $j < $size; $j++){
				if(((imagecolorat($symbol, $i, $j) >> 24) & 127) > 100) imagesetpixel($symbol, $i, $j, $clear);
			}
			$this->symbols[$file] = $symbol;
		}
		$symbol = $this->symbols[$file];
		$clear = imagecolorallocatealpha($symbol, 255, 255, 255, 127);
		if($rotation != 0) $symbol = imagerotate($symbol, -$rotation, $clear);   // GD turns the other way

		$edge = imagecreatetruecolor(imagesx($symbol), imagesy($symbol));
		imagealphablending($edge, false);
		imagecopy($edge, $symbol, 0, 0, 0, 0, imagesx($symbol), imagesy($symbol));
		imagefilter($edge, IMG_FILTER_COLORIZE, 255, 255, 255);

		$left = $x - imagesx($symbol) / 2;
		$top = $y - imagesy($symbol) / 2;
		$d = max(1, 2 * $this->unit);
		for($a = 0; $a < 360; $a += 45){
			imagecopy($this->baseimage, $edge, (int)round($left + $d * cos(deg2rad($a))), (int)round($top + $d * sin(deg2rad($a))), 0, 0, imagesx($edge), imagesy($edge));
		}
		imagecopy($this->baseimage, $symbol, (int)round($left), (int)round($top), 0, 0, imagesx($symbol), imagesy($symbol));

	}

	private function drawPoint($f, $coords){

		list($x, $y) = $this->xy($coords);
		$name = (string)($f['properties']['name'] ?? '');

		// One symbol per measurement, those on a measurement (a line on a plane) too.
		$measurements = array();
		$list = $f['properties']['orientation_data'] ?? null;
		foreach((is_array($list) ? $list : array()) as $o){
			$o = json_decode(json_encode($o));
			if(!is_object($o)) continue;
			$measurements[] = $o;
			foreach((is_array($o->associated_orientation ?? null) ? $o->associated_orientation : array()) as $a) if(is_object($a)) $measurements[] = $a;
		}

		$labels = array();
		foreach($measurements as $o){
			$this->drawSymbol($this->symbolFile($o), $this->rotation($o), $x, $y);
			if(is_numeric($o->plunge ?? null)) $labels[] = $o->plunge;
			elseif(is_numeric($o->dip ?? null)) $labels[] = $o->dip;
		}
		if(!$measurements) $this->drawSymbol($this->symbology.'point.png', 0, $x, $y);

		// Right of the symbol, or left of it at the photo's edge.
		$label = $labels ? implode(', ', $labels) : $name;
		$gap = ($measurements ? 45 : 22) * $this->unit;
		$width = $this->textWidth($label);
		$this->drawText($label, $x + $gap + $width > $this->basewidth ? $x - $gap - $width : $x + $gap, $y);

	}

	private function drawLine($f, $coords){

		$trace = $f['properties']['trace'] ?? null;
		if(is_array($trace)) $trace = (object)$trace;

		// Colors, widths and dashes of buildTraceStroke() in spots.js.
		$rgb = array(102, 51, 0);
		$width = 3;
		$dash = null;
		if(is_object($trace)){
			$type = $trace->trace_type ?? '';
			if($type == 'geologic_struc') $rgb = array(255, 0, 0);
			elseif($type == 'contact') $rgb = array(0, 0, 0);
			elseif($type == 'geomorphic_fea'){ $rgb = array(0, 0, 255); $width = 5; }
			elseif($type == 'anthropenic_fe'){ $rgb = array(128, 0, 128); $width = 5; }

			$quality = (string)($trace->trace_quality ?? '');
			if(strpos($quality, 'approximate') === 0 || $quality == 'questionable') $dash = array(20, 15);
			elseif($quality == 'other') $dash = array(20, 15, 1, 15);
			elseif($quality != '' && $quality != 'known') $dash = array(1, 10);
		}

		$points = array_map(array($this, 'xy'), $coords);
		$this->stroke($points, $this->white, ($width + 3) * $this->unit, null);
		$this->stroke($points, imagecolorallocate($this->baseimage, $rgb[0], $rgb[1], $rgb[2]), $width * $this->unit, $dash);

		$this->drawTextAtCenter((string)($f['properties']['name'] ?? ''), $points);

	}

	/** A round pen moved along the line. $dash: on, off, on, off... in units. */
	private function stroke(array $points, $color, $width, $dash){

		$pen = max(1, (int)round($width));
		$step = max(1, $pen / 4);
		$period = $dash ? array_sum($dash) * $this->unit : 0;
		$along = 0;
		for($i = 0; $i < count($points) - 1; $i++){
			list($x1, $y1) = $points[$i];
			list($x2, $y2) = $points[$i + 1];
			$length = hypot($x2 - $x1, $y2 - $y1);
			for($at = 0; $at <= $length; $at += $step){
				if($dash){
					$phase = fmod($along + $at, $period);
					$on = true;
					foreach($dash as $d){ $phase -= $d * $this->unit; if($phase < 0) break; $on = !$on; }
					if(!$on) continue;
				}
				$x = $length > 0 ? $x1 + ($x2 - $x1) * $at / $length : $x1;
				$y = $length > 0 ? $y1 + ($y2 - $y1) * $at / $length : $y1;
				// Far outside the photo there is nothing to draw.
				if($x < -$pen || $y < -$pen || $x > $this->basewidth + $pen || $y > $this->baseheight + $pen) continue;
				imagefilledellipse($this->baseimage, (int)round($x), (int)round($y), $pen, $pen, $color);
			}
			$along += $length;
		}

	}

	private function drawPolygon($f, $coords){

		$fills = array(
			'rock_unit' => array(0, 255, 255),
			'contiguous_outcrop' => array(240, 128, 128),
			'geologic_structure' => array(0, 255, 255),
			'geomorphic_feature' => array(0, 128, 0),
			'anthropogenic_feature' => array(128, 0, 128),
			'extent_of_mapping' => array(128, 0, 128),
			'extent_of_biological_marker' => array(0, 128, 0),
			'subjected_to_similar_process' => array(255, 165, 0),
			'gradients' => array(255, 165, 0),
		);
		$surface = $f['properties']['surface_feature'] ?? null;
		if(is_array($surface)) $surface = (object)$surface;
		$rgb = $fills[is_object($surface) ? (string)($surface->surface_feature ?? '') : ''] ?? array(0, 0, 255);

		$points = array_map(array($this, 'xy'), $coords[0]);
		if(count($points) < 3) return;
		$flat = array();
		foreach($points as $p){ $flat[] = (int)round($p[0]); $flat[] = (int)round($p[1]); }

		imagefilledpolygon($this->baseimage, $flat, imagecolorallocatealpha($this->baseimage, $rgb[0], $rgb[1], $rgb[2], 85));
		$points[] = $points[0];
		$this->stroke($points, $this->white, 5 * $this->unit, null);
		$this->stroke($points, $this->black, 2 * $this->unit, null);

		$this->drawTextAtCenter((string)($f['properties']['name'] ?? ''), $points);

	}

	private function drawTextAtCenter($text, array $points){
		$xs = array_column($points, 0);
		$ys = array_column($points, 1);
		$this->drawText($text, (min($xs) + max($xs) - $this->textWidth($text)) / 2, (min($ys) + max($ys)) / 2);
	}

	public function out(){
		header('Content-Type: image/jpeg');
		imagejpeg($this->baseimage, null, 90);
	}

	public function rawOut(){
		imagejpeg($this->baseimage, null, 90);
	}

	public function saveImage($filename){
		imagejpeg($this->baseimage, $filename, 90);
	}

}
