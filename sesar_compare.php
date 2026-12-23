<?php
/**
 * File: sesar_compare.php
 * Description: JSON endpoint behind "Compare with SESAR" on the IGSN page.
 *              POST, JSON body {action, ...}; session-authenticated and
 *              gated by SesarAccess::canUse. The browser applies one sample
 *              per call; SesarCompare checks everything again.
 *
 *              Actions:
 *                scan   {sample_ids[]}                          -> {ok, scan}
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
require_once __DIR__ . '/includes/sesar/SesarCompare.php';
require_once __DIR__ . '/includes/sesar/SesarCompareProgress.php';
SesarEndpoint::gate($userpkey);

$client = new SesarClient();
$conn = new SesarConnection($db, $client);
$views = new SesarSampleView($db, $neodb);
$mint = new SesarMint($db, $client, $conn, new SesarVocab($db, $client), $views, SesarMint::serviceSpineWriter($db, $neodb));
$pull = new SesarPull($db, $client, $conn, $views, $neodb);
$compare = new SesarCompare($db, $client, $conn, $views, $mint, $pull, new SesarPush($db, $client, $conn, $views, $mint, $pull));
$progress = new SesarCompareProgress($db, $client->environment());
$str = SesarEndpoint::reader($input);

try {
	switch ($input['action']) {
		case 'scan':
			$ids = isset($input['sample_ids']) && is_array($input['sample_ids']) ? array_values(array_filter($input['sample_ids'], 'is_scalar')) : array();
			if (empty($ids)) SesarEndpoint::out(400, array('ok' => false, 'error' => 'validation', 'message' => 'Choose at least one sample.'));
			SesarEndpoint::out(200, array('ok' => true, 'scan' => $compare->scan($userpkey, $ids), 'saved' => (object)$progress->load($userpkey)));
			break;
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
			SesarEndpoint::out(200, array('ok' => true, 'left' => $progress->left($userpkey)));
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
