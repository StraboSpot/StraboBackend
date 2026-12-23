<?php
/**
 * File: sesar_compare.php
 * Description: JSON endpoint behind "Compare with SESAR" on the IGSN page.
 *              POST, JSON body {action, ...}; session-authenticated and
 *              gated by SesarAccess::canUse. What the user applies is done
 *              in the background (SesarCompareRun); SesarCompare checks
 *              everything again.
 *
 *              Actions:
 *                left   {}                -> {ok, left|null, run|null}
 *                scan   {sample_ids[]}    -> {ok, scan, saved{}}
 *                save   {set{item: value}} | clear {}  -> {ok}
 *                start  {jobs[], email} | retry {} | run {} | stop {} -> {ok, run}
 *                email  {on} | seen {}    -> {ok}
 *                apply  {sample_id, igsn, move_from, add,
 *                        choices{field: {side, ours, theirs}}}  -> {ok, result}
 *              Errors: {ok:false, error, message, fields}
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/includes/sesar/SesarEndpoint.php';
$userpkey = SesarEndpoint::user();
$input = SesarEndpoint::json();

include_once __DIR__ . '/includes/config.inc.php';
include __DIR__ . '/db.php';
include __DIR__ . '/neodb.php';
require_once __DIR__ . '/includes/sesar/SesarCompareRun.php';
SesarEndpoint::gate($userpkey);

$client = new SesarClient();
$conn = new SesarConnection($db, $client);
$compare = SesarCompareRun::compare($db, $neodb, $client, $conn);
$run = new SesarCompareRun($db, $client->environment());
$progress = new SesarCompareProgress($db, $client->environment());
$str = SesarEndpoint::reader($input);

try {
	switch ($input['action']) {
		case 'scan':
			$ids = isset($input['sample_ids']) && is_array($input['sample_ids']) ? array_values(array_filter($input['sample_ids'], 'is_scalar')) : array();
			if (empty($ids)) SesarEndpoint::out(400, array('ok' => false, 'error' => 'validation', 'message' => 'Choose at least one sample.'));
			SesarEndpoint::out(200, array('ok' => true, 'scan' => $compare->scan($userpkey, $ids), 'saved' => (object)$progress->load($userpkey)));
			break;
		// One sample, now. Pages opened before 12-23 still send this; the page itself uses 'start'.
		case 'apply':
			$result = $compare->apply($userpkey, $str('sample_id'), array(
				'igsn'      => $str('igsn'),
				'move_from' => $str('move_from'),
				'add'       => !empty($input['add']),
				'choices'   => isset($input['choices']) && is_array($input['choices']) ? $input['choices'] : array(),
			));
			$progress->applied($userpkey, $str('sample_id'), $result['igsn'], empty($result['skipped']));
			SesarEndpoint::out(200, array('ok' => true, 'result' => $result));
			break;
		// The choices of a run that is not applied yet (SesarCompareProgress). None of these calls SESAR.
		case 'left':
			SesarEndpoint::out(200, array('ok' => true, 'left' => $progress->left($userpkey), 'run' => $run->view($userpkey)));
			break;
		// The background run (SesarCompareRun).
		case 'start':
		case 'retry':
			$conn->accessToken($userpkey);   // says so now when SESAR has to be connected again
			$uuid = $input['action'] === 'retry' ? $run->retry($userpkey)
				: $run->start($userpkey, isset($input['jobs']) && is_array($input['jobs']) ? $input['jobs'] : array(), !empty($input['email']));
			SesarCompareRun::kick($uuid);
			SesarEndpoint::out(200, array('ok' => true, 'run' => $run->view($userpkey)));
			break;
		case 'run':
			SesarCompareRun::recover($db, $userpkey);
			SesarEndpoint::out(200, array('ok' => true, 'run' => $run->view($userpkey)));
			break;
		case 'stop':
			$run->stop($userpkey);
			SesarEndpoint::out(200, array('ok' => true, 'run' => $run->view($userpkey)));
			break;
		case 'email':
			$run->email($userpkey, !empty($input['on']));
			SesarEndpoint::out(200, array('ok' => true));
			break;
		case 'seen':
			$run->seen($userpkey);
			SesarEndpoint::out(200, array('ok' => true));
			break;
		case 'save':
			$progress->save($userpkey, isset($input['set']) && is_array($input['set']) ? $input['set'] : array());
			SesarEndpoint::out(200, array('ok' => true));
			break;
		case 'clear':
			$progress->clear($userpkey);
			SesarEndpoint::out(200, array('ok' => true));
			break;
		default:
			SesarEndpoint::out(400, array('ok' => false, 'error' => 'unknown_action', 'message' => 'Unknown action.'));
	}
} catch (SesarError $e) {
	SesarEndpoint::fail(SesarEndpoint::timeout($e), array(403, 404, 409, 410));
}
