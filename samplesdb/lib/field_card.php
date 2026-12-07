<?php
/**
 * File: samplesdb/lib/field_card.php
 * Description: What the StraboField card on the Sample Overview
 *              (/samples/{owner}/{id}) shows about the spot a sample was
 *              collected at, beyond the project and dataset names
 *              (decided with Jason 2026-11-29: lead with the map and the
 *              photos; counts stay, zeros included; no orientation list):
 *
 *                spot      id, name, date, geometry type
 *                geometry  GeoJSON (lon/lat), or null when the spot is drawn
 *                          on a photo or a strat section (pixel space) or was
 *                          never mapped; drawn_on says which
 *                counts    orientations, photos, samples, tags at the spot
 *                photos    the spot's servable photos (id, title, caption,
 *                          type, size); files come from /pi/{id} and
 *                          /pi_basemap/{px}/{id}
 *                tags      names (and types) of the project tags on the spot
 *                siblings  the owner's other StraboSamples samples linked to
 *                          the same spot ("also collected here")
 *
 *              Who may ask is decided by the caller (samples_field_card.php
 *              applies the page's own rule). This file only reads.
 *
 * @package    StraboSpot Web Site / StraboSamples
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once dirname(dirname(__DIR__)) . '/includes/straboClasses/sample_list_entries.php';

if (!function_exists('samples_field_card')) {

    /** Photos listed on one card; the count still tells the whole number. */
    define('SAMPLES_FIELD_CARD_MAX_PHOTOS', 60);
    define('SAMPLES_FIELD_CARD_MAX_SIBLINGS', 50);

    /**
     * @param int|string $spotId       the Field spot (digits)
     * @param int        $spotUserpkey the account the spot's project lives under
     * @param string     $sampleId     the StraboSamples sample the card is for
     * @param int        $sampleOwner  its owner
     * @return array|null null when the spot is not in the graph
     */
    function samples_field_card($db, $neodb, $spotId, $spotUserpkey, $sampleId, $sampleOwner)
    {
        if (!ctype_digit((string)$spotId)) return null;
        $spotUserpkey = (int)$spotUserpkey;

        try {
            $rows = $neodb->get_results(
                "MATCH (u:User {userpkey: $spotUserpkey})-[:HAS_PROJECT]->(p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot {id: $spotId})
                 OPTIONAL MATCH (s)-[:HAS_IMAGE]->(i:Image)
                 RETURN s, collect(i) AS images, d.id AS dataset_id,
                        substring(toString(p.json_tags), 0, 1000000) AS json_tags
                 LIMIT 1"
            );
        } catch (\Throwable $e) {
            $neodb->reconnect();   // a failed query leaves the Bolt connection unusable
            return null;
        }
        if (!is_array($rows) || empty($rows) || !$rows[0]->value('s')) return null;

        $spot = $rows[0]->value('s')->values();
        $get = function ($k) use ($spot) { return isset($spot[$k]) ? $spot[$k] : null; };

        // ---- Geometry: only when the spot sits on the real map. ----
        $drawnOn = null;
        if (!empty($spot['image_basemap']))         $drawnOn = 'photo';
        elseif (!empty($spot['strat_section_id']))  $drawnOn = 'strat_section';
        $geometry = null;
        $wkt = (string)($get('origwkt') !== null && $get('origwkt') !== '' ? $get('origwkt') : $get('wkt'));
        if ($drawnOn === null && $wkt !== '') {
            try {
                $g = geoPHP::load($wkt, 'wkt');
                if ($g) $geometry = json_decode($g->out('json'), true);
            } catch (\Throwable $e) {
                $geometry = null;
            }
            if (!_samples_field_card_lonlat($geometry)) $geometry = null;
        }

        // ---- Photos (a record without a file cannot be served). ----
        $photos = array();
        foreach ((array)$rows[0]->value('images') as $img) {
            if (!$img) continue;
            $v = $img->values();
            if (!isset($v['id']) || !isset($v['filename']) || $v['filename'] === '') continue;
            $photos[(string)$v['id']] = array(
                'id'         => (string)$v['id'],
                'title'      => _samples_field_card_text(isset($v['title']) ? $v['title'] : null),
                'caption'    => _samples_field_card_text(isset($v['caption']) ? $v['caption'] : null),
                'image_type' => _samples_field_card_text(isset($v['image_type']) ? $v['image_type'] : null),
                'width'      => isset($v['width'])  && is_numeric($v['width'])  ? (int)$v['width']  : null,
                'height'     => isset($v['height']) && is_numeric($v['height']) ? (int)$v['height'] : null,
            );
        }
        ksort($photos, SORT_STRING);   // ids are creation times: oldest first
        $photoCount = count($photos);
        $photos = array_slice(array_values($photos), 0, SAMPLES_FIELD_CARD_MAX_PHOTOS);

        // ---- Counts. ----
        $orientations = 0;
        foreach (_samples_field_card_list($get('json_orientation_data')) as $o) {
            $orientations++;
            if (is_array($o) && isset($o['associated_orientation']) && is_array($o['associated_orientation'])) {
                $orientations += count($o['associated_orientation']);
            }
        }
        $sampleCount = 0;
        foreach (_samples_field_card_list($get('json_samples')) as $s) {
            if (is_array($s) && !_samples_field_card_is_stub($s)) $sampleCount++;
        }

        // ---- Tags on the spot (they live in the project's json_tags). ----
        $tags = samples_field_tags_on_spot(json_decode((string)$rows[0]->value('json_tags'), true), $spotId);

        // ---- The owner's other samples from the same spot. ----
        $siblings = array();
        $sibRows = $db->get_results_prepared(
            "SELECT s.id, s.userpkey, s.name, s.display_sample_type, s.display_sample_purpose
               FROM strabosamples.sample_subsystem_links l
               JOIN strabosamples.samples s ON s.id = l.sample_id AND s.userpkey = l.sample_userpkey
              WHERE l.subsystem = 'field' AND l.reference_id = $1 AND l.reference_userpkey = $2
                AND l.sample_userpkey = $3 AND l.sample_id <> $4
              ORDER BY s.name, s.id
              LIMIT " . (int)SAMPLES_FIELD_CARD_MAX_SIBLINGS,
            array((string)$spotId, $spotUserpkey, (int)$sampleOwner, (string)$sampleId)
        );
        foreach (is_array($sibRows) ? $sibRows : array() as $r) {
            $siblings[] = array(
                'id'       => $r->id,
                'userpkey' => (int)$r->userpkey,
                'name'     => $r->name,
                'type'     => $r->display_sample_type,
                'purpose'  => $r->display_sample_purpose,
            );
        }

        // StraboField names a sample's own spot after the sample, so "where the sample was
        // collected" is the spot it sits under (the Field Sample List's parent rule). A sample
        // spot under no spot keeps its own name.
        $name = _samples_field_card_text($get('name'));
        if ((string)$get('isSample') === '1') {
            try {
                $parents = sample_list_parent_names($neodb, $spotUserpkey, array((string)$spotId));
                $parent = isset($parents[(string)$spotId]) ? _samples_field_card_text($parents[(string)$spotId]) : null;
                if ($parent !== null && $parent !== '') $name = $parent;
            } catch (\Throwable $e) {
                $neodb->reconnect();
            }
        }
        return array(
            'spot' => array(
                'id'            => (string)$spotId,
                'name'          => $name,
                'date'          => _samples_field_card_text($get('date')),
                'geometry_type' => $geometry !== null && isset($geometry['type']) ? $geometry['type'] : null,
            ),
            'dataset_id' => $rows[0]->value('dataset_id') !== null ? (string)$rows[0]->value('dataset_id') : null,
            'geometry'   => $geometry,
            'drawn_on'   => $drawnOn,
            'counts'     => array(
                'orientations' => $orientations,
                'photos'       => $photoCount,
                'samples'      => $sampleCount,
                'tags'         => count($tags),
            ),
            'photos'   => $photos,
            'tags'     => $tags,
            'siblings' => $siblings,
        );
    }

    /** A stored json_* property as a list (they are JSON text on the node). */
    function _samples_field_card_list($raw)
    {
        if (is_string($raw)) $raw = json_decode($raw, true);
        return is_array($raw) ? $raw : array();
    }

    /**
     * The project tags on one spot: a tag counts when the spot is in its
     * spot list, or when one of the spot's features carries it. The Sample
     * Overview card and the samples export both use this, so they agree.
     *
     * @param mixed      $allTags the project's decoded json_tags
     * @param int|string $spotId
     * @return array list of {name, type}
     */
    function samples_field_tags_on_spot($allTags, $spotId)
    {
        $tags = array();
        foreach (is_array($allTags) ? $allTags : array() as $t) {
            if (!is_array($t)) continue;
            $on = false;
            if (isset($t['spots']) && is_array($t['spots'])) {
                foreach ($t['spots'] as $sid) { if ((string)$sid === (string)$spotId) { $on = true; break; } }
            }
            if (!$on && isset($t['features']) && is_array($t['features']) && array_key_exists((string)$spotId, $t['features'])) $on = true;
            if (!$on) continue;
            $name = _samples_field_card_text(isset($t['name']) ? $t['name'] : null);
            $tags[] = array(
                'name' => $name !== null ? $name : 'Unnamed tag',
                'type' => _samples_field_card_text(isset($t['type']) ? $t['type'] : null),
            );
        }
        return $tags;
    }

    /** Trimmed text or null. */
    function _samples_field_card_text($v)
    {
        if ($v === null || is_array($v) || is_object($v)) return null;
        $v = trim((string)$v);
        return $v === '' ? null : $v;
    }

    /**
     * A parent spot's {id}-only stub of a sample that lives in its own
     * sample spot (same shape rule as _field_linked_is_stub).
     */
    function _samples_field_card_is_stub(array $entry)
    {
        foreach ($entry as $k => $v) {
            if ($k === 'id' || $k === 'strabosamples_id' || $k === 'strabosamples_linked') continue;
            if (is_array($v)) {
                if (count($v) > 0) return false;
                continue;
            }
            if ($v !== null && $v !== '') return false;
        }
        return true;
    }

    /** Every coordinate inside the lon/lat range (a pixel-space shape is not). */
    function _samples_field_card_lonlat($geometry)
    {
        if (!is_array($geometry) || !isset($geometry['type'])) return false;
        if ($geometry['type'] === 'GeometryCollection') {
            if (empty($geometry['geometries'])) return false;
            foreach ($geometry['geometries'] as $g) { if (!_samples_field_card_lonlat($g)) return false; }
            return true;
        }
        if (!isset($geometry['coordinates']) || !is_array($geometry['coordinates'])) return false;
        $seen = 0;
        $ok = true;
        $walk = function ($c) use (&$walk, &$seen, &$ok) {
            if (!is_array($c)) { $ok = false; return; }
            if (isset($c[0]) && !is_array($c[0])) {
                if (count($c) < 2 || !is_numeric($c[0]) || !is_numeric($c[1])
                        || abs($c[0]) > 180 || abs($c[1]) > 90) $ok = false;
                $seen++;
                return;
            }
            foreach ($c as $sub) { $walk($sub); if (!$ok) return; }
        };
        $walk($geometry['coordinates']);
        return $ok && $seen > 0;
    }
}
