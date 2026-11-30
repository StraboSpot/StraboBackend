<?php
/**
 * File: tests/fieldcamp/project_wizard_test.php
 * Description: Suite for the Field Project Wizard (2026-11-30): the Field Camp
 *              Wizard without accounts, for any user. A fieldcamp row of kind
 *              'project' is one person's own prepared project.
 *
 *              Who may use it (every account but a camp account), the list
 *              page and the menu entry, creating a project, the steps it has
 *              and the ones it does not, the posts refused for it, the
 *              package download, what the app is offered (GET /db/profile
 *              "prepared_projects" with id "p<pkey>", GET
 *              /db/projectPackage/{id}, POST .../installed), the limit per
 *              account, delete and the admin's restore, and that the Field
 *              Camp Wizard never lists a project.
 *
 *              Offline maps are switched off, so no tile server is needed.
 *
 *              Fixture users 94821 to 94823 and camp usernames starting
 *              "fptest99_"; everything the suite makes is removed again.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/fieldcamp/project_wizard_test.php
 *
 * @package    StraboSpot Tests
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'db/strabospotclass.php';
require_once 'includes/fieldcamp/FieldCamp.php';
require_once 'includes/fieldcamp/FieldCampPackage.php';
require_once 'includes/fieldcamp/FieldCampTiles.php';

$OWNER = 94821; $OTHER = 94822; $INSTR = 94823;
$FIX = array($OWNER => 'fptest99-owner@example.org', $OTHER => 'fptest99-other@example.org', $INSTR => 'fptest99-instructor@example.org');
$PW = 'fixture-pw';
$BASE = 'http://localhost';
$SESS = '/var/lib/php/sessions';
$TOKEN = bin2hex(random_bytes(16));

$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 700) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }
function fixture_pkeys() {
	global $db, $FIX;
	$pks = array_keys($FIX);
	$rows = $db->get_results_prepared("select pkey from users where email like 'fptest99\\_%'", array());
	if ($rows) foreach ($rows as $r) $pks[] = (int)$r->pkey;
	return $pks;
}
function rm_files() {
	global $db, $FIX;
	$fix = implode(',', array_keys($FIX));
	$rows = $db->get_results_prepared("select files_token from fieldcamp where owner_user_pkey in ($fix)", array());
	foreach (($rows ? $rows : array()) as $r) {
		$t = preg_replace('/[^a-f0-9]/', '', (string)$r->files_token);
		if (strlen($t) === 32 && is_dir("/srv/app/www/fieldcamp_files/$t")) { foreach (glob("/srv/app/www/fieldcamp_files/$t/*") as $f) @unlink($f); @rmdir("/srv/app/www/fieldcamp_files/$t"); }
	}
}
function cleanup() {
	global $db, $neodb, $FIX;
	rm_files();
	$in = implode(',', fixture_pkeys());
	$neodb->query("MATCH (n) WHERE n.userpkey IN [$in] DETACH DELETE n");
	$fix = implode(',', array_keys($FIX));
	$rows = $db->get_results_prepared("select pkey from fieldcamp where owner_user_pkey in ($fix)", array());
	if ($rows) {
		$cin = implode(',', array_map(function ($r) { return (int)$r->pkey; }, $rows));
		foreach (array('fieldcamp_account', 'fieldcamp_viewer', 'fieldcamp_map', 'fieldcamp_unit', 'fieldcamp_unit_source') as $t) $db->query("delete from $t where fieldcamp_pkey in ($cin)");
		$db->query("delete from fieldcamp where pkey in ($cin)");
	}
	$db->query("delete from fieldcamp_account where user_pkey in ($in)");
	$db->query("delete from fieldcamp_instructors where user_pkey in ($fix)");
	$db->query("delete from apptokens where email like 'fptest99%'");
	$db->query("delete from users where pkey in ($in)");
}
$sids = array();
function forge($pkey, $email) {
	global $SESS, $sids, $TOKEN;
	$sid = substr(bin2hex(random_bytes(16)), 0, 26);
	file_put_contents("$SESS/sess_$sid", 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';username|s:' . strlen($email) . ':"' . $email . '";LAST_ACTIVITY|i:' . time() . ';'
		. 'fieldcamp_csrf|s:' . strlen($TOKEN) . ':"' . $TOKEN . '";');
	chmod("$SESS/sess_$sid", 0600); @chown("$SESS/sess_$sid", 'www-data'); @chgrp("$SESS/sess_$sid", 'www-data');
	$sids[] = $sid;
	return $sid;
}
/** [code, body, Location]; redirects are not followed. */
function web($path, $sid) {
	global $BASE;
	$ch = curl_init($BASE . $path);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $sid ? array('Cookie: PHPSESSID=' . $sid) : array()));
	$raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	$loc = preg_match('/^Location:\s*(.+)$/mi', substr((string)$raw, 0, $hs), $m) ? trim($m[1]) : '';
	return array($code, substr((string)$raw, $hs), $loc);
}
/** Post to the action script and follow its redirect: [code of the page it leads to, that page, Location]. */
function post($sid, $fields) {
	global $BASE, $TOKEN;
	$ch = curl_init("$BASE/field_camp_action");
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HEADER => true, CURLOPT_POST => true,
		CURLOPT_POSTFIELDS => http_build_query($fields + array('csrf' => $TOKEN)), CURLOPT_HTTPHEADER => $sid ? array('Cookie: PHPSESSID=' . $sid) : array()));
	$raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	$loc = preg_match('/^Location:\s*(.+)$/mi', substr((string)$raw, 0, $hs), $m) ? trim($m[1]) : '';
	if ($loc === '') return array($code, substr((string)$raw, $hs), '');
	list($c2, $b2) = web($loc, $sid);
	return array($c2, $b2, $loc);
}
function noisy($body) { return preg_match('~<b>(Warning|Notice|Deprecated|Fatal error|Parse error)</b>~', $body) === 1; }
/** An API call with Basic login: [code, body, headers]. */
function call($method, $path, $cred, $json = null, $headers = array()) {
	global $BASE;
	$ch = curl_init("$BASE/db/$path");
	$opts = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => $cred, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 120, CURLOPT_HEADER => true);
	if ($method === 'HEAD') $opts[CURLOPT_NOBODY] = true;
	if ($json !== null) { $headers[] = 'Content-Type: application/json'; $opts[CURLOPT_POSTFIELDS] = json_encode($json); }
	if ($headers) $opts[CURLOPT_HTTPHEADER] = $headers;
	curl_setopt_array($ch, $opts);
	$raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	return array($code, substr((string)$raw, $hs), substr((string)$raw, 0, $hs));
}
function hdr($headers, $name) { return preg_match('/^' . preg_quote($name, '/') . ':\s*(.+)$/mi', $headers, $m) ? trim($m[1]) : ''; }
function prepared($cred) { list($code, $body) = call('GET', 'profile', $cred); $p = json_decode($body, true); return array($code, is_array($p) ? ($p['prepared_projects'] ?? null) : null, $p); }
function area_json() { return json_encode(array(array('name' => 'Area 1', 'west' => -105.30, 'south' => 38.50, 'east' => -105.20, 'north' => 38.58))); }
/** A project made through the classes: with a study area and offline maps switched off, so its package is ready. */
function new_project($owner, $name, $withArea = true) {
	global $db;
	list($clean) = FieldCamp::validateBasics(array('project_name' => $name), 'project');
	$id = FieldCamp::createCamp($db, $owner, $clean, 'project');
	if ($withArea) {
		FieldCamp::saveArea($db, $id, array('west' => -105.30, 'south' => 38.50, 'east' => -105.20, 'north' => 38.58));
		FieldCampTiles::saveChoice($db, FieldCamp::getCamp($db, $id), 0, array());
	}
	return $id;
}

