<?php
/**
 * File: StraboFieldProjectDetail/view.php
 * Description: The StraboField project page (/fpl/<project id>): one map with
 *              every dataset of the project. Included by
 *              field_project_landing_page.php, which has checked the access and
 *              sets $project, $project_id, $owner_pkey and $matched_ids. The
 *              map, sidebar, image basemaps and strat sections are the dataset
 *              page's own scripts.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 */

if (!isset($project, $project_id, $owner_pkey)) { http_response_code(404); exit; }

function fpd_asset($path) {
	$mtime = @filemtime(__DIR__ . '/..' . $path);
	return htmlspecialchars($path . ($mtime ? '?v=' . $mtime : ''));
}

$total_spots = $project['spots'];
$n_datasets  = count($project['datasets']);
$facts = array(
	number_format($n_datasets) . ($n_datasets === 1 ? ' dataset' : ' datasets'),
	number_format($total_spots) . ($total_spots === 1 ? ' spot' : ' spots'),
	$project['is_public'] ? 'Public' : 'Private',
);
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/ol@10.4.0/ol.css">
<link rel="stylesheet" href="https://unpkg.com/ol-layerswitcher@4.1.2/dist/ol-layerswitcher.css">
<link rel="stylesheet" href="/assets/js/featherlight/featherlight.css">
<link rel="stylesheet" href="<?= fpd_asset('/StraboFieldDatasetDetail/css/detail.css') ?>">
<link rel="stylesheet" href="<?= fpd_asset('/StraboFieldProjectDetail/css/project.css') ?>">

<div id="dataset-detail-root" class="project-page">
	<div id="dataset-detail-header">
		<div class="ddh-title">
			<h2>
				<span class="ddh-prefix">Project:</span>
				<span class="ddh-dataset"><?= htmlspecialchars($project['name'] ?: 'Untitled project') ?></span>
			</h2>
			<div class="pp-facts"><?= htmlspecialchars(implode(' · ', $facts)) ?></div>
		</div>
		<?php if ($total_spots > 0): ?>
		<div class="ddh-actions"><button type="button" id="pp-download">Download</button></div>
		<?php endif; ?>
	</div>
	<div id="pp-main">
		<aside id="pp-panel" aria-label="Datasets">
			<div class="pp-panel-head">
				<div class="pp-panel-title">
					<strong><?= htmlspecialchars($facts[0]) ?></strong>
					<button type="button" id="pp-all" class="pp-link"></button>
					<button type="button" id="pp-fold" aria-label="Close the dataset list" title="Close the dataset list"><svg viewBox="0 0 20 20" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4 6 10l6 6"/></svg></button>
				</div>
				<div id="pp-match" class="pp-note" hidden></div>
				<div id="pp-large" class="pp-note" hidden></div>
			</div>
			<div id="pp-list"></div>
			<button type="button" id="pp-done">Show map</button>
		</aside>
		<div id="dataset-detail-body">
			<div id="map" aria-label="Project map"></div>
			<button type="button" id="pp-open">Datasets</button>
			<div id="pp-status" role="status" hidden></div>
			<aside id="dataset-sidebar" class="dataset-sidebar" aria-hidden="true"></aside>
		</div>
	</div>
</div>
<dialog id="pp-dialog" aria-labelledby="pp-dialog-title">
	<div class="pp-dialog-head"><strong id="pp-dialog-title"></strong><button type="button" id="pp-dialog-close" aria-label="Close">&times;</button></div>
	<div id="pp-dialog-body"></div>
</dialog>

<script>
window.DATASET_DETAIL_CONFIG = <?= json_encode(array(
	'project_id'   => (string)$project_id,
	'owner_pkey'   => (int)$owner_pkey,
	'project_name' => $project['name'],
	'is_public'    => $project['is_public'],
	'datasets'     => $project['datasets'],
	'photos'       => $project['photos'],
	'spots'        => $project['spots'],
	'matched'      => $matched_ids ?? array(),
	'signed_in'    => ($_SESSION['loggedin'] ?? '') === 'yes' && (int)($_SESSION['userpkey'] ?? 0) > 0,
), JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
</script>
<script src="https://cdn.jsdelivr.net/npm/ol@10.4.0/dist/ol.js"></script>
<script src="https://unpkg.com/ol-layerswitcher@4.1.2/dist/ol-layerswitcher.js"></script>
<?php foreach (array('basemaps', 'symbology') as $s): ?>
<script src="<?= fpd_asset("/StraboFieldDatasetDetail/js/$s.js") ?>"></script>
<?php endforeach; ?>
<script src="<?= fpd_asset('/assets/js/fieldvocab_display.js') ?>"></script>
<?php foreach (array('sidebar', 'spots', 'image_basemap', 'strat_section', 'detail') as $s): ?>
<script src="<?= fpd_asset("/StraboFieldDatasetDetail/js/$s.js") ?>"></script>
<?php endforeach; ?>
<script src="<?= fpd_asset('/StraboFieldProjectDetail/js/project.js') ?>"></script>
<script src="<?= fpd_asset('/StraboFieldProjectDetail/js/download.js') ?>"></script>
