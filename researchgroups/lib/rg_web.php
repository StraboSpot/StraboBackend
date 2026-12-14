<?php
/**
 * File: rg_web.php
 * Description: Loads the Research Groups code for website pages
 *              (my_research_groups.php, research_group.php and
 *              research_group_action.php), with the pages' form secret and
 *              one-time result message.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/RgGroups.php';

/** MsDb over the page's $db wrapper. */
function rg_db($db) {
	return new MsDb($db);
}

/** This session's secret for the Research Groups forms (needs session_start). */
function rg_token() {
	if (empty($_SESSION['rg_token'])) {
		$_SESSION['rg_token'] = bin2hex(random_bytes(32));
	}
	return $_SESSION['rg_token'];
}

/** Did this form come from one of our own pages? */
function rg_token_ok($token) {
	return !empty($_SESSION['rg_token']) && is_string($token) && hash_equals($_SESSION['rg_token'], $token);
}

/** The hidden fields of every Research Groups form ($gid 0 = no group yet). */
function rg_form_fields($gid, $csrf) {
	return '<input type="hidden" name="gid" value="' . (int)$gid . '">'
		. '<input type="hidden" name="csrf" value="' . htmlspecialchars($csrf) . '">';
}

/** The result of the last action, shown once on the page for group $gid (0 = the list page). */
function rg_take_result($gid) {
	$r = isset($_SESSION['rg_result']) && (int)$_SESSION['rg_result']['gid'] === (int)$gid ? $_SESSION['rg_result'] : null;
	if ($r !== null) {
		unset($_SESSION['rg_result']);
	}
	return $r;
}

/** "Jane Doe (jane@x.edu)" from a user of RgGroups::users. */
function rg_who($user) {
	return $user['email'] !== '' && $user['email'] !== $user['name'] ? $user['name'] . ' (' . $user['email'] . ')' : $user['name'];
}
