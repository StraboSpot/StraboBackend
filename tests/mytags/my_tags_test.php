<?php
/**
 * File: tests/mytags/my_tags_test.php
 * Description: Suite for GET /db/myTags (2026-12-17): the units and tags of
 *              all the account's projects, for copying into another project.
 *              Who sees which project, what is left out of a tag, the
 *              "unchanged" answer, odd stored values, read only.
 *
 *              Fixture users 94861 to 94864 (emails mytags99-...), projects
 *              99999910xx; everything is removed again.
 *
 *              docker exec strabo-php php /srv/app/www/tests/mytags/my_tags_test.php
 *
 * @package    StraboSpot Tests
 */

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';

$OWN = 94861; $MATE = 94862; $STRANGER = 94863; $EMPTY = 94864;
$IDS = array($OWN, $MATE, $STRANGER, $EMPTY);
$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name  [" . substr(json_encode($detail), 0, 700) . "]\n"; }
}
function cleanup() {
	global $db, $neodb, $IDS;
	$in = implode(',', $IDS);
	$db->query("delete from collaborators where project_owner_user_pkey in ($in)");
	$db->query("delete from rawcache where username like 'mytags99-%'");
	$db->query("delete from users where pkey in ($in)");
	$neodb->query("MATCH (p:Project) WHERE p.userpkey IN [$in] DETACH DELETE p");
}
function project($id, $user, $name, $mod, $tags) {
	global $neodb;
	$props = array("id:$id", "userpkey:$user", "modified_timestamp:$mod", 'desc_project_name:' . json_encode($name));
	if ($tags !== null) $props[] = "json_tags:'" . str_replace(array('\\', "'"), array('\\\\', "\\'"), is_string($tags) ? $tags : json_encode($tags)) . "'";
	$neodb->query('CREATE (p:Project {' . implode(',', $props) . '})');
}
function get($user, $q = '', $method = 'GET', $cred = null) {
	$ch = curl_init("http://localhost/db/myTags$q");
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 60, CURLOPT_USERPWD => $cred ?? "mytags99-$user@example.org:fixture-pw"));
	$body = curl_exec($ch);
	return array(curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($body, true), $body);
}
function names($a) { return array_map(function ($p) { return $p['name']; }, $a[1]['projects'] ?? array()); }
function stored($user) {
	global $neodb; $o = array();
	foreach ($neodb->get_results("MATCH (p:Project) WHERE p.userpkey = $user RETURN p ORDER BY p.id") as $r) $o[] = $r->get('p')->values();
	return json_encode($o);
}

