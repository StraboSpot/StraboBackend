<?php
/**
 * File: tests/security/script_injection_test.php
 * Description: Text a person typed stays text on every page (2026-12-31).
 *   A. includes/html_out.php: strabo_h, strabo_js, strabo_h_deep, strabo_href.
 *   B. Addresses a signed-out visitor can be sent to.
 *   C. A person whose every name and note is hostile: their pages, and the pages of somebody they
 *      invited, a public Micro project, a map, an apparatus.
 *   D. The link that signs the legacy web app in is as it was.
 * Every page is looked at the way a browser reads it: no tag of ours in the markup, and no script text
 * outside its quotes in an onclick or a script block.
 * Hermetic: throwaway accounts and rows, removed at the end. DEV ONLY.
 *   docker exec -w /srv/app/www strabo-php php tests/security/script_injection_test.php [keep]
 *   keep: leave the fixtures and print them as JSON (for a run in a real browser); then: clean <json>
 */
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www'; chdir('/srv/app/www');
include "includes/config.inc.php"; include "db.php"; include "neodb.php";
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
$pass = 0; $fails = array(); $keep = ($argv[1] ?? '') === 'keep';
function ok($c, $m, $d = null) { global $pass, $fails; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fails[] = $m; echo "  FAIL  $m" . ($d !== null ? '  [' . substr((string)$d, 0, 220) . ']' : '') . "\n"; } }

const BAD = 'Zq\');window.__xss=1;//"><img src=x onerror=window.__xss=1>';

function clean($f) {
	global $db, $neodb; $pks = array((int)$f['o'], (int)$f['g']); $arr = '{' . implode(',', $pks) . '}';
	$neodb->query("MATCH (n) WHERE n.userpkey IN [" . implode(',', $pks) . "] DETACH DELETE n");
	foreach (array("DELETE FROM collaborators WHERE project_owner_user_pkey = ANY($1)", "DELETE FROM geotiffs WHERE userpkey = ANY($1)", "DELETE FROM jwts WHERE user_pkey = ANY($1)",
		"DELETE FROM dois WHERE user_pkey = ANY($1)", "DELETE FROM versions WHERE userpkey = ANY($1)", "DELETE FROM project WHERE user_pkey = ANY($1)", "DELETE FROM straboexp.experiment WHERE userpkey = ANY($1)",
		"DELETE FROM straboexp.project WHERE userpkey = ANY($1)", "DELETE FROM micro_projectmetadata WHERE userpkey = ANY($1)", "DELETE FROM exp_apparatus WHERE userpkey = ANY($1)") as $q) $db->prepare_query($q, array($arr));
	if ($db->get_var("SELECT to_regclass('micro_permalinks')")) $db->prepare_query("DELETE FROM micro_permalinks WHERE userpkey = ANY($1)", array($arr));
	$db->prepare_query("DELETE FROM users WHERE pkey = ANY($1)", array($arr));
	return (int)$db->get_var_prepared("SELECT count(*) FROM users WHERE pkey = ANY($1)", array($arr));
}
if (($argv[1] ?? '') === 'clean') { echo 'users left: ' . clean(json_decode($argv[2], true)) . "\n"; exit; }

