<?php
/**
 * File: experimental/lib/exp_samples.php
 * Description: Which StraboSamples samples a person may see and link in a
 *              StraboExperimental project.
 *
 *              In a project of a research group: their own samples, and the
 *              samples used in the group's projects that they have access to.
 *              Nothing else of anyone's. This holds for everyone in the
 *              group, the project's owner included.
 *
 *              In any other project (the owner's own, or one shared with
 *              individual collaborators): the project owner's samples.
 *
 *              Linking never gives the right to change a sample: that stays
 *              with its owner and whoever the owner shares the sample with.
 *
 * @package    StraboExperimental
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 */

if (!function_exists('exp_samples_group')) {

require_once __DIR__ . '/exp_access.php';
require_once __DIR__ . '/../../samplesdb/services/StraboSamplesService.php';

/**
 * The research group whose rule holds for $caller in this project
 * (id, name), or null. $project is a straboexp.project row, $access what
 * exp_access_for_project_row() answered for the caller.
 */
function exp_samples_group($db, $project, $access) {
    if ($access['is_owner']) {
        return RgProjects::groupOf(exp_access_db($db), 'experimental', $project->uuid);
    }
    return $access['group'];
}

/**
 * The samples used in the group's projects that $caller has access to:
 * "owner|id" => true.
 */
function exp_samples_used($db, $caller, $groupId) {
    $uuids = array();
    foreach (RgProjects::levels(exp_access_db($db), (int)$caller, 'experimental') as $uuid => $l) {
        // uuids only: this list goes into the query as text
        if ((int)$l['group_id'] === (int)$groupId && preg_match('/^[0-9a-fA-F-]{1,64}$/', (string)$uuid)) {
            $uuids[] = $uuid;
        }
    }
    $out = array();
    if (count($uuids) === 0) {
        return $out;
    }
    $rows = $db->get_results_prepared(
        "SELECT DISTINCT sm.strabo_id, COALESCE(sm.sample_owner, sm.userpkey) AS owner
           FROM straboexp.project p
           JOIN straboexp.experiment e ON e.project_pkey = p.pkey
           JOIN straboexp.sample sm ON sm.experiment_pkey = e.pkey
          WHERE p.uuid = ANY($1::varchar[])", array('{' . implode(',', $uuids) . '}'));
    foreach ((is_array($rows) ? $rows : array()) as $r) {
        $out[(int)$r->owner . '|' . $r->strabo_id] = true;
    }
    return $out;
}

/** May $caller link this sample in this project? The $mayLink of exp_sample_sync(). */
function exp_samples_may_link($db, $caller, $project, $access) {
    $used = null;
    return function ($id, $owner) use ($db, $caller, $project, $access, &$used) {
        $group = exp_samples_group($db, $project, $access);
        if ($group === null) {
            return (int)$owner === (int)$project->userpkey;
        }
        if ((int)$owner === (int)$caller) {
            return true;
        }
        if ($used === null) {
            $used = exp_samples_used($db, $caller, $group['id']);
        }
        return isset($used[(int)$owner . '|' . $id]);
    };
}

/**
 * The picker's list for a project: samples (StraboSamplesService rows with
 * the subsystem flags, plus linkable, and owner_name when they are someone
 * else's), group (id, name) or null.
 */
function exp_samples_list($db, $neodb, $caller, $project, $access) {
    $caller = (int)$caller;
    $flags = array('include_subsystem_flags' => true);
    $group = exp_samples_group($db, $project, $access);
    $svc = new StraboSamplesService($db, $neodb);
    if ($group === null && !$access['is_owner']) {
        // Shared with the caller alone: the owner's own samples, not the
        // ones others share with the owner
        $owner = (int)$access['owner_pkey'];
        $svc->setUserpkey($owner);
        $samples = array_values(array_filter($svc->listMySamples($flags), function ($s) use ($owner) {
            return (int)$s['userpkey'] === $owner;
        }));
    } else {
        $svc->setUserpkey($caller);
        $samples = $svc->listMySamples($flags);
        if ($group !== null) {
            $have = array();
            foreach ($samples as $s) {
                $have[(int)$s['userpkey'] . '|' . $s['id']] = true;
            }
            $used = array_diff_key(exp_samples_used($db, $caller, $group['id']), $have);
            $samples = array_merge($svc->listMySamples($flags + array('only_keys' => array_keys($used))), $samples);
        }
    }
    $mayLink = exp_samples_may_link($db, $caller, $project, $access);
    foreach ($samples as &$s) {
        $s['linkable'] = $mayLink($s['id'], (int)$s['userpkey']);
        if ((int)$s['userpkey'] !== $caller) {
            $s['owner_name'] = exp_access_person($db, (int)$s['userpkey']);
        }
    }
    unset($s);
    return array('samples' => $samples, 'group' => $group);
}

/**
 * One sample's full record for someone who works in or reads the project
 * through sharing, or null. $owner null = the project's owner.
 */
function exp_samples_get($db, $neodb, $caller, $project, $access, $id, $owner = null) {
    if ($access['role'] === null && !$access['is_admin']) {
        return null;
    }
    $owner = (int)$owner > 0 ? (int)$owner : (int)$project->userpkey;
    $group = exp_samples_group($db, $project, $access);
    $seen = $access['is_admin'] && $access['role'] === null;
    if (!$seen) {
        $seen = $group === null
            ? $owner === (int)$project->userpkey
            : isset(exp_samples_used($db, $caller, $group['id'])[$owner . '|' . $id]);
    }
    if (!$seen) {
        return null;
    }
    $svc = new StraboSamplesService($db, $neodb);
    $svc->setUserpkey($owner);
    $sample = $svc->getSample($id, $owner);
    if ($sample !== null) {
        // Who the owner shares the sample with is the owner's business
        unset($sample['collaborators']);
    }
    return $sample;
}

} // function_exists guard
