<?php
/**
 * File: review.php
 * Description: Template Wizard - Review & Commit (Page 3)
 *              Receives a
 *              direct file upload (action=upload), stashes the parsed rows
 *              in a server-side state token, then:
 *                action=reupload -> a corrected file sent from the review
 *                                  screen replaces the stashed rows; the
 *                                  target and the answers already given are
 *                                  kept and the review is run again
 *                action=plan    -> validate + diff against the chosen
 *                                  project/dataset target (review screen)
 *                action=confirm -> re-plan with the user's resolutions;
 *                                  clean plan -> journaled commit with
 *                                  compensating rollback -> success page
 *                action=cancel  -> discard state, back to the wizard
 *
 *              Nothing is written outside commit(); hard errors always
 *              block the whole file (all-or-nothing).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

chdir(dirname(__DIR__));
include("logincheck.php");
include("prepare_connections.php");
require_once __DIR__ . "/services/FieldTabularService.php";

$twsvc = new FieldTabularService($db, $neodb, $strabo);
$twsvc->setUserpkey($userpkey);

const TW_MAX_UPLOAD_BYTES = 15728640; // 15 MB

$action = isset($_POST['action']) ? $_POST['action'] : '';

// View state for the render section below.
$view         = 'upload';   // upload | target | review | success
$pageError    = null;
$token        = null;
$sourceLabel  = null;
$rowCount     = 0;
$plan         = null;
$resolutions  = array();
$target       = array('project_id' => '', 'dataset_choice' => 'existing', 'dataset_id' => '', 'dataset_name' => '', 'as_new' => false);
$commitInfo   = null;
$replaced     = false;      // true when a corrected file has just replaced the reviewed one
$templateName = '';

$myProjects = $twsvc->myProjects();
$templates  = $twsvc->listTemplates();

// Deep link from My StraboField Data (project Options menu, new project page):
// ?project_id= on the upload view, carried through the upload POST, preselects
// the import target. Only the user's own projects count (myProjects is owned-only).
$prefillProject = isset($_POST['prefill_project']) ? trim($_POST['prefill_project'])
                : (isset($_GET['project_id']) ? trim($_GET['project_id']) : '');
$prefillName = '';
foreach ($myProjects as $p) {
    if ($prefillProject !== '' && (string)$p['id'] === $prefillProject) { $prefillName = $p['name']; break; }
}
if ($prefillName === '') { $prefillProject = ''; }

function tw_b64($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function tw_unb64($s) { return base64_decode(strtr($s, '-_', '+/')); }

/** Pull target + resolutions out of a POST. */
function tw_read_target() {
    return array(
        'project_id'     => isset($_POST['project_id']) ? trim($_POST['project_id']) : '',
        'dataset_choice' => (isset($_POST['dataset_choice']) && $_POST['dataset_choice'] === 'new') ? 'new' : 'existing',
        'dataset_id'     => isset($_POST['dataset_id']) ? trim($_POST['dataset_id']) : '',
        'dataset_name'   => isset($_POST['dataset_name']) ? trim($_POST['dataset_name']) : '',
        'as_new'         => !empty($_POST['as_new']),
    );
}

function tw_read_resolutions() {
    $res = array('vocab' => array(), 'custom_columns' => array());
    if (isset($_POST['vocab_res']) && is_array($_POST['vocab_res'])) {
        foreach ($_POST['vocab_res'] as $gfB64 => $raws) {
            $gf = tw_unb64($gfB64);
            if (!is_array($raws)) { continue; }
            foreach ($raws as $rawB64 => $choice) {
                $raw = tw_unb64($rawB64);
                if ($choice === '__map__') {
                    $mapKey = 'vocab_map_' . $gfB64 . '_' . $rawB64;
                    $choice = isset($_POST[$mapKey]) ? $_POST[$mapKey] : '';
                }
                if ($choice !== '') {
                    $res['vocab'][$gf][$raw] = $choice;
                }
            }
        }
    }
    if (isset($_POST['custom_res']) && is_array($_POST['custom_res'])) {
        foreach ($_POST['custom_res'] as $hB64 => $choice) {
            $res['custom_columns'][tw_unb64($hB64)] = ($choice === 'ignore') ? 'ignore' : 'import';
        }
    }
    return $res;
}

