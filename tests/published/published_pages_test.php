<?php
/**
 * File: published_pages_test.php
 * Description: The pages a DOI points to open for a reader without an account, and their
 *              file addresses cannot be bent to reach files that are not published.
 *              Makes its own dois rows and folders and removes exactly those again.
 *              Run: docker exec -w /srv/app/www strabo-php php tests/published/published_pages_test.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = dirname(__DIR__, 2); chdir($root); $_SERVER['DOCUMENT_ROOT'] = $root;
require 'includes/config.inc.php'; require 'db.php'; require 'tests/lib/safe_rm.php';
$pass = 0; $fail = 0;
function check($what, $ok, $more = '') { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok ? '' : '  ' . substr(preg_replace('/\s+/', ' ', $more), 0, 260)) . PHP_EOL; }
function ask($path) {
	$ch = curl_init('http://localhost' . $path);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true));
	$b = (string)curl_exec($ch); $h = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	return array(curl_getinfo($ch, CURLINFO_HTTP_CODE), substr($b, $h), substr($b, 0, $h));
}
function id() { $h = bin2hex(random_bytes(16)); return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-a' . substr($h, 17, 3) . '-' . substr($h, 20, 12); }
$ids = array('exp' => id(), 'draft' => id(), 'micro' => id(), 'microdraft' => id());
$secret = 'ziptemp/pub_' . bin2hex(random_bytes(6));
$owner = (int)$db->get_var("select min(pkey) from users where active and not coalesce(deleted, false)");
register_shutdown_function(function () use ($ids, $secret, $root, $db) {
	foreach ($ids as $u) { $db->prepare_query("delete from dois where uuid = $1", array($u)); if (is_dir("$root/doi/doiFiles/$u")) safe_rm("$root/doi/doiFiles/$u"); }
	if (is_dir("$root/$secret")) safe_rm("$root/$secret");
});
$e1 = id(); $e2 = id();
$exp = array('name' => 'Published <b>runs</b>', 'created_timestamp' => '2025-01-31 17:39:49.620579-05', 'modified_timestamp' => '2025-02-01 10:00:00-05', 'experiments' => array(
	array('sample' => array('name' => 'KH-12', 'igsn' => 'IGSN-X1'), 'experiment' => array('title' => 'Creep run', 'id' => 'r1', 'features' => array('Creep')), 'facility' => array('name' => 'Rock Lab'), 'metadata' => array('name' => 'Run one', 'uuid' => $e1)),
	array('experiment' => array('id' => '<script>x()</script>'), 'metadata' => array('name' => 'Run two', 'uuid' => $e2))));
$mic = array('id' => '1', 'name' => 'Published sections', 'datasets' => array());
foreach ($ids as $k => $u) {
	$isExp = $k === 'exp' || $k === 'draft';
	mkdir("doi/doiFiles/$u"); chmod("doi/doiFiles/$u", 0777);
	file_put_contents("doi/doiFiles/$u/project.json", json_encode($isExp ? $exp : $mic));
	$db->prepare_query("insert into dois (uuid, strabo_project_id, user_pkey, project_name, doi_type, doi) values ($1, 'x', $2, 'published pages test', $3, $4)",
		array($u, $owner, $isExp ? 'experimental' : 'micro', ($k === 'exp' || $k === 'micro') ? '10.5072/pub.test' : null));
}
$X = $ids['exp']; $M = $ids['micro'];
$bad = '/Fatal error|Warning:|Notice:|Deprecated:|Something went wrong/';

foreach (array("/experimental/doi_$X", "/experimental/doi_$X/", "/experimental/view_doi_project?u=$X", "/experimental/view_doi_experiment?p=$X&e=$e1") as $a) {
	list($c, $b) = ask($a);
	check("signed out, " . str_replace($X, '{id}', strtok($a, '&')) . " shows the project", $c === 200 && strpos($b, 'Creep run') !== false && strpos($b, 'Rock Lab') !== false && !preg_match($bad, $b), "$c $b");
}
check('both experiments are listed', strpos($b, 'Run one') !== false && strpos($b, 'Run two') !== false);
check('the DOI is a link', strpos($b, 'href="https://doi.org/10.5072/pub.test"') !== false);
check('text of the project is not run as code', strpos($b, '<script>x()') === false && strpos($b, '<b>runs') === false && strpos($b, 'Published &lt;b&gt;runs') !== false);
list($c, $b) = ask('/experimental/doi_' . $ids['draft']);
check('a project whose DOI is not typed in yet opens too, as it always did', $c === 200 && strpos($b, 'Creep run') !== false && strpos($b, 'doi.org') === false, $c);
foreach (array(id(), 'nothing', $M) as $u) { list($c, $b) = ask("/experimental/doi_$u"); check('an unknown address answers 404: ' . ($u === $M ? 'a StraboMicro id' : $u), $c === 404 && strpos($b, 'not found') !== false, $c); }
list($c, $b, $h) = ask("/experimental/download_doi_experiment?p=$X&e=$e1"); $j = json_decode($b, true);
check('one experiment downloads', $c === 200 && ($j['sample']['name'] ?? '') === 'KH-12' && !isset($j['metadata']) && strpos($h, 'filename=Run_one.json') !== false, "$c $b");
list($c) = ask("/experimental/download_doi_experiment?p=$X&e=" . id()); check('an unknown experiment answers 404', $c === 404, $c);
list($c, $b) = ask("/doi/doisearchdownload?type=expjson&u=$X"); check('the whole project downloads', $c === 200 && count(json_decode($b, true)['experiments'] ?? array()) === 2, "$c $b");
list($c, $b) = ask('/experimental/'); check('the StraboExperimental start page still opens', $c === 200 && strpos($b, 'id="page-wrapper"') !== false, $c);
list($c, $b) = ask('/experimental/some_other_page'); check('its other addresses still reach the app', $c === 200 && strpos($b, 'id="page-wrapper"') !== false, $c);

list($c, $b, $h) = ask("/straboMicroDOI/view?u=$M");
check('signed out, a published StraboMicro project opens', $c === 200 && strpos($b, 'DOI: 10.5072/pub.test') !== false && !preg_match($bad, $b), "$c $h");
list($c, $b, $h) = ask('/straboMicroDOI/view?u=' . $ids['microdraft']);
check('without a DOI it asks for a sign-in', $c === 302 && strpos($h, '/login.php') !== false, "$c $h");
list($c, $b) = ask('/straboMicroDOI/view?u=' . rawurlencode('"><script>x()</script>'));
check('a bent address is not repeated as code', strpos($b, '<script>x()') === false, $b);

mkdir($secret); $marks = array('project.json' => '{"name":"NOT_PUBLISHED"}', 'data.json' => '{"name":"NOT_PUBLISHED"}', 'project.zip' => 'NOT_PUBLISHED', 'project.pdf' => 'NOT_PUBLISHED', 'field_app_project.zip' => 'NOT_PUBLISHED', 'zipfilename.txt' => 'NOT_PUBLISHED');
foreach ($marks as $f => $t) file_put_contents("$secret/$f", $t);
$up = rawurlencode("../../$secret");
foreach (array('fieldapp', 'microzip', 'expjson', 'pdf', 'micropdf', 'kml', 'xls', 'shapefile', 'stereonet') as $t) {
	list($c, $b, $h) = ask("/doi/doisearchdownload?type=$t&u=$up");
	check("$t: a path outside the published files gives nothing", strpos($h . $b, 'NOT_PUBLISHED') === false, "$c $h $b");
}
foreach (array("/doi/doiproject.php?u=$up", "/doi/doisearch.php?u=$up-1", "/doi/strat_section.php?u=$up&id=1", "/doi/strat_sections.php?u=$up", '/dl_field_zip?u=' . rawurlencode("../$secret")) as $a) {
	list($c, $b, $h) = ask($a);
	check(strtok($a, '?') . ': a path outside gives nothing', strpos($h . $b, 'NOT_PUBLISHED') === false, "$c $h $b");
}
list($c, $b) = ask('/doi/doisearchdownload?type=expjson'); check('no id answers 404', $c === 404, $c);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