cleanup();
foreach ($FIX as $pk => $email) {
	$db->prepare_query("insert into users (pkey, firstname, lastname, password, hash, email, active) values ($1, 'FP', 'Test', crypt('fixture-pw', gen_salt('md5')), $2, $3, true)",
		array($pk, 'fptest99hash' . $pk, $email));
	$neodb->query("CREATE (:User {userpkey: $pk, email: '$email', firstname: 'FP', lastname: 'Test'})");
}
$credO = $FIX[$OWNER] . ":$PW"; $credX = $FIX[$OTHER] . ":$PW";
$sidO = forge($OWNER, $FIX[$OWNER]); $sidX = forge($OTHER, $FIX[$OTHER]); $sidI = forge($INSTR, $FIX[$INSTR]);
$sidA = forge(3, (string)$db->get_var_prepared("select email from users where pkey = 3", array()));

// A camp of the instructor with one camp account, to prove the two wizards stay apart.
FieldCamp::addInstructor($db, $INSTR, 'project wizard test', 3);
list($clean) = FieldCamp::validateBasics(array('camp_name' => 'FP Camp', 'camp_year' => '2027', 'project_name' => 'FP Camp Project'));
$campid = FieldCamp::createCamp($db, $INSTR, $clean);
FieldCamp::saveArea($db, $campid, array('west' => -105.30, 'south' => 38.50, 'east' => -105.20, 'north' => 38.58));
FieldCampTiles::saveChoice($db, FieldCamp::getCamp($db, $campid), 0, array());
FieldCamp::createAccounts($db, $neodb, FieldCamp::getCamp($db, $campid), 'fptest99_c{n}', 1, 'camp-pass-99');
$campAcc = FieldCamp::listAccounts($db, $campid);
$CAMPUSER = (int)$campAcc[0]->user_pkey;
$sidC = forge($CAMPUSER, 'fptest99_c1');

