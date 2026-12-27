<?php
/**
 * File: StraboFieldDatasetDetail/index.php
 * Description: StraboField dataset landing page. Single-dataset map viewer
 *              with metadata sidebar, image basemap / strat section modes,
 *              and downloads. Accessible to anyone regardless of project
 *              public/private status.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

chdir(dirname(__FILE__) . '/..');
include("includes/mheader.php");
require_once(__DIR__ . "/lib/DatasetCopy.php");
require_once(__DIR__ . "/../exportjobs/lib/ExportAccess.php");

// mtime cache-buster: statics ship no Cache-Control headers, so browsers
// heuristic-cache CSS/JS and a plain reload serves stale assets after a
// deploy. ?v=<mtime> makes every edit a new URL (same pattern as
// /strabosearch/).
function dsd_asset($path) {
	$mtime = @filemtime(dirname(__FILE__) . '/../' . ltrim($path, '/'));
	return htmlspecialchars($path . ($mtime ? '?v=' . $mtime : ''));
}

$dataset_id = isset($_GET['dataset_id']) ? (int)$_GET['dataset_id'] : 0;
// Sample ids are strings (numeric timestamps or UUIDs); the charset gate is
// what makes the value safe to hand to the lookups below.
$sample_id  = isset($_GET['sample_id']) ? trim((string)$_GET['sample_id']) : '';
if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\-]{0,63}$/', $sample_id)) $sample_id = '';

// ?owner= names whose copy of the dataset is meant (DatasetCopy).
$wanted_owner = (isset($_GET['owner']) && ctype_digit((string)$_GET['owner'])) ? (int)$_GET['owner'] : 0;

$error_message = null;
$owner_pkey = null;
$project_id = null;
$project_name = '';
$dataset_name = '';
$is_public = false;
$highlight_spot_id = null;

// ?sample_id= entry (replaces the legacy /spotdetails/?s= page): resolve the
// sample's internal id to its containing dataset + spot, then load the page
// exactly as if that dataset_id had been requested, with the spot highlighted.
// An explicit ?dataset_id= wins if both are given.
if(!$dataset_id && $sample_id !== ''){
	$sample_rows = null;

	// 1. Through StraboSamples: the id other apps hold is the sample's
	//    StraboSamples id, which for a linked Field sample (strabosamples_id)
	//    is NOT the id on the Field :Sample node. The field link row names
	//    the spot that holds it.
	$link = $db->get_row_prepared(
		"SELECT reference_id, reference_userpkey
		   FROM strabosamples.sample_subsystem_links
		  WHERE sample_id = $1 AND subsystem = 'field' AND reference_id ~ '^[0-9]+$'
		  ORDER BY modified_at DESC NULLS LAST
		  LIMIT 1",
		array($sample_id)
	);
	if($link){
		$link_spot = (int)$link->reference_id;
		$link_upk  = (int)$link->reference_userpkey;
		$sample_rows = $neodb->get_results("
			MATCH (d:Dataset)-[:HAS_SPOT]->(s:Spot {id:$link_spot, userpkey:$link_upk})
			RETURN d.id AS dataset_id, s.id AS spot_id, d.userpkey AS owner_pkey
			LIMIT 1
		");
	}

	// 2. Legacy: the Field :Sample node (numeric local ids only).
	if((!$sample_rows || empty($sample_rows)) && ctype_digit($sample_id)){
		$sample_rows = $neodb->get_results("
			MATCH (d:Dataset)-[:HAS_SPOT]->(s:Spot)-[:HAS_SAMPLE]->(smp:Sample)
			WHERE smp.id = $sample_id
			RETURN d.id AS dataset_id, s.id AS spot_id, d.userpkey AS owner_pkey
			LIMIT 1
		");
	}
	if(!$sample_rows || empty($sample_rows)){
		$error_message = 'Sample not found.';
	}else{
		$dataset_id        = (int)$sample_rows[0]->value('dataset_id');
		$highlight_spot_id = $sample_rows[0]->value('spot_id');
		$wanted_owner      = (int)$sample_rows[0]->value('owner_pkey');
	}
}

// ?spot_id= alone (links from other systems that hold only the spot's id,
// such as a Rockd check-in): find the dataset that holds the spot, then load
// the page as if that dataset_id had been requested, with the spot selected.
// Copies of a project keep their spot ids, so one id can exist under several
// accounts: the copy that was checked in to Rockd comes first, then the one
// changed last.
if(!$dataset_id && !$error_message && $sample_id === '' && isset($_GET['spot_id'])){
	$only_spot_id = trim((string)$_GET['spot_id']);
	$spot_rows = null;
	if(ctype_digit($only_spot_id) && strlen($only_spot_id) <= 18){
		$spot_rows = $neodb->get_results("
			MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset)-[:HAS_SPOT]->(s:Spot)
			WHERE s.id = $only_spot_id
			RETURN d.id AS dataset_id, s.id AS spot_id, d.userpkey AS owner_pkey,
			       CASE WHEN exists(s.rockd_checkin_id) THEN 1 ELSE 0 END AS checked_in,
			       coalesce(s.modified_timestamp, 0) AS modified
			ORDER BY checked_in DESC, modified DESC
			LIMIT 1
		");
	}
	if(!$spot_rows || empty($spot_rows)){
		$error_message = 'Spot not found.';
	}else{
		$dataset_id        = (int)$spot_rows[0]->value('dataset_id');
		$highlight_spot_id = $spot_rows[0]->value('spot_id');
		$wanted_owner      = (int)$spot_rows[0]->value('owner_pkey');
	}
}

// ?dataset_id=..&spot_id=.. (the Sample Overview's "View this spot" button):
// open the dataset with that spot selected. A spot id the dataset does not
// hold is simply not found by the page script, and the dataset opens as usual.
if($dataset_id && $highlight_spot_id === null && isset($_GET['spot_id']) && ctype_digit((string)$_GET['spot_id'])){
	$highlight_spot_id = (int)$_GET['spot_id'];
}

if($error_message){
	// Sample lookup already failed — fall through to the error page.
}elseif(!$dataset_id){
	$error_message = 'No dataset id provided. Use ?dataset_id=XXXXXXXX, ?spot_id=XXXXXXXX or ?sample_id=XXXXXXXX.';
}else{
	// One id can exist under several accounts: show exactly one copy.
	$copy = DatasetCopy::find($neodb, $dataset_id, $wanted_owner, (int)($_SESSION['userpkey'] ?? 0));

	if(!$copy){
		$error_message = 'Dataset not found.';
	}else{
		$owner_pkey   = $copy['owner_pkey'];
		$project_id   = $copy['project_id'];
		$project_name = $copy['project_name'];
		$dataset_name = $copy['dataset_name'];
		$is_public    = $copy['is_public'];
	}
}

if($error_message):
?>
<div id="main" class="wrapper style1">
	<div class="container">
		<header class="major"><h2>StraboField Dataset</h2></header>
		<p style="font-size: 1.2em;"><?= htmlspecialchars($error_message) ?></p>
		<p><a href="/">Return to home</a></p>
	</div>
</div>
<?php
include("includes/mfooter.php");
exit;
endif;
?>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/ol@10.4.0/ol.css">
<link rel="stylesheet" href="https://unpkg.com/ol-layerswitcher@4.1.2/dist/ol-layerswitcher.css">
<!-- featherlight.js ships globally via mheader.php, but its CSS does not -->
<link rel="stylesheet" href="/assets/js/featherlight/featherlight.css">
<link rel="stylesheet" href="<?= dsd_asset('/StraboFieldDatasetDetail/css/detail.css') ?>">

<div id="dataset-detail-root">
	<div id="dataset-detail-header">
		<div class="ddh-title">
			<h2>
				<span class="ddh-prefix">Dataset Details:</span>
				<span class="ddh-dataset"><?= htmlspecialchars($dataset_name ?: 'Untitled dataset') ?></span>
				<span class="ddh-sep">&ndash;</span>
				<span class="ddh-project"><?= htmlspecialchars($project_name ?: 'Untitled project') ?></span>
			</h2>
		</div>
		<div class="ddh-actions">
			<?php if (ExportAccess::canExport($db, (int)($_SESSION['userpkey'] ?? 0), $project_id, $owner_pkey)): ?>
			<a class="ddh-whole" href="/fpl/<?= rawurlencode((string)$project_id) ?>?owner=<?= (int)$owner_pkey ?>">View whole project</a>
			<?php endif; ?>
			<select class="myDataSelect ddh-download" id="ddh-download-select" aria-label="Download dataset">
				<option value="" style="display:none;">Download</option>
				<option value="shapefile">Shapefile</option>
				<option value="kml">KMZ</option>
				<option value="xls">XLS</option>
				<option value="stereonet">Stereonet Mobile</option>
				<option value="fieldbook">Field Book</option>
				<option value="strat_sections">Strat Section(s)</option>
				<option value="download_images">Download Photos</option>
				<option value="sample_list">Sample List</option>
				<?php if ((int)$_SESSION['userpkey'] === 3): ?>
				<option value="dev_sample_list">Dev Sample List</option>
				<?php endif; ?>
				<option value="gpkg">GeoPackage</option>
				<option value="geojson">GeoJSON</option>
				<option value="gems">USGS GeMS</option>
				<option value="image_basemaps">Image Basemaps</option>
			</select>
		</div>
	</div>
	<div id="dataset-detail-body">
		<div id="map" aria-label="Dataset map"></div>
		<aside id="dataset-sidebar" class="dataset-sidebar" aria-hidden="true">
			<!-- Phase 3 will render sidebar content here -->
		</aside>
	</div>
</div>

<script>
window.DATASET_DETAIL_CONFIG = {
	dataset_id: <?= (int)$dataset_id ?>,
	project_id: <?= json_encode($project_id) ?>,
	owner_pkey: <?= (int)$owner_pkey ?>,
	dataset_name: <?= json_encode($dataset_name) ?>,
	project_name: <?= json_encode($project_name) ?>,
	is_public: <?= $is_public ? 'true' : 'false' ?>,
	highlight_spot_id: <?= json_encode($highlight_spot_id) ?>
};
</script>
<script src="https://cdn.jsdelivr.net/npm/ol@10.4.0/dist/ol.js"></script>
<script src="https://unpkg.com/ol-layerswitcher@4.1.2/dist/ol-layerswitcher.js"></script>
<script src="<?= dsd_asset('/StraboFieldDatasetDetail/js/basemaps.js') ?>"></script>
<script src="<?= dsd_asset('/StraboFieldDatasetDetail/js/symbology.js') ?>"></script>
<script src="<?= dsd_asset('/assets/js/fieldvocab_display.js') ?>"></script>
<script src="<?= dsd_asset('/StraboFieldDatasetDetail/js/sidebar.js') ?>"></script>
<script src="<?= dsd_asset('/StraboFieldDatasetDetail/js/spots.js') ?>"></script>
<script src="<?= dsd_asset('/StraboFieldDatasetDetail/js/image_basemap.js') ?>"></script>
<script src="<?= dsd_asset('/StraboFieldDatasetDetail/js/strat_section.js') ?>"></script>
<script src="<?= dsd_asset('/StraboFieldDatasetDetail/js/downloads.js') ?>"></script>
<script src="<?= dsd_asset('/StraboFieldDatasetDetail/js/detail.js') ?>"></script>

<?php
include("includes/mfooter.php");
?>