function tw_service_target($t) {
    return array(
        'project_id'   => (int)$t['project_id'],
        'dataset_id'   => ($t['dataset_choice'] === 'existing' && $t['dataset_id'] !== '') ? (int)$t['dataset_id'] : null,
        'dataset_name' => ($t['dataset_choice'] === 'new') ? $t['dataset_name'] : '',
        'as_new'       => !empty($t['as_new']),
    );
}

/**
 * Read the posted spreadsheet (field "tabfile"). $templateKey is the template
 * choice of the upload form: '' for auto-detect, "basic", or a saved template pkey.
 * Returns array('error' => message) or array('parsed' => ..., 'label' => ...).
 */
function tw_read_upload($twsvc, $templateKey) {
    if (!isset($_FILES['tabfile']) || !is_uploaded_file($_FILES['tabfile']['tmp_name'])) {
        return array('error' => 'No file received. Choose a .xlsx or .csv file first.');
    }
    if ($_FILES['tabfile']['size'] > TW_MAX_UPLOAD_BYTES) {
        return array('error' => 'File is larger than 15 MB.');
    }
    $spec = null;
    if ($templateKey !== '') {
        // a saved template pkey, or "basic" for the built-in layout
        $tpl = $twsvc->resolveTemplate($templateKey);
        if ($tpl !== null) { $spec = $tpl['spec']; }
    }
    $parsed = $twsvc->parseUpload($_FILES['tabfile']['tmp_name'], $_FILES['tabfile']['name'], $spec);
    if (empty($parsed['ok'])) {
        return array('error' => $parsed['message']);
    }
    $label = htmlspecialchars($_FILES['tabfile']['name'])
           . (!empty($parsed['embedded_spec']) ? ' (embedded template recognized)' : '');
    return array('parsed' => $parsed, 'label' => $label);
}

if ($action === 'cancel') {
    if (isset($_POST['token'])) {
        $twsvc->discardState($_POST['token']);
    }
    header('Location: /TemplateWizard/');
    exit;
}

if ($action === 'upload') {
    $templateKey = isset($_POST['template_pkey']) ? trim((string)$_POST['template_pkey']) : '';
    $up = tw_read_upload($twsvc, $templateKey);
    if (isset($up['error'])) {
        $pageError = $up['error'];
    } else {
        $parsed = $up['parsed'];
        $label  = $up['label'];
        $token = $twsvc->saveState(array('parsed' => $parsed, 'source' => $label, 'template' => $templateKey));
        if ($token === null) {
            $pageError = 'Could not stash the upload for review. Try again.';
        } else {
            $view = 'target';
            $sourceLabel = $label;
            $rowCount = count($parsed['rows']);
            if ($prefillProject !== '') {
                $target['project_id'] = $prefillProject;
                // A project with one dataset (a new project's Default) needs no choice.
                $ds = $twsvc->projectDatasets($prefillProject);
                if (count($ds) === 1) { $target['dataset_id'] = (string)$ds[0]['id']; }
            }
        }
    }
}

// A corrected file sent from the review screen. It takes the place of the file
// under review (same template choice as the first upload) and the review runs
// again with the target and answers posted alongside it, so nothing has to be
// entered twice. A file that cannot be read leaves the earlier one in place.
if ($action === 'reupload') {
    $oldToken = isset($_POST['token']) ? $_POST['token'] : '';
    $state = $twsvc->loadState($oldToken);
    if ($state === null) {
        $pageError = 'This review session expired (or was already completed). Upload the file again.';
        $view = 'upload';
    } else {
        $up = tw_read_upload($twsvc, isset($state['template']) ? (string)$state['template'] : '');
        if (isset($up['error'])) {
            $pageError = 'The new file was not used: ' . $up['error'] . ' The review below still shows the earlier file.';
        } else {
            $newToken = $twsvc->saveState(array('parsed' => $up['parsed'], 'source' => $up['label'],
                                                'template' => isset($state['template']) ? (string)$state['template'] : ''));
            if ($newToken === null) {
                $pageError = 'Could not stash the new file for review. The review below still shows the earlier file.';
            } else {
                $twsvc->discardState($oldToken);
                $_POST['token'] = $newToken;
                $replaced = true;
            }
        }
        $action = 'plan';
    }
}

