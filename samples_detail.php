<?php
/**
 * File: samples_detail.php
 * Description: Sample Overview — public detail page for a single sample.
 *              Design §12.2 + mockups (sample_overview_mockup.png,
 *              …parent_child_1.png, …parent_child_2.png). Routed via
 *              /samples/{owner_pkey}/{id} from the .htaccess rewrite.
 *
 *              Auth: samplesdb/lib/sample_access.php. A private sample opens
 *              for its owner, the people it is shared with and the people who
 *              share one of the owner's projects that holds it (Jason
 *              2026-12-31; before, for any logged-in user with the address).
 *              Others who are signed in are told it is private, nothing
 *              else. Editing (Collaborate / Edit buttons) is
 *              conditionally rendered based on ownership / accepted-collab
 *              grants.
 *
 *              Logged-out visitors (2026-09-27, softlogincheck.php) see a
 *              READ-ONLY page, only for public samples and only what is
 *              already public (rule + trimming in
 *              samplesdb/lib/sample_public.php). Anything else answers
 *              "not found or not public" with a login link, the same for
 *              missing and private samples so ids cannot be probed.
 *
 *              Layout (Phase 4 v1): card-per-link for §16 #9. The
 *              render layer takes a flat list of subsystem_links rows
 *              and emits one card per row. Swapping to a card-per-
 *              subsystem-with-picker later only touches the renderer;
 *              the data path is layout-agnostic.
 *
 *              Family-tree widget (§12.2.1): lightweight SVG radial
 *              layout — focus center, parent above, children arc'd
 *              below, click for a detail card with "View Sample" CTA
 *              that navigates to the neighbor's overview. The full
 *              Neo4j-Graph-Browser feel (force layout, drag, smooth
 *              animations) is a follow-on iteration; this v1 covers
 *              the data + interaction shape so the widget is real
 *              from launch and grows polish later.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("softlogincheck.php");
$anonymous = (empty($_SESSION['loggedin']) || $_SESSION['loggedin'] !== 'yes');
include("prepare_connections.php");
require_once __DIR__ . "/samplesdb/services/StraboSamplesService.php";
require_once __DIR__ . "/samplesdb/lib/sample_public.php";
require_once __DIR__ . "/samplesdb/lib/sample_access.php";
require_once __DIR__ . "/samplesdb/lib/sample_moved.php";
require_once __DIR__ . "/samplesdb/lib/vocab.php";
require_once __DIR__ . "/microdb/lib/permalink.php";
require_once __DIR__ . "/includes/sesar/SesarAccess.php";
require_once __DIR__ . "/includes/sesar/SesarMapper.php";
require_once __DIR__ . "/includes/sesar/SesarPull.php";
require_once __DIR__ . "/includes/sesar/SesarPush.php";
require_once __DIR__ . "/includes/sesar/SesarDeactivate.php";

$ownerPkey = isset($_GET['owner']) ? (int)$_GET['owner'] : 0;
$sampleId  = isset($_GET['id'])    ? trim((string)$_GET['id']) : '';

$svc = new StraboSamplesService($db, $neodb);
$svc->setUserpkey($userpkey);

// ---- Direct spine read; who may see it is decided below (sample_access.php). ----
$spineRow = null;
if ($ownerPkey > 0 && $sampleId !== '') {
    $spineRow = $db->get_row_prepared(
        "SELECT id, userpkey, name, igsn, description, notes,
                latitude, longitude,
                display_sample_type, display_sample_purpose,
                parent_sample_id, parent_userpkey,
                field_data, micro_data, experimental_data, custom_data, external_links,
                created_at, created_by, modified_at, modified_by
           FROM strabosamples.samples
          WHERE id=$1 AND userpkey=$2",
        array($sampleId, $ownerPkey)
    );
}

$notFound = !$spineRow;

// Moved by "Transfer to Other Account": old links (bookmarks, the link back on
// a SESAR / DataCite IGSN record) follow it. Logged out, only to a public sample,
// so a private sample's new owner stays hidden.
if ($notFound && $ownerPkey > 0 && $sampleId !== '') {
    $movedTo = samples_moved_to($db, $sampleId, $ownerPkey);
    if ($movedTo !== null && (!$anonymous || samples_public_status($db, $sampleId, $movedTo) !== null)) {
        header('Location: /samples/' . $movedTo . '/' . rawurlencode($sampleId), true, 301);
        exit;
    }
}

// Logged out: public samples only; missing and private look the same.
$publicVia = null;
if ($anonymous && !$notFound) {
    $publicVia = samples_public_status($db, $sampleId, $ownerPkey);
    if ($publicVia === null) $notFound = true;
}
// Signed in: private samples only for the people they are shared with.
$access = null;
$isPrivate = false;
if (!$anonymous && !$notFound) {
    $access = samples_access($db, $neodb, $sampleId, $ownerPkey, (int)$userpkey);
    if ($access === 'none' || $access === 'invited') {
        $notFound = true;
        $isPrivate = true;
        http_response_code(403);
    }
}
// Public only through its IGSN, and not shared with the viewer: they get the signed-out view of it.
$publicOnly = $anonymous || $access === 'igsn';
if ($anonymous && $notFound) {
    $_SESSION['uri'] = $_SERVER['REQUEST_URI'];   // login.php returns here
    http_response_code(404);                        // crawlers must not index the prompt
}

if (!$notFound) {
    $sample = array(
        'id'                     => $spineRow->id,
        'userpkey'               => (int)$spineRow->userpkey,
        'name'                   => $spineRow->name,
        'igsn'                   => $spineRow->igsn,
        'description'            => $spineRow->description,
        'notes'                  => $spineRow->notes,
        'latitude'               => $spineRow->latitude !== null ? (float)$spineRow->latitude  : null,
        'longitude'              => $spineRow->longitude !== null ? (float)$spineRow->longitude : null,
        'display_sample_type'    => $spineRow->display_sample_type,
        'display_sample_purpose' => $spineRow->display_sample_purpose,
        'parent_sample_id'       => $spineRow->parent_sample_id,
        'parent_userpkey'        => $spineRow->parent_userpkey !== null ? (int)$spineRow->parent_userpkey : null,
        'field_data'             => $spineRow->field_data        ? json_decode($spineRow->field_data,        true) : null,
        'micro_data'             => $spineRow->micro_data        ? json_decode($spineRow->micro_data,        true) : null,
        'experimental_data'      => $spineRow->experimental_data ? json_decode($spineRow->experimental_data, true) : null,
        'custom_data'            => $spineRow->custom_data       ? json_decode($spineRow->custom_data,       true) : null,
        'external_links'         => samples_external_links_stored($spineRow->external_links),
        'created_at'             => $spineRow->created_at,
        'created_by'             => $spineRow->created_by !== null ? (int)$spineRow->created_by : null,
        'modified_at'            => $spineRow->modified_at,
        'modified_by'            => $spineRow->modified_by !== null ? (int)$spineRow->modified_by : null,
    );

    // Subsystem links — drives card-per-link rendering.
    $linkRows = $db->get_results_prepared(
        "SELECT subsystem, reference_id, reference_userpkey, reference_metadata,
                created_at, modified_at
           FROM strabosamples.sample_subsystem_links
          WHERE sample_id=$1 AND sample_userpkey=$2
          ORDER BY subsystem, reference_id",
        array($sampleId, $ownerPkey)
    );
    $links = array();
    if (is_array($linkRows)) {
        foreach ($linkRows as $r) {
            $links[] = array(
                'subsystem'          => $r->subsystem,
                'reference_id'       => $r->reference_id,
                'reference_userpkey' => (int)$r->reference_userpkey,
                'reference_metadata' => $r->reference_metadata ? json_decode($r->reference_metadata, true) : null,
                'created_at'         => $r->created_at,
                'modified_at'        => $r->modified_at,
            );
        }
    }

    // ---- Resolve View <Subsystem> URL server-side. ----
    // Cross-system auth model: a sample is mirrored from a host project
    // whose visibility is owned by THAT subsystem, not by StraboSamples.
    // If the page viewer isn't the host project owner AND the project
    // isn't public, the existing subsystem pages will show "Project Not
    // Found" — better UX to disable the button up front and tell the
    // user why than to dangle a link that goes nowhere.
    //
    // Field detail page does its own session/owner check; let it through.
    // Micro + Experimental gate explicitly here so the button hides when
    // the viewer genuinely can't reach the page.
    $viewerPkey = (int)$userpkey;

    // Batch-lookup micro_projectmetadata for every micro link's project.
    // IMPORTANT: micro_projectmetadata.strabo_id is NOT unique — when
    // multiple users upload the same project file, each gets a row with
    // the same strabo_id but a different (id, userpkey). The link's
    // reference_userpkey identifies which user's copy of the project
    // this link points at, so we key the index on (strabo_id, userpkey)
    // and resolve using that composite. Keying on strabo_id alone would
    // arbitrarily collapse copies and produce wrong auth verdicts.
    $microProjectIndex = array();
    $microStraboIds = array();
    foreach ($links as $l) {
        if ($l['subsystem'] !== 'micro') continue;
        $sid = isset($l['reference_metadata']['project_strabo_id']) ? $l['reference_metadata']['project_strabo_id'] : null;
        if ($sid !== null && $sid !== '') $microStraboIds[$sid] = true;
    }
    if ($microStraboIds) {
        $params = array_keys($microStraboIds);
        $placeholders = array();
        foreach ($params as $i => $_) $placeholders[] = '$' . ($i + 1);
        $sql = "SELECT id, strabo_id, ispublic, userpkey, name
                  FROM micro_projectmetadata
                 WHERE strabo_id IN (" . implode(',', $placeholders) . ")";
        $rows = $db->get_results_prepared($sql, $params);
        if (is_array($rows)) {
            foreach ($rows as $pr) {
                $microProjectIndex[$pr->strabo_id . '|' . (int)$pr->userpkey] = $pr;
            }
        }
    }

    // Batch-lookup straboexp.experiment + project.ispublic for every exp link.
    $expIndex = array();
    $expUuids = array();
    foreach ($links as $l) {
        if ($l['subsystem'] !== 'experimental') continue;
        $u = isset($l['reference_metadata']['experiment_uuid']) ? $l['reference_metadata']['experiment_uuid'] : null;
        if ($u !== null && $u !== '') $expUuids[$u] = true;
    }
    if ($expUuids) {
        $params = array_keys($expUuids);
        $placeholders = array();
        foreach ($params as $i => $_) $placeholders[] = '$' . ($i + 1);
        $sql = "SELECT e.uuid AS experiment_uuid, e.pkey AS experiment_pkey,
                       e.userpkey AS experiment_userpkey,
                       COALESCE(p.ispublic, FALSE) AS project_ispublic,
                       p.name AS project_name, e.id AS experiment_human_id
                  FROM straboexp.experiment e
             LEFT JOIN straboexp.project p ON p.pkey = e.project_pkey
                 WHERE e.uuid IN (" . implode(',', $placeholders) . ")";
        $rows = $db->get_results_prepared($sql, $params);
        if (is_array($rows)) {
            foreach ($rows as $er) {
                $expIndex[$er->experiment_uuid] = $er;
            }
        }
    }

    foreach ($links as &$l) {
        $l['view_href']        = null;
        $l['view_unavailable'] = null;
        $meta = $l['reference_metadata'] ?: array();
        if ($l['subsystem'] === 'field') {
            if (!empty($meta['dataset_id'])) {
                $l['view_href'] = '/StraboFieldDatasetDetail/?dataset_id=' . rawurlencode((string)$meta['dataset_id']);
                if ((int)$l['reference_userpkey'] > 0) $l['view_href'] .= '&owner=' . (int)$l['reference_userpkey'];
                // Open on the sample's own spot (the dataset page selects and zooms to it).
                if (ctype_digit((string)$l['reference_id'])) $l['view_href'] .= '&spot_id=' . $l['reference_id'];
            }
        } elseif ($l['subsystem'] === 'micro') {
            $sid = isset($meta['project_strabo_id']) ? $meta['project_strabo_id'] : null;
            $key = ($sid !== null) ? ($sid . '|' . (int)$l['reference_userpkey']) : null;
            if ($key !== null && isset($microProjectIndex[$key])) {
                $pr = $microProjectIndex[$key];
                $isPublic = ($pr->ispublic === 't' || $pr->ispublic === true || $pr->ispublic === 'true');
                $isOwner  = ((int)$pr->userpkey === $viewerPkey);
                if ($isPublic || $isOwner) {
                    // Upload-stable permalink into the tier-agnostic front door
                    // (/microproject routes tiers itself); the old tier-picked
                    // pkey URLs remain as fallback if a slug cannot be minted.
                    $microPid = (int)$pr->id;
                    $mslug = micro_permalink_get_or_create($db, $sid, (int)$pr->userpkey);
                    if ($mslug !== null) {
                        $l['view_href'] = '/microproject?m=' . $mslug;
                    } elseif (is_dir(__DIR__ . "/straboMicroFiles/$microPid/webImages")) {
                        $l['view_href'] = '/straboMicroView/view?p=' . $microPid;
                    } else {
                        $l['view_href'] = '/microproject?id=' . $microPid;
                    }
                } else {
                    $l['view_unavailable'] = 'Host StraboMicro project is private and owned by another user.';
                }
            } else {
                $l['view_unavailable'] = 'Host StraboMicro project not found.';
            }
        } elseif ($l['subsystem'] === 'experimental') {
            $u = isset($meta['experiment_uuid']) ? $meta['experiment_uuid'] : null;
            if ($u !== null && isset($expIndex[$u])) {
                $er = $expIndex[$u];
                $isPublic = ($er->project_ispublic === 't' || $er->project_ispublic === true || $er->project_ispublic === 'true');
                $isOwner  = ((int)$er->experiment_userpkey === $viewerPkey);
                if ($isPublic || $isOwner) {
                    // Link to the native StraboExperimental viewer (Vue SPA route),
                    // which itself offers the overview page + JSON/PDF downloads and
                    // applies the Samples spine overlay. Keyed on experiment pkey.
                    $l['view_href'] = '/experimental/view_experiment?e=' . (int)$er->experiment_pkey;
                } else {
                    $l['view_unavailable'] = 'Host StraboExperimental project is private and owned by another user.';
                }
            } else {
                $l['view_unavailable'] = 'Host StraboExperimental experiment not found.';
            }
        }
    }
    unset($l);

    // ---- Host project / dataset names for the cards. ----
    // Looked up live (the link rows keep only ids, and names change).
    // Field: walk from the spot owner's User node to the spot, so a spot
    // moved to another dataset shows where it is now. Micro / Exp: only
    // when the viewer can reach the host (view_href set), so a private
    // project's name stays private.
    $fieldPairs = array();
    foreach ($links as $l) {
        if ($l['subsystem'] === 'field' && ctype_digit((string)$l['reference_id'])) {
            $fieldPairs[(int)$l['reference_userpkey'] . ',' . $l['reference_id']] = true;
        }
    }
    $fieldNames = array();
    if ($fieldPairs) {
        try {
            $rows = $neodb->get_results(
                "UNWIND [[" . implode('],[', array_keys($fieldPairs)) . "]] AS pr
                 MATCH (u:User {userpkey: pr[0]})-[:HAS_PROJECT]->(p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot {id: pr[1]})
                 RETURN pr[0] AS upk, pr[1] AS sid,
                        coalesce(p.desc_project_name, p.name, '') AS project_name,
                        coalesce(d.name, '') AS dataset_name"
            );
            foreach ((is_array($rows) ? $rows : array()) as $r) {
                $fieldNames[(int)$r->value('upk') . '|' . $r->value('sid')] = $r;
            }
        } catch (\Throwable $e) {
            $neodb->reconnect();   // a failed query leaves the Bolt connection unusable
        }
    }
    $microDatasetIds = array();
    foreach ($links as $l) {
        if ($l['subsystem'] === 'micro' && $l['view_href'] !== null && isset($l['reference_metadata']['dataset_id'])) {
            $microDatasetIds[(int)$l['reference_metadata']['dataset_id']] = true;
        }
    }
    $microDatasetNames = array();
    if ($microDatasetIds) {
        $rows = $db->get_results_prepared(
            "SELECT id, name FROM micro_datasetmetadata WHERE id = ANY($1::int[])",
            array('{' . implode(',', array_keys($microDatasetIds)) . '}')
        );
        foreach ((is_array($rows) ? $rows : array()) as $r) $microDatasetNames[(int)$r->id] = $r->name;
    }
    foreach ($links as &$l) {
        $l['project_name'] = null;
        $l['dataset_name'] = null;
        $l['experiment_id'] = null;
        $meta = $l['reference_metadata'] ?: array();
        if ($l['subsystem'] === 'field') {
            $k = (int)$l['reference_userpkey'] . '|' . $l['reference_id'];
            if (isset($fieldNames[$k])) {
                $l['project_name'] = (string)$fieldNames[$k]->value('project_name');
                $l['dataset_name'] = (string)$fieldNames[$k]->value('dataset_name');
            }
        } elseif ($l['view_href'] === null) {
            continue;
        } elseif ($l['subsystem'] === 'micro') {
            $pr = $microProjectIndex[$meta['project_strabo_id'] . '|' . (int)$l['reference_userpkey']];
            $l['project_name'] = $pr->name;
            $did = isset($meta['dataset_id']) ? (int)$meta['dataset_id'] : 0;
            if (isset($microDatasetNames[$did])) $l['dataset_name'] = $microDatasetNames[$did];
        } elseif ($l['subsystem'] === 'experimental') {
            $l['project_name'] = $expIndex[$meta['experiment_uuid']]->project_name;
            $l['experiment_id'] = $expIndex[$meta['experiment_uuid']]->experiment_human_id;
        }
    }
    unset($l);

    // Collaborators (accepted only — pending invites stay private to the owner).
    $collabRows = $db->get_results_prepared(
        "SELECT c.collaborator_pkey, c.permission_level, c.accepted, c.accepted_at,
                u.firstname, u.lastname, u.email
           FROM strabosamples.sample_collaborators c
           JOIN users u ON u.pkey = c.collaborator_pkey
          WHERE c.sample_id=$1 AND c.sample_userpkey=$2
            AND c.accepted = TRUE AND c.removed_at IS NULL
          ORDER BY c.accepted_at",
        array($sampleId, $ownerPkey)
    );
    $collaborators = array();
    if (is_array($collabRows)) {
        foreach ($collabRows as $c) {
            $name = trim(($c->firstname ?: '') . ' ' . ($c->lastname ?: ''));
            $collaborators[] = array(
                'pkey'             => (int)$c->collaborator_pkey,
                'name'             => $name !== '' ? $name : $c->email,
                'email'            => $c->email,
                'permission_level' => $c->permission_level,
                'initials'         => strtoupper(substr($c->firstname ?: $c->email, 0, 1)
                                              . substr($c->lastname  ?: '', 0, 1)),
            );
        }
    }

    // Owner display name for the metadata block.
    $ownerRow = $db->get_row_prepared(
        "SELECT firstname, lastname, email FROM users WHERE pkey = $1",
        array($ownerPkey)
    );
    $ownerName = '';
    if ($ownerRow) {
        $ownerName = trim(($ownerRow->firstname ?: '') . ' ' . ($ownerRow->lastname ?: ''));
        if ($ownerName === '') $ownerName = $ownerRow->email;
    }

    // Family snapshot — direct queries so public-read works.
    $family = array('focus' => null, 'parent' => null, 'children' => array());
    $family['focus'] = array(
        'id'                     => $sample['id'],
        'userpkey'               => $sample['userpkey'],
        'name'                   => $sample['name'],
        'display_sample_type'    => $sample['display_sample_type'],
        'display_sample_purpose' => $sample['display_sample_purpose'],
    );
    if ($sample['parent_sample_id'] !== null && $sample['parent_userpkey'] !== null) {
        $pRow = $db->get_row_prepared(
            "SELECT id, userpkey, name, display_sample_type, display_sample_purpose
               FROM strabosamples.samples WHERE id=$1 AND userpkey=$2",
            array($sample['parent_sample_id'], $sample['parent_userpkey'])
        );
        if ($pRow) {
            $family['parent'] = array(
                'id'                     => $pRow->id,
                'userpkey'               => (int)$pRow->userpkey,
                'name'                   => $pRow->name,
                'display_sample_type'    => $pRow->display_sample_type,
                'display_sample_purpose' => $pRow->display_sample_purpose,
            );
        } else {
            $family['parent'] = array(
                'orphaned'         => true,
                'parent_sample_id' => $sample['parent_sample_id'],
                'parent_userpkey'  => $sample['parent_userpkey'],
            );
        }
    }
    $childRows = $db->get_results_prepared(
        "SELECT id, userpkey, name, display_sample_type, display_sample_purpose
           FROM strabosamples.samples
          WHERE parent_sample_id=$1 AND parent_userpkey=$2
          ORDER BY created_at",
        array($sampleId, $ownerPkey)
    );
    if (is_array($childRows)) {
        foreach ($childRows as $c) {
            $family['children'][] = array(
                'id'                     => $c->id,
                'userpkey'               => (int)$c->userpkey,
                'name'                   => $c->name,
                'display_sample_type'    => $c->display_sample_type,
                'display_sample_purpose' => $c->display_sample_purpose,
            );
        }
    }

    // Logged-out view (and public only through the IGSN): only what is already public (sample_public.php).
    $privateLinks = array();
    if ($publicOnly) {
        if (empty($publicVia['via_project'])) {
            // Public only through its IGSN: show what SESAR shows, no more.
            $sample['notes'] = null;
            $sample['custom_data'] = null;
            $sample['external_links'] = array();
            $sample['field_data'] = null;
            $sample['micro_data'] = null;
            $sample['experimental_data'] = null;
        }
        $publicLinks = array();
        foreach ($links as $l) {
            if ($l['subsystem'] === 'field') {
                if (samples_public_field_spot($db, $l['reference_id'], $l['reference_userpkey'])) $publicLinks[] = $l;
            } elseif ($l['view_href'] !== null) {
                $publicLinks[] = $l;   // Micro / Exp: view_href is set only for a public host (viewer owns nothing)
            }
        }
        // What stays hidden is told only as a number per system (Jason 2026-11-29):
        // "also used in 1 StraboMicro project that is not public", never a name.
        foreach ($links as $l) {
            if (!in_array($l, $publicLinks, true)) {
                $privateLinks[$l['subsystem']] = (isset($privateLinks[$l['subsystem']]) ? $privateLinks[$l['subsystem']] : 0) + 1;
            }
        }
        if ($privateLinks && $anonymous) $_SESSION['uri'] = $_SERVER['REQUEST_URI'];   // "Log in" returns here
        $links = $publicLinks;
        $collaborators = array();
        $rel = array();
        if (!empty($family['parent']) && empty($family['parent']['orphaned'])) {
            $rel[] = array($family['parent']['id'], $family['parent']['userpkey']);
        }
        foreach ($family['children'] as $c) $rel[] = array($c['id'], $c['userpkey']);
        $relPublic = samples_public_many($db, $rel);
        if (!empty($family['parent']) && (!empty($family['parent']['orphaned'])
                || !isset($relPublic[$family['parent']['id'] . '|' . $family['parent']['userpkey']]))) {
            $family['parent'] = null;
        }
        $family['children'] = array_values(array_filter($family['children'], function ($c) use ($relPublic) {
            return isset($relPublic[$c['id'] . '|' . $c['userpkey']]);
        }));
    }

    // Permission flags: drive Edit/Collaborate button visibility.
    $isOwner = !$anonymous && ((int)$userpkey === $ownerPkey);
    $canEdit = $isOwner;
    if (!$canEdit && !$anonymous) {
        $row = $db->get_row_prepared(
            "SELECT 1 AS ok FROM strabosamples.sample_collaborators
              WHERE sample_id=$1 AND sample_userpkey=$2
                AND collaborator_pkey=$3 AND accepted=TRUE
                AND removed_at IS NULL AND permission_level='edit'
              LIMIT 1",
            array($sampleId, $ownerPkey, (int)$userpkey)
        );
        $canEdit = (bool)$row;
    }
    // "+ New Child Sample": anyone signed in who may read this sample (the same test
    // createSample makes for a parent). The child is made in the viewer's own account.
    $canAddChild = !$anonymous && $svc->canRead($sampleId, $ownerPkey);

    // IGSN at SESAR (StraboSamples IGSN integration): the registration
    // StraboSpot manages for this sample, if any (the IGSN links to its
    // SESAR page, with a badge while we use SESAR's test site), and the
    // owner's "Register IGSN" button (SesarAccess::canUse, D10). The button shows
    // only while the IGSN field is empty or holds text that is not an
    // IGSN; the review (sesar_mint.php) decides everything else.
    // "Pull from SESAR" (D5) shows for the owner while the field holds an
    // IGSN or the sample is linked; the "SESAR record" card shows the last
    // pulled (or minted) SESAR record to signed-in viewers.
    $sesarEnv = SesarAccess::environment();
    $sesarReg = $db->get_row_prepared(
        "SELECT igsn, state, origin, access, snapshot::text AS snapshot, snapshot_at, related_resource_id,
                deactivation_reason, deactivation_requested_at, deactivation_declined_at
           FROM strabosamples.sesar_registrations
          WHERE sample_id = $1 AND sample_userpkey = $2 AND environment = $3 AND active AND state <> 'minting'",
        array($sampleId, $ownerPkey, $sesarEnv)
    );
    $igsnKind = SesarMapper::classifyIgsn($sample['igsn']);
    $sesarPilot = $isOwner && SesarAccess::canUse($userpkey);
    // Phase 7: the IGSN in the field was deactivated at SESAR without our
    // request (kept, badge shown; the owner may register a replacement, D3).
    $sesarGone = null;
    if (!$sesarReg && $igsnKind['normalized'] !== null) {
        $g = $db->get_row_prepared(
            "SELECT igsn, deactivated_at FROM strabosamples.sesar_registrations
              WHERE sample_id = $1 AND sample_userpkey = $2 AND environment = $3 AND state = 'deactivated' AND upper(igsn) = upper($4)
              ORDER BY deactivated_at DESC NULLS LAST LIMIT 1",
            array($sampleId, $ownerPkey, $sesarEnv, $igsnKind['normalized'])
        );
        if ($g) $sesarGone = array('igsn' => $g->igsn, 'at' => $g->deactivated_at ? date('c', strtotime($g->deactivated_at)) : null);
    }
    $sesarSnap = ($sesarReg && $sesarReg->snapshot !== null) ? json_decode($sesarReg->snapshot, true) : null;
    // Field vs the SESAR record as last read, worked out now (no SESAR call), so a fix made in StraboField shows at once.
    $sesarFlags = null;
    if (is_array($sesarSnap) && !$publicOnly && SesarAccess::isConfigured()) {
        try {
            $flagClient = new SesarClient();
            $flagViews = new SesarSampleView($db, $neodb);
            $flagView = $flagViews->build($sampleId, (int)$ownerPkey, true);
            if ($flagView !== null) {
                $sesarFlags = (new SesarPull($db, $flagClient, new SesarConnection($db, $flagClient), $flagViews, $neodb))->fieldFlags($flagView, $sesarSnap, false);
            }
        } catch (Throwable $e) { $sesarFlags = null; }   // a hint only; never break the page
    }
    // Connection state: every SESAR action checks it first and offers "Connect SESAR" (09-28 bug:
    // Register IGSN without a connection stopped on "Checking...").
    $sesarConnSummary = null;
    if ($sesarPilot && SesarAccess::isConfigured()) {
        try { $sesarConnSummary = (new SesarConnection($db, new SesarClient()))->summary($userpkey); } catch (Throwable $e) { $sesarConnSummary = null; }
    }
    $sesar = array(
        'connected'   => $sesarConnSummary !== null && !empty($sesarConnSummary['connected']),
        'reconnect'   => $sesarConnSummary !== null && $sesarConnSummary['status'] === 'needs_reconnect',
        'igsn'        => $sesarReg ? $sesarReg->igsn : null,
        'field_igsn'  => $igsnKind['normalized'],   // the IGSN field, normalized (a pulled link keeps the user's spelling)
        'landing_url' => $sesarReg ? SesarAccess::landingUrl($sesarReg->igsn, $sesarEnv) : null,
        'sandbox'     => $sesarEnv === 'sandbox',
        'can_mint'    => $sesarPilot && !$sesarReg
                         && (in_array($igsnKind['kind'], array('empty', 'invalid'), true) || $sesarGone !== null),
        'gone'        => $sesarGone,
        // Phase 7 (D7 + Q1-Q3): request deactivation of a managed IGSN; its pending / declined state.
        'deact'       => ($sesarReg && !$publicOnly) ? array(
            'can_request'  => $sesarPilot && $sesarReg->access === 'managed' && $sesarReg->state === 'active',
            'requested'    => $sesarReg->state === 'deactivation_requested',
            'reason'       => $sesarReg->deactivation_reason !== null
                              ? (isset(SesarDeactivate::REASONS[$sesarReg->deactivation_reason]) ? SesarDeactivate::REASONS[$sesarReg->deactivation_reason] : $sesarReg->deactivation_reason)
                              : null,
            'requested_at' => $sesarReg->deactivation_requested_at ? date('c', strtotime($sesarReg->deactivation_requested_at)) : null,
            'declined_at'  => ($sesarReg->state === 'active' && $sesarReg->deactivation_declined_at) ? date('c', strtotime($sesarReg->deactivation_declined_at)) : null,
            'can_check'    => $sesarPilot,
            // Recorded with "Show as requested" (no reason: not sent from here); the owner may take it back.
            'can_release'  => $sesarPilot && $sesarReg->state === 'deactivation_requested' && $sesarReg->deactivation_reason === null,
        ) : null,
        'can_pull'    => $sesarPilot && ($sesarReg || in_array($igsnKind['kind'], array('sesar', 'doi'), true)),
        'record'      => (!$publicOnly && is_array($sesarSnap)) ? SesarPull::summary($sesarSnap) : null,
        'record_at'   => ($sesarReg && $sesarReg->snapshot_at) ? date('c', strtotime($sesarReg->snapshot_at)) : null,
        'readonly'    => $sesarReg ? $sesarReg->access === 'readonly' : false,
        'differs'     => (!$publicOnly && is_array($sesarFlags)) ? $sesarFlags : array(),
        'link_back'   => $sesarReg && $sesarReg->related_resource_id !== null,   // the SESAR record names this page
        // Owner may unlink a PULLED link (never a minted IGSN) to move it to another sample.
        'can_unlink'  => $sesarPilot && $sesarReg && $sesarReg->origin === 'linked' && $sesarReg->state === 'active',
        'push'        => null,
    );
    // "Differs from the SESAR record" (Phase 6, P1 + P4): owner + canUse,
    // managed links only; no SESAR call (sample vs the stored snapshot).
    if ($sesarPilot && $sesarReg && $sesarReg->access === 'managed' && SesarAccess::isConfigured()) {
        try {
            $sesarClient = new SesarClient();
            $sesarConn = new SesarConnection($db, $sesarClient);
            $sesarViews = new SesarSampleView($db, $neodb);
            $sesarPush = new SesarPush($db, $sesarClient, $sesarConn, $sesarViews,
                new SesarMint($db, $sesarClient, $sesarConn, new SesarVocab($db, $sesarClient), $sesarViews, null),
                new SesarPull($db, $sesarClient, $sesarConn, $sesarViews, $neodb));
            $sesar['push'] = $sesarPush->status($userpkey, $sampleId);
        } catch (Throwable $e) {
            $sesar['push'] = null;   // the badge is a convenience; never break the page
        }
    }

    $payload = array(
        'sesar'         => $sesar,
        'sample'        => $sample,
        'owner'         => array('pkey' => $ownerPkey, 'name' => $ownerName),
        'links'         => $links,
        'collaborators' => $collaborators,
        'family'        => $family,
        'permissions'   => array('isOwner' => $isOwner, 'canEdit' => $canEdit, 'canAddChild' => $canAddChild),
        'anonymous'     => $anonymous,
        'public_only'   => $publicOnly,
        'private_links' => (object)$privateLinks,
    );
}

// Build the canonical Share URL from the request host so it's correct
// across staging / prod without hard-coding.
$shareScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$shareHost   = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'strabospot.org';
$shareUrl    = $shareScheme . '://' . $shareHost . '/samples/' . $ownerPkey . '/' . rawurlencode((string)$sampleId);

include("includes/mheader.php");
?>

<style>
.sd-wrap { max-width: 1100px; margin: 0 auto; padding: 0 1em; color: #ffffff; }
/* Logged-out read-only view: no My Samples, no change history. */
.sd-anon #sd-back-link, .sd-anon #sd-changelog-btn, .sd-public-only #sd-changelog-btn { display: none !important; }
.sd-header {
    text-align: center;
    margin-bottom: 1em;
}
.sd-back-link {
    display: block;
    text-align: left;
    margin: 0 0 0.4em 0;
    color: rgba(255, 255, 255, 0.6);
    font-size: 0.9em;
    text-decoration: none;
}
.sd-back-link:hover {
    color: #e44c65;
    text-decoration: none;
}
.sd-header h1 {
    color: #ffffff;
    margin-bottom: 0.5em;
    border-bottom: 3px solid #e44c65;
    display: inline-block;
    padding-bottom: 0.3em;
}
/* Two rows: Share + the (long) sample URL, then the actions (Collaborate,
   then the SESAR group). One wrapping row pushed Send to SESAR onto a line
   of its own once the SESAR buttons showed. */
