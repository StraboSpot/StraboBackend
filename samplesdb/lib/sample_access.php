<?php
/**
 * File: samplesdb/lib/sample_access.php
 * Description: What a visitor of the Sample Overview (/samples/{owner}/{id}) and its card endpoints may
 *              see of a sample. Until 2026-12-31 any signed-in user with the address saw everything;
 *              Jason limited private samples to their owner and the people they are shared with.
 *
 *                full     the owner; a person the sample is shared with (accepted); a person who shares
 *                         one of the OWNER's projects that holds it (StraboField collaborator, also a
 *                         halted one; StraboMicro member; StraboExperimental collaborator or viewer;
 *                         research groups work through these three)
 *                public   public through a public project (sample_public.php): signed in, as before
 *                igsn     public only because its IGSN is: what SESAR shows, no notes, no own fields
 *                invited  private, and an invitation is waiting for this person
 *                none     private
 *
 *              Somebody else's project that uses the sample gives nobody access: that is not the
 *              sample owner's doing (the same rule as in sample_public.php).
 *
 * @package    StraboSpot Web Site / StraboSamples
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/sample_public.php';
require_once __DIR__ . '/../services/SampleCollabAuth.php';
require_once __DIR__ . '/../../experimental/lib/exp_access.php';

if (!function_exists('samples_access')) {

    /** $viewer: pkey of the signed-in person, 0 when signed out. $neodb: a connection, or a function that makes one. */
    function samples_access($db, $neodb, $sampleId, $ownerPkey, $viewer)
    {
        $viewer = (int)$viewer;
        $ownerPkey = (int)$ownerPkey;
        if ($viewer > 0) {
            $auth = new SampleCollabAuth($db);
            if ($auth->getSampleContext($viewer, $sampleId, $ownerPkey)->canRead()) return 'full';
            if (samples_shared_through_project($db, $neodb, $sampleId, $ownerPkey, $viewer)) return 'full';
        }
        $public = samples_public_status($db, $sampleId, $ownerPkey);
        if ($public !== null) return !empty($public['via_project']) ? 'public' : 'igsn';
        if ($viewer > 0 && $db->get_var_prepared(
            "SELECT 1 FROM strabosamples.sample_collaborators
              WHERE sample_id = $1 AND sample_userpkey = $2 AND collaborator_pkey = $3
                AND accepted IS NOT TRUE AND removed_at IS NULL LIMIT 1",
            array((string)$sampleId, $ownerPkey, $viewer)
        )) return 'invited';
        return 'none';
    }

    /** Does $viewer share one of the owner's own projects that holds the sample? */
    function samples_shared_through_project($db, $neodb, $sampleId, $ownerPkey, $viewer)
    {
        $args = array((string)$sampleId, (int)$ownerPkey, (int)$viewer);

        // StraboMicro: an active member (invited, or through a research group).
        if ($db->get_var_prepared(
            "SELECT 1 FROM strabosamples.sample_subsystem_links l
               JOIN strabomicro.micro_projectmetadata pm
                 ON pm.strabo_id = l.reference_metadata->>'project_strabo_id' AND pm.userpkey = l.reference_userpkey
               JOIN strabomicro.micro_members gm ON gm.project_id = pm.id AND gm.user_pkey = $3 AND gm.state = 'active'
              WHERE l.sample_id = $1 AND l.sample_userpkey = $2 AND l.reference_userpkey = $2 AND l.subsystem = 'micro'
                AND NOT EXISTS (SELECT 1 FROM strabomicro.micro_deleted_projects dp WHERE dp.project_id = pm.id) LIMIT 1", $args)) return true;

        // StraboExperimental: any role in the project (exp_access.php).
        $rows = $db->get_results_prepared(
            "SELECT DISTINCT p.pkey, p.userpkey, p.uuid, p.ispublic FROM strabosamples.sample_subsystem_links l
               JOIN straboexp.project p ON p.uuid::text = l.reference_metadata->>'project_uuid' AND p.userpkey = l.reference_userpkey
              WHERE l.sample_id = $1 AND l.sample_userpkey = $2 AND l.reference_userpkey = $2 AND l.subsystem = 'experimental'",
            array_slice($args, 0, 2));
        foreach ((is_array($rows) ? $rows : array()) as $p) {
            if (exp_access_for_project_row($db, $viewer, $p)['role'] !== null) return true;
        }

        // StraboField: an accepted collaborator (a halted one still reads) of the project the spot is in NOW.
        $rows = $db->get_results_prepared(
            "SELECT strabo_project_id AS id FROM collaborators
              WHERE project_owner_user_pkey = $1 AND collaborator_user_pkey = $2 AND accepted = TRUE", array($args[1], $args[2]));
        $shared = array();
        foreach ((is_array($rows) ? $rows : array()) as $r) $shared[(string)$r->id] = true;
        if (!$shared) return false;
        $rows = $db->get_results_prepared(
            "SELECT reference_id, reference_metadata->>'project_id' AS project_id FROM strabosamples.sample_subsystem_links
              WHERE sample_id = $1 AND sample_userpkey = $2 AND reference_userpkey = $2 AND subsystem = 'field'", array_slice($args, 0, 2));
        $spots = array();
        foreach ((is_array($rows) ? $rows : array()) as $r) $spots[(string)$r->reference_id] = (string)$r->project_id;
        $ids = array_filter(array_map('strval', array_keys($spots)), function ($v) { return preg_match('/^[0-9]{1,18}\z/', $v) === 1; });
        if ($ids) {
            $graph = null;
            try {
                $graph = ($neodb instanceof \Closure) ? $neodb() : $neodb;
                $found = $graph->get_results(
                    "MATCH (s:Spot) WHERE s.id IN [" . implode(',', $ids) . "] AND s.userpkey = " . (int)$ownerPkey . "
                     MATCH (p:Project)-[:HAS_DATASET]->(:Dataset)-[:HAS_SPOT]->(s) RETURN s.id AS sid, p.id AS pid");
                foreach ((is_array($found) ? $found : array()) as $r) $spots[(string)$r->value('sid')] = (string)$r->value('pid');
            } catch (\Throwable $e) {
                if ($graph) $graph->reconnect();   // a failed query leaves the connection unusable; the link row's project stands
            }
        }
        foreach ($spots as $pid) if (isset($shared[$pid])) return true;
        return false;
    }
}