if ($action === 'plan' || $action === 'confirm') {
    $token = isset($_POST['token']) ? $_POST['token'] : '';
    $state = $twsvc->loadState($token);
    if ($state === null) {
        $pageError = 'This review session expired (or was already completed). Upload the file again.';
        $view = 'upload';
    } else {
        $target = tw_read_target();
        $resolutions = tw_read_resolutions();
        $sourceLabel = $state['source'];
        $rowCount = count($state['parsed']['rows']);
        if ($target['project_id'] === ''
            || ($target['dataset_choice'] === 'existing' && $target['dataset_id'] === '')
            || ($target['dataset_choice'] === 'new' && $target['dataset_name'] === '')) {
            $pageError = 'Pick the target project and dataset first.';
            $view = 'target';
        } else {
            $plan = $twsvc->plan($state['parsed'], tw_service_target($target), $resolutions);
            $view = 'review';
            if ($action === 'confirm') {
                if (!empty($plan['clean'])) {
                    $commit = $twsvc->commit($plan);
                    if (!empty($commit['ok'])) {
                        $twsvc->discardState($token);
                        $commitInfo = $commit;
                        $view = 'success';
                    } else {
                        $pageError = $commit['message'];
                    }
                } else {
                    $pageError = 'There are still unresolved issues below — nothing was imported.';
                }
            }
        }
    }
}

