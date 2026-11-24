<?php
/**
 * File: export.php
 * Description: Template Wizard - Export & Template Download
 *              template_id = a saved template pkey or "basic" (built-in
 *              layout, no row; the default). Blank-template downloads
 *              live on the landing page + designer, not here (2026-09-18).
 *              GET (no args)      -> picker form (dataset + template + format)
 *              ?what=template     -> blank template workbook/CSV for a saved
 *                                    template (locked system columns, vocab
 *                                    dropdowns, embedded spec)
 *              ?what=export       -> the spots of one or more datasets
 *                                    (dataset_ids[], or dataset_id) through a
 *                                    template in long format, one sheet, a
 *                                    strabo_dataset column naming each spot's
 *                                    dataset (round-trips back through the
 *                                    Import page)
 *              Owner-only in both directions.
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

$what = isset($_GET['what']) ? $_GET['what'] : '';

function tw_stream_workbook($twsvc, $export, $isTemplate, $templateName, $basename)
{
    if (!class_exists('PHPExcel')) {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/PHPExcel.php';
    }
    $wb = $twsvc->buildWorkbook($export, $isTemplate, $templateName);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $basename . '.xlsx"');
    header('Cache-Control: max-age=0');
    $writer = new PHPExcel_Writer_Excel2007($wb);
    $writer->save('php://output');
    exit;
}

function tw_stream_csv($twsvc, $export, $basename)
{
    $csv = $twsvc->buildCsv($export);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $basename . '.csv"');
    header('Cache-Control: max-age=0');
    echo $csv;
    exit;
}

function tw_safe_name($s)
{
    $s = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$s);
    return trim(preg_replace('/_+/', '_', $s), '_');
}

$downloadError = null;

if ($what === 'template' || $what === 'export') {
    $format = (isset($_GET['format']) && $_GET['format'] === 'csv') ? 'csv' : 'xlsx';
    $tplId  = isset($_GET['template_id']) ? $_GET['template_id'] : FieldTabularService::BASIC_TEMPLATE_ID;
    $runId  = isset($_GET['run_id']) ? (int)$_GET['run_id'] : 0;
    $tpl = null;
    if ($what === 'export' && $runId > 0) {
        // "Download this dataset with ids" from the import success page: the
        // dataset + spec journaled for that run (owner-checked), so the file
        // comes back through the same columns the upload used.
        $ctx = $twsvc->runExportContext($runId);
        if ($ctx !== null) {
            $tpl = array('pkey' => 0, 'name' => 'import run ' . $runId, 'spec' => $ctx['spec'], 'builtin' => false);
            $_GET['dataset_id'] = (string)$ctx['dataset_id'];
        }
    } else {
        $tpl = $twsvc->resolveTemplate($tplId);
    }
    if ($tpl === null) {
        $downloadError = ($what === 'export' && $runId > 0) ? 'Import run not found.' : 'Template not found.';
    } else {
        if ($what === 'template') {
            $headers = array();
            foreach ($twsvc->columnDefs($tpl['spec']) as $d) { $headers[] = $d['header']; }
            $export = array('headers' => $headers, 'rows' => array(), 'spec' => $tpl['spec']);
            $base = 'StraboSpot_' . tw_safe_name($tpl['name']) . '_template';
            if ($format === 'csv') { tw_stream_csv($twsvc, $export, $base); }
            tw_stream_workbook($twsvc, $export, true, $tpl['name'], $base);
        } else {
            $datasetIds = array();
            if (isset($_GET['dataset_ids']) && is_array($_GET['dataset_ids'])) {
                foreach ($_GET['dataset_ids'] as $raw) { $datasetIds[] = (int)$raw; }
            } elseif (isset($_GET['dataset_id'])) {
                $datasetIds[] = (int)$_GET['dataset_id'];
            }
            $export = $twsvc->exportLong($datasetIds, $tpl['spec']);
            if (empty($export['ok'])) {
                $downloadError = $export['message'];
            } else {
                $nDs = count($export['dataset_names']);
                if ($nDs === 1) {
                    $stem = $export['dataset_name'] !== '' ? $export['dataset_name'] : ('dataset_' . $datasetIds[0]);
                } else {
                    $stem = $twsvc->projectNameOfDataset($datasetIds[0]) . '_' . $nDs . '_datasets';
                }
                $base = 'StraboSpot_' . tw_safe_name($stem)
                      . '_' . ($runId > 0 ? 'with_ids' : tw_safe_name($tpl['name']));
                if ($format === 'csv') { tw_stream_csv($twsvc, $export, $base); }
                tw_stream_workbook($twsvc, $export, false, $tpl['name'], $base);
            }
        }
    }
}

$myProjects = $twsvc->myProjects();
$templates  = $twsvc->listTemplates();
$prefillProject = isset($_GET['project_id']) ? trim($_GET['project_id']) : '';
$prefillDataset = isset($_GET['dataset_id']) ? trim($_GET['dataset_id']) : '';
if ($prefillDataset !== '' && $prefillProject === '') {
    // Deep link from My Field Data passes only the dataset — resolve its project.
    $pid = $neodb->get_var(
        "MATCH (p:Project {userpkey: " . (int)$userpkey . "})-[:HAS_DATASET]->(d:Dataset {id: " . (int)$prefillDataset . ", userpkey: " . (int)$userpkey . "}) RETURN p.id");
    if ($pid !== '' && $pid !== null) { $prefillProject = (string)$pid; }
}

include("includes/mheader.php");
?>

			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>Export Field Data</h2>
						</header>

						<!-- Content -->
							<section id="content">

							<?php if ($downloadError !== null): ?>
							<div style="background-color: #4c2e2e; color: #eceff4; padding: 12px; margin-bottom: 20px; border-radius: 5px; border-left: 4px solid #bf616a;">
								<strong><?php echo htmlspecialchars($downloadError); ?></strong>
							</div>
							<?php endif; ?>

							<div style="background-color: #3b4252; color: #eceff4; padding: 10px; margin-bottom: 20px; border-radius: 5px; border-left: 4px solid #5e81ac;">
								<strong>Export a dataset as a spreadsheet.</strong>
								<div style="margin: 10px 0 0 0; padding-left: 20px;">
									The built-in Basic layout covers spot basics and orientations; your own templates choose other columns.
									The file uses one row per measurement and carries its template inside, so you can edit it locally and bring
									it back through the <a href="review.php">Import page</a>: unchanged rows import as "unchanged", edited ones
									as updates. Every spot exports; line/polygon spots show their centroid and keep their geometry.
									Tick several datasets to get them in one sheet: the <em>strabo_dataset</em> column names each spot's
									dataset (it is never imported), and every export of a template has the same columns.
								</div>
							</div>

							<form method="get" id="exportForm">
								<input type="hidden" name="what" value="export">
								<div class="row gtr-uniform gtr-25">
									<div class="col-4 col-12-small">
										<select id="tw-project">
											<option value="">-- Project --</option>
											<?php foreach ($myProjects as $p): ?>
											<option value="<?php echo htmlspecialchars($p['id']); ?>" <?php echo $prefillProject === (string)$p['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($p['name']); ?></option>
											<?php endforeach; ?>
										</select>
									</div>
									<div class="col-4 col-12-small">
										<select name="template_id">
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
									<div class="col-4 col-12-small">
										<select name="format">
											<option value="xlsx">Excel (.xlsx)</option>
											<option value="csv">CSV (.csv)</option>
										</select>
									</div>
									<div class="col-12">
										<div id="tw-datasets" data-selected="<?php echo htmlspecialchars($prefillDataset); ?>">
											<p class="tw-hint" style="margin:0;">Pick a project to list its datasets.</p>
										</div>
									</div>
									<div class="col-12">
										<ul class="actions">
											<li><input type="submit" class="primary" value="Download Export" id="tw-export-btn"></li>
											<li><a href="index.php" class="button">Back to Template Wizard</a></li>
										</ul>
									</div>
								</div>
							</form>


							</section>

						<script>
							(function () {
								var proj = document.getElementById('tw-project');
								var box  = document.getElementById('tw-datasets');
								var btn  = document.getElementById('tw-export-btn');
								var form = document.getElementById('exportForm');
								if (!proj || !box) { return; }
								function esc(t) {
									return String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
								}
								function checks() { return box.querySelectorAll('input[name="dataset_ids[]"]'); }
								function refresh() {
									var any = false;
									checks().forEach(function (c) { if (c.checked) { any = true; } });
									btn.disabled = !any;
								}
								function loadDatasets() {
									var pid = proj.value;
									btn.disabled = true;
									if (pid === '') {
										box.innerHTML = '<p class="tw-hint" style="margin:0;">Pick a project to list its datasets.</p>';
										return;
									}
									box.innerHTML = '<p style="margin:0;">loading…</p>';
									fetch('ajax.php?action=datasets&project_id=' + encodeURIComponent(pid), {credentials: 'same-origin'})
										.then(function (r) { return r.json(); })
										.then(function (res) {
											var want = box.getAttribute('data-selected') || '';
											var list = res.datasets || [];
											if (!list.length) {
												box.innerHTML = '<p style="margin:0;">This project has no datasets.</p>';
												return;
											}
											var only = (list.length === 1);
											var html = '<p style="margin:0 0 0.5em 0;"><strong>Datasets</strong> (one or more; several come out in one sheet)'
												+ (only ? '' : ' &nbsp;<a href="#" id="tw-ds-all">all</a> &middot; <a href="#" id="tw-ds-none">none</a>') + '</p>';
											list.forEach(function (d, i) {
												var on = only || String(d.id) === want;
												html += '<div><input type="checkbox" name="dataset_ids[]" id="tw-ds-' + i + '" value="' + esc(d.id) + '"'
													+ (on ? ' checked' : '') + '><label for="tw-ds-' + i + '">' + esc(d.name) + '</label></div>';
											});
											box.innerHTML = html;
											checks().forEach(function (c) { c.addEventListener('change', refresh); });
											function setAll(v) { return function (e) { e.preventDefault(); checks().forEach(function (c) { c.checked = v; }); refresh(); }; }
											if (!only) {
												document.getElementById('tw-ds-all').addEventListener('click', setAll(true));
												document.getElementById('tw-ds-none').addEventListener('click', setAll(false));
											}
											refresh();
										})
										.catch(function () { box.innerHTML = '<p style="margin:0;">Could not load datasets.</p>'; });
								}
								proj.addEventListener('change', function () { box.setAttribute('data-selected', ''); loadDatasets(); });
								form.addEventListener('submit', function (e) {
									var any = false;
									checks().forEach(function (c) { if (c.checked) { any = true; } });
									if (!any) { e.preventDefault(); }
								});
								btn.disabled = true;
								if (proj.value !== '') { loadDatasets(); }
							})();
						</script>

					<div class="bottomSpacer"></div>

					</div>
				</div>

<?php
include("includes/mfooter.php");
?>
