<?php
/**
 * File: field_move.php
 * Description: Move a StraboField dataset into another project of the account. Reached from
 *              My StraboField Data ("Move Dataset" in a dataset's Options menu).
 *                ?d=<dataset id>   asks which project the dataset goes to
 *              The form posts back here; the move is made (includes/fieldmove/FieldMoveDataset.php)
 *              and the user returns to My StraboField Data. Owner only; not for shared projects.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */
include("logincheck.php");
include("prepare_connections.php");
require_once("includes/fieldmove/FieldMoveDataset.php");

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$datasetId = (string)($_REQUEST['d'] ?? '');
if (!preg_match('/^\d{1,18}$/', $datasetId)) $datasetId = '';
$chosen = (string)($_POST['target'] ?? '');
if (!preg_match('/^\d{1,18}$/', $chosen)) $chosen = '';
$error = '';

$fm = new FieldMoveDataset($db, $neodb);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	if (!FieldMoveDataset::tokenOk($_POST['csrf'] ?? null)) {
		$error = "This page was open too long. Please try again.";
	} elseif ($datasetId === '') {
		$error = "No dataset was given.";
	} elseif ($chosen === '') {
		$error = "Please choose the project to move the dataset into.";
	} else {
		$done = $fm->move($userpkey, $datasetId, $chosen);
		if (empty($done['error'])) { header('Location: /my_field_data'); exit(); }
		$error = (string)$done['error'];
	}
}
$token = FieldMoveDataset::token();
session_write_close();

$item = $datasetId !== '' ? $fm->item($userpkey, $datasetId) : null;
$plural = function ($n, $one) { return number_format($n) . ' ' . ($n == 1 ? $one : $one . 's'); };

include("includes/mheader.php");
?>

<style>
.fm-card { margin: 0 0 1.5em 0; padding: 1em 1.25em; border-radius: 6px; background: rgba(255,255,255,0.06); border-left: 4px solid #6fbf73; line-height: 1.55; }
.fm-card.fail { border-left-color: #e44c65; }
.fm-card p:last-child, .fm-card ul:last-child { margin-bottom: 0; }
.fm-facts { margin: 0; padding: 0; list-style: none; }
.fm-facts li { padding: 0.15em 0; }
.fm-facts strong { display: inline-block; min-width: 8em; color: rgba(255,255,255,0.75); }
.fm-target { margin: 0 0 1.5em 0; max-width: 40em; }
.fm-target label { margin-bottom: 0.4em; }
.fm-muted { color: rgba(255,255,255,0.65); font-size: 0.92em; }
</style>

			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>Move Dataset</h2>
						</header>

<?php if ($error !== '') { ?>
						<div class="fm-card fail" id="fm-error"><p><?php echo $h($error); ?></p></div>
<?php } ?>
<?php if (!$item) { ?>
						<div class="fm-card fail" id="fm-none">
							<p>That dataset was not found in your account. Only the owner of a project can move its datasets.</p>
						</div>
						<ul class="actions"><li><a href="/my_field_data" class="button primary">Back to My StraboField Data</a></li></ul>
<?php } elseif ($item['refusal'] !== null) { ?>
						<div class="fm-card fail" id="fm-refused"><p><?php echo $h($item['refusal']); ?></p></div>
						<ul class="actions"><li><a href="/my_field_data" class="button primary">Back to My StraboField Data</a></li></ul>
<?php } else { ?>
						<div class="fm-card" id="fm-item">
							<ul class="fm-facts">
								<li><strong>Dataset</strong> <?php echo $h($item['name'] === '' ? '(no name)' : $item['name']); ?> <span class="fm-muted">(<?php echo $plural($item['spots'], 'spot'); ?>)</span></li>
								<li><strong>Now in</strong> <?php echo $h($item['project_name'] === '' ? '(unnamed project)' : $item['project_name']); ?></li>
							</ul>
						</div>
<?php if (!$item['targets']) { ?>
						<div class="fm-card fail" id="fm-nowhere">
							<p>You have no other project to move this dataset into<?php echo $item['shared_targets'] > 0 ? ' (projects shared with collaborators are left out)' : ''; ?>.</p>
						</div>
						<ul class="actions"><li><a href="/my_field_data" class="button primary">Back to My StraboField Data</a></li></ul>
<?php } else { ?>
						<form method="post" action="/field_move" id="fm-form">
							<input type="hidden" name="csrf" value="<?php echo $h($token); ?>">
							<input type="hidden" name="d" value="<?php echo $h($datasetId); ?>">
							<div class="fm-target">
								<label for="fm-target">Move into</label>
								<select name="target" id="fm-target" required>
									<option value="">Choose a project&hellip;</option>
<?php foreach ($item['targets'] as $t) { ?>
									<option value="<?php echo $h($t['id']); ?>"<?php echo $chosen === $t['id'] ? ' selected' : ''; ?>><?php echo $h($t['name']); ?></option>
<?php } ?>
								</select>
<?php if ($item['shared_targets'] > 0) { ?>
								<p class="fm-muted" id="fm-shared-note">Projects shared with collaborators are not listed.</p>
<?php } ?>
							</div>
							<p class="fm-muted" id="fm-notes">The dataset goes with all its spots, photos and samples. The tags its spots are in go along: each is added to the project the dataset goes to, holding those spots. A version of both projects is saved first. StraboField devices will not automatically download this change. If changes are made in either project on a mobile device and uploaded to the server, they can overwrite the move. To access the moved dataset on a mobile device, download both projects from the server.</p>
							<ul class="actions">
								<li><input type="submit" class="button primary" id="fm-go" value="Move dataset"></li>
								<li><a href="/my_field_data" class="button">Cancel</a></li>
							</ul>
						</form>
<?php } ?>
<?php } ?>

						<div class="bottomSpacer"></div>

					</div>
				</div>

<?php
include("includes/mfooter.php");
?>
