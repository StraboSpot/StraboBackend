<?php
/**
 * File: view_doi_project.php
 * Description: Public page of a published (DOI) StraboExperimental project. Its address,
 *              /experimental/doi_{uuid}, is printed in DOI records and must keep working.
 *              Shows the copy frozen when the DOI files were made, not today's project.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

chdir($_SERVER['DOCUMENT_ROOT']);

include("softlogincheck.php");
include("prepare_connections.php");
require_once(__DIR__ . '/lib/render_experiment.php');
require_once(__DIR__ . '/lib/doi_project.php');

// The older addresses named the project "p"
$uuid = $_GET['u'] ?? $_GET['p'] ?? '';
$found = exp_doi_project($db, $uuid);
if ($found === null) http_response_code(404);

include("includes/mheader.php");
?>
<div id="main" class="wrapper style1">
    <div class="container">
        <header class="major"><h2>Published Project</h2></header>
        <section id="content">
<?php if ($found === null) { ?>
            <div style="text-align:center;margin-bottom:500px;">
                <p>This published project was not found. Please check the address.</p>
            </div>
<?php } else {
    $project = $found->project;
    $name = !empty($project->name) ? $project->name : 'Untitled Project';
    $owner = $db->get_row_prepared("SELECT firstname, lastname FROM users WHERE pkey = $1", array((int)$found->row->user_pkey));
    $day = function ($t) { $s = strtotime((string)$t); return $s ? date('F j, Y', $s) : ''; };
    $doi = trim((string)$found->row->doi);
    $link = exp_doi_link($doi);
?>
            <div style="max-width:800px;margin:0 auto;">
                <div style="text-align:right;margin-bottom:1em;">
                    <a href="/doi/doisearchdownload?type=expjson&amp;u=<?php echo h($uuid); ?>" class="button small primary">Download JSON</a>
                </div>
                <div style="text-align:center;margin-bottom:2em;">
                    <h2><?php echo h($name); ?></h2>
                    <p style="color:#6c757d;">StraboExperimental Project</p>
                    <?php if (!empty($project->origin)) { ?><p style="color:#6c757d;"><?php echo h($project->origin); ?></p><?php } ?>
                </div>
                <table class="myDataTable"><tbody>
                    <?php
                    render_labeled_field('Owner', trim(($owner->firstname ?? '') . ' ' . ($owner->lastname ?? '')));
                    if ($link !== '') echo '<tr><td style="width:200px;font-weight:600;color:#6c757d;vertical-align:top;">DOI</td><td><a href="' . h($link) . '">' . h($link) . '</a></td></tr>';
                    else render_labeled_field('DOI', $doi);
                    render_labeled_field('Created', $day($project->created_timestamp ?? ''));
                    render_labeled_field('Last Modified', $day($project->modified_timestamp ?? ''));
                    render_labeled_field('Experiments', count($project->experiments));
                    ?>
                </tbody></table>
<?php if (!empty($project->experiments)) { ?>
                <h3 style="margin-top:2em;border-bottom:1px solid #4b5563;padding-bottom:6px;">Experiments in this Project</h3>
                <ol>
<?php foreach ($project->experiments as $i => $e) { ?>
                    <li><a href="#exp-<?php echo (int)$i; ?>"><?php echo h($e->metadata->name ?? '') ?: 'Experiment ' . ($i + 1); ?></a></li>
<?php } ?>
                </ol>
<?php } ?>
<?php foreach ($project->experiments as $i => $e) {
    if (!is_object($e)) continue; ?>
                <hr style="margin:3em 0;border-color:#4b5563;">
                <div id="exp-<?php echo (int)$i; ?>">
<?php if (!empty($e->metadata->uuid)) { ?>
                    <div style="text-align:right;"><a href="/experimental/download_doi_experiment?p=<?php echo h($uuid); ?>&amp;e=<?php echo h($e->metadata->uuid); ?>">Download this experiment</a></div>
<?php } ?>
                    <?php render_experiment($e, $e->metadata->name ?? '', $name); ?>
                </div>
<?php } ?>
            </div>
<?php } ?>
        </section>
        <div class="bottomSpacer"></div>
    </div>
</div>
<?php
include("includes/mfooter.php");
?>
