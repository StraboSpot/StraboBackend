<?php
/**
 * File: field_organize.php
 * Description: "Organize Datasets" for My Field Data (StraboField data
 *              management tools, phase 2, 2026-12-02): merge datasets of a
 *              project, move chosen spots into another dataset (an existing
 *              one or a new one), and undo the latest change.
 *
 *              ?p=<project id>        asks first: copy the project and work in
 *                                     the copy (recommended), or reorganize
 *                                     this project. Says why.
 *              ?p=<project id>&go=1   the tools: Merge datasets, Move spots,
 *                                     and the project's earlier changes with
 *                                     Undo on the latest.
 *              ?p=<project id>&spots=1  the project's spots by dataset, as
 *                                     JSON for the Move spots list.
 *              ?job=<pkey>            a change's progress from
 *                                     field_organize_status.php, then what it
 *                                     did, with Undo.
 *
 *              A change runs in the background (FieldOrganizeJob) after a
 *              version of the project is saved. Only a project's owner, and
 *              only a project without active collaborators.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */
include("logincheck.php");
include("prepare_connections.php");
require_once("includes/fieldorganize/FieldOrganizeJob.php");

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$projectId = (string)($_REQUEST['p'] ?? '');
if (!preg_match('/^\d{1,18}$/', $projectId)) $projectId = '';
$ready = FieldOrganizeJob::tableReady($db);
$fo = new FieldOrganize($db, $neodb);
$error = '';
$together = null;   // set when the page must ask about spots that belong with the chosen ones

// The project's spots by dataset, for the Move spots list.
if (isset($_GET['spots'])) {
	session_write_close();
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	$out = array('datasets' => array());
	if ($ready && $projectId !== '' && $fo->refusal($userpkey, $projectId) === null) {
		$by = array();
		foreach ($fo->datasets($userpkey, $projectId) as $d) $by[$d['id']] = array('id' => $d['id'], 'name' => $d['name'], 'spots' => array());
		// What the filters ask of a spot rides along: the kinds of data it holds and its tags, as places in two lists.
		$facts = $fo->filterFacts($userpkey, $projectId);
		$out['kinds'] = $facts['kinds'];
		$out['tags'] = $facts['tags'];
		foreach ($fo->spots($userpkey, $projectId) as $s) {
			if (!isset($by[$s['dataset']])) continue;
			$f = isset($facts['spots'][$s['id']]) ? $facts['spots'][$s['id']] : array('kinds' => array(), 'tags' => array());
			$by[$s['dataset']]['spots'][] = array($s['id'], $s['name'] === '' ? '(unnamed spot)' : $s['name'], $s['type'], $s['date'], $s['photos'], $s['samples'], $f['kinds'], $f['tags']);
		}
		foreach ($by as $k => $d) {
			usort($d['spots'], function ($a, $b) { return strnatcasecmp($a[1], $b[1]) ?: strcmp($a[0], $b[0]); });
			$out['datasets'][] = $d;
		}
	}
	// A large project's list is several MB of repeating text: send it packed where the browser takes that.
	if (function_exists('ob_gzhandler') && !ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
	echo json_encode($out);
	exit();
}

// The buttons.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$action = (string)($_POST['action'] ?? '');
	$started = null;
	if (!FieldOrganizeJob::tokenOk($_POST['csrf'] ?? null)) {
		$error = "This page was open too long. Please try again.";
	} elseif ($action === 'undo') {
		$started = FieldOrganizeJob::startUndo($db, $neodb, $userpkey, (int)($_POST['job'] ?? 0));
	} elseif ($projectId === '') {
		$error = "No project was given.";
	} elseif ($action === 'merge') {
		$sources = array();
		foreach ((array)($_POST['sources'] ?? array()) as $id) if (is_string($id) && preg_match('/^\d{1,18}$/', $id)) $sources[] = $id;
		$started = FieldOrganizeJob::startMerge($db, $neodb, $userpkey, $projectId, $sources, (string)($_POST['target'] ?? ''));
	} elseif ($action === 'move') {
		$chosen = array();
		foreach (explode(',', (string)($_POST['spots'] ?? '')) as $id) if (preg_match('/^\d{1,18}$/', $id)) $chosen[$id] = true;
		$chosen = array_map('strval', array_keys($chosen));
		$target = (string)($_POST['target'] ?? '');
		if (!preg_match('/^\d{1,18}$/', $target)) $target = '';
		$newName = FieldOrganize::cleanName($_POST['new_name'] ?? '');
		$answer = (string)($_POST['together'] ?? '');
		$why = FieldOrganizeJob::obstacle($db, $neodb, $userpkey, $projectId);
		if ($why !== null) {
			$error = $why;
		} elseif (!$chosen) {
			$error = "Please choose the spots to move.";
		} elseif ($target === '' && $newName === '') {
			$error = "Please give the new dataset a name.";
		} else {
			$all = $fo->spots($userpkey, $projectId);
			$along = $fo->companions($all, $chosen, $target === '' ? null : $target);
			if ($along && $answer !== 'yes' && $answer !== 'no') {
				// Ask before spots that belong together are separated.
				$names = array();
				foreach ($along as $id) $names[] = $all[$id]['name'] === '' ? '(unnamed spot)' : $all[$id]['name'];
				$together = array('chosen' => $chosen, 'along' => $along, 'names' => $names, 'target' => $target, 'new_name' => $newName);
			} else {
				if ($along && $answer === 'yes') $chosen = array_merge($chosen, $along);
				$started = FieldOrganizeJob::startMove($db, $neodb, $userpkey, $projectId, $chosen, $target, $newName);
			}
		}
	} else {
		$error = "That button is not known here.";
	}
	if ($started !== null) {
		if (!empty($started['job']) && empty($started['error'])) { header('Location: /field_organize?job=' . (int)$started['job']); exit(); }
		$error = (string)($started['error'] ?? 'The change could not be started.');
	}
}
$token = FieldOrganizeJob::token();
session_write_close();