// ===========================================================================
section('Who may use it');
check('this server has the project kind (sql/fieldcamp.sql applied)', FieldCamp::projectsInstalled($db));
check('an ordinary account may', FieldCamp::canUseProjects($db, $OWNER) && FieldCamp::canStart($db, $OWNER, 'project'));
check('an ordinary account still may not start a camp', !FieldCamp::canStart($db, $OWNER, 'camp') && !FieldCamp::canUse($db, $OWNER));
check('a camp account may not', !FieldCamp::canUseProjects($db, $CAMPUSER));
check('nobody (0) may not', !FieldCamp::canUseProjects($db, 0));
list($code, $body) = web('/field_project_wizard', $sidC);
check('a camp account gets "Not found." on the list page', $code === 404 && trim($body) === 'Not found.', $code);
list($code, $body) = web('/field_project?new=1', $sidC);
check('and on a new project', $code === 404, $code);
list($code, $body, $loc) = web('/field_project_wizard', null);
check('signed out: sent to log in, no page', $code !== 200 && strpos($body, 'Field Project Wizard') === false, $code);

// ===========================================================================
section('The list page and the menu');
list($code, $body) = web('/field_project_wizard', $sidO);
check('the list page opens for an ordinary account', $code === 200 && !noisy($body) && strpos($body, '<h2>Field Project Wizard</h2>') !== false, $code);
check('it is empty and offers "New project"', strpos($body, 'No prepared projects yet') !== false && strpos($body, 'href="/field_project?new=1"') !== false);
check('the account menu has the Field Project Wizard entry', strpos($body, '<li><a href="/field_project_wizard">Field Project Wizard</a></li>') !== false);
check('and not the Field Camp Wizard entry', strpos($body, 'href="/field_camp_wizard"') === false);
list($code, $body) = web('/field_camp_wizard', $sidO);
check('the Field Camp Wizard stays "Not found." for an ordinary account', $code === 404);
list($code, $body) = web('/field_camp?new=1', $sidO);
check('and so does a new field camp', $code === 404);
list($code, $body) = web('/field_camp_wizard', $sidC);
check('a camp account has neither menu entry', strpos($body, 'field_project_wizard') === false);

// ===========================================================================
section('A new project');
list($code, $body) = web('/field_project?new=1', $sidO);
check('the new project page opens', $code === 200 && !noisy($body) && strpos($body, '<h2>New Field Project</h2>') !== false, $code);
check('it asks for a project name and dates, not a camp name or year', strpos($body, 'name="project_name"') !== false && strpos($body, 'name="start_date"') !== false
	&& strpos($body, 'name="camp_name"') === false && strpos($body, 'name="camp_year"') === false);
check('it says it is a project', strpos($body, '<input type="hidden" name="kind" value="project">') !== false && strpos($body, 'Create project') !== false);
check('its steps: no Accounts, no Student work', strpos($body, 'Rock units') !== false && strpos($body, 'Package') !== false && strpos($body, '>Accounts<') === false && strpos($body, 'Student work') === false);
list($code, $body, $loc) = post($sidO, array('action' => 'create', 'kind' => 'project', 'project_name' => ''));
check('no name: refused, with the reason', strpos($loc, '/field_project?new=1') !== false && strpos($body, 'Enter a name for the project.') !== false && !noisy($body), $loc);
list($code, $body, $loc) = post($sidO, array('action' => 'create', 'kind' => 'project', 'project_name' => 'Baraboo Mapping', 'start_date' => '2027-06-01', 'end_date' => '2027-06-20'));
$pid = preg_match('~/field_project\?id=(\d+)&step=area~', $loc, $m) ? (int)$m[1] : 0;
check('created: on to the study area, at /field_project', $pid > 0 && $code === 200 && !noisy($body) && strpos($body, 'Project created. Next, choose the study area.') !== false, $loc);
$row = FieldCamp::getCamp($db, $pid);
check('the row is a project of that account, named after the project', $row && FieldCamp::isProject($row) && (int)$row->owner_user_pkey === $OWNER
	&& $row->project_name === 'Baraboo Mapping' && $row->camp_name === 'Baraboo Mapping' && (int)$row->camp_year === (int)date('Y') && substr((string)$row->start_date, 0, 10) === '2027-06-01', $row);
