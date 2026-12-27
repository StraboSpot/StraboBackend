<?php
/**
 * File: smoke_test_project_page.php
 * Description: StraboField project page (/fpl/<project id>): who may open it,
 *              whose copy it shows, and what it lists. Makes its own fixture
 *              (accounts 994581, 994582, 994583) and removes it.
 *
 *                docker exec strabo-php php /srv/app/www/tests/fielddatasetdetail/smoke_test_project_page.php
 *
 * @package    StraboSpot Web Site
 */

chdir('/srv/app/www');
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'StraboFieldProjectDetail/lib/FieldProject.php';

const OWNER = 994581, COPIER = 994582, FRIEND = 994583;
const PUB = '99458100000001', PRIV = '99458100000002';
$failures = 0;
function check($label, $cond, $detail = '') {
	global $failures;
	echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($detail !== '' ? "  -- $detail" : '') . PHP_EOL;
	if (!$cond) $failures++;
}
function clean() {
	global $db, $neodb;
	foreach (array(OWNER, COPIER, FRIEND) as $u) {
		$neodb->query("MATCH (n:Spot {userpkey: $u}) DETACH DELETE n");
		$neodb->query("MATCH (n:Dataset {userpkey: $u}) DETACH DELETE n");
		$neodb->query("MATCH (n:Project {userpkey: $u}) DETACH DELETE n");
		$db->prepare_query("DELETE FROM collaborators WHERE project_owner_user_pkey = $1", array($u));
		$db->prepare_query("DELETE FROM landing_pages WHERE datasetid LIKE $1", array('%:%:' . $u));
		$db->prepare_query("DELETE FROM landing_pages WHERE datasetid IN ($1, $2)", array(PUB . '2', PRIV . '2'));
		$db->prepare_query("DELETE FROM project WHERE user_pkey = $1", array($u));
		$db->prepare_query("DELETE FROM users WHERE pkey = $1", array($u));
	}
}
$sessions = array();
function session($pkey) {
	global $sessions;
	$sid = 'ppage' . $pkey . bin2hex(random_bytes(6));
	$path = (session_save_path() ?: '/tmp') . '/sess_' . $sid;
	file_put_contents($path, 'loggedin|s:3:"yes";userpkey|i:' . $pkey . ';LAST_ACTIVITY|i:' . time() . ';');
	chmod($path, 0600);
	chown($path, 'www-data');
	$sessions[] = $path;
	return $sid;
}
function page($path, $sid = null) {
	$ctx = stream_context_create(array('http' => array('ignore_errors' => true, 'header' => $sid ? "Cookie: PHPSESSID=$sid" : '')));
	return (string)file_get_contents('http://localhost' . $path, false, $ctx);
}
function config($html) {
	return preg_match('/DATASET_DETAIL_CONFIG = (\{.*\});/', $html, $m) ? json_decode($m[1]) : null;
}
function hidden($html) { return strpos($html, 'Project Not Found') !== false && config($html) === null; }

register_shutdown_function(function () { global $sessions; clean(); foreach ($sessions as $s) @unlink($s); });
clean();

foreach (array(OWNER, COPIER, FRIEND) as $u) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Pat', 'Page', $2, 'x', 'x', TRUE, FALSE)", array($u, "ppage$u@example.com"));
}
// The public project, a private copy of it under another account, and a private project.
foreach (array(array(PUB, OWNER, 'TRUE', 'true'), array(PUB, COPIER, 'FALSE', 'false'), array(PRIV, OWNER, 'FALSE', 'false')) as $p) {
	list($pid, $u, $pg, $neo) = $p;
	$db->prepare_query("INSERT INTO project (strabo_project_id, user_pkey, ispublic, project_name) VALUES ($1, $2, $pg, 'ppage')", array($pid, $u));
	$neodb->query("CREATE (p:Project {id: $pid, userpkey: $u, public: $neo, desc_project_name: 'ppage </script><b>$u</b>'})");
	$did = (int)$pid * 10;
	foreach (array('Area 10', 'Area 2', '') as $i => $name) {
		$id = $did + $i;
		$neodb->query("MATCH (p:Project {id: $pid, userpkey: $u}) CREATE (p)-[:HAS_DATASET]->(d:Dataset {id: $id, userpkey: $u, name: '$name'})");
		for ($s = 0; $s < $i; $s++) {
			$sid = $id * 10 + $s;
			$neodb->query("MATCH (d:Dataset {id: $id, userpkey: $u}) CREATE (d)-[:HAS_SPOT]->(:Spot {id: $sid, userpkey: $u})");
		}
	}
}
$db->prepare_query("INSERT INTO collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, accepted, disabled) VALUES ($1, $2, $3, TRUE, FALSE)", array(PRIV, OWNER, FRIEND));