$job = null; $view = null; $project = null; $refusal = null; $datasets = array(); $history = array(); $undoable = null; $active = null;
if ($ready && isset($_GET['job'])) {
	$job = FieldOrganizeJob::get($db, (int)$_GET['job'], $userpkey);
	if ($job) $view = FieldOrganizeJob::view($db, $job);
} elseif ($ready && $projectId !== '') {
	$refusal = $fo->refusal($userpkey, $projectId);
	$project = $fo->project($userpkey, $projectId);
	if ($refusal === null && $project) {
		$datasets = $fo->datasets($userpkey, $projectId);
		$history = FieldOrganizeJob::history($db, $userpkey, $projectId);
		$undoable = FieldOrganizeJob::undoable($db, $userpkey, $projectId);
		$active = FieldOrganizeJob::activeFor($db, $userpkey);
	}
}
// A copy made on the site that no device has uploaded to since: nobody is asked to copy it again.
$freshCopy = null;
if ($ready && $project && $refusal === null) {
	$made = $db->get_row_prepared("select source_name, extract(epoch from finished_at)::bigint as at from field_copy
		where user_pkey = $1 and new_project_id = $2 and kind = 'project' and status = 'done' order by pkey desc limit 1", array($userpkey, (string)$projectId));
	if ($made && (int)$project['uploaded'] <= (int)$made->at + 60) $freshCopy = array('source' => (string)$made->source_name, 'at' => (int)$made->at);
}
$showTools = isset($_REQUEST['go']) || $_SERVER['REQUEST_METHOD'] === 'POST' || $freshCopy !== null;
if ($view) $mode = 'job';
elseif (!$ready || !$project) $mode = 'none';
elseif ($refusal !== null) $mode = 'refused';
elseif ($together) $mode = 'together';
else $mode = $showTools ? 'tools' : 'choose';
$plural = function ($n, $one, $many = null) { return number_format($n) . ' ' . ($n == 1 ? $one : ($many ?? $one . 's')); };
$projectName = $project ? ($project['name'] === '' ? '(unnamed project)' : $project['name']) : '';
$spotTotal = 0;
foreach ($datasets as $d) $spotTotal += $d['spots'];

include("includes/mheader.php");
?>

<style>
.fo-card { margin: 0 0 1.5em 0; padding: 1em 1.25em; border-radius: 6px; background: rgba(255,255,255,0.06); border-left: 4px solid #6fbf73; line-height: 1.55; }
.fo-card.warn { border-left-color: #f0ad4e; }
.fo-card.fail { border-left-color: #e44c65; }
.fo-card.plain { border-left-color: rgba(255,255,255,0.25); }
.fo-card h3 { margin: 0 0 0.5em 0; }
.fo-card p:last-child, .fo-card ul:last-child, .fo-card form:last-child { margin-bottom: 0; }
.fo-facts { margin: 0 0 0.8em 0; padding: 0; list-style: none; }
.fo-facts li { padding: 0.15em 0; }
.fo-facts strong { display: inline-block; min-width: 7em; color: rgba(255,255,255,0.75); }
.fo-notes { margin: 0 0 0.8em 1.25em; }
.fo-notes li { padding: 0.15em 0; }
.fo-muted { color: rgba(255,255,255,0.65); font-size: 0.92em; }
.fo-choices { display: flex; flex-wrap: wrap; gap: 1em; margin: 0 0 1.5em 0; }
.fo-choice { flex: 1 1 18em; padding: 1em 1.25em; border-radius: 6px; background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.15); }
.fo-choice.best { border-color: #6fbf73; }
.fo-choice h3 { margin: 0 0 0.4em 0; }
.fo-choice p { margin: 0 0 0.9em 0; }
.fo-row { display: flex; flex-wrap: wrap; align-items: center; gap: 0.6em 1em; margin: 0 0 0.9em 0; }
.fo-row label { margin: 0; }
.fo-row select, .fo-row input[type=text] { width: auto; min-width: 16em; max-width: 100%; }
.fo-checks { margin: 0 0 0.9em 0; padding: 0; list-style: none; }
.fo-checks li { padding: 0.1em 0; }
.fo-ds { margin: 0 0 0.5em 0; border: 1px solid rgba(255,255,255,0.15); border-radius: 6px; }
.fo-ds-head { display: flex; align-items: center; gap: 0.75em; padding: 0.5em 0.9em; cursor: pointer; user-select: none; }
.fo-ds-head:hover { background: rgba(255,255,255,0.05); }
.fo-ds-name { flex: 1 1 auto; font-weight: 600; }
.fo-ds-arrow { display: inline-block; width: 1em; transition: transform 0.15s ease; }
.fo-ds.open .fo-ds-arrow { transform: rotate(90deg); }
.fo-ds-body { display: none; padding: 0 0.9em 0.6em 0.9em; max-height: 28em; overflow: auto; color-scheme: dark; }
.fo-ds.open .fo-ds-body { display: block; }
.fo-spots { width: 100%; margin: 0; border-collapse: collapse; font-size: 0.95em; }
.fo-spots th { text-align: left; font-weight: 400; color: rgba(255,255,255,0.6); padding: 0.3em 0.6em 0.3em 0; border-bottom: 1px solid rgba(255,255,255,0.15); position: sticky; top: 0; background: #2e3141; }
.fo-spots td { padding: 0.25em 0.6em 0.25em 0; border-bottom: 1px solid rgba(255,255,255,0.07); }
.fo-spots tr.on td { background: rgba(111,191,115,0.12); }
.fo-spots td.num, .fo-spots th.num { text-align: right; }
.fo-spots label { margin: 0; }
.fo-filters { margin: 0 0 1em 0; padding: 0.8em 0.9em 0.6em 0.9em; border: 1px solid rgba(255,255,255,0.15); border-radius: 6px; }
.fo-filters h4 { margin: 0 0 0.5em 0; font-size: 1em; }
.fo-filter-row { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 0.6em 0.9em; margin: 0 0 0.6em 0; }
.fo-f { flex: 1 1 11em; min-width: 9em; }
.fo-f.narrow { flex: 0 1 10.5em; }
.fo-f > label { display: block; margin: 0 0 0.2em 0; font-size: 0.85em; font-weight: 400; color: rgba(255,255,255,0.6); }
.fo-f input[type="text"], .fo-f input[type="date"], .fo-f select { width: 100%; height: 2.4em; line-height: 1.2; padding: 0 0.6em; color-scheme: dark; }
.fo-filter-row.checks { align-items: center; gap: 0.3em 1.2em; }
.fo-filter-row.checks label { margin: 0; }
.fo-filter-row.result { align-items: center; margin-bottom: 0; }
.fo-filter-row.result .fo-count { flex: 1 1 14em; }
.fo-filter-row.result .button { margin: 0; }
.fo-none { margin: 0.5em 0 0 0; }
.fo-bar-move { position: sticky; bottom: 0; z-index: 5; margin: 1em -1.25em -1em -1.25em; padding: 0.8em 1.25em; background: #2e3141; border-top: 1px solid rgba(255,255,255,0.2); border-radius: 0 0 6px 0; }
.fo-bar-move .fo-row { margin: 0; }
.fo-history { margin: 0; padding: 0; list-style: none; }
.fo-history li { padding: 0.3em 0; border-bottom: 1px solid rgba(255,255,255,0.07); }
.fo-history li:last-child { border-bottom: none; }
.fo-history .day { display: inline-block; min-width: 9.5em; color: rgba(255,255,255,0.6); }
.fo-history .undone { color: rgba(255,255,255,0.5); text-decoration: line-through; }
.fo-history form { display: inline; margin: 0 0 0 0.75em; }
.fo-spinner { display: inline-block; width: 1em; height: 1em; margin-right: 0.5em; vertical-align: -0.15em; border: 2px solid rgba(255,255,255,0.25); border-top-color: #fff; border-radius: 50%; animation: fo-spin 0.9s linear infinite; }
@keyframes fo-spin { to { transform: rotate(360deg); } }
.fo-bar { position: relative; height: 14px; margin: 0.6em 0 0.4em 0; border-radius: 7px; background: rgba(255,255,255,0.12); overflow: hidden; }
.fo-bar-fill { position: absolute; left: 0; top: 0; bottom: 0; width: 0; background: #6fbf73; transition: width 0.4s ease; }
.fo-bar-fill.pulse { width: 100%; background: linear-gradient(90deg, rgba(111,191,115,0.25), rgba(111,191,115,0.8), rgba(111,191,115,0.25)); background-size: 200% 100%; animation: fo-pulse 1.4s linear infinite; }
@keyframes fo-pulse { from { background-position: 200% 0; } to { background-position: -200% 0; } }
.fo-note { min-height: 1.6em; font-size: 1.05em; }
.fo-elapsed { float: right; color: rgba(255,255,255,0.55); font-size: 0.9em; }
</style>

			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>Organize Datasets</h2>
						</header>

<?php if ($error !== '') { ?>
						<div class="fo-card fail" id="fo-error-top"><p><?php echo $h($error); ?></p></div>
<?php } ?>

<?php if ($mode === 'none') { ?>
						<div class="fo-card warn" id="fo-none">
							<p><?php echo !$ready ? 'Organizing datasets is not set up on this server yet.'
								: (isset($_GET['job']) ? 'That change was not found in your account.'
								: 'That project was not found in your account. Only a project\'s owner can reorganize it.'); ?></p>
						</div>
						<ul class="actions"><li><a href="/my_field_data" class="button primary">Back to My StraboField Data</a></li></ul>

<?php } elseif ($mode === 'refused') { ?>
						<div class="fo-card warn" id="fo-refused">
							<ul class="fo-facts"><li><strong>Project</strong> <?php echo $h($projectName); ?></li></ul>
							<p><?php echo $h($refusal); ?></p>
							<p>You can still copy the project and reorganize the copy: a copy has no collaborators.</p>
						</div>
						<ul class="actions">
							<li><a href="/field_copy?p=<?php echo $h($projectId); ?>&amp;then=organize" class="button primary">Copy this project</a></li>
							<li><a href="/my_field_data" class="button">Back to My StraboField Data</a></li>
						</ul>

<?php } elseif ($mode === 'choose') { ?>
						<div class="fo-card plain" id="fo-choose">
							<ul class="fo-facts">
								<li><strong>Project</strong> <?php echo $h($projectName); ?></li>
								<li><strong>Holds</strong> <?php echo $plural(count($datasets), 'dataset'); ?>, <?php echo $plural($spotTotal, 'spot'); ?></li>
							</ul>
							<p>Here you can merge datasets into one, and move chosen spots into another dataset or a new one. Spots keep everything they have: photos, samples, tags and measurements.</p>
						</div>

						<div class="fo-card warn" id="fo-warning">
							<p><strong>StraboField devices will not automatically download new changes.</strong> If changes are made in this project on a mobile device and uploaded to the server, they will overwrite these dataset edits. To access changes made here on a mobile device, download the project from the server.</p>
							<ul class="fo-facts">
								<li><strong>Last upload</strong> <?php echo $project['uploaded'] > 0 ? $h(date("F j, Y, g:i a T", $project['uploaded'])) . ' <span class="fo-muted">(from the app or the website)</span>' : 'not known'; ?></li>
							</ul>
							<p>A copy of the project has none of this risk: no device has seen it, so nothing can undo your work in it, and the original stays as it is.</p>
						</div>

						<div class="fo-choices">
							<div class="fo-choice best">
								<h3>Copy this project first</h3>
								<p>Recommended. Makes "Copy of <?php echo $h($projectName); ?>" with everything in it, photos included. When it is ready, you continue here in the copy.</p>
								<a href="/field_copy?p=<?php echo $h($projectId); ?>&amp;then=organize" class="button primary" id="fo-copy-first">Copy this project first</a>
							</div>
							<div class="fo-choice">
								<h3>Reorganize this project</h3>
								<p>Upload from every device first. Afterwards, download the project fresh on every device before anybody works in it again.</p>
								<a href="/field_organize?p=<?php echo $h($projectId); ?>&amp;go=1" class="button" id="fo-go">Reorganize this project</a>
							</div>
						</div>
						<ul class="actions"><li><a href="/my_field_data" class="button">Back to My StraboField Data</a></li></ul>

<?php } elseif ($mode === 'together') { ?>
						<div class="fo-card warn" id="fo-together">
							<p><strong><?php echo count($together['along']) == 1 ? 'One more spot belongs' : $plural(count($together['along']), 'more spot') . ' belong'; ?> with the <?php echo count($together['chosen']) == 1 ? 'spot' : $plural(count($together['chosen']), 'spot'); ?> you chose.</strong></p>
							<p><?php echo count($together['along']) == 1 ? 'It is' : 'They are'; ?> tied to them and would stay behind in the old dataset: a spot drawn on a photo and the spot that holds the photo, a sample and the spot it was taken at, the parts of a strat section.</p>
							<ul class="fo-notes">
<?php foreach (array_slice($together['names'], 0, 12) as $n) { ?>
								<li><?php echo $h($n); ?></li>
<?php } if (count($together['names']) > 12) { ?>
								<li>and <?php echo number_format(count($together['names']) - 12); ?> more</li>
<?php } ?>
							</ul>
							<p class="fo-muted">Spots in different datasets of one project still work together in the app. Keeping them in one dataset keeps them together when a dataset is exported, copied or moved to another project.</p>
						</div>
						<form method="post" action="/field_organize" id="fo-together-form">
							<input type="hidden" name="csrf" value="<?php echo $h($token); ?>">
							<input type="hidden" name="p" value="<?php echo $h($projectId); ?>">
							<input type="hidden" name="action" value="move">
							<input type="hidden" name="spots" value="<?php echo $h(implode(',', $together['chosen'])); ?>">
							<input type="hidden" name="target" value="<?php echo $h($together['target']); ?>">
							<input type="hidden" name="new_name" value="<?php echo $h($together['new_name']); ?>">
							<input type="hidden" name="together" id="fo-together-answer" value="">
							<ul class="actions">
								<li><input type="submit" class="button primary" id="fo-together-yes" value="Move them together" onclick="document.getElementById('fo-together-answer').value='yes'"></li>
								<li><input type="submit" class="button" id="fo-together-no" value="Move only what I chose" onclick="document.getElementById('fo-together-answer').value='no'"></li>
								<li><a href="/field_organize?p=<?php echo $h($projectId); ?>&amp;go=1" class="button">Cancel</a></li>
							</ul>
						</form>

<?php } elseif ($mode === 'tools') { ?>
						<div class="fo-card plain" id="fo-project">
							<ul class="fo-facts">
								<li><strong>Project</strong> <?php echo $h($projectName); ?></li>
								<li><strong>Holds</strong> <?php echo $plural(count($datasets), 'dataset'); ?>, <?php echo $plural($spotTotal, 'spot'); ?></li>
							</ul>
							<?php if ($freshCopy !== null) { ?>
							<p id="fo-fresh-copy">This is a copy<?php echo $freshCopy['source'] !== '' ? ' of ' . $h($freshCopy['source']) : ''; ?>, made <?php echo $h(date("F j, Y", $freshCopy['at'])); ?>. No phone or tablet has uploaded to it, so nothing can undo your work here, and the original stays as it is.</p>
							<p class="fo-muted">A version of the project is saved before every change, and the latest change can be undone.</p>
<?php } else { ?>
							<p class="fo-muted">A version of the project is saved before every change, and the latest change can be undone. Upload from every device before you start, and download the project fresh on every device afterwards.</p>
<?php } ?>
						</div>

<?php if ($active) { ?>
						<div class="fo-card warn" id="fo-busy">
							<p>A change to your datasets is being made. <a href="/field_organize?job=<?php echo (int)$active->pkey; ?>">See its progress</a>, then come back.</p>
						</div>
<?php } else { ?>

						<div class="fo-card" id="fo-merge">
							<h3>Merge datasets</h3>
<?php if (count($datasets) < 2) { ?>
							<p>This project has <?php echo count($datasets) == 1 ? 'one dataset' : 'no datasets'; ?>, so there is nothing to merge.</p>
<?php } else { ?>
							<p>Every spot of the datasets you check moves into the dataset you choose, and the checked datasets are removed.</p>
							<form method="post" action="/field_organize" id="fo-merge-form">
								<input type="hidden" name="csrf" value="<?php echo $h($token); ?>">
								<input type="hidden" name="p" value="<?php echo $h($projectId); ?>">
								<input type="hidden" name="action" value="merge">
								<div class="fo-row">
									<label for="fo-merge-target">Merge into</label>
									<select name="target" id="fo-merge-target">
<?php foreach ($datasets as $d) { ?>
										<option value="<?php echo $h($d['id']); ?>"><?php echo $h($d['name']); ?> (<?php echo $plural($d['spots'], 'spot'); ?>)</option>
<?php } ?>
									</select>
								</div>
								<ul class="fo-checks" id="fo-merge-sources">
<?php foreach ($datasets as $d) { ?>
									<li><input type="checkbox" name="sources[]" value="<?php echo $h($d['id']); ?>" id="fo-src-<?php echo $h($d['id']); ?>"><label for="fo-src-<?php echo $h($d['id']); ?>"><?php echo $h($d['name']); ?> <span class="fo-muted">(<?php echo $plural($d['spots'], 'spot'); ?>)</span></label></li>
<?php } ?>
								</ul>
								<ul class="actions"><li><input type="submit" class="button primary" id="fo-merge-go" value="Merge datasets" disabled></li></ul>
							</form>
<?php } ?>
						</div>

						<div class="fo-card" id="fo-move">
							<h3>Move spots</h3>
<?php if ($spotTotal == 0) { ?>
							<p>This project has no spots yet.</p>
<?php } else { ?>
							<p>Open a dataset, check the spots to move, then choose where they go. To find spots in a large project, narrow the lists with the filters; the spots you check stay checked when you change a filter.</p>
							<p class="fo-muted" id="fo-shift-tip">Tip: to check many spots that follow each other in the list, check the first one, then hold the Shift key and click the checkbox of the last one. Every spot in between is checked as well.</p>
							<div class="fo-filters" id="fo-filters" style="display:none">
								<h4>Find spots</h4>
								<div class="fo-filter-row">
									<div class="fo-f"><label for="fo-f-name">Name contains</label><input type="text" id="fo-f-name" autocomplete="off" maxlength="100"></div>
									<div class="fo-f narrow"><label for="fo-f-from">Dated from</label><input type="date" id="fo-f-from"></div>
									<div class="fo-f narrow"><label for="fo-f-to">Dated to</label><input type="date" id="fo-f-to"></div>
								</div>
								<div class="fo-filter-row">
									<div class="fo-f"><label for="fo-f-tag">Tag or rock unit</label><select id="fo-f-tag"><option value="">Any</option></select></div>
									<div class="fo-f"><label for="fo-f-data">Holds</label><select id="fo-f-data"><option value="">Anything</option></select></div>
									<div class="fo-f narrow"><label for="fo-f-geom">Kind</label><select id="fo-f-geom"><option value="">Any</option></select></div>
								</div>
								<div class="fo-filter-row checks">
									<span><input type="checkbox" id="fo-f-photos"><label for="fo-f-photos">Has photos</label></span>
									<span><input type="checkbox" id="fo-f-samples"><label for="fo-f-samples">Has samples</label></span>
									<span><input type="checkbox" id="fo-f-chosen"><label for="fo-f-chosen">Only the spots I have checked</label></span>
								</div>
								<div class="fo-filter-row result">
									<span class="fo-count" id="fo-f-count"></span>
									<button type="button" class="button small" id="fo-f-check" disabled>Check all shown</button>
									<button type="button" class="button small" id="fo-f-uncheck" disabled>Uncheck all shown</button>
									<button type="button" class="button small" id="fo-f-clear" disabled>Clear filters</button>
								</div>
								<p class="fo-muted fo-none" id="fo-f-none" style="display:none">No spot passes these filters.</p>
							</div>
							<div id="fo-lists"><p class="fo-muted"><span class="fo-spinner"></span>Reading the spots&hellip;</p></div>
							<form method="post" action="/field_organize" id="fo-move-form" class="fo-bar-move">
								<input type="hidden" name="csrf" value="<?php echo $h($token); ?>">
								<input type="hidden" name="p" value="<?php echo $h($projectId); ?>">
								<input type="hidden" name="action" value="move">
								<input type="hidden" name="spots" id="fo-move-spots" value="">
								<div class="fo-row">
									<label for="fo-move-target" id="fo-move-count">No spots chosen</label>
									<span class="fo-muted" id="fo-move-hidden" style="display:none"></span>
									<select name="target" id="fo-move-target">
										<option value="" disabled selected hidden>Move to&hellip;</option>
<?php foreach ($datasets as $d) { ?>
										<option value="<?php echo $h($d['id']); ?>"><?php echo $h($d['name']); ?></option>
<?php } ?>
										<option value="new">A new dataset&hellip;</option>
									</select>
									<input type="text" name="new_name" id="fo-move-name" maxlength="<?php echo FieldOrganize::NAME_MAX; ?>" placeholder="Name of the new dataset" style="display:none">
									<input type="submit" class="button primary" id="fo-move-go" value="Move spots" disabled>
								</div>
							</form>
<?php } ?>
						</div>
<?php } ?>

<?php if ($history) { ?>
						<div class="fo-card plain" id="fo-history">
							<h3>Changes made here</h3>
							<ul class="fo-history">
<?php foreach ($history as $hrow) { ?>
								<li><span class="day"><?php echo $h($hrow['day']); ?></span>
									<span class="<?php echo $hrow['undone'] ? 'undone' : ''; ?>"><?php echo $h($hrow['text']); ?></span><?php if ($hrow['undone']) echo ' <span class="fo-muted">(taken back)</span>'; ?>
<?php if (!$active && $undoable && (int)$undoable->pkey === $hrow['job']) { ?>
									<form method="post" action="/field_organize">
										<input type="hidden" name="csrf" value="<?php echo $h($token); ?>">
										<input type="hidden" name="action" value="undo">
										<input type="hidden" name="job" value="<?php echo (int)$hrow['job']; ?>">
										<input type="submit" class="button small" id="fo-undo" value="Undo">
									</form>
<?php } ?>
								</li>
<?php } ?>
							</ul>
						</div>
<?php } ?>
						<ul class="actions"><li><a href="/my_field_data" class="button">Back to My StraboField Data</a></li></ul>

						<script>
						(function () {
							// Merge: the dataset merged into cannot be one of those merged; the button wakes when one is checked.
							var mt = document.getElementById('fo-merge-target');
							if (mt) {
								var boxes = [].slice.call(document.querySelectorAll('#fo-merge-sources input'));
								var mergeGo = document.getElementById('fo-merge-go');
								var syncMerge = function () {
									var any = false;
									boxes.forEach(function (b) {
										var isTarget = b.value === mt.value;
										if (isTarget) b.checked = false;
										b.disabled = isTarget;
										b.parentNode.style.opacity = isTarget ? 0.45 : 1;
										if (b.checked) any = true;
									});
									mergeGo.disabled = !any;
								};
								mt.addEventListener('change', syncMerge);
								boxes.forEach(function (b) { b.addEventListener('change', syncMerge); });
								syncMerge();
							}

							// Move: the lists are built from JSON, a dataset's rows only when it is first opened.
							var lists = document.getElementById('fo-lists');
							if (!lists) return;
							var chosen = {}, count = 0, lastBox = null;
							var sets = [], filtering = false;   // every dataset's list; is any filter set
							var hiddenNote = document.getElementById('fo-move-hidden');
							var form = document.getElementById('fo-move-form'), target = document.getElementById('fo-move-target');
							var nameBox = document.getElementById('fo-move-name'), go = document.getElementById('fo-move-go');
							var label = document.getElementById('fo-move-count');
							function num(n) { return Number(n || 0).toLocaleString(); }
							function sync() {
								label.textContent = count === 0 ? 'No spots chosen' : 'Move ' + num(count) + (count === 1 ? ' chosen spot to' : ' chosen spots to');
								// A move takes every checked spot, the ones a filter hides too: say how many those are.
								var out = 0;
								if (filtering && count > 0) sets.forEach(function (ds) { ds.data.spots.forEach(function (s, i) { if (chosen[s[0]] && !ds.shown[i]) out++; }); });
								hiddenNote.textContent = out === 0 ? '' : (out === count ? (out === 1 ? 'It is' : 'All of them are') : num(out) + (out === 1 ? ' of them is' : ' of them are')) + ' not shown in the lists because of the filters.';
								hiddenNote.style.display = out === 0 ? 'none' : '';
								nameBox.style.display = target.value === 'new' ? '' : 'none';
								go.disabled = !(count > 0 && target.value !== '' && (target.value !== 'new' || nameBox.value.trim() !== ''));
							}
							function setBox(box, on) {
								if (box.checked !== on) box.checked = on;
								var id = box.value;
								if (on && !chosen[id]) { chosen[id] = true; count++; }
								if (!on && chosen[id]) { delete chosen[id]; count--; }
								box.parentNode.parentNode.className = on ? 'on' : '';
							}
							function headState(ds) {
								// "All" speaks for the spots shown; the count beside the name is every chosen spot of the dataset.
								var n = 0, inView = 0;
								ds.data.spots.forEach(function (s, i) { if (chosen[s[0]]) { n++; if (ds.shown[i]) inView++; } });
								ds.all.checked = inView > 0 && inView === ds.nShown;
								ds.all.indeterminate = inView > 0 && inView < ds.nShown;
								ds.picked.textContent = n > 0 ? num(n) + ' chosen' : '';
							}
							function build(ds) {
								if (ds.built) return;
								ds.built = true;
								var t = document.createElement('table'); t.className = 'fo-spots';
								t.innerHTML = '<thead><tr><th></th><th>Spot</th><th>Kind</th><th>Date</th><th class="num">Photos</th><th class="num">Samples</th></tr></thead>';
								var body = document.createElement('tbody');
								ds.boxes = []; ds.rows = [];
								ds.data.spots.forEach(function (s, i) {
									var tr = document.createElement('tr');
									if (!ds.shown[i]) tr.style.display = 'none';
									ds.rows.push(tr);
									var td = document.createElement('td');
									var box = document.createElement('input'); box.type = 'checkbox'; box.value = s[0]; box.id = 'fo-s-' + s[0];
									var lab = document.createElement('label'); lab.htmlFor = box.id; lab.innerHTML = '&nbsp;';
									td.appendChild(box); td.appendChild(lab); tr.appendChild(td);
									[s[1], s[2], s[3], s[4] > 0 ? num(s[4]) : '', s[5] > 0 ? num(s[5]) : ''].forEach(function (v, k) {
										var c = document.createElement('td'); c.textContent = v; if (k > 2) c.className = 'num'; tr.appendChild(c);
									});
									box.checked = !!chosen[s[0]]; if (box.checked) tr.className = 'on';
									// Shift and click: every spot from the one clicked before to this one gets that one's state.
									// (A browser does not pass a click with Shift on from the label to its box, so it is done here.)
									lab.addEventListener('mousedown', function (e) { if (e.shiftKey) e.preventDefault(); });
									lab.addEventListener('click', function (e) {
										if (!e.shiftKey) return;
										e.preventDefault();
										if (lastBox && lastBox.ds === ds) {
											var on = ds.boxes[lastBox.i].checked, a = Math.min(lastBox.i, i), b = Math.max(lastBox.i, i);
											for (var k = a; k <= b; k++) if (ds.shown[k]) setBox(ds.boxes[k], on);
										} else setBox(box, !box.checked);
										lastBox = { ds: ds, i: i };
										headState(ds); sync();
									});
									box.addEventListener('change', function () {
										setBox(box, box.checked);
										lastBox = { ds: ds, i: i };
										headState(ds); sync();
									});
									ds.boxes.push(box);
									body.appendChild(tr);
								});
								t.appendChild(body);
								ds.body.appendChild(t);
							}
							// Check or uncheck every spot of a dataset that the filters show.
							function checkShown(ds, on) {
								ds.data.spots.forEach(function (s, i) {
									if (!ds.shown[i]) return;
									if (ds.built) { setBox(ds.boxes[i], on); return; }
									if (on && !chosen[s[0]]) { chosen[s[0]] = true; count++; }
									if (!on && chosen[s[0]]) { delete chosen[s[0]]; count--; }
								});
							}

							// The filters. They only narrow what the lists show; a spot is checked by the user alone.
							var fName = document.getElementById('fo-f-name'), fFrom = document.getElementById('fo-f-from'), fTo = document.getElementById('fo-f-to');
							var fTag = document.getElementById('fo-f-tag'), fData = document.getElementById('fo-f-data'), fGeom = document.getElementById('fo-f-geom');
							var fPhotos = document.getElementById('fo-f-photos'), fSamples = document.getElementById('fo-f-samples'), fChosen = document.getElementById('fo-f-chosen');
							var fCount = document.getElementById('fo-f-count'), fNone = document.getElementById('fo-f-none');
							var fCheck = document.getElementById('fo-f-check'), fUncheck = document.getElementById('fo-f-uncheck'), fClear = document.getElementById('fo-f-clear');
							function applyFilters() {
								var q = fName.value.trim().toLowerCase(), from = fFrom.value, to = fTo.value;
								var tag = fTag.value, data = fData.value === '' ? -1 : Number(fData.value), geom = fGeom.value;
								var tagAt = tag === '' || tag === 'none' ? -1 : Number(tag);
								var photos = fPhotos.checked, samples = fSamples.checked, onlyChosen = fChosen.checked;
								filtering = q !== '' || from !== '' || to !== '' || tag !== '' || data >= 0 || geom !== '' || photos || samples || onlyChosen;
								var total = 0, shown = 0;
								sets.forEach(function (ds) {
									var n = 0;
									ds.data.spots.forEach(function (s, i) {
										var ok = true;
										if (filtering) {
											if (q !== '' && String(s[1]).toLowerCase().indexOf(q) < 0) ok = false;
											else if ((from !== '' || to !== '') && (s[3] === '' || (from !== '' && s[3] < from) || (to !== '' && s[3] > to))) ok = false;
											else if (tag === 'none' && s[7].length > 0) ok = false;
											else if (tagAt >= 0 && s[7].indexOf(tagAt) < 0) ok = false;
											else if (data >= 0 && s[6].indexOf(data) < 0) ok = false;
											else if (geom !== '' && (s[2] === '' ? '-' : s[2]) !== geom) ok = false;
											else if (photos && !(s[4] > 0)) ok = false;
											else if (samples && !(s[5] > 0)) ok = false;
											else if (onlyChosen && !chosen[s[0]]) ok = false;
										}
										if (ds.built && ds.shown[i] !== ok) ds.rows[i].style.display = ok ? '' : 'none';
										ds.shown[i] = ok;
										if (ok) n++;
									});
									ds.nShown = n;
									total += ds.data.spots.length; shown += n;
									var all = ds.data.spots.length;
									ds.n.textContent = filtering ? num(n) + ' of ' + num(all) + (all === 1 ? ' spot' : ' spots') : num(all) + (all === 1 ? ' spot' : ' spots');
									ds.allLab.textContent = filtering ? 'All shown' : 'All';
									ds.allWrap.style.visibility = n === 0 ? 'hidden' : '';
									// A dataset without a spot that passes steps aside while a filter is set.
									ds.wrap.style.display = filtering && n === 0 ? 'none' : '';
									headState(ds);
								});
								lastBox = null;
								fCount.textContent = filtering ? num(shown) + ' of ' + num(total) + (total === 1 ? ' spot shown' : ' spots shown') : num(total) + (total === 1 ? ' spot' : ' spots') + ', no filter set';
								fNone.style.display = filtering && shown === 0 ? '' : 'none';
								fCheck.disabled = fUncheck.disabled = shown === 0;
								fClear.disabled = !filtering;
								sync();
							}
							function fillSelect(sel, list, counts) {
								var group = null, label = null;
								list.forEach(function (x, i) {
									if (x[1] !== label) { label = x[1]; group = document.createElement('optgroup'); group.label = label; sel.appendChild(group); }
									var o = document.createElement('option'); o.value = String(i); o.textContent = x[2] + ' (' + num(counts[i] || 0) + ')';
									group.appendChild(o);
								});
							}
							function setUpFilters(data) {
								var kinds = data.kinds || [], tags = data.tags || [], kc = {}, tc = {}, geoms = {}, untagged = 0;
								data.datasets.forEach(function (d) {
									d.spots.forEach(function (s) {
										if (!s[6]) s[6] = []; if (!s[7]) s[7] = [];
										s[6].forEach(function (k) { kc[k] = (kc[k] || 0) + 1; });
										s[7].forEach(function (k) { tc[k] = (tc[k] || 0) + 1; });
										if (s[7].length === 0) untagged++;
										var g = s[2] === '' ? '-' : s[2]; geoms[g] = (geoms[g] || 0) + 1;
									});
								});
								if (tags.length > 0) {
									var none = document.createElement('option'); none.value = 'none'; none.textContent = 'No tag or rock unit (' + num(untagged) + ')';
									fTag.appendChild(none);
								}
								fillSelect(fTag, tags, tc);
								fillSelect(fData, kinds, kc);
								Object.keys(geoms).sort().forEach(function (g) {
									var o = document.createElement('option'); o.value = g; o.textContent = (g === '-' ? 'No shape' : g) + ' (' + num(geoms[g]) + ')';
									fGeom.appendChild(o);
								});
								fTag.disabled = tags.length === 0; fData.disabled = kinds.length === 0;
								var later = null;
								fName.addEventListener('input', function () { clearTimeout(later); later = setTimeout(applyFilters, 150); });
								[fFrom, fTo, fTag, fData, fGeom, fPhotos, fSamples, fChosen].forEach(function (el) { el.addEventListener('change', applyFilters); });
								fName.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
								fCheck.addEventListener('click', function () { sets.forEach(function (ds) { checkShown(ds, true); headState(ds); }); sync(); });
								fUncheck.addEventListener('click', function () { sets.forEach(function (ds) { checkShown(ds, false); headState(ds); }); sync(); });
								fClear.addEventListener('click', function () {
									fName.value = ''; fFrom.value = ''; fTo.value = ''; fTag.value = ''; fData.value = ''; fGeom.value = '';
									fPhotos.checked = false; fSamples.checked = false; fChosen.checked = false;
									applyFilters();
								});
								document.getElementById('fo-filters').style.display = '';
								applyFilters();
							}
							function render(data) {
								lists.innerHTML = '';
								sets = [];
								data.datasets.forEach(function (d) {
									var ds = { data: d, built: false, boxes: [], rows: [], shown: d.spots.map(function () { return true; }), nShown: d.spots.length };
									sets.push(ds);
									var wrap = document.createElement('div'); wrap.className = 'fo-ds'; wrap.id = 'fo-ds-' + d.id;
									var head = document.createElement('div'); head.className = 'fo-ds-head';
									var arrow = document.createElement('span'); arrow.className = 'fo-ds-arrow'; arrow.textContent = '▸';
									var name = document.createElement('span'); name.className = 'fo-ds-name'; name.textContent = d.name;
									var picked = document.createElement('span'); picked.className = 'fo-muted';
									var n = document.createElement('span'); n.className = 'fo-muted'; n.textContent = num(d.spots.length) + (d.spots.length === 1 ? ' spot' : ' spots');
									var allWrap = document.createElement('span');
									var all = document.createElement('input'); all.type = 'checkbox'; all.id = 'fo-all-' + d.id;
									var allLab = document.createElement('label'); allLab.htmlFor = all.id; allLab.textContent = 'All'; allLab.style.margin = '0';
									allWrap.appendChild(all); allWrap.appendChild(allLab);
									allWrap.addEventListener('click', function (e) { e.stopPropagation(); });
									if (d.spots.length === 0) allWrap.style.visibility = 'hidden';
									head.appendChild(arrow); head.appendChild(name); head.appendChild(picked); head.appendChild(n); head.appendChild(allWrap);
									var body = document.createElement('div'); body.className = 'fo-ds-body';
									wrap.appendChild(head); wrap.appendChild(body);
									ds.all = all; ds.picked = picked; ds.body = body; ds.wrap = wrap; ds.n = n; ds.allLab = allLab; ds.allWrap = allWrap;
									head.addEventListener('click', function () {
										if (d.spots.length === 0) return;
										build(ds);
										wrap.className = wrap.className === 'fo-ds' ? 'fo-ds open' : 'fo-ds';
									});
									all.addEventListener('change', function () {
										checkShown(ds, all.checked);
										headState(ds); sync();
									});
									lists.appendChild(wrap);
								});
							}
							target.addEventListener('change', function () { sync(); if (target.value === 'new') nameBox.focus(); });
							nameBox.addEventListener('input', sync);
							form.addEventListener('submit', function (e) {
								if (count === 0 || target.value === '') { e.preventDefault(); return; }
								document.getElementById('fo-move-spots').value = Object.keys(chosen).join(',');
								if (target.value === 'new') { var o = document.createElement('input'); o.type = 'hidden'; o.name = 'target'; o.value = ''; form.appendChild(o); target.disabled = true; }
								else nameBox.value = '';
							});
							var xhr = new XMLHttpRequest();
							xhr.open('GET', '/field_organize?p=<?php echo $h($projectId); ?>&spots=1&_=' + Date.now(), true);
							xhr.onload = function () {
								var d = null;
								try { d = JSON.parse(xhr.responseText); } catch (e) {}
								if (d && d.datasets) { render(d); setUpFilters(d); }
								else lists.innerHTML = '<p>The spots could not be read. Please reload the page.</p>';
								sync();
							};
							xhr.onerror = function () { lists.innerHTML = '<p>The spots could not be read. Please reload the page.</p>'; };
							xhr.send();
						})();
						</script>

<?php } else { ?>
						<div class="fo-card plain" id="fo-job">
							<ul class="fo-facts">
								<li><strong>Project</strong> <?php echo $h($view['project_name'] === '' ? '(unnamed project)' : $view['project_name']); ?></li>
							</ul>
						</div>

						<div class="fo-card" id="fo-progress" style="display:none">
							<p><span class="fo-spinner"></span><strong><?php echo $view['kind'] === 'undo' ? 'Taking the change back' : ($view['kind'] === 'merge' ? 'Merging your datasets' : 'Moving your spots'); ?>&hellip;</strong> <span class="fo-elapsed" id="fo-elapsed"></span></p>
							<div class="fo-bar"><div class="fo-bar-fill pulse" id="fo-bar"></div></div>
							<div class="fo-note" id="fo-note">Starting&hellip;</div>
							<p class="fo-muted">You can leave this page: the change keeps going.</p>
						</div>

						<div class="fo-card" id="fo-done" style="display:none">
							<p><strong id="fo-text"></strong></p>
							<p class="fo-muted" id="fo-after">Download the project fresh on every device before anybody works in it again.</p>
							<form method="post" action="/field_organize" id="fo-undo-form">
								<input type="hidden" name="csrf" value="<?php echo $h($token); ?>">
								<input type="hidden" name="action" value="undo">
								<input type="hidden" name="job" value="<?php echo (int)$view['job']; ?>">
								<ul class="actions">
									<li><a href="/field_organize?p=<?php echo $h($view['project_id']); ?>&amp;go=1" class="button primary" id="fo-more">Organize more</a></li>
									<li><a href="/my_field_data" class="button" id="fo-back">Go to My StraboField Data</a></li>
									<li id="fo-undo-li" style="display:none"><input type="submit" class="button" id="fo-undo" value="Undo this change"></li>
								</ul>
							</form>
						</div>

						<div class="fo-card fail" id="fo-failed" style="display:none">
							<p><strong>The change could not be made.</strong></p>
							<p id="fo-error"></p>
							<ul class="actions">
								<li><a href="/field_organize?p=<?php echo $h($view['project_id']); ?>&amp;go=1" class="button primary" id="fo-retry">Back to Organize Datasets</a></li>
								<li><a href="/my_field_data" class="button">Back to My StraboField Data</a></li>
							</ul>
						</div>

						<script>
						var foFirst = <?php echo json_encode($view); ?>;
						var foStatusUrl = '/field_organize_status?job=' + <?php echo (int)$view['job']; ?>;
						var foStages = <?php echo json_encode(FieldOrganizeJob::$stages); ?>;
						var foFinished = false, foLastElapsed = 0, foTick = Date.now();
						function foFmt(sec) { sec = Math.max(0, Math.round(sec)); var m = Math.floor(sec / 60), s = sec % 60; return (m ? m + 'm ' : '') + s + 's'; }
						function foNum(n) { return Number(n || 0).toLocaleString(); }
						function foShow(id) {
							['fo-progress', 'fo-done', 'fo-failed'].forEach(function (x) { document.getElementById(x).style.display = x === id ? '' : 'none'; });
						}
						function foRender(d) {
							if (d.state === 'done') {
								foFinished = true;
								var t = d.text || 'Done.', r = d.result || {};
								if (d.kind !== 'undo' && r.skipped > 0) t += ' ' + foNum(r.skipped) + (r.skipped == 1 ? ' spot was' : ' spots were') + ' in that dataset already or no longer in the project.';
								if (d.kind === 'undo' && r.elsewhere > 0) t += ' ' + foNum(r.elsewhere) + (r.elsewhere == 1 ? ' spot was' : ' spots were') + ' moved or deleted since and left alone.';
								if (d.undone) t += ' (Taken back since.)';
								document.getElementById('fo-text').textContent = t;
								document.getElementById('fo-undo-li').style.display = d.can_undo ? '' : 'none';
								foShow('fo-done');
								return;
							}
							if (d.state === 'failed') {
								foFinished = true;
								document.getElementById('fo-error').textContent = d.error || '';
								foShow('fo-failed');
								return;
							}
							foShow('fo-progress');
							var bar = document.getElementById('fo-bar'), note = foStages[d.stage] || 'Starting…';
							if (d.stage === 'move' && d.total > 0) {
								bar.className = 'fo-bar-fill'; bar.style.width = Math.max(2, Math.round(100 * d.done / d.total)) + '%';
								note += ': ' + foNum(d.done) + ' of ' + foNum(d.total);
							} else if (d.stage === 'index' && d.total > 0) {
								bar.className = 'fo-bar-fill pulse'; bar.style.width = '';
								note += ': dataset ' + foNum(Math.min(d.done + 1, d.total)) + ' of ' + foNum(d.total);
							} else { bar.className = 'fo-bar-fill pulse'; bar.style.width = ''; }
							document.getElementById('fo-note').textContent = note;
							foLastElapsed = d.elapsed || 0; foTick = Date.now();
						}
						function foPoll(delay) {
							setTimeout(function () {
								if (foFinished) return;
								var xhr = new XMLHttpRequest();
								xhr.open('GET', foStatusUrl + '&_=' + Date.now(), true);
								xhr.onload = function () {
									var d = null;
									try { d = JSON.parse(xhr.responseText); } catch (e) {}
									if (d && d.found) foRender(d);
									if (!foFinished) foPoll(1000);
								};
								xhr.onerror = function () { foPoll(3000); };
								xhr.send();
							}, delay);
						}
						foRender(foFirst);
						if (!foFinished) {
							foPoll(700);
							setInterval(function () { if (!foFinished) document.getElementById('fo-elapsed').textContent = foFmt(foLastElapsed + (Date.now() - foTick) / 1000); }, 500);
						}
						</script>
<?php } ?>

						<div class="bottomSpacer"></div>

					</div>
				</div>

<?php
include("includes/mfooter.php");
?>