check('no account was made for it', (int)$db->get_var_prepared("select count(*) from fieldcamp_account where fieldcamp_pkey = $1", array($pid)) === 0);
check('the study area page talks about you, not a camp', strpos($body, 'where you will work') !== false && strpos($body, 'A project can have up to') !== false);

// ===========================================================================
section('The steps');
list($code, $body) = web("/field_project?id=$pid", $sidO);
check('Basics opens with the project name', $code === 200 && !noisy($body) && strpos($body, '<h2>Baraboo Mapping</h2>') !== false && strpos($body, 'value="Baraboo Mapping"') !== false);
check('its links stay at /field_project', strpos($body, "/field_project?id=$pid&amp;step=area") !== false && strpos($body, '/field_camp?id=') === false && strpos($body, 'href="/field_project_wizard">&laquo; All projects') !== false);
check('Basics offers "Delete this prepared project..."', strpos($body, 'Delete this prepared project...') !== false);
list($code, $body) = web("/field_project?id=$pid&step=accounts", $sidO);
check('step=accounts is not a step: Basics shows', $code === 200 && strpos($body, 'Accounts for this camp') === false && strpos($body, 'name="project_name"') !== false);
list($code, $body) = web("/field_project?id=$pid&step=roster", $sidO);
check('step=roster is not a step either', $code === 200 && strpos($body, '<h4>Student work</h4>') === false);
list($code, $body) = web("/field_project?id=$pid&ajax=password", $sidO);
check('the camp password answer is empty', trim($body) === '[]', $body);
list($code, $body) = web("/field_project?id=$pid&ajax=plan&template=fptest99_z{n}&count=2", $sidO);
check('the account preview answer is empty', trim($body) === '[]', $body);
list($code, $body) = web("/field_camp?id=$pid", $sidO);
check('opened by the camp address it is still the project page', $code === 200 && strpos($body, "/field_project?id=$pid&amp;step=area") !== false && strpos($body, '>Accounts<') === false);

list($code, $body, $loc) = post($sidO, array('action' => 'area', 'id' => $pid, 'areas_json' => area_json(), 'goto' => 'maps'));
$row = FieldCamp::getCamp($db, $pid);
$areaSaved = $row->bbox_west !== null && $row->bbox_west !== '';
if (!$areaSaved) { FieldCamp::saveArea($db, $pid, array('west' => -105.30, 'south' => 38.50, 'east' => -105.20, 'north' => 38.58)); $row = FieldCamp::getCamp($db, $pid); }
check('the study area post is taken and leads to Maps', $areaSaved && strpos($loc, "/field_project?id=$pid&step=maps") !== false && $code === 200 && !noisy($body), $loc);
check('Maps talks about the project, not the students', strpos($body, "students'") === false && strpos($body, 'added to the project as a custom map') !== false);
list($code, $body) = web("/field_project?id=$pid&step=tiles", $sidO);
check('Offline maps opens and talks about you', $code === 200 && !noisy($body) && strpos($body, 'how far you can zoom in') !== false && strpos($body, 'students') === false);
list($code, $body) = web("/field_project?id=$pid&step=units", $sidO);
check('Rock units opens', $code === 200 && !noisy($body) && strpos($body, 'geologic unit tag in the project') !== false);
list($code, $body, $loc) = post($sidO, array('action' => 'tiles_save', 'id' => $pid, 'offline' => '0', 'goto' => 'package'));
check('offline maps switched off: on to Package', strpos($loc, "/field_project?id=$pid&step=package") !== false && $code === 200 && !noisy($body), $loc);
check('Package explains the sign-in offer and loading by hand, for your device', strpos($body, 'Getting the project onto your device') !== false
	&& strpos($body, 'StraboField offers it when you sign in') !== false && strpos($body, 'Unzip and Save') !== false && strpos($body, 'student') === false);
