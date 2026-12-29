<?php
/**
 * File: pilot_test.php
 * Description: RgPilot: while sharing is tried out, only the pilot accounts
 *              can start a research group or invite collaborators, nobody
 *              else sees a trace of it, and a person a pilot invited can use
 *              what they were invited to. The pages are checked only on a
 *              site WITHOUT $sharing_open_to_all in its config (as the live
 *              site); elsewhere that part is skipped.
 *              Run in the container: php /srv/app/www/tests/researchgroups/pilot_test.php
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once '/srv/app/www/includes/config.inc.php';
require_once '/srv/app/www/db.php';
require_once '/srv/app/www/researchgroups/lib/rg_web.php';
require_once '/srv/app/www/experimental/lib/ExpCollab.php';
$siteOpen = RgPilot::isOpen();
$fieldOpen = RgPilot::fieldIsOpen();
$GLOBALS['sharing_open_to_all'] = false; // this process: as the live site
$GLOBALS['sharing_field_open_to_all'] = false;

$PREFIX = 'ZZ pilot test ';
$run = bin2hex(random_bytes(4));
$failures = 0;
$sessionFiles = array();
function check($label, $cond, $detail = null) {
	global $failures;
	echo ($cond ? '  PASS' : '  FAIL') . "  $label" . (!$cond && $detail !== null ? '  -> ' . substr((string)$detail, 0, 300) : '') . "\n";
	if (!$cond) $failures++;
}
function refused($fn) {
	try { $fn(); } catch (RgError $e) { return $e->getMessage(); }
	return null;
}
function forgeSession($pkey) {
	global $sessionFiles;
	$path = '/var/lib/php/sessions/sess_' . ($sid = bin2hex(random_bytes(13)));
	file_put_contents($path, 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';LAST_ACTIVITY|i:' . time() . ';');
	chmod($path, 0600); chown($path, 'www-data');
	$sessionFiles[] = $path;
	return $sid;
}
function page($method, $path, $sid, $form = null) {
	$ch = curl_init('http://localhost' . $path);
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 60,
		CURLOPT_HTTPHEADER => array('Cookie: PHPSESSID=' . $sid));
	if ($form !== null) $o[CURLOPT_POSTFIELDS] = http_build_query($form);
	curl_setopt_array($ch, $o);
	$raw = curl_exec($ch);
	$hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	return array('code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => substr($raw, $hs),
		'location' => preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $hs), $m) ? $m[1] : '');
}
function csrf($sid, $path) {
	return preg_match('/name="csrf" value="([0-9a-f]{64})"/', page('GET', $path, $sid)['body'], $m) ? $m[1] : '';
}
function cleanup() {
	global $db, $PREFIX;
	$db->prepare_query("DELETE FROM strabogroups.groups WHERE name LIKE $1", array($PREFIX . '%'));
	$db->prepare_query("DELETE FROM straboexp.collaborators WHERE project_uuid IN (SELECT uuid FROM straboexp.project WHERE name LIKE $1)", array($PREFIX . '%'));
	$db->prepare_query("DELETE FROM straboexp.project WHERE name LIKE $1", array($PREFIX . '%'));
}

$pilot = RgPilot::USERPKEYS[0];
$who = function ($email) use ($db) { return (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email = $1 AND deleted = false", array($email)); };
$guestEmail = 'editor@test.strabospot.org';
$guest = $who($guestEmail);
$other = $who('outsider@test.strabospot.org');
if ($guest <= 0 || $other <= 0) { fwrite(STDERR, "Missing fixture users (tests/collaboration/setup_test_data.php)\n"); exit(2); }
$rg = rg_db($db);
cleanup();

try {
	$project = function ($owner, $name) use ($db, $PREFIX, $run) {
		$uuid = sprintf("%s-0000-4000-8000-%012x", $run, $owner);
		$db->prepare_query("INSERT INTO straboexp.project (userpkey, uuid, name, created_timestamp, modified_timestamp) VALUES ($1, $2, $3, now(), now())", array($owner, $uuid, "$PREFIX$name $run"));
		return $uuid;
	};
	$mine = $project($pilot, 'mine');
	$theirs = $project($other, 'theirs');

	echo "\n== The rules\n";
	check('only account 3 is on the list', RgPilot::USERPKEYS === array(3));
	check('pilot may start, others and nobody may not', RgPilot::canStart($pilot) && !RgPilot::canStart($other) && !RgPilot::canStart(0) && !RgPilot::canStart(null));
	check('others cannot make a group', refused(function () use ($rg, $other, $PREFIX) { RgGroups::create($rg, $other, $PREFIX . 'no'); }) === RgPilot::REFUSAL);
	check('others cannot invite to their own project', refused(function () use ($rg, $other, $theirs, $guestEmail) { ExpCollab::invite($rg, $other, $theirs, $guestEmail, 'viewer'); }) === RgPilot::REFUSAL);
	$G = RgGroups::create($rg, $pilot, "{$PREFIX}Lab $run");
	check('the pilot can', $G > 0);
	$GLOBALS['sharing_open_to_all'] = true;
	check('open to all: everyone may', RgPilot::canStart($other) && !RgPilot::canStart(0));
	check('that does not open StraboField projects', !RgField::mayAdd($other) && RgField::addable($rg, $other) === array());
	$own = $other . '-1';
	check('and the server refuses them', refused(function () use ($rg, $other, $own) { RgField::needAddable($rg, $other, 0, array('project_id' => $own, 'owner_pkey' => $other)); })
		=== 'Sharing StraboField projects is not available for your account yet.');
	$GLOBALS['sharing_field_open_to_all'] = true;
	$GLOBALS['sharing_open_to_all'] = false;
	check('the StraboField switch opens those, and no groups', RgField::mayAdd($other) && !RgPilot::canStart($other));
	$GLOBALS['sharing_field_open_to_all'] = false;

	if ($siteOpen) {
		echo "\n== The pages: SKIPPED, this site is open to all\n";
	} else {
		$S = array('pilot' => forgeSession($pilot), 'guest' => forgeSession($guest), 'other' => forgeSession($other));
		$menu = 'href="/my_research_groups">My Research Groups</a></li>';

		echo "\n== Somebody else\n";
		$b = page('GET', '/my_experimental_data', $S['other'])['body'];
		check('their page works and lists their project', strpos($b, "{$PREFIX}theirs $run") !== false);
		check('no menu entry, no Collaborators option, no word of sharing', strpos($b, 'my_research_groups') === false && strpos($b, 'value="collaborators"') === false
			&& stripos(strip_tags(preg_replace('#<(style|script)\b.*?</\1>#s', '', $b)), 'research group') === false);
		check('/my_research_groups sends them away', page('GET', '/my_research_groups', $S['other'])['location'] === '/my_experimental_data');
		check('a group\'s address shows nothing of it', strpos(page('GET', "/research_group?g=$G", $S['other'])['body'], "Lab $run") === false);
		check('/experimental_collaborators of their own project sends them away', page('GET', "/experimental_collaborators?p=$theirs", $S['other'])['location'] === '/my_experimental_data');

		echo "\n== The pilot\n";
		$b = page('GET', '/my_experimental_data', $S['pilot'])['body'];
		check('menu entry and Collaborators option', strpos($b, $menu) !== false && strpos($b, 'value="collaborators"') !== false);
		check('the form that starts a group', strpos(page('GET', '/my_research_groups', $S['pilot'])['body'], 'Start a research group') !== false);
		check('the collaborators page of their project', strpos(page('GET', "/experimental_collaborators?p=$mine", $S['pilot'])['body'], 'Send Invitations') !== false);

		echo "\n== Somebody the pilot invited\n";
		RgGroups::invite($rg, $pilot, $G, $guestEmail, 'editor');
		ExpCollab::invite($rg, $pilot, $mine, $guestEmail, 'editor');
		$b = page('GET', '/my_experimental_data', $S['guest'])['body'];
		check('both invitations wait on My StraboExperimental Data', strpos($b, "Lab $run") !== false && strpos($b, "mine $run") !== false);
		$b = page('GET', '/my_research_groups', $S['guest']);
		check('My Research Groups opens, without the form that starts one', $b['code'] === 200 && strpos($b['body'], "Lab $run") !== false && strpos($b['body'], 'Start a research group') === false);
		$c = csrf($S['guest'], '/my_research_groups');
		$t = $db->get_var_prepared("SELECT invite_token FROM strabogroups.members WHERE group_id = $1 AND user_pkey = $2", array($G, $guest));
		page('POST', '/research_group_action', $S['guest'], array('gid' => $G, 'csrf' => $c, 'action' => 'accept', 'token' => $t));
		check('they join and the group page opens', strpos(page('GET', "/research_group?g=$G", $S['guest'])['body'], "Lab $run") !== false);
		$t = $db->get_var_prepared("SELECT invite_token FROM straboexp.collaborators WHERE project_uuid = $1 AND user_pkey = $2", array($mine, $guest));
		page('POST', '/experimental_collaborators_action', $S['guest'], array('project' => $mine, 'csrf' => $c, 'action' => 'accept', 'token' => $t));
		$b = page('GET', '/my_experimental_data', $S['guest'])['body'];
		check('the project is listed, with its Collaborators page', strpos($b, "mine $run") !== false && strpos($b, 'value="collaborators"') !== false
			&& page('GET', "/experimental_collaborators?p=$mine", $S['guest'])['code'] === 200, 'listed ' . var_export(strpos($b, "mine $run") !== false, true) . ', option ' . var_export(strpos($b, 'value="collaborators"') !== false, true) . ', page ' . json_encode(array_diff_key(page('GET', "/experimental_collaborators?p=$mine", $S['guest']), array('body' => 1))));
		page('POST', '/research_group_action', $S['guest'], array('gid' => 0, 'csrf' => $c, 'action' => 'create', 'name' => "{$PREFIX}Sneak $run"));
		check('they cannot start a group with a hand-made request', (int)$db->get_var_prepared("SELECT count(*) FROM strabogroups.groups WHERE name = $1", array("{$PREFIX}Sneak $run")) === 0);
	}
} finally {
	cleanup();
	foreach ($sessionFiles as $f) @unlink($f);
}
echo "\n" . ($failures === 0 ? 'ALL PASS' : "$failures FAILED") . "\n";
exit($failures === 0 ? 0 : 1);
