<?php
/**
 * File: overview_project.php
 * Description: HTML overview page for a StraboExperimental project with all experiments
 *              Mirrors the project PDF layout in browser-viewable format.
 *
 * Query params:
 *   u    - Project UUID (required)
 *   from - If "mydata", shows a back button to /my_experimental_data
 *
 * Access: Public projects available to all (including anonymous visitors);
 * private projects require login as the owner, a collaborator, or a member of the project's research group.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

// Change to root directory for proper include path resolution
chdir($_SERVER['DOCUMENT_ROOT']);

include("softlogincheck.php");
include("prepare_connections.php");
include("adminkeys.php");

// Validate UUID parameter
$project_uuid = isset($_GET['u']) ? preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['u']) : '';
$from = isset($_GET['from']) ? $_GET['from'] : '';

if (empty($project_uuid)) {
    include("includes/mheader.php");
?>
    <div id="main" class="wrapper style1">
        <div class="container">
            <header class="major"><h2>Project Overview</h2></header>
            <section id="content">
                <div style="text-align:center;margin-bottom:500px;">
                    <p>No project specified.</p>
                    <a href="/my_experimental_data" class="button">&larr; Back to My Data</a>
                </div>
            </section>
            <div class="bottomSpacer"></div>
        </div>
    </div>
<?php
    include("includes/mfooter.php");
    exit;
}

$is_admin = in_array($userpkey, $admin_pkeys);

// Query project by UUID with access control
$row = $db->get_row_prepared("
    SELECT p.pkey, p.uuid, p.name, p.notes, p.ispublic, p.userpkey as project_owner,
           to_char(p.created_timestamp, 'Month DD, YYYY') as created_date,
           to_char(p.modified_timestamp, 'Month DD, YYYY') as modified_date
    FROM straboexp.project p
    WHERE p.uuid = $1
", array($project_uuid));

// Readable by the project's owner, its collaborators, the members of its research group, site
// admins, and anyone when the project is public (experimental/lib/exp_access.php)
require_once(__DIR__ . '/lib/exp_access.php');
if (!empty($row->pkey) && !exp_access_may_read($db, $userpkey, 'project', (int)$row->pkey, $is_admin)) {
    $row = null;
}

if (empty($row->pkey)) {
    include("includes/mheader.php");
?>
    <div id="main" class="wrapper style1">
        <div class="container">
            <header class="major"><h2>Project Overview</h2></header>
            <section id="content">
                <div style="text-align:center;margin-bottom:500px;">
                    <p>Project not found or you do not have permission to access it.</p>
                    <a href="/my_experimental_data" class="button">&larr; Back to My Data</a>
                </div>
            </section>
            <div class="bottomSpacer"></div>
        </div>
    </div>
<?php
    include("includes/mfooter.php");
    exit;
}

// Get all experiments
$exp_rows = $db->get_results_prepared("
    SELECT e.pkey, e.userpkey, e.id as experiment_id, e.uuid, e.json
    FROM straboexp.experiment e
    WHERE e.project_pkey = $1
    ORDER BY e.modified_timestamp DESC
", array($row->pkey));

$project_name = $row->name ?: 'Untitled Project';
$project_pkey = (int)$row->pkey;

require_once(__DIR__ . '/lib/render_experiment.php');

include("includes/mheader.php");
?>

<?php if ($from === 'mydata') { ?>
<a href="/my_experimental_data" class="button small" style="position:fixed;top:90px;left:20px;z-index:100;">&larr; Back to My Data</a>
<?php } ?>

<div id="main" class="wrapper style1">
    <div class="container">

        <header class="major">
            <h2>Project Overview</h2>
        </header>

        <section id="content">
            <div style="max-width:800px;margin:0 auto;">

                <!-- Download buttons -->
                <div style="text-align:right;margin-bottom:1em;">
                    <a href="/experimental/api/download_project.php?id=<?php echo $project_pkey; ?>" class="button small primary">Download JSON</a>
                    <a href="/experimental/api/download_project_pdf.php?id=<?php echo $project_pkey; ?>" class="button small">Download PDF</a>
                </div>

                <!-- Project Cover -->
                <div style="text-align:center;margin-bottom:2em;">
                    <h2><?php echo h($project_name); ?></h2>
                    <p style="color:#6c757d;">StraboExperimental Project Report</p>
                    <?php require_once(__DIR__ . '/lib/ExpProjectCopy.php'); $origin = ExpProjectCopy::origin($db, $row->uuid); if ($origin !== '') { ?>
                        <p style="color:#6c757d;"><?php echo h($origin); ?></p>
                    <?php } ?>
                </div>

                <?php if (!empty($row->notes)) { ?>
                    <p><strong>Description:</strong> <?php echo h($row->notes); ?></p>
                <?php } ?>

                <table class="myDataTable"><tbody>
                    <?php
                    render_labeled_field('Created', $row->created_date);
                    render_labeled_field('Last Modified', $row->modified_date);
                    render_labeled_field('Experiments', count($exp_rows ?? array()));
                    ?>
                </tbody></table>

                <?php if (!empty($exp_rows)) { ?>
                    <h3 style="margin-top:2em;border-bottom:1px solid #4b5563;padding-bottom:6px;">Experiments in this Project</h3>
                    <ol>
                    <?php foreach ($exp_rows as $idx => $exp_row) { ?>
                        <li><a href="#exp-<?php echo $idx; ?>"><?php echo h($exp_row->experiment_id ?: 'Experiment ' . ($idx + 1)); ?></a></li>
                    <?php } ?>
                    </ol>
                <?php } ?>

                <!-- Render each experiment -->
                <?php foreach ($exp_rows as $idx => $exp_row) {
                    if (empty($exp_row->json)) continue;
                    $exp_data = json_decode($exp_row->json);
                    if (empty($exp_data)) continue;
                    // Overlay strabosamples.* spine edits onto the embedded
                    // sample so this public overview reflects Samples-app edits.
                    // Owner pkey is e.userpkey, the spine row's key.
                    require_once(__DIR__ . '/lib/sample_overlay.php');
                    experimental_sample_overlay_apply($exp_data, $db, (int)$exp_row->userpkey);
                ?>
                    <hr style="margin:3em 0;border-color:#4b5563;">
                    <div id="exp-<?php echo $idx; ?>">
                        <?php render_experiment($exp_data, $exp_row->experiment_id, $project_name); ?>
                    </div>
                <?php } ?>

            </div>
        </section>

        <div class="bottomSpacer"></div>

    </div>
</div>

<?php
include("includes/mfooter.php");
?>