list($code, $body, $loc) = post($sidO, array('action' => 'basics', 'id' => $pid, 'project_name' => 'Baraboo Mapping 2027', 'start_date' => '2027-06-01', 'end_date' => '2027-06-20'));
$row = FieldCamp::getCamp($db, $pid);
check('Basics renames the project (and the row with it)', $row->project_name === 'Baraboo Mapping 2027' && $row->camp_name === 'Baraboo Mapping 2027' && strpos($loc, "/field_project?id=$pid&step=basics") !== false, $loc);

// ===========================================================================
section('Posts that are not for a project');
$usersBefore = (int)$db->get_var_prepared("select count(*) from users", array());
foreach (array('accounts_create' => array('username_template' => 'fptest99_z{n}', 'count' => 2, 'password' => 'abcd1234'), 'accounts_deactivate' => array(), 'accounts_remove' => array('confirm' => 'Baraboo Mapping 2027'),
	'viewer_add' => array('email' => $FIX[$OTHER]), 'copy_account' => array('user' => $OTHER)) as $action => $extra) {
	list($code, $body) = post($sidO, array('action' => $action, 'id' => $pid) + $extra);
	check("$action: Not found.", $code === 404 && trim($body) === 'Not found.', $code . ' ' . substr($body, 0, 80));
}
check('no account was created', (int)$db->get_var_prepared("select count(*) from users", array()) === $usersBefore
	&& (int)$db->get_var_prepared("select count(*) from users where email like 'fptest99\\_z%'", array()) === 0);
check('no co-instructor was added', (int)$db->get_var_prepared("select count(*) from fieldcamp_viewer where fieldcamp_pkey = $1", array($pid)) === 0);

// ===========================================================================
section('Somebody else\'s project');
list($code, $body) = web("/field_project?id=$pid", $sidX);
check('another account: the page is "Not found."', $code === 404 && trim($body) === 'Not found.');
list($code, $body) = web("/field_camp_package?id=$pid", $sidX);
check('so is the package', $code === 404);
list($code, $body) = post($sidX, array('action' => 'basics', 'id' => $pid, 'project_name' => 'Taken'));
check('and a post changes nothing', $code === 404 && FieldCamp::getCamp($db, $pid)->project_name === 'Baraboo Mapping 2027');
list($code, $body) = web("/field_project?id=$pid", $sidC);
check('a camp account cannot open it', $code === 404);
list($code, $body) = web("/field_project?id=$pid", $sidI);
check('an instructor who does not own it cannot open it', $code === 404);
list($code, $body) = web("/field_project?id=$pid", $sidA);
check('the admin can (support)', $code === 200 && !noisy($body) && strpos($body, 'Baraboo Mapping 2027') !== false);
list($code, $body) = web('/field_project_wizard', $sidX);
check('another account\'s list does not show it', $code === 200 && strpos($body, 'Baraboo Mapping') === false);
list($code, $body) = web('/field_project_wizard', $sidA);
check('the admin\'s own list does not show it either', $code === 200 && strpos($body, 'Baraboo Mapping') === false);

// ===========================================================================
section('The two wizards stay apart');
list($code, $body) = web('/field_camp_wizard', $sidA);
check('the admin\'s camp list shows the camp and not the project', $code === 200 && strpos($body, 'FP Camp') !== false && strpos($body, 'Baraboo Mapping') === false);
$names = array_map(function ($c) { return $c->camp_name; }, FieldCamp::listCamps($db, 3));
check('listCamps has no project in it', in_array('FP Camp', $names, true) && !in_array('Baraboo Mapping 2027', $names, true));
$mine = array_map(function ($c) { return (int)$c->pkey; }, FieldCamp::listProjects($db, $OWNER));
check('listProjects has the project and no camp', $mine === array($pid) && FieldCamp::listProjects($db, $INSTR) === array());
list($code, $body) = web('/field_project_wizard', $sidI);
check('an instructor has the project wizard too, empty', $code === 200 && strpos($body, 'No prepared projects yet') !== false && strpos($body, 'href="/field_camp_wizard"') !== false);

// ===========================================================================
section('The list, with a project');
$draftid = new_project($OWNER, 'Draft Without Area', false);
list($code, $body) = web('/field_project_wizard', $sidO);
check('both projects are listed', $code === 200 && !noisy($body) && strpos($body, 'Baraboo Mapping 2027') !== false && strpos($body, 'Draft Without Area') !== false);
check('the finished one reads Ready, the other Setting up', preg_match('~Baraboo Mapping 2027\s*<span class="fc-pill fc-pill-ready">Ready~', $body) === 1
	&& preg_match('~Draft Without Area\s*<span class="fc-pill fc-pill-off">Setting up~', $body) === 1);
