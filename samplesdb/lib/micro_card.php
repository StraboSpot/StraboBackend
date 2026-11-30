<?php
/**
 * File: samplesdb/lib/micro_card.php
 * Description: What a StraboMicro card on the Sample Overview
 *              (/samples/{owner}/{id}) shows about the microscopy done on a
 *              sample in one project (decided with Jason 2026-11-29: lead
 *              with the micrograph thumbnails; counts stay, zeros included):
 *
 *                micrographs  id, name, image type, size, scale, the
 *                             micrograph it sits inside, its annotated-spot
 *                             count, its instrument, detectors and lab, and
 *                             whether a picture file is on the server
 *                counts       micrographs, annotated spots, attached files
 *                instruments  the distinct instruments / labs, for the card
 *                has_pdf      the project PDF exists
 *
 *              Also the file lookup behind the pictures
 *              (samples_micro_image.php): a project's pictures sit in
 *              different folders depending on how it was uploaded
 *              (images/<id>.jpg, images/<id>, webImages/<id>,
 *              webThumbnails/<id>, compositeThumbnails/<id>).
 *
 *              Who may ask is decided by the callers, with the rule of the
 *              StraboMicro landing pages (microdb/lib/landing_access.php):
 *              the project is public, or the viewer owns it.
 *
 * @package    StraboSpot Web Site / StraboSamples
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

if (!function_exists('samples_micro_card')) {

    /** Micrographs listed on one card; the count still tells the whole number. */
    define('SAMPLES_MICRO_CARD_MAX_MICROGRAPHS', 120);
    /** Bigger pictures are not opened for resizing (memory). */
    define('SAMPLES_MICRO_IMAGE_MAX_PIXELS', 60000000);

    /**
     * @param int    $projectPkey micro_projectmetadata.id (the caller has checked the viewer may read it)
     * @param string $sampleId    the StraboSamples sample (= the Micro sample's strabo_id)
     * @return array
     */
    function samples_micro_card($db, $projectPkey, $sampleId, $docRoot)
    {
        $projectPkey = (int)$projectPkey;
        $rows = $db->get_results_prepared(
            "SELECT m.id, m.strabo_id, m.parentid, m.name, m.imagetype, m.width, m.height,
                    m.scalepixelspercentimeter AS ppcm,
                    (SELECT count(*) FROM micro_spotmetadata sp WHERE sp.micrograph_id = m.id) AS spots,
                    (SELECT count(*) FROM micro_associatedfile af
                      WHERE af.micrograph_id = m.id
                         OR af.spot_id IN (SELECT sp.id FROM micro_spotmetadata sp WHERE sp.micrograph_id = m.id)) AS files,
                    i.id AS instrument_id, i.instrumenttype, i.instrumentbrand, i.instrumentmodel, i.university, i.laboratory
               FROM micro_micrographmetadata m
               JOIN micro_samplemetadata s ON s.id = m.sample_id
               JOIN micro_datasetmetadata d ON d.id = s.dataset_id
               LEFT JOIN LATERAL (SELECT * FROM micro_instrument x WHERE x.micrograph_id = m.id ORDER BY x.id LIMIT 1) i ON TRUE
              WHERE d.project_id = $1 AND s.strabo_id = $2
              ORDER BY m.id",
            array($projectPkey, (string)$sampleId)
        );
        $rows = is_array($rows) ? $rows : array();

        // Detectors of the instruments above, in one query.
        $detectors = array();
        $instIds = array();
        foreach ($rows as $r) { if ($r->instrument_id !== null && $r->instrument_id !== '') $instIds[(int)$r->instrument_id] = true; }
        if ($instIds) {
            $dRows = $db->get_results_prepared(
                "SELECT instrument_id, detectortype, detectormake, detectormodel
                   FROM micro_instrumentdetector WHERE instrument_id = ANY($1::int[]) ORDER BY id",
                array('{' . implode(',', array_keys($instIds)) . '}')
            );
            foreach (is_array($dRows) ? $dRows : array() as $d) {
                $label = _samples_micro_card_text($d->detectortype);
                $maker = trim((string)_samples_micro_card_text($d->detectormake) . ' ' . (string)_samples_micro_card_text($d->detectormodel));
                if ($label === null && $maker === '') continue;
                $detectors[(int)$d->instrument_id][] = $label !== null ? ($maker !== '' ? "$label ($maker)" : $label) : $maker;
            }
        }

        $names = array();
        foreach ($rows as $r) $names[(string)$r->strabo_id] = _samples_micro_card_text($r->name);

        $micrographs = array();
        $instruments = array();
        $spotTotal = 0;
        $fileTotal = 0;
        foreach ($rows as $r) {
            $spotTotal += (int)$r->spots;
            $fileTotal += (int)$r->files;
            $instrument = _samples_micro_card_join(array(
                _samples_micro_card_text($r->instrumenttype),
                trim((string)_samples_micro_card_text($r->instrumentbrand) . ' ' . (string)_samples_micro_card_text($r->instrumentmodel)),
            ));
            $lab = _samples_micro_card_join(array(_samples_micro_card_text($r->university), _samples_micro_card_text($r->laboratory)));
            if ($instrument !== null || $lab !== null) {
                $k = (string)$instrument . '|' . (string)$lab;
                if (!isset($instruments[$k])) $instruments[$k] = array('instrument' => $instrument, 'lab' => $lab);
            }
            if (count($micrographs) >= SAMPLES_MICRO_CARD_MAX_MICROGRAPHS) continue;
            $sid = (string)$r->strabo_id;
            $parent = _samples_micro_card_text($r->parentid);
            $micrographs[] = array(
                'id'         => $sid,
                'name'       => _samples_micro_card_text($r->name),
                'image_type' => _samples_micro_card_text($r->imagetype),
                'width'      => is_numeric($r->width)  && $r->width  > 0 ? (int)round($r->width)  : null,
                'height'     => is_numeric($r->height) && $r->height > 0 ? (int)round($r->height) : null,
                'px_per_cm'  => is_numeric($r->ppcm) && $r->ppcm > 0 ? (float)$r->ppcm : null,
                'parent'     => $parent !== null && isset($names[$parent]) ? array('id' => $parent, 'name' => $names[$parent]) : null,
                'spots'      => (int)$r->spots,
                'instrument' => $instrument,
                'detectors'  => ($r->instrument_id !== null && isset($detectors[(int)$r->instrument_id])) ? $detectors[(int)$r->instrument_id] : array(),
                'lab'        => $lab,
                'has_image'  => samples_micro_image_file($docRoot, $projectPkey, $sid, 'thumb') !== null,
            );
        }

        return array(
            'project_pkey' => $projectPkey,
            'counts'       => array('micrographs' => count($rows), 'spots' => $spotTotal, 'files' => $fileTotal),
            'instruments'  => array_values($instruments),
            'micrographs'  => $micrographs,
            'has_pdf'      => is_file("$docRoot/straboMicroFiles/$projectPkey/project.pdf")
                              && filesize("$docRoot/straboMicroFiles/$projectPkey/project.pdf") > 0,
        );
    }

    /**
     * The picture file to send for one micrograph, or null.
     *
     * thumb: a ready-made small picture when the project has one, else the
     *        full picture (the caller scales it down).
     * full:  the most detailed JPEG the project holds for it (largest file);
     *        a PNG original only when there is no JPEG.
     *
     * @param string $which 'thumb' | 'full'
     * @return array|null array('path' => ..., 'type' => IMAGETYPE_*, 'ready' => bool)
     *                    ready = can be sent as it is (a JPEG of the wanted kind)
     */
    function samples_micro_image_file($docRoot, $projectPkey, $micrographId, $which)
    {
        $base = "$docRoot/straboMicroFiles/" . (int)$projectPkey;
        $probe = function ($path) {
            if (!is_file($path) || filesize($path) <= 0) return null;
            $info = @getimagesize($path);
            if (!$info || !in_array($info[2], array(IMAGETYPE_JPEG, IMAGETYPE_PNG), true)) return null;
            return array('path' => $path, 'type' => $info[2], 'w' => (int)$info[0], 'h' => (int)$info[1], 'bytes' => filesize($path));
        };
        if ($which === 'thumb') {
            foreach (array("webThumbnails/$micrographId", "compositeThumbnails/$micrographId") as $rel) {
                $f = $probe("$base/$rel");
                if ($f && $f['type'] === IMAGETYPE_JPEG) return $f + array('ready' => true);
            }
        }
        $best = null;
        $png = null;
        foreach (array("images/$micrographId.jpg", "images/$micrographId", "webImages/$micrographId") as $rel) {
            $f = $probe("$base/$rel");
            if (!$f) continue;
            if ($f['type'] === IMAGETYPE_JPEG) { if ($best === null || $f['bytes'] > $best['bytes']) $best = $f; }
            elseif ($png === null) $png = $f;
        }
        if ($best !== null) return $best + array('ready' => $which === 'full');
        if ($png !== null)  return $png + array('ready' => false);
        return null;
    }

    function _samples_micro_card_text($v)
    {
        if ($v === null) return null;
        $v = trim((string)$v);
        return $v === '' ? null : $v;
    }

    function _samples_micro_card_join(array $parts)
    {
        $parts = array_values(array_filter($parts, function ($p) { return $p !== null && $p !== ''; }));
        return $parts ? implode(', ', $parts) : null;
    }
}
