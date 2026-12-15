<?php
/**
 * File: experimental/lib/exp_access.php
 * Description: Who may do what in a StraboExperimental project. Every page
 *              and endpoint asks here instead of comparing userpkey itself.
 *
 *              Roles in a project:
 *                owner        the project's own user (straboexp.project.userpkey)
 *                editor       shared with them: adds, changes and
 *                             deletes any experiment
 *                contributor  shared with them: adds experiments, and
 *                             changes or deletes the ones they entered
 *                viewer       shared with them: reads
 *                (none)       everyone else; a public project is still read
 *
 *              The project itself (name, description, public switch, DOI,
 *              delete, versions) stays with its owner. Site admins keep what
 *              they had before: everything.
 *
 *              An experiment always belongs to the project's owner
 *              (experiment.userpkey), also when someone else enters it:
 *              the lab keeps its data when people leave. created_by says who
 *              entered it (NULL = the owner), modified_by who saved it last.
 *
 *              A project is shared one way: with individual collaborators
 *              (ExpCollab::levels), or through a research group.
 *              Research group levels come from RgProjects::level (the group
 *              role, or the level the owner set for that person on that
 *              project).
 *
 * @package    StraboExperimental
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 */

if (!function_exists('exp_access_project')) {

require_once __DIR__ . '/ExpCollab.php'; // and RgProjects

/** MsDb over the site's $db wrapper (one per request). */
function exp_access_db($db) {
    static $rg = null;
    if ($rg === null) {
        $rg = new MsDb($db);
    }
    return $rg;
}

/**
 * What $caller may do in the project of a straboexp.project row (needs
 * userpkey, uuid, ispublic). Answers:
 *   role         'owner' | 'editor' | 'contributor' | 'viewer' | null
 *   is_owner     the project is the caller's own
 *   is_admin     the caller is a site admin (passed in by the page)
 *   is_public    the project is public
 *   owner_pkey   the project's owner
 *   group        null, or id + name of the research group the caller reaches it through
 *                (null with a role that is not 'owner' = a direct collaborator)
 *   can_read     may see the project and its experiments
 *   can_add      may add an experiment
 *   can_manage   may change, delete, publish and restore the project itself
 */
function exp_access_for_project_row($db, $caller, $prow, $isAdmin = false) {
    $caller = (int)$caller;
    $owner = (int)$prow->userpkey;
    $public = ($prow->ispublic === 't' || $prow->ispublic === true);
    $isOwner = $caller > 0 && $caller === $owner;
    $role = $isOwner ? 'owner' : null;
    $group = null;
    if (!$isOwner && $caller > 0) {
        $direct = ExpCollab::levels(exp_access_db($db), $caller, array($prow->uuid));
        $level = null;
        if (isset($direct[$prow->uuid])) {
            $role = $direct[$prow->uuid];
        } else {
            $level = RgProjects::level(exp_access_db($db), $caller, 'experimental', $prow->uuid);
        }
        if ($level !== null) {
            $role = $level['level'];
            $group = array('id' => $level['group_id'], 'name' => $level['group_name']);
        }
    }
    $isAdmin = (bool)$isAdmin;
    return array(
        'role'       => $role,
        'is_owner'   => $isOwner,
        'is_admin'   => $isAdmin,
        'is_public'  => $public,
        'owner_pkey' => $owner,
        'group'      => $group,
        'can_read'   => $role !== null || $public || $isAdmin,
        'can_add'    => $isAdmin || in_array($role, array('owner', 'editor', 'contributor'), true),
        'can_manage' => $isAdmin || $isOwner,
    );
}

/**
 * The project (by pkey) with the caller's access: array('project' => row,
 * 'access' => exp_access_for_project_row). Null when there is no such project.
 * The caller may still not be allowed to read it: check access.can_read.
 */
function exp_access_project($db, $caller, $projectPkey, $isAdmin = false) {
    $prow = $db->get_row_prepared("SELECT * FROM straboexp.project WHERE pkey = $1", array((int)$projectPkey));
    if (!$prow || empty($prow->pkey)) {
        return null;
    }
    return array('project' => $prow, 'access' => exp_access_for_project_row($db, $caller, $prow, $isAdmin));
}

/** May the caller change this experiment (a straboexp.experiment row with created_by)? */
function exp_access_can_edit_experiment($access, $erow, $caller) {
    if ($access['is_admin'] || $access['role'] === 'owner' || $access['role'] === 'editor') {
        return true;
    }
    return $access['role'] === 'contributor' && exp_access_entered_by($erow) === (int)$caller;
}

/** Who entered an experiment: created_by, or the project's owner for older rows. */
function exp_access_entered_by($erow) {
    return isset($erow->created_by) && $erow->created_by !== null && $erow->created_by !== ''
        ? (int)$erow->created_by : (int)$erow->userpkey;
}

/**
 * The experiment (by pkey) with the caller's access: array('experiment' =>
 * row (e.*, plus project_name), 'project' => project row, 'access' =>
 * project access, 'can_read', 'can_edit', 'can_delete', 'delete_refusal'
 * (exp_access_delete_refusal)). Null when there is no such experiment.
 */
function exp_access_experiment($db, $caller, $experimentPkey, $isAdmin = false) {
    $erow = $db->get_row_prepared("SELECT * FROM straboexp.experiment WHERE pkey = $1", array((int)$experimentPkey));
    if (!$erow || empty($erow->pkey)) {
        return null;
    }
    $p = exp_access_project($db, $caller, (int)$erow->project_pkey, $isAdmin);
    if ($p === null) {
        return null;
    }
    $erow->project_name = $p['project']->name;
    $canEdit = exp_access_can_edit_experiment($p['access'], $erow, $caller);
    $refusal = exp_access_delete_refusal($db, $caller, $p['project'], $erow);
    return array(
        'experiment' => $erow,
        'project'    => $p['project'],
        'access'     => $p['access'],
        'can_read'   => $p['access']['can_read'],
        'can_edit'   => $canEdit,
        'can_delete' => $canEdit && $refusal === '',
        'delete_refusal' => $refusal,
    );
}

/**
 * While a member's project is in a research group, its owner does not delete
 * what others entered: the group keeps a copy of the project when it leaves,
 * and that work must still be in it. The group's owner (or an Editor of the
 * group) deletes such an experiment. Answers what to tell the project's
 * owner, '' when nothing stands in the way. $prow and $erow are rows of
 * straboexp.project and straboexp.experiment.
 */
function exp_access_delete_refusal($db, $caller, $prow, $erow) {
    if ((int)$prow->userpkey !== (int)$caller || exp_access_entered_by($erow) === (int)$caller) {
        return '';
    }
    $group = exp_access_others_group($db, $caller, $prow->uuid);
    if ($group === null) {
        return '';
    }
    $who = exp_access_person($db, exp_access_entered_by($erow));
    return 'This experiment was entered by ' . ($who !== '' ? $who : 'someone else') . '. While the project is in the research group "'
        . $group['name'] . '", ask the group\'s owner, ' . exp_access_person($db, $group['owner_pkey']) . ', to delete it.';
}

/** The research group this project is in, when someone other than $caller owns that group; else null. */
function exp_access_others_group($db, $caller, $uuid) {
    $group = RgProjects::groupOf(exp_access_db($db), 'experimental', $uuid);
    return $group !== null && $group['owner_pkey'] !== (int)$caller ? $group : null;
}

/**
 * May the caller read this project ($kind 'project') or the project of this
 * experiment ($kind 'experiment'), given by pkey? For the read-only pages
 * and downloads.
 */
function exp_access_may_read($db, $caller, $kind, $pkey, $isAdmin = false) {
    if ($kind === 'experiment') {
        $pkey = $db->get_var_prepared("SELECT project_pkey FROM straboexp.experiment WHERE pkey = $1", array((int)$pkey));
    }
    $p = exp_access_project($db, $caller, (int)$pkey, $isAdmin);
    return $p !== null && $p['access']['can_read'];
}

/**
 * Other people's projects shared with the caller: straboexp.project rows
 * (newest change first), each with ->rg_role, ->rg_group_id, ->rg_group_name
 * (both null for a direct collaborator). $columns is the SELECT list (alias p).
 */
function exp_access_shared_projects($db, $caller, $columns = 'p.*') {
    $levels = RgProjects::levels(exp_access_db($db), (int)$caller, 'experimental');
    foreach (ExpCollab::levels(exp_access_db($db), (int)$caller) as $uuid => $role) {
        $levels[$uuid] = array('level' => $role, 'group_id' => null, 'group_name' => null);
    }
    if (count($levels) === 0) {
        return array();
    }
    $uuids = array();
    foreach (array_keys($levels) as $u) {
        // uuids only: this list goes into the query as text
        if (preg_match('/^[0-9a-fA-F-]{1,64}$/', (string)$u)) {
            $uuids[] = $u;
        }
    }
    if (count($uuids) === 0) {
        return array();
    }
    $rows = $db->get_results_prepared(
        "SELECT $columns, p.uuid AS rg_uuid FROM straboexp.project p
          WHERE p.uuid = ANY($1::varchar[]) AND p.userpkey <> $2
          ORDER BY p.modified_timestamp DESC, p.pkey DESC",
        array('{' . implode(',', $uuids) . '}', (int)$caller));
    $out = array();
    foreach ((is_array($rows) ? $rows : array()) as $r) {
        $l = $levels[$r->rg_uuid];
        $r->rg_role = $l['level'];
        $r->rg_group_id = $l['group_id'];
        $r->rg_group_name = $l['group_name'];
        $out[] = $r;
    }
    return $out;
}

/** "First Last" of an account, or '' (for "entered by" and "saved by"). */
function exp_access_person($db, $pkey) {
    static $names = array();
    $pkey = (int)$pkey;
    if ($pkey <= 0) {
        return '';
    }
    if (!isset($names[$pkey])) {
        $u = $db->get_row_prepared("SELECT firstname, lastname, email FROM users WHERE pkey = $1", array($pkey));
        $name = $u ? trim($u->firstname . ' ' . $u->lastname) : '';
        $names[$pkey] = $name !== '' ? $name : ($u ? (string)$u->email : '');
    }
    return $names[$pkey];
}

} // function_exists guard