cleanup();
try {
	foreach ($IDS as $u) $db->prepare_query("insert into users (pkey, firstname, lastname, email, password, active, deleted, hash) values ($1,$2,'Tagger',$3,$4,true,false,$5)",
		array($u, "User$u", "mytags99-$u@example.org", crypt('fixture-pw', '$1$mytags99'), "mytags99$u"));

	$unit = array('id' => 17000000000001, 'type' => 'geologic_unit', 'name' => "Dakota's \"Fm\"", 'unit_label_abbreviation' => 'Kd', 'color' => '#3c7a1e', 'rock_type' => 'sedimentary',
		'period_mesozoic' => array('cretaceous'), 'absolute_age_of_geologic_unit' => 100.5, 'macrostrat_legend_id' => 42, 'notes' => "two\nlines, ünï",
		'spots' => array(1, 2), 'features' => array('1' => array(9)), 'tags' => array(5), 'continuousTagging' => true);
	project(9999991001, $OWN, 'Older', 1000, array($unit, array('id' => 'a-b', 'type' => 'concept', 'name' => 'Fold hinge', 'spots' => array(3))));
	project(9999991002, $OWN, 'Newer', 2000, array(array('id' => 7, 'type' => 'other', 'name' => 12)));
	project(9999991003, $OWN, 'No tags at all', 3000, null);
	project(9999991004, $OWN, 'Empty list', 3000, array());
	project(9999991005, $OWN, 'Broken', 3000, 'not json');
	project(9999991006, $OWN, 'Odd', 500, '[null, 5, {"name":"no id"}, {"id":8,"type":"other","name":"kept"}]');
	project(9999991007, $OWN, 'Paused', 100, array(array('id' => 9, 'type' => 'other', 'name' => 'paused')));
	project(9999991001, $STRANGER, 'Same id, another account', 9000, array(array('id' => 10, 'type' => 'other', 'name' => 'secret')));
	$share = function ($p, $acc, $dis) use ($db, $OWN, $MATE) {
		$db->prepare_query("insert into collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, disabled) values ($1,$2,$3,'readonly',$4,$5)", array($p, $OWN, $MATE, $acc, $dis));
	};
	$share('9999991001', 't', 'f'); $share('9999991002', 'f', 'f'); $share('9999991007', 't', 't');
	// Templates as the app keeps them: the definitions, the switched-on copies, the switches.
	$plane = array('id' => 'tp-1', 'name' => 'S0 "bedding"', 'values' => array('type' => 'planar_orientation', 'feature_type' => 'bedding', 'quality' => '4'));
	$line = array('id' => 'tl-1', 'name' => 'Hinge', 'values' => array('type' => 'linear_orientation', 'feature_type' => 'fold_hinge'));
	$note = array('id' => 'tn-1', 'name' => 'Outcrop', 'values' => array('note' => "Lithology:\nStructures: ünï"));
	$rock = array('id' => 'tr-1', 'name' => 'Granite', 'values' => array('plutonic_rock_type' => 'granite'));
	$box = array('useMeasurementTemplates' => true, 'measurementTemplates' => array($plane, $line), 'activeMeasurementTemplates' => array($plane),
		'notes' => array('isInUse' => true, 'templates' => array($note), 'active' => array($note)),
		'plutonic' => array('isInUse' => false, 'templates' => array($rock, null, 5, array('name' => 'no id')), 'active' => array()),
		'minerals' => array('isInUse' => false, 'templates' => array(), 'active' => array()));
	$templates = function ($id, $user, $json) use ($neodb) {
		$neodb->query("MATCH (p:Project) WHERE p.id = $id AND p.userpkey = $user SET p.json_templates = '" . str_replace(array('\\', "'"), array('\\\\', "\\'"), $json) . "'");
	};
	project(9999991008, $OWN, 'Templates only', 50, null);
	project(9999991009, $OWN, 'Templates all empty', 40, null);
	project(9999991010, $OWN, 'Templates broken', 30, null);
	$templates(9999991002, $OWN, json_encode($box));
	$templates(9999991008, $OWN, json_encode(array('measurementTemplates' => array($line))));
	$templates(9999991009, $OWN, json_encode(array('useMeasurementTemplates' => false, 'measurementTemplates' => array(), 'notes' => array('templates' => array(), 'active' => array()))));
	$templates(9999991010, $OWN, '[1, 2');
	$templates(9999991001, $STRANGER, json_encode(array('measurementTemplates' => array(array('id' => 'x', 'name' => 'secret template', 'values' => array('type' => 'planar_orientation'))))));
	$share('9999991008', 't', 'f');
	$before = stored($OWN);

	echo "\n== The account's own projects\n";
	$a = get($OWN); $ps = $a[1]['projects'] ?? array();
	check('200', $a[0] === 200, $a[2]);
	check('newest first; without units and tags left out', names($a) === array('Newer', 'Older', 'Odd', 'Paused'), names($a));
	$want = $unit; foreach (array('spots', 'features', 'tags', 'continuousTagging') as $k) unset($want[$k]);
	check('a unit as it is stored, without what ties it to its project', ($ps[1]['tags'][0] ?? null) == $want, $ps[1]['tags'][0] ?? null);
	check('no spots anywhere in the answer', strpos($a[2], '"spots"') === false && strpos($a[2], 'continuousTagging') === false);
	check('id stays a number, uuid a string, a number as name is kept', $ps[1]['tags'][0]['id'] === 17000000000001 && $ps[1]['tags'][1]['id'] === 'a-b' && $ps[0]['tags'][0]['name'] === 12);
	check('entries that are no tags are left out', count($ps[2]['tags']) === 1 && $ps[2]['tags'][0]['name'] === 'kept', $ps[2] ?? null);
	check('marked as own, no owner name', $ps[0]['isOwner'] === true && !isset($ps[0]['owner_name']));
	check('the project id and time', $ps[1]['id'] === 9999991001 && $ps[1]['modified_timestamp'] === 1000);

	echo "\n== Shared with the account\n";
	$m = get($MATE); $mp = $m[1]['projects'] ?? array();
	check('only the accepted one that is not paused', names($m) === array('Older'), names($m));
	check('marked, with the owner by name and no email', $mp[0]['isOwner'] === false && $mp[0]['owner_name'] === "User$OWN Tagger" && strpos($m[2], '@') === false, $m[2]);
	check('the same project id of another account never shows', strpos($m[2] . $a[2], 'secret') === false);
	check('another account sees only its own', names(get($STRANGER)) === array('Same id, another account'));
	$e = get($EMPTY);
	check('no projects: an empty list', $e[0] === 200 && $e[1]['projects'] === array(), $e[2]);

	echo "\n== Unchanged\n";
	$v = $a[1]['version'];
	$u = get($OWN, "?version=$v");
	check('the version held: no list', $u[0] === 200 && $u[1] === array('version' => $v, 'unchanged' => true), $u[2]);
	check('an old version: the list', isset(get($OWN, '?version=abc')[1]['projects']));
	check('version as a list of values does no harm', isset(get($OWN, '?version[]=x')[1]['projects']));
	$neodb->query("MATCH (p:Project) WHERE p.id = 9999991002 AND p.userpkey = $OWN SET p.desc_project_name = 'Renamed'");
	check('after a change: the list, with a new version', (get($OWN, "?version=$v")[1]['version'] ?? $v) !== $v);
	$neodb->query("MATCH (p:Project) WHERE p.id = 9999991002 AND p.userpkey = $OWN SET p.desc_project_name = 'Newer'");

	echo "\n== Templates, when asked for\n";
	check('not asked: no templates, and a project with templates alone is not listed', strpos($a[2], 'emplates') === false && !in_array('Templates only', names($a)), names($a));
	$t = get($OWN, '?templates=1'); $tp = $t[1]['projects'] ?? array();
	check('asked: the projects with templates alone too, none for empty or broken ones', names($t) === array('Newer', 'Older', 'Odd', 'Paused', 'Templates only'), names($t));
	check('the definitions as stored: planes and lines, notes, other kinds', ($tp[0]['templates'] ?? null) == array('measurementTemplates' => array($plane, $line), 'notes' => array('templates' => array($note)), 'plutonic' => array('templates' => array($rock))), $tp[0]['templates'] ?? null);
	check('which are switched on stays out', strpos($t[2], 'active') === false && strpos($t[2], 'isInUse') === false && strpos($t[2], 'useMeasurementTemplates') === false);
	check('a project without templates has no such key; its tags are as before', !array_key_exists('templates', $tp[1]) && $tp[1]['tags'] == $ps[1]['tags']);
	check('templates alone: an empty list of tags', $tp[4]['tags'] === array() && $tp[4]['templates'] == array('measurementTemplates' => array($line)), $tp[4]);
	check('the version is of what was asked for', $t[1]['version'] !== $a[1]['version']);
	$tu = get($OWN, '?templates=1&version=' . $t[1]['version']);
	check('unchanged with templates', $tu[1] === array('version' => $t[1]['version'], 'unchanged' => true), $tu[2]);
	check('the version held without templates: the list with them', isset(get($OWN, '?templates=1&version=' . $a[1]['version'])[1]['projects']));
	$tm = get($MATE, '?templates=1');
	check("a shared project's templates, by its owner's name", names($tm) === array('Older', 'Templates only') && ($tm[1]['projects'][1]['templates'] ?? null) == array('measurementTemplates' => array($line)) && $tm[1]['projects'][1]['owner_name'] === "User$OWN Tagger", $tm[2]);
	check("another account's templates never show", strpos($t[2] . $tm[2], 'secret') === false);
	check('templates=0 or a list: as not asked', strpos(get($OWN, '?templates=0')[2], 'emplates') === false && strpos(get($OWN, '?templates[]=1')[2], 'emplates') === false);

	echo "\n== Refusals, read only\n";
	check('wrong password: 401', get($OWN, '', 'GET', "mytags99-$OWN@example.org:nope")[0] === 401);
	check('POST and DELETE: 400', get($OWN, '', 'POST')[0] === 400 && get($OWN, '', 'DELETE')[0] === 400);
	check('something after the address: 400', get($OWN, '/123')[0] === 400);
	check('nothing stored was changed', stored($OWN) === $before);
} finally {
	cleanup();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