check('nothing about camp accounts on the list', preg_match('~\d+ accounts?<~', $body) === 0);
check('each has Open and Delete...', strpos($body, "href=\"/field_project?id=$pid\"") !== false && strpos($body, "/field_project?id=$pid&amp;step=basics&amp;delete=1&amp;from=list#fcDelete") !== false);

// ===========================================================================
section('The package from the website');
list($code, $raw) = (function () use ($BASE, $pid, $sidO) {
	$ch = curl_init("$BASE/field_camp_package?id=$pid");
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => array('Cookie: PHPSESSID=' . $sidO)));
	$b = curl_exec($ch); return array(curl_getinfo($ch, CURLINFO_HTTP_CODE), (string)$b);
})();
$tmp = tempnam(sys_get_temp_dir(), 'fptest'); file_put_contents($tmp, $raw);
$zip = new ZipArchive(); $ok = $zip->open($tmp) === true;
$data = $ok ? json_decode((string)$zip->getFromName('data.json'), true) : null;
if ($ok) $zip->close();
unlink($tmp);
$proj = $data['projectDb']['project'] ?? array();
check('the owner downloads a zip with data.json', $code === 200 && $ok && is_array($data), $code);
check('the project in it has the name and an id', ($proj['description']['project_name'] ?? '') === 'Baraboo Mapping 2027' && (int)($proj['id'] ?? 0) > 0, $proj['description'] ?? null);
check('its notes name the Field Project Wizard, not the camp wizard', ($proj['description']['notes'] ?? '') === 'Project made with the StraboSpot Field Project Wizard.', $proj['description']['notes'] ?? null);
check('its dates are the ones entered', substr((string)($proj['description']['start_date'] ?? ''), 0, 10) === '2027-06-01' && substr((string)($proj['description']['end_date'] ?? ''), 0, 10) === '2027-06-20');
check('one empty Default dataset', count($data['projectDb']['datasets'] ?? array()) === 1);

// ===========================================================================
section('What the app is offered');
list($code, $list, $p) = prepared($credO);
$e = is_array($list) ? ($list[0] ?? null) : null;
check('the owner\'s profile lists one prepared project (the draft without an area is left out)', $code === 200 && is_array($list) && count($list) === 1 && (int)$p['straboUserId'] === $OWNER, $list);
$row = FieldCamp::getCamp($db, $pid);
check('id "p<key>", kind field_project, title and names', $e && $e['id'] === "p$pid" && $e['kind'] === 'field_project' && $e['title'] === 'Baraboo Mapping 2027'
	&& $e['project_name'] === 'Baraboo Mapping 2027' && $e['project_id'] === (string)$row->project_id, $e);
$pk = $e['package'] ?? array();
check('the package is ready, with its address, version and size, nothing loaded yet', ($pk['status'] ?? '') === 'ready' && ($pk['url'] ?? '') === "$BASE/db/projectPackage/p$pid"
	&& preg_match('/^[a-f0-9]{12}$/', (string)($pk['version'] ?? '')) === 1 && (int)($pk['size'] ?? 0) > 0 && array_key_exists('installed_version', $pk) && $pk['installed_version'] === null, $pk);
$version = (string)($pk['version'] ?? '');
list($code, $list) = prepared($credX);
check('another account is offered nothing', $code === 200 && $list === null, $list);
list($code, $list) = prepared('fptest99_c1:camp-pass-99');
check('a camp account is still offered its camp, and only that', $code === 200 && is_array($list) && count($list) === 1 && $list[0]['id'] === "c$campid" && $list[0]['kind'] === 'field_camp', $list);
list($code, $body) = call('GET', 'projectPackage', $credO);
$l = json_decode($body, true);
check('GET /db/projectPackage lists the same', $code === 200 && ($l['prepared_projects'][0]['id'] ?? '') === "p$pid", $body);

list($code, $bytes, $hd) = call('GET', "projectPackage/p$pid", $credO);
$tmp = tempnam(sys_get_temp_dir(), 'fptest'); file_put_contents($tmp, $bytes);
$zip = new ZipArchive(); $ok = $zip->open($tmp) === true;
$d2 = $ok ? json_decode((string)$zip->getFromName('data.json'), true) : null;
if ($ok) $zip->close();
unlink($tmp);
check('GET /db/projectPackage/p<key> sends the package', $code === 200 && $ok && ($d2['projectDb']['project']['description']['project_name'] ?? '') === 'Baraboo Mapping 2027'
	&& (string)($d2['projectDb']['project']['id'] ?? '') === (string)$row->project_id, $code);
