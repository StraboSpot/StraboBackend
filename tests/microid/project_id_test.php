<?php
/**
 * File: project_id_test.php
 * Description: A StraboMicro project id that is not an id is refused before any query, file or shell
 *              command. The class runs with a database that fails the test when it is asked anything.
 *              php tests/microid/project_id_test.php jwtmicrodb|microdb   (inside strabo-php)
 */
$which = ($argv[1] ?? '') === 'microdb' ? 'microdb' : 'jwtmicrodb';
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
chdir("/srv/app/www/$which");
require_once 'strabomicroclass.php';

class AskedDb { public $n = 0; function __call($name, $args) { $this->n++; throw new RuntimeException("database asked: $name"); } }
$fail = 0; $pass = 0;
function ok($what, $is) { global $fail, $pass; if ($is) $pass++; else $fail++; echo ($is ? 'ok    ' : 'FAIL  '), $what, "\n"; }

$ref = new ReflectionClass('StraboMicro');
$sm = $ref->newInstanceWithoutConstructor();
$db = new AskedDb();
foreach (array('db' => $db, 'userpkey' => 990001) as $k => $v) {
	if ($ref->hasProperty($k)) { $p = $ref->getProperty($k); $p->setAccessible(true); $p->setValue($sm, $v); } else $sm->$k = $v;
}
/** What came back, or 'asked' when the call got as far as the database. */
function run($f) { try { return $f(); } catch (RuntimeException $e) { return 'asked'; } }

foreach (array('16976512345678', '97795000000787', '0f8fad5b-d9cb-469f-a165-70867728950e') as $id) {
	ok("a real id goes on: $id", run(function () use ($sm, $id) { return $sm->insertProjectWithoutFile(array('project_id' => $id, 'overwrite' => 'yes')); }) === 'asked');
}
foreach (array("1' or '1'='1", '1;id', '$(id)', '`id`', '../x', '1/2', '-rf', "1\n", '1 2', array('1')) as $id) {
	$shown = json_encode($id);
	$r = run(function () use ($sm, $id) { return $sm->insertProject(array('project_id' => $id, 'overwrite' => 'yes'), array('tmp_name' => '/nonexistent')); });
	ok("upload refused: $shown", is_object($r) && $r->Error != '');
	$r = run(function () use ($sm, $id) { return $sm->insertProjectWithoutFile(array('project_id' => $id, 'overwrite' => 'yes')); });
	ok("upload without file refused: $shown", is_object($r) && $r->Error != '');
	if ($which === 'jwtmicrodb') {
		$r = run(function () use ($sm, $id) { return $sm->getProjectInfo($id); });
		ok("info not found: $shown", is_object($r) && $r->count === 0);
		foreach (array('getWebProject', 'getProjectPDF') as $m) {
			$r = run(function () use ($sm, $id, $m) { return $sm->$m($id); });
			ok("$m not found: $shown", is_object($r) && $r->Error != '');
		}
	}
}
$r = run(function () use ($sm) { return $sm->insertProject(array(), array()); });
ok('no id at all does not run on as one', $r === 'asked' || (is_object($r) && $r->Error != ''));
echo "\n$which: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
