<?php
/**
 * File: samplesdb/lib/exp_card.php
 * Description: What a StraboExperimental card on the Sample Overview
 *              (/samples/{owner}/{id}) shows about one experiment run on a
 *              sample (decided with Jason 2026-11-29, mockup "A fuller
 *              sample"):
 *
 *                facility, apparatus   names and types
 *                test                  the experiment setup's title and dates
 *                conditions            the protocol's controlled values, one
 *                                      line per control ("Confining Pressure
 *                                      Pc: 10 to 40 MPa"), a few at most
 *                counts                protocol steps, data files, documents
 *                files                 data files and documents (apparatus,
 *                                      protocol, sample, data acquisition),
 *                                      with a link when the file can be
 *                                      opened and a picture flag for the
 *                                      card's thumbnails
 *
 *              Also the lookup behind the pictures (samples_exp_image.php):
 *              a file belongs to an experiment when one of its data files or
 *              documents names it.
 *
 *              Who may ask is decided by the callers with StraboExperimental's
 *              own rule (experimental/overview_experiment.php): the project
 *              is public, or the viewer owns the experiment.
 *
 * @package    StraboSpot Web Site / StraboSamples
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

if (!function_exists('samples_exp_card')) {

    define('SAMPLES_EXP_CARD_MAX_CONDITIONS', 6);
    define('SAMPLES_EXP_CARD_MAX_FILES', 80);

    /** Where StraboExperimental keeps uploaded files (by bare uuid). */
    function samples_exp_file_path($docRoot, $uuid)
    {
        if (!is_string($uuid) || !preg_match('/^[a-zA-Z0-9\-]{36}$/', $uuid)) return null;
        return "$docRoot/experimental/expimages/$uuid";
    }

    /**
     * Every data file and document of one experiment.
     * @return array of rows: uuid, name, kind, group, description, rating, filename, path
     */
    function samples_exp_files($db, $experimentPkey)
    {
        $rows = $db->get_results_prepared(
            "SELECT 0 AS ord, d.pkey, d.uuid, d.id AS name, d.type, d.other_type, d.description, d.rating,
                    d.original_filename, d.path, 'Data' AS grp
               FROM straboexp.dataset d WHERE d.experiment_pkey = $1
             UNION ALL
             SELECT 1, d.pkey, d.uuid, d.id, d.type, d.other_type, d.description, NULL,
                    d.original_filename, d.path,
                    CASE WHEN d.experiment_setup_pkey IS NOT NULL THEN 'Protocol document'
                         WHEN d.apparatus_pkey IS NOT NULL THEN 'Apparatus document'
                         WHEN d.sample_pkey IS NOT NULL THEN 'Sample document'
                         ELSE 'Data acquisition document' END
               FROM straboexp.document d
              WHERE d.apparatus_pkey IN (SELECT pkey FROM straboexp.apparatus WHERE experiment_pkey = $1)
                 OR d.experiment_setup_pkey IN (SELECT pkey FROM straboexp.experiment_setup WHERE experiment_pkey = $1)
                 OR d.sample_pkey IN (SELECT pkey FROM straboexp.sample WHERE experiment_pkey = $1)
                 OR d.daq_device_pkey IN (SELECT dd.pkey FROM straboexp.daq_device dd
                                            JOIN straboexp.daq q ON q.pkey = dd.daq_pkey WHERE q.experiment_pkey = $1)
              ORDER BY 1, 2",
            array((int)$experimentPkey)
        );
        return is_array($rows) ? $rows : array();
    }

    /** Does this uploaded file belong to the experiment? */
    function samples_exp_owns_file($db, $experimentPkey, $uuid)
    {
        foreach (samples_exp_files($db, $experimentPkey) as $r) {
            if ((string)$r->uuid !== '' && (string)$r->uuid === (string)$uuid) return true;
        }
        return false;
    }

    /**
     * @param int $experimentPkey straboexp.experiment.pkey (the caller has checked the viewer may read it)
     * @return array
     */
    function samples_exp_card($db, $experimentPkey, $docRoot)
    {
        $experimentPkey = (int)$experimentPkey;
        $t = function ($v) { if ($v === null) return null; $v = trim((string)$v); return $v === '' ? null : $v; };
        $join = function (array $parts) {
            $parts = array_values(array_unique(array_filter($parts, function ($p) { return $p !== null && $p !== ''; })));
            return $parts ? implode(', ', $parts) : null;
        };
        $typeOf = function ($type, $other) use ($t) {
            $type = $t($type);
            if ($type === null) return null;
            // "Other" with a typed value: show the typed one, unless it is a leftover code number.
            if (strcasecmp($type, 'Other') === 0 && $t($other) !== null && !ctype_digit($t($other))) return $t($other);
            return $type;
        };

        $fac = $db->get_row_prepared(
            "SELECT name, institute, department, type, other_type FROM straboexp.facility WHERE experiment_pkey = $1 ORDER BY pkey LIMIT 1",
            array($experimentPkey));
        $app = $db->get_row_prepared(
            "SELECT name, type, other_type FROM straboexp.apparatus WHERE experiment_pkey = $1 ORDER BY pkey LIMIT 1",
            array($experimentPkey));
        $setup = $db->get_row_prepared(
            "SELECT pkey, title, start_date, end_date FROM straboexp.experiment_setup WHERE experiment_pkey = $1 ORDER BY pkey LIMIT 1",
            array($experimentPkey));

        // ---- Protocol: steps and what was controlled. ----
        $steps = 0;
        $conditions = array();
        $conditionCount = 0;
        if ($setup) {
            $steps = (int)$db->get_var_prepared(
                "SELECT count(*) FROM straboexp.experiment_setup_protocol WHERE experiment_setup_pkey = $1", array((int)$setup->pkey));
            $pRows = $db->get_results_prepared(
                "SELECT pp.control, pp.value, pp.unit
                   FROM straboexp.experiment_setup_protocol_parameter pp
                   JOIN straboexp.experiment_setup_protocol p ON p.pkey = pp.experiment_setup_protocol_pkey
                  WHERE p.experiment_setup_pkey = $1
                  ORDER BY p.pkey, pp.pkey",
                array((int)$setup->pkey));
            $groups = array();
            foreach (is_array($pRows) ? $pRows : array() as $r) {
                $control = $t($r->control);
                $value = $t($r->value);
                if ($control === null || $value === null) continue;
                $unit = $t($r->unit);
                $k = strtolower($control) . '|' . strtolower((string)$unit);
                if (!isset($groups[$k])) $groups[$k] = array('control' => $control, 'unit' => $unit, 'values' => array());
                $groups[$k]['values'][] = $value;
            }
            $conditionCount = count($groups);
            foreach (array_slice(array_values($groups), 0, SAMPLES_EXP_CARD_MAX_CONDITIONS) as $g) {
                $conditions[] = array('control' => $g['control'], 'value' => _samples_exp_card_range($g['values'], $g['unit']));
            }
        }

        // ---- Files. ----
        $files = array();
        $dataFiles = 0;
        $documents = 0;
        foreach (samples_exp_files($db, $experimentPkey) as $r) {
            if ($r->grp === 'Data') $dataFiles++; else $documents++;
            if (count($files) >= SAMPLES_EXP_CARD_MAX_FILES) continue;
            $uuid = $t($r->uuid);
            $filename = $t($r->original_filename);
            $path = $t($r->path);
            if ($filename === null && $path !== null) $filename = $path;
            // Either column may hold the whole link (https://.../i/<uuid>/<name>): keep the name.
            if ($filename !== null && strpos($filename, '/') !== false) {
                $filename = $t(rawurldecode(basename((string)parse_url($filename, PHP_URL_PATH))));
            }
            $local = $uuid !== null ? samples_exp_file_path($docRoot, $uuid) : null;
            $onServer = $local !== null && is_file($local) && filesize($local) > 0;
            $href = null;
            if ($onServer) {
                $href = '/i/' . $uuid . '/' . rawurlencode($filename !== null ? $filename : $uuid);
            } elseif ($uuid === null && $path !== null && preg_match('#^https?://#i', $path)) {
                $href = $path;   // a link the scientist typed in, not an upload
            }
            $ext = $filename !== null ? strtolower((string)pathinfo($filename, PATHINFO_EXTENSION)) : '';
            $files[] = array(
                'uuid'        => $uuid,
                'name'        => $t($r->name) !== null ? $t($r->name) : ($filename !== null ? $filename : 'Unnamed file'),
                'kind'        => $typeOf($r->type, $r->other_type),
                'group'       => $r->grp,
                'description' => $t($r->description),
                'rating'      => $t($r->rating),
                'filename'    => $filename,
                'href'        => $href,
                'is_image'    => $onServer && in_array($ext, array('jpg', 'jpeg', 'png', 'gif', 'webp'), true),
            );
        }

        $date = function ($v) { $ts = $v ? strtotime((string)$v) : false; return $ts ? date('Y-m-d', $ts) : null; };
        return array(
            'experiment_pkey' => $experimentPkey,
            'facility'   => $fac ? $join(array($t($fac->name), $t($fac->institute))) : null,
            'facility_type' => $fac ? $typeOf($fac->type, $fac->other_type) : null,
            'apparatus'  => $app ? $join(array($t($app->name), $typeOf($app->type, $app->other_type))) : null,
            'test'       => $setup ? $t($setup->title) : null,
            'start_date' => $setup ? $date($setup->start_date) : null,
            'end_date'   => $setup ? $date($setup->end_date) : null,
            'counts'     => array('steps' => $steps, 'data_files' => $dataFiles, 'documents' => $documents),
            'conditions' => $conditions,
            'condition_count' => $conditionCount,
            'files'      => $files,
        );
    }

    /** "10 to 40 MPa", "80 degC", or the distinct words when the values are not numbers. */
    function _samples_exp_card_range(array $values, $unit)
    {
        $numeric = true;
        foreach ($values as $v) { if (!is_numeric($v)) { $numeric = false; break; } }
        if ($numeric) {
            $nums = array_map('floatval', $values);
            $lo = min($nums); $hi = max($nums);
            $fmt = function ($n) { return rtrim(rtrim(number_format($n, 6, '.', ''), '0'), '.'); };
            $s = $lo == $hi ? $fmt($lo) : $fmt($lo) . ' to ' . $fmt($hi);
            return $unit !== null ? "$s $unit" : $s;
        }
        $distinct = array_values(array_unique($values));
        $s = implode(', ', array_slice($distinct, 0, 3));
        if (count($distinct) > 3) $s .= ', and ' . (count($distinct) - 3) . ' more';
        return $s;
    }
}
