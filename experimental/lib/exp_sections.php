<?php
/**
 * File: exp_sections.php
 * Description: Two people in one experiment. An experiment is stored as one
 *   document; the edit page shows it as six sections. A save from the page
 *   carries only the sections the person changed, each with the token the
 *   section had when the page loaded it. A section nobody else changed since
 *   is saved; one that someone else changed is refused (and counted in
 *   straboexp.collab_log); the rest of the save goes through.
 *
 *   Sections, and where they live in the document:
 *     facility_apparatus  facility + apparatus
 *     daq                 daq
 *     sample              sample
 *     setup               experiment, without its protocol
 *     protocol            experiment.protocol
 *     data                data
 *
 *   Also here: who has an experiment open for editing (experiment_editing),
 *   the lock that makes check and write one step, and the log.
 */

if (!function_exists('exp_sections_names')) {

/** Section key => the name the edit page shows on its tile. */
function exp_sections_names() {
    return array(
        'facility_apparatus' => 'Facility and Apparatus',
        'daq'                => 'DAQ',
        'sample'             => 'Sample',
        'setup'              => 'Experimental Setup',
        'protocol'           => 'Protocol and Controlled Variables',
        'data'               => 'Data',
    );
}

/** One section's content out of the document (stdClass from json_decode). */
function exp_sections_get($doc, $section) {
    $doc = is_object($doc) ? $doc : new stdClass();
    switch ($section) {
        case 'facility_apparatus':
            return (object)array(
                'facility'  => isset($doc->facility) ? $doc->facility : new stdClass(),
                'apparatus' => isset($doc->apparatus) ? $doc->apparatus : new stdClass(),
            );
        case 'setup':
            $setup = isset($doc->experiment) && is_object($doc->experiment) ? clone $doc->experiment : new stdClass();
            unset($setup->protocol);
            return $setup;
        case 'protocol':
            return isset($doc->experiment) && is_object($doc->experiment) && isset($doc->experiment->protocol)
                ? $doc->experiment->protocol : array();
        default:
            return isset($doc->$section) ? $doc->$section : new stdClass();
    }
}

/** Put one section's content into the document. */
function exp_sections_put($doc, $section, $value) {
    switch ($section) {
        case 'facility_apparatus':
            $doc->facility  = is_object($value) && isset($value->facility) ? $value->facility : new stdClass();
            $doc->apparatus = is_object($value) && isset($value->apparatus) ? $value->apparatus : new stdClass();
            break;
        case 'setup':
            $protocol = isset($doc->experiment) && is_object($doc->experiment) && isset($doc->experiment->protocol)
                ? $doc->experiment->protocol : null;
            $doc->experiment = is_object($value) ? clone $value : new stdClass();
            unset($doc->experiment->protocol);
            if ($protocol !== null) {
                $doc->experiment->protocol = $protocol;
            }
            break;
        case 'protocol':
            if (!isset($doc->experiment) || !is_object($doc->experiment)) {
                $doc->experiment = new stdClass();
            }
            $doc->experiment->protocol = is_array($value) ? $value : array();
            break;
        default:
            $doc->$section = $value;
    }
}

/**
 * A section's content in one fixed spelling, for comparing: nothing entered
 * (no key, null, {}, [], '') is the same nothing however it is written.
 */
function exp_sections_canonical($value) {
    $clean = function ($v) use (&$clean) {
        if (is_object($v)) {
            $v = get_object_vars($v);
            $out = array();
            foreach ($v as $k => $x) {
                $x = $clean($x);
                if ($x !== null) {
                    $out[$k] = $x;
                }
            }
            if (count($out) === 0) {
                return null;
            }
            ksort($out);
            return (object)$out;
        }
        if (is_array($v)) {
            $out = array();
            foreach ($v as $x) {
                // Places in a list count: an empty item stays as an empty item
                $x = $clean($x);
                $out[] = $x;
            }
            return count($out) === 0 ? null : $out;
        }
        return ($v === '' || $v === null) ? null : $v;
    };
    return json_encode($clean($value));
}

/** Section key => token of the content the document holds now. */
function exp_sections_tokens($doc) {
    $tokens = array();
    foreach (exp_sections_names() as $section => $label) {
        $tokens[$section] = md5(exp_sections_canonical(exp_sections_get($doc, $section)));
    }
    return $tokens;
}

/** The stored document of an experiment row, as an object. */
function exp_sections_doc($json) {
    $doc = is_string($json) && $json !== '' ? json_decode($json) : null;
    return is_object($doc) ? $doc : new stdClass();
}

/**
 * Who saved a section last: array('by' => pkey, 'at' => text time or null).
 * From the row's section_meta; without an entry, the experiment's last save.
 */
function exp_sections_saved($erow, $section) {
    $meta = !empty($erow->section_meta) ? json_decode($erow->section_meta, true) : null;
    if (is_array($meta) && isset($meta[$section]['by'])) {
        return array('by' => (int)$meta[$section]['by'], 'at' => isset($meta[$section]['at']) ? $meta[$section]['at'] : null);
    }
    $by = isset($erow->modified_by) && $erow->modified_by !== null && $erow->modified_by !== ''
        ? (int)$erow->modified_by
        : (isset($erow->created_by) && $erow->created_by !== null && $erow->created_by !== '' ? (int)$erow->created_by : (int)$erow->userpkey);
    return array('by' => $by, 'at' => isset($erow->modified_timestamp) ? $erow->modified_timestamp : null);
}

/** "Dec 14, 2026 22:05" (UTC) from a stored time; '' when there is none. */
function exp_sections_when($db, $at) {
    if ($at === null || $at === '') {
        return '';
    }
    $text = $db->get_var_prepared("SELECT to_char($1::timestamptz AT TIME ZONE 'UTC', 'Mon DD, YYYY HH24:MI')", array($at));
    return $text ? (string)$text : '';
}

/**
 * One experiment at a time: taken before the check, held until the write is
 * done, so two saves in the same moment cannot both pass the check. It is a
 * session lock (not tied to a transaction: the snapshot and the sample sync
 * run their own), released at the end of the request whatever happens.
 */
function exp_sections_lock($db, $experimentPkey) {
    static $registered = array();
    $pkey = (int)$experimentPkey;
    $db->get_var_prepared("SELECT pg_advisory_lock(hashtext('straboexp.experiment'), $1)", array($pkey));
    if (!isset($registered[$pkey])) {
        $registered[$pkey] = true;
        register_shutdown_function(function () use ($db, $pkey) {
            @$db->get_var_prepared("SELECT pg_advisory_unlock(hashtext('straboexp.experiment'), $1)", array($pkey));
        });
    }
}

/** A line in straboexp.collab_log. Never stops the request. */
function exp_collab_log($db, $kind, $fields) {
    try {
        $f = function ($k) use ($fields) { return isset($fields[$k]) && $fields[$k] !== '' ? $fields[$k] : null; };
        $db->prepare_query(
            "INSERT INTO straboexp.collab_log (kind, project_uuid, experiment_pkey, experiment_uuid, experiment_id, section, by_user, other_user, other_at)
             VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9)",
            array($kind, $f('project_uuid'), $f('experiment_pkey'), $f('experiment_uuid'), $f('experiment_id'),
                $f('section'), $f('by_user'), $f('other_user'), $f('other_at')));
    } catch (Throwable $e) {
        error_log('exp_collab_log: ' . $e->getMessage());
    }
}

