<?php
/**
 * File: samples_igsn.php
 * Description: "IGSNs at SESAR" (StraboSamples IGSN integration, D4). Gated
 *              by SesarAccess::canUse (soft launch).
 *
 *              Top: the SESAR connection panel. SESAR makes new users clear
 *              up to three hurdles before its API works for them (a SESAR
 *              account, API permission that SESAR staff grant BY HAND, a
 *              SESAR code), so the panel walks through them one at a time
 *              with plain instructions, files the API permission request for
 *              the user, creates the SESAR code in place, and re-checks by
 *              itself when the user comes back to the tab
 *              (SesarOnboarding, sesar_connect.php).
 *
 *              Below, two tabs:
 *              - My samples: the user's OWN samples (owner-only, D3) with
 *                their IGSN state. Tick samples, then "Register IGSNs" opens
 *                the mint review (assets/js/sesar_mint.js, sesar_mint.php,
 *                D4). "Compare with SESAR" (assets/js/sesar_compare.js,
 *                sesar_compare.php, 12-16) links IGSNs and settles the
 *                differences with their SESAR records, both ways. "Create
 *                samples from IGSNs" takes a pasted list.
 *              - Import from my SESAR account: the account's own SESAR
 *                samples, page by page, each marked when a StraboSamples
 *                sample already holds it; tick to create samples (D5).
 *              Phase 7: "Deactivation requested" / "Deactivated at SESAR"
 *              pills + filters, and "IGSNs whose sample was deleted" (orphan
 *              rows: Request deactivation or Keep; assets/js/sesar_deactivate.js).
 *              The "Differs from SESAR" pill names the fields in which a
 *              linked sample and its stored SESAR snapshot differ, by the
 *              rules of Compare with SESAR, no SESAR call.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");
include("prepare_connections.php");
require_once __DIR__ . "/includes/sesar/SesarOnboarding.php";
require_once __DIR__ . "/includes/sesar/SesarMapper.php";
require_once __DIR__ . "/includes/sesar/SesarPush.php";
require_once __DIR__ . "/includes/sesar/SesarCompareRun.php";
require_once __DIR__ . "/includes/sesar/SesarDeactivate.php";
require_once __DIR__ . "/samplesdb/services/StraboSamplesService.php";

$allowed = SesarAccess::canUse($userpkey);
$configured = SesarAccess::isConfigured();
$status = null;
$rows = array();

if ($allowed && $configured) {
	$client = new SesarClient();
	$status = (new SesarOnboarding($db, $client, new SesarConnection($db, $client)))->status($userpkey);   // no SESAR call
	$status['dev_code_paste'] = SesarAccess::devCodePaste();

	$res = $db->get_results_prepared(
		"SELECT s.id, s.userpkey, s.name, s.igsn, s.latitude, s.longitude, s.modified_at,
		        r.igsn AS reg_igsn, r.state AS reg_state, r.access AS reg_access,
		        r.pkey AS reg_pkey, r.origin AS reg_origin, r.snapshot::text AS reg_snapshot,
		        r.related_resource_id AS reg_rr, r.sesar_sample_id AS reg_sesar_id,
		        (SELECT g.igsn FROM strabosamples.sesar_registrations g
		          WHERE g.sample_id = s.id AND g.sample_userpkey = s.userpkey AND g.environment = $2 AND g.state = 'deactivated'
		          ORDER BY g.deactivated_at DESC NULLS LAST LIMIT 1) AS gone_igsn
		   FROM strabosamples.samples s
		   LEFT JOIN strabosamples.sesar_registrations r
		          ON r.sample_id = s.id AND r.sample_userpkey = s.userpkey
		         AND r.active AND r.environment = $2
		  WHERE s.userpkey = $1
		  ORDER BY s.modified_at DESC NULLS LAST, s.id",
		array($userpkey, SesarAccess::environment())
	);
	// Push status per managed row (P1: sample vs snapshot; ~2 ms each, no SESAR call).
	$conn = new SesarConnection($db, $client);
	$views = new SesarSampleView($db, $neodb);
	$pull = new SesarPull($db, $client, $conn, $views, $neodb);
	$mint = new SesarMint($db, $client, $conn, new SesarVocab($db, $client), $views, null);
	$push = new SesarPush($db, $client, $conn, $views, $mint, $pull);
	$compare = new SesarCompare($db, $client, $conn, $views, $mint, $pull, $push);
	// Where each sample is used, so copies with one name can be told apart (Claire 12-16).
	$places = array();
	try {
		$svc = new StraboSamplesService($db, $neodb);
		$svc->setUserpkey($userpkey);
		foreach ($svc->listMySamples(array('include_field_origins' => true, 'include_project_names' => true)) as $s) {
			if ((int)$s['userpkey'] !== (int)$userpkey) continue;
			$at = array();
			foreach ($s['field_origins'] as $o) {
				$at[] = array('app' => 'field', 'project' => trim((string)$o['project_name']), 'dataset' => trim((string)$o['dataset_name']));
			}
			foreach ($s['project_names'] as $p) {
				if ($p['subsystem'] !== 'field') $at[] = array('app' => $p['subsystem'], 'project' => $p['name'], 'dataset' => '');
			}
			$places[(string)$s['id']] = $at;
		}
	} catch (Throwable $e) { $places = array(); }   // the list still works without them
	$compareRun = (new SesarCompareRun($db, $client->environment()))->view($userpkey, false);   // running, or its result not read yet
	$orphans = (new SesarDeactivate($db, $client, $conn))->orphans($userpkey);   // no SESAR call
	$linkedIgsns = array();
	foreach ((is_array($res) ? $res : array()) as $r) {
		if ($r->reg_igsn !== null) $linkedIgsns[strtoupper((string)$r->reg_igsn)] = true;
	}
	foreach ((is_array($res) ? $res : array()) as $r) {
		$pushSt = null;
		$differs = array();
		if ($r->reg_igsn !== null) {
			$v = $views->build((string)$r->id, (int)$r->userpkey, true);   // status check only
			$snap = $r->reg_snapshot !== null ? json_decode($r->reg_snapshot, true) : null;
			if ($v !== null && is_array($snap)) {
				try { $differs = $compare->storedDiffs($userpkey, $v, $snap, $r->reg_access === 'managed'); } catch (Throwable $e) { $differs = array(); }
			}
			if ($v !== null && $r->reg_access === 'managed') {
				try {
					$pushSt = $push->statusFor($v, (object)array('pkey' => $r->reg_pkey, 'igsn' => $r->reg_igsn, 'state' => $r->reg_state,
						'origin' => $r->reg_origin, 'access' => $r->reg_access, 'snapshot' => $r->reg_snapshot,
						'related_resource_id' => $r->reg_rr, 'sesar_sample_id' => $r->reg_sesar_id));
				} catch (Throwable $e) { $pushSt = null; }
			}
		}
		$igsn = trim((string)$r->igsn);
		$cls = SesarMapper::classifyIgsn($igsn);
		if ($igsn === '') $state = 'none';
		elseif ($r->reg_igsn !== null) $state = 'managed';
		elseif ($cls['normalized'] !== null && isset($linkedIgsns[strtoupper($cls['normalized'])])) $state = 'copy';
		elseif ($cls['kind'] === 'sesar') $state = 'unmanaged';
		elseif ($cls['kind'] === 'doi') $state = 'other';
		else $state = 'invalid';
		$rows[] = array(
			'id'     => (string)$r->id,
			'owner'  => (int)$r->userpkey,
			'name'   => (string)$r->name,
			'igsn'   => $igsn,
			'state'  => $state,
			'reg'    => $r->reg_state,
			'readonly' => $r->reg_access === 'readonly',
			'places' => isset($places[(string)$r->id]) ? $places[(string)$r->id] : array(),
			// The sample now vs the SESAR record as last read: labels only, the fields Compare with SESAR would list.
			'differs'  => $differs,
			'hasLoc' => is_numeric($r->latitude) && is_numeric($r->longitude),
			'loc'    => (is_numeric($r->latitude) && is_numeric($r->longitude)) ? sprintf('%.4f, %.4f', $r->latitude, $r->longitude) : '',
			// The SESAR record does not name the sample's StraboSpot page yet.
			'linkBack' => $pushSt !== null && $pushSt['pushable'] && $pushSt['link_back'],
			// Phase 7: pending request; IGSN in the field deactivated at SESAR (kept until the owner acts).
			'requested' => $r->reg_state === 'deactivation_requested',
			'gone'      => $r->reg_igsn === null && $r->gone_igsn !== null && $cls['normalized'] !== null
			               && strtoupper($cls['normalized']) === strtoupper((string)$r->gone_igsn),
		);
	}
}

include("includes/mheader.php");
?>

<style>
.si-wrap { max-width: 900px; margin: 0 auto; }
.si-env { display: inline-block; margin: -1em 0 1.5em; padding: 0.3em 0.8em; border-radius: 4px; font-size: 0.85em;
          background: rgba(240, 180, 60, 0.18); color: #f3c97a; border: 1px solid rgba(240, 180, 60, 0.45); }
.si-panel { background: #2a2a3a; border: 1px solid rgba(255,255,255,0.12); border-radius: 6px; padding: 1.5em 1.75em; margin-bottom: 2em; }
.si-panel h3 { margin: 0 0 0.6em; font-size: 1.15em; color: #fff; }
.si-panel p { margin: 0 0 0.9em; color: rgba(255,255,255,0.8); }
.si-muted { color: rgba(255,255,255,0.6); font-size: 0.9em; }
.si-steps { display: flex; flex-wrap: wrap; gap: 0.4em 1.4em; margin: 0 0 1.25em; padding: 0; list-style: none; font-size: 0.88em; }
.si-steps li { color: rgba(255,255,255,0.45); }
.si-steps li.done { color: rgba(140, 210, 150, 0.95); }
.si-steps li.done:before { content: "\2713  "; }
.si-steps li.now { color: #fff; font-weight: 600; }
.si-steps li.now:before { content: "\25B8  "; color: #e44c65; }
.si-howto { margin: 0 0 1em 1.25em; padding: 0; color: rgba(255,255,255,0.8); }
.si-howto li { margin-bottom: 0.35em; }
.si-btn { background: #e44c65; color: #fff; border: none; border-radius: 4px; padding: 0.6em 1.2em; font-size: 1em; cursor: pointer; line-height: 1.4; }
.si-btn:hover { background: #f06880; }
.si-btn.si-quiet { background: rgba(255,255,255,0.12); }
.si-btn.si-quiet:hover { background: rgba(255,255,255,0.2); }
.si-btn[disabled] { opacity: 0.5; cursor: default; }
.si-actions { display: flex; flex-wrap: wrap; gap: 0.75em; align-items: center; margin-top: 0.5em; }
.si-note { margin-top: 1em; padding: 0.75em 1em; border-radius: 4px; background: rgba(255,255,255,0.06); color: rgba(255,255,255,0.8); font-size: 0.95em; }
.si-note.si-ok { background: rgba(110, 190, 120, 0.14); border: 1px solid rgba(110, 190, 120, 0.35); }
.si-note.si-err { background: rgba(228, 76, 101, 0.14); border: 1px solid rgba(228, 76, 101, 0.4); }
.si-form { display: grid; grid-template-columns: 1fr 1fr; gap: 0.8em 1em; margin: 0.5em 0 1em; }
.si-form label { display: block; font-size: 0.85em; color: rgba(255,255,255,0.65); margin-bottom: 0.25em; }
.si-form .si-full { grid-column: 1 / -1; }
.si-panel input[type="text"], .si-panel input[type="email"], .si-panel textarea, .si-filters input[type="text"], .si-filters select {
    width: 100%; box-sizing: border-box; background-color: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.2);
    border-radius: 4px; color: #fff; padding: 0.55em 0.75em; font-size: 1em; font-family: inherit; }
/* background-color (not the shorthand) keeps the theme's dropdown arrow; leave room for it. */
.si-filters select { padding-right: 2.9em; }
.si-filters select:disabled { opacity: 0.5; }
.si-gate { margin: -0.75em 0 2em; text-align: center; color: rgba(255,255,255,0.65); }
.si-gate a { color: #fff; text-decoration: underline; }
.si-panel.si-first { border: 2px solid #e44c65; background: #33293a; padding: 2em 2em 1.75em; }
.si-panel.si-first h3 { font-size: 1.45em; }
.si-panel.si-first .si-btn:not(.si-quiet) { font-size: 1.1em; padding: 0.7em 1.5em; }
#si-rows tr { cursor: pointer; }
#si-rows tr:hover td { background: rgba(255,255,255,0.04); }
#si-rows tr.si-on td { background: rgba(228, 76, 101, 0.1); }
.si-sname { color: #fff; font-weight: 600; word-break: break-word; }
.si-table td a.si-view { display: inline-block; margin-left: 0.6em; font-size: 0.85em; font-weight: 400; color: #b6d6f4; text-decoration: underline; white-space: nowrap; }
.si-place { font-size: 0.85em; color: rgba(255,255,255,0.72); margin-top: 0.15em; word-break: break-word; }
.si-place b { font-weight: 600; color: rgba(255,255,255,0.5); margin-right: 0.35em; }
.si-sort { background: none; border: none; padding: 0; color: inherit; font: inherit; font-weight: 600; cursor: pointer; white-space: nowrap; }
.si-sort:hover { color: #fff; background: none; }
.si-sort .si-arrow { display: inline-block; width: 1em; margin-left: 0.2em; color: #e44c65; }
.si-sort .si-arrow.si-idle { color: rgba(255,255,255,0.3); }
.si-countline { display: flex; flex-wrap: wrap; align-items: center; gap: 0.4em 0.75em; }
.si-countline .si-btn { padding: 0.25em 0.75em; font-size: 0.9em; }
.si-fgrid .si-btn { height: 46px; padding: 0 1.2em; border: 1px solid transparent; white-space: nowrap; }
.si-panel textarea { min-height: 5.5em; resize: vertical; }
.si-readonly { padding: 0.55em 0; color: #fff; }
.si-code { display: flex; align-items: center; gap: 0.5em; margin: 0.5em 0 0.75em; }
.si-code .si-prefix { font-size: 1.2em; color: #fff; font-family: monospace; }
.si-code input[type="text"] { width: 5.5em !important; font-family: monospace; font-size: 1.2em; text-transform: uppercase; letter-spacing: 0.1em; }
.si-codes { font-family: monospace; color: #fff; }
.si-dev { margin-top: 1.25em; padding-top: 1em; border-top: 1px dashed rgba(255,255,255,0.2); }
.si-dev .si-code input[type="text"] { width: 12em !important; text-transform: none; }
.si-filters { display: flex; flex-wrap: wrap; gap: 0.75em; margin-bottom: 1em; }
.si-filters input[type="text"] { flex: 1 1 16em; width: auto; }
.si-filters select { flex: 0 1 13em; width: auto; }
.si-filters select, .si-head-acts select { color-scheme: dark; }
.si-filters select option, .si-head-acts select option { background: #2a2a3a; color: #fff; }
/* My samples: search on its own row, then the two dropdowns + Ready for an IGSN. */
.si-filters.si-fgrid { display: grid; grid-template-columns: 1fr 1fr auto; gap: 0.75em 1em; align-items: end; }
.si-fgrid .si-fld-full { grid-column: 1 / -1; }
.si-fgrid .si-fld-rest { grid-column: 2 / -1; }
.si-fgrid label { display: block; font-size: 0.85em; color: rgba(255,255,255,0.65); margin: 0 0 0.3em; }
.si-fgrid select, .si-fgrid input[type="text"] { width: 100%; }
@media (max-width: 640px) { .si-filters.si-fgrid { grid-template-columns: 1fr; } .si-fgrid .si-fld-rest { grid-column: 1; } }
.si-table { width: 100%; border-collapse: collapse; font-size: 0.95em; }
.si-table th { text-align: left; font-weight: 600; color: rgba(255,255,255,0.7); border-bottom: 1px solid rgba(255,255,255,0.2); padding: 0.5em 0.6em; }
.si-table td { border-bottom: 1px solid rgba(255,255,255,0.08); padding: 0.5em 0.6em; vertical-align: top; }
.si-table td a { color: #fff; }
.si-igsn { font-family: monospace; }
.si-pill { display: inline-block; padding: 0.05em 0.6em; border-radius: 999px; font-size: 0.82em; white-space: nowrap; }
.si-pill.differs { white-space: normal; border-radius: 0.8em; }
.si-pill.none { background: rgba(255,255,255,0.1); color: rgba(255,255,255,0.7); }
.si-pill.managed { background: rgba(110, 190, 120, 0.2); color: #a8e0b0; }
.si-pill.unmanaged { background: rgba(120, 170, 230, 0.2); color: #b6d6f4; }
.si-pill.copy { background: rgba(255,255,255,0.1); color: rgba(255,255,255,0.8); }
.si-pill.other { background: rgba(170, 140, 230, 0.2); color: #d2c2f4; }
.si-pill.invalid { background: rgba(228, 76, 101, 0.18); color: #f5a3b3; }
.si-pill.noloc { background: rgba(240, 180, 60, 0.18); color: #f3c97a; }
.si-coord { white-space: nowrap; font-variant-numeric: tabular-nums; font-size: 0.9em; }
.si-orphans { margin: 0 0 1.75em; padding: 1em 1.25em; border-radius: 6px; background: rgba(240,180,60,0.08); border: 1px solid rgba(240,180,60,0.35); }
.si-orphans h3 { margin: 0 0 0.4em; font-size: 1.05em; color: #fff; }
.si-orphans td.si-oact { text-align: right; white-space: nowrap; }
.si-orphans td.si-oact .si-btn { padding: 0.35em 0.8em; font-size: 0.9em; margin-left: 0.4em; }
@media (max-width: 640px) { .si-orphans td.si-oact { text-align: left; white-space: normal; } .si-orphans tr { display: grid; } }
.si-pill.requested { background: rgba(240, 180, 60, 0.18); color: #f3c97a; margin-left: 0.3em; }
.si-pill.gone { background: rgba(228, 76, 101, 0.18); color: #f5a3b3; margin-left: 0.3em; }
.si-pill.differs { background: rgba(240, 180, 60, 0.18); color: #f3c97a; margin-left: 0.3em; }
.si-pill.ro { background: rgba(255,255,255,0.1); color: rgba(255,255,255,0.7); margin-left: 0.3em; }
.si-tabs { display: flex; gap: 0.25em; margin: 0 0 1.25em; border-bottom: 1px solid rgba(255,255,255,0.15); }
.si-tab { background: none; border: none; border-bottom: 3px solid transparent; color: rgba(255,255,255,0.65); padding: 0.55em 1em;
          font-size: 1em; cursor: pointer; box-shadow: none; height: auto; line-height: 1.4; margin-bottom: -1px; border-radius: 0; }
.si-tab:hover { color: #fff; background: none; }
.si-tab[aria-selected="true"] { color: #fff; border-bottom-color: #e44c65; font-weight: 600; }
.si-head { display: flex; flex-wrap: wrap; gap: 0.75em; align-items: center; margin-bottom: 0.75em; }
.si-head h3 { margin: 0; flex: 1 1 auto; }
.si-head-acts { display: flex; flex-wrap: wrap; gap: 0.75em; align-items: center; }
.si-head-acts select { width: auto; }
.si-intro { margin: 0 0 1.5em; color: rgba(255,255,255,0.8); }
.si-intro p { margin: 0 0 0.5em; }
.si-intro ul { margin: 0 0 0 1.25em; padding: 0; }
.si-intro li { margin-bottom: 0.3em; }
.si-lead { margin: 0 0 1em; color: rgba(255,255,255,0.8); }
.si-help { margin: 0 0 1.25em; padding: 0.6em 1em; border-radius: 4px; background: rgba(255,255,255,0.05); font-size: 0.93em; }
.si-help summary { cursor: pointer; color: #fff; font-weight: 600; }
/* Section headings lead (accent, rule above); the button / state names under them sit one step quieter. */
.si-help h4 { margin: 1.2em 0 0.3em; padding-top: 0.8em; border-top: 1px solid rgba(255,255,255,0.15);
              font-size: 1.05em; font-weight: 700; color: #e44c65; }
.si-help dl { margin: 0; }
.si-help dt { margin-top: 0.5em; color: rgba(255,255,255,0.92); font-weight: 600; font-size: 0.95em; }
.si-help dd { margin: 0.1em 0 0 1em; color: rgba(255,255,255,0.75); }
.si-pager { display: flex; gap: 0.75em; align-items: center; justify-content: center; margin: 1em 0; }
.si-more { text-align: center; margin: 1em 0; }
.si-table td.si-cb, .si-table th.si-cb { width: 2.2em; }
.si-cb input[type="checkbox"] + label { padding-left: 1.6em; margin: 0; min-height: 1.4em; }
.si-cb input[type="checkbox"] + label:before { top: 0; }
.si-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
.si-selbar { display: flex; flex-wrap: wrap; gap: 0.75em; align-items: center; margin: 0 0 1em; padding: 0.6em 0.9em; border-radius: 4px;
             background: rgba(255,255,255,0.05); }
.si-selbar > .si-btn { padding: 0.6em 0.85em; font-size: 0.95em; }
.si-selbar .si-selcount { flex: 1 1 auto; color: rgba(255,255,255,0.75); font-size: 0.92em; }
/* My samples: the count and Clear selection share their own line, so the four actions stay together on the next. */
/* Once a sample is ticked the bar pins under the site menu (fixed #header / #titleBar, measured in JS) so the actions stay in reach. */
/* Narrow theme sets body overflow-x: hidden, which makes body a scroll box and breaks sticky; clip clips the same without that. */
body { overflow-x: clip; overflow-y: visible; }
.si-selbar.si-stuck { position: sticky; top: var(--si-stick-top, 54px); z-index: 50; background: #2b2c38;
                      box-shadow: 0 6px 14px rgba(0,0,0,0.45); }
.si-selinfo { flex-basis: 100%; display: flex; align-items: center; gap: 0.75em; min-height: 2.1em; }
.si-selinfo .si-btn { padding: 0.3em 0.8em; font-size: 0.88em; }
/* Compare with SESAR (assets/js/sesar_compare.js). */
.si-cta { display: flex; flex-wrap: wrap; gap: 0.75em 1.5em; align-items: center; }
.si-cta > div { flex: 1 1 22em; }
.si-cta p { margin: 0; }
#si-run[hidden] { display: none; }
#si-run p { margin: 0; }
.sc-mail { margin: 0 0 1em; }
.sc-mail .sc-tick { border-top: 0; padding: 0; }
.sc-nav.sc-last { margin: 1.25em 0 0; }
.sc-steps { justify-content: center; margin-bottom: 1.75em; font-size: 0.95em; }
.sc-nav { display: flex; justify-content: space-between; gap: 0.75em; margin: 1.5em 0 2em; }
#si-cmp > .si-note { margin: 0 0 1.25em; }
.sc-scope { margin: 0 0 0.25em; }
.si-filters.sc-scope select { flex: 1 1 100%; width: 100%; }
.si-btn.sc-small { padding: 0.35em 0.85em; font-size: 0.9em; height: auto; white-space: normal; }
.sc-igsn { font-family: monospace; font-size: 0.95em; white-space: nowrap; }
a.sc-igsn, .sc-igsn a { color: #b6d6f4; text-decoration: underline; border-bottom: 0; }
a.sc-igsn:hover, .sc-igsn a:hover { color: #fff; }
.sc-out { display: inline-block; margin-left: 0.25em; font-family: sans-serif; text-decoration: none; }
.sc-saved { margin: -1em 0 2em; text-align: right; font-size: 0.88em; color: rgba(255,255,255,0.6); }
.sc-unsaved { color: #f5a3b3; }
.sc-sec summary { cursor: pointer; display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.25em 0.75em; }
.sc-sec summary::-webkit-details-marker { display: none; }
.sc-sec summary:before { content: "\25B8"; color: #e44c65; }
.sc-sec details[open] > summary:before { content: "\25BE"; }
.sc-sec summary h3 { flex: 1 1 auto; margin: 0; }
.sc-sec details[open] > summary { margin-bottom: 0.8em; }
.sc-state { font-size: 0.88em; color: rgba(255,255,255,0.68); }
.sc-skip { display: flex; flex-wrap: wrap; justify-content: flex-end; align-items: center; gap: 0.5em 1em; margin-top: 1em; font-size: 0.93em; color: rgba(255,255,255,0.68); }
.sc-off details { opacity: 0.65; }
.si-panel p.sc-tight { margin: 0.8em 0 0; }
.sc-place { display: block; font-size: 0.85em; color: rgba(255,255,255,0.68); line-height: 1.5; word-break: break-word; }
.sc-tick { border-top: 1px solid rgba(255,255,255,0.1); padding: 0.7em 0 0.6em; }
.sc-card .sc-tick:first-of-type { margin-top: 0.6em; }
.sc-tick input[type="checkbox"] + label { display: block; margin: 0; padding-left: 2.2em; color: #fff; font-size: 1em; line-height: 1.6; }
.sc-card { border: 1px solid rgba(255,255,255,0.14); border-radius: 6px; background: rgba(255,255,255,0.03); padding: 0.9em 1em; margin-top: 0.9em; }
.sc-pick { display: grid; grid-template-columns: repeat(auto-fit, minmax(12em, 1fr)); gap: 0.6em; margin-top: 0.6em; }
.sc-diff .sc-pick { grid-template-columns: 1fr 1fr 8em; }
.sc-pick button { height: auto; min-width: 0; line-height: 1.5; white-space: normal; overflow-wrap: anywhere; text-align: left; font: inherit; font-size: 0.95em; color: #fff;
                  background: rgba(255,255,255,0.07); border: 2px solid transparent; border-radius: 6px; padding: 0.55em 0.75em; cursor: pointer; box-shadow: none; }
.sc-pick button:hover { background: rgba(255,255,255,0.14); }
.sc-pick button[aria-pressed="true"] { border-color: #e44c65; background: rgba(228, 76, 101, 0.16); }
.sc-pick button[disabled] { cursor: default; background: none; border: 1px dashed rgba(255,255,255,0.22); opacity: 1; }
.sc-pick small { display: block; font-size: 0.82em; color: rgba(255,255,255,0.65); }
.sc-pick .sc-leave { color: rgba(255,255,255,0.8); }
.sc-empty { color: rgba(255,255,255,0.5); font-style: italic; }
.sc-diff { border-top: 1px solid rgba(255,255,255,0.12); margin-top: 0.8em; padding-top: 0.7em; }
.si-panel p.sc-fx, .si-panel p.sc-why { margin: 0.4em 0 0; font-size: 0.88em; color: #a8e0b0; }
.si-panel p.sc-why { color: #f3c97a; }
.si-panel p.sc-stay { margin: 0.4em 0 0; font-size: 0.88em; color: rgba(255,255,255,0.68); }
.sc-sum { display: grid; grid-template-columns: 2.6em 1fr; gap: 0.75em; border-top: 1px solid rgba(255,255,255,0.12); padding: 0.8em 0; }
.sc-sum > b { font-size: 1.4em; line-height: 1.2; text-align: right; color: #fff; }
.sc-more { margin-top: 0.25em; }
.sc-more summary { cursor: pointer; color: #b6d6f4; font-size: 0.9em; }
.sc-more ul, .sc-list { margin: 0.4em 0 0 1.2em; padding: 0; font-size: 0.92em; }
.sc-bar { height: 0.5em; border-radius: 999px; background: rgba(255,255,255,0.12); overflow: hidden; margin: 0.5em 0 1em; }
.sc-bar i { display: block; height: 100%; background: #e44c65; }
@media (max-width: 640px) {
    /* The list as stacked rows: five columns do not fit a phone. */
    .si-table, .si-table tbody { display: block; }
    .si-table tr { display: grid; grid-template-columns: 2.4em minmax(0, 1fr); border-bottom: 1px solid rgba(255,255,255,0.12); }
    .si-table thead { display: block; }
    .si-table thead tr { display: flex; flex-wrap: wrap; align-items: center; }
    .si-table td, .si-table th { display: block; border-bottom: 0; padding: 0.25em 0.4em; }
    .si-table td:not(.si-cb) { grid-column: 2; overflow-wrap: anywhere; }
    .si-table td.si-cb { grid-row: 1; }
    .si-table #si-orphan-rows tr { display: block; }
}
@media (max-width: 640px) { .sc-pick, .sc-diff .sc-pick { grid-template-columns: 1fr; } .sc-steps { justify-content: flex-start; } .sc-sec summary h3 { flex: 1 1 calc(100% - 2.5em); } }
@media (max-width: 640px) {
    .si-form { grid-template-columns: 1fr; }
    .si-panel { padding: 1.1em; }
    .si-table .si-col-loc { display: none; }
}
</style>

<div id="main" class="wrapper style1">
    <div class="container">
        <header class="major">
            <h2>IGSNs at SESAR</h2>
        </header>

<?php if (!$allowed): ?>
        <div class="si-wrap"><div class="si-panel"><p>IGSN registration is not available for your account yet.</p>
            <p><a href="/my_samples.php">Back to My Samples</a></p></div></div>
<?php elseif (!$configured): ?>
        <div class="si-wrap"><div class="si-panel"><p>SESAR is not configured on this server yet.</p></div></div>
<?php else: ?>
        <div class="si-wrap">
            <?php if ($status['environment'] === 'sandbox'): ?>
            <div class="si-env" title="StraboSpot is connected to SESAR's test site. IGSNs registered here are for testing only.">SESAR test site (sandbox): IGSNs made here are for testing only</div>
            <?php endif; ?>

            <div class="si-panel si-cta" id="si-run" hidden><div><p id="si-run-text"></p></div><button type="button" class="si-btn" id="si-run-open"></button></div>

            <div class="si-panel" id="si-conn" aria-live="polite"></div>

            <p class="si-gate" id="si-gate" hidden>Only want to look? <a href="#" id="si-gate-skip">Show my samples without connecting</a></p>

            <div id="si-cmp" aria-live="polite" hidden></div>

            <div id="si-main">
            <div class="si-intro">
                <p>SESAR is the registry that issues IGSNs: permanent, citable IDs for physical samples. This page connects your
                   StraboSamples samples to your SESAR account, in both directions.</p>
                <ul>
                    <li><strong>My samples</strong>: samples already in StraboSamples. Give them IGSNs, send your edits to SESAR,
                        or copy their SESAR records in.</li>
                    <li><strong>Import from SESAR</strong>: samples that exist at SESAR but not yet in StraboSamples. Bring them in
                        as new samples, linked to their SESAR records.</li>
                </ul>
                <p>New to IGSNs? The <a href="/help_igsn.php" target="_blank" rel="noopener">IGSN guide</a> walks through
                   every step, with best practices.</p>
            </div>

            <div class="si-tabs" role="tablist">
                <button type="button" class="si-tab" role="tab" id="si-tab-mine" aria-selected="true" aria-controls="si-pane-mine">My samples</button>
                <button type="button" class="si-tab" role="tab" id="si-tab-import" aria-selected="false" aria-controls="si-pane-import">Import from SESAR</button>
            </div>

            <div id="si-pane-mine" role="tabpanel" aria-labelledby="si-tab-mine">
            <div class="si-orphans" id="si-orphans" hidden>
                <h3>IGSNs whose sample was deleted</h3>
                <p class="si-muted">These IGSNs are still live at SESAR, but their StraboSamples sample no longer exists.
                   Ask SESAR to deactivate them, or keep them if the specimen still exists.</p>
                <table class="si-table"><tbody id="si-orphan-rows"></tbody></table>
            </div>
            <div class="si-head">
                <h3>My samples</h3>
                <div class="si-head-acts">
                    <button type="button" class="si-btn si-quiet" id="si-report" title="Download an Excel or CSV report of your samples with IGSNs">Download report</button>
                </div>
            </div>
            <p class="si-lead">Every sample you own in StraboSamples, with its IGSN (if any) and how it stands with SESAR.
               Select samples, then choose an action below the filters.</p>
            <div class="si-panel si-cta">
                <div><h3>Compare with SESAR</h3>
                    <p>Links your samples to their SESAR records, shows every difference side by side, and updates either side the way you choose.
                       Nothing changes until you have reviewed it.<span id="si-unlinked"></span></p></div>
                <button type="button" class="si-btn" id="si-compare">Compare with SESAR</button>
            </div>
            <details class="si-help">
                <summary>What the buttons and IGSN states mean</summary>
                <h4>Compare with SESAR</h4>
                <p class="si-muted">Works on a project, on the samples you selected, or on all of them. It links IGSNs that are in your samples, asks which copy is right
                    when several samples hold the same IGSN, points out samples that seem to be registered already, and shows every difference with the SESAR records.
                    For each one you choose StraboSpot, SESAR or neither. It also adds a link to the sample's StraboSpot page to the SESAR records you own.</p>
                <h4>Actions on selected samples</h4>
                <dl>
                    <dt>Register IGSNs</dt>
                    <dd>Asks SESAR for a new IGSN for each selected sample that does not have one. You review everything before anything is sent.
                        StraboSpot then keeps the SESAR record in step with the sample ("Linked to SESAR").</dd>
                    <dt>SESAR batch file</dt>
                    <dd>Another way to register: writes the selected samples into your own SESAR spreadsheet template, which you upload at SESAR yourself.
                        Afterwards, use <strong>Get IGSNs from my batch upload</strong> to bring back the IGSNs SESAR assigned.</dd>
                    <dt>Get IGSNs from my batch upload</dt>
                    <dd>Only for samples you uploaded to SESAR with a batch file made here. It does not look for matching IGSNs or names:
                        a sample that already has its IGSN needs Compare with SESAR instead.</dd>
                </dl>
                <h4>Other buttons</h4>
                <dl>
                    <dt>Download report</dt>
                    <dd>An Excel or CSV list of your samples with IGSNs (the selected ones, or all shown).</dd>
                </dl>
                <h4>IGSN states</h4>
                <dl>
                    <dt>No IGSN</dt><dd>Nothing registered yet. Use Register IGSNs or a SESAR batch file.</dd>
                    <dt>Linked to SESAR</dt><dd>The sample and its SESAR record are connected; edits can be sent to SESAR.</dd>
                    <dt>Has an IGSN, not linked</dt><dd>The sample has a SESAR IGSN that is not linked yet (for example, typed in by hand, or registered in StraboField).
                        Compare with SESAR links it.</dd>
                    <dt>Another copy is linked</dt><dd>Another of your samples holds the same IGSN and is the one linked to SESAR. Nothing needs to be done;
                        Compare with SESAR can move the link to this copy.</dd>
                    <dt>read-only</dt><dd>Linked to a record another SESAR account owns: you can copy values from it but not change it.</dd>
                    <dt>Differs from SESAR</dt><dd>The sample is linked, but the sample and its SESAR record say different things in the fields named. This can
                        be on purpose. Compare with SESAR shows both values and lets you change either side.</dd>
                    <dt>No StraboSpot link at SESAR</dt><dd>The SESAR record does not name the sample's StraboSpot page yet. Compare with SESAR adds it.</dd>
                    <dt>Deactivation requested / Deactivated at SESAR</dt><dd>You asked SESAR to retire the IGSN (SESAR never deletes one) and a
                        curator is reviewing it, or has done so. Request it from the sample's page.</dd>
                    <dt>Other DOI prefix / Not a valid IGSN</dt><dd>The IGSN field holds an ID from another registry, or text that is not an IGSN.</dd>
                </dl>
            </details>
            <div class="si-filters si-fgrid">
                <div class="si-fld-full"><label for="si-q">Search</label>
                    <input type="text" id="si-q" placeholder="Sample name, ID, IGSN, project or dataset" autocomplete="off"></div>
                <div><label for="si-proj">Project</label><select id="si-proj"></select></div>
                <div class="si-fld-rest"><label for="si-dset">Dataset</label><select id="si-dset"></select></div>
                <div><label for="si-state">IGSN state</label>
                <select id="si-state">
                    <option value="">All samples</option>
                    <option value="none">No IGSN yet</option>
                    <option value="managed">Linked to SESAR</option>
                    <option value="unmanaged">Has an IGSN, not linked</option>
                    <option value="copy">Another copy is linked</option>
                    <option value="other">Other DOI prefix</option>
                    <option value="invalid">Not a valid IGSN</option>
                    <option value="differs">Differs from SESAR</option>
                    <option value="nolink">No StraboSpot link at SESAR</option>
                    <option value="requested">Deactivation requested</option>
                    <option value="gone">Deactivated at SESAR</option>
                </select></div>
                <div><label for="si-loc">Location</label>
                <select id="si-loc">
                    <option value="">All samples</option>
                    <option value="yes">Has a location</option>
                    <option value="no">Missing a location</option>
                </select></div>
                <div><button type="button" class="si-btn si-quiet" id="si-ready" title="Show only samples with no IGSN yet that have a location: SESAR needs a location to register one">Ready for an IGSN</button></div>
            </div>
            <div class="si-selbar" id="si-selbar">
                <div class="si-selinfo">
                    <span class="si-selcount" id="si-selcount"></span>
                    <button type="button" class="si-btn si-quiet" id="si-selclear" hidden>Clear selection</button>
                </div>
                <button type="button" class="si-btn si-quiet" id="si-batch" disabled title="Write the selected samples into a SESAR batch template, to upload at SESAR yourself">SESAR batch file</button>
                <button type="button" class="si-btn si-quiet" id="si-findbatch" hidden title="Only for samples you uploaded to SESAR with a batch file made here: brings back the IGSNs SESAR gave them">Get IGSNs from my batch upload</button>
                <button type="button" class="si-btn" id="si-register" disabled>Register IGSNs</button>
            </div>
            <p class="si-muted si-countline"><span id="si-count"></span>
                <button type="button" class="si-btn si-quiet" id="si-sortreset" hidden>Sort by newest changes</button></p>
            <table class="si-table">
                <thead><tr><th class="si-cb"><input type="checkbox" id="si-all"><label for="si-all"><span class="si-sr">Select all shown samples</span></label></th>
                    <th data-sort="name"><button type="button" class="si-sort">Sample<span class="si-arrow"></span></button></th>
                    <th data-sort="igsn"><button type="button" class="si-sort">IGSN<span class="si-arrow"></span></button></th>
                    <th data-sort="state"><button type="button" class="si-sort">IGSN state<span class="si-arrow"></span></button></th>
                    <th data-sort="loc" class="si-col-loc"><button type="button" class="si-sort">Location<span class="si-arrow"></span></button></th></tr></thead>
                <tbody id="si-rows"></tbody>
            </table>
            <div class="si-more"><button type="button" class="si-btn si-quiet" id="si-more" hidden>Show more</button></div>
            </div>

            <div id="si-pane-import" role="tabpanel" aria-labelledby="si-tab-import" hidden>
                <p class="si-lead">Bring samples that already have IGSNs at SESAR into StraboSamples. Each becomes a new sample, filled in from
                   its SESAR record and linked to it. Two ways:</p>
                <ul class="si-lead">
                    <li><strong>From your SESAR account</strong>: the list below shows every sample registered under your SESAR account, including
                        ones made at SESAR directly. Select the ones you want, then Create.</li>
                    <li><strong>Paste a list of IGSNs</strong>: quicker when you already have the IGSNs (for example in a spreadsheet). Works for any
                        public IGSN, including samples registered by colleagues; those are linked read-only.</li>
                </ul>
                <div class="si-head">
                    <h3>Samples in my SESAR account</h3>
                    <div class="si-head-acts">
                        <button type="button" class="si-btn si-quiet" id="si-create" title="Create samples from IGSNs you paste in, from your account or anyone's public records">Paste a list of IGSNs</button>
                        <select id="si-acct-fmt" aria-label="Account report format"><option value="xlsx">Excel (.xlsx)</option><option value="csv">CSV</option></select>
                        <button type="button" class="si-btn si-quiet" id="si-acct-report" title="Every sample in your SESAR account, drafts included, and whether it is in StraboSamples">Download account report</button>
                    </div>
                </div>
                <div class="si-filters">
                    <input type="text" id="si-imp-q" placeholder="Search at SESAR (name or IGSN), then press Enter" autocomplete="off">
                </div>
                <div id="si-acct-msg" aria-live="polite"></div>
                <div class="si-selbar" id="si-imp-selbar">
                    <span class="si-selcount" id="si-imp-selcount"></span>
                    <button type="button" class="si-btn" id="si-imp-create" disabled>Create samples</button>
                </div>
                <p class="si-muted" id="si-imp-count"></p>
                <table class="si-table">
                    <thead><tr><th class="si-cb"><input type="checkbox" id="si-imp-all"><label for="si-imp-all"><span class="si-sr">Select all importable samples on this page</span></label></th>
                        <th>SESAR sample</th><th>IGSN</th><th>In StraboSamples</th><th class="si-col-loc">Location</th></tr></thead>
                    <tbody id="si-imp-rows"></tbody>
                </table>
                <div class="si-pager"><button type="button" class="si-btn si-quiet" id="si-imp-prev" hidden>Previous</button>
                    <span class="si-muted" id="si-imp-page"></span>
                    <button type="button" class="si-btn si-quiet" id="si-imp-next" hidden>Next</button></div>
            </div>
            </div>
        </div>

<script>
(function () {
    'use strict';
    var STATUS = <?= json_encode($status, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var ROWS = <?= json_encode($rows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var COMPARE_RUN = <?= json_encode(isset($compareRun) ? $compareRun : null, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var ORPHANS = <?= json_encode(isset($orphans) ? $orphans : array(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var PAGE = 100;
    var AUTO_CHECK_EVERY = 60 * 1000;   // re-check on tab return at most once a minute
    var panel = document.getElementById('si-conn');
    var busy = false, lastCheck = 0, flash = null, popup = null, reloading = false;

    function esc(s) {
        if (s == null) return '';
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function fmtDate(iso) {
        if (!iso) return '';
        var d = new Date(iso);
        return isNaN(d) ? '' : d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
    }
    function ext(url, text) {
        return '<a href="' + esc(url) + '" target="_blank" rel="noopener">' + esc(text) + '</a>';
    }

    // ------------------------------------------------------------------
    // Server calls
    // ------------------------------------------------------------------
    function call(action, extra) {
        var body = Object.assign({ action: action }, extra || {});
        return fetch('/sesar_connect.php', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
        }).then(function (r) {
            return r.json().catch(function () { return { ok: false, message: 'Unexpected response (HTTP ' + r.status + ').' }; });
        }).then(function (j) {
            if (j.status) STATUS = j.status;
            reloadIfNewlyConnected();
            return j;
        }, function () {
            return { ok: false, message: 'Could not reach StraboSpot. Please check your connection and try again.' };
        });
    }

    // Just connected on this page: reload so everything set up at load (Get IGSNs from my batch upload, the
    // own-account auto-link, the list's SESAR state) sees the connection. At most once per 30 s,
    // so a page and endpoint that ever disagreed about the step could not loop.
    var LOADED_STEP = STATUS.step;
    function reloadIfNewlyConnected() {
        if (LOADED_STEP === 'connected' || STATUS.step !== 'connected') return;
        var last = 0;
        try { last = +sessionStorage.getItem('si-reloaded') || 0; } catch (e) { /* storage blocked */ }
        if (Date.now() - last < 30000) return;
        try { sessionStorage.setItem('si-reloaded', String(Date.now())); } catch (e) { /* storage blocked */ }
        LOADED_STEP = 'connected';
        reloading = true;
        busy = true;
        render();
        setTimeout(function () { window.location.reload(); }, 600);
    }

    function run(action, extra, okNote) {
        if (busy) return Promise.resolve();
        busy = true; flash = null;
        render(action === 'check' || action === 'dev_code' ? 'Checking with SESAR…' : 'Working…');
        return call(action, extra).then(function (j) {
            busy = false;
            if (action === 'check' || action === 'dev_code') lastCheck = Date.now();
            if (!j.ok) flash = { cls: 'si-err', html: esc(j.message || 'Something went wrong.') };
            else if (okNote) flash = okNote(j);
            render();
            return j;
        });
    }

    // ------------------------------------------------------------------
    // ORCID popup
    // ------------------------------------------------------------------
    function connect() {
        var w = 520, h = 720;
        var left = window.screenX + Math.max(0, (window.outerWidth - w) / 2);
        var top = window.screenY + Math.max(0, (window.outerHeight - h) / 2);
        popup = window.open('/sesar_orcid_start.php', 'sesarOrcid', 'width=' + w + ',height=' + h + ',left=' + left + ',top=' + top);
        if (!popup) { window.location.href = '/sesar_orcid_start.php'; return; }   // popup blocked: go full page
        var watch = setInterval(function () {
            if (popup && popup.closed) { clearInterval(watch); popup = null; run('status'); }
        }, 800);
    }
    window.addEventListener('message', function (e) {
        if (e.origin !== window.location.origin || !e.data || e.data.source !== 'sesar-connect') return;
        if (e.data.problem) flash = { cls: 'si-err', html: esc(e.data.problem) };
        lastCheck = Date.now();
        call('status').then(function () { render(); });
    });

    // Coming back from SESAR in another tab: re-check by ourselves.
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState !== 'visible' || busy || !STATUS.can_check) return;
        if (['no_account', 'no_permission', 'no_code'].indexOf(STATUS.step) < 0) return;
        if (Date.now() - lastCheck < AUTO_CHECK_EVERY) return;
        run('check');
    });

    // ------------------------------------------------------------------
    // Panel
    // ------------------------------------------------------------------
    var STEP_ORDER = ['orcid', 'account', 'access', 'code', 'ready'];
    var STEP_LABEL = { orcid: 'Sign in with ORCID', account: 'SESAR account', access: 'API access', code: 'SESAR code', ready: 'Ready' };
    var STEP_AT = { not_connected: 'orcid', reconnect: 'orcid', no_account: 'account', no_permission: 'access', no_code: 'code', connected: 'ready' };

    /** SESAR says "no account" for an ORCID iD that was connected here before: the account exists, SESAR refuses it. */
    function refusedNow() { return STATUS.step === 'no_account' && !!STATUS.connected_before; }

    function stepper() {
        var at = STEP_ORDER.indexOf(refusedNow() ? 'access' : (STEP_AT[STATUS.step] || 'orcid'));
        return '<ol class="si-steps">' + STEP_ORDER.map(function (k, i) {
            var cls = (STATUS.step === 'connected' || i < at) ? 'done' : (i === at ? 'now' : '');
            return '<li class="' + cls + '">' + STEP_LABEL[k] + '</li>';
        }).join('') + '</ol>';
    }

    function checkButton(label) {
        return STATUS.can_check
            ? '<button type="button" class="si-btn" data-act="check">' + (label || 'Check again') + '</button>'
            : '<button type="button" class="si-btn" data-act="connect">Sign in with ORCID to check again</button>';
    }

    function orcidLine() {
        return STATUS.orcid ? '<p class="si-muted">ORCID iD: ' + ext(STATUS.links.orcid + STATUS.orcid, STATUS.orcid)
            // The way out when the wrong ORCID iD was used (Jason was stuck here 12-17); connected accounts use Disconnect.
            + (STATUS.step === 'no_account' || STATUS.step === 'no_permission'
                ? '. Not the one you use at SESAR? <a href="#" data-act="connect">Sign in with a different ORCID iD</a>' : '') + '</p>' : '';
    }

    function body() {
        var s = STATUS, L = s.links, h = '';
        switch (s.step) {
        case 'not_connected':
            h += '<h3>First, connect your SESAR account</h3>'
               + '<p>You only do this once. StraboSpot links and registers IGSNs for your samples in your name at SESAR (the System for Earth Sample Registration). '
               + 'Sign in with ORCID to connect; SESAR finds your account through your ORCID iD.</p>'
               + '<div class="si-actions"><button type="button" class="si-btn" data-act="connect">Connect with ORCID</button></div>';
            break;
        case 'reconnect':
            h += '<h3>Please reconnect to SESAR</h3>'
               + '<p>Your SESAR connection has expired or was revoked at SESAR. Sign in with ORCID again to restore it.</p>'
               + '<div class="si-actions"><button type="button" class="si-btn" data-act="connect">Reconnect with ORCID</button></div>';
            break;
        case 'no_account':
            if (refusedNow()) {
                h += '<h3>SESAR no longer accepts your connection</h3>'
                   + '<p>You were connected before, so you already have a SESAR account. SESAR does not tell us why it refuses the connection now. '
                   + 'The most likely reason is that your account no longer has API access:</p>'
                   + '<ol class="si-howto">'
                   + '<li>Open ' + ext(L.developer_settings, 'SESAR Developer Settings') + ' and log in with <strong>the same ORCID iD</strong>.</li>'
                   + '<li>If it says <strong>API access required</strong>, click <strong>Request API access</strong> and send the form. SESAR staff approve requests by hand, so this can take a day or more.</li>'
                   + '<li>Come back to this tab. We check again automatically, or click <strong>Check again</strong>.</li>'
                   + '</ol>'
                   + '<p>You do not need to generate a token there. Your samples and their IGSNs are not affected.</p>' + orcidLine()
                   + '<div class="si-actions">' + checkButton() + '</div>'
                   + '<p class="si-muted" style="margin-top:1em">Still refused although your account has API access? Write to ' + ext('mailto:info@geosamples.org', 'info@geosamples.org') + '.</p>';
                break;
            }
            h += '<h3>Create your SESAR account (one-time)</h3>'
               + '<p>SESAR does not have an account for your ORCID iD yet. Creating one takes a minute:</p>'
               + '<ol class="si-howto">'
               + '<li>Open ' + ext(L.sesar, 'SESAR') + ' in a new tab.</li>'
               + '<li>Click <strong>Log in</strong> and sign in with <strong>the same ORCID iD</strong>. Your first sign-in creates the account.</li>'
               + '<li>Come back to this tab. We check again automatically, or click <strong>Check again</strong>.</li>'
               + '</ol>' + orcidLine()
               + '<div class="si-actions">' + checkButton() + '</div>';
            break;
        case 'no_permission':
            h += noPermission();
            break;
        case 'no_code':
            h += '<h3>Choose your SESAR code (one-time)</h3>'
               + '<p>Your connection works. SESAR needs one more thing: a <strong>SESAR code</strong>, the prefix every IGSN you register will start with. '
               + 'It is <strong>IE</strong> plus 3 letters or digits of your choice, often your initials (for example IE<em>JMA</em>).</p>'
               + '<div class="si-code"><span class="si-prefix">IE</span><input type="text" id="si-suffix" maxlength="3" autocomplete="off" aria-label="Three letters or digits">'
               + '<button type="button" class="si-btn" data-act="create_code">Create code</button></div>'
               + '<p class="si-muted">Codes are unique across SESAR; if yours is taken, try another. ' + ext(L.code_help, 'About SESAR codes') + '. '
               + 'Already made one at SESAR? ' + '<a href="#" data-act="check">Check again</a>.</p>';
            break;
        case 'connected':
            var who = s.sesar_account && (s.sesar_account.name || s.sesar_account.email)
                ? esc(s.sesar_account.name || '') + (s.sesar_account.email ? ' (' + esc(s.sesar_account.email) + ')' : '') : 'your SESAR account';
            h += '<h3>Connected to SESAR</h3>'
               + '<p>Signed in as ' + who + '. SESAR code' + (s.sesar_codes.length === 1 ? '' : 's') + ': '
               + '<span class="si-codes">' + s.sesar_codes.map(esc).join(', ') + '</span></p>'
               + orcidLine()
               + '<div class="si-actions"><button type="button" class="si-btn si-quiet" data-act="check">Refresh from SESAR</button>'
               + '<button type="button" class="si-btn si-quiet" data-act="disconnect">Disconnect</button></div>';
            break;
        }
        return h;
    }

    function noPermission() {
        var s = STATUS, L = s.links, f = s.request_form;
        var h = '<h3>Request SESAR API access (one-time)</h3>';
        if (s.access_requested_at) {
            return h + '<p>Your request was sent to SESAR on <strong>' + esc(fmtDate(s.access_requested_at)) + '</strong>. '
                + 'SESAR staff review each request by hand, so approval can take a day or more. Nothing else is needed from you now.</p>'
                + '<p>When SESAR approves it, come back here: this page checks again by itself when you return to it, or click <strong>Check again</strong>.</p>'
                + orcidLine()
                + '<div class="si-actions">' + checkButton() + '</div>'
                + '<p class="si-muted" style="margin-top:1em">No answer after a few days? Write to ' + ext('mailto:info@geosamples.org', 'info@geosamples.org') + '.</p>';
        }
        if (s.access_request_error) {
            return h + '<div class="si-note si-err">We could not send the request for you. SESAR replied: ' + esc(s.access_request_error) + '</div>'
                + '<p style="margin-top:1em">You can send it at SESAR instead:</p>'
                + '<ol class="si-howto">'
                + '<li>Open ' + ext(L.developer_settings, 'SESAR Developer Settings') + ' (sign in with ORCID if asked).</li>'
                + '<li>Under <strong>API access required</strong>, click <strong>Request API access</strong>.</li>'
                + '<li>Fill in the form and click <strong>Submit</strong>.</li>'
                + '<li>When SESAR approves it (staff review requests by hand), click <strong>Check again</strong> here.</li>'
                + '</ol>' + orcidLine()
                + '<div class="si-actions">' + checkButton() + '</div>';
        }
        return h + '<p>SESAR only lets approved accounts use its API, which is how StraboSpot registers samples for you. '
            + 'SESAR staff approve each request by hand, so there is a short wait, once. We can send the request for you now:</p>'
            + '<div class="si-form">'
            + field('first_name', 'First name', f.first_name) + field('last_name', 'Last name', f.last_name)
            + field('email', 'Email', f.email, 'email')
            + '<div><label>ORCID iD</label><div class="si-readonly">' + esc(s.orcid || '') + '</div></div>'
            + field('institution', 'Institution', f.institution) + field('position_role', 'Position / role', f.position_role)
            + '<div class="si-full"><label for="si-f-message">Message to SESAR</label><textarea id="si-f-message">' + esc(f.message) + '</textarea></div>'
            + '</div>'
            + '<div class="si-actions"><button type="button" class="si-btn" data-act="request_access">Send request to SESAR</button>'
            + '<a href="#" data-act="check">Already approved? Check again</a></div>'
            + orcidLine()
            + '<p class="si-muted" style="margin-top:1em">Prefer to do it yourself? ' + ext(L.developer_settings, 'SESAR Developer Settings')
            + ' &rarr; <em>Request API access</em>.</p>';
    }

    function field(name, label, value, type) {
        return '<div><label for="si-f-' + name + '">' + label + '</label><input type="' + (type || 'text') + '" id="si-f-' + name
            + '" value="' + esc(value) + '" maxlength="255"></div>';
    }

    function footer() {
        var s = STATUS, h = '';
        if (s.last_error && !busy) h += '<div class="si-note si-err">Could not reach SESAR just now: ' + esc(s.last_error) + '</div>';
        if (s.checked_at && ['connected', 'not_connected', 'reconnect'].indexOf(s.step) < 0) {
            h += '<p class="si-muted" style="margin-top:1em">Last checked with SESAR: ' + esc(fmtDate(s.checked_at)) + '</p>';
        }
        if (s.dev_code_paste && s.step !== 'connected') {
            h += '<div class="si-dev"><p class="si-muted">DEV ONLY: ORCID cannot return to localhost. After the ORCID popup lands on '
               + 'strabospot.org, paste the <code>code=</code> value from its address bar here.</p>'
               + '<div class="si-code"><input type="text" id="si-devcode" autocomplete="off" aria-label="ORCID code">'
               + '<button type="button" class="si-btn si-quiet" data-act="dev_code">Use code</button></div></div>';
        }
        return h;
    }

    // Until the SESAR account is connected, connecting is the one thing on the page (Claire 12-16): the
    // list looked ready to use and nobody saw the panel. An expired connection keeps the list.
    var GATED = ['not_connected', 'no_account', 'no_permission'];
    var skipGate = false;
    try { skipGate = sessionStorage.getItem('si-skip-gate') === '1'; } catch (e) { /* storage blocked */ }
    function applyGate() {
        var must = GATED.indexOf(STATUS.step) >= 0, gated = must && !skipGate;
        document.getElementById('si-main').hidden = gated;
        document.getElementById('si-gate').hidden = !gated;
        panel.classList.toggle('si-first', must || STATUS.step === 'reconnect');
    }
    document.getElementById('si-gate-skip').addEventListener('click', function (e) {
        e.preventDefault();
        skipGate = true;
        try { sessionStorage.setItem('si-skip-gate', '1'); } catch (x) { /* storage blocked */ }
        applyGate();
    });

    function render(working) {
        applyGate();
        if (reloading) working = 'Connected. Loading your samples…';
        var h = stepper() + body();
        if (working) h += '<div class="si-note">' + esc(working) + '</div>';
        else if (flash) h += '<div class="si-note ' + flash.cls + '">' + flash.html + '</div>';
        h += footer();
        // Keep what the user typed in the request form across re-renders.
        var keep = {};
        panel.querySelectorAll('input[id^="si-f-"], textarea[id^="si-f-"], #si-suffix').forEach(function (el) { keep[el.id] = el.value; });
        panel.innerHTML = h;
        Object.keys(keep).forEach(function (id) { var el = document.getElementById(id); if (el) el.value = keep[id]; });
        panel.querySelectorAll('button').forEach(function (b) { b.disabled = busy; });
    }

    panel.addEventListener('click', function (e) {
        var t = e.target.closest('[data-act]');
        if (!t || busy) return;
        e.preventDefault();
        var act = t.getAttribute('data-act');
        if (act === 'connect') return connect();
        if (act === 'check') return run('check', null, function () {
            return STATUS.step === 'connected' ? { cls: 'si-ok', html: 'Connected. You are ready to register IGSNs.' } : null;
        });
        if (act === 'disconnect') {
            if (!window.confirm('Disconnect StraboSpot from your SESAR account? You can connect again at any time.')) return;
            return run('disconnect');
        }
        if (act === 'create_code') {
            var suffix = (document.getElementById('si-suffix').value || '').trim();
            return run('create_code', { suffix: suffix }, function () {
                return { cls: 'si-ok', html: 'Created your SESAR code IE' + esc(suffix.toUpperCase()) + '. You are ready to register IGSNs.' };
            });
        }
        if (act === 'dev_code') {
            return run('dev_code', { code: (document.getElementById('si-devcode').value || '').trim() });
        }
        if (act === 'request_access') {
            var form = {};
            ['first_name', 'last_name', 'email', 'institution', 'position_role', 'message'].forEach(function (k) {
                form[k] = (document.getElementById('si-f-' + k).value || '').trim();
            });
            var missing = Object.keys(form).filter(function (k) { return form[k] === ''; });
            if (missing.length) {
                flash = { cls: 'si-err', html: 'Please fill in every field.' };
                render();
                var first = document.getElementById('si-f-' + missing[0]); if (first) first.focus();
                return;
            }
            return run('request_access', { form: form }, function (j) {
                return j.status.request_result === 'sent'
                    ? { cls: 'si-ok', html: 'Request sent. SESAR will review it; we will check again whenever you come back.' } : null;
            });
        }
    });

    panel.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        if (e.target.id === 'si-suffix') { e.preventDefault(); panel.querySelector('[data-act="create_code"]').click(); }
        if (e.target.id === 'si-devcode') { e.preventDefault(); panel.querySelector('[data-act="dev_code"]').click(); }
    });

    render();

    // ------------------------------------------------------------------
    // Samples table
    // ------------------------------------------------------------------
    var q = document.getElementById('si-q'), fState = document.getElementById('si-state'), fLoc = document.getElementById('si-loc');
    var tbody = document.getElementById('si-rows'), count = document.getElementById('si-count'), more = document.getElementById('si-more');
    var shown = PAGE;
    var selected = {};   // sample id -> true
    var MAX_RUN = 100;
    var selAll = document.getElementById('si-all'), selCount = document.getElementById('si-selcount');
    var selClear = document.getElementById('si-selclear'), regBtn = document.getElementById('si-register');
    var batchBtn = document.getElementById('si-batch');
    var selBar = document.getElementById('si-selbar');
    // Pin offset = height of whichever fixed site menu is showing (desktop #header, narrow #titleBar).
    function stickTop() {
        var top = 0;
        ['header', 'titleBar'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el && getComputedStyle(el).position === 'fixed' && el.offsetHeight) top = Math.max(top, el.getBoundingClientRect().bottom);
        });
        document.documentElement.style.setProperty('--si-stick-top', Math.max(0, Math.round(top)) + 'px');
    }
    stickTop();
    window.addEventListener('resize', stickTop);
    var BY_ID = {};
    ROWS.forEach(function (r) { BY_ID[r.id] = r; });
    var APP = { field: 'Field', micro: 'Micro', experimental: 'Experimental' };
    function selectable() { return true; }
    function mintable(r) { return r.state === 'none' || r.state === 'invalid' || r.gone; }   // the mint review decides the rest
    function selectedRows(test) { return Object.keys(selected).map(function (id) { return BY_ID[id]; }).filter(function (r) { return r && test(r); }); }
    var STATE_TEXT = { none: 'No IGSN', managed: 'Linked to SESAR', unmanaged: 'Has an IGSN, not linked', copy: 'Another copy is linked',
                       other: 'Other DOI prefix', invalid: 'Not a valid IGSN' };
    var STATE_TIP = { copy: 'Another of your samples holds the same IGSN and is the one linked to SESAR.',
                      invalid: 'The IGSN field holds text that is not an IGSN. It is never sent to SESAR.',
                      other: 'A DOI under a prefix other than SESAR\'s 10.58052. Some SESAR teams use their own prefix; SESAR is asked before any action.' };

    // Column sort. Default (key null) = server order, newest changes first. Empty IGSNs stay last either way.
    var sort = { key: null, dir: 1 };
    var collate = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' }).compare;
    ROWS.forEach(function (r, i) { r.pos = i; });
    var SORT_KEY = {
        name:  function (a, b) { return collate(a.name || a.id, b.name || b.id); },
        igsn:  function (a, b) { return collate(a.igsn, b.igsn); },
        state: function (a, b) { return collate(STATE_TEXT[a.state], STATE_TEXT[b.state]); },
        loc:   function (a, b) { return (b.hasLoc ? 1 : 0) - (a.hasLoc ? 1 : 0); }
    };
    function sorted(list) {
        if (!sort.key) return list;
        var cmp = SORT_KEY[sort.key];
        return list.slice().sort(function (a, b) {
            if (sort.key === 'igsn' && !a.igsn !== !b.igsn) return a.igsn ? -1 : 1;
            return sort.dir * cmp(a, b) || SORT_KEY.name(a, b) || a.pos - b.pos;
        });
    }

    // Project and dataset filters. A project = its app and name, as My Samples names them; only
    // StraboField projects have datasets here.
    var fProj = document.getElementById('si-proj'), fDset = document.getElementById('si-dset');
    var NO_PROJECT = '-';
    function projKey(p) { return p.app + '|' + p.project; }
    function inPlace(r) {
        if (fProj.value === NO_PROJECT) return r.places.length === 0;
        return r.places.some(function (p) { return (!fProj.value || projKey(p) === fProj.value) && (!fDset.value || p.dataset === fDset.value); });
    }
    function options(sel, first, list, want) {
        sel.innerHTML = '<option value="">' + first + '</option>' + list.map(function (o) { return '<option value="' + esc(o[0]) + '">' + esc(o[1]) + '</option>'; }).join('');
        sel.value = list.some(function (o) { return o[0] === want; }) ? want : '';
    }
    function fillDatasets(want) {
        var names = {};
        ROWS.forEach(function (r) { r.places.forEach(function (p) { if (p.dataset && fProj.value && projKey(p) === fProj.value) names[p.dataset] = true; }); });
        var list = Object.keys(names).sort(collate).map(function (n) { return [n, n]; });
        fDset.disabled = list.length === 0;
        options(fDset, fProj.value ? 'All datasets' : 'Choose a project first', list, want);
    }
    function fillProjects(want, wantDset) {
        var seen = {}, none = false;
        ROWS.forEach(function (r) {
            if (!r.places.length) none = true;
            r.places.forEach(function (p) { seen[projKey(p)] = (p.project || '(no name)') + ' (' + APP[p.app] + ')'; });
        });
        var list = Object.keys(seen).map(function (k) { return [k, seen[k]]; }).sort(function (a, b) { return collate(a[1], b[1]); });
        if (none && list.length) list.push([NO_PROJECT, 'Not in any project']);
        options(fProj, 'All projects', list, want);
        fillDatasets(wantDset);
    }

    function filtered() {
        var term = q.value.trim().toLowerCase(), st = fState.value, loc = fLoc.value;
        return sorted(ROWS.filter(function (r) {
            if (st === 'differs') { if (!r.differs.length) return false; }
            else if (st === 'nolink') { if (!r.linkBack) return false; }
            else if (st === 'requested') { if (!r.requested) return false; }
            else if (st === 'gone') { if (!r.gone) return false; }
            else if (st && r.state !== st) return false;
            if (loc === 'yes' && !r.hasLoc) return false;
            if (loc === 'no' && r.hasLoc) return false;
            if ((fProj.value || fDset.value) && !inPlace(r)) return false;
            if (term && (r.name + ' ' + r.id + ' ' + r.igsn + ' ' + r.places.map(function (p) { return p.project + ' ' + p.dataset; }).join(' ')).toLowerCase().indexOf(term) < 0) return false;
            return true;
        }));
    }

    function renderRows() {
        var list = filtered();
        count.textContent = list.length === ROWS.length
            ? ROWS.length + ' sample' + (ROWS.length === 1 ? '' : 's') + ' you own'
            : list.length + ' of ' + ROWS.length + ' samples';
        if (!sort.key) count.textContent += ', newest changes first';
        document.getElementById('si-sortreset').hidden = !sort.key;
        document.querySelectorAll('#si-pane-mine th[data-sort]').forEach(function (th) {
            var on = th.getAttribute('data-sort') === sort.key;
            th.setAttribute('aria-sort', on ? (sort.dir > 0 ? 'ascending' : 'descending') : 'none');
            var arrow = th.querySelector('.si-arrow');
            arrow.textContent = on ? (sort.dir > 0 ? '\u25B2' : '\u25BC') : '\u2195';
            arrow.classList.toggle('si-idle', !on);
        });
        tbody.innerHTML = list.slice(0, shown).map(function (r) {
            var href = '/samples/' + encodeURIComponent(r.owner) + '/' + encodeURIComponent(r.id);
            var cb = selectable(r)
                ? '<input type="checkbox" id="si-cb-' + esc(r.id) + '" data-id="' + esc(r.id) + '"' + (selected[r.id] ? ' checked' : '') + '>'
                  + '<label for="si-cb-' + esc(r.id) + '"><span class="si-sr">Select ' + esc(r.name || r.id) + '</span></label>'
                : '';
            return '<tr' + (selected[r.id] ? ' class="si-on"' : '') + '><td class="si-cb">' + cb + '</td><td><span class="si-sname">' + esc(r.name || r.id) + '</span>'
                + '<a class="si-view" href="' + esc(href) + '" title="Open this sample\'s page">View sample</a>'
                + (r.name && r.name !== r.id ? '<div class="si-muted">' + esc(r.id) + '</div>' : '')
                + r.places.map(function (p) { return '<div class="si-place"><b>' + APP[p.app] + '</b>' + esc(p.project || '(no name)') + (p.dataset ? ' &rsaquo; ' + esc(p.dataset) : '') + '</div>'; }).join('') + '</td>'
                + '<td class="si-igsn">' + (r.igsn ? esc(r.igsn) : '<span class="si-muted">none</span>') + '</td>'
                + '<td><span class="si-pill ' + r.state + '"' + (STATE_TIP[r.state] ? ' title="' + esc(STATE_TIP[r.state]) + '"' : '') + '>' + STATE_TEXT[r.state] + '</span>'
                + (r.readonly ? '<span class="si-pill ro" title="Linked to another SESAR account\'s record: you can copy values from it, not change it.">read-only</span>' : '')
                + (r.requested ? '<span class="si-pill requested" title="A SESAR curator is reviewing the deactivation request.">Deactivation requested</span>' : '')
                + (r.gone ? '<span class="si-pill gone" title="SESAR deactivated this IGSN. It stays in the sample until you clear it or register a new IGSN.">Deactivated at SESAR</span>' : '')
                + (r.differs.length ? '<span class="si-pill differs" title="The sample and its SESAR record (as last read) say different things here. Compare with SESAR shows both values.">Differs from SESAR: '
                    + esc(r.differs.join(', ').toLowerCase()) + '</span>' : '')
                + (r.linkBack ? '<span class="si-pill ro" title="The SESAR record does not name this sample\'s StraboSpot page yet. Compare with SESAR adds it.">No StraboSpot link at SESAR</span>' : '')
                + '</td>'
                + '<td class="si-col-loc">' + (r.hasLoc ? '<span class="si-coord" title="Latitude, longitude">' + esc(r.loc) + '</span>' : '<span class="si-pill noloc">Missing</span>') + '</td></tr>';
        }).join('') || '<tr><td colspan="5" class="si-muted">No samples match.</td></tr>';
        more.hidden = list.length <= shown;
        var vis = list.slice(0, shown).filter(selectable);
        selAll.checked = vis.length > 0 && vis.every(function (r) { return selected[r.id]; });
        renderSel();
    }

    function renderSel() {
        var n = Object.keys(selected).length, m = selectedRows(mintable).length;
        selCount.textContent = n === 0 ? 'Select samples to register IGSNs, or to compare only those with SESAR.'
            : n + ' sample' + (n === 1 ? '' : 's') + ' selected' + (m > MAX_RUN ? ' (at most ' + MAX_RUN + ' IGSNs per run)' : '');
        selClear.hidden = n === 0;
        if (n > 0) stickTop();   // the narrow title bar is built after load, so measure when pinning
        selBar.classList.toggle('si-stuck', n > 0);
        regBtn.disabled = m === 0 || m > MAX_RUN;
        regBtn.textContent = 'Register IGSN' + (m > 1 ? 's (' + m + ')' : '');
        regBtn.title = n && !m ? 'None of the selected samples needs an IGSN.' : '';
        cmpBtn.textContent = n ? 'Compare ' + n + ' selected' : 'Compare with SESAR';
        batchBtn.disabled = m === 0;
        batchBtn.textContent = 'SESAR batch file' + (m > 1 ? ' (' + m + ')' : '');
        batchBtn.title = n && !m ? 'None of the selected samples needs an IGSN.'
            : 'Write the selected samples into a SESAR batch template, to upload at SESAR yourself';
    }

    // A click anywhere on a row selects it; only "View sample" leaves the page (Claire 12-16).
    tbody.addEventListener('click', function (e) {
        if (e.target.closest('a, input, label, button')) return;
        if (window.getSelection && String(window.getSelection())) return;   // selecting text to copy it
        var tr = e.target.closest('tr'), box = tr && tr.querySelector('input[data-id]');
        if (!box) return;
        var id = box.getAttribute('data-id');
        if (selected[id]) delete selected[id]; else selected[id] = true;
        renderRows();
    });
    tbody.addEventListener('change', function (e) {
        var id = e.target.getAttribute('data-id');
        if (id === null) return;
        if (e.target.checked) selected[id] = true; else delete selected[id];
        renderRows();
    });
    selAll.addEventListener('change', function () {
        filtered().slice(0, shown).filter(selectable).forEach(function (r) {
            if (selAll.checked) selected[r.id] = true; else delete selected[r.id];
        });
        renderRows();
    });
    selClear.addEventListener('click', function () { selected = {}; renderRows(); });
    // SESAR actions need a connection: without one, point at the panel above.
    // STATUS is from the last panel check: "not connected" is asked again (another tab may have connected).
    function withConnection(title, what, go) {
        SesarUi.ensureConnected({ connected: STATUS.step === 'connected' || STATUS.step === 'no_code', reconnect: STATUS.step === 'reconnect',
                                  title: title, what: what }, go);
    }
    regBtn.addEventListener('click', function () {
        withConnection('Register IGSNs at SESAR', 'register IGSNs', function () {
            SesarMint.open({ sampleIds: selectedRows(mintable).map(function (r) { return r.id; }),
                             onDone: function (minted) { if (minted) window.location.reload(); } });
        });
    });
    var cmpBtn = document.getElementById('si-compare'), unlinked = ROWS.filter(function (r) { return r.state === 'unmanaged' && !r.gone; }).length;
    if (unlinked) document.getElementById('si-unlinked').innerHTML = ' <strong>' + unlinked + (unlinked === 1 ? ' sample has an IGSN that is' : ' samples have an IGSN that is') + ' not linked yet.</strong>';
    function openCompare() {
            var hide = ['si-main', 'si-conn', 'si-run', 'si-gate'].filter(function (id) { return !document.getElementById(id).hidden; }), title = document.querySelector('#main header.major h2'), old = title.textContent, y = window.scrollY;
            hide.forEach(function (id) { document.getElementById(id).hidden = true; });
            document.getElementById('si-cmp').hidden = false;
            title.textContent = 'Compare with SESAR';
            SesarCompare.open({ rows: ROWS, selected: Object.keys(selected), project: fProj.value === NO_PROJECT ? '' : fProj.value, apps: APP, landingBase: STATUS.links.landing_base, run: !!COMPARE_RUN,
                onClose: function (changed) {
                    if (changed) { window.location.reload(); return; }
                    document.getElementById('si-cmp').hidden = true;
                    hide.forEach(function (id) { document.getElementById(id).hidden = false; });
                    title.textContent = old;
                    window.scrollTo(0, y);
                } });
    }
    cmpBtn.addEventListener('click', function () { withConnection('Compare with SESAR', 'compare with SESAR', openCompare); });

    // A background run of Compare with SESAR: working, or its result not read yet. No SESAR connection needed to look at it.
    function runBanner() {
        var r = COMPARE_RUN, open = r.status === 'queued' || r.status === 'running';
        document.getElementById('si-run-text').innerHTML = '<strong>Compare with SESAR</strong> ' + (open
            ? 'is working on your changes: ' + r.pos + ' of ' + r.total + (r.total === 1 ? ' sample' : ' samples') + ' done.'
            : (r.status === 'done' ? 'is finished with your changes.' : 'stopped before all your changes were done.'));
        document.getElementById('si-run-open').textContent = open ? 'Show progress' : 'See the result';
        document.getElementById('si-run').hidden = !document.getElementById('si-cmp').hidden;
        if (open) setTimeout(function () {
            if (!document.getElementById('si-cmp').hidden) return;   // the run itself is on screen
            SesarUi.post('/sesar_compare.php', { action: 'run' }).then(function (j) {
                if (j.ok && j.run) COMPARE_RUN = j.run;
                runBanner();
            });
        }, 10000);
    }
    document.getElementById('si-run-open').addEventListener('click', openCompare);
    if (COMPARE_RUN) runBanner();
    if (/[?&]compare=1(&|$)/.test(window.location.search)) {   // the link in the email
        window.history.replaceState(null, '', window.location.pathname);
        if (COMPARE_RUN) window.addEventListener('load', openCompare);   // sesar_compare.js comes after this script
    }
    batchBtn.addEventListener('click', function () {
        SesarBatch.open({ samples: selectedRows(mintable).map(function (r) { return { id: r.id, name: r.name }; }),
                          appBase: STATUS.links.sesar, connected: STATUS.step === 'connected' });
    });
    // ------------------------------------------------------------------
    // IGSNs whose sample was deleted (Phase 7, Q2)
    // ------------------------------------------------------------------
    function renderOrphans() {
        var box = document.getElementById('si-orphans');
        box.hidden = ORPHANS.length === 0;
        document.getElementById('si-orphan-rows').innerHTML = ORPHANS.map(function (o, i) {
            var acts = o.state === 'deactivation_requested'
                ? '<span class="si-pill requested">Deactivation requested</span> <button type="button" class="si-btn si-quiet" data-oact="check" data-i="' + i + '">Check with SESAR</button>'
                  + (o.releasable ? '<button type="button" class="si-btn si-quiet" data-oact="release" data-i="' + i + '"'
                      + ' title="No deactivation request is waiting at SESAR after all: show this IGSN as active again. Nothing is sent to SESAR.">Show as active again</button>' : '')
                : '<button type="button" class="si-btn si-quiet" data-oact="keep" data-i="' + i + '" title="The specimen still exists: stop listing this IGSN here">Keep</button>'
                  + '<button type="button" class="si-btn si-quiet" data-oact="deact" data-i="' + i + '">Request deactivation</button>';
            return '<tr><td><a class="si-igsn" href="' + esc(o.landing_url) + '" target="_blank" rel="noopener">' + esc(o.igsn) + '</a>'
                + (o.name ? '<div class="si-muted">' + esc(o.name) + '</div>' : '') + '<div class="si-muted" id="si-omsg-' + i + '"></div></td>'
                + '<td class="si-oact">' + acts + '</td></tr>';
        }).join('');
    }
    document.getElementById('si-orphan-rows').addEventListener('click', function (e) {
        var b = e.target.closest('[data-oact]');
        if (!b || b.disabled) return;
        var i = +b.getAttribute('data-i'), o = ORPHANS[i], act = b.getAttribute('data-oact');
        var msg = document.getElementById('si-omsg-' + i);
        function run() {
            if (act === 'deact') {
                SesarDeactivate.open({ reg: o.reg, onDone: function (changed) { if (changed) window.location.reload(); } });
                return;
            }
            b.disabled = true;
            (act === 'keep' ? SesarDeactivate.keep(o.reg)
                : (act === 'release' ? SesarDeactivate.release({ reg: o.reg }) : SesarDeactivate.check({ reg: o.reg }))).then(function (j) {
                b.disabled = false;
                if (!j || !j.ok) { msg.textContent = (j && j.message) || 'Something went wrong.'; return; }
                if (act === 'check' && j.result.state === 'requested') { msg.textContent = j.result.message; return; }
                window.location.reload();
            });
        }
        if (act === 'deact' || act === 'check') {
            withConnection(act === 'deact' ? 'Request deactivation' : 'Check with SESAR', act === 'deact' ? 'request a deactivation' : 'check with SESAR', run);
        } else {
            run();
        }
    });
    renderOrphans();

    document.getElementById('si-report').addEventListener('click', function () {
        var has = function (r) { return r.state !== 'none'; };
        SesarReports.igsns({ selected: selectedRows(has).map(function (r) { return r.id; }),
                             shown: filtered().filter(has).map(function (r) { return r.id; }) });
    });
    var acctBtn = document.getElementById('si-acct-report'), acctMsg = document.getElementById('si-acct-msg');
    acctBtn.addEventListener('click', function () {
        if (STATUS.step !== 'connected') {
            acctMsg.innerHTML = '<div class="si-note si-err">Connect your SESAR account above first.</div>';
            return;
        }
        acctBtn.disabled = true;
        acctBtn.textContent = 'Preparing...';
        acctMsg.innerHTML = '';
        SesarReports.account({ format: document.getElementById('si-acct-fmt').value }).then(function (j) {
            acctBtn.disabled = false;
            acctBtn.textContent = 'Download account report';
            acctMsg.innerHTML = j.ok
                ? (j.notes ? '<div class="si-note si-err">' + esc(j.notes) + '</div>' : '')
                : '<div class="si-note si-err">' + esc(j.message || 'The report could not be made.') + '</div>';
        });
    });
    var findBtn = document.getElementById('si-findbatch');
    findBtn.hidden = STATUS.step !== 'connected';
    findBtn.addEventListener('click', function () {
        SesarBatch.find({ landingBase: STATUS.links.landing_base, onDone: function (changed) { if (changed) window.location.reload(); } });
    });
    document.getElementById('si-create').addEventListener('click', function () {
        withConnection('Create samples from IGSNs', 'create samples from IGSNs', function () {
            SesarPull.create({ onDone: function (changed) {
                if (!changed) return;
                try { sessionStorage.setItem('si-tab', 'import'); } catch (e) { /* storage blocked */ }
                window.location.reload();
            } });
        });
    });

    // Filters survive leaving the page and coming back (same tab).
    function saveFilters() {
        try { sessionStorage.setItem('si-filters', JSON.stringify({ q: q.value, state: fState.value, loc: fLoc.value, proj: fProj.value, dset: fDset.value })); } catch (e) { /* storage blocked */ }
    }
    fillProjects('', '');
    try {
        var saved = JSON.parse(sessionStorage.getItem('si-filters') || 'null');
        if (saved) {
            q.value = saved.q || '';
            if (fState.querySelector('option[value="' + (saved.state || '') + '"]')) fState.value = saved.state || '';
            if (fLoc.querySelector('option[value="' + (saved.loc || '') + '"]')) fLoc.value = saved.loc || '';
            fillProjects(saved.proj || '', saved.dset || '');
        }
    } catch (e) { /* storage blocked or bad JSON */ }
    fProj.addEventListener('change', function () { fillDatasets(''); });   // before the redraw below
    [q, fState, fLoc, fProj, fDset].forEach(function (el) {
        el.addEventListener(el === q ? 'input' : 'change', function () { shown = PAGE; saveFilters(); renderRows(); });
    });
    try {
        var savedSort = JSON.parse(sessionStorage.getItem('si-sort') || 'null');
        if (savedSort && SORT_KEY[savedSort.key]) sort = { key: savedSort.key, dir: savedSort.dir < 0 ? -1 : 1 };
    } catch (e) { /* storage blocked or bad JSON */ }
    function setSort(key) {
        sort = !key ? { key: null, dir: 1 } : { key: key, dir: sort.key === key ? -sort.dir : 1 };
        try { sessionStorage.setItem('si-sort', JSON.stringify(sort)); } catch (e) { /* storage blocked */ }
        shown = PAGE;
        renderRows();
    }
    document.querySelectorAll('#si-pane-mine th[data-sort] .si-sort').forEach(function (b) {
        b.addEventListener('click', function () { setSort(b.parentNode.getAttribute('data-sort')); });
    });
    document.getElementById('si-sortreset').addEventListener('click', function () { setSort(null); });
    document.getElementById('si-ready').addEventListener('click', function () {
        fState.value = 'none';
        fLoc.value = 'yes';
        shown = PAGE;
        saveFilters();
        renderRows();
    });
    more.addEventListener('click', function () { shown += PAGE; renderRows(); });
    renderRows();

    // ------------------------------------------------------------------
    // Tabs
    // ------------------------------------------------------------------
    var tabs = { mine: document.getElementById('si-tab-mine'), 'import': document.getElementById('si-tab-import') };
    var panes = { mine: document.getElementById('si-pane-mine'), 'import': document.getElementById('si-pane-import') };
    var impLoaded = false;
    function showTab(k) {
        Object.keys(tabs).forEach(function (t) {
            tabs[t].setAttribute('aria-selected', t === k ? 'true' : 'false');
            panes[t].hidden = t !== k;
        });
        try { sessionStorage.setItem('si-tab', k); } catch (e) { /* storage blocked */ }
        if (k === 'import' && !impLoaded) { impLoaded = true; loadImport(1); }
    }
    tabs.mine.addEventListener('click', function () { showTab('mine'); });
    tabs['import'].addEventListener('click', function () { showTab('import'); });

    // ------------------------------------------------------------------
    // Import from my SESAR account (one SESAR page at a time)
    // ------------------------------------------------------------------
    var imp = { page: 1, pages: 1, rows: [], selected: {}, busy: false, search: '', seq: 0 };
    var impRows = document.getElementById('si-imp-rows'), impCount = document.getElementById('si-imp-count');
    var impPrev = document.getElementById('si-imp-prev'), impNext = document.getElementById('si-imp-next'), impPage = document.getElementById('si-imp-page');
    var impAll = document.getElementById('si-imp-all'), impSel = document.getElementById('si-imp-selcount'), impCreate = document.getElementById('si-imp-create');
    var impQ = document.getElementById('si-imp-q');

    function loadImport(page) {
        if (STATUS.step !== 'connected') {
            impRows.innerHTML = '<tr><td colspan="5" class="si-muted">Connect your SESAR account above to see its samples.</td></tr>';
            impCount.textContent = '';
            return;
        }
        imp.busy = true;
        var seq = ++imp.seq;   // only the latest request may draw: a search sent while the first page loads must not be overwritten by it
        impRows.innerHTML = '<tr><td colspan="5" class="si-muted">Loading your samples from SESAR…</td></tr>';
        impPrev.hidden = impNext.hidden = true;
        fetch('/sesar_pull.php', {
            method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'import_page', page: page, search: imp.search })
        }).then(function (r) { return r.json(); }).catch(function () {
            return { ok: false, message: 'Could not reach StraboSpot. Please check your connection.' };
        }).then(function (j) {
            if (seq !== imp.seq) return;
            imp.busy = false;
            if (!j.ok) {
                impRows.innerHTML = '<tr><td colspan="5"><div class="si-note si-err">' + esc(j.message || 'Something went wrong.')
                    + ' <a href="#" data-imp-retry>Try again</a></div></td></tr>';
                return;
            }
            imp.page = j.page.page; imp.pages = j.page.pages; imp.rows = j.page.rows; imp.count = j.page.count;
            renderImport();
        });
    }

    function renderImport() {
        impCount.textContent = imp.count === 0 ? '' : imp.count + ' sample' + (imp.count === 1 ? '' : 's') + ' at SESAR'
            + (imp.search ? ' matching "' + imp.search + '"' : '');
        impRows.innerHTML = imp.rows.map(function (r, i) {
            var cb = r.holder ? '' : '<input type="checkbox" id="si-imp-' + i + '" data-igsn="' + esc(r.igsn) + '"' + (imp.selected[r.igsn] ? ' checked' : '') + '>'
                + '<label for="si-imp-' + i + '"><span class="si-sr">Import ' + esc(r.name || r.igsn) + '</span></label>';
            var meta = [r.object_type, r.material].filter(Boolean).join(', ');
            return '<tr><td class="si-cb">' + cb + '</td><td>' + esc(r.name || '(no name)')
                + (meta ? '<div class="si-muted">' + esc(meta) + '</div>' : '') + '</td>'
                + '<td class="si-igsn"><a href="' + esc(STATUS.links.landing_base + r.igsn) + '" target="_blank" rel="noopener">' + esc(r.igsn) + '</a></td>'
                + '<td>' + (r.holder ? '<a href="' + esc(r.holder.url) + '">' + esc(r.holder.name) + '</a>' : '<span class="si-muted">not yet</span>') + '</td>'
                + '<td class="si-col-loc">' + (r.has_location ? '<span class="si-coord" title="Latitude, longitude">' + esc(r.location) + '</span>' : '<span class="si-pill noloc">Missing</span>') + '</td></tr>';
        }).join('') || '<tr><td colspan="5" class="si-muted">' + (imp.search ? 'No samples match.' : 'Your SESAR account has no samples yet.') + '</td></tr>';
        impPrev.hidden = imp.page <= 1;
        impNext.hidden = imp.page >= imp.pages;
        impPage.textContent = imp.pages > 1 ? 'Page ' + imp.page + ' of ' + imp.pages : '';
        var open = imp.rows.filter(function (r) { return !r.holder; });
        impAll.checked = open.length > 0 && open.every(function (r) { return imp.selected[r.igsn]; });
        renderImpSel();
    }

    function renderImpSel() {
        var n = Object.keys(imp.selected).length;
        impSel.textContent = n === 0 ? 'Select SESAR samples to create them in StraboSamples.'
            : n + ' selected' + (n > MAX_RUN ? ' (at most ' + MAX_RUN + ' per run)' : '') + (imp.pages > 1 ? ' (kept across pages)' : '');
        impCreate.disabled = n === 0 || n > MAX_RUN;
        if (n > 0) stickTop();
        document.getElementById('si-imp-selbar').classList.toggle('si-stuck', n > 0);
        impCreate.textContent = n > 1 ? 'Create ' + n + ' samples' : 'Create sample';
    }

    impRows.addEventListener('change', function (e) {
        var g = e.target.getAttribute('data-igsn');
        if (g === null) return;
        if (e.target.checked) imp.selected[g] = true; else delete imp.selected[g];
        renderImport();
    });
    impRows.addEventListener('click', function (e) {
        if (e.target.hasAttribute('data-imp-retry')) { e.preventDefault(); loadImport(imp.page); }
    });
    impAll.addEventListener('change', function () {
        imp.rows.forEach(function (r) { if (!r.holder) { if (impAll.checked) imp.selected[r.igsn] = true; else delete imp.selected[r.igsn]; } });
        renderImport();
    });
    impPrev.addEventListener('click', function () { if (!imp.busy) loadImport(imp.page - 1); });
    impNext.addEventListener('click', function () { if (!imp.busy) loadImport(imp.page + 1); });
    impQ.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        imp.search = impQ.value.trim();
        loadImport(1);
    });
    impCreate.addEventListener('click', function () {
        SesarPull.create({ igsns: Object.keys(imp.selected), onDone: function (changed) {
            if (!changed) return;
            imp.selected = {};
            try { sessionStorage.setItem('si-tab', 'import'); } catch (e) { /* storage blocked */ }
            window.location.reload();   // the My samples list gains the new samples
        } });
    });

    var startTab = 'mine';
    try { startTab = sessionStorage.getItem('si-tab') === 'import' ? 'import' : 'mine'; } catch (e) { /* storage blocked */ }
    showTab(startTab);
})();
</script>
<script src="/assets/js/sesar_ui.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_ui.js'); ?>"></script>
<script src="/assets/js/sesar_mint.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_mint.js'); ?>"></script>
<script src="/assets/js/sesar_pull.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_pull.js'); ?>"></script>
<script src="/assets/js/sesar_compare.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_compare.js'); ?>"></script>
<script src="/assets/js/sesar_reports.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_reports.js'); ?>"></script>
<script src="/assets/js/sesar_batch.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_batch.js'); ?>"></script>
<script src="/assets/js/sesar_deactivate.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/sesar_deactivate.js'); ?>"></script>
<?php endif; ?>
    </div>
</div>

<?php
include("includes/mfooter.php");