.sd-actions { margin-bottom: 1.25em; }
.sd-actions-share, .sd-actions-row {
    display: flex;
    flex-wrap: wrap;
    gap: 0.75em;
    justify-content: center;
    align-items: center;
}
.sd-actions-row { margin-top: 0.75em; }
.sd-actions-row[hidden] { display: none; }
.sd-action-btn {
    background: #e44c65;
    color: #ffffff;
    border: none;
    border-radius: 4px;
    padding: 0.55em 1.05em;
    cursor: pointer;
    font-size: 0.95em;
    text-decoration: none;
}
.sd-action-btn:hover { background: #f06880; color: #ffffff; }
.sd-sesar-test { display: inline-block; margin-left: 0.4em; font-size: 0.78em; padding: 0 0.5em; border-radius: 4px;
    background: rgba(240,180,60,0.18); color: #f3c97a; border: 1px solid rgba(240,180,60,0.45); }
.sd-sesar-meta { color: rgba(255,255,255,0.65); font-size: 0.9em; margin: -0.3em 0 0.8em; }
.sd-sesar-dl { display: grid; grid-template-columns: 12em 1fr; gap: 0.3em 1.2em; margin: 0; }
.sd-sesar-dl dt { color: rgba(255,255,255,0.6); }
.sd-sesar-dl dd { margin: 0; word-break: break-word; }
.sd-sesar-push { margin: 0 0 0.9em; padding: 0.6em 0.9em; border-radius: 4px; font-size: 0.92em;
    background: rgba(240,180,60,0.12); border: 1px solid rgba(240,180,60,0.4); }
.sd-sesar-push a.sd-action-btn { margin: 0.5em 0 0; }
.sd-sesar-gone { display: inline-block; margin-left: 0.4em; font-size: 0.78em; padding: 0 0.5em; border-radius: 4px;
    background: rgba(228,76,101,0.16); color: #f5a3b3; border: 1px solid rgba(228,76,101,0.45); }
.sd-sesar-deact { margin-top: 0.9em; font-size: 0.92em; }
.sd-sesar-deact .sd-sesar-pending { padding: 0.6em 0.9em; border-radius: 4px; background: rgba(240,180,60,0.12); border: 1px solid rgba(240,180,60,0.4); }
.sd-sesar-btns { display: flex; flex-wrap: wrap; gap: 0.6em; margin-top: 0.9em; }
.sd-sesar-btns:empty { display: none; }
.sd-sesar-retire { margin: 1.4em 0 0; font-size: 0.82em; color: rgba(255,255,255,0.5); }
.sd-sesar-retire a { color: rgba(255,255,255,0.65); text-decoration: underline; }
.sd-sesar-unlink { margin-top: 0.9em; font-size: 0.92em; }
.sd-sesar-unlink p { margin: 0 0 0.6em; }
.sd-sesar-unlink .sd-sesar-err { color: #ff8a80; margin-top: 0.5em; }
.sd-sesar-differs { margin-top: 0.9em; padding: 0.6em 0.9em; border-radius: 4px; font-size: 0.92em;
    background: rgba(240,180,60,0.12); border: 1px solid rgba(240,180,60,0.35); color: rgba(255,255,255,0.85); }
@media (max-width: 640px) {
    .sd-sesar-dl { grid-template-columns: 1fr; }
    .sd-sesar-dl dt { margin-top: 0.5em; }
}
.sd-action-btn.outline {
    background: transparent;
    color: #e44c65;
    border: 1px solid #e44c65;
}
.sd-action-btn.outline:hover { background: rgba(228, 76, 101, 0.12); }
.sd-share-line {
    color: rgba(255, 255, 255, 0.75);
    font-size: 0.92em;
    word-break: break-all;
}
.sd-share-line strong { color: #ffffff; margin-right: 0.4em; }

.sd-avatars { display: inline-flex; gap: 0.4em; margin-left: 0.4em; }
.sd-avatar {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px; height: 28px;
    border-radius: 50%;
    background: #4fa8c1;
    color: #ffffff;
    font-size: 0.78em;
    font-weight: 700;
    border: 2px solid rgba(255,255,255,0.25);
    cursor: default;
}
.sd-avatar[title] { cursor: help; }

.sd-section {
    background: rgba(255, 255, 255, 0.04);
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 6px;
    padding: 1.25em 1.5em;
    margin-bottom: 1.25em;
}
.sd-section h3 {
    color: #ffffff;
    font-size: 1.1em;
    margin-bottom: 0.6em;
    border-bottom: 1px solid rgba(255,255,255,0.12);
    padding-bottom: 0.4em;
}
.sd-metadata-row {
    display: grid;
    grid-template-columns: minmax(320px, 1fr) 280px;
    gap: 1.5em;
    align-items: start;
}
.sd-metadata-fields { color: rgba(255, 255, 255, 0.88); font-size: 0.95em; line-height: 1.7; }
.sd-metadata-fields .sd-field-label {
    color: rgba(255, 255, 255, 0.6);
    margin-right: 0.5em;
    font-weight: 600;
}
.sd-metadata-actions { margin-top: 0.9em; display: flex; gap: 0.5em; flex-wrap: wrap; }

.sd-family-widget {
    background: rgba(255, 255, 255, 0.05);
    border-radius: 4px;
    padding: 0.5em;
    height: 240px;
    position: relative;
    display: flex;
    flex-direction: column;
}
.sd-family-widget svg {
    flex: 1;
    width: 100%;
    height: 100%;
    display: block;
    transition: opacity 0.18s ease;
}
.sd-family-widget.sd-family-loading svg { opacity: 0.35; }

/* Node groups translate to position; CSS transition on transform animates
   the position change when the user re-focuses on a different node. */
.sd-family-node {
    cursor: pointer;
    transition: transform 0.45s cubic-bezier(0.3, 0.65, 0.4, 1);
}
.sd-family-node circle {
    fill: rgba(255,255,255,0.85);
    stroke: rgba(255,255,255,0.35);
    stroke-width: 2;
    transition: r 0.18s ease, fill 0.18s ease, stroke 0.18s ease;
}
.sd-family-node text {
    font-size: 11px;
    fill: #ffffff;
    text-anchor: middle;
    pointer-events: none;
    transition: font-weight 0.15s ease;
}
.sd-family-node.focus circle { fill: #e44c65; stroke: rgba(255,255,255,0.55); }
.sd-family-node.orphan circle { fill: rgba(180,180,180,0.55); stroke: rgba(255,255,255,0.25); stroke-dasharray: 3 3; }
.sd-family-node.hovered circle { r: 22; stroke: rgba(255, 200, 110, 0.95); stroke-width: 3; }
.sd-family-node.hovered text { font-weight: 700; }

.sd-family-edge {
    stroke: rgba(255,255,255,0.45);
    stroke-width: 1.5;
    fill: none;
    transition: stroke 0.18s ease, stroke-width 0.18s ease, opacity 0.18s ease;
}
.sd-family-edge.highlighted { stroke: rgba(255, 200, 110, 0.95); stroke-width: 2.5; }

/* Initial fade-in / scale-in. Each node gets an animation-delay set via
   inline style so the group appears to assemble rather than pop. Edges
   fade in slightly behind. */
@keyframes sd-family-node-in {
    from { opacity: 0; transform: var(--sd-from, translate(140px, 120px)) scale(0.4); }
    to   { opacity: 1; }
}
@keyframes sd-family-edge-in {
    from { opacity: 0; }
    to   { opacity: 1; }
}
.sd-family-node.entering { animation: sd-family-node-in 0.45s cubic-bezier(0.2, 0.7, 0.4, 1) backwards; }
.sd-family-edge.entering { animation: sd-family-edge-in 0.4s ease-out 0.15s backwards; }

/* Breadcrumb bar — surfaces only while the user has drifted from the
   URL-driven sample via mini-explorer navigation. */
.sd-family-breadcrumb {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5em;
    padding: 0.35em 0.5em;
    font-size: 0.82em;
    color: rgba(255,255,255,0.85);
    border-bottom: 1px solid rgba(255,255,255,0.08);
    margin-bottom: 0.25em;
}
.sd-family-breadcrumb[hidden] { display: none; }
.sd-family-back {
    background: none;
    border: none;
    color: rgba(255,255,255,0.85);
    cursor: pointer;
    padding: 0;
    font: inherit;
    text-decoration: underline;
    text-underline-offset: 2px;
}
.sd-family-back:hover { color: #fff; }
/* Lock color / decoration across all link states — site-wide a:hover
   in massets/css/main.css otherwise wipes the text on hover. */
.sd-family-open,
.sd-family-open:link,
.sd-family-open:visited,
.sd-family-open:hover,
.sd-family-open:focus,
.sd-family-open:active {
    background: rgba(228, 76, 101, 0.85);
    color: #fff;
    border: none;
    border-radius: 3px;
    padding: 0.18em 0.6em;
    font-size: 0.95em;
    cursor: pointer;
    text-decoration: none;
}
.sd-family-open:hover,
.sd-family-open:focus { background: #e44c65; }

/* Hover tooltip — replaces the click-driven detail card with a lighter-
   weight quick-recon affordance. */
.sd-family-tooltip {
    position: absolute;
    pointer-events: none;
    background: rgba(28, 28, 42, 0.96);
    border: 1px solid rgba(255,255,255,0.18);
    border-radius: 4px;
    padding: 0.45em 0.65em;
    font-size: 0.82em;
    color: #fff;
    box-shadow: 0 4px 14px rgba(0, 0, 0, 0.4);
    max-width: 220px;
    z-index: 2;
    opacity: 0;
    transition: opacity 0.15s ease;
}
.sd-family-tooltip.visible { opacity: 1; }
.sd-family-tooltip-name { font-weight: 600; margin-bottom: 0.2em; }
.sd-family-tooltip-meta { color: rgba(255,255,255,0.65); font-size: 0.95em; }
.sd-family-tooltip-hint { color: rgba(255,200,110,0.85); font-size: 0.9em; margin-top: 0.25em; font-style: italic; }

.sd-type-tabs {
    display: flex;
    flex-wrap: wrap;
    gap: 0.4em;
    margin-bottom: 1.25em;
    color: rgba(255,255,255,0.7);
    font-size: 0.95em;
    align-items: center;
}
.sd-tab {
    background: rgba(255,255,255,0.06);
    border: 1px solid rgba(255,255,255,0.2);
    color: rgba(255,255,255,0.85);
    border-radius: 999px;
    padding: 0.35em 0.95em;
    cursor: pointer;
    font-size: 0.9em;
}
.sd-tab:hover:not(.active) { background: rgba(255,255,255,0.12); }
.sd-tab.active { background: #e44c65; border-color: #e44c65; color: #ffffff; }

.sd-link-card {
    background: rgba(255, 255, 255, 0.04);
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 6px;
    padding: 1em 1.2em;
    margin-bottom: 0.9em;
    color: #ffffff;
    position: relative;
}
.sd-link-card-head {
    display: flex;
    align-items: center;
    gap: 0.6em;
    color: rgba(255,255,255,0.8);
    font-size: 0.92em;
    margin-bottom: 0.6em;
}
.sd-link-card-head .sd-link-icon {
    width: 26px;
    height: 26px;
    opacity: 0.9;
    object-fit: contain;
    vertical-align: middle;
}
.sd-link-card-head .sd-view-btn { margin-left: auto; }
.sd-link-fields {
    color: rgba(255,255,255,0.88);
    font-size: 0.92em;
    line-height: 1.55;
}
.sd-link-fields .sd-field-label {
    color: rgba(255,255,255,0.55);
    margin-right: 0.4em;
    font-weight: 600;
}
.sd-view-btn {
    background: #e44c65;
    color: #ffffff;
    border: none;
    border-radius: 4px;
    padding: 0.4em 0.85em;
    font-size: 0.85em;
    cursor: pointer;
    text-decoration: none;
}
.sd-view-btn:hover { background: #f06880; color: #ffffff; }
.sd-view-btn-disabled {
    background: rgba(255,255,255,0.08);
    color: rgba(255,255,255,0.45);
    cursor: not-allowed;
    text-decoration: none;
}
.sd-view-btn-disabled:hover {
    background: rgba(255,255,255,0.08);
    color: rgba(255,255,255,0.45);
}

/* ---- StraboField card: map, counts, photos (2026-11-29) ---- */
.sd-card-what { color: rgba(255,255,255,0.62); }
.sd-fc-row { display: flex; flex-wrap: wrap; gap: 1.2em 1.5em; }
.sd-fc-mapcol { flex: 0 0 260px; max-width: 100%; }
.sd-fc-map {
    height: 180px;
    border-radius: 5px;
    background: rgba(255,255,255,0.07);
    overflow: hidden;
    position: relative;
}
.sd-fc-map .sd-fc-wait {
    position: absolute; inset: 0;
    display: flex; align-items: center; justify-content: center;
    text-align: center; padding: 0 1em;
    font-size: 0.85em; color: rgba(255,255,255,0.62);
}
.sd-fc-map .ol-zoom { top: 6px; left: 6px; }
.sd-fc-coords { font-size: 0.82em; color: rgba(255,255,255,0.66); margin-top: 0.35em; }
.sd-fc-info { flex: 1 1 320px; min-width: 0; display: flex; flex-direction: column; gap: 0.9em; }
.sd-fc-sub {
    font-size: 0.78em; letter-spacing: 0.06em; text-transform: uppercase;
    color: rgba(255,255,255,0.62); font-weight: 600; margin-bottom: 0.45em;
}
.sd-fc-counts { display: flex; flex-wrap: wrap; gap: 0.7em 1.7em; }
.sd-fc-count { display: flex; flex-direction: column; min-width: 5.2em; }
.sd-fc-count b { font-size: 1.4em; font-weight: 700; color: #ffffff; line-height: 1.2; }
.sd-fc-count.zero b { color: rgba(255,255,255,0.5); }
.sd-fc-count span { font-size: 0.82em; color: rgba(255,255,255,0.66); }
.sd-fc-chips { display: flex; flex-wrap: wrap; gap: 0.4em; }
.sd-fc-chip,
.sd-fc-chip:link,
.sd-fc-chip:visited {
    display: inline-block;
    border: 1px solid rgba(255,255,255,0.22);
    border-radius: 999px;
    padding: 0.15em 0.8em;
    font-size: 0.85em;
    color: rgba(255,255,255,0.88);
    text-decoration: none;
}
a.sd-fc-chip:hover, a.sd-fc-chip:focus { border-color: #e44c65; color: #ffffff; }
.sd-fc-photos { margin-top: 1.1em; }
.sd-fc-thumbs { display: flex; flex-wrap: wrap; gap: 0.7em; align-items: flex-start; }
.sd-fc-thumb {
    width: 150px;
    padding: 0;
    border: 1px solid rgba(255,255,255,0.16);
    border-radius: 5px;
    background: rgba(255,255,255,0.05);
    color: #ffffff;
    font: inherit;
    text-align: left;
    cursor: pointer;
    overflow: hidden;
    /* the site theme styles every button: undo what does not fit a tile */
    height: auto; line-height: 1.35; letter-spacing: 0; text-transform: none;
    box-shadow: none; white-space: normal;
}
.sd-fc-thumb:hover, .sd-fc-thumb:focus { border-color: #e44c65; background: rgba(255,255,255,0.09); box-shadow: none; }
.sd-fc-thumb img { display: block; width: 100%; height: 105px; object-fit: cover; background: rgba(255,255,255,0.07); }
.sd-fc-thumb-cap { display: block; padding: 0.4em 0.55em; font-size: 0.82em; overflow-wrap: anywhere; }
.sd-fc-thumb-cap small { display: block; color: rgba(255,255,255,0.66); font-size: 0.92em; }
.sd-fc-thumb[hidden] { display: none; }
.sd-fc-more {
    background: none; border: none; box-shadow: none; padding: 0; margin-top: 0.7em; height: auto;
    color: #f2849a; font: inherit; font-size: 0.88em; cursor: pointer; text-decoration: underline;
    text-underline-offset: 2px; letter-spacing: 0; text-transform: none; line-height: 1.4;
}
.sd-fc-more:hover, .sd-fc-more:focus { color: #ffffff; background: none; box-shadow: none; }
.sd-fc-note { font-size: 0.85em; color: rgba(255,255,255,0.62); }
.sd-fc-thumb-none {
    display: flex; align-items: center; justify-content: center; text-align: center;
    height: 105px; padding: 0 0.6em;
    background: rgba(255,255,255,0.07);
    font-size: 0.8em; color: rgba(255,255,255,0.62);
}
/* ---- StraboMicro card: micrographs (2026-11-29) ---- */
.sd-mc { display: flex; flex-direction: column; gap: 0.9em; }
.sd-mc .sd-link-card-head { margin-bottom: 0; }
.sd-card-btns { margin-left: auto; display: flex; flex-wrap: wrap; gap: 0.5em; align-items: center; }
.sd-link-card-head .sd-card-btns .sd-view-btn { margin-left: 0; }
.sd-view-btn-alt,
.sd-view-btn-alt:link,
.sd-view-btn-alt:visited {
    background: transparent;
    color: #f2849a;
    border: 1px solid #e44c65;
    border-radius: 4px;
    padding: calc(0.4em - 1px) 0.85em;
    font-size: 0.85em;
    text-decoration: none;
}
.sd-view-btn-alt:hover, .sd-view-btn-alt:focus { background: #e44c65; color: #ffffff; }
.sd-mc .sd-fc-photos { margin-top: 0; }
/* ---- StraboExperimental card (2026-11-29) ---- */
.sd-xc { display: flex; flex-direction: column; gap: 0.9em; }
.sd-xc .sd-link-card-head { margin-bottom: 0; }
.sd-xc-cols { display: flex; flex-wrap: wrap; gap: 1em 2.5em; }
.sd-xc-col { flex: 1 1 280px; min-width: 0; }
.sd-xc-row {
    display: flex; justify-content: space-between; gap: 1em;
    padding: 0.3em 0; border-bottom: 1px solid rgba(255,255,255,0.08);
    font-size: 0.9em; line-height: 1.4;
}
.sd-xc-row > span:first-child { min-width: 0; overflow-wrap: anywhere; }
.sd-xc-row small { display: block; color: rgba(255,255,255,0.62); font-size: 0.9em; }
.sd-xc-row .sd-xc-val { white-space: nowrap; color: rgba(255,255,255,0.88); }
.sd-xc-row a, .sd-xc-row a:link, .sd-xc-row a:visited { color: #f2849a; white-space: nowrap; }
.sd-xc-row a:hover, .sd-xc-row a:focus { color: #ffffff; }
.sd-xc .sd-fc-photos { margin-top: 0; }
/* ---- "Also used in a project that is not public" (logged-out visitors) ---- */
.sd-private-card {
    border: 1px dashed rgba(255,255,255,0.25);
    border-radius: 6px;
    padding: 0.9em 1.2em;
    margin-bottom: 0.9em;
    display: flex; flex-wrap: wrap; align-items: center; gap: 0.6em 0.9em;
    color: rgba(255,255,255,0.78);
    font-size: 0.92em;
}
.sd-private-card .sd-link-icon { width: 24px; height: 24px; opacity: 0.6; object-fit: contain; }
.sd-private-card .sd-private-text { flex: 1 1 320px; min-width: 0; }
.sd-private-card strong { color: #ffffff; font-weight: 600; }
.sd-private-card a, .sd-private-card a:link, .sd-private-card a:visited { color: #f2849a; }
.sd-private-card a:hover, .sd-private-card a:focus { color: #ffffff; }
.sd-iv-none { font-size: 0.95em; color: rgba(255,255,255,0.62); padding: 0 2em; text-align: center; }
.sd-iv-none[hidden] { display: none; }

/* ---- Larger image view (photos now; micrographs later) ---- */
.sd-iv-overlay {
    position: fixed; inset: 0; z-index: 10000;
    background: rgba(8, 9, 12, 0.9);
    display: flex; align-items: stretch; justify-content: center;
    padding: 2.2em;
}
.sd-iv-overlay[hidden] { display: none; }
.sd-iv {
    flex: 1 1 auto; max-width: 1280px; min-width: 0;
    background: #1c1d26;
    border: 1px solid rgba(255,255,255,0.16);
    border-radius: 8px;
    display: flex; overflow: hidden;
    color: #ffffff;
}
.sd-iv-stage {
    flex: 1 1 auto; min-width: 0; position: relative;
    background: #111218;
    display: flex; align-items: center; justify-content: center;
}
.sd-iv-stage img { max-width: 100%; max-height: 100%; object-fit: contain; display: block; }
.sd-iv-count {
    position: absolute; left: 0; right: 0; bottom: 0.7em;
    text-align: center; font-size: 0.82em; color: rgba(255,255,255,0.75);
    pointer-events: none; text-shadow: 0 1px 3px #000;
}
.sd-iv-nav, .sd-iv-close {
    width: 44px; height: 44px; min-width: 44px; padding: 0;
    border-radius: 50%;
    border: 1px solid rgba(255,255,255,0.3);
    background: rgba(28,29,38,0.85);
    color: #ffffff;
    display: flex; align-items: center; justify-content: center;
    cursor: pointer; box-shadow: none; line-height: 1; letter-spacing: 0;
}
.sd-iv-nav:hover, .sd-iv-nav:focus, .sd-iv-close:hover, .sd-iv-close:focus { background: #e44c65; border-color: #e44c65; box-shadow: none; }
.sd-iv-nav { position: absolute; top: 50%; margin-top: -22px; }
.sd-iv-prev { left: 0.8em; }
.sd-iv-next { right: 0.8em; }
.sd-iv-nav[hidden] { display: none; }
.sd-iv-side {
    flex: 0 0 320px; box-sizing: border-box;
    padding: 1.3em 1.4em;
    border-left: 1px solid rgba(255,255,255,0.12);
    display: flex; flex-direction: column; gap: 0.9em;
    overflow-y: auto;
}
.sd-iv-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 0.8em; }
.sd-iv-title { margin: 0; font-size: 1.25em; font-weight: 600; color: #ffffff; overflow-wrap: anywhere; line-height: 1.3; }
.sd-iv-subtitle { margin: 0.2em 0 0 0; font-size: 0.85em; color: rgba(255,255,255,0.7); }
.sd-iv-k {
    display: block; font-size: 0.75em; letter-spacing: 0.05em; text-transform: uppercase;
    color: rgba(255,255,255,0.62); font-weight: 600;
}
.sd-iv-v { margin: 0.1em 0 0 0; font-size: 0.92em; line-height: 1.45; overflow-wrap: anywhere; }
.sd-iv-open,
.sd-iv-open:link,
.sd-iv-open:visited {
    margin-top: auto;
    background: #e44c65; color: #ffffff;
    border-radius: 4px; padding: 0.7em 0.9em;
    font-size: 0.9em; text-align: center; text-decoration: none;
}
.sd-iv-open:hover, .sd-iv-open:focus { background: #f06880; color: #ffffff; }
@media (max-width: 800px) {
    .sd-fc-mapcol { flex: 1 1 100%; }
    .sd-fc .sd-link-card-head, .sd-mc .sd-link-card-head, .sd-xc .sd-link-card-head { flex-wrap: wrap; }
    .sd-xc .sd-link-card-head .sd-view-btn { margin-left: 0; }
    .sd-fc .sd-link-card-head .sd-view-btn { margin-left: 0; }
    .sd-mc .sd-card-btns { margin-left: 0; }
    .sd-fc-thumb { width: calc(50% - 0.35em); }
    .sd-iv-overlay { padding: 0.6em; }
    .sd-iv { flex-direction: column; overflow-y: auto; }
    .sd-iv-stage { flex: 0 0 auto; min-height: 45vh; }
    .sd-iv-stage img { max-height: 60vh; }
    .sd-iv-side { flex: 0 0 auto; border-left: none; border-top: 1px solid rgba(255,255,255,0.12); overflow-y: visible; }
}

.sd-empty-cards {
    text-align: center;
    margin: 1.5em 0 3em 0;
    color: rgba(255,255,255,0.55);
}

.sd-notfound {
    text-align: center;
    margin: 4em auto;
    color: rgba(255,255,255,0.75);
}

@media (max-width: 800px) {
    .sd-metadata-row { grid-template-columns: 1fr; }
    .sd-family-widget { height: 280px; }
}

/* ---- Collaborator-management modal ---- */
/* Defensive overrides: massets/css/main.css has site-wide
   `select { width: 100%; height: 3em; padding: 0 1em; padding-right: 3em;
            background-image: <arrow> }` and `input/textarea { display: block;
   width: 100%; padding: 0 1em; height: 3em }`. Without these resets the
   inline cm-row-level select would expand to fill the row and the inputs
   would all be ~3em tall full-width form fields. The .cm-modal scope
   keeps the override contained. */
.cm-modal input[type="text"],
.cm-modal input[type="number"],
.cm-modal input[type="email"],
.cm-modal select,
.cm-modal textarea {
    height: auto;
    line-height: 1.4;
    background-image: none;
}

.cm-modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.6);
    display: flex;
    align-items: flex-start;
    justify-content: center;
    z-index: 9999;
    padding: 4em 1em 2em 1em;
    overflow-y: auto;
}
/* Same trap as ms-modal-overlay: class display:flex defeats the UA
   stylesheet's [hidden] rule, so we re-assert it explicitly. */
.cm-modal-overlay[hidden] { display: none; }
.cm-modal {
    background: #1f1f2e;
    border: 1px solid rgba(255, 255, 255, 0.2);
    border-radius: 8px;
    width: 100%;
    max-width: 640px;
    color: #fff;
    box-shadow: 0 10px 40px rgba(0, 0, 0, 0.6);
}
.cm-modal-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 1em 1.25em;
    border-bottom: 1px solid rgba(255, 255, 255, 0.12);
}
.cm-modal-header h3 { margin: 0; color: #fff; font-size: 1.15em; }
.cm-modal-close {
    background: none; border: none; color: rgba(255, 255, 255, 0.7);
    font-size: 1.6em; line-height: 1; cursor: pointer;
    padding: 0 0.3em;
}
.cm-modal-close:hover { color: #fff; }
.cm-modal-body { padding: 1em 1.25em 1.25em 1.25em; }
.cm-section { margin-bottom: 1.5em; }
.cm-section:last-child { margin-bottom: 0; }
.cm-section h4 {
    margin: 0 0 0.6em 0;
    color: rgba(255, 255, 255, 0.85);
    font-size: 1em;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    padding-bottom: 0.4em;
}
.cm-row {
    display: flex;
    align-items: center;
    gap: 0.6em;
    padding: 0.55em 0;
    border-bottom: 1px solid rgba(255, 255, 255, 0.06);
}
.cm-row:last-child { border-bottom: none; }
.cm-avatar {
    width: 32px; height: 32px; flex: 0 0 32px;
    background: rgba(228, 76, 101, 0.6);
    color: #fff;
    border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    font-size: 0.82em; font-weight: 700;
}
.cm-row-meta { flex: 1; min-width: 0; }
.cm-row-name {
    color: #fff;
    font-weight: 600;
    font-size: 0.95em;
}
.cm-row-email {
    color: rgba(255, 255, 255, 0.6);
    font-size: 0.85em;
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.cm-status-badge {
    display: inline-block;
    font-size: 0.7em;
    font-weight: 700;
    padding: 2px 8px;
    border-radius: 999px;
    margin-left: 0.4em;
    vertical-align: middle;
    text-transform: uppercase;
    letter-spacing: 0.04em;
}
.cm-status-badge.accepted { background: rgba(76, 200, 110, 0.25); color: #cfe9d4; }
.cm-status-badge.pending  { background: rgba(255, 200, 80, 0.20); color: #f5dc99; }
.cm-row-level {
    /* The site-wide select rule sets width:100% which would expand this
       inline control to fill the entire row — explicit override required. */
    width: auto;
    background: rgba(255, 255, 255, 0.08);
    border: 1px solid rgba(255, 255, 255, 0.2);
    color: #fff;
    border-radius: 3px;
    padding: 4px 22px 4px 8px;
    font-size: 0.85em;
    flex: 0 0 auto;
    /* Small custom arrow since appearance:none hides the native one. */
    background-image: url("data:image/svg+xml;charset=utf8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='40' height='40' viewBox='0 0 40 40'%3E%3Cpath d='M9.4,12.3l10.4,10.4l10.4-10.4c0.2-0.2,0.5-0.4,0.9-0.4c0.3,0,0.6,0.1,0.9,0.4l3.3,3.3c0.2,0.2,0.4,0.5,0.4,0.9 c0,0.4-0.1,0.6-0.4,0.9L20.7,31.9c-0.2,0.2-0.5,0.4-0.9,0.4c-0.3,0-0.6-0.1-0.9-0.4L4.3,17.3c-0.2-0.2-0.4-0.5-0.4-0.9 c0-0.4,0.1-0.6,0.4-0.9l3.3-3.3c0.2-0.2,0.5-0.4,0.9-0.4S9.1,12.1,9.4,12.3z' fill='rgba(255,255,255,0.55)' /%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: calc(100% - 5px) center;
    background-size: 0.7rem;
}
.cm-row-level option { background: #2a2a3a; }
.cm-row-remove {
    background: none; border: none; color: rgba(255, 255, 255, 0.5);
    font-size: 1.3em; line-height: 1; cursor: pointer;
    padding: 0 0.3em;
}
.cm-row-remove:hover { color: #e44c65; }
.cm-empty,
.cm-loading {
    color: rgba(255, 255, 255, 0.55);
    font-size: 0.9em;
    padding: 0.6em 0;
    font-style: italic;
}
.cm-invite-form label {
    display: block;
    color: rgba(255, 255, 255, 0.85);
    font-size: 0.9em;
    margin: 0.5em 0 0.3em 0;
}
.cm-invite-form textarea,
.cm-invite-form select {
    width: 100%;
    box-sizing: border-box;
    background: rgba(255, 255, 255, 0.08);
    border: 1px solid rgba(255, 255, 255, 0.2);
    color: #fff;
    border-radius: 4px;
    padding: 0.55em 0.7em;
    font-size: 0.95em;
    font-family: inherit;
}
.cm-invite-form textarea { resize: vertical; min-height: 4em; }
.cm-invite-form select option { background: #2a2a3a; }
.cm-btn-submit {
    margin-top: 0.7em;
    background: #e44c65;
    color: #fff;
    border: none;
    border-radius: 4px;
    padding: 0.55em 1em;
    font-size: 0.95em;
    cursor: pointer;
}
.cm-btn-submit:hover:not(:disabled) { background: #f06880; }
.cm-btn-submit:disabled { opacity: 0.6; cursor: not-allowed; }
.cm-invite-results {
    margin-top: 0.8em;
    border-radius: 4px;
    overflow: hidden;
}
.cm-invite-result {
    padding: 0.4em 0.7em;
    font-size: 0.9em;
    border-left: 3px solid transparent;
    margin-bottom: 1px;
}
.cm-invite-result.invited        { background: rgba(76, 200, 110, 0.15); border-color: #4cc86e; }
.cm-invite-result.re_enabled     { background: rgba(76, 200, 110, 0.15); border-color: #4cc86e; }
.cm-invite-result.already_active { background: rgba(180, 180, 180, 0.10); border-color: #888; }
.cm-invite-result.unknown        { background: rgba(228, 76, 101, 0.18); border-color: #e44c65; }
.cm-invite-result.is_owner       { background: rgba(228, 76, 101, 0.18); border-color: #e44c65; }
.cm-modal-error {
    background: rgba(228, 76, 101, 0.18);
    border-left: 3px solid #e44c65;
    padding: 0.55em 0.8em;
    border-radius: 3px;
    color: #fff;
    font-size: 0.92em;
    margin-top: 0.6em;
}

/* ===== Changelog viewer modal ===== */
.cl-modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.6);
    display: flex;
    align-items: flex-start;
    justify-content: center;
    z-index: 9999;
    padding: 4em 1em 2em 1em;
    overflow-y: auto;
}
.cl-modal-overlay[hidden] { display: none; }
.cl-modal {
    background: #1f1f2e;
    border: 1px solid rgba(255, 255, 255, 0.2);
    border-radius: 8px;
    width: 100%;
    max-width: 760px;
    color: #fff;
    box-shadow: 0 10px 40px rgba(0, 0, 0, 0.6);
}
.cl-modal-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 1em 1.25em;
    border-bottom: 1px solid rgba(255, 255, 255, 0.12);
}
.cl-modal-header h3 { margin: 0; color: #fff; font-size: 1.15em; }
.cl-modal-close {
    background: none; border: none; color: rgba(255, 255, 255, 0.7);
    font-size: 1.6em; line-height: 1; cursor: pointer;
    padding: 0 0.3em;
}
.cl-modal-close:hover { color: #fff; }
.cl-modal-body { padding: 0.5em 1.25em 1.25em 1.25em; }
.cl-list { padding: 0.4em 0; }
.cl-row {
    display: flex;
    gap: 0.75em;
    padding: 0.85em 0;
    border-bottom: 1px solid rgba(255, 255, 255, 0.06);
}
.cl-row:last-child { border-bottom: none; }
.cl-avatar {
    width: 32px; height: 32px; flex: 0 0 32px;
    background: rgba(120, 140, 200, 0.45);
    color: #fff;
    border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    font-size: 0.78em; font-weight: 700;
}
.cl-row-meta { flex: 1; min-width: 0; }
.cl-row-head {
    display: flex; flex-wrap: wrap; align-items: center; gap: 0.5em;
    margin-bottom: 0.35em;
}
.cl-actor {
    color: #fff;
    font-weight: 600;
    font-size: 0.95em;
}
.cl-time {
    color: rgba(255, 255, 255, 0.55);
    font-size: 0.78em;
    margin-left: auto;
    white-space: nowrap;
}
.cl-source {
    display: inline-block;
    font-size: 0.75em;
    font-weight: 600;
    padding: 1px 7px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.08);
    color: rgba(255, 255, 255, 0.75);
}
.cl-type {
    display: inline-block;
    font-size: 0.7em;
    font-weight: 700;
    padding: 1px 7px;
    border-radius: 999px;
    text-transform: uppercase;
    letter-spacing: 0.04em;
}
.cl-type-create               { background: rgba(76, 200, 110, 0.25); color: #cfe9d4; }
.cl-type-update               { background: rgba(80, 150, 230, 0.25); color: #c9def0; }
.cl-type-parent_set,
.cl-type-parent_clear         { background: rgba(180, 130, 220, 0.25); color: #ddc9f0; }
.cl-type-composition_change,
.cl-type-parameters_change,
.cl-type-documents_change     { background: rgba(255, 170, 70, 0.22); color: #f6dcb0; }
.cl-type-writeback_translation{ background: rgba(228, 100, 170, 0.28); color: #f3c9e0; }
.cl-row-body {
    color: rgba(255, 255, 255, 0.85);
    font-size: 0.9em;
    line-height: 1.45;
}
.cl-summary {
    margin-bottom: 0.25em;
}
.cl-diff-list {
    margin: 0.25em 0 0 0;
    padding: 0;
    list-style: none;
}
.cl-diff-row {
    display: flex; flex-wrap: wrap; gap: 0.35em;
    padding: 0.2em 0;
    font-size: 0.88em;
    line-height: 1.4;
}
.cl-diff-field {
    color: rgba(255, 255, 255, 0.65);
    font-weight: 600;
    min-width: 7em;
}
.cl-diff-old {
    color: #f0a5a5;
    text-decoration: line-through;
    text-decoration-color: rgba(240, 165, 165, 0.5);
    word-break: break-word;
}
.cl-diff-new {
    color: #b8e0c0;
    word-break: break-word;
}
.cl-diff-arrow {
    color: rgba(255, 255, 255, 0.4);
    flex: 0 0 auto;
}
.cl-diff-noop {
    color: rgba(255, 255, 255, 0.55);
    font-style: italic;
}
.cl-wbnote {
    padding: 0.3em 0;
    font-size: 0.88em;
}
.cl-wbnote-translated {
    color: rgba(200, 230, 210, 0.95);
}
.cl-wbnote-skipped {
    color: rgba(240, 200, 130, 0.95);
}
.cl-wbnote-reason {
    color: rgba(255, 255, 255, 0.5);
    font-style: italic;
    margin-left: 0.4em;
}
.cl-empty,
.cl-loading {
    color: rgba(255, 255, 255, 0.55);
    font-size: 0.9em;
    padding: 1.2em 0.6em;
    font-style: italic;
    text-align: center;
}
.cl-pagination {
    display: flex; align-items: center; justify-content: space-between;
    margin-top: 1em;
    padding-top: 0.8em;
    border-top: 1px solid rgba(255, 255, 255, 0.08);
}
.cl-counter {
    color: rgba(255, 255, 255, 0.6);
    font-size: 0.85em;
}
.cl-btn-more {
    background: rgba(255, 255, 255, 0.10);
    color: #fff;
    border: 1px solid rgba(255, 255, 255, 0.2);
    border-radius: 4px;
    padding: 0.45em 1em;
    font-size: 0.9em;
    cursor: pointer;
}
.cl-btn-more:hover:not(:disabled) { background: rgba(255, 255, 255, 0.16); }
.cl-btn-more:disabled { opacity: 0.6; cursor: not-allowed; }
.cl-modal-error {
    background: rgba(228, 76, 101, 0.18);
    border-left: 3px solid #e44c65;
    padding: 0.55em 0.8em;
    border-radius: 3px;
    color: #fff;
    font-size: 0.92em;
    margin-top: 0.6em;
}

/* ===== Edit Metadata modal ===== */
.em-modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.6);
    display: flex;
    align-items: flex-start;
    justify-content: center;
    z-index: 9999;
    padding: 4em 1em 2em 1em;
    overflow-y: auto;
}
.em-modal-overlay[hidden] { display: none; }
.em-modal {
    background: #1f1f2e;
    border: 1px solid rgba(255, 255, 255, 0.2);
    border-radius: 8px;
    width: 100%;
    max-width: 640px;
    color: #fff;
    box-shadow: 0 10px 40px rgba(0, 0, 0, 0.6);
}
.em-modal-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 1em 1.25em;
    border-bottom: 1px solid rgba(255, 255, 255, 0.12);
}
.em-modal-header h3 { margin: 0; color: #fff; font-size: 1.15em; }
.em-modal-close {
    background: none; border: none; color: rgba(255, 255, 255, 0.7);
    font-size: 1.6em; line-height: 1; cursor: pointer;
    padding: 0 0.3em;
}
.em-modal-close:hover { color: #fff; }
.em-modal-form { padding: 1em 1.25em 1.25em 1.25em; }
.em-form-row { margin-bottom: 0.9em; }
.em-form-row label {
    display: block;
    color: rgba(255, 255, 255, 0.85);
    font-size: 0.9em;
    margin-bottom: 0.3em;
}
.em-required { color: #e44c65; }
/* Override site-wide form rules (select height:3em, input width:100% etc.)
   inside the modal scope only. Same recipe as ms-modal-form / cm-modal. */
.em-modal-form input[type="text"],
.em-modal-form input[type="number"],
.em-modal-form textarea,
.em-modal-form select {
    width: 100%;
    box-sizing: border-box;
    background: rgba(255, 255, 255, 0.08);
    border: 1px solid rgba(255, 255, 255, 0.2);
    border-radius: 4px;
    color: #fff;
    padding: 0.55em 0.7em;
    font-size: 0.95em;
    font-family: inherit;
    height: auto;
    line-height: 1.4;
    background-image: none;
}
.em-modal-form select {
    padding-right: 2.2em;
    background-image: url("data:image/svg+xml;charset=utf8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='40' height='40' viewBox='0 0 40 40'%3E%3Cpath d='M9.4,12.3l10.4,10.4l10.4-10.4c0.2-0.2,0.5-0.4,0.9-0.4c0.3,0,0.6,0.1,0.9,0.4l3.3,3.3c0.2,0.2,0.4,0.5,0.4,0.9 c0,0.4-0.1,0.6-0.4,0.9L20.7,31.9c-0.2,0.2-0.5,0.4-0.9,0.4c-0.3,0-0.6-0.1-0.9-0.4L4.3,17.3c-0.2-0.2-0.4-0.5-0.4-0.9 c0-0.4,0.1-0.6,0.4-0.9l3.3-3.3c0.2-0.2,0.5-0.4,0.9-0.4S9.1,12.1,9.4,12.3z' fill='rgba(255,255,255,0.55)' /%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 0.55em center;
    background-size: 0.9em;
    appearance: auto;
}
.em-modal-form select option,
.em-modal-form select optgroup {
    background: #2a2a3a;
    color: #fff;
}
.em-modal-form input:focus,
.em-modal-form textarea:focus,
.em-modal-form select:focus {
    border-color: #e44c65;
    outline: none;
}
.em-modal-form textarea { resize: vertical; min-height: 4em; }
.em-modal-form input:disabled {
    background: rgba(255, 255, 255, 0.03);
    color: rgba(255, 255, 255, 0.5);
    cursor: not-allowed;
}
.em-vocab-other { margin-top: 0.4em; }
/* External links: one row per link (database name, web address, remove). */
.em-links-hint { opacity: 0.65; font-size: 0.9em; margin-left: 0.4em; }
.em-links-row { display: flex; gap: 0.5em; align-items: center; margin-bottom: 0.4em; }
.em-modal-form .em-links-row input.em-links-name { flex: 0 0 32%; width: auto; min-width: 0; }
.em-modal-form .em-links-row input.em-links-url { flex: 1 1 auto; width: auto; min-width: 0; }
.em-links-remove {
    flex: 0 0 auto;
    background: transparent;
    border: 0;
    color: rgba(255, 255, 255, 0.7);
    font-size: 1.3em;
    line-height: 1;
    padding: 0 0.3em;
    cursor: pointer;
}
.em-links-remove:hover { color: #fff; }
.em-links-add {
    background: transparent;
    border: 1px dashed rgba(255, 255, 255, 0.35);
    border-radius: 4px;
    color: rgba(255, 255, 255, 0.85);
    font-size: 0.9em;
    padding: 0.3em 0.8em;
    cursor: pointer;
}
.em-links-add:hover { background: rgba(255, 255, 255, 0.08); color: #fff; }
@media (max-width: 600px) {
    .em-links-row { flex-wrap: wrap; }
    .em-modal-form .em-links-row input.em-links-name { flex: 1 1 100%; }
}
.em-vocab-other[hidden] { display: none; }
.em-form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0 1em;
}
.em-readonly-note {
    margin-top: 0.35em;
    color: rgba(255, 200, 100, 0.85);
    font-size: 0.82em;
    font-style: italic;
    line-height: 1.35;
}
.em-readonly-note[hidden] { display: none; }
/* Parent picker — same recipe as the create modal's ms-parent-* set. */
.em-parent-picker { position: relative; }
.em-parent-clear {
    position: absolute;
    right: 0.4em;
    top: 50%;
    transform: translateY(-50%);
    background: none;
    border: none;
    color: rgba(255, 255, 255, 0.7);
    font-size: 1.3em;
    line-height: 1;
    cursor: pointer;
    padding: 0 0.3em;
}
.em-parent-clear:hover { color: #ffffff; }
.em-parent-results {
    position: absolute;
    top: 100%;
    left: 0;
    right: 0;
    background: #2a2a3a;
    border: 1px solid rgba(255, 255, 255, 0.2);
    border-top: none;
    border-radius: 0 0 4px 4px;
    max-height: 220px;
    overflow-y: auto;
    z-index: 1;
}
.em-parent-results[hidden] { display: none; }
.em-parent-hit {
    padding: 0.45em 0.7em;
    cursor: pointer;
    color: rgba(255, 255, 255, 0.9);
    font-size: 0.92em;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}
.em-parent-hit:last-child { border-bottom: none; }
.em-parent-hit:hover { background: rgba(228, 76, 101, 0.2); }
.em-parent-noresults {
    padding: 0.5em 0.7em;
    color: rgba(255, 255, 255, 0.5);
    font-size: 0.9em;
    font-style: italic;
}
.em-parent-current {
    margin-top: 0.4em;
    padding: 0.4em 0.7em;
    background: rgba(228, 76, 101, 0.15);
    border-left: 3px solid #e44c65;
    border-radius: 3px;
    font-size: 0.9em;
    color: rgba(255, 255, 255, 0.9);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.6em;
}
.em-parent-current[hidden] { display: none; }
.em-parent-current.pending { border-left-color: rgba(255, 200, 110, 0.95); background: rgba(255, 200, 110, 0.12); }
.em-parent-current.orphan  { font-style: italic; color: rgba(255, 255, 255, 0.65); }
.em-parent-remove {
    background: none;
    border: none;
    color: rgba(255, 255, 255, 0.7);
    font-size: 1.15em;
    line-height: 1;
    cursor: pointer;
    padding: 0 0.2em;
    flex: 0 0 auto;
}
.em-parent-remove:hover { color: #fff; }
.em-modal-error {
    background: rgba(228, 76, 101, 0.18);
    border-left: 3px solid #e44c65;
    padding: 0.55em 0.8em;
    border-radius: 3px;
    margin: 0.4em 0 0.8em 0;
    color: #fff;
    font-size: 0.92em;
}
.em-modal-footer {
    display: flex;
    justify-content: flex-end;
    gap: 0.6em;
    margin-top: 1em;
}
.em-btn-cancel,
.em-btn-submit {
    border: none;
    border-radius: 4px;
    padding: 0.55em 1.2em;
    font-size: 0.95em;
    cursor: pointer;
}
.em-btn-cancel {
    background: rgba(255, 255, 255, 0.10);
    color: #fff;
}
.em-btn-cancel:hover { background: rgba(255, 255, 255, 0.16); }
.em-btn-submit {
    background: #e44c65;
    color: #fff;
}
.em-btn-submit:hover:not(:disabled) { background: #f06880; }
.em-btn-submit:disabled { opacity: 0.6; cursor: not-allowed; }
</style>

<div id="main" class="wrapper style1">
    <div class="container">

<?php if ($notFound && $anonymous): ?>
        <div class="sd-notfound">
            <h2>Sample not found or not public.</h2>
            <p>This sample does not exist, or its owner has not made it public. If it is yours or shared with you, log in to see it.</p>
            <p><a class="sd-action-btn" href="/login.php">Log in</a></p>
        </div>
<?php elseif ($isPrivate): ?>
        <div class="sd-notfound">
            <h2>This sample is private.</h2>
<?php if ($access === 'invited'): ?>
            <p>You are invited to it. Accept the invitation in My Samples, and the sample opens here.</p>
<?php else: ?>
            <p>Only its owner and the people it is shared with can see it. To see it, ask the owner to share it with you.</p>
<?php endif; ?>
            <p><a class="sd-action-btn" href="/my_samples.php">Go to My Samples</a></p>
        </div>
<?php elseif ($notFound): ?>
        <div class="sd-notfound">
            <h2>Sample not found.</h2>
            <p>The sample may have been removed, or you may have followed a broken link.</p>
            <p><a class="sd-action-btn" href="/my_samples.php">Back to My Samples</a></p>
        </div>
<?php else: ?>
        <div class="sd-wrap<?php echo $anonymous ? ' sd-anon' : ($publicOnly ? ' sd-public-only' : ''); ?>">
            <a class="sd-back-link" id="sd-back-link" href="/my_samples.php">← Back to My Samples</a>
            <div class="sd-header">
                <h1 id="sd-title"></h1>
            </div>

            <div class="sd-actions">
                <div class="sd-actions-share">
                    <a class="sd-action-btn outline" href="#" id="sd-share-btn">Share</a>
                    <div class="sd-share-line"><strong>SAMPLE URL:</strong><span id="sd-share-url"></span></div>
                </div>
                <div class="sd-actions-row" id="sd-actions-row">
                <a class="sd-action-btn" href="#" id="sd-collab-btn" style="display:none">Collaborate</a>
                <a class="sd-action-btn" href="#" id="sd-igsn-btn" style="display:none" title="Register an IGSN for this sample at SESAR">Register IGSN</a>
                <a class="sd-action-btn outline" href="#" id="sd-pull-btn" style="display:none" title="Copy values from this sample's SESAR record">Pull from SESAR</a>
                <a class="sd-action-btn" href="#" id="sd-push-btn" style="display:none" title="Send this sample's changes to its SESAR record">Send to SESAR</a>
                <div class="sd-avatars" id="sd-avatars"></div>
                </div>
            </div>

            <div class="sd-section">
                <h3>Sample Metadata</h3>
                <div class="sd-metadata-row">
                    <div>
                        <div class="sd-metadata-fields" id="sd-metadata-fields"></div>
                        <div class="sd-metadata-actions">
                            <a class="sd-action-btn" href="#" id="sd-edit-btn" style="display:none">Edit Metadata</a>
                            <a class="sd-action-btn" href="#" id="sd-newchild-btn" style="display:none" title="Make a new sample with this sample as its parent">+ New Child Sample</a>
                            <a class="sd-action-btn outline" href="#" id="sd-changelog-btn">View Changelog</a>
                        </div>
                    </div>
                    <div class="sd-family-widget" id="sd-family-widget">
                        <div class="sd-family-breadcrumb" id="sd-family-breadcrumb" hidden>
                            <button type="button" class="sd-family-back" id="sd-family-back" aria-label="Return to original sample">&larr; Return to <span id="sd-family-back-label"></span></button>
                            <a class="sd-family-open" id="sd-family-open" href="#">Open</a>
                        </div>
                        <svg viewBox="0 0 280 220" id="sd-family-svg"></svg>
                        <div class="sd-family-tooltip" id="sd-family-tooltip" aria-hidden="true"></div>
                    </div>
                </div>
            </div>

            <div class="sd-section" id="sd-sesar-card" style="display:none">
                <h3>SESAR record</h3>
                <p class="sd-sesar-meta" id="sd-sesar-meta"></p>
                <div class="sd-sesar-push" id="sd-sesar-push" style="display:none"></div>
                <dl class="sd-sesar-dl" id="sd-sesar-dl"></dl>
            </div>

            <div class="sd-type-tabs">
                <span>Type:</span>
                <button type="button" class="sd-tab active" data-type="all">All</button>
                <button type="button" class="sd-tab" data-type="field">StraboField</button>
                <button type="button" class="sd-tab" data-type="micro">StraboMicro</button>
                <button type="button" class="sd-tab" data-type="experimental">StraboExperimental</button>
            </div>

            <div id="sd-cards"></div>

            <div class="bottomSpacer"></div>
        </div>
<?php endif; ?>

    </div>
</div>

<?php if (!$notFound): ?>
<!-- Collaborator-management modal. Owner-only — opened from the Collaborate
     button. Hidden by default; the JS below toggles visibility and drives
     the API via /samples_collab.php. -->
<div id="cm-modal-overlay" class="cm-modal-overlay" hidden>
    <div class="cm-modal" role="dialog" aria-modal="true" aria-labelledby="cm-modal-title">
        <div class="cm-modal-header">
            <h3 id="cm-modal-title">Manage Collaborators</h3>
            <button type="button" class="cm-modal-close" id="cm-modal-close" aria-label="Close">&times;</button>
        </div>
        <div class="cm-modal-body">
            <div class="cm-section">
                <h4>Current Collaborators</h4>
                <div id="cm-list"><div class="cm-loading">Loading&hellip;</div></div>
            </div>
            <div class="cm-section">
                <h4>Invite New Collaborators</h4>
                <div class="cm-invite-form">
                    <label for="cm-invite-emails">Email addresses</label>
                    <textarea id="cm-invite-emails" rows="2" placeholder="One per line, or comma-separated"></textarea>
                    <label for="cm-invite-level">Permission level</label>
                    <select id="cm-invite-level">
                        <option value="edit">Can edit</option>
                        <option value="readonly">Read-only</option>
                    </select>
                    <button type="button" class="cm-btn-submit" id="cm-invite-btn">Send Invites</button>
                </div>
                <div id="cm-invite-results" class="cm-invite-results" hidden></div>
            </div>
            <div class="cm-modal-error" id="cm-modal-error" hidden></div>
        </div>
    </div>
</div>

<!-- Changelog viewer modal. Visible to anyone who can read the sample
     (owner + accepted collaborators incl. readonly). Opened from the
     View Changelog button under Sample Metadata. Drives /samples_changelog.php
     with a single 'list' action; renders distinct shapes per change_type
     (incl. the spine_diff payload from upload updates and the
     writeback_translation note shape from cross-vocab pushes). -->
<div id="cl-modal-overlay" class="cl-modal-overlay" hidden>
    <div class="cl-modal" role="dialog" aria-modal="true" aria-labelledby="cl-modal-title">
        <div class="cl-modal-header">
            <h3 id="cl-modal-title">Changelog</h3>
            <button type="button" class="cl-modal-close" id="cl-modal-close" aria-label="Close">&times;</button>
        </div>
        <div class="cl-modal-body">
            <div id="cl-list" class="cl-list"><div class="cl-loading">Loading&hellip;</div></div>
            <div class="cl-pagination" id="cl-pagination" hidden>
                <span class="cl-counter" id="cl-counter"></span>
                <button type="button" class="cl-btn-more" id="cl-load-more">Load more</button>
            </div>
            <div class="cl-modal-error" id="cl-modal-error" hidden></div>
        </div>
    </div>
</div>

<!-- Edit Metadata modal. Visible to owner + accepted-edit collaborators
     (gated by perms.canEdit). Opened from the Edit Metadata button under
     Sample Metadata. Edits writable spine fields plus the parent link —
     spine goes through samples_edit.php, parent through the separate
     samples_parent.php proxy (§8.3 keeps them distinct sub-resources).
     Lat/lng inputs are disabled when the sample has a Field link (the
     Spot's geometry is authoritative per §6.1; the API would 409 the
     request anyway). -->
<div id="em-modal-overlay" class="em-modal-overlay" hidden>
    <div class="em-modal" role="dialog" aria-modal="true" aria-labelledby="em-modal-title">
        <div class="em-modal-header">
            <h3 id="em-modal-title">Edit Sample Metadata</h3>
            <button type="button" class="em-modal-close" id="em-modal-close" aria-label="Close">&times;</button>
        </div>
        <form id="em-modal-form" class="em-modal-form" novalidate>
            <div class="em-form-row">
                <label for="em-f-name">Sample ID <span class="em-required">*</span></label>
                <input type="text" id="em-f-name" maxlength="500" autocomplete="off">
            </div>
            <div class="em-form-row">
                <label for="em-f-igsn">IGSN</label>
                <input type="text" id="em-f-igsn" maxlength="500" autocomplete="off">
            </div>
            <div class="em-form-grid">
                <div class="em-form-row">
                    <label for="em-f-type">Material Type</label>
                    <?php echo samples_vocab_render_material_select('em-f-type'); ?>
                    <input type="text" id="em-f-type-other" class="em-vocab-other" maxlength="500" autocomplete="off" placeholder="Enter material type" hidden>
                </div>
                <div class="em-form-row">
                    <label for="em-f-purpose">Sampling Purpose</label>
                    <?php echo samples_vocab_render_purpose_select('em-f-purpose'); ?>
                    <input type="text" id="em-f-purpose-other" class="em-vocab-other" maxlength="500" autocomplete="off" placeholder="Enter sampling purpose" hidden>
                </div>
                <div class="em-form-row">
                    <label for="em-f-lat">Latitude</label>
                    <input type="text" id="em-f-lat" inputmode="decimal" autocomplete="off" placeholder="-90 to 90">
                    <div class="em-readonly-note" id="em-readonly-note" hidden>
                        Location is managed by StraboField &mdash; edit the Spot's geometry in the StraboField project.
                    </div>
                </div>
                <div class="em-form-row">
                    <label for="em-f-lng">Longitude</label>
                    <input type="text" id="em-f-lng" inputmode="decimal" autocomplete="off" placeholder="-180 to 180">
                </div>
            </div>
            <div class="em-form-row">
                <label for="em-f-desc">Description</label>
                <textarea id="em-f-desc" rows="2" maxlength="4000"></textarea>
            </div>
            <div class="em-form-row">
                <label for="em-f-notes">Notes</label>
                <textarea id="em-f-notes" rows="2" maxlength="4000"></textarea>
            </div>
            <div class="em-form-row">
                <label id="em-links-label">External Links <span class="em-links-hint">this sample's record in another database, such as MagIC or EarthChem</span></label>
                <div class="em-links" id="em-links" role="group" aria-labelledby="em-links-label"></div>
                <button type="button" class="em-links-add" id="em-links-add">+ Add link</button>
                <datalist id="em-links-names">
                    <option value="MagIC"></option>
                    <option value="EarthChem"></option>
                    <option value="PetDB"></option>
                    <option value="GEOROC"></option>
                    <option value="Geochron"></option>
                    <option value="Macrostrat"></option>
                    <option value="Neotoma"></option>
                    <option value="Paleobiology Database"></option>
                    <option value="PANGAEA"></option>
                    <option value="Zenodo"></option>
                </datalist>
            </div>
            <div class="em-form-row">
                <label for="em-f-parent">Parent Sample</label>
                <div class="em-parent-picker">
                    <input type="text" id="em-f-parent" autocomplete="off" placeholder="Type to search your samples&hellip;">
                    <button type="button" class="em-parent-clear" id="em-parent-input-clear" aria-label="Clear search" hidden>&times;</button>
                    <div class="em-parent-results" id="em-parent-results" hidden></div>
                </div>
                <div class="em-parent-current" id="em-parent-current" hidden>
                    <span id="em-parent-current-label"></span>
                    <button type="button" class="em-parent-remove" id="em-parent-remove" aria-label="Remove parent" title="Remove parent">&times;</button>
                </div>
            </div>
            <div class="em-modal-error" id="em-modal-error" hidden></div>
            <div class="em-modal-footer">
                <button type="button" class="em-btn-cancel" id="em-modal-cancel">Cancel</button>
                <button type="submit" class="em-btn-submit" id="em-modal-submit">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- New Child Sample modal: the Create Sample popup of My Samples, with this sample as the
     parent (fixed). Opened from "+ New Child Sample" under Sample Metadata, shown to anyone
     signed in who may read this sample (perms.canAddChild). Posts to samples_create.php. -->
<div id="nc-modal-overlay" class="em-modal-overlay" hidden>
    <div class="em-modal" role="dialog" aria-modal="true" aria-labelledby="nc-modal-title">
        <div class="em-modal-header">
            <h3 id="nc-modal-title">Create Child Sample</h3>
            <button type="button" class="em-modal-close" id="nc-modal-close" aria-label="Close">&times;</button>
        </div>
        <form id="nc-modal-form" class="em-modal-form" novalidate>
            <div class="em-form-row">
                <label for="nc-f-name">Sample ID <span class="em-required">*</span></label>
                <input type="text" id="nc-f-name" maxlength="500" autocomplete="off" placeholder="e.g. PF-5">
            </div>
            <div class="em-form-row">
                <label for="nc-f-igsn">IGSN</label>
                <input type="text" id="nc-f-igsn" maxlength="500" autocomplete="off">
            </div>
            <div class="em-form-grid">
                <div class="em-form-row">
                    <label for="nc-f-type">Material Type</label>
                    <?php echo samples_vocab_render_material_select('nc-f-type'); ?>
                    <input type="text" id="nc-f-type-other" class="em-vocab-other" maxlength="500" autocomplete="off" placeholder="Enter material type" hidden>
                </div>
                <div class="em-form-row">
                    <label for="nc-f-purpose">Sample Purpose</label>
                    <?php echo samples_vocab_render_purpose_select('nc-f-purpose'); ?>
                    <input type="text" id="nc-f-purpose-other" class="em-vocab-other" maxlength="500" autocomplete="off" placeholder="Enter sample purpose" hidden>
                </div>
                <div class="em-form-row">
                    <label for="nc-f-lat">Latitude</label>
                    <input type="text" id="nc-f-lat" inputmode="decimal" autocomplete="off" placeholder="-90 to 90">
                </div>
                <div class="em-form-row">
                    <label for="nc-f-lng">Longitude</label>
                    <input type="text" id="nc-f-lng" inputmode="decimal" autocomplete="off" placeholder="-180 to 180">
                </div>
            </div>
            <div class="em-form-row">
                <label for="nc-f-desc">Description</label>
                <textarea id="nc-f-desc" rows="2" maxlength="4000"></textarea>
            </div>
            <div class="em-form-row">
                <label for="nc-f-notes">Notes</label>
                <textarea id="nc-f-notes" rows="2" maxlength="4000"></textarea>
            </div>
            <div class="em-form-row">
                <label>Parent Sample</label>
                <div class="em-parent-current" id="nc-parent"><span id="nc-parent-label"></span></div>
            </div>
            <div class="em-modal-error" id="nc-modal-error" hidden></div>
            <div class="em-modal-footer">
                <button type="button" class="em-btn-cancel" id="nc-modal-cancel">Cancel</button>
                <button type="submit" class="em-btn-submit" id="nc-modal-submit">Create Sample</button>
            </div>
        </form>
    </div>
</div>

<?php if (!empty($payload['sesar']['can_mint']) || !empty($payload['sesar']['can_pull'])): ?>
<script src="/assets/js/sesar_ui.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_ui.js'); ?>"></script>
<script src="/assets/js/sesar_mint.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_mint.js'); ?>"></script>
<script src="/assets/js/sesar_pull.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_pull.js'); ?>"></script>
<script src="/assets/js/sesar_push.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_push.js'); ?>"></script>
<script src="/assets/js/sesar_deactivate.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_deactivate.js'); ?>"></script>
<?php endif; ?>
<script type="application/json" id="sd-data"><?php echo json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
<?php
// Display labels (Field choice translation Phase 7): material / purpose from
// the curated samples list (D8), the Field link card's in-place-ness from the
// synced StraboField form. Stored values stay raw everywhere else.
require_once __DIR__ . '/includes/fieldvocab/FieldVocab.php';
$sdVocab = samples_vocab_display_maps();
$sdInplace = array();
$sdFvMap = FieldVocab::map();
if (isset($sdFvMap['forms']['general.samples']['fields']['inplaceness_of_sample'])) {
    $sdInpField = $sdFvMap['forms']['general.samples']['fields']['inplaceness_of_sample'];
    foreach (isset($sdInpField['retired_choices']) ? $sdInpField['retired_choices'] : array() as $n => $r) { $sdInplace[(string)$n] = $r['label']; }
    foreach ($sdInpField['choices'] as $n => $l) { $sdInplace[(string)$n] = $l; }
}
$sdVocab['inplaceness'] = (object)$sdInplace;
?>
<script type="application/json" id="sd-vocab-data"><?php echo json_encode($sdVocab, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
<script type="application/json" id="sd-share-url-data"><?php echo json_encode($shareUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
<script type="text/javascript">
(function() {
    'use strict';

    var payload  = JSON.parse(document.getElementById('sd-data').textContent || '{}');
    var shareUrl = JSON.parse(document.getElementById('sd-share-url-data').textContent || '""');
    var sample = payload.sample, owner = payload.owner, links = payload.links || [];
    var collabs = payload.collaborators || [], family = payload.family || {};
    // Set by the familyExplorer IIFE; the Edit Metadata modal calls it
    // after a successful parent set/clear so the widget re-snapshots.
    var refreshFamilyWidget = null;
    var perms = payload.permissions || {isOwner: false, canEdit: false};

    function escapeHtml(s) {
        if (s == null) return '';
        return String(s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }
    // Stored vocab value -> display label (material / purpose / inplaceness);
    // unknown values (free text, Experimental) print as stored.
    var vocabMaps = JSON.parse(document.getElementById('sd-vocab-data').textContent || '{}');
    function vocabLabel(kind, v) {
        if (v == null || v === '') return v;
        var m = vocabMaps[kind] || {};
        return Object.prototype.hasOwnProperty.call(m, String(v)) ? m[String(v)] : v;
    }
    function parsePgTimestamp(ts) {
        // Postgres timestamptz renders as "YYYY-MM-DD HH:MM:SS.ffffff-04"
        // (space separator, 6-digit fraction, 2-digit offset). Chrome and
        // Firefox parse that leniently; Safari/JavaScriptCore returns an
        // Invalid Date. Normalize to strict ISO 8601 before constructing.
        if (ts == null || ts === '') return null;
        if (typeof ts === 'number') return new Date(ts);
        var s = String(ts).trim();
        if (/^\d+$/.test(s)) return new Date(parseInt(s, 10));   // numeric epoch as string
        var iso = s.replace(' ', 'T')                 // space -> T separator
                   .replace(/(\.\d{3})\d+/, '$1')     // trim sub-millisecond digits
                   .replace(/([+-]\d{2})$/, '$1:00'); // -04 -> -04:00
        var d = new Date(iso);
        if (!isNaN(d.getTime())) return d;
        d = new Date(s);                              // last-ditch lenient parse
        return isNaN(d.getTime()) ? null : d;
    }
    function fmtDate(ts) {
        if (!ts) return '—';
        var d = parsePgTimestamp(ts);
        if (!d) return ts;
        return d.toLocaleDateString(undefined, {year: 'numeric', month: 'short', day: 'numeric'});
    }
    function field(label, value) {
        if (value === null || value === undefined || value === '') return '';
        return '<div><span class="sd-field-label">' + escapeHtml(label) + ':</span> ' + escapeHtml(value) + '</div>';
    }
    // The IGSN links to its SESAR page when StraboSpot manages it there.
    var loadedIgsn = payload.sample ? payload.sample.igsn : null;
    function igsnFieldHtml(sample) {
        var s = payload.sesar || {};
        // A pulled link keeps the user's spelling (bare IEABC0001, a doi.org URL...): match it normalized.
        var same = s.igsn && sample.igsn && (sample.igsn === s.igsn
            || (sample.igsn === loadedIgsn && s.field_igsn && s.field_igsn.toUpperCase() === s.igsn.toUpperCase()));
        if (!same) {
            if (s.gone && sample.igsn === loadedIgsn) {
                return '<div><span class="sd-field-label">IGSN:</span> ' + escapeHtml(sample.igsn)
                    + ' <span class="sd-sesar-gone" title="SESAR deactivated this IGSN' + (s.gone.at ? ' (noticed ' + escapeHtml(parsePgTimestamp(s.gone.at).toLocaleDateString()) + ')' : '')
                    + '. It stays here until you clear it or register a new IGSN.">Deactivated at SESAR</span></div>';
            }
            return field('IGSN', sample.igsn);
        }
        return '<div><span class="sd-field-label">IGSN:</span> <a href="' + escapeHtml(s.landing_url) + '" target="_blank" rel="noopener">'
            + escapeHtml(sample.igsn) + '</a>'
            + (s.sandbox ? ' <span class="sd-sesar-test" title="Registered on SESAR\'s test site; not a real IGSN">SESAR test</span>' : '')
            + '</div>';
    }
    // "Differs from the SESAR record" (Phase 6, P4): shown whenever a send
    // would change something (own edit, collaborator, Field upload, family),
    // re-checked right after an Edit Metadata save. Manual send only.
    // SESAR actions need the owner's SESAR connection: without one, say so and offer to connect.
    // The page's flag is from load time, so "not connected" is asked again (the user may have
    // connected in another tab since).
    function withSesarConnection(title, what, go) {
        var s = payload.sesar || {};
        if (!window.SesarUi) { go(); return; }
        SesarUi.ensureConnected({ connected: !!s.connected, reconnect: !!s.reconnect, title: title, what: what,
                                  onConnected: function() { s.connected = true; s.reconnect = false; } }, go);
    }
    function openSesarPush(e) {
        if (e) e.preventDefault();
        withSesarConnection('Send to SESAR', 'send changes to SESAR', function() {
            SesarPush.single({ sampleId: sample.id, onDone: function(changed) { if (changed) window.location.reload(); } });
        });
    }
    function renderSesarPush() {
        var s = payload.sesar || {}, p = s.push, box = document.getElementById('sd-sesar-push'), btn = document.getElementById('sd-push-btn');
        var due = !!(p && p.pushable && (p.changed || p.link_back) && window.SesarPush);
        btn.style.display = due ? 'inline-block' : 'none';
        syncActionRow();
        if (!due) { box.style.display = 'none'; return; }
        box.innerHTML = (p.changed
                ? '<strong>Differs from the SESAR record:</strong> ' + escapeHtml(p.fields.join(', ')) + '. Sending changes the SESAR record to match this sample.'
                : '<strong>The SESAR record does not link to this page yet.</strong> Sending adds the link.')
            + ' Nothing is sent until you choose to.<br><a class="sd-action-btn" href="#" id="sd-push-inline">Send to SESAR</a>';
        box.style.display = '';
        document.getElementById('sd-push-inline').addEventListener('click', openSesarPush);
    }
    // The action row hides itself when nothing in it shows (logged-out
    // visitors, viewers with no actions), so it leaves no empty gap.
    function syncActionRow() {
        var row = document.getElementById('sd-actions-row');
        row.hidden = !Array.prototype.some.call(row.children, function(el) {
            return el.id === 'sd-avatars' ? el.children.length > 0 : el.style.display !== 'none';
        });
    }
    function refreshSesarPush() {
        var s = payload.sesar || {};
        if (!s.push || !s.push.pushable || !window.SesarPush) return;
        SesarPush.status(sample.id).then(function(j) {
            if (j && j.ok) { s.push = j.status; renderSesarPush(); }
        });
    }

    // "SESAR record" card: the last SESAR record read by a pull or a mint
    // (D5), read-only, with Field differences as of that read.
    function renderSesarCard() {
        var s = payload.sesar || {};
        if (!s.record) return;
        var keys = Object.keys(s.record);
        var when = s.record_at ? parsePgTimestamp(s.record_at) : null;
        var meta = 'As SESAR had it ' + (when ? 'on ' + when.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : 'when last read')
            + '. <a href="' + escapeHtml(s.landing_url) + '" target="_blank" rel="noopener">Open at SESAR</a>'
            + (s.sandbox ? ' <span class="sd-sesar-test" title="SESAR\'s test site; not a real IGSN">SESAR test</span>' : '')
            + (s.readonly ? '<br>Linked read-only: this record belongs to another SESAR account.' : '');
        document.getElementById('sd-sesar-meta').innerHTML = meta;
        var dl = keys.map(function(k) {
            var v = s.record[k];
            if (/^\d{4}-\d\d-\d\dT\d\d:\d\d/.test(v)) {   // SESAR timestamps -> local date
                var d = new Date(v.replace(/(\.\d{3})\d+/, '$1'));
                if (!isNaN(d)) v = d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
            }
            return '<dt>' + escapeHtml(k) + '</dt><dd>' + escapeHtml(v) + '</dd>';
        }).join('');
        document.getElementById('sd-sesar-dl').innerHTML = dl;
        var card = document.getElementById('sd-sesar-card');
        if (s.differs && s.differs.length) {
            card.insertAdjacentHTML('beforeend', '<div class="sd-sesar-differs"><strong>SESAR and StraboField disagree.</strong> '
                + s.differs.map(function(f) {
                    return escapeHtml(f.label) + ': Field ' + escapeHtml(f.current == null ? 'empty' : f.current) + ', SESAR ' + escapeHtml(f.sesar == null ? 'empty' : f.sesar)
                        + (f.distance_m != null ? ' (' + (f.distance_m >= 1000 ? (f.distance_m / 1000).toFixed(1) + ' km' : Math.round(f.distance_m) + ' m') + ' apart)' : '');
                }).join('; ') + '.<br>To fix StraboField, change the location in the app, or material and purpose with Edit Metadata here, then download the project to your device again.'
                + ' To fix SESAR, Send to SESAR updates location and purpose; the material is changed at SESAR.</div>');
        }
        var d = s.deact;
        if (d && window.SesarDeactivate && (d.can_request || d.requested || d.declined_at)) {
            var dh = '<div class="sd-sesar-deact" id="sd-sesar-deact">';
            if (d.requested) {
                var reqAt = d.requested_at ? parsePgTimestamp(d.requested_at) : null;
                dh += '<div class="sd-sesar-pending"><strong>Deactivation requested</strong>'
                    + (d.can_release
                        ? ' (shown here' + (reqAt ? ' since ' + escapeHtml(reqAt.toLocaleDateString()) : '') + '; the request was not sent from StraboSpot).'
                        : (reqAt ? ' on ' + escapeHtml(reqAt.toLocaleDateString()) : '') + (d.reason ? ' (' + escapeHtml(d.reason) + ')' : '') + '.')
                    + ' A SESAR curator reviews it; SESAR emails you with the decision.'
                    + (d.can_check ? '<div class="sd-sesar-btns" style="margin-top:0.6em"><a class="sd-action-btn outline" href="#" id="sd-deact-check">Check with SESAR now</a>'
                        + (d.can_release ? '<a class="sd-action-btn outline" href="#" id="sd-deact-release"'
                            + ' title="No deactivation request is waiting at SESAR after all: show this IGSN as active again. Nothing is sent to SESAR.">Show as active again</a>' : '')
                        + '</div><div id="sd-deact-msg" style="margin-top:0.4em"></div>' : '') + '</div>';
            } else if (d.declined_at) {
                dh += '<p>SESAR declined the deactivation request on ' + escapeHtml(parsePgTimestamp(d.declined_at).toLocaleDateString()) + '; the IGSN stays active.</p>';
            }
            card.insertAdjacentHTML('beforeend', dh + '</div>');
        }
        // Card action (Unlink from SESAR). Request deactivation is a quiet link of its own at the end of the card:
        // as a button beside this one it was easy to click by accident (Claire 12-16).
        card.insertAdjacentHTML('beforeend', '<div class="sd-sesar-btns" id="sd-sesar-btns"></div>');
        var btnRow = document.getElementById('sd-sesar-btns');
        if (d && d.can_request && !d.requested && window.SesarDeactivate) {
            card.insertAdjacentHTML('beforeend', '<p class="sd-sesar-retire">Should this IGSN not exist? <a href="#" id="sd-deact-open" title="You choose a reason and confirm before anything is sent. A SESAR curator reviews the request; IGSNs are never deleted.">Ask SESAR to retire it</a></p>');
        }
        if (d && window.SesarDeactivate) {
            var dOpen = document.getElementById('sd-deact-open');
            if (dOpen) dOpen.addEventListener('click', function(e) {
                e.preventDefault();
                withSesarConnection('Request deactivation', 'request a deactivation', function() {
                    SesarDeactivate.open({ sampleId: sample.id, onDone: function(changed) { if (changed) window.location.reload(); } });
                });
            });
            var dCheck = document.getElementById('sd-deact-check');
            if (dCheck) dCheck.addEventListener('click', function(e) {
                e.preventDefault();
                if (dCheck.dataset.busy) return;
                withSesarConnection('Check with SESAR', 'check with SESAR', function() {
                    dCheck.dataset.busy = '1'; dCheck.textContent = 'Checking…';
                    SesarDeactivate.check({ sampleId: sample.id }).then(function(r) {
                        delete dCheck.dataset.busy; dCheck.textContent = 'Check with SESAR now';
                        var msg = document.getElementById('sd-deact-msg');
                        if (!r || !r.ok) { msg.textContent = (r && r.message) || 'Could not check. Please try again.'; return; }
                        if (r.result.state === 'requested') { msg.textContent = r.result.message; return; }
                        window.location.reload();
                    });
                });
            });
            var dRel = document.getElementById('sd-deact-release');
            if (dRel) dRel.addEventListener('click', function(e) {
                e.preventDefault();
                if (dRel.dataset.busy) return;
                dRel.dataset.busy = '1';
                SesarDeactivate.release({ sampleId: sample.id }).then(function(r) {
                    delete dRel.dataset.busy;
                    if (!r || !r.ok) { document.getElementById('sd-deact-msg').textContent = (r && r.message) || 'Could not change it. Please try again.'; return; }
                    window.location.reload();
                });
            });
        }
        if (s.can_unlink && window.SesarPull) {
            btnRow.insertAdjacentHTML('beforeend', '<a class="sd-action-btn outline" href="#" id="sd-unlink-btn" title="Remove this sample\'s link to its SESAR record, so the IGSN can be linked to another of your samples.">Unlink from SESAR</a>');
            card.insertAdjacentHTML('beforeend', '<div class="sd-sesar-unlink" id="sd-sesar-unlink">'
                + '<div id="sd-unlink-confirm" style="display:none">'
                + '<p>Unlink this sample from ' + escapeHtml(s.igsn) + '? '
                + (s.link_back ? 'The link to this page is taken off the SESAR record; nothing else changes at SESAR or in this sample\'s values, '
                    : 'Nothing changes at SESAR or in this sample\'s values, ')
                + 'and the IGSN field keeps its text. The IGSN can then be linked to another of your samples with Pull from SESAR.</p>'
                + '<a class="sd-action-btn" href="#" id="sd-unlink-yes">Unlink</a> '
                + '<a class="sd-action-btn outline" href="#" id="sd-unlink-no">Cancel</a>'
                + '<div class="sd-sesar-err" id="sd-unlink-err"></div></div></div>');
            var ask = document.getElementById('sd-unlink-btn'), box = document.getElementById('sd-unlink-confirm');
            ask.addEventListener('click', function(e) { e.preventDefault(); btnRow.style.display = 'none'; box.style.display = ''; });
            document.getElementById('sd-unlink-no').addEventListener('click', function(e) {
                e.preventDefault(); box.style.display = 'none'; btnRow.style.display = ''; document.getElementById('sd-unlink-err').textContent = '';
            });
            document.getElementById('sd-unlink-yes').addEventListener('click', function(e) {
                e.preventDefault();
                var yes = this;
                if (yes.dataset.busy) return;
                yes.dataset.busy = '1'; yes.textContent = 'Unlinking...';
                var reset = function() { delete yes.dataset.busy; yes.textContent = 'Unlink'; };
                var go = function() {
                    SesarPull.unlink(sample.id).then(function(r) {
                        if (r && r.ok) { window.location.reload(); return; }
                        reset();
                        document.getElementById('sd-unlink-err').textContent = (r && r.message) || 'Could not unlink. Please try again.';
                    });
                };
                if (!s.link_back) { go(); return; }   // nothing to take off at SESAR: no connection needed
                reset();
                withSesarConnection('Unlink from SESAR', 'unlink this sample', function() { yes.dataset.busy = '1'; yes.textContent = 'Unlinking...'; go(); });
            });
        }
        card.style.display = '';
    }
    // Custom key/value fields from the tabular import path (custom_data
    // JSONB). Read-only here — they're edited by re-uploading a sheet on
    // /samples_import.php. Rendered after the standard metadata rows with
    // a small divider heading.
    function customFieldsHtml(sample) {
        var cd = sample.custom_data;
        if (!cd || typeof cd !== 'object') return '';
        var keys = Object.keys(cd).sort(function(a, b) {
            return a.toLowerCase().localeCompare(b.toLowerCase());
        });
        var html = '';
        keys.forEach(function(k) {
            html += field(k, cd[k]);
        });
        if (html === '') return '';
        return '<div style="margin-top:0.7em;padding-top:0.5em;border-top:1px solid rgba(255,255,255,0.12);'
             + 'opacity:.75;font-size:.9em;">Custom Fields <span style="opacity:.7">(from tabular import)</span></div>'
             + html;
    }
    // Links to records in outside databases (MagIC, EarthChem, ...), edited
    // in the Edit Metadata popup. The server only stores http and https
    // addresses; the check here is a second lock on what becomes a link.
    function externalLinksHtml(sample) {
        var links = Array.isArray(sample.external_links) ? sample.external_links : [];
        var html = '';
        links.forEach(function(l) {
            if (!l || typeof l.url !== 'string' || !/^https?:\/\//i.test(l.url)) return;
            html += (html ? ', ' : '')
                 + '<a href="' + escapeHtml(l.url) + '" target="_blank" rel="noopener noreferrer nofollow" title="' + escapeHtml(l.url) + '">'
                 + escapeHtml(l.name || l.url) + '</a>';
        });
        if (html === '') return '';
        return '<div><span class="sd-field-label">External Links:</span> ' + html + '</div>';
    }
    function subsystemLabel(s) {
        if (s === 'field')        return 'StraboField';
        if (s === 'micro')        return 'StraboMicro';
        if (s === 'experimental') return 'StraboExperimental';
        return s;
    }
    function subsystemIcon(s) {
        // Canonical subsystem icons used across the site (also in
        // /fullsearch as .pickaxe-image / .microscope-image / .beaker-image).
        var src = s === 'field' ? '/fullsearch/images/pickaxe.png'
                : s === 'micro' ? '/fullsearch/images/microscope.png'
                :                 '/fullsearch/images/beaker.png';
        var alt = subsystemLabel(s);
        return '<img class="sd-link-icon" src="' + src + '" alt="' + alt + '">';
    }

    function viewSampleHref(node) {
        return '/samples/' + encodeURIComponent(node.userpkey) + '/' + encodeURIComponent(node.id);
    }

    // ---- Back-to-MySamples link ----
    // If the viewer came from the IGSNs page, Back goes there (Claire 12-16).
    // If the viewer came from /my_samples.php (with any query state),
    // point the explicit Back link at that exact URL so filter/sort/
    // search are preserved. Otherwise leave the default. The browser
    // back button already restores state correctly via MySamples's
    // history.replaceState-driven URL sync; this is for users who don't
    // reach for the browser back.
    (function() {
        try {
            var ref = document.referrer || '';
            if (ref) {
                var u = new URL(ref, window.location.origin);
                var back = document.getElementById('sd-back-link');
                if (u.origin === window.location.origin && /^\/my_samples(\.php)?$/.test(u.pathname)) {   // both addresses open the page
                    back.href = u.pathname + u.search + u.hash;
                } else if (u.origin === window.location.origin && /^\/samples_igsn(\.php)?$/.test(u.pathname)) {
                    back.href = '/samples_igsn.php';   // that page keeps its own filters (sessionStorage)
                    back.textContent = '\u2190 Back to IGSNs';
                }
            }
        } catch (_) { /* leave default */ }
    })();

    // ---- Header + metadata block ----
    document.getElementById('sd-title').textContent = 'Sample: ' + (sample.name || sample.id);
    var shareEl = document.getElementById('sd-share-url');
    shareEl.textContent = shareUrl;
    document.getElementById('sd-share-btn').addEventListener('click', function(e) {
        e.preventDefault();
        if (navigator.clipboard) {
            navigator.clipboard.writeText(shareUrl).then(function() {
                this.textContent = 'Copied!';
                setTimeout(function() { document.getElementById('sd-share-btn').textContent = 'Share'; }, 1200);
            }.bind(this));
        }
    });

    // 'Sample ID' is the scientific identifier (sample.name) — the canonical
    // user-facing label. sample.id is the technical PK / URL token and only
    // surfaces in the share URL above. Falls back to sample.id when name is
    // null (legacy/migrated rows without a populated name).
    var metaHtml = '';
    metaHtml += field('Sample ID',                    sample.name || sample.id);
    metaHtml += field('Sample Owner',                 owner && owner.name);
    metaHtml += field('Last Updated',                 fmtDate(sample.modified_at));
    metaHtml += field('Material Type',                vocabLabel('material', sample.display_sample_type));
    metaHtml += field('Sample Purpose',               vocabLabel('purpose', sample.display_sample_purpose));
    if (sample.latitude !== null && sample.longitude !== null) {
        metaHtml += field('Current Sample Location', sample.latitude.toFixed(6) + ', ' + sample.longitude.toFixed(6));
    }
    metaHtml += igsnFieldHtml(sample);
    metaHtml += field('Description',                  sample.description);
    metaHtml += field('Notes',                        sample.notes);
    metaHtml += externalLinksHtml(sample);
    metaHtml += customFieldsHtml(sample);
    document.getElementById('sd-metadata-fields').innerHTML = metaHtml || '<div style="opacity:.6">No metadata recorded.</div>';

    // Edit + Collaborate visibility from perms.
    if (perms.canEdit) document.getElementById('sd-edit-btn').style.display    = 'inline-block';
    if (perms.isOwner) document.getElementById('sd-collab-btn').style.display  = 'inline-block';
    document.getElementById('sd-push-btn').addEventListener('click', openSesarPush);
    if (payload.sesar && payload.sesar.can_pull && window.SesarPull) {
        var pullBtn = document.getElementById('sd-pull-btn');
        pullBtn.style.display = 'inline-block';
        pullBtn.addEventListener('click', function(e) {
            e.preventDefault();
            withSesarConnection('Pull from SESAR', 'pull from SESAR', function() {
                SesarPull.single({ sampleId: sample.id, onDone: function(changed) { if (changed) window.location.reload(); } });
            });
        });
    }
    renderSesarCard();
    renderSesarPush();
    if (payload.sesar && payload.sesar.can_mint && window.SesarMint) {
        var igsnBtn = document.getElementById('sd-igsn-btn');
        igsnBtn.style.display = 'inline-block';
        igsnBtn.addEventListener('click', function(e) {
            e.preventDefault();
            withSesarConnection('Register IGSNs at SESAR', 'register IGSNs', function() {
                SesarMint.open({ sampleIds: [sample.id], onDone: function(minted) { if (minted) window.location.reload(); } });
            });
        });
    }
    document.getElementById('sd-edit-btn').addEventListener('click', function(e) {
        e.preventDefault();
        openEditModal();
    });
    document.getElementById('sd-collab-btn').addEventListener('click', function(e) {
        e.preventDefault();
        openCollabModal();
    });
    document.getElementById('sd-changelog-btn').addEventListener('click', function(e) {
        e.preventDefault();
        openChangelogModal();
    });

    // ---- Collaborator avatars ----
    var avatarsHtml = collabs.map(function(c) {
        var title = c.name + ' (' + c.permission_level + ')';
        return '<span class="sd-avatar" title="' + escapeHtml(title) + '">' + escapeHtml(c.initials || '?') + '</span>';
    }).join('');
    document.getElementById('sd-avatars').innerHTML = avatarsHtml;
    syncActionRow();

    // ---- Family tree widget (simple radial; §12.2.1 v1) ----
    // ---- Family-tree mini-explorer (samples/ui-family-explorer) ----
    // Click a non-focus node to re-center the widget on that sample. The
    // /samples_family.php proxy re-fetches the 1-hop family payload and
    // the widget re-renders centered on the new focus. The "Sample
    // Metadata" block above the widget stays put — it's the URL-driven
    // sample. Breadcrumb surfaces while exploring + "Open" button lets
    // the user actually navigate to whichever sample they're viewing.
    //
    // Hover affordances: node hover highlights the node + its connecting
    // edge and shows a floating tooltip with full name + material/purpose
    // (replaces the v1 click-driven detail card).
    //
    // Initial render plays a staggered fade-in so the graph appears to
    // assemble rather than pop.
    (function familyExplorer() {
        var svg          = document.getElementById('sd-family-svg');
        var widget       = document.getElementById('sd-family-widget');
        var breadcrumb   = document.getElementById('sd-family-breadcrumb');
        var backBtn      = document.getElementById('sd-family-back');
        var backLabel    = document.getElementById('sd-family-back-label');
        var openLink     = document.getElementById('sd-family-open');
        var tooltip      = document.getElementById('sd-family-tooltip');

        var W = 280, H = 220, cx = W/2, cy = H/2 + 10;

        var originalFamily = family;      // server-rendered; never mutated
        var currentFamily  = family;
        var positions      = [];

        function computePositions(fam) {
            var children = fam && fam.children ? fam.children : [];
            var parent   = fam && fam.parent  ? fam.parent  : null;
            var out = [];

            var focusLabel = (fam && fam.focus && (fam.focus.name || fam.focus.id)) || sample.id;
            out.push({key: 'focus', x: cx, y: cy, label: focusLabel, node: fam && fam.focus ? fam.focus : null});

            if (parent) {
                out.push({
                    key: 'parent',
                    x: cx, y: 30,
                    label: parent.orphaned ? '(inaccessible)' : (parent.name || parent.id),
                    node: parent,
                });
            }
            if (children.length) {
                var arcR = 70, spanDeg = Math.min(180, 30 * children.length + 60);
                var startDeg = 90 + spanDeg/2;
                var stepDeg  = children.length > 1 ? spanDeg / (children.length - 1) : 0;
                children.forEach(function(c, i) {
                    var deg = children.length === 1 ? 90 : (startDeg - stepDeg * i);
                    var rad = deg * Math.PI / 180;
                    out.push({
                        key: 'child-' + i,
                        x: cx + arcR * Math.cos(rad),
                        y: cy + arcR * Math.sin(rad),
                        label: c.name || c.id,
                        node: c,
                    });
                });
            }
            return out;
        }

        function renderFamily(fam, isInitial) {
            positions = computePositions(fam);

            // Edges first (drawn under nodes). data-idx points at the
            // far-side node so hover can highlight the matching edge.
            var edgesHtml = '';
            positions.forEach(function(p, i) {
                if (p.key === 'focus') return;
                var enterCls = isInitial ? ' entering' : '';
                edgesHtml += '<line class="sd-family-edge' + enterCls + '" data-idx="' + i + '"'
                          +  ' x1="' + cx + '" y1="' + cy + '" x2="' + p.x + '" y2="' + p.y + '"/>';
            });

            var nodesHtml = positions.map(function(p, i) {
                var safe = escapeHtml((p.label || '').toString()).substring(0, 18);
                var cls = 'sd-family-node';
                if (p.key === 'focus')            cls += ' focus';
                if (p.node && p.node.orphaned)    cls += ' orphan';
                if (isInitial)                    cls += ' entering';
                // Initial: each node tweens from a position near focus to its target.
                var fromTransform = isInitial ? 'translate(' + cx + 'px,' + cy + 'px)' : '';
                var delay = isInitial ? (i * 0.05) + 's' : '';
                var style = '';
                if (isInitial) {
                    style = 'style="--sd-from: translate(' + cx + 'px,' + cy + 'px); animation-delay: ' + delay + ';"';
                }
                return '<g class="' + cls + '" data-idx="' + i + '" transform="translate(' + p.x + ',' + p.y + ')" ' + style + '>'
                    +    '<circle r="18"/>'
                    +    '<text y="32">' + safe + '</text>'
                    +  '</g>';
            }).join('');

            svg.innerHTML = edgesHtml + nodesHtml;
        }

        function updateBreadcrumb() {
            var f = currentFamily && currentFamily.focus;
            var orig = originalFamily && originalFamily.focus;
            var isExploring = !!(f && orig && (f.id !== orig.id || f.userpkey !== orig.userpkey));

            if (!isExploring) {
                breadcrumb.hidden = true;
                openLink.removeAttribute('href');
                return;
            }
            breadcrumb.hidden = false;
            backLabel.textContent = (orig.name || orig.id);
            openLink.textContent  = 'Open ' + (f.name || f.id);
            openLink.href = viewSampleHref(f);
        }

        function fetchFamily(sampleId, ownerPkey, cb) {
            widget.classList.add('sd-family-loading');
            fetch('/samples_family.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({sample_id: sampleId, owner_pkey: ownerPkey}),
            }).then(function(r) {
                return r.json().then(
                    function(j) { return {status: r.status, body: j}; },
                    function()  { return {status: r.status, body: null}; }
                );
            }).then(function(res) {
                widget.classList.remove('sd-family-loading');
                if (res.body && res.body.ok && res.body.family) {
                    cb(res.body.family);
                } else {
                    cb(null);
                }
            }).catch(function() {
                widget.classList.remove('sd-family-loading');
                cb(null);
            });
        }

        function focusOn(node) {
            // Orphaned parents have no readable focus to navigate to;
            // ignore the click rather than fetching with bad params.
            if (!node || node.orphaned) return;
            var id  = node.id;
            var upk = node.userpkey;
            if (!id || !upk) return;
            // No-op if it's already the focus.
            var cf = currentFamily && currentFamily.focus;
            if (cf && cf.id === id && cf.userpkey === upk) return;

            fetchFamily(id, upk, function(newFam) {
                if (!newFam) return;
                currentFamily = newFam;
                updateBreadcrumb();
                renderFamily(currentFamily, false);
            });
        }

        function resetToOriginal() {
            currentFamily = originalFamily;
            updateBreadcrumb();
            renderFamily(currentFamily, false);
        }

        // ---- Hover affordances + floating tooltip ----
        var widgetRect = null;
        function refreshWidgetRect() { widgetRect = widget.getBoundingClientRect(); }

        function showTooltip(node, key, clientX, clientY) {
            if (!widgetRect) refreshWidgetRect();
            var html = '';
            if (node && node.orphaned) {
                html += '<div class="sd-family-tooltip-name">Parent (inaccessible)</div>';
                html += '<div class="sd-family-tooltip-meta">id: ' + escapeHtml(node.parent_sample_id || '?') + '</div>';
            } else if (node) {
                html += '<div class="sd-family-tooltip-name">' + escapeHtml(node.name || node.id) + '</div>';
                var t = vocabLabel('material', node.display_sample_type) || '—';
                var p = vocabLabel('purpose', node.display_sample_purpose) || '—';
                html += '<div class="sd-family-tooltip-meta">' + escapeHtml(t) + ' / ' + escapeHtml(p) + '</div>';
                if (key !== 'focus') {
                    html += '<div class="sd-family-tooltip-hint">Click to explore</div>';
                }
            } else {
                return;
            }
            tooltip.innerHTML = html;
            // Position slightly offset from cursor; keep within widget.
            var x = clientX - widgetRect.left + 12;
            var y = clientY - widgetRect.top + 12;
            // Clamp so the tooltip doesn't spill off the right edge of the widget.
            var maxX = widget.clientWidth - 230;  // tooltip max-width + margin
            if (x > maxX) x = maxX;
            if (x < 4) x = 4;
            tooltip.style.left = x + 'px';
            tooltip.style.top  = y + 'px';
            tooltip.classList.add('visible');
        }
        function hideTooltip() {
            tooltip.classList.remove('visible');
        }

        function highlightEdgeForNode(idx, on) {
            var sel = svg.querySelectorAll('.sd-family-edge[data-idx="' + idx + '"]');
            for (var i = 0; i < sel.length; i++) {
                if (on) sel[i].classList.add('highlighted');
                else    sel[i].classList.remove('highlighted');
            }
        }

        // ---- Event delegation on the SVG ----
        svg.addEventListener('mousemove', function(e) {
            var g = e.target.closest && e.target.closest('.sd-family-node');
            if (!g) {
                hideTooltip();
                // Remove any lingering hover state.
                var hovered = svg.querySelector('.sd-family-node.hovered');
                if (hovered) {
                    hovered.classList.remove('hovered');
                    highlightEdgeForNode(parseInt(hovered.getAttribute('data-idx'), 10), false);
                }
                return;
            }
            var idx = parseInt(g.getAttribute('data-idx'), 10);
            var p = positions[idx];
            if (!p) return;
            // Set hover class — clear any previously-hovered node first.
            var prev = svg.querySelector('.sd-family-node.hovered');
            if (prev && prev !== g) {
                prev.classList.remove('hovered');
                highlightEdgeForNode(parseInt(prev.getAttribute('data-idx'), 10), false);
            }
            g.classList.add('hovered');
            highlightEdgeForNode(idx, true);
            showTooltip(p.node, p.key, e.clientX, e.clientY);
        });
        svg.addEventListener('mouseleave', function() {
            hideTooltip();
            var hovered = svg.querySelector('.sd-family-node.hovered');
            if (hovered) {
                hovered.classList.remove('hovered');
                highlightEdgeForNode(parseInt(hovered.getAttribute('data-idx'), 10), false);
            }
        });
        svg.addEventListener('click', function(e) {
            var g = e.target.closest && e.target.closest('.sd-family-node');
            if (!g) return;
            var idx = parseInt(g.getAttribute('data-idx'), 10);
            var p = positions[idx];
            if (!p) return;
            if (p.key === 'focus') return;   // re-clicking focus is a no-op
            if (payload.public_only) {
                // Logged out (or not shared with the viewer): exploring needs samples_family.php (login only);
                // relatives shown here are public, so open their own page.
                if (p.node && !p.node.orphaned) window.location.href = viewSampleHref(p.node);
                return;
            }
            focusOn(p.node);
            // Hide tooltip during the transition so it doesn't trail.
            hideTooltip();
        });

        backBtn.addEventListener('click', resetToOriginal);

        window.addEventListener('resize', refreshWidgetRect);

        // Exposed so the Edit Metadata modal can re-snapshot the widget
        // after a parent set/clear. Re-fetches the page sample's 1-hop
        // family and resets both the original snapshot and the current
        // view to it — any in-progress exploration is intentionally
        // discarded, since the tree just changed underneath it. Also
        // rebinds the page-scope `family` so the modal's prefill reads
        // the fresh parent on its next open.
        refreshFamilyWidget = function() {
            fetchFamily(sample.id, owner.pkey, function(newFam) {
                if (!newFam) return;
                originalFamily = newFam;
                currentFamily  = newFam;
                family         = newFam;
                updateBreadcrumb();
                renderFamily(newFam, false);
            });
        };

        // ---- Initial render ----
        renderFamily(currentFamily, /*isInitial*/ true);
        updateBreadcrumb();
        refreshWidgetRect();
    })();

    // ---- Subsystem cards (card-per-link, §16 #9 v1) ----
    // The render contract: takes a flat list of {subsystem, reference_id, ...}
    // and emits one card per row. Swapping to card-per-subsystem + picker
    // is purely a render-layer change — links[] stays the same.
    // Every card is drawn once; the Type filter only shows and hides them
    // (the Field cards hold live maps, which a redraw would throw away).
    var privateLinks = payload.private_links || {};
    function renderCards() {
        return links.map(function(l) { return renderLinkCard(l); }).join('') + renderPrivateCards();
    }
    // Logged out: a system's private projects are told as a number, nothing else.
    function renderPrivateCards() {
        return ['field', 'micro', 'experimental'].map(function(sub) {
            var n = privateLinks[sub] || 0;
            if (!n) return '';
            var label = subsystemLabel(sub);
            var what = sub === 'experimental' ? (n === 1 ? '1 ' + label + ' experiment that is' : n + ' ' + label + ' experiments that are')
                                              : (n === 1 ? '1 ' + label + ' project that is' : n + ' ' + label + ' projects that are');
            var shown = links.length > 0;
            return '<div class="sd-link-card sd-private-card" data-subsystem="' + sub + '">'
                + subsystemIcon(sub)
                + '<span class="sd-private-text"><strong>' + escapeHtml(label) + '</strong><br>This sample is ' + (shown ? 'also ' : '')
                + 'used in ' + escapeHtml(what) + ' not public. Nothing about ' + (n === 1 ? 'it' : 'them') + ' is shown here.</span>'
                + (payload.anonymous ? '<a href="/login.php">Log in if ' + (n === 1 ? 'it is' : 'they are') + ' yours</a>' : '')
                + '</div>';
        }).join('');
    }
    function emptyCardsHtml(typeFilter) {
        var hidden = (privateLinks.field || 0) + (privateLinks.micro || 0) + (privateLinks.experimental || 0);
        if (!links.length && !hidden) {
            if (payload.public_only) return '<div class="sd-empty-cards">No public project links.</div>';
            return '<div class="sd-empty-cards">No subsystem links yet. Upload a Field / Micro / Experimental project that references this sample.</div>';
        }
        var n = links.filter(function(l) { return typeFilter === 'all' || l.subsystem === typeFilter; }).length
              + (typeFilter === 'all' ? hidden : (privateLinks[typeFilter] || 0));
        if (!n) return '<div class="sd-empty-cards">No ' + escapeHtml(subsystemLabel(typeFilter)) + ' links.</div>';
        return '';
    }

    function renderLinkCard(link) {
        var subData = link.subsystem === 'field'        ? (sample.field_data || {})
                    : link.subsystem === 'micro'        ? (sample.micro_data || {})
                    :                                     (sample.experimental_data || {});
        var label = subsystemLabel(link.subsystem);

        // view_href is resolved server-side against the host project's
        // visibility (see samples_detail.php's link-resolution block).
        // Null means the viewer can't reach the host page; render a
        // disabled button with the reason so the UX is honest.
        //
        // target=_blank because these jump out of the samples system into
        // a subsystem page that has no back-link home — opening in a new
        // tab keeps the Sample Overview as the user's anchor point.
        // rel=noopener prevents the opened page from manipulating
        // window.opener (defensive — the linked pages are first-party,
        // but the rel hardening is cheap).
        var viewBtnHtml;
        var viewText = (link.subsystem === 'field' && link.view_href && link.view_href.indexOf('spot_id=') !== -1)
                     ? 'View this spot in StraboField' : 'View ' + label;
        if (link.view_href) {
            viewBtnHtml = '<a class="sd-view-btn" target="_blank" rel="noopener" href="' + escapeHtml(link.view_href) + '">' + escapeHtml(viewText) + '</a>';
        } else {
            var reason = link.view_unavailable || 'View page is not available for this link.';
            viewBtnHtml = '<span class="sd-view-btn sd-view-btn-disabled" title="' + escapeHtml(reason) + '">' + escapeHtml(viewText) + '</span>';
        }
        if (link.subsystem === 'field') return renderFieldCard(link, subData, viewBtnHtml);
        // Micro: the fuller card only for a project the viewer may open (view_href set).
        if (link.subsystem === 'micro' && link.view_href) return renderMicroCard(link, subData, viewBtnHtml);
        if (link.subsystem === 'experimental' && link.view_href) return renderExpCard(link, subData, viewBtnHtml);

        var fieldsHtml = '';
        if (link.project_name)  fieldsHtml += field('Project',    link.project_name);
        if (link.dataset_name)  fieldsHtml += field('Dataset',    link.dataset_name);
        if (link.experiment_id) fieldsHtml += field('Experiment', link.experiment_id);
        // Field stores material_type / inplaceness_of_sample / sample_notes,
        // Micro materialtype (same names as Field); the old keys stay as a
        // fallback.
        var subMaterial = subData.material_type || subData.materialtype;
        var subInplace  = subData.inplaceness_of_sample || subData.inplaceness;
        var subNotes    = subData.notes || subData.sample_notes;
        if (subMaterial)            fieldsHtml += field('Material Type',  vocabLabel('material', subMaterial));
        if (subData.sample_id_name) fieldsHtml += field('Sample Label',   subData.sample_id_name);
        if (subInplace)             fieldsHtml += field('In-place-ness',  link.subsystem === 'field' ? vocabLabel('inplaceness', subInplace) : subInplace);
        if (subNotes)               fieldsHtml += field('Notes',          subNotes);
        if (!fieldsHtml) fieldsHtml = '<div style="opacity:.6">No subsystem-specific fields stored.</div>';

        return ''
            + '<div class="sd-link-card" data-subsystem="' + escapeHtml(link.subsystem) + '">'
            +   '<div class="sd-link-card-head">'
            +     subsystemIcon(link.subsystem)
            +     '<span>' + escapeHtml(label) + ' &middot; Last Updated ' + escapeHtml(fmtDate(link.modified_at)) + '</span>'
            +     viewBtnHtml
            +   '</div>'
            +   '<div class="sd-link-fields">' + fieldsHtml + '</div>'
            + '</div>';
    }

    var $cards = document.getElementById('sd-cards');
    var $tabs  = document.querySelectorAll('.sd-tab');
    // ---- StraboField card (2026-11-29): the spot the sample was collected at ----
    // Drawn at once with what the page already knows (project, dataset); the
    // map, counts, tags, same-spot samples and photos arrive from
    // /samples_field_card.php and are filled in afterwards.
    function fieldCardKey(link) { return link.reference_userpkey + '|' + link.reference_id; }

    function renderFieldCard(link, subData, viewBtnHtml) {
        var fieldsHtml = '';
        if (link.project_name) fieldsHtml += field('Project', link.project_name);
        if (link.dataset_name) fieldsHtml += field('Dataset', link.dataset_name);
        fieldsHtml += '<span data-fc="spotfields"></span>';
        // The sample's own values are in Sample Metadata above: repeat one
        // here only when StraboField holds something different.
        var subMaterial = subData.material_type || subData.materialtype;
        if (subMaterial && subMaterial !== sample.display_sample_type) fieldsHtml += field('Material Type', vocabLabel('material', subMaterial));
        if (subData.sample_id_name && subData.sample_id_name !== sample.name) fieldsHtml += field('Sample Label', subData.sample_id_name);
        var subInplace = subData.inplaceness_of_sample || subData.inplaceness;
        var subNotes   = subData.notes || subData.sample_notes;
        if (subInplace) fieldsHtml += field('In-place-ness', vocabLabel('inplaceness', subInplace));
        if (subNotes)   fieldsHtml += field('Notes', subNotes);

        return ''
            + '<div class="sd-link-card sd-fc" data-subsystem="field" data-fc-key="' + escapeHtml(fieldCardKey(link)) + '">'
            +   '<div class="sd-link-card-head">'
            +     subsystemIcon('field')
            +     '<span>StraboField <span class="sd-card-what">&middot; Where the sample was collected &middot; Last Updated ' + escapeHtml(fmtDate(link.modified_at)) + '</span></span>'
            +     viewBtnHtml
            +   '</div>'
            +   '<div class="sd-fc-row">'
            +     '<div class="sd-fc-mapcol">'
            +       '<div class="sd-fc-map" data-fc="map"><span class="sd-fc-wait">Loading map&hellip;</span></div>'
            +       '<div class="sd-fc-coords" data-fc="coords"></div>'
            +     '</div>'
            +     '<div class="sd-fc-info">'
            +       '<div class="sd-link-fields">' + fieldsHtml + '</div>'
            +       '<div data-fc="counts"><span class="sd-fc-note">Loading what was recorded at this spot&hellip;</span></div>'
            +       '<div data-fc="tags"></div>'
            +       '<div data-fc="siblings"></div>'
            +     '</div>'
            +   '</div>'
            +   '<div data-fc="photos"></div>'
            + '</div>';
    }

    function humanize(v) {
        if (v == null || v === '') return '';
        var t = String(v).replace(/_+/g, ' ').trim();
        return t.charAt(0).toUpperCase() + t.slice(1);
    }
    function countHtml(n, one, many) {
        return '<div class="sd-fc-count' + (n ? '' : ' zero') + '"><b>' + n + '</b><span>' + (n === 1 ? one : many) + '</span></div>';
    }
    var FC_THUMBS_SHOWN = 8;
    var fieldMaps = [];

    function fillFieldCard(el, link, card) {
        function part(name) { return el.querySelector('[data-fc="' + name + '"]'); }
        if (!card) {
            // The spot is not in StraboField any more, or the lookup failed.
            el.querySelector('.sd-fc-mapcol').style.display = 'none';
            part('counts').innerHTML = '<span class="sd-fc-note">More about this spot could not be loaded.</span>';
            return;
        }
        var sf = '';
        if (card.spot.name) sf += field('Spot', card.spot.name);
        if (card.spot.date) sf += field('Collected', fmtDate(card.spot.date));
        part('spotfields').innerHTML = sf;

        var c = card.counts;
        part('counts').innerHTML = '<div class="sd-fc-sub">Recorded at this spot</div><div class="sd-fc-counts">'
            + countHtml(c.photos, 'photo', 'photos')
            + countHtml(c.orientations, 'orientation', 'orientations')
            + countHtml(c.samples, 'sample', 'samples')
            + countHtml(c.tags, 'tag', 'tags')
            + '</div>';

        if (card.tags.length) {
            var MAX_TAGS = 12;
            var th = card.tags.slice(0, MAX_TAGS).map(function(t) {
                return '<span class="sd-fc-chip"' + (t.type ? ' title="' + escapeHtml(humanize(t.type)) + '"' : '') + '>' + escapeHtml(t.name) + '</span>';
            }).join('');
            if (card.tags.length > MAX_TAGS) th += '<span class="sd-fc-note">and ' + (card.tags.length - MAX_TAGS) + ' more</span>';
            part('tags').innerHTML = '<div class="sd-fc-sub">Tags</div><div class="sd-fc-chips">' + th + '</div>';
        }
        if (card.siblings.length) {
            part('siblings').innerHTML = '<div class="sd-fc-sub">Also collected here</div><div class="sd-fc-chips">'
                + card.siblings.map(function(s) {
                    var bits = [s.name || s.id];
                    if (s.type)    bits.push(vocabLabel('material', s.type));
                    if (s.purpose) bits.push(vocabLabel('purpose', s.purpose));
                    return '<a class="sd-fc-chip" href="/samples/' + encodeURIComponent(s.userpkey) + '/' + encodeURIComponent(s.id) + '">'
                        + escapeHtml(bits.join(' · ')) + '</a>';
                }).join('') + '</div>';
        }

        // ---- Photos ----
        if (card.photos.length) {
            var ph = '<div class="sd-fc-photos"><div class="sd-fc-sub">'
                + 'Photos at this spot</div><div class="sd-fc-thumbs">';
            card.photos.forEach(function(p, i) {
                var title = p.title || 'Photo ' + (i + 1);
                ph += '<button type="button" class="sd-fc-thumb" data-i="' + i + '"' + (i >= FC_THUMBS_SHOWN ? ' hidden' : '') + '>'
                    + '<img loading="lazy" alt="" src="/pi_basemap/300/' + encodeURIComponent(p.id) + '">'
                    + '<span class="sd-fc-thumb-cap">' + escapeHtml(title)
                    + (p.image_type ? '<small>' + escapeHtml(humanize(p.image_type)) + '</small>' : '')
                    + '</span></button>';
            });
            ph += '</div>';
            if (card.photos.length > FC_THUMBS_SHOWN) {
                ph += '<button type="button" class="sd-fc-more">Show all ' + card.photos.length + ' photos</button>';
            }
            if (c.photos > card.photos.length) {
                ph += '<div class="sd-fc-note">The first ' + card.photos.length + ' of ' + c.photos + ' are listed here. StraboField has them all.</div>';
            }
            ph += '</div>';
            var $ph = part('photos');
            $ph.innerHTML = ph;
            var items = card.photos.map(function(p, i) {
                var rows = [];
                if (p.caption)    rows.push(['Caption', p.caption]);
                if (p.image_type) rows.push(['Type', humanize(p.image_type)]);
                if (p.width && p.height) rows.push(['Size', p.width + ' × ' + p.height + ' px']);
                if (card.spot.name)    rows.push(['Spot', card.spot.name]);
                if (link.project_name) rows.push(['Project', link.project_name + (link.dataset_name ? ' · ' + link.dataset_name : '')]);
                return {
                    src: '/pi/' + encodeURIComponent(p.id),
                    title: p.title || 'Photo ' + (i + 1),
                    subtitle: 'StraboField photo, sample ' + (sample.name || sample.id),
                    rows: rows,
                    openHref: link.view_href,
                    openText: 'Open this spot in StraboField'
                };
            });
            wireThumbs($ph, items);
        }

        // ---- Map ----
        var $map = part('map'), $coords = part('coords');
        var geom = card.geometry, note = '';
        if (!geom && sample.latitude !== null && sample.longitude !== null) {
            // The spot has no place on the map of its own: fall back to the sample's location.
            geom = {type: 'Point', coordinates: [sample.longitude, sample.latitude]};
            note = card.drawn_on === 'photo' ? 'Sample location (the spot is drawn on a photo)'
                 : card.drawn_on === 'strat_section' ? 'Sample location (the spot is drawn on a strat section)'
                 : 'Sample location';
        }
        if (!geom) {
            $map.innerHTML = '<span class="sd-fc-wait">'
                + (card.drawn_on === 'photo' ? 'This spot is drawn on a photo, not on the map.'
                 : card.drawn_on === 'strat_section' ? 'This spot is drawn on a strat section, not on the map.'
                 : 'No map location is recorded for this spot.') + '</span>';
            return;
        }
        if (geom.type === 'Point') {
            $coords.textContent = (note ? note + ': ' : '') + Number(geom.coordinates[1]).toFixed(6) + ', ' + Number(geom.coordinates[0]).toFixed(6);
        } else {
            $coords.textContent = note || (/Polygon/.test(geom.type) ? 'The spot is an area' : /Line/.test(geom.type) ? 'The spot is a line' : '');
        }
        loadOpenLayers(function(ok) {
            if (!ok) { $map.innerHTML = '<span class="sd-fc-wait">The map could not be loaded.</span>'; return; }
            try { drawFieldMap($map, geom); }
            catch (e) { $map.innerHTML = '<span class="sd-fc-wait">The map could not be drawn.</span>'; }
        });
    }

    // OpenLayers (the build the StraboField dataset page uses) is fetched only
    // when a card has something to put on a map.
    var olWaiting = null;
    function loadOpenLayers(cb) {
        if (window.ol) { cb(true); return; }
        if (olWaiting) { olWaiting.push(cb); return; }
        olWaiting = [cb];
        var css = document.createElement('link');
        css.rel = 'stylesheet';
        css.href = 'https://cdn.jsdelivr.net/npm/ol@10.4.0/ol.css';
        document.head.appendChild(css);
        var js = document.createElement('script');
        js.src = 'https://cdn.jsdelivr.net/npm/ol@10.4.0/dist/ol.js';
        function done(ok) { var w = olWaiting; olWaiting = []; w.forEach(function(f) { f(ok); }); olWaiting = null; }
        js.onload  = function() { done(!!window.ol); };
        js.onerror = function() { done(false); };
        document.head.appendChild(js);
    }
    function drawFieldMap($map, geom) {
        $map.innerHTML = '';
        $map.setAttribute('role', 'img');
        $map.setAttribute('aria-label', 'Map with the spot marked');
        var source = new ol.source.Vector({
            features: new ol.format.GeoJSON().readFeatures(
                {type: 'Feature', geometry: geom, properties: {}},
                {featureProjection: 'EPSG:3857', dataProjection: 'EPSG:4326'})
        });
        var red = '#e44c65';
        var map = new ol.Map({
            target: $map,
            controls: ol.control.defaults.defaults({rotate: false}),
            // The wheel scrolls the page; zoom with the buttons, a double click or a pinch.
            interactions: ol.interaction.defaults.defaults({mouseWheelZoom: false, altShiftDragRotate: false, pinchRotate: false}),
            layers: [
                new ol.layer.Tile({source: new ol.source.XYZ({
                    url: 'https://tiles.strabospot.org/v5/mapbox.outdoors/{z}/{x}/{y}.png',
                    attributions: '&copy; Mapbox &copy; OpenStreetMap'
                })}),
                new ol.layer.Vector({source: source, style: new ol.style.Style({
                    image: new ol.style.Circle({radius: 8, fill: new ol.style.Fill({color: red}), stroke: new ol.style.Stroke({color: '#ffffff', width: 2})}),
                    stroke: new ol.style.Stroke({color: red, width: 3}),
                    fill: new ol.style.Fill({color: 'rgba(228, 76, 101, 0.25)'})
                })})
            ],
            view: new ol.View({center: [0, 0], zoom: 2, maxZoom: 19})
        });
        map.getView().fit(source.getExtent(), {padding: [30, 30, 30, 30], maxZoom: 12});
        fieldMaps.push(map);
    }

    function loadFieldCards() {
        var els = $cards.querySelectorAll('.sd-fc');
        if (!els.length) return;
        function fillAll(cards) {
            Array.prototype.forEach.call(els, function(el) {
                var key = el.getAttribute('data-fc-key');
                var link = null;
                links.forEach(function(l) { if (l.subsystem === 'field' && fieldCardKey(l) === key) link = l; });
                fillFieldCard(el, link, cards && cards[key] ? cards[key] : null);
            });
        }
        fetch('/samples_field_card.php?owner=' + encodeURIComponent(sample.userpkey) + '&id=' + encodeURIComponent(sample.id),
              {credentials: 'same-origin', headers: {'Accept': 'application/json'}})
            .then(function(r) { return r.ok ? r.json() : null; })
            .then(function(j) { fillAll(j && j.ok ? j.cards : null); })
            .catch(function() { fillAll(null); });
    }

    // ---- StraboMicro card (2026-11-29): the micrographs made of the sample ----
    // Same pattern as the Field card: drawn at once, details from
    // /samples_micro_card.php afterwards. Pictures come through
    // /samples_micro_image.php, which applies the project's public / owner rule.
    function renderMicroCard(link, subData, viewBtnHtml) {
        var fieldsHtml = '';
        if (link.project_name) fieldsHtml += field('Project', link.project_name);
        if (link.dataset_name) fieldsHtml += field('Dataset', link.dataset_name);
        var subMaterial = subData.material_type || subData.materialtype;
        // ("other" is the form's switch for a typed material, which Sample Metadata already shows)
        if (subMaterial && subMaterial !== 'other' && subMaterial !== sample.display_sample_type) fieldsHtml += field('Material Type', vocabLabel('material', subMaterial));
        fieldsHtml += '<span data-mc="instruments"></span>';
        return ''
            + '<div class="sd-link-card sd-mc" data-subsystem="micro" data-mc-key="' + escapeHtml(fieldCardKey(link)) + '">'
            +   '<div class="sd-link-card-head">'
            +     subsystemIcon('micro')
            +     '<span>StraboMicro <span class="sd-card-what">&middot; Microscopy on this sample &middot; Last Updated ' + escapeHtml(fmtDate(link.modified_at)) + '</span></span>'
            +     '<span class="sd-card-btns"><span data-mc="pdf"></span>' + viewBtnHtml + '</span>'
            +   '</div>'
            +   '<div class="sd-link-fields">' + fieldsHtml + '</div>'
            +   '<div data-mc="counts"><span class="sd-fc-note">Loading the micrographs&hellip;</span></div>'
            +   '<div data-mc="micrographs"></div>'
            + '</div>';
    }
    // A length in centimetres, in the unit a person would say it in.
    function fmtLength(cm) {
        var units = [[1e-7, 'nm'], [1e-4, 'µm'], [0.1, 'mm'], [1, 'cm']];
        var u = units[0];
        for (var i = 0; i < units.length; i++) { if (cm >= units[i][0]) u = units[i]; }
        var v = cm / u[0];
        return (v >= 100 ? Math.round(v) : v >= 10 ? Math.round(v * 10) / 10 : Math.round(v * 100) / 100) + ' ' + u[1];
    }
    function microImgSrc(card, m, size) {
        return '/samples_micro_image.php?p=' + encodeURIComponent(card.project_pkey) + '&id=' + encodeURIComponent(m.id) + '&s=' + size;
    }
    function fillMicroCard(el, link, card) {
        function part(name) { return el.querySelector('[data-mc="' + name + '"]'); }
        if (!card) {
            part('counts').innerHTML = '<span class="sd-fc-note">More about this project could not be loaded.</span>';
            return;
        }
        var ins = card.instruments || [];
        var ih = '';
        if (ins.length === 1) {
            ih += field('Instrument', ins[0].instrument) + field('Lab', ins[0].lab);
        } else if (ins.length > 1) {
            var seen = {}, list = [];
            ins.forEach(function(x) { var t = x.instrument || x.lab; if (t && !seen[t]) { seen[t] = 1; list.push(t); } });
            ih += field('Instruments', list.slice(0, 4).join('; ') + (list.length > 4 ? '; and ' + (list.length - 4) + ' more' : ''));
        }
        part('instruments').innerHTML = ih;

        var c = card.counts;
        part('counts').innerHTML = '<div class="sd-fc-counts">'
            + countHtml(c.micrographs, 'micrograph', 'micrographs')
            + countHtml(c.spots, 'annotated spot', 'annotated spots')
            + countHtml(c.files, 'attached file', 'attached files')
            + '</div>';
        if (card.has_pdf) {
            part('pdf').innerHTML = '<a class="sd-view-btn-alt" href="/download_micro_pdf?project_id=' + encodeURIComponent(card.project_pkey) + '">Download PDF</a>';
        }

        var ms = card.micrographs || [];
        if (!ms.length) return;
        var kids = {};
        ms.forEach(function(m) { if (m.parent) (kids[m.parent.id] = kids[m.parent.id] || []).push(m.name || 'Unnamed'); });
        var h = '<div class="sd-fc-photos"><div class="sd-fc-sub">'
            + 'Micrographs</div><div class="sd-fc-thumbs">';
        ms.forEach(function(m, i) {
            var name = m.name || 'Micrograph ' + (i + 1);
            var line2 = m.parent ? 'inside ' + (m.parent.name || 'another micrograph')
                      : (m.width && m.height ? m.width + ' × ' + m.height + ' px' : '');
            h += '<button type="button" class="sd-fc-thumb" data-i="' + i + '"' + (i >= FC_THUMBS_SHOWN ? ' hidden' : '') + '>'
                + (m.has_image ? '<img loading="lazy" alt="" src="' + escapeHtml(microImgSrc(card, m, 't')) + '">'
                               : '<span class="sd-fc-thumb-none">No picture on the server</span>')
                + '<span class="sd-fc-thumb-cap">' + escapeHtml(name)
                + (m.image_type ? '<small>' + escapeHtml(m.image_type) + '</small>' : '')
                + (line2 ? '<small>' + escapeHtml(line2) + '</small>' : '')
                + '</span></button>';
        });
        h += '</div>';
        if (ms.length > FC_THUMBS_SHOWN) h += '<button type="button" class="sd-fc-more">Show all ' + ms.length + ' micrographs</button>';
        if (c.micrographs > ms.length) h += '<div class="sd-fc-note">The first ' + ms.length + ' of ' + c.micrographs + ' are listed here. StraboMicro has them all.</div>';
        h += '</div>';
        var $box = part('micrographs');
        $box.innerHTML = h;
        var items = ms.map(function(m, i) {
            var rows = [];
            if (m.image_type) rows.push(['Image type', m.image_type]);
            if (m.width && m.height) rows.push(['Size', m.width + ' × ' + m.height + ' px']);
            if (m.px_per_cm && m.width) rows.push(['Width of view', fmtLength(m.width / m.px_per_cm)]);
            var sits = [];
            if (m.parent) sits.push('Inside ' + (m.parent.name || 'another micrograph'));
            if (kids[m.id]) sits.push('Contains ' + kids[m.id].join(', '));
            if (sits.length) rows.push(['Where it sits', sits.join(' · ')]);
            rows.push(['Annotated spots', String(m.spots)]);
            if (m.instrument) rows.push(['Instrument', m.instrument]);
            if (m.detectors && m.detectors.length) rows.push(['Detectors', m.detectors.join(', ')]);
            if (m.lab) rows.push(['Lab', m.lab]);
            if (link.project_name) rows.push(['Project', link.project_name + (link.dataset_name ? ' · ' + link.dataset_name : '')]);
            return {
                src: m.has_image ? microImgSrc(card, m, 'f') : null,
                title: m.name || 'Micrograph ' + (i + 1),
                subtitle: 'Micrograph of sample ' + (sample.name || sample.id),
                rows: rows,
                openHref: link.view_href,
                openText: 'Open this project in StraboMicro'
            };
        });
        wireThumbs($box, items);
    }
    // Thumbnail strip behaviour shared by photos and micrographs.
    function wireThumbs($box, items) {
        var more = $box.querySelector('.sd-fc-more');
        if (more) more.addEventListener('click', function() {
            Array.prototype.forEach.call($box.querySelectorAll('.sd-fc-thumb[hidden]'), function(b) { b.hidden = false; });
            more.parentNode.removeChild(more);
        });
        Array.prototype.forEach.call($box.querySelectorAll('.sd-fc-thumb'), function(b) {
            b.addEventListener('click', function() { openImageViewer(items, parseInt(b.getAttribute('data-i'), 10), b); });
        });
    }
    function loadMicroCards() {
        var els = $cards.querySelectorAll('.sd-mc');
        if (!els.length) return;
        function fillAll(cards) {
            Array.prototype.forEach.call(els, function(el) {
                var key = el.getAttribute('data-mc-key');
                var link = null;
                links.forEach(function(l) { if (l.subsystem === 'micro' && fieldCardKey(l) === key) link = l; });
                fillMicroCard(el, link, cards && cards[key] ? cards[key] : null);
            });
        }
        fetch('/samples_micro_card.php?owner=' + encodeURIComponent(sample.userpkey) + '&id=' + encodeURIComponent(sample.id),
              {credentials: 'same-origin', headers: {'Accept': 'application/json'}})
            .then(function(r) { return r.ok ? r.json() : null; })
            .then(function(j) { fillAll(j && j.ok ? j.cards : null); })
            .catch(function() { fillAll(null); });
    }

    // ---- StraboExperimental card (2026-11-29): the experiment run on the sample ----
    // Same pattern again; details from /samples_exp_card.php, pictures through
    // /samples_exp_image.php (the experiment's public / owner rule).
    var XC_FILES_SHOWN = 6;
    function renderExpCard(link, subData, viewBtnHtml) {
        var fieldsHtml = '';
        if (link.project_name)  fieldsHtml += field('Project',    link.project_name);
        if (link.experiment_id) fieldsHtml += field('Experiment', link.experiment_id);
        fieldsHtml += '<span data-xc="fields"></span>';
        var subMaterial = subData.material_type || subData.materialtype;
        if (subMaterial && subMaterial !== sample.display_sample_type) fieldsHtml += field('Material Type', vocabLabel('material', subMaterial));
        return ''
            + '<div class="sd-link-card sd-xc" data-subsystem="experimental" data-xc-key="' + escapeHtml(fieldCardKey(link)) + '">'
            +   '<div class="sd-link-card-head">'
            +     subsystemIcon('experimental')
            +     '<span>StraboExperimental <span class="sd-card-what">&middot; Experiment on this sample &middot; Last Updated ' + escapeHtml(fmtDate(link.modified_at)) + '</span></span>'
            +     viewBtnHtml
            +   '</div>'
            +   '<div class="sd-link-fields">' + fieldsHtml + '</div>'
            +   '<div data-xc="counts"><span class="sd-fc-note">Loading the experiment&hellip;</span></div>'
            +   '<div class="sd-xc-cols"><div class="sd-xc-col" data-xc="conditions"></div><div class="sd-xc-col" data-xc="files"></div></div>'
            +   '<div data-xc="pictures"></div>'
            + '</div>';
    }
    // A plain YYYY-MM-DD date, said in the reader's own format (no time zone shift).
    function fmtDay(ymd) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ymd || '');
        if (!m) return ymd || '';
        return new Date(+m[1], +m[2] - 1, +m[3]).toLocaleDateString(undefined, {year: 'numeric', month: 'short', day: 'numeric'});
    }
    function fillExpCard(el, link, card) {
        function part(name) { return el.querySelector('[data-xc="' + name + '"]'); }
        if (!card) {
            part('counts').innerHTML = '<span class="sd-fc-note">More about this experiment could not be loaded.</span>';
            return;
        }
        var fh = field('Facility', card.facility) + field('Apparatus', card.apparatus) + field('Test', card.test);
        if (card.start_date) {
            fh += field('Run on', fmtDay(card.start_date) + (card.end_date && card.end_date !== card.start_date ? ' to ' + fmtDay(card.end_date) : ''));
        }
        part('fields').innerHTML = fh;

        var c = card.counts;
        part('counts').innerHTML = '<div class="sd-fc-counts">'
            + countHtml(c.steps, 'protocol step', 'protocol steps')
            + countHtml(c.data_files, 'data file', 'data files')
            + countHtml(c.documents, 'document', 'documents')
            + '</div>';

        if (card.conditions.length) {
            var ch = '<div class="sd-fc-sub">Conditions</div>';
            card.conditions.forEach(function(k) {
                ch += '<div class="sd-xc-row"><span>' + escapeHtml(k.control) + '</span><span class="sd-xc-val">' + escapeHtml(k.value) + '</span></div>';
            });
            if (card.condition_count > card.conditions.length) {
                ch += '<div class="sd-fc-note" style="margin-top:0.5em">and ' + (card.condition_count - card.conditions.length) + ' more in StraboExperimental</div>';
            }
            part('conditions').innerHTML = ch;
        }

        var files = card.files || [];
        if (files.length) {
            var total = c.data_files + c.documents;
            var fl = '<div class="sd-fc-sub">Files</div>';
            files.slice(0, XC_FILES_SHOWN).forEach(function(f) {
                var kind = f.group === 'Data' ? (f.kind && f.kind !== 'Data' ? 'Data, ' + f.kind.toLowerCase() : 'Data') : f.group;
                fl += '<div class="sd-xc-row"><span>' + escapeHtml(f.name) + '<small>' + escapeHtml(kind) + '</small></span>'
                    + (f.href ? '<a target="_blank" rel="noopener" href="' + escapeHtml(f.href) + '">Open</a>' : '<span class="sd-xc-val"></span>')
                    + '</div>';
            });
            if (total > XC_FILES_SHOWN) {
                fl += '<div class="sd-fc-note" style="margin-top:0.5em">and ' + (total - XC_FILES_SHOWN) + ' more in StraboExperimental</div>';
            }
            part('files').innerHTML = fl;
        }

        var pics = files.filter(function(f) { return f.is_image && f.uuid; });
        if (pics.length) {
            var src = function(f, size) {
                return '/samples_exp_image.php?e=' + encodeURIComponent(card.experiment_pkey) + '&f=' + encodeURIComponent(f.uuid) + '&s=' + size;
            };
            var h = '<div class="sd-fc-photos"><div class="sd-fc-sub">Pictures</div><div class="sd-fc-thumbs">';
            pics.forEach(function(f, i) {
                h += '<button type="button" class="sd-fc-thumb" data-i="' + i + '"' + (i >= FC_THUMBS_SHOWN ? ' hidden' : '') + '>'
                    + '<img loading="lazy" alt="" src="' + escapeHtml(src(f, 't')) + '">'
                    + '<span class="sd-fc-thumb-cap">' + escapeHtml(f.name) + '<small>' + escapeHtml(f.group === 'Data' ? 'Data picture' : f.group) + '</small></span></button>';
            });
            h += '</div>';
            if (pics.length > FC_THUMBS_SHOWN) h += '<button type="button" class="sd-fc-more">Show all ' + pics.length + ' pictures</button>';
            h += '</div>';
            var $box = part('pictures');
            $box.innerHTML = h;
            wireThumbs($box, pics.map(function(f) {
                var rows = [['Kind', f.group === 'Data' ? 'Data picture' : f.group]];
                if (f.description) rows.push(['Description', f.description]);
                if (f.rating)      rows.push(['Rating', f.rating]);
                if (f.filename)    rows.push(['File', f.filename]);
                if (link.experiment_id) rows.push(['Experiment', link.experiment_id]);
                if (link.project_name)  rows.push(['Project', link.project_name]);
                return {
                    src: src(f, 'f'),
                    title: f.name,
                    subtitle: 'StraboExperimental picture, sample ' + (sample.name || sample.id),
                    rows: rows,
                    openHref: link.view_href,
                    openText: 'Open this experiment in StraboExperimental'
                };
            }));
        }
    }
    function loadExpCards() {
        var els = $cards.querySelectorAll('.sd-xc');
        if (!els.length) return;
        function fillAll(cards) {
            Array.prototype.forEach.call(els, function(el) {
                var key = el.getAttribute('data-xc-key');
                var link = null;
                links.forEach(function(l) { if (l.subsystem === 'experimental' && fieldCardKey(l) === key) link = l; });
                fillExpCard(el, link, cards && cards[key] ? cards[key] : null);
            });
        }
        fetch('/samples_exp_card.php?owner=' + encodeURIComponent(sample.userpkey) + '&id=' + encodeURIComponent(sample.id),
              {credentials: 'same-origin', headers: {'Accept': 'application/json'}})
            .then(function(r) { return r.ok ? r.json() : null; })
            .then(function(j) { fillAll(j && j.ok ? j.cards : null); })
            .catch(function() { fillAll(null); });
    }

    // ---- Larger image view: the picture, with its details beside it ----
    // items: [{src, title, subtitle, rows: [[label, value]], openHref, openText}]
    var iv = null;
    function buildImageViewer() {
        var o = document.createElement('div');
        o.className = 'sd-iv-overlay';
        o.hidden = true;
        var arrow = function(d) { return '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="' + d + '"></path></svg>'; };
        o.innerHTML = ''
            + '<div class="sd-iv" role="dialog" aria-modal="true" aria-labelledby="sd-iv-title">'
            +   '<div class="sd-iv-stage">'
            +     '<img id="sd-iv-img" alt="">'
            +     '<span class="sd-iv-none" id="sd-iv-none" hidden>The picture is not on the server.</span>'
            +     '<button type="button" class="sd-iv-nav sd-iv-prev" aria-label="Previous image">' + arrow('M15 5 L8 12 L15 19') + '</button>'
            +     '<button type="button" class="sd-iv-nav sd-iv-next" aria-label="Next image">' + arrow('M9 5 L16 12 L9 19') + '</button>'
            +     '<span class="sd-iv-count" id="sd-iv-count"></span>'
            +   '</div>'
            +   '<div class="sd-iv-side">'
            +     '<div class="sd-iv-top"><div><h2 class="sd-iv-title" id="sd-iv-title"></h2><p class="sd-iv-subtitle" id="sd-iv-subtitle"></p></div>'
            +       '<button type="button" class="sd-iv-close" aria-label="Close">' + arrow('M6 6 L18 18 M18 6 L6 18') + '</button></div>'
            +     '<div id="sd-iv-rows"></div>'
            +     '<a class="sd-iv-open" id="sd-iv-open" target="_blank" rel="noopener" href="#"></a>'
            +   '</div>'
            + '</div>';
        document.body.appendChild(o);
        iv = {el: o, items: [], i: 0, opener: null, overflow: ''};
        o.querySelector('.sd-iv-prev').addEventListener('click', function() { stepImageViewer(-1); });
        o.querySelector('.sd-iv-next').addEventListener('click', function() { stepImageViewer(1); });
        o.querySelector('.sd-iv-close').addEventListener('click', closeImageViewer);
        o.addEventListener('click', function(e) { if (e.target === o) closeImageViewer(); });
        document.addEventListener('keydown', function(e) {
            if (!iv || iv.el.hidden) return;
            if (e.key === 'Escape') { e.preventDefault(); closeImageViewer(); }
            else if (e.key === 'ArrowLeft')  { e.preventDefault(); stepImageViewer(-1); }
            else if (e.key === 'ArrowRight') { e.preventDefault(); stepImageViewer(1); }
            else if (e.key === 'Tab') {
                // keep the keyboard inside the dialog
                var f = Array.prototype.filter.call(iv.el.querySelectorAll('button, a[href]'), function(n) { return !n.hidden && n.offsetParent !== null; });
                if (!f.length) return;
                var first = f[0], last = f[f.length - 1];
                if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
            }
        });
    }
    function showImageViewerItem() {
        var it = iv.items[iv.i], el = iv.el;
        var img = el.querySelector('#sd-iv-img');
        if (it.src) { img.src = it.src; img.style.display = ''; }
        else { img.removeAttribute('src'); img.style.display = 'none'; }
        el.querySelector('#sd-iv-none').hidden = !!it.src;
        img.alt = it.title || 'Image';
        el.querySelector('#sd-iv-title').textContent = it.title || 'Image';
        el.querySelector('#sd-iv-subtitle').textContent = it.subtitle || '';
        el.querySelector('#sd-iv-rows').innerHTML = (it.rows || []).map(function(r) {
            return '<div style="margin-bottom:0.8em"><span class="sd-iv-k">' + escapeHtml(r[0]) + '</span><p class="sd-iv-v">' + escapeHtml(r[1]) + '</p></div>';
        }).join('');
        var open = el.querySelector('#sd-iv-open');
        if (it.openHref) { open.href = it.openHref; open.textContent = it.openText || 'Open'; open.style.display = ''; }
        else open.style.display = 'none';
        var many = iv.items.length > 1;
        el.querySelector('.sd-iv-prev').hidden = !many;
        el.querySelector('.sd-iv-next').hidden = !many;
        el.querySelector('#sd-iv-count').textContent = many ? (iv.i + 1) + ' of ' + iv.items.length : '';
    }
    function stepImageViewer(d) {
        if (iv.items.length < 2) return;
        iv.i = (iv.i + d + iv.items.length) % iv.items.length;
        showImageViewerItem();
    }
    function openImageViewer(items, index, opener) {
        if (!items || !items.length) return;
        if (!iv) buildImageViewer();
        iv.items = items;
        iv.i = Math.max(0, Math.min(items.length - 1, index || 0));
        iv.opener = opener || null;
        iv.overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        showImageViewerItem();
        iv.el.hidden = false;
        iv.el.querySelector('.sd-iv-close').focus();
    }
    function closeImageViewer() {
        if (!iv || iv.el.hidden) return;
        iv.el.hidden = true;
        iv.el.querySelector('#sd-iv-img').removeAttribute('src');
        document.body.style.overflow = iv.overflow;
        if (iv.opener && iv.opener.focus) iv.opener.focus();
    }

    var $cardsEmpty = document.createElement('div');
    function applyFilter(type) {
        $tabs.forEach(function(b) { b.classList.toggle('active', b.getAttribute('data-type') === type); });
        Array.prototype.forEach.call($cards.querySelectorAll('.sd-link-card'), function(c) {
            c.style.display = (type === 'all' || c.getAttribute('data-subsystem') === type) ? '' : 'none';
        });
        $cardsEmpty.innerHTML = emptyCardsHtml(type);
        // A map that was hidden has to measure itself again.
        fieldMaps.forEach(function(m) { m.updateSize(); });
    }
    $tabs.forEach(function(b) {
        b.addEventListener('click', function() { applyFilter(b.getAttribute('data-type')); });
    });
    $cards.innerHTML = renderCards();
    $cards.parentNode.insertBefore($cardsEmpty, $cards.nextSibling);
    applyFilter('all');
    loadFieldCards();
    loadMicroCards();
    loadExpCards();

    // ---- Collaborator-management modal ----
    var $cmModal     = document.getElementById('cm-modal-overlay');
    var $cmClose     = document.getElementById('cm-modal-close');
    var $cmList      = document.getElementById('cm-list');
    var $cmInviteBtn = document.getElementById('cm-invite-btn');
    var $cmEmails    = document.getElementById('cm-invite-emails');
    var $cmLevel     = document.getElementById('cm-invite-level');
    var $cmResults   = document.getElementById('cm-invite-results');
    var $cmError     = document.getElementById('cm-modal-error');
    var cmEscHandler = null;

    function openCollabModal() {
        $cmModal.hidden = false;
        document.body.style.overflow = 'hidden';
        cmEscHandler = function(e) { if (e.key === 'Escape') closeCollabModal(); };
        document.addEventListener('keydown', cmEscHandler);
        fetchAndRenderCollaborators();
    }
    function closeCollabModal() {
        $cmModal.hidden = true;
        document.body.style.overflow = '';
        $cmList.innerHTML = '<div class="cm-loading">Loading&hellip;</div>';
        $cmEmails.value = '';
        $cmLevel.value = 'edit';
        $cmResults.hidden = true;
        $cmResults.innerHTML = '';
        $cmError.hidden = true;
        $cmError.textContent = '';
        $cmInviteBtn.disabled = false;
        $cmInviteBtn.textContent = 'Send Invites';
        if (cmEscHandler) {
            document.removeEventListener('keydown', cmEscHandler);
            cmEscHandler = null;
        }
    }
    $cmModal.addEventListener('click', function(e) {
        if (e.target === $cmModal) closeCollabModal();
    });
    $cmClose.addEventListener('click', closeCollabModal);

    function postCollab(payload) {
        return fetch('/samples_collab.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(payload),
        }).then(function(r) {
            return r.json().then(
                function(j) { return {status: r.status, body: j}; },
                function()  { return {status: r.status, body: null}; }
            );
        });
    }

    function fetchAndRenderCollaborators() {
        postCollab({
            sample_id:  sample.id,
            owner_pkey: owner.pkey,
            action:     'list',
        }).then(function(res) {
            if (!res.body || !res.body.ok) {
                var err = res.body && res.body.error ? res.body.error : 'unknown';
                $cmList.innerHTML = '<div class="cm-empty">Could not load collaborators (' + escapeHtml(err) + ').</div>';
                return;
            }
            renderCollaboratorList(res.body.collaborators || []);
        }).catch(function() {
            $cmList.innerHTML = '<div class="cm-empty">Network error loading collaborators.</div>';
        });
    }

    function renderCollaboratorList(rows) {
        if (!rows.length) {
            $cmList.innerHTML = '<div class="cm-empty">No collaborators yet. Invite someone below.</div>';
            return;
        }
        $cmList.innerHTML = rows.map(function(r) {
            var statusClass = r.accepted ? 'accepted' : 'pending';
            var statusText  = r.accepted ? 'Accepted'  : 'Pending';
            return ''
                + '<div class="cm-row" data-pkey="' + r.collaborator_pkey + '">'
                +   '<div class="cm-avatar">' + escapeHtml(r.initials || '?') + '</div>'
                +   '<div class="cm-row-meta">'
                +     '<div class="cm-row-name">' + escapeHtml(r.name || '(unknown)')
                +       '<span class="cm-status-badge ' + statusClass + '">' + statusText + '</span>'
                +     '</div>'
                +     '<div class="cm-row-email">' + escapeHtml(r.email || '') + '</div>'
                +   '</div>'
                +   '<select class="cm-row-level" data-pkey="' + r.collaborator_pkey + '">'
                +     '<option value="edit"'     + (r.permission_level === 'edit'     ? ' selected' : '') + '>Edit</option>'
                +     '<option value="readonly"' + (r.permission_level === 'readonly' ? ' selected' : '') + '>Read-only</option>'
                +   '</select>'
                +   '<button type="button" class="cm-row-remove" data-pkey="' + r.collaborator_pkey + '" aria-label="Remove" title="Remove">&times;</button>'
                + '</div>';
        }).join('');
    }

    $cmList.addEventListener('change', function(e) {
        if (!e.target.classList || !e.target.classList.contains('cm-row-level')) return;
        var pkey = parseInt(e.target.getAttribute('data-pkey'), 10);
        var level = e.target.value;
        e.target.disabled = true;
        postCollab({
            sample_id:         sample.id,
            owner_pkey:        owner.pkey,
            action:            'update_level',
            collaborator_pkey: pkey,
            permission_level:  level,
        }).then(function(res) {
            e.target.disabled = false;
            if (!res.body || !res.body.ok) {
                var err = res.body && res.body.error ? res.body.error : 'unknown';
                $cmError.textContent = 'Could not change permission level (' + err + ').';
                $cmError.hidden = false;
                fetchAndRenderCollaborators();  // revert visually by reload
            } else {
                $cmError.hidden = true;
            }
        }).catch(function() {
            e.target.disabled = false;
            $cmError.textContent = 'Network error changing permission level.';
            $cmError.hidden = false;
        });
    });

    $cmList.addEventListener('click', function(e) {
        if (!e.target.classList || !e.target.classList.contains('cm-row-remove')) return;
        var pkey = parseInt(e.target.getAttribute('data-pkey'), 10);
        var row  = e.target.closest('.cm-row');
        var name = row && row.querySelector('.cm-row-name')
                   ? row.querySelector('.cm-row-name').textContent.replace(/(Accepted|Pending)\s*$/, '').trim()
                   : 'this collaborator';
        if (!confirm('Remove ' + name + '?')) return;
        e.target.disabled = true;
        postCollab({
            sample_id:         sample.id,
            owner_pkey:        owner.pkey,
            action:            'remove',
            collaborator_pkey: pkey,
        }).then(function(res) {
            if (res.body && res.body.ok) {
                $cmError.hidden = true;
                fetchAndRenderCollaborators();
            } else {
                e.target.disabled = false;
                var err = res.body && res.body.error ? res.body.error : 'unknown';
                $cmError.textContent = 'Could not remove (' + err + ').';
                $cmError.hidden = false;
            }
        }).catch(function() {
            e.target.disabled = false;
            $cmError.textContent = 'Network error removing collaborator.';
            $cmError.hidden = false;
        });
    });

    $cmInviteBtn.addEventListener('click', function() {
        $cmError.hidden = true;
        $cmResults.hidden = true;
        $cmResults.innerHTML = '';
        var raw = $cmEmails.value;
        // Allow any whitespace, comma, or semicolon as separators.
        var emails = raw.split(/[\s,;]+/).filter(function(e) { return e.length > 0; });
        if (!emails.length) {
            $cmError.textContent = 'Please enter at least one email address.';
            $cmError.hidden = false;
            return;
        }
        $cmInviteBtn.disabled = true;
        $cmInviteBtn.textContent = 'Sending\u2026';
        postCollab({
            sample_id:        sample.id,
            owner_pkey:       owner.pkey,
            action:           'invite',
            emails:           emails,
            permission_level: $cmLevel.value,
        }).then(function(res) {
            $cmInviteBtn.disabled = false;
            $cmInviteBtn.textContent = 'Send Invites';
            if (!res.body || !res.body.ok) {
                var err = res.body && res.body.error ? res.body.error : 'unknown';
                $cmError.textContent = 'Invite failed (' + err + ').';
                $cmError.hidden = false;
                return;
            }
            var statusMsg = {
                invited:        'Invited',
                re_enabled:     'Re-invited (was previously removed)',
                already_active: 'Already a collaborator',
                unknown:        'No StraboSpot user with this email',
                is_owner:       'Cannot invite the owner',
            };
            $cmResults.innerHTML = (res.body.results || []).map(function(r) {
                var label = statusMsg[r.status] || r.status;
                if (r.emailed === true)  label += ' (email sent)';
                if (r.emailed === false) label += ' (email could not be sent; let them know to check My Samples)';
                return '<div class="cm-invite-result ' + escapeHtml(r.status) + '"><strong>'
                     + escapeHtml(r.email) + '</strong>: ' + escapeHtml(label) + '</div>';
            }).join('');
            $cmResults.hidden = false;
            $cmEmails.value = '';
            fetchAndRenderCollaborators();  // refresh roster
        }).catch(function() {
            $cmInviteBtn.disabled = false;
            $cmInviteBtn.textContent = 'Send Invites';
            $cmError.textContent = 'Network error sending invites.';
            $cmError.hidden = false;
        });
    });

    // ---- Changelog viewer modal ----
    // Pulls /samples_changelog.php with action=list, render distinct shapes
    // per change_type. Pagination is a "Load more" button that grows the
    // accumulated list — newest-first ordering is preserved across pages.
    var $clModal    = document.getElementById('cl-modal-overlay');
    var $clClose    = document.getElementById('cl-modal-close');
    var $clList     = document.getElementById('cl-list');
    var $clPager    = document.getElementById('cl-pagination');
    var $clCounter  = document.getElementById('cl-counter');
    var $clMore     = document.getElementById('cl-load-more');
    var $clError    = document.getElementById('cl-modal-error');
    var clEscHandler = null;
    var CL_PAGE_SIZE = 50;
    var clState = { entries: [], total: 0, offset: 0 };

    function openChangelogModal() {
        $clModal.hidden = false;
        document.body.style.overflow = 'hidden';
        clEscHandler = function(e) { if (e.key === 'Escape') closeChangelogModal(); };
        document.addEventListener('keydown', clEscHandler);
        clState = { entries: [], total: 0, offset: 0 };
        $clList.innerHTML = '<div class="cl-loading">Loading&hellip;</div>';
        $clPager.hidden = true;
        $clError.hidden = true;
        fetchChangelogPage();
    }
    function closeChangelogModal() {
        $clModal.hidden = true;
        document.body.style.overflow = '';
        if (clEscHandler) {
            document.removeEventListener('keydown', clEscHandler);
            clEscHandler = null;
        }
    }
    $clModal.addEventListener('click', function(e) {
        if (e.target === $clModal) closeChangelogModal();
    });
    $clClose.addEventListener('click', closeChangelogModal);
    $clMore.addEventListener('click', function() { fetchChangelogPage(); });

    function fetchChangelogPage() {
        $clMore.disabled = true;
        fetch('/samples_changelog.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                action:     'list',
                sample_id:  sample.id,
                owner_pkey: owner.pkey,
                limit:      CL_PAGE_SIZE,
                offset:     clState.offset,
            }),
        }).then(function(r) {
            return r.json().then(
                function(j) { return {status: r.status, body: j}; },
                function()  { return {status: r.status, body: null}; }
            );
        }).then(function(res) {
            $clMore.disabled = false;
            if (!res.body || !res.body.ok) {
                var err = res.body && res.body.error ? res.body.error : 'unknown';
                if (clState.entries.length === 0) {
                    $clList.innerHTML = '<div class="cl-empty">Could not load changelog (' + escapeHtml(err) + ').</div>';
                } else {
                    $clError.textContent = 'Could not load more entries (' + err + ').';
                    $clError.hidden = false;
                }
                return;
            }
            clState.entries = clState.entries.concat(res.body.changelog || []);
            clState.total   = res.body.total || 0;
            clState.offset  = clState.entries.length;
            renderChangelogList();
        }).catch(function() {
            $clMore.disabled = false;
            if (clState.entries.length === 0) {
                $clList.innerHTML = '<div class="cl-empty">Network error loading changelog.</div>';
            } else {
                $clError.textContent = 'Network error loading more entries.';
                $clError.hidden = false;
            }
        });
    }

    function renderChangelogList() {
        if (!clState.entries.length) {
            $clList.innerHTML = '<div class="cl-empty">No history recorded for this sample.</div>';
            $clPager.hidden = true;
            return;
        }
        $clList.innerHTML = clState.entries.map(renderChangelogEntry).join('');
        if (clState.entries.length < clState.total) {
            $clCounter.textContent = 'Showing ' + clState.entries.length + ' of ' + clState.total;
            $clMore.hidden = false;
            $clPager.hidden = false;
        } else {
            $clCounter.textContent = clState.total + ' entr' + (clState.total === 1 ? 'y' : 'ies');
            $clMore.hidden = true;
            $clPager.hidden = false;
        }
    }

    function fmtDateTime(ts) {
        if (!ts) return '';
        var d = parsePgTimestamp(ts);
        if (!d) return ts;
        return d.toLocaleString(undefined, {
            year: 'numeric', month: 'short', day: 'numeric',
            hour: 'numeric', minute: '2-digit',
        });
    }
    function typeBadgeLabel(t) {
        switch (t) {
            case 'create':                  return 'Created';
            case 'update':                  return 'Updated';
            case 'parent_set':              return 'Parent set';
            case 'parent_clear':            return 'Parent cleared';
            case 'composition_change':      return 'Composition';
            case 'parameters_change':       return 'Parameters';
            case 'documents_change':        return 'Documents';
            case 'writeback_translation':   return 'Field writeback';
            default:                         return t;
        }
    }
    function sourceBadgeLabel(s) {
        switch (s) {
            case 'samples_api':   return 'Samples app';
            case 'field':         return 'StraboField';
            case 'micro':         return 'StraboMicro';
            case 'experimental':  return 'StraboExperimental';
            default:               return s;
        }
    }
    function fmtValue(v) {
        if (v === null || v === undefined || v === '') return '(empty)';
        if (typeof v === 'object') return JSON.stringify(v);
        return String(v);
    }

    function renderChangelogEntry(entry) {
        var typeClass = 'cl-type-' + (entry.change_type || '').replace(/[^a-z_]/gi, '_');
        return ''
            + '<div class="cl-row">'
            +   '<div class="cl-avatar" title="' + escapeHtml(entry.actor_name || '') + '">'
            +     escapeHtml(entry.actor_initials || '?')
            +   '</div>'
            +   '<div class="cl-row-meta">'
            +     '<div class="cl-row-head">'
            +       '<span class="cl-actor">' + escapeHtml(entry.actor_name || '(unknown)') + '</span>'
            +       '<span class="cl-type ' + typeClass + '">' + escapeHtml(typeBadgeLabel(entry.change_type)) + '</span>'
            +       (entry.source_subsystem ? '<span class="cl-source">' + escapeHtml(sourceBadgeLabel(entry.source_subsystem)) + '</span>' : '')
            +       '<span class="cl-time">' + escapeHtml(fmtDateTime(entry.changed_at)) + '</span>'
            +     '</div>'
            +     '<div class="cl-row-body">' + renderEntryBody(entry) + '</div>'
            +   '</div>'
            + '</div>';
    }

    function renderEntryBody(entry) {
        var c = entry.changes || {};
        switch (entry.change_type) {
            case 'create':
                return renderCreateBody(c, entry);
            case 'update':
                return renderUpdateBody(c, entry);
            case 'parent_set':
                return renderParentBody(c, /*cleared*/false);
            case 'parent_clear':
                return renderParentBody(c, /*cleared*/true);
            case 'composition_change':
                return renderCountChangeBody(c, 'composition');
            case 'parameters_change':
                return renderCountChangeBody(c, 'parameters');
            case 'documents_change':
                return renderCountChangeBody(c, 'documents');
            case 'writeback_translation':
                return renderWritebackBody(c);
            default:
                return renderFallbackBody(c);
        }
    }

    // create has two shapes — modal {created: {...spine fields...}} vs.
    // upload {source, spine_written}. Render both clearly.
    function renderCreateBody(c, entry) {
        if (c && c.source) {
            var subsystemLabel =
                  c.source === 'field'        ? 'StraboField'
                : c.source === 'micro'        ? 'StraboMicro'
                : c.source === 'experimental' ? 'StraboExperimental'
                : c.source;
            var spineNote = c.spine_written
                ? ' Spine fields populated from this source.'
                : ' Spine fields preserved from a higher-priority source.';
            return '<div class="cl-summary">Sample created via ' + escapeHtml(subsystemLabel) + ' upload.'
                 + escapeHtml(spineNote) + '</div>';
        }
        // Modal-created sample. The 'created' payload is the initial spine
        // dict — surface the few keys the user cares about.
        var initial = c && c.created ? c.created : {};
        var keys = Object.keys(initial);
        if (!keys.length) {
            return '<div class="cl-summary">Sample created.</div>';
        }
        var items = keys.map(function(k) {
            return ''
                + '<li class="cl-diff-row">'
                +   '<span class="cl-diff-field">' + escapeHtml(k) + '</span>'
                +   '<span class="cl-diff-arrow">=</span>'
                +   '<span class="cl-diff-new">' + escapeHtml(fmtValue(initial[k])) + '</span>'
                + '</li>';
        }).join('');
        return '<div class="cl-summary">Sample created.</div>'
             + '<ul class="cl-diff-list">' + items + '</ul>';
    }

    // update has two shapes:
    //   modal:  {fieldA: {old, new}, fieldB: {updated: true}}
    //   upload: {source, spine_written, *_data: {updated: true}, spine_diff?: {field: {old, new}}}
    // The spine_diff under upload-updates is exactly the same shape as the
    // modal's per-field diff, so we render both with the same row.
    function renderUpdateBody(c, entry) {
        c = c || {};
        var html = '';
        var diffEntries = [];

        if (c.source) {
            // Upload update — surface source + spine_diff (if present).
            var subsystemLabel =
                  c.source === 'field'        ? 'StraboField'
                : c.source === 'micro'        ? 'StraboMicro'
                : c.source === 'experimental' ? 'StraboExperimental'
                : c.source;
            var summary = 'Updated via ' + subsystemLabel + ' upload.';
            if (!c.spine_written) summary += ' Spine fields skipped (higher-priority source already wrote them).';
            html += '<div class="cl-summary">' + escapeHtml(summary) + '</div>';
            if (c.spine_diff && typeof c.spine_diff === 'object') {
                Object.keys(c.spine_diff).forEach(function(k) {
                    diffEntries.push([k, c.spine_diff[k]]);
                });
            }
        } else {
            // Modal update — top-level keys are the diff.
            Object.keys(c).forEach(function(k) {
                diffEntries.push([k, c[k]]);
            });
        }

        if (!diffEntries.length) {
            if (!html) html = '<div class="cl-diff-noop">No spine fields changed.</div>';
            return html;
        }

        html += '<ul class="cl-diff-list">';
        diffEntries.forEach(function(pair) {
            var field = pair[0], delta = pair[1] || {};
            if (delta.updated === true) {
                html += ''
                    + '<li class="cl-diff-row">'
                    +   '<span class="cl-diff-field">' + escapeHtml(field) + '</span>'
                    +   '<span class="cl-diff-noop">(JSONB updated)</span>'
                    + '</li>';
            } else {
                html += ''
                    + '<li class="cl-diff-row">'
                    +   '<span class="cl-diff-field">' + escapeHtml(field) + '</span>'
                    +   '<span class="cl-diff-old">' + escapeHtml(fmtValue(delta.old)) + '</span>'
                    +   '<span class="cl-diff-arrow">→</span>'
                    +   '<span class="cl-diff-new">' + escapeHtml(fmtValue(delta.new)) + '</span>'
                    + '</li>';
            }
        });
        html += '</ul>';
        return html;
    }

    function renderParentBody(c, cleared) {
        var p = (c && c.parent) || {};
        var oldId = p.old && p.old.parent_sample_id ? p.old.parent_sample_id : null;
        var newId = p.new && p.new.parent_sample_id ? p.new.parent_sample_id : null;
        if (cleared) {
            return '<div class="cl-summary">Parent link cleared'
                 + (oldId ? ' (was <code>' + escapeHtml(oldId) + '</code>)' : '')
                 + '.</div>';
        }
        if (oldId && newId) {
            return ''
                + '<div class="cl-summary">Parent changed.</div>'
                + '<ul class="cl-diff-list"><li class="cl-diff-row">'
                +   '<span class="cl-diff-field">parent</span>'
                +   '<span class="cl-diff-old">' + escapeHtml(oldId) + '</span>'
                +   '<span class="cl-diff-arrow">→</span>'
                +   '<span class="cl-diff-new">' + escapeHtml(newId) + '</span>'
                + '</li></ul>';
        }
        return '<div class="cl-summary">Parent set to <code>' + escapeHtml(newId || '?') + '</code>.</div>';
    }

    function renderCountChangeBody(c, key) {
        var delta = (c && c[key]) || {};
        var oldN = delta.old_count === undefined ? '?' : delta.old_count;
        var newN = delta.new_count === undefined ? '?' : delta.new_count;
        var label = key.charAt(0).toUpperCase() + key.slice(1);
        return '<div class="cl-summary">'
             + escapeHtml(label) + ' replaced: '
             + '<span class="cl-diff-old">' + oldN + ' entr' + (oldN === 1 ? 'y' : 'ies') + '</span>'
             + ' <span class="cl-diff-arrow">→</span> '
             + '<span class="cl-diff-new">' + newN + ' entr' + (newN === 1 ? 'y' : 'ies') + '</span>'
             + '.</div>';
    }

    // writeback_translation has two payload variants from
    // StraboSamplesService::writeBackFieldSpot:
    //   {notes: [...]}                                  — mixed push + skips
    //   {skipped_only: true, notes: [...]}              — all-skipped, nothing pushed
    // Each note is either translated ({spine_column, field_key, original, translated})
    // or skipped ({spine_column, field_key, skipped, reason}).
    function renderWritebackBody(c) {
        c = c || {};
        var notes = Array.isArray(c.notes) ? c.notes : [];
        var summary = c.skipped_only
            ? 'Spine edits could not be written back to StraboField — no representable values.'
            : 'Spine edits translated for StraboField writeback.';
        var html = '<div class="cl-summary">' + escapeHtml(summary) + '</div>';
        if (!notes.length) return html;
        html += notes.map(function(n) {
            if (n.skipped !== undefined) {
                return ''
                    + '<div class="cl-wbnote cl-wbnote-skipped">'
                    +   '<strong>' + escapeHtml(n.spine_column || n.field_key || '?') + '</strong>: skipped '
                    +   '<code>' + escapeHtml(fmtValue(n.skipped)) + '</code>'
                    +   '<span class="cl-wbnote-reason">(' + escapeHtml(n.reason || 'no mapping') + ')</span>'
                    + '</div>';
            }
            return ''
                + '<div class="cl-wbnote cl-wbnote-translated">'
                +   '<strong>' + escapeHtml(n.spine_column || n.field_key || '?') + '</strong>: '
                +   '<code>' + escapeHtml(fmtValue(n.original)) + '</code>'
                +   ' <span class="cl-diff-arrow">→</span> '
                +   '<code>' + escapeHtml(fmtValue(n.translated)) + '</code>'
                + '</div>';
        }).join('');
        return html;
    }

    function renderFallbackBody(c) {
        // Unknown change_type — surface raw JSON so the user/dev can still
        // see something. Cheap defensive default; no need to be pretty.
        if (!c) return '<div class="cl-diff-noop">(no detail)</div>';
        return '<pre style="margin:0;padding:0.4em 0.6em;background:rgba(255,255,255,0.05);border-radius:3px;font-size:0.82em;overflow-x:auto;">'
             + escapeHtml(JSON.stringify(c, null, 2))
             + '</pre>';
    }

    // ---- Edit Metadata modal ----
    // Edits the writable spine fields (name, igsn, description, notes,
    // latitude, longitude, display_sample_type, display_sample_purpose)
    // plus the parent link. Spine saves through samples_edit.php; the
    // parent goes through samples_parent.php (§8.3 keeps parent a
    // separate sub-resource — the spine proxy strips parent fields).
    // Lat/lng inputs disable when the sample has a Field link — the
    // Spot's geometry is authoritative (§6.1) and the API would 409
    // 'field_link_read_only' on a lat/lng PUT anyway.
    var VOCAB_OTHER_SENTINEL = '__other__';
    var $emModal       = document.getElementById('em-modal-overlay');
    var $emForm        = document.getElementById('em-modal-form');
    var $emClose       = document.getElementById('em-modal-close');
    var $emCancel      = document.getElementById('em-modal-cancel');
    var $emSubmit      = document.getElementById('em-modal-submit');
    var $emError       = document.getElementById('em-modal-error');
    var $emName        = document.getElementById('em-f-name');
    var $emIgsn        = document.getElementById('em-f-igsn');
    var $emType        = document.getElementById('em-f-type');
    var $emTypeOther   = document.getElementById('em-f-type-other');
    var $emPurpose     = document.getElementById('em-f-purpose');
    var $emPurposeOther= document.getElementById('em-f-purpose-other');
    var $emLat         = document.getElementById('em-f-lat');
    var $emLng         = document.getElementById('em-f-lng');
    var $emDesc        = document.getElementById('em-f-desc');
    var $emNotes       = document.getElementById('em-f-notes');
    var $emReadonlyNote= document.getElementById('em-readonly-note');
    var $emLinks       = document.getElementById('em-links');
    var $emLinksAdd    = document.getElementById('em-links-add');
    var EM_LINKS_MAX   = 20;
    var emEscHandler   = null;

    // ---- External links rows ----
    function emAddLinkRow(link, focus) {
        var row = document.createElement('div');
        row.className = 'em-links-row';
        var name = document.createElement('input');
        name.type = 'text'; name.className = 'em-links-name'; name.maxLength = 100; name.autocomplete = 'off';
        name.placeholder = 'Database, e.g. MagIC'; name.setAttribute('list', 'em-links-names');
        name.setAttribute('aria-label', 'Database name');
        name.value = (link && link.name) || '';
        var url = document.createElement('input');
        url.type = 'text'; url.className = 'em-links-url'; url.maxLength = 2000; url.autocomplete = 'off';
        url.inputMode = 'url'; url.spellcheck = false;
        url.placeholder = 'https://'; url.setAttribute('aria-label', 'Web address');
        url.value = (link && link.url) || '';
        var rm = document.createElement('button');
        rm.type = 'button'; rm.className = 'em-links-remove'; rm.innerHTML = '&times;';
        rm.title = 'Remove this link'; rm.setAttribute('aria-label', 'Remove this link');
        rm.addEventListener('click', function() { row.remove(); emLinksSync(); });
        row.appendChild(name); row.appendChild(url); row.appendChild(rm);
        $emLinks.appendChild(row);
        emLinksSync();
        if (focus) name.focus();
    }
    function emLinksSync() {
        $emLinksAdd.hidden = $emLinks.children.length >= EM_LINKS_MAX;
    }
    function emFillLinks(links) {
        $emLinks.innerHTML = '';
        (Array.isArray(links) ? links : []).forEach(function(l) { emAddLinkRow(l, false); });
        emLinksSync();
    }
    // The rows as the list to save, or {error, input} for the first row that cannot be saved.
    function emReadLinks() {
        var out = [];
        var rows = $emLinks.querySelectorAll('.em-links-row');
        for (var i = 0; i < rows.length; i++) {
            var $n = rows[i].querySelector('.em-links-name'), $u = rows[i].querySelector('.em-links-url');
            var n = $n.value.trim(), u = $u.value.trim();
            if (n === '' && u === '') continue;
            if (u === '') return {error: 'Enter the web address for "' + n + '", or remove that link.', input: $u};
            if (!/^https?:\/\/[^\s]+$/i.test(u)) return {error: 'A web address must start with http:// or https://.', input: $u};
            out.push({name: n, url: u});
        }
        return {links: out};
    }
    $emLinksAdd.addEventListener('click', function() { emAddLinkRow(null, true); });

    // ---- Parent picker state ----
    // emParentPending is a three-state flag: undefined = untouched (keep
    // whatever the sample has), null = user removed the parent, object
    // {id, userpkey, name} = user picked a new parent. The original is
    // always read live from family.parent, which refreshFamilyWidget
    // rebinds after every successful set/clear.
    var $emParentInput      = document.getElementById('em-f-parent');
    var $emParentInputClear = document.getElementById('em-parent-input-clear');
    var $emParentResults    = document.getElementById('em-parent-results');
    var $emParentCurrent    = document.getElementById('em-parent-current');
    var $emParentLabel      = document.getElementById('em-parent-current-label');
    var $emParentRemove     = document.getElementById('em-parent-remove');
    var emParentPending     = undefined;
    var emParentCandidates  = null;    // null = not loaded yet this open

    function emOriginalParent() {
        return (family && family.parent) ? family.parent : null;
    }

    function emParentDirty() {
        if (emParentPending === undefined) return false;
        var orig = emOriginalParent();
        if (emParentPending === null) return orig !== null;
        if (!orig || orig.orphaned) return true;
        return !(emParentPending.id === orig.id && emParentPending.userpkey === orig.userpkey);
    }

    // Render the "current/selected parent" line under the search input.
    function emRenderParentLine() {
        var orig = emOriginalParent();
        var eff  = (emParentPending === undefined) ? orig : emParentPending;
        var dirty = emParentDirty();

        $emParentCurrent.classList.remove('pending', 'orphan');
        if (eff === null) {
            if (dirty) {
                // Non-null original explicitly removed.
                $emParentCurrent.classList.add('pending');
                $emParentLabel.textContent = 'Parent will be removed on save';
                $emParentRemove.hidden = true;
                $emParentCurrent.hidden = false;
            } else {
                $emParentCurrent.hidden = true;
            }
            return;
        }
        if (eff.orphaned) {
            $emParentCurrent.classList.add('orphan');
            $emParentLabel.textContent = 'Parent: (inaccessible — owned by another user)';
        } else {
            $emParentLabel.textContent = (dirty ? 'New parent: ' : 'Parent: ') + (eff.name || eff.id);
            if (dirty) $emParentCurrent.classList.add('pending');
        }
        $emParentRemove.hidden = false;
        $emParentCurrent.hidden = false;
    }

    function emResetParentPicker() {
        emParentPending = undefined;
        emParentCandidates = null;
        $emParentInput.value = '';
        $emParentInputClear.hidden = true;
        $emParentResults.hidden = true;
        $emParentResults.innerHTML = '';
        emRenderParentLine();
    }

    // Candidate list loads lazily on modal open — the page itself is
    // public-readable, so the caller's full sample list only ships to
    // users who can actually edit. Refetched each open for freshness.
    function emLoadParentCandidates() {
        fetch('/samples_parent.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'list', sample_id: sample.id, owner_pkey: owner.pkey}),
        }).then(function(r) { return r.json(); }).then(function(j) {
            if (j && j.ok && j.candidates) {
                emParentCandidates = j.candidates;
                // If the user is mid-search, re-run the filter now that
                // data has arrived (replaces the "Loading…" row).
                if (!$emParentResults.hidden) emFilterParentResults();
            }
        }).catch(function() { /* picker degrades to no results; save path still validates */ });
    }

    function emFilterParentResults() {
        var q = $emParentInput.value.trim().toLowerCase();
        if (!q) { $emParentResults.hidden = true; return; }
        if (emParentCandidates === null) {
            $emParentResults.innerHTML = '<div class="em-parent-noresults">Loading&hellip;</div>';
            $emParentResults.hidden = false;
            return;
        }
        var hits = emParentCandidates.filter(function(s) {
            var hay = ((s.name || '') + ' ' + s.id).toLowerCase();
            return hay.indexOf(q) !== -1;
        }).slice(0, 10);
        if (!hits.length) {
            $emParentResults.innerHTML = '<div class="em-parent-noresults">No matches.</div>';
            $emParentResults.hidden = false;
            return;
        }
        $emParentResults.innerHTML = hits.map(function(s) {
            return '<div class="em-parent-hit" data-id="' + escapeHtml(s.id) + '" data-uk="' + s.userpkey + '">'
                 + '<strong>' + escapeHtml(s.name || s.id) + '</strong>'
                 + (s.display_sample_type ? ' <span style="opacity:.7">' + escapeHtml(vocabLabel('material', s.display_sample_type)) + '</span>' : '')
                 + '</div>';
        }).join('');
        $emParentResults.hidden = false;
    }

    $emParentInput.addEventListener('input', function() {
        $emParentInputClear.hidden = !$emParentInput.value;
        emFilterParentResults();
    });
    $emParentInputClear.addEventListener('click', function() {
        $emParentInput.value = '';
        $emParentInputClear.hidden = true;
        $emParentResults.hidden = true;
        $emParentResults.innerHTML = '';
    });
    $emParentResults.addEventListener('click', function(e) {
        var hit = e.target.closest && e.target.closest('[data-id]');
        if (!hit || emParentCandidates === null) return;
        var id = hit.getAttribute('data-id');
        var uk = parseInt(hit.getAttribute('data-uk'), 10);
        var match = emParentCandidates.find(function(s) { return s.id === id && s.userpkey === uk; });
        if (!match) return;
        var orig = emOriginalParent();
        if (orig && !orig.orphaned && orig.id === id && orig.userpkey === uk) {
            emParentPending = undefined;   // re-picking the current parent = no change
        } else {
            emParentPending = {id: id, userpkey: uk, name: match.name || id};
        }
        $emParentInput.value = '';
        $emParentInputClear.hidden = true;
        $emParentResults.hidden = true;
        $emParentResults.innerHTML = '';
        emRenderParentLine();
    });
    $emParentRemove.addEventListener('click', function() {
        emParentPending = (emOriginalParent() === null) ? undefined : null;
        emRenderParentLine();
    });
    // Click outside the picker hides the results dropdown.
    document.addEventListener('click', function(e) {
        if (!$emModal || $emModal.hidden) return;
        if (!$emParentResults.contains(e.target) && e.target !== $emParentInput) {
            $emParentResults.hidden = true;
        }
    });

    // Pre-fill a vocab <select>: try to match an option's value; if no
    // match (i.e., the stored value is free-text), select the Other
    // sentinel and pre-fill the companion text input. Cleanly handles
    // null/empty (no selection, no other-input shown).
    function setVocabValue($sel, $other, current) {
        current = (current === null || current === undefined) ? '' : String(current);
        $sel.value = current;
        // If the assignment didn't take, value will revert (most browsers
        // fall through to the first option, '', when no match exists).
        if (current !== '' && $sel.value !== current) {
            $sel.value = VOCAB_OTHER_SENTINEL;
            $other.value = current;
            $other.hidden = false;
        } else {
            $other.value = '';
            $other.hidden = true;
        }
    }

    function readVocabField($sel, $other) {
        if ($sel.value === VOCAB_OTHER_SENTINEL) return ($other.value || '').trim();
        return $sel.value;
    }

    function bindVocabOther($sel, $other) {
        $sel.addEventListener('change', function() {
            var isOther = $sel.value === VOCAB_OTHER_SENTINEL;
            $other.hidden = !isOther;
            if (isOther) $other.focus();
            else         $other.value = '';
        });
    }
    bindVocabOther($emType,    $emTypeOther);
    bindVocabOther($emPurpose, $emPurposeOther);

    // Same numeric-input constraint as the create modal: type="text" with
    // an oninput filter so what the user sees matches what .value returns
    // (type="number" diverges on Firefox + Safari).
    function emConstrainNumeric(input) {
        input.addEventListener('input', function(e) {
            var v = e.target.value;
            var m = v.match(/^-?\d*\.?\d*/);
            var stripped = m ? m[0] : '';
            if (v !== stripped) {
                e.target.value = stripped;
                try { e.target.setSelectionRange(stripped.length, stripped.length); } catch (_) {}
            }
        });
    }
    emConstrainNumeric($emLat);
    emConstrainNumeric($emLng);

    // ---- "+ New Child Sample" (the Create Sample popup of My Samples, parent = this sample) ----
    (function() {
        var $ncBtn = document.getElementById('sd-newchild-btn');
        var $nc = document.getElementById('nc-modal-overlay');
        if (!$ncBtn || !$nc || !perms.canAddChild) return;
        var $ncForm = document.getElementById('nc-modal-form'), $ncError = document.getElementById('nc-modal-error'), $ncSubmit = document.getElementById('nc-modal-submit');
        var $ncName = document.getElementById('nc-f-name'), $ncLat = document.getElementById('nc-f-lat'), $ncLng = document.getElementById('nc-f-lng');
        var $ncType = document.getElementById('nc-f-type'), $ncTypeOther = document.getElementById('nc-f-type-other');
        var $ncPurpose = document.getElementById('nc-f-purpose'), $ncPurposeOther = document.getElementById('nc-f-purpose-other');
        var ncEsc = null;
        $ncBtn.style.display = 'inline-block';
        bindVocabOther($ncType, $ncTypeOther);
        bindVocabOther($ncPurpose, $ncPurposeOther);
        emConstrainNumeric($ncLat);
        emConstrainNumeric($ncLng);

        function ncFail(msg) { $ncError.textContent = msg; $ncError.hidden = false; }
        function ncOpen() {
            document.getElementById('nc-parent-label').textContent = sample.name || sample.id;
            $nc.hidden = false;
            document.body.style.overflow = 'hidden';
            setTimeout(function() { $ncName.focus(); }, 0);
            ncEsc = function(e) { if (e.key === 'Escape') ncClose(); };
            document.addEventListener('keydown', ncEsc);
        }
        function ncClose() {
            $nc.hidden = true;
            document.body.style.overflow = '';
            $ncForm.reset();
            $ncTypeOther.hidden = true; $ncPurposeOther.hidden = true;
            $ncError.hidden = true; $ncError.textContent = '';
            $ncSubmit.disabled = false; $ncSubmit.textContent = 'Create Sample';
            if (ncEsc) { document.removeEventListener('keydown', ncEsc); ncEsc = null; }
        }
        $ncBtn.addEventListener('click', function(e) { e.preventDefault(); ncOpen(); });
        $nc.addEventListener('click', function(e) { if (e.target === $nc) ncClose(); });
        document.getElementById('nc-modal-close').addEventListener('click', ncClose);
        document.getElementById('nc-modal-cancel').addEventListener('click', ncClose);

        $ncForm.addEventListener('submit', function(e) {
            e.preventDefault();
            $ncError.hidden = true; $ncError.textContent = '';
            var name = $ncName.value.trim();
            if (!name) { ncFail('Sample ID is required.'); $ncName.focus(); return; }
            var body = {name: name, parent_sample_id: sample.id, parent_userpkey: sample.userpkey};
            [['nc-f-igsn', 'igsn'], ['nc-f-desc', 'description'], ['nc-f-notes', 'notes']].forEach(function(pair) {
                var v = document.getElementById(pair[0]).value.trim();
                if (v) body[pair[1]] = v;
            });
            var typeVal = readVocabField($ncType, $ncTypeOther), purposeVal = readVocabField($ncPurpose, $ncPurposeOther);
            if (typeVal)    body.display_sample_type    = typeVal;
            if (purposeVal) body.display_sample_purpose = purposeVal;
            var latRaw = $ncLat.value.trim(), lngRaw = $ncLng.value.trim();
            if (latRaw !== '') {
                var lat = Number(latRaw);
                if (!Number.isFinite(lat) || lat < -90 || lat > 90) { ncFail('Latitude must be a number between -90 and 90.'); return; }
                body.latitude = lat;
            }
            if (lngRaw !== '') {
                var lng = Number(lngRaw);
                if (!Number.isFinite(lng) || lng < -180 || lng > 180) { ncFail('Longitude must be a number between -180 and 180.'); return; }
                body.longitude = lng;
            }
            $ncSubmit.disabled = true; $ncSubmit.textContent = 'Creating…';
            fetch('/samples_create.php', {
                method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body),
            }).then(function(r) {
                return r.json().then(function(j) { return {status: r.status, body: j}; }, function() { return {status: r.status, body: null}; });
            }).then(function(res) {
                if (res.body && res.body.ok && res.body.sample) {
                    // As on My Samples: the new sample opens in a new tab. This page stays, and is read again so
                    // the new child shows in the family diagram.
                    window.open('/samples/' + encodeURIComponent(res.body.sample.userpkey) + '/' + encodeURIComponent(res.body.sample.id), '_blank', 'noopener');
                    ncClose();
                    window.location.reload();
                    return;
                }
                var code = res.body && res.body.error ? res.body.error : 'unknown', msg;
                switch (code) {
                    case 'duplicate_id':          msg = 'A sample with that ID already exists. Please try again.'; break;
                    case 'parent_not_accessible': msg = 'This sample can no longer be used as a parent from your account.'; break;
                    case 'not_authenticated':     msg = 'Your session has expired. Please reload the page and sign in again.'; break;
                    case 'invalid_json':          msg = 'The server could not read the request. Please reload and try again.'; break;
                    default:                      msg = 'Could not create sample (' + code + ').';
                }
                ncFail(msg);
                $ncSubmit.disabled = false; $ncSubmit.textContent = 'Create Sample';
            }).catch(function() {
                ncFail('Network error. Please try again.');
                $ncSubmit.disabled = false; $ncSubmit.textContent = 'Create Sample';
            });
        });
    })();

    function hasFieldLink() {
        for (var i = 0; i < links.length; i++) {
            if (links[i].subsystem === 'field') return true;
        }
        return false;
    }

    function openEditModal() {
        // Pre-fill from the in-memory sample. Re-prefilling on every open
        // means a successful save followed by reopen shows the fresh values.
        $emName.value  = (sample.name        || '');
        $emIgsn.value  = (sample.igsn        || '');
        $emDesc.value  = (sample.description || '');
        $emNotes.value = (sample.notes       || '');
        setVocabValue($emType,    $emTypeOther,    sample.display_sample_type    || '');
        setVocabValue($emPurpose, $emPurposeOther, sample.display_sample_purpose || '');
        $emLat.value = (sample.latitude  === null || sample.latitude  === undefined) ? '' : String(sample.latitude);
        $emLng.value = (sample.longitude === null || sample.longitude === undefined) ? '' : String(sample.longitude);
        emFillLinks(sample.external_links);

        // Lat/lng disabled when a Field link exists. Visible note explains why.
        var fieldLinked = hasFieldLink();
        $emLat.disabled = fieldLinked;
        $emLng.disabled = fieldLinked;
        $emReadonlyNote.hidden = !fieldLinked;
        if (fieldLinked) {
            $emLat.title = 'Managed by StraboField — edit the Spot\'s geometry there.';
            $emLng.title = 'Managed by StraboField — edit the Spot\'s geometry there.';
        } else {
            $emLat.title = '';
            $emLng.title = '';
        }

        // Parent picker: discard any un-saved selection from a prior
        // open, then lazily (re)load the candidate list.
        emResetParentPicker();
        emLoadParentCandidates();

        $emError.hidden = true;
        $emError.textContent = '';
        $emSubmit.disabled = false;
        $emSubmit.textContent = 'Save Changes';

        $emModal.hidden = false;
        document.body.style.overflow = 'hidden';
        setTimeout(function() { $emName.focus(); }, 0);
        emEscHandler = function(e) { if (e.key === 'Escape') closeEditModal(); };
        document.addEventListener('keydown', emEscHandler);
    }

    function closeEditModal() {
        $emModal.hidden = true;
        document.body.style.overflow = '';
        if (emEscHandler) {
            document.removeEventListener('keydown', emEscHandler);
            emEscHandler = null;
        }
    }

    $emModal.addEventListener('click', function(e) {
        if (e.target === $emModal) closeEditModal();
    });
    $emClose.addEventListener('click', closeEditModal);
    $emCancel.addEventListener('click', closeEditModal);

    // Apply the API response back into the in-memory sample + the rendered
    // metadata block + the page title so the user sees the change without
    // a full reload. The api-core-writes path returns the assembled sample
    // (spine + JSONB + parent if any) on success.
    function applyEditedSample(updated) {
        // Mirror spine fields the page renders.
        sample.name                   = updated.name;
        sample.igsn                   = updated.igsn;
        sample.description            = updated.description;
        sample.notes                  = updated.notes;
        sample.latitude               = updated.latitude;
        sample.longitude              = updated.longitude;
        sample.display_sample_type    = updated.display_sample_type;
        sample.display_sample_purpose = updated.display_sample_purpose;
        sample.modified_at            = updated.modified_at;
        sample.external_links         = updated.external_links || [];

        // Re-render the metadata block. Identical recipe to the initial
        // server render at page load (label sequence + render predicates).
        var metaHtml = '';
        metaHtml += field('Sample ID',                    sample.name || sample.id);
        metaHtml += field('Sample Owner',                 owner && owner.name);
        metaHtml += field('Last Updated',                 fmtDate(sample.modified_at));
        metaHtml += field('Material Type',                vocabLabel('material', sample.display_sample_type));
        metaHtml += field('Sample Purpose',               vocabLabel('purpose', sample.display_sample_purpose));
        if (sample.latitude !== null && sample.longitude !== null) {
            metaHtml += field('Current Sample Location', sample.latitude.toFixed(6) + ', ' + sample.longitude.toFixed(6));
        }
        metaHtml += igsnFieldHtml(sample);
        metaHtml += field('Description',                  sample.description);
        metaHtml += field('Notes',                        sample.notes);
        metaHtml += externalLinksHtml(sample);
        metaHtml += customFieldsHtml(sample);
        document.getElementById('sd-metadata-fields').innerHTML = metaHtml || '<div style="opacity:.6">No metadata recorded.</div>';
        refreshSesarPush();   // an edit may leave the SESAR record behind (Phase 6, P4)

        // Update page title (renders the same name-fallback as the metadata row).
        document.getElementById('sd-title').textContent = 'Sample: ' + (sample.name || sample.id);
    }

    $emForm.addEventListener('submit', function(e) {
        e.preventDefault();
        $emError.hidden = true;
        $emError.textContent = '';

        var name = $emName.value.trim();
        if (!name) {
            $emError.textContent = 'Sample ID is required.';
            $emError.hidden = false;
            $emName.focus();
            return;
        }

        // Build body. Send empty strings for text fields so the user can
        // clear them server-side (PUT semantics — present-with-value
        // replaces the column, absent means "don't touch").
        var body = {
            sample_id:    sample.id,
            owner_pkey:   owner.pkey,
            name:         name,
            igsn:         $emIgsn.value.trim(),
            description:  $emDesc.value.trim(),
            notes:        $emNotes.value.trim(),
            display_sample_type:    readVocabField($emType,    $emTypeOther),
            display_sample_purpose: readVocabField($emPurpose, $emPurposeOther),
        };

        var emLinks = emReadLinks();
        if (emLinks.error) {
            $emError.textContent = emLinks.error;
            $emError.hidden = false;
            emLinks.input.focus();
            return;
        }
        body.external_links = emLinks.links;

        // Lat/lng only included if NOT disabled — the disabled state means
        // the Field link owns geometry, and even sending them as null would
        // trigger the 409 guard server-side.
        if (!$emLat.disabled) {
            var latRaw = $emLat.value.trim();
            if (latRaw === '') {
                body.latitude = null;
            } else {
                var lat = Number(latRaw);
                if (!Number.isFinite(lat) || lat < -90 || lat > 90) {
                    $emError.textContent = 'Latitude must be a number between -90 and 90.';
                    $emError.hidden = false;
                    return;
                }
                body.latitude = lat;
            }
        }
        if (!$emLng.disabled) {
            var lngRaw = $emLng.value.trim();
            if (lngRaw === '') {
                body.longitude = null;
            } else {
                var lng = Number(lngRaw);
                if (!Number.isFinite(lng) || lng < -180 || lng > 180) {
                    $emError.textContent = 'Longitude must be a number between -180 and 180.';
                    $emError.hidden = false;
                    return;
                }
                body.longitude = lng;
            }
        }

        $emSubmit.disabled = true;
        $emSubmit.textContent = 'Saving…';

        function emShowError(msg) {
            $emError.textContent = msg;
            $emError.hidden = false;
            $emSubmit.disabled = false;
            $emSubmit.textContent = 'Save Changes';
        }

        function parseJsonResponse(r) {
            return r.json().then(
                function(j) { return {status: r.status, body: j}; },
                function()  { return {status: r.status, body: null}; }
            );
        }

        function saveSpine() {
            fetch('/samples_edit.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify(body),
            }).then(parseJsonResponse).then(function(res) {
                if (res.body && res.body.ok && res.body.sample) {
                    applyEditedSample(res.body.sample);
                    closeEditModal();
                    return;
                }
                var code = res.body && res.body.error ? res.body.error : 'unknown';
                var msg;
                switch (code) {
                    case 'not_found':
                        msg = 'Sample not found (may have been deleted). Reload the page.'; break;
                    case 'forbidden':
                        msg = 'You do not have permission to edit this sample.'; break;
                    case 'field_link_read_only':
                        msg = 'Latitude/Longitude are managed by StraboField for this sample.'; break;
                    case 'no_writable_fields':
                        msg = 'Nothing to save.'; break;
                    case 'invalid_external_links':
                        msg = (res.body && res.body.message) || 'An external link is not a web address. It must start with http:// or https://.'; break;
                    case 'not_authenticated':
                        msg = 'Your session has expired. Please reload the page and sign in again.'; break;
                    case 'invalid_json':
                        msg = 'The server could not read the request. Please reload and try again.'; break;
                    default:
                        msg = 'Could not save changes (' + code + ').';
                }
                emShowError(msg);
            }).catch(function() {
                emShowError('Network error — please try again.');
            });
        }

        // Parent first, spine second. The parent call is the one with
        // validation that can meaningfully reject (access, cycles), so a
        // failure there stops the save before anything is written; the
        // spine PUT then runs exactly as it always has. If the parent
        // succeeds but the spine fails, the parent change stays applied
        // (it's already committed + changelogged server-side) and the
        // spine error surfaces for retry — with the pending flag cleared,
        // the retry only re-sends the spine.
        if (emParentDirty()) {
            var pending = emParentPending;
            var pbody = {sample_id: sample.id, owner_pkey: owner.pkey};
            if (pending === null) {
                pbody.action = 'clear';
            } else {
                pbody.action           = 'set';
                pbody.parent_sample_id = pending.id;
                pbody.parent_userpkey  = pending.userpkey;
            }
            fetch('/samples_parent.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify(pbody),
            }).then(parseJsonResponse).then(function(res) {
                if (res.body && res.body.ok) {
                    // Bridge the local snapshot until the widget's async
                    // re-fetch rebinds family with server truth.
                    family.parent = (pending === null) ? null
                                  : {id: pending.id, userpkey: pending.userpkey, name: pending.name,
                                     display_sample_type: null, display_sample_purpose: null};
                    emParentPending = undefined;
                    emRenderParentLine();
                    if (refreshFamilyWidget) refreshFamilyWidget();
                    saveSpine();
                    return;
                }
                var code = res.body && res.body.error ? res.body.error : 'unknown';
                var msg;
                switch (code) {
                    case 'cycle_detected':
                        msg = 'That sample is a descendant of this one — setting it as the parent would create a loop.'; break;
                    case 'parent_not_accessible':
                        msg = 'You no longer have access to the selected parent sample.'; break;
                    case 'parent_pair_required':
                        msg = 'Select a parent sample from the search results, or remove the parent.'; break;
                    case 'not_found':
                        msg = 'Sample not found (may have been deleted). Reload the page.'; break;
                    case 'forbidden':
                        msg = 'You do not have permission to edit this sample.'; break;
                    case 'not_authenticated':
                        msg = 'Your session has expired. Please reload the page and sign in again.'; break;
                    default:
                        msg = 'Could not update the parent (' + code + ').';
                }
                emShowError(msg + ' No changes were saved.');
            }).catch(function() {
                emShowError('Network error — please try again. No changes were saved.');
            });
        } else {
            saveSpine();
        }
    });
})();
</script>
<?php endif; ?>

<?php
include("includes/mfooter.php");
