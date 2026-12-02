<?php
/**
 * File: field_copy.php
 * Description: "Copy Project" and "Copy Dataset" for My Field Data
 *              (StraboField data management tools, phase 1, 2026-12-01).
 *
 *              ?p=<project id>   says what a copy will hold and asks once.
 *                                The button posts back here; the copy then
 *                                runs in the background (FieldCopyJob).
 *              ?d=<dataset id>   the same for one dataset, with the choice of
 *                                the project the copy goes into: the one it
 *                                is in, or another project of the account.
 *              ?job=<pkey>       shows the copy's progress from
 *                                field_copy_status.php, then the result.
 *
 *              Only a project's owner can copy it or its datasets, inside
 *              the same account. The original is only read.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */
include("logincheck.php");
include("prepare_connections.php");
require_once("includes/fieldcopy/FieldCopyJob.php");

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$projectId = (string)($_REQUEST['p'] ?? '');
if (!preg_match('/^\d{1,18}$/', $projectId)) $projectId = '';
$datasetId = (string)($_REQUEST['d'] ?? '');
if (!preg_match('/^\d{1,18}$/', $datasetId)) $datasetId = '';
$targetId = (string)($_POST['target'] ?? '');
if (!preg_match('/^\d{1,18}$/', $targetId)) $targetId = '';
$error = '';
// Where the user goes on to once the copy is made. Organize Datasets sends people here to copy
// first; they continue in the copy instead of starting over on My StraboField Data.
$then = (($_REQUEST['then'] ?? '') === 'organize' && $datasetId === '') ? 'organize' : '';
$thenQuery = $then !== '' ? '&then=' . $then : '';

// The button on the asking page.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	if (!FieldCopyJob::tokenOk($_POST['csrf'] ?? null)) {
		$error = "This page was open too long. Please try again.";
	} elseif ($projectId === '' && $datasetId === '') {
		$error = "No project was given.";
	} elseif ($datasetId !== '' && $targetId === '') {
		$error = "Please choose the project to copy the dataset into.";
	} else {
		$started = $datasetId !== ''
			? FieldCopyJob::startDataset($db, $neodb, $userpkey, $datasetId, $targetId)
			: FieldCopyJob::start($db, $neodb, $userpkey, $projectId);
		if (!empty($started['job']) && empty($started['error'])) { header('Location: /field_copy?job=' . (int)$started['job'] . $thenQuery); exit(); }
		$error = (string)($started['error'] ?? 'The copy could not be started.');
	}
}
$token = FieldCopyJob::token();
session_write_close();

$ready = FieldCopyJob::tableReady($db);
$job = null; $view = null; $summary = null; $active = null; $dsummary = null; $projects = array();
if ($ready && isset($_GET['job'])) {
	$job = FieldCopyJob::get($db, (int)$_GET['job'], $userpkey);
	if ($job) $view = FieldCopyJob::view($job);
} elseif ($ready && $datasetId !== '') {
	$fc = new FieldCopy($db, $neodb);
	$dsummary = $fc->summaryDataset($userpkey, $datasetId);
	if ($dsummary) $projects = $fc->projectsOf($userpkey);
	$active = FieldCopyJob::activeFor($db, $userpkey);
} elseif ($ready && $projectId !== '') {
	$fc = new FieldCopy($db, $neodb);
	$summary = $fc->summary($userpkey, $projectId);
	$active = FieldCopyJob::activeFor($db, $userpkey);
}
$mode = $view ? 'job' : ($dsummary ? 'askdataset' : ($summary ? 'ask' : 'none'));
$isDataset = $mode === 'askdataset' || ($view && $view['kind'] === 'dataset') || ($mode === 'none' && $datasetId !== '');
$plural = function ($n, $one, $many = null) { return number_format($n) . ' ' . ($n == 1 ? $one : ($many ?? $one . 's')); };
$size = function ($bytes) {
	if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 1) . ' GB';
	if ($bytes >= 1048576) return number_format($bytes / 1048576, 0) . ' MB';
	return $bytes > 0 ? '< 1 MB' : '0 MB';
};

include("includes/mheader.php");
?>