include("includes/mheader.php");
?>

			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>Import Field Data</h2>
						</header>

						<!-- Content -->
							<section id="content">

							<?php if ($pageError !== null): ?>
							<div style="background-color: #4c2e2e; color: #eceff4; padding: 12px; margin-bottom: 20px; border-radius: 5px; border-left: 4px solid #bf616a;">
								<strong><?php echo htmlspecialchars($pageError); ?></strong>
							</div>
							<?php endif; ?>

							<?php if ($view === 'upload'): ?>
							<!-- ============ UPLOAD ============ -->
							<div style="background-color: #3b4252; color: #eceff4; padding: 10px; margin-bottom: 20px; border-radius: 5px; border-left: 4px solid #5e81ac;">
								<strong>Upload a spreadsheet of spots (.xlsx or .csv).</strong>
								<div style="margin: 10px 0 0 0; padding-left: 20px;">
									Files exported by StraboSpot carry their template inside and are recognized automatically; other files are
									matched by column header. Unknown columns become custom fields, which you confirm during review. Every change
									is shown for review before anything is saved, and an import is all or nothing. Spots with several measurements
									take one row each: see the <a href="howto.php">how-to guide</a>, or <a href="index.php">design a template</a>
									for a custom layout.
								</div>
							</div>
							<?php if ($prefillProject !== ''): ?>
							<p>
								Adding data to <strong><?php echo htmlspecialchars($prefillName); ?></strong>.
								No spreadsheet yet? Download a blank
								<a href="export.php?what=template&amp;template_id=<?php echo FieldTabularService::BASIC_TEMPLATE_ID; ?>&amp;format=xlsx">Basic layout spreadsheet</a>,
								fill in one row per spot, and upload it here.
							</p>
							<?php endif; ?>
							<form method="post" enctype="multipart/form-data">
								<input type="hidden" name="action" value="upload">
								<?php if ($prefillProject !== ''): ?>
								<input type="hidden" name="prefill_project" value="<?php echo htmlspecialchars($prefillProject); ?>">
								<?php endif; ?>
								<div class="row gtr-uniform gtr-25">
									<div class="col-6 col-12-small">
										<!-- styled picker: native input visually hidden inside the
										     label but kept focusable-offscreen for keyboard users
										     (samples_import.php pattern) -->
										<label for="tabfile" class="button">Choose File&hellip;</label>
										<span id="tw-file-name" style="opacity: 0.8; margin-left: 0.6em;">No file selected</span>
										<input type="file" name="tabfile" id="tabfile" accept=".xlsx,.xls,.csv"
											style="position: absolute; left: -9999px; width: 1px; height: 1px; opacity: 0;">
									</div>
									<div class="col-6 col-12-small">
										<select name="template_pkey">
											<option value="">Template: auto-detect (embedded or by header)</option>
											<option value="<?php echo FieldTabularService::BASIC_TEMPLATE_ID; ?>">Basic layout (built-in)</option>
											<?php if (!empty($templates)): ?>
											<optgroup label="My templates">
												<?php foreach ($templates as $t): ?>
												<option value="<?php echo (int)$t->pkey; ?>"><?php echo htmlspecialchars($t->name); ?></option>
												<?php endforeach; ?>
											</optgroup>
											<?php endif; ?>
										</select>
									</div>
									<div class="col-12">
										<ul class="actions">
											<li><input type="submit" class="primary" value="Upload &amp; Review" id="tw-upload-btn" disabled></li>
											<li><a href="index.php" class="button">Back to Template Wizard</a></li>
										</ul>
									</div>
								</div>
							</form>
							<script>
								(function () {
									var input = document.getElementById('tabfile');
									var name  = document.getElementById('tw-file-name');
									var btn   = document.getElementById('tw-upload-btn');
									input.addEventListener('change', function () {
										var has = input.files && input.files.length;
										name.textContent = has ? input.files[0].name : 'No file selected';
										btn.disabled = !has;
									});
								})();
							</script>
							<?php endif; ?>

							<?php if ($view === 'target' || $view === 'review'): ?>
							<!-- ============ TARGET PICKER (+ review when planned) ============ -->
							<div style="background-color: #3b4252; color: #eceff4; padding: 10px; margin-bottom: 20px; border-radius: 5px; border-left: 4px solid #5e81ac;">
								<strong>Source:</strong> <?php echo $sourceLabel; ?> &mdash; <?php echo (int)$rowCount; ?> data row<?php echo $rowCount === 1 ? '' : 's'; ?>
							</div>

							<?php if ($replaced): ?>
							<div style="background-color: #2e4034; color: #eceff4; padding: 10px; margin-bottom: 20px; border-radius: 5px; border-left: 4px solid #a3be8c;">
								<strong>Now reviewing the file you just uploaded.</strong> Your project and dataset choices were kept.
							</div>
							<?php endif; ?>

							<form method="post" id="planForm" enctype="multipart/form-data">
								<input type="hidden" name="action" value="plan" id="tw-action">
								<input type="hidden" name="token" value="<?php echo htmlspecialchars($token); ?>">

								<h3>Where should this data go?</h3>
								<div class="row gtr-uniform gtr-25">
									<div class="col-6 col-12-small">
										<label for="tw-project">Project</label>
										<select name="project_id" id="tw-project">
											<option value="">-- Project --</option>
											<?php foreach ($myProjects as $p): ?>
											<option value="<?php echo htmlspecialchars($p['id']); ?>" <?php echo ($target['project_id'] === (string)$p['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($p['name']); ?></option>
											<?php endforeach; ?>
										</select>
									</div>
									<div class="col-12">
										<label>Dataset</label>
									</div>
									<div class="col-6 col-12-small">
										<input type="radio" name="dataset_choice" id="dc-existing" value="existing" <?php echo $target['dataset_choice'] === 'existing' ? 'checked' : ''; ?>>
										<label for="dc-existing">Existing dataset</label>
										<select name="dataset_id" id="tw-dataset" data-selected="<?php echo htmlspecialchars($target['dataset_id']); ?>">
											<option value="">-- pick a project first --</option>
										</select>
									</div>
									<div class="col-6 col-12-small">
										<input type="radio" name="dataset_choice" id="dc-new" value="new" <?php echo $target['dataset_choice'] === 'new' ? 'checked' : ''; ?>>
										<label for="dc-new">New dataset named:</label>
										<input type="text" name="dataset_name" placeholder="e.g. Legacy stations 2019" value="<?php echo htmlspecialchars($target['dataset_name']); ?>">
									</div>
									<div class="col-12">
										<input type="checkbox" name="as_new" id="tw-as-new" value="1" <?php echo !empty($target['as_new']) ? 'checked' : ''; ?>>
										<label for="tw-as-new">Import as new spots (ignore the ids in the file)</label>
										<p class="tw-hint" style="margin-top: 0.4em;">For a file exported from a different dataset or a different account, such as a student&rsquo;s.
											Every spot in the file is created here as a new spot; the <code>strabo_internal_id</code> column only groups a spot&rsquo;s rows together.
											The copies hold only what the spreadsheet holds: images, tags and any field not in the file do not come along.
											Leave this off to update the spots a file was exported from (an update keeps everything the file does not mention).
											Uploading the same sheet again later, say with rows added, is safe: spots already copied here are matched to their copies and only the new rows are created.</p>
									</div>
									<div class="col-12">
										<ul class="actions">
											<li><input type="submit" class="primary" value="<?php echo $view === 'target' ? 'Analyze' : 'Re-analyze'; ?>"></li>
										</ul>
									</div>
								</div>

							<?php if ($view === 'review' && $plan !== null): ?>
								<!-- ============ REVIEW ============ -->
								<hr>
								<h3>Review</h3>
								<p>
									<span class="tw-chip tw-chip-create"><?php echo (int)$plan['counts']['create']; ?> new spot<?php echo $plan['counts']['create'] === 1 ? '' : 's'; ?></span>
									<span class="tw-chip tw-chip-update"><?php echo (int)$plan['counts']['update']; ?> updated</span>
									<span class="tw-chip tw-chip-noop"><?php echo (int)$plan['counts']['noop']; ?> unchanged</span>
									<span class="tw-chip"><?php echo (int)$plan['counts']['orientations']; ?> orientation<?php echo $plan['counts']['orientations'] === 1 ? '' : 's'; ?></span>
									<span class="tw-chip"><?php echo (int)$plan['counts']['samples']; ?> sample<?php echo $plan['counts']['samples'] === 1 ? '' : 's'; ?></span>
									<?php $tl = isset($plan['counts']['tephra']) ? (int)$plan['counts']['tephra'] : 0; if ($tl > 0): ?>
									<span class="tw-chip"><?php echo $tl; ?> tephra layer<?php echo $tl === 1 ? '' : 's'; ?></span>
									<?php endif; ?>
								</p>
								<?php if (!empty($plan['target']['as_new'])): ?>
								<p class="tw-hint"><strong>Import as new spots</strong> is on: the spots in this file are created in the target dataset as new spots, and the ids in the file are used only to group rows. The new spots contain only the columns in this file: images, tags and any field the file does not carry are not copied.</p>
								<?php endif; ?>
								<?php $cp = isset($plan['counts']['copies']) ? (int)$plan['counts']['copies'] : 0; if ($cp > 0): ?>
								<p class="tw-hint"><strong><?php echo $cp; ?> spot<?php echo $cp === 1 ? '' : 's'; ?> in this file <?php echo $cp === 1 ? 'was' : 'were'; ?> copied into this dataset by an earlier import.</strong> <?php echo $cp === 1 ? 'It is' : 'They are'; ?> matched to <?php echo $cp === 1 ? 'that copy' : 'those copies'; ?> (shown as unchanged or updated above), not copied again.</p>
								<?php endif; ?>

								<?php if (!empty($plan['hard_errors'])): ?>
								<h4 style="color:#bf616a;">Errors: fix these in the file, then choose &ldquo;Upload a corrected file&rdquo; below (nothing can import until they're gone)</h4>
								<div style="max-height: 300px; overflow-y: auto;">
									<table>
										<thead><tr><th>Row</th><th>Column</th><th>Problem</th></tr></thead>
										<tbody>
											<?php foreach (array_slice($plan['hard_errors'], 0, 200) as $e): ?>
											<?php if ((int)$e['row'] === 0 && substr($e['code'], -8) === '_summary'): ?>
											<tr><td colspan="3"><strong><?php echo htmlspecialchars($e['message']); ?></strong></td></tr>
											<?php else: ?>
											<tr><td><?php echo (int)$e['row']; ?></td><td><?php echo htmlspecialchars($e['column']); ?></td><td><?php echo htmlspecialchars($e['message']); ?></td></tr>
											<?php endif; ?>
											<?php endforeach; ?>
										</tbody>
									</table>
									<?php if (count($plan['hard_errors']) > 200): ?><p>…and <?php echo count($plan['hard_errors']) - 200; ?> more.</p><?php endif; ?>
								</div>
								<?php endif; ?>

								<?php if (!empty($plan['soft_vocab'])): ?>
								<h4>Unrecognized vocabulary — choose how to import each value</h4>
								<?php foreach ($plan['soft_vocab'] as $gf => $raws): $gfB64 = tw_b64($gf); ?>
									<?php foreach ($raws as $raw => $info): $rawB64 = tw_b64($raw);
										$name = "vocab_res[$gfB64][$rawB64]"; $rid = 'vr_' . $gfB64 . '_' . $rawB64; ?>
									<div class="tw-vocab-item">
										<strong>&ldquo;<?php echo htmlspecialchars($raw); ?>&rdquo;</strong>
										(<?php echo htmlspecialchars($info['label']); ?>, <?php echo (int)$info['count']; ?> row<?php echo $info['count'] === 1 ? '' : 's'; ?>)
										<div style="margin-left: 1.5em;">
											<?php if ($info['suggestion'] !== null): ?>
											<div>
												<input type="radio" name="<?php echo $name; ?>" id="<?php echo $rid; ?>_map" value="__map__" checked>
												<label for="<?php echo $rid; ?>_map">Map to: <strong><?php echo htmlspecialchars($info['suggestion']); ?></strong></label>
												<input type="hidden" name="vocab_map_<?php echo $gfB64 . '_' . $rawB64; ?>" value="<?php echo htmlspecialchars($info['suggestion']); ?>">
											</div>
											<?php endif; ?>
											<?php if (!empty($info['has_other'])): ?>
											<div>
												<input type="radio" name="<?php echo $name; ?>" id="<?php echo $rid; ?>_other" value="__other__" <?php echo $info['suggestion'] === null ? 'checked' : ''; ?>>
												<label for="<?php echo $rid; ?>_other">Keep as &ldquo;Other&rdquo;: stores <em><?php echo htmlspecialchars($raw); ?></em> losslessly</label>
											</div>
											<?php endif; ?>
											<div>
												<input type="radio" name="<?php echo $name; ?>" id="<?php echo $rid; ?>_free" value="__freetext__" <?php echo ($info['suggestion'] === null && empty($info['has_other'])) ? 'checked' : ''; ?>>
												<label for="<?php echo $rid; ?>_free">Keep exactly as typed (free text)</label>
											</div>
										</div>
									</div>
									<?php endforeach; ?>
								<?php endforeach; ?>
								<?php endif; ?>

								<?php if (!empty($plan['soft_custom'])): ?>
								<h4>Unknown columns — import as custom fields?</h4>
								<?php foreach ($plan['soft_custom'] as $header): $hB64 = tw_b64($header); ?>
								<div class="tw-vocab-item">
									<strong><?php echo htmlspecialchars($header); ?></strong>
									<span style="margin-left: 1em;">
										<input type="radio" name="custom_res[<?php echo $hB64; ?>]" id="cc_<?php echo $hB64; ?>_i" value="import" checked>
										<label for="cc_<?php echo $hB64; ?>_i">Import as custom field</label>
										&nbsp;
										<input type="radio" name="custom_res[<?php echo $hB64; ?>]" id="cc_<?php echo $hB64; ?>_x" value="ignore">
										<label for="cc_<?php echo $hB64; ?>_x">Ignore this column</label>
									</span>
								</div>
								<?php endforeach; ?>
								<?php endif; ?>

								<?php if (!empty($plan['warnings'])): ?>
								<h4 style="color:#ebcb8b;">Heads up</h4>
								<ul>
									<?php foreach (array_slice($plan['warnings'], 0, 50) as $w): ?>
									<li<?php echo ((int)$w['row'] === 0) ? ' style="list-style:none;margin-left:-1.25em;font-weight:bold;"' : ''; ?>><?php echo ((int)$w['row'] > 0) ? 'Row ' . (int)$w['row'] . ': ' : ''; ?><?php echo htmlspecialchars($w['message']); ?></li>
									<?php endforeach; ?>
								</ul>
								<?php endif; ?>

								<hr>
								<ul class="actions">
									<?php if (empty($plan['hard_errors'])): ?>
									<li><input type="submit" class="primary" id="confirmBtn" value="Confirm &amp; Import"
										onclick="document.getElementById('tw-action').value='confirm';"></li>
									<?php endif; ?>
									<!-- A corrected file goes up from here: same styled picker as the upload
									     view; choosing a file sends it with the target above (action=reupload). -->
									<li><label for="tw-refile" id="tw-refile-btn" class="button<?php echo !empty($plan['hard_errors']) ? ' primary' : ''; ?>">Upload a corrected file&hellip;</label>
										<input type="file" name="tabfile" id="tw-refile" accept=".xlsx,.xls,.csv"
											style="position: absolute; left: -9999px; width: 1px; height: 1px; opacity: 0;"></li>
									<li><input type="submit" value="Cancel"
										onclick="document.getElementById('tw-action').value='cancel';"></li>
								</ul>
								<p class="tw-hint">Changed the spreadsheet? &ldquo;Upload a corrected file&rdquo; reads it again and keeps the project and dataset chosen above.</p>
								<script>
									(function () {
										var input = document.getElementById('tw-refile');
										var btn   = document.getElementById('tw-refile-btn');
										input.addEventListener('change', function () {
											if (!input.files || !input.files.length) { return; }
											document.getElementById('tw-action').value = 'reupload';
											btn.textContent = 'Uploading ' + input.files[0].name + '\u2026';
											document.getElementById('planForm').submit();
										});
									})();
								</script>
							<?php endif; ?>
							</form>
							<?php endif; ?>

							<?php if ($view === 'success' && $commitInfo !== null): ?>
							<!-- ============ SUCCESS ============ -->
							<div style="background-color: #2e4034; color: #eceff4; padding: 15px; margin-bottom: 20px; border-radius: 5px; border-left: 4px solid #a3be8c;">
								<h3 style="margin-top:0;">Import complete</h3>
								<ul>
									<li><strong><?php echo (int)$commitInfo['created']; ?></strong> spot<?php echo $commitInfo['created'] === 1 ? '' : 's'; ?> created</li>
									<li><strong><?php echo (int)$commitInfo['updated']; ?></strong> updated</li>
									<li><strong><?php echo (int)$commitInfo['noop']; ?></strong> unchanged</li>
									<?php if (!empty($commitInfo['dataset_created'])): ?>
									<li>New dataset created (id <?php echo (int)$commitInfo['dataset_id']; ?>)</li>
									<?php endif; ?>
								</ul>
								<p style="font-size: 0.85em;">Import run #<?php echo (int)$commitInfo['run_id']; ?> — journaled for traceability.</p>
							</div>
							<?php if ((int)$commitInfo['created'] > 0): ?>
							<p>Your spreadsheet is now out of date: the new spot<?php echo $commitInfo['created'] === 1 ? ' has an id' : 's have ids'; ?> on the server
								that your file does not carry. Uploading the same file again would create <?php echo $commitInfo['created'] === 1 ? 'it' : 'them'; ?> a second time.
								Download the dataset to get a copy with ids; that copy re-imports as unchanged.</p>
							<?php endif; ?>
							<ul class="actions">
								<li><a href="export.php?what=export&amp;run_id=<?php echo (int)$commitInfo['run_id']; ?>&amp;format=xlsx" class="button primary" id="tw-download-ids">&#8681; Download this dataset with ids</a></li>
								<li><a href="/my_field_data.php" class="button">My Field Data</a></li>
								<li><a href="index.php" class="button">Template Wizard</a></li>
								<li><a href="review.php" class="button">Import another file</a></li>
							</ul>
							<?php endif; ?>

							</section>

						<style>
							.tw-hint { font-size: 0.9em; color: rgba(255, 255, 255, 0.6); }
							.tw-chip { display: inline-block; padding: 2px 12px; border-radius: 12px; background: #3b4252; margin-right: 6px; }
							.tw-chip-create { background: #2e4034; }
							.tw-chip-update { background: #33415e; }
							.tw-chip-noop   { background: #3b4252; }
							.tw-vocab-item  { background: rgba(255,255,255,0.04); border-radius: 4px; padding: 8px 12px; margin-bottom: 8px; }
						</style>

						<script>
							(function () {
								var proj = document.getElementById('tw-project');
								var ds   = document.getElementById('tw-dataset');
								if (!proj || !ds) { return; }
								function loadDatasets() {
									var pid = proj.value;
									ds.innerHTML = '<option value="">loading…</option>';
									if (pid === '') {
										ds.innerHTML = '<option value="">-- pick a project first --</option>';
										return;
									}
									fetch('ajax.php?action=datasets&project_id=' + encodeURIComponent(pid), {credentials: 'same-origin'})
										.then(function (r) { return r.json(); })
										.then(function (res) {
											var want = ds.getAttribute('data-selected') || '';
											var html = '<option value="">-- Dataset --</option>';
											(res.datasets || []).forEach(function (d) {
												html += '<option value="' + d.id + '"' + (String(d.id) === want ? ' selected' : '') + '>'
													 + d.name.replace(/</g, '&lt;') + '</option>';
											});
											ds.innerHTML = html;
										})
										.catch(function () { ds.innerHTML = '<option value="">could not load datasets</option>'; });
								}
								proj.addEventListener('change', loadDatasets);
								if (proj.value !== '') { loadDatasets(); }
							})();
						</script>

					<div class="bottomSpacer"></div>

					</div>
				</div>

<?php
include("includes/mfooter.php");
?>