function web($path, $jar = null, $post = null) {
	$c = curl_init('http://localhost' . $path);
	curl_setopt_array($c, array(CURLOPT_RETURNTRANSFER => 1, CURLOPT_FOLLOWLOCATION => 1, CURLOPT_TIMEOUT => 60));
	if ($jar) curl_setopt_array($c, array(CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar));
	if ($post !== null) curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
	$b = (string)curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c); return array($code, $b);
}
/** What a browser would run of our text: '' when nothing. */
function danger($html) {
	if (strpos($html, 'Something went wrong on our side') !== false || preg_match('/Fatal error|Uncaught Error/', $html)) return 'the page crashed';
	if (stripos($html, '<html') !== false && stripos($html, '</html>') === false) return 'the page stops half way';
	if (preg_match('/.{0,60}<img src=x onerror.{0,20}/s', $html, $m)) return 'tag: ' . $m[0];
	if (preg_match_all('/\bon[a-z]+\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $html, $m)) foreach ($m[0] as $i => $x) {
		$js = html_entity_decode($m[2][$i] !== '' ? $m[2][$i] : $m[3][$i], ENT_QUOTES | ENT_HTML5); if (strpos($js, "');window.__xss") !== false) return 'handler: ' . $x; }
	if (preg_match_all('#<script\b[^>]*>(.*?)</script#is', $html, $m)) foreach ($m[1] as $x) if (preg_match("/[^\\\\]'\\);window\\.__xss.{0,20}/s", $x, $y)) return 'script: ' . $y[0];
	if (preg_match('/<[a-z][^>]*\s(value|href|title|data-[a-z-]+)="Zq\'\);window\.__xss=1;\/\/">/i', $html, $m)) return 'attribute: ' . $m[0];
	return '';
}
function page($name, $path, $jar = null, $shows = 'Zq', $post = null) {
	list($code, $b) = web($path, $jar, $post); $d = danger($b);
	ok($code < 400 && $d === '', $name, $code >= 400 ? "HTTP $code" : $d);
	if ($shows !== null) ok(strpos($b, $shows) !== false, "$name: the text is there", substr(trim(strip_tags($b)), 0, 160));
	return $b;
}

$rand = bin2hex(random_bytes(4)); $f = array('o' => 0, 'g' => 0); $jars = array();
try {
	echo "== A. helpers\n";
	ok(strabo_h('<b>O\'Neil & "x"') === '&lt;b&gt;O&#039;Neil &amp; &quot;x&quot;', 'strabo_h');
	ok(json_decode('"' . strabo_js("a'b\"c</script>&\n é") . '"') === "a'b\"c</script>&\n é" && !preg_match('/[\'"<>&]/', strabo_js(BAD)), 'strabo_js: same text, no character that ends anything');
	$x = strabo_h_deep(json_decode('{"n":"<i>y</i><img src=x>","l":["<b onclick=1>"],"z":0,"t":true,"e":null}'));
	ok($x->n === '<i>y</i>&lt;img src=x&gt;' && $x->l[0] === '&lt;b onclick=1&gt;' && $x->z === 0 && $x->t === true && $x->e === null, 'strabo_h_deep: italics stay, tags do not, numbers stay numbers');
	ok(strabo_href(" java\tscript:alert(1)") !== '' && strabo_href('javascript:alert(1)') === '#' && strabo_href('https://a.b/?x=1&y=2') === 'https://a.b/?x=1&amp;y=2', 'strabo_href');

	echo "== B. addresses, signed out\n"; $B = rawurlencode(BAD);
	foreach (array("/search/?c=$B", "/search/?datasetid=$B", "/search/newsearch.php?c=$B", "/search/newsearch.php?datasetid=$B", "/fieldland/?c=$B", "/fieldland/?datasetid=$B", "/fieldland/newsearch.php?c=$B",
		"/spotdetails/?c=$B", "/spotdetails/?datasetid=$B", "/spotdetails/newsearch.php?c=$B", "/doi/newsearch.php?c=$B", "/doi/?u=$B", "/publicmaps/?c=$B", "/eratosthenes/?c=$B", "/eratosthenes/locationdetails.php?id=$B",
		"/igsnland.php?igsn=$B", "/google_earth_image.php?id=$B", "/straboMicroDOI/view?u=$B", "/pdataset_strat_sections.php?dataset_ids=$B", "/passwordreset.php?hash=$B", "/register?join=$B", "/validateuser.php?join=$B") as $u) {
		list($code, $b) = web($u); $d = danger($b); ok($d === '', preg_replace('/=Zq.*/', '=', rawurldecode($u)) . " ($code)", $d); }

	echo "== C. a person with hostile names\n";
	foreach (array('o' => BAD, 'g' => 'Guest') as $k => $n) {
		$e = "xss-$k-$rand@test.strabospot.org";
		$db->prepare_query("INSERT INTO users (firstname,lastname,password,hash,email,active,deleted) VALUES ($1,$1,crypt('testpass123',gen_salt('md5')),$2,$3,true,false)", array($n, md5($e), $e));
		$f[$k] = (int)$db->get_var_prepared("SELECT pkey FROM users WHERE email=$1", array($e)); $f[$k . 'mail'] = $e;
		$neodb->query("CREATE (:User {userpkey: {$f[$k]}, email: '$e'})");
	}
	$O = $f['o']; $G = $f['g']; $P = 97797800000000 + mt_rand(0, 99999) * 1000; $D = $P + 1; $q = str_replace("'", "\\'", BAD);
	$neodb->query("MATCH (u:User {userpkey: $O}) CREATE (u)-[:HAS_PROJECT]->(p:Project {id: $P, userpkey: $O, desc_project_name: '$q', name: '$q', modified_timestamp: 1})-[:HAS_DATASET]->(d:Dataset {id: $D, userpkey: $O, name: '$q', modified_timestamp: 1})-[:HAS_SPOT]->(:Spot {id: " . ($P + 2) . ", userpkey: $O, name: '$q', wkt: 'POINT(-111 35)', origwkt: 'POINT(-111 35)', modified_timestamp: 1})");
	$db->prepare_query("INSERT INTO project (user_pkey, strabo_project_id, project_name, ispublic) VALUES ($1,$2,$3,true)", array($O, (string)$P, BAD));
	$db->prepare_query("INSERT INTO collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, uuid) VALUES ($1,$2,$3,'edit',false,$4)", array((string)$P, $O, $G, "xss-$rand"));
	$h = substr(md5($rand), 0, 13); $f['hash'] = $h;
	$db->prepare_query("INSERT INTO geotiffs (userpkey, hash, name, gdalinfo, uploaddate, filesize, ispublic) VALUES ($1,$2,$3,'{}',now(),1,true)", array($O, $h, BAD));
	$db->prepare_query("INSERT INTO jwts (user_pkey, note, jwt, uuid, date) VALUES ($1,$2,'x',$3,now())", array($O, BAD, "xssj-$rand"));
	$db->prepare_query("INSERT INTO dois (uuid, strabo_project_id, user_pkey, project_name, doi_type, doi) VALUES ($1,'1',$2,$3,'field',$4)", array("xssd-$rand", $O, BAD, BAD));
	$db->prepare_query("INSERT INTO versions (projectid, datecreated, uuid, userpkey, projectname, spotcount, datasetcount) VALUES ($1,now(),md5($2)::uuid,$3,$4,1,1)", array((string)$P, "xssv-$rand", $O, BAD));
	$db->prepare_query("INSERT INTO straboexp.project (userpkey, uuid, created_timestamp, modified_timestamp, name, notes) VALUES ($1,$2,now(),now(),$3,$4)", array($O, "xsse-$rand", BAD, BAD));
	$ep = (int)$db->get_var_prepared("SELECT pkey FROM straboexp.project WHERE uuid=$1", array("xsse-$rand"));
	$db->prepare_query("INSERT INTO straboexp.experiment (project_pkey, userpkey, id, created_timestamp, modified_timestamp, json, uuid) VALUES ($1,$2,$3,now(),now(),'{}',$4)", array($ep, $O, BAD, "xssx-$rand"));
	$ap = json_encode(array('lab_name' => BAD, 'facility_id' => BAD, 'website' => BAD, 'address1' => BAD, 'city' => BAD, 'state' => BAD, 'country' => BAD, 'zip' => BAD, 'contact_title' => BAD, 'contact_first_name' => BAD, 'contact_last_name' => BAD, 'contact_email' => BAD, 'apparatus_name' => BAD, 'apparatus_type' => BAD));
	$db->prepare_query("INSERT INTO exp_apparatus (userpkey, json) VALUES ($1,$2)", array($O, $ap)); $f['apparatus'] = $a = (int)$db->get_var_prepared("SELECT max(pkey) FROM exp_apparatus WHERE userpkey=$1", array($O));
	$mg = array('id' => 'mm1', 'name' => BAD, 'parentID' => '', 'notes' => BAD, 'width' => 10, 'height' => 10, 'imageType' => BAD, 'spots' => array(array('id' => 's1', 'name' => BAD, 'notes' => BAD, 'geometryType' => 'point', 'points' => array(array('X' => 1, 'Y' => 1)))),
		'mineralogy' => array('notes' => BAD, 'minerals' => array(array('name' => BAD, 'operator' => '<', 'percentage' => 5))), 'instrument' => array('instrumentType' => BAD, 'instrumentDetectors' => array(array('detectorType' => BAD, 'detectorMake' => BAD, 'detectorModel' => BAD))),
		'grainInfo' => array('grainSizeNotes' => BAD, 'grainSizeInfo' => array(array('phases' => array(BAD), 'mean' => 1))), 'associatedFiles' => array(array('fileName' => BAD, 'notes' => BAD)), 'links' => array(array('label' => BAD, 'url' => 'javascript:window.__xss=1')), 'tags' => array());
	$mj = json_encode(array('id' => "xssm-$rand", 'name' => BAD, 'notes' => BAD, 'datasets' => array(array('id' => 'd1', 'name' => BAD, 'samples' => array(array('id' => 'sa1', 'label' => BAD, 'sampleID' => BAD, 'sampleDescription' => BAD, 'sampleNotes' => BAD, 'micrographs' => array($mg))))), 'tags' => array(array('id' => 't1', 'name' => BAD))));
	$db->prepare_query("INSERT INTO micro_projectmetadata (strabo_id, userpkey, name, projectjson, ispublic, uploaddate, notes) VALUES ($1,$2,$3,$4,true,now(),$5)", array("xssm-$rand", $O, BAD, $mj, BAD));
	$f['micro'] = $m = (int)$db->get_var_prepared("SELECT id FROM micro_projectmetadata WHERE strabo_id=$1", array("xssm-$rand")); $f['project'] = $P; $f['dataset'] = $D;
	foreach (array('o', 'g') as $k) { $jars[$k] = tempnam(sys_get_temp_dir(), 'xss'); web('/login', $jars[$k], array('email' => $f[$k . 'mail'], 'password' => 'testpass123', 'submit_login' => 'Login')); }

	foreach (array("/geotiff/detail/$h" => 'a public map, signed out', "/micrographDetailsPane?type=micrograph&pkey=$m&id=mm1" => 'Micro details, signed out') as $u => $n) page($n, $u);
	page('Micro details of a spot', "/micrographDetailsPane?type=spot&pkey=$m&id=s1", null, null);
	$own = page('My StraboField Data', '/my_field_data', $jars['o']);
	foreach (array('My Data (old)' => '/my_data', 'My StraboMicro Data' => '/my_micro_data', 'My StraboExperimental Data' => '/my_experimental_data', 'My maps' => '/geotiff/', 'Edit a map' => "/geotiff/edit/$h", 'My DOIs' => '/my_dois', 'Edit a DOI' => "/edit_doi?u=xssd-$rand",
		'Get a DOI' => "/publish_doi?p=$P", 'Versions' => "/versioning?p=$P", 'Versions of a StraboExperimental project' => "/versioning?t=e&p=$ep", 'Edit a dataset' => "/edit_dataset?id=$D", 'Collaborators' => "/collaborate?p=$P", 'Download a project' => "/download_field_project?p=$P") as $n => $u) {
		list($code, $b) = web($u, $jars['o']); $d = danger($b); ok($code < 500 && $d === '', "$n ($code" . (strpos($b, 'Zq') !== false ? ', text shown' : ', text not on this page') . ')', $d); }
	page('JWTs', '/my_jwts', $jars['o'], null);
	page('an invitation, seen by the person invited', '/my_field_data', $jars['g']);
	$db->prepare_query("UPDATE collaborators SET accepted = true, accepted_date = now() WHERE uuid=$1", array("xss-$rand"));
	page('a shared project, seen by the collaborator', '/my_field_data', $jars['g']);
	page('an apparatus, seen by anybody signed in', "/view_apparatus?a=$a", $jars['g']);
	page('the Micro page, signed in', "/microproject?id=$m", $jars['g'], null);
	page('New Project, values sent back', '/new_project', $jars['g'], null, array('projectname' => '', 'startdate' => BAD, 'notes' => BAD, 'gpsdatum' => BAD, 'submit' => 'Submit'));
	page('Search results, values sent back', '/fullsearch/results.php', $jars['g'], null, array('resultType' => BAD, 'allResultsJSON' => json_encode(array('x' => BAD)), 'queryJSON' => json_encode(array('params' => array(), 'x' => BAD))));
	page('an unknown project', '/collaborate?p=' . rawurlencode(BAD), $jars['g'], null);

	echo "== D. the legacy web app's link\n";
	ok(strpos($own, 'let editurl = "https://app2.strabospot.org/index.html#/app/manage-project?credentials="+tokenCreds+"&projectid="+pid+"&r="+randnum;') !== false, 'the page builds the address the same way');
	ok(strpos($own, "doProjectDownload($P,'") !== false, 'with the project number as a plain number');
	$t = json_decode(web('/update_token', $jars['o'])[1]); $cred = explode('*****', base64_decode($t->tokencreds ?? ''));
	ok(($cred[0] ?? '') === $f['omail'] && strlen($cred[1] ?? '') > 5, 'and the credentials are the account and its token');
	ok(strpos(file_get_contents('my_data.php'), '$app2link = "https://app2.strabospot.org/index.html#/app/manage-project?credentials=".$tokencreds."&projectid=".$projectid."&r=".rand(111111111,999999999);') !== false
		&& strpos(file_get_contents('my_data.php'), '<a href="<?php echo $app2link?>" onclick="window.open(\'<?php echo $app2link?>\',') !== false, 'the old My Data page: same address, printed as it is');

	echo "== E. scripts that build a page from names\n";
	foreach (array('doi/doi.js' => '/innerHTML\s*=.*projectName/', 'assets/js/layerswitcher/layerswitcher.js' => '/innerHTML\s*=\s*lyrTitle/', 'assets/js/ol3/ol3-layerswitcher.js' => '/innerHTML\s*=\s*lyrTitle/',
		'projectadmin.php' => "/'\\+row\\.(name|email)\\+'|innerHTML = \"Projects for/", 'fullsearch/js/fullsearch.js' => '/innerHTML = [^;]*(?<!escText\()row\.(project_name|notes|owner_|search_)/') as $file => $bad)
		ok(!preg_match($bad, file_get_contents($file)), "$file: names go in as text");
	foreach (array('search/index.php', 'search/newsearch.php', 'fieldland/index.php', 'fieldland/newsearch.php', 'spotdetails/index.php', 'spotdetails/newsearch.php', 'doi/index.php', 'doi/newsearch.php', 'publicmaps/index.php', 'eratosthenes/index.php', 'straboMicroView/view.php', 'straboMicroDOI/view.php') as $file)
		ok(preg_match('~jquery\.min\.js[\'"]></script>\s*<script src="/assets/js/clean_json\.js~', file_get_contents($file)) === 1, "$file: what it loads is cleaned");

	if ($keep) { echo 'FIXTURES ' . json_encode($f) . "\n"; }
} finally {
	foreach ($jars as $j) @unlink($j);
	if (!$keep) echo "== cleanup\n  users left: " . clean($f) . "\n";
}
echo "\n" . ($fails ? 'FAILED ' . count($fails) . ' / ' . ($pass + count($fails)) . ":\n  - " . implode("\n  - ", $fails) : "ALL PASS ($pass)") . "\n";
exit($fails ? 1 : 0);