check('with the version as ETag and the exact length', hdr($hd, 'ETag') === "\"$version\"" && (int)hdr($hd, 'Content-Length') === strlen($bytes) && hdr($hd, 'Accept-Ranges') === 'bytes', $hd);
list($code, $part, $hd) = call('GET', "projectPackage/p$pid", $credO, null, array('Range: bytes=10-29', "If-Range: \"$version\""));
check('a byte range is honoured (a broken download can go on)', $code === 206 && $part === substr($bytes, 10, 20), $code);
list($code, $b, $hd) = call('HEAD', "projectPackage/p$pid", $credO);
check('HEAD answers with the headers only', $code === 200 && $b === '' && (int)hdr($hd, 'Content-Length') === strlen($bytes), $code);
list($code) = call('GET', "projectPackage/p$pid", $credX);
check('another account: 404', $code === 404, $code);
list($code) = call('GET', "projectPackage/p$pid", 'fptest99_c1:camp-pass-99');
check('a camp account: 404', $code === 404, $code);
list($code) = call('GET', "projectPackage/c$pid", $credO);
check('the project asked for as a camp ("c<key>"): 404', $code === 404, $code);
list($code) = call('GET', "projectPackage/p$draftid", $credO);
check('the draft without an area: 404 (not ready)', $code === 404, $code);
list($code) = call('GET', "projectPackage/p$campid", 'fptest99_c1:camp-pass-99');
check('a camp asked for as a project: 404', $code === 404, $code);

$modBefore = (string)FieldCamp::getCamp($db, $pid)->modified_date;
list($code, $body) = call('POST', "projectPackage/p$pid/installed", $credX, array('version' => $version));
check('another account cannot report it loaded', $code === 404 && (string)FieldCamp::getCamp($db, $pid)->package_version === '', $code);
list($code, $body) = call('POST', "projectPackage/p$pid/installed", $credO, array('version' => 'not a version'));
check('a bad version is refused', $code === 400, $code);
list($code, $body) = call('POST', "projectPackage/p$pid/installed", $credO, array('version' => $version));
$row = FieldCamp::getCamp($db, $pid);
check('the owner\'s app reports the version it loaded', $code === 200 && (json_decode($body, true)['installed_version'] ?? '') === $version && (string)$row->package_version === $version && (string)$row->package_installed_date !== '', $body);
check('that does not count as a change of the project', (string)$row->modified_date === $modBefore);
list($code, $list) = prepared($credO);
check('the profile now says so, with the same version on offer', ($list[0]['package']['installed_version'] ?? null) === $version && ($list[0]['package']['version'] ?? '') === $version, $list);
check('the camp account\'s record is untouched', (string)$db->get_var_prepared("select coalesce(package_version, '') from fieldcamp_account where user_pkey = $1", array($CAMPUSER)) === '');
list($code, $body) = web('/field_project_wizard', $sidO);
check('the list says it was loaded in StraboField', strpos($body, 'Loaded in StraboField') !== false && !noisy($body));
post($sidO, array('action' => 'basics', 'id' => $pid, 'project_name' => 'Baraboo Mapping 2028'));
list($code, $list) = prepared($credO);
$v2 = (string)($list[0]['package']['version'] ?? '');
check('a change gives a new version; the loaded one stays on record', $v2 !== '' && $v2 !== $version && ($list[0]['package']['installed_version'] ?? null) === $version && $list[0]['project_name'] === 'Baraboo Mapping 2028', $list);
list($code, $body) = web('/field_project_wizard', $sidO);
check('and the list says an older version is loaded', strpos($body, 'An older version was loaded in StraboField') !== false);
list($code, $body, $hd) = call('GET', 'profile', $credO);
$up = json_decode($body, true);
list($code) = call('POST', 'profile', $credO, $up);
list($c2, $body) = call('GET', 'profile', $credO);
check('uploading the profile back does not store the key twice or break it', $c2 === 200 && count(json_decode($body, true)['prepared_projects'] ?? array()) === 1, $body);