$asOwner = session(OWNER); $asCopier = session(COPIER); $asFriend = session(FRIEND);

echo "Who may open it\n";
$html = page('/fpl/' . PUB);
$c = config($html);
check('a public project opens signed out', $c && $c->owner_pkey === OWNER);
check('a private project does not', hidden(page('/fpl/' . PRIV)));
check('  nor with its owner named', hidden(page('/fpl/' . PRIV . '?owner=' . OWNER)));
check('  nor for another account', hidden(page('/fpl/' . PRIV, $asCopier)));
$c2 = config(page('/fpl/' . PRIV, $asOwner));
check('its owner may', $c2 && $c2->owner_pkey === OWNER && $c2->is_public === false);
$c2 = config(page('/fpl/' . PRIV . '?owner=' . OWNER, $asFriend));
check('a collaborator may', $c2 && $c2->owner_pkey === OWNER);
$db->prepare_query("UPDATE collaborators SET disabled = TRUE WHERE project_owner_user_pkey = $1", array(OWNER));
check('a removed collaborator may not', hidden(page('/fpl/' . PRIV . '?owner=' . OWNER, $asFriend)));

echo "Whose copy\n";
check('a private copy named signed out stays hidden', hidden(page('/fpl/' . PUB . '?owner=' . COPIER)));
$c2 = config(page('/fpl/' . PUB, $asCopier));
check('the copier gets their own copy', $c2 && $c2->owner_pkey === COPIER);
$c2 = config(page('/fpl/' . PUB . '?owner=' . OWNER, $asCopier));
check('  unless the link names the other', $c2 && $c2->owner_pkey === OWNER);

echo "What it lists\n";
$names = array_map(function ($d) { return $d->name . ':' . $d->spots; }, $c->datasets);
check('every dataset once, in natural order, with its own spots', $names === array('Area 2:1', 'Area 10:0', 'Untitled dataset:2'), implode(', ', $names));
check('ids are texts', is_string($c->datasets[0]->id));
check('a project name cannot break out of the page', strpos($html, '</script><b>') === false && strpos($html, '&lt;/script&gt;&lt;b&gt;') !== false);
$c2 = config(page('/fpl/' . PUB . '?match=12,abc,34%27,56'));
check('only ids are taken from ?match=', $c2 && $c2->matched === array('12', '56'));
check('a match that is not a text is ignored', ($c2 = config(page('/fpl/' . PUB . '?match[]=12'))) && $c2->matched === array());
foreach (array('/fpl/', '/fpl/999999999999999', "/fpl/1%27%20OR%201=1", '/fpl/12345678901234567890123') as $bad) check("$bad: no project", config(page($bad)) === null);
check('no PHP warnings', !preg_match('/<b>(Warning|Notice|Fatal error|Deprecated)<\/b>/', $html));
$view = @file_get_contents('http://localhost/StraboFieldProjectDetail/view.php');
check('the view does not open by itself', strpos((string)$view, 'dataset-detail-root') === false);

