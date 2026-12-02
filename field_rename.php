<?php
/**
 * File: field_rename.php
 * Description: Rename a StraboField project or dataset. Reached from My StraboField Data
 *              ("Rename Project" in a project's menu, "Rename" on a dataset's row).
 *                ?p=<project id>   asks for the project's new name
 *                ?d=<dataset id>   asks for the dataset's new name
 *              The form posts back here; the name is changed everywhere it is kept
 *              (includes/fieldrename/FieldRename.php) and the user returns to
 *              My StraboField Data. Only the owner of the project; in a shared
 *              project a dataset is renamed only by the person who made it.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */
include("logincheck.php");
include("prepare_connections.php");
require_once("includes/fieldrename/FieldRename.php");

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$projectId = (string)($_REQUEST['p'] ?? '');
if (!preg_match('/^\d{1,18}$/', $projectId)) $projectId = '';
$datasetId = (string)($_REQUEST['d'] ?? '');
if (!preg_match('/^\d{1,18}$/', $datasetId)) $datasetId = '';
$kind = $datasetId !== '' ? 'dataset' : 'project';
$id = $kind === 'dataset' ? $datasetId : $projectId;
$error = '';
$typed = null;

$fr = new FieldRename($db, $neodb);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$typed = (string)($_POST['name'] ?? '');
	if (!FieldRename::tokenOk($_POST['csrf'] ?? null)) {
		$error = "This page was open too long. Please try again.";
	} elseif ($id === '') {
		$error = "Nothing to rename was given.";
	} else {
		$done = $fr->rename($userpkey, $kind, $id, $typed);
		if (empty($done['error'])) { header('Location: /my_field_data'); exit(); }
		$error = (string)$done['error'];
	}
}
$token = FieldRename::token();
session_write_close();

$item = $id !== '' ? $fr->item($userpkey, $kind, $id) : null;
$what = $kind === 'dataset' ? 'dataset' : 'project';

include("includes/mheader.php");
?>

<style>
.fr-card { margin: 0 0 1.5em 0; padding: 1em 1.25em; border-radius: 6px; background: rgba(255,255,255,0.06); border-left: 4px solid #6fbf73; line-height: 1.55; }
.fr-card.fail { border-left-color: #e44c65; }
.fr-card p:last-child, .fr-card ul:last-child { margin-bottom: 0; }
.fr-facts { margin: 0; padding: 0; list-style: none; }
.fr-facts li { padding: 0.15em 0; }
.fr-facts strong { display: inline-block; min-width: 8em; color: rgba(255,255,255,0.75); }
.fr-name { margin: 0 0 1.5em 0; max-width: 40em; }
.fr-name label { margin-bottom: 0.4em; }
.fr-muted { color: rgba(255,255,255,0.65); font-size: 0.92em; }
</style>

			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2><?php echo $kind === 'dataset' ? 'Rename Dataset' : 'Rename Project'; ?></h2>
						</header>

<?php if ($error !== '') { ?>
						<div class="fr-card fail" id="fr-error"><p><?php echo $h($error); ?></p></div>
<?php } ?>
<?php if (!$item) { ?>
						<div class="fr-card fail" id="fr-none">
							<p>That <?php echo $what; ?> was not found in your account. Only the owner of a project can rename it or its datasets.</p>
						</div>
						<ul class="actions"><li><a href="/my_field_data" class="button primary">Back to My StraboField Data</a></li></ul>
<?php } elseif ($item['refusal'] !== null) { ?>
						<div class="fr-card fail" id="fr-refused"><p><?php echo $h($item['refusal']); ?></p></div>
						<ul class="actions"><li><a href="/my_field_data" class="button primary">Back to My StraboField Data</a></li></ul>
<?php } else { ?>
						<div class="fr-card" id="fr-item">
							<ul class="fr-facts">
<?php if ($kind === 'dataset') { ?>
								<li><strong>Project</strong> <?php echo $h($item['project_name'] === '' ? '(unnamed project)' : $item['project_name']); ?></li>
<?php } ?>
								<li><strong>Current name</strong> <?php echo $h($item['name'] === '' ? '(no name)' : $item['name']); ?></li>
							</ul>
						</div>
						<form method="post" action="/field_rename" id="fr-form">
							<input type="hidden" name="csrf" value="<?php echo $h($token); ?>">
							<input type="hidden" name="<?php echo $kind === 'dataset' ? 'd' : 'p'; ?>" value="<?php echo $h($id); ?>">
							<div class="fr-name">
								<label for="fr-name">New name</label>
								<input type="text" name="name" id="fr-name" maxlength="<?php echo FieldRename::NAME_MAX; ?>" value="<?php echo $h($typed !== null ? $typed : $item['name']); ?>" required autofocus>
							</div>
							<p class="fr-muted" id="fr-devices">The name changes here, in search and in everything you download from now on. StraboField devices will not automatically download the new name. If changes are made in this project on a mobile device and uploaded to the server, the upload will bring the old name back. To get the new name on a mobile device, download the project from the server.</p>
							<ul class="actions">
								<li><input type="submit" class="button primary" id="fr-go" value="Rename <?php echo $what; ?>"></li>
								<li><a href="/my_field_data" class="button">Cancel</a></li>
							</ul>
						</form>
						<script>
						(function () { var f = document.getElementById('fr-name'); if (f) { f.focus(); f.select(); } })();
						</script>
<?php } ?>

						<div class="bottomSpacer"></div>

					</div>
				</div>

<?php
include("includes/mfooter.php");
?>