<style>
.fc-card { margin: 0 0 1.5em 0; padding: 1em 1.25em; border-radius: 6px; background: rgba(255,255,255,0.06); border-left: 4px solid #6fbf73; line-height: 1.55; }
.fc-card.warn { border-left-color: #f0ad4e; }
.fc-card.fail { border-left-color: #e44c65; }
.fc-card p:last-child, .fc-card ul:last-child { margin-bottom: 0; }
.fc-facts { margin: 0 0 0.8em 0; padding: 0; list-style: none; }
.fc-facts li { padding: 0.15em 0; }
.fc-facts strong { display: inline-block; min-width: 7em; color: rgba(255,255,255,0.75); }
.fc-notes { margin: 0 0 0 1.25em; }
.fc-notes li { padding: 0.15em 0; }
.fc-target { margin: 0 0 1.5em 0; max-width: 34em; }
.fc-target label { margin-bottom: 0.4em; }
.fc-muted { color: rgba(255,255,255,0.65); font-size: 0.92em; }
.fc-spinner { display: inline-block; width: 1em; height: 1em; margin-right: 0.5em; vertical-align: -0.15em; border: 2px solid rgba(255,255,255,0.25); border-top-color: #fff; border-radius: 50%; animation: fc-spin 0.9s linear infinite; }
@keyframes fc-spin { to { transform: rotate(360deg); } }
.fc-bar { position: relative; height: 14px; margin: 0.6em 0 0.4em 0; border-radius: 7px; background: rgba(255,255,255,0.12); overflow: hidden; }
.fc-bar-fill { position: absolute; left: 0; top: 0; bottom: 0; width: 0; background: #6fbf73; transition: width 0.4s ease; }
.fc-bar-fill.pulse { width: 100%; background: linear-gradient(90deg, rgba(111,191,115,0.25), rgba(111,191,115,0.8), rgba(111,191,115,0.25)); background-size: 200% 100%; animation: fc-pulse 1.4s linear infinite; }
@keyframes fc-pulse { from { background-position: 200% 0; } to { background-position: -200% 0; } }
.fc-note { min-height: 1.6em; font-size: 1.05em; }
.fc-elapsed { float: right; color: rgba(255,255,255,0.55); font-size: 0.9em; }
</style>

			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2><?php echo $isDataset ? 'Copy Dataset' : 'Copy Project'; ?></h2>
						</header>

<?php if ($error !== '') { ?>
						<div class="fc-card fail" id="fc-error-top"><p><?php echo $h($error); ?></p></div>
<?php } ?>

<?php if ($mode === 'none') { ?>
						<div class="fc-card warn" id="fc-none">
							<p><?php echo !$ready ? 'Copying is not set up on this server yet.'
								: (isset($_GET['job']) ? 'That copy was not found in your account.'
								: ($datasetId !== '' ? 'That dataset was not found in your account. Only a project\'s owner can copy its datasets.'
								: 'That project was not found in your account. Only a project\'s owner can copy it.')); ?></p>
						</div>
						<ul class="actions"><li><a href="/my_field_data" class="button primary">Back to My StraboField Data</a></li></ul>

<?php } elseif ($mode === 'askdataset') { ?>
						<div class="fc-card" id="fc-ask">
							<ul class="fc-facts">
								<li><strong>Dataset</strong> <?php echo $h($dsummary['name'] === '' ? '(unnamed dataset)' : $dsummary['name']); ?> <span class="fc-muted">in <?php echo $h($dsummary['project_name'] === '' ? '(unnamed project)' : $dsummary['project_name']); ?></span></li>
								<li><strong>Holds</strong> <span id="fc-holds"><?php echo $plural($dsummary['spots'], 'spot'); ?>, <?php echo $plural($dsummary['photos'], 'photo'); ?>
									<?php if ($dsummary['photo_files'] > 0) echo '(' . $h($size($dsummary['photo_bytes'])) . ')'; ?></span></li>
							</ul>
							<ul class="fc-notes">
								<li>The copy is a separate dataset with everything the original has: spots, photos, samples, photo maps and strat sections. The original dataset is not changed in any way.</li>
								<li>Copied into the same project, it is named "Copy of <?php echo $h($dsummary['name'] === '' ? 'Dataset' : $dsummary['name']); ?>" and its spots join the tags their originals are in.</li>
								<li>Copied into another project, its spots keep their tags there: a tag of the same name and kind is used, and a tag that project does not have yet is made.</li>
<?php if ($dsummary['along'] > 0) { ?>
								<li id="fc-along">Into another project, <?php echo $plural($dsummary['along'], 'spot'); ?> from other datasets of this project <?php echo $dsummary['along'] == 1 ? 'comes' : 'come'; ?> along in the copy<?php if ($dsummary['along_photos'] > 0) echo ', with ' . $plural($dsummary['along_photos'], 'photo'); ?>: spots of this dataset are drawn on their photos, belong to their strat sections or are their samples, and would be lost without them.</li>
<?php } ?>
								<li>Samples in the copy are listed in StraboSamples as samples of their own.</li>
<?php if ($dsummary['photos'] > $dsummary['photo_files']) { ?>
								<li><?php echo number_format($dsummary['photos'] - $dsummary['photo_files']); ?> photo<?php echo ($dsummary['photos'] - $dsummary['photo_files']) == 1 ? ' has' : 's have'; ?> not been uploaded from the app yet. The copy keeps the record of each, without a picture.</li>
<?php } ?>
							</ul>
						</div>
<?php if ($active) { ?>
						<div class="fc-card warn" id="fc-busy">
							<p>A copy is being made in your account already. <a href="/field_copy?job=<?php echo (int)$active->pkey; ?>">See its progress</a>, then come back for this one.</p>
						</div>
						<ul class="actions"><li><a href="/my_field_data" class="button">Back to My StraboField Data</a></li></ul>
<?php } else { ?>
						<form method="post" action="/field_copy" id="fc-form">
							<input type="hidden" name="csrf" value="<?php echo $h($token); ?>">
							<input type="hidden" name="d" value="<?php echo $h($datasetId); ?>">
							<div class="fc-target">
								<label for="fc-target">Copy into</label>
								<select name="target" id="fc-target">
									<option value="<?php echo $h($dsummary['project_id']); ?>" selected>This project (<?php echo $h($dsummary['project_name'] === '' ? 'unnamed project' : $dsummary['project_name']); ?>)</option>
<?php foreach ($projects as $pr) { if ((string)$pr['id'] === (string)$dsummary['project_id']) continue; ?>
									<option value="<?php echo $h($pr['id']); ?>"><?php echo $h($pr['name']); ?></option>
<?php } ?>
								</select>
							</div>
							<ul class="actions">
								<li><input type="submit" class="button primary" id="fc-go" value="Copy this dataset"></li>
								<li><a href="/my_field_data" class="button">Cancel</a></li>
							</ul>
						</form>
<?php } ?>

<?php } elseif ($mode === 'ask') { ?>
						<div class="fc-card" id="fc-ask">
							<ul class="fc-facts">
								<li><strong>Project</strong> <?php echo $h($summary['name'] === '' ? '(unnamed project)' : $summary['name']); ?></li>
								<li><strong>The copy</strong> Copy of <?php echo $h($summary['name'] === '' ? 'Project' : $summary['name']); ?> <span class="fc-muted">(you can rename it afterwards)</span></li>
								<li><strong>Holds</strong> <span id="fc-holds"><?php echo number_format($summary['datasets']); ?> dataset<?php echo $summary['datasets'] == 1 ? '' : 's'; ?>,
									<?php echo number_format($summary['spots']); ?> spot<?php echo $summary['spots'] == 1 ? '' : 's'; ?>,
									<?php echo number_format($summary['photos']); ?> photo<?php echo $summary['photos'] == 1 ? '' : 's'; ?>
									<?php if ($summary['photo_files'] > 0) echo '(' . $h($size($summary['photo_bytes'])) . ')'; ?></span></li>
							</ul>
							<ul class="fc-notes">
								<li>The copy is a separate project in your account with everything the original has: datasets, spots, photos, samples, tags, rock units, photo maps and strat sections.</li>
								<li>The original project is not changed in any way.</li>
								<li>The copy starts private and without collaborators or saved versions.</li>
								<li>Samples in the copy are listed in StraboSamples as samples of their own. Links from the original's samples to StraboMicro or StraboExperimental data stay with the original.</li>
<?php if ($summary['photos'] > $summary['photo_files']) { ?>
								<li><?php echo number_format($summary['photos'] - $summary['photo_files']); ?> photo<?php echo ($summary['photos'] - $summary['photo_files']) == 1 ? ' has' : 's have'; ?> not been uploaded from the app yet. The copy keeps the record of each, without a picture.</li>
<?php } ?>
							</ul>
						</div>
<?php if ($active) { ?>
						<div class="fc-card warn" id="fc-busy">
							<p>A copy is being made in your account already. <a href="/field_copy?job=<?php echo (int)$active->pkey; ?>">See its progress</a>, then come back for this one.</p>
						</div>
						<ul class="actions"><li><a href="/my_field_data" class="button">Back to My StraboField Data</a></li></ul>
<?php } else { ?>
						<form method="post" action="/field_copy" id="fc-form">
							<input type="hidden" name="csrf" value="<?php echo $h($token); ?>">
							<input type="hidden" name="p" value="<?php echo $h($projectId); ?>">
<?php if ($then !== '') { ?>
							<input type="hidden" name="then" value="<?php echo $h($then); ?>">
							<p class="fc-muted" id="fc-then">When the copy is ready, you go straight on to Organize Datasets in the copy.</p>
<?php } ?>
							<ul class="actions">
								<li><input type="submit" class="button primary" id="fc-go" value="Copy this project"></li>
								<li><a href="/my_field_data" class="button">Cancel</a></li>
							</ul>
						</form>
<?php } ?>

<?php } else { ?>
						<div class="fc-card" id="fc-job">
							<ul class="fc-facts">
								<li><strong><?php echo $isDataset ? 'Dataset' : 'Project'; ?></strong> <?php echo $h($view['source_name'] === '' ? ($isDataset ? '(unnamed dataset)' : '(unnamed project)') : $view['source_name']); ?></li>
							</ul>
						</div>

						<div class="fc-card" id="fc-progress" style="display:none">
							<p><span class="fc-spinner"></span><strong>Making your copy&hellip;</strong> <span class="fc-elapsed" id="fc-elapsed"></span></p>
							<div class="fc-bar"><div class="fc-bar-fill pulse" id="fc-bar"></div></div>
							<div class="fc-note" id="fc-note">Starting&hellip;</div>
							<p class="fc-muted">You can leave this page: the copy keeps going, and the new project appears on My StraboField Data when it is finished.</p>
						</div>

						<div class="fc-card" id="fc-done" style="display:none">
							<p><strong>Your copy is ready:</strong> <span id="fc-newname"></span></p>
							<p id="fc-counts"></p>
<?php if ($then === 'organize' && !$isDataset) { ?>
							<p>The copy is yours to reorganize: no phone or tablet has seen it, and the original stays as it is.</p>
							<ul class="actions">
								<li><a href="/my_field_data" class="button primary" id="fc-continue">Continue to Organize Datasets</a></li>
								<li><a href="/my_field_data" class="button" id="fc-back">Go to My StraboField Data</a></li>
							</ul>
<?php } else { ?>
							<ul class="actions"><li><a href="/my_field_data" class="button primary" id="fc-back">Go to My StraboField Data</a></li></ul>
<?php } ?>
						</div>

						<div class="fc-card fail" id="fc-failed" style="display:none">
							<p><strong>The copy could not be made.</strong></p>
							<p id="fc-error"></p>
							<ul class="actions">
								<li><a href="/field_copy?<?php echo $isDataset ? 'd=' . $h($job->source_dataset_id) : 'p=' . $h($job->source_project_id) . $h($thenQuery); ?>" class="button primary" id="fc-retry">Try again</a></li>
								<li><a href="/my_field_data" class="button">Back to My StraboField Data</a></li>
							</ul>
						</div>

						<script>
						var fcFirst = <?php echo json_encode($view); ?>;
						var fcStatusUrl = '/field_copy_status?job=' + <?php echo (int)$view['job']; ?>;
						var fcStages = <?php echo json_encode(FieldCopyJob::$stages); ?>;
						var fcFinished = false, fcLastElapsed = 0, fcTick = Date.now();
						function fcFmt(sec) { sec = Math.max(0, Math.round(sec)); var m = Math.floor(sec / 60), s = sec % 60; return (m ? m + 'm ' : '') + s + 's'; }
						function fcNum(n) { return Number(n || 0).toLocaleString(); }
						function fcShow(id) {
							['fc-progress', 'fc-done', 'fc-failed'].forEach(function (x) { document.getElementById(x).style.display = x === id ? '' : 'none'; });
						}
						function fcRender(d) {
							if (d.state === 'done') {
								fcFinished = true;
								document.getElementById('fc-newname').textContent = d.new_name || '';
								var fcGo = document.getElementById('fc-continue');
								if (fcGo && /^\d+$/.test(String(d.new_project_id || ''))) fcGo.href = '/field_organize?p=' + d.new_project_id + '&go=1';
								var c = d.counts || {}, t = (d.kind === 'dataset' ? '' : fcNum(c.datasets) + (c.datasets == 1 ? ' dataset, ' : ' datasets, ')) + fcNum(c.spots) + (c.spots == 1 ? ' spot, ' : ' spots, ')
									+ fcNum(c.photos) + (c.photos == 1 ? ' photo' : ' photos') + ' copied in ' + fcFmt(d.elapsed) + '.';
								if (c.along > 0) t += ' ' + fcNum(c.along) + (c.along == 1 ? ' of the spots came' : ' of the spots came') + ' along from other datasets.';
								if (c.tags > 0) t += ' The copied spots are in ' + fcNum(c.tags) + (c.tags == 1 ? ' tag' : ' tags') + (c.tags_made > 0 ? ' (' + fcNum(c.tags_made) + ' newly made in that project).' : '.');
								if (c.missing_files > 0) t += ' ' + fcNum(c.missing_files) + (c.missing_files == 1 ? ' photo was' : ' photos were') + ' never uploaded from the app, so the copy has the record without a picture.';
								document.getElementById('fc-counts').textContent = t;
								fcShow('fc-done');
								return;
							}
							if (d.state === 'failed') {
								fcFinished = true;
								document.getElementById('fc-error').textContent = d.error || '';
								fcShow('fc-failed');
								return;
							}
							fcShow('fc-progress');
							var bar = document.getElementById('fc-bar'), note = fcStages[d.stage] || 'Starting…';
							if (d.stage === 'spots' && d.total > 0) {
								bar.className = 'fc-bar-fill'; bar.style.width = Math.max(2, Math.round(100 * d.done / d.total)) + '%';
								note += ': ' + fcNum(d.done) + ' of ' + fcNum(d.total) + ' spots';
							} else { bar.className = 'fc-bar-fill pulse'; bar.style.width = ''; }
							document.getElementById('fc-note').textContent = note;
							fcLastElapsed = d.elapsed || 0; fcTick = Date.now();
						}
						function fcPoll(delay) {
							setTimeout(function () {
								if (fcFinished) return;
								var xhr = new XMLHttpRequest();
								xhr.open('GET', fcStatusUrl + '&_=' + Date.now(), true);
								xhr.onload = function () {
									var d = null;
									try { d = JSON.parse(xhr.responseText); } catch (e) {}
									if (d && d.found) fcRender(d);
									if (!fcFinished) fcPoll(1000);
								};
								xhr.onerror = function () { fcPoll(3000); };
								xhr.send();
							}, delay);
						}
						fcRender(fcFirst);
						if (!fcFinished) {
							fcPoll(700);
							setInterval(function () { if (!fcFinished) document.getElementById('fc-elapsed').textContent = fcFmt(fcLastElapsed + (Date.now() - fcTick) / 1000); }, 500);
						}
						</script>
<?php } ?>

						<div class="bottomSpacer"></div>

					</div>
				</div>

<?php
include("includes/mfooter.php");
?>