echo "The landing page link\n";
$db->prepare_query("UPDATE collaborators SET disabled = FALSE WHERE project_owner_user_pkey = $1", array(OWNER));
$link = function ($sid, $pid = PRIV) { return preg_match('~strabospot\.org(/d/[a-z0-9]+)~', page("/field_project_link?p=$pid&owner=" . OWNER, $sid), $m) ? $m[1] : ''; };
$html = page('/field_project_link?p=' . PRIV . '&owner=' . OWNER, $asOwner);
$d = $link($asOwner);
check('the owner of a private project gets one, and is told it is private', $d !== '' && strpos($html, 'privatenote') !== false);
check('  the same one every time, for a collaborator too', $d === $link($asOwner) && $d === $link($asFriend));
check('nobody else gets one', $link($asCopier) === '' && $link(null) === '');
check('it opens the private project for the owner and the collaborator', config(page($d, $asOwner)) && config(page($d, $asFriend)));
$html = page($d);
check('  and not signed out, where sign-in is offered', hidden($html) && strpos($html, '/login.php?uri=') !== false);
$d = $link($asOwner, PUB);
$c2 = config(page($d));
check('a public project: opens for everyone, the right copy', $d !== '' && $c2 && $c2->owner_pkey === OWNER);
check('  without the note', strpos(page('/field_project_link?p=' . PUB . '&owner=' . OWNER, $asOwner), 'privatenote') === false);
$html = page('/my_field_data', $asOwner);
check('My Field Data offers both, for the owner', strpos($html, 'data-owner="' . OWNER . '"') !== false && strpos($html, 'value="view_page"') !== false && strpos($html, 'value="landing_link"') !== false);

echo "A dataset's landing page link\n";
$did = PUB . '2';
$html = '';
$link = function ($sid, $did, $owner) use (&$html) { $html = page("/landingpage?dsid=$did&owner=$owner", $sid); return preg_match('~strabospot\.org(/d/[a-z0-9]+)~', $html, $m) ? $m[1] : ''; };
$goes = function ($path) { $c = curl_init('http://localhost' . $path); curl_setopt_array($c, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true)); curl_exec($c); return (string)curl_getinfo($c, CURLINFO_REDIRECT_URL); };
$d = $link($asOwner, $did, OWNER);
check('a public dataset gets one, naming the owner', $d !== '' && strpos($goes($d), "dataset_id=$did&owner=" . OWNER) !== false, $goes($d));
check('  the same one every time', $d === $link($asOwner, $did, OWNER));
$db->prepare_query("INSERT INTO landing_pages (hash, datasetid) VALUES ('ppageold1', $1)", array($did));
check('a link made before keeps being the one', $link($asOwner, $did, OWNER) === '/d/ppageold1' && preg_match("/dataset_id=$did$/", $goes('/d/ppageold1')) === 1);
check('nobody else gets one', $link($asFriend, $did, OWNER) === '' && $link(null, $did, OWNER) === '');
check('a private dataset gets none, only the page and the reason', $link($asOwner, PRIV . '2', OWNER) === '' && strpos($html, 'privatenote') !== false && strpos($html, 'View Dataset Page') !== false);
check('  nor does the private copy of a public one', $link($asCopier, $did, COPIER) === '' && strpos($html, 'privatenote') !== false);
check('  a collaborator sees the same', $link($asFriend, PRIV . '2', OWNER) === '' && strpos($html, 'privatenote') !== false);
check('unknown dataset', $link($asOwner, '999999999999999', OWNER) === '' && strpos($html, 'Dataset not found') !== false);
$html = page('/my_field_data', $asOwner);
check('My Field Data names the owner on datasets too', preg_match('/id="dl-' . $did . '" data-owner="' . OWNER . '"/', $html) === 1);

echo "The dataset page's link back\n";
$did = PUB . '2';
check('a public project: signed out', strpos(page("/StraboFieldDatasetDetail/?dataset_id=$did&owner=" . OWNER), '/fpl/' . PUB . '?owner=' . OWNER) !== false);
$did = PRIV . '2';
check('a private project: no link for a stranger', strpos(page("/StraboFieldDatasetDetail/?dataset_id=$did"), 'View whole project') === false);
check('  a link for its owner', strpos(page("/StraboFieldDatasetDetail/?dataset_id=$did", $asOwner), 'View whole project') !== false);

echo $failures ? "$failures FAILURE(S)" . PHP_EOL : 'ALL CHECKS PASSED' . PHP_EOL;
exit($failures ? 1 : 0);