/** Seconds without a sign from the edit page after which a person no longer counts as editing. */
function exp_editing_fresh_seconds() {
    return 120;
}

/** The caller has the experiment open for editing (called on opening and every half minute). */
function exp_editing_here($db, $experimentPkey, $userPkey) {
    // A row gone stale starts a new "opened at"
    $db->prepare_query(
        "INSERT INTO straboexp.experiment_editing (experiment_pkey, user_pkey) VALUES ($1, $2)
         ON CONFLICT (experiment_pkey, user_pkey) DO UPDATE SET
            opened_at = CASE WHEN straboexp.experiment_editing.seen_at < now() - ($3 || ' seconds')::interval
                             THEN now() ELSE straboexp.experiment_editing.opened_at END,
            seen_at = now()",
        array((int)$experimentPkey, (int)$userPkey, (string)exp_editing_fresh_seconds()));
}

/** The caller closed the edit page. */
function exp_editing_gone($db, $experimentPkey, $userPkey) {
    $db->prepare_query("DELETE FROM straboexp.experiment_editing WHERE experiment_pkey = $1 AND user_pkey = $2",
        array((int)$experimentPkey, (int)$userPkey));
}

/** The other people who have it open now: list of array('name', 'minutes'). */
function exp_editing_others($db, $experimentPkey, $userPkey) {
    $rows = $db->get_results_prepared(
        "SELECT x.user_pkey, u.firstname, u.lastname, u.email,
                floor(extract(epoch FROM now() - x.opened_at) / 60)::int AS minutes
         FROM straboexp.experiment_editing x JOIN users u ON u.pkey = x.user_pkey
         WHERE x.experiment_pkey = $1 AND x.user_pkey <> $2
           AND x.seen_at > now() - ($3 || ' seconds')::interval
         ORDER BY x.opened_at",
        array((int)$experimentPkey, (int)$userPkey, (string)exp_editing_fresh_seconds()));
    $out = array();
    foreach ($rows ? $rows : array() as $r) {
        $name = trim($r->firstname . ' ' . $r->lastname);
        $out[] = array('name' => $name !== '' ? $name : (string)$r->email, 'minutes' => (int)$r->minutes);
    }
    return $out;
}

} // function_exists guard