// ===========================================================================
section('The limit per account');
$made = array();
for ($i = FieldCamp::countProjects($db, $OWNER); $i < FieldCamp::MAX_PROJECTS; $i++) $made[] = new_project($OWNER, "Filler $i", false);
check('the account now holds the most it can', FieldCamp::countProjects($db, $OWNER) === FieldCamp::MAX_PROJECTS);
list($code, $body) = web('/field_project_wizard', $sidO);
check('the list says so and offers no "New project"', strpos($body, 'the most an account can hold') !== false && strpos($body, 'href="/field_project?new=1"') === false);
list($code, $body, $loc) = web('/field_project?new=1', $sidO);
check('a new project leads back to the list', $code === 302 && strpos($loc, '/field_project_wizard') !== false, "$code $loc");
list($code, $body, $loc) = post($sidO, array('action' => 'create', 'kind' => 'project', 'project_name' => 'One Too Many'));
check('and a posted one is refused', FieldCamp::countProjects($db, $OWNER) === FieldCamp::MAX_PROJECTS && strpos($body, 'the most an account can hold') !== false, $loc);
check('another account is not held back by it', FieldCamp::countProjects($db, $OTHER) === 0);

// ===========================================================================
section('Delete and restore');
list($code, $body) = web("/field_project?id=$pid&step=basics&delete=1&from=list", $sidO);
check('the confirmation says what goes and what stays', $code === 200 && !noisy($body) && strpos($body, 'StraboField no longer offers it at sign-in') !== false
	&& strpos($body, 'your project on My Field Data is not touched') !== false && strpos($body, 'closed for good') === false && strpos($body, 'student work') === false, $code);
list($code, $body, $loc) = post($sidO, array('action' => 'camp_delete', 'id' => $pid, 'confirm' => 'wrong name', 'from' => 'list'));
check('a wrong name deletes nothing', FieldCamp::getCamp($db, $pid) !== null && strpos($body, 'does not match this project') !== false, $loc);
list($code, $body, $loc) = post($sidO, array('action' => 'camp_delete', 'id' => $pid, 'confirm' => 'Baraboo Mapping 2028', 'from' => 'list'));
check('the right name deletes it and the list says so', strpos($loc, '/field_project_wizard') !== false && FieldCamp::getCamp($db, $pid) === null
	&& strpos($body, 'The prepared project &quot;Baraboo Mapping 2028&quot; was deleted.') !== false && !noisy($body), $loc);
check('the row is kept on the server', FieldCamp::getCamp($db, $pid, true) !== null);
check('deleting made room for a new one', FieldCamp::countProjects($db, $OWNER) === FieldCamp::MAX_PROJECTS - 1 && strpos($body, 'href="/field_project?new=1"') !== false);
list($code, $list) = prepared($credO);
check('the app is no longer offered it', $list === null, $list);
list($code) = call('GET', "projectPackage/p$pid", $credO);
check('and its package is 404', $code === 404, $code);
list($code, $body) = web("/field_project?id=$pid", $sidO);
check('its page is "Not found."', $code === 404);
list($code, $body) = web('/field_project_wizard?deleted=1', $sidO);
check('the owner sees no deleted list', strpos($body, 'Deleted projects') === false);
list($code, $body) = web('/field_project_wizard', $sidA);
check('the admin has a "Deleted projects (N)" button, not the list', strpos($body, 'href="/field_project_wizard?deleted=1#fcDeleted"') !== false && strpos($body, 'Baraboo Mapping 2028') === false);
list($code, $body) = web('/field_project_wizard?deleted=1', $sidA);
check('asked for, the list names the project and its owner', strpos($body, 'Baraboo Mapping 2028') !== false && strpos($body, $FIX[$OWNER]) !== false && !noisy($body));
list($code, $body) = web('/field_camp_wizard?deleted=1', $sidA);
check('the camp wizard\'s deleted list does not hold it', strpos($body, 'Baraboo Mapping 2028') === false);
list($code, $body, $loc) = post($sidO, array('action' => 'camp_restore', 'id' => $pid));
check('the owner cannot restore', $code === 404 && FieldCamp::getCamp($db, $pid) === null);
list($code, $body, $loc) = post($sidA, array('action' => 'camp_restore', 'id' => $pid));
check('the admin restores it for its owner', FieldCamp::getCamp($db, $pid) !== null && strpos($loc, '/field_project_wizard') !== false && strpos($body, 'was restored for its owner') !== false, $loc);
list($code, $list) = prepared($credO);
check('and the app is offered it again', is_array($list) && count($list) === 1 && $list[0]['id'] === "p$pid", $list);

// ===========================================================================
cleanup();
foreach ($sids as $sid) @unlink("$SESS/sess_$sid");
check('fixtures removed', (int)$db->get_var_prepared("select count(*) from users where email like 'fptest99%'", array()) === 0
	&& (int)$db->get_var_prepared("select count(*) from fieldcamp where owner_user_pkey in (94821, 94822, 94823)", array()) === 0);

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
