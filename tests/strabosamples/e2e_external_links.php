<?php
/**
 * File: tests/strabosamples/e2e_external_links.php
 * Description: External links on a sample (Ellen Nelson, 2026-12-07): links to the sample's
 *              record in outside databases such as MagIC or EarthChem, several per sample,
 *              each a name and a web address.
 *
 *                1. The rules: what a valid list is, and how it reads as one spreadsheet cell
 *                   and back (samplesdb/lib/external_links.php).
 *                2. Saving from the Edit Metadata popup (samples_edit.php): who may, what is
 *                   refused, what the change history says.
 *                3. The Sample Overview carries the links and the popup's controls; a
 *                   logged-out visitor sees them only when a public project makes the sample
 *                   public (not when only its IGSN does).
 *                4. The service: getSample, createSample.
 *                5. Export and import: the external_links column in the export, the template
 *                   and an upload (create, change, clear, leave alone, refuse).
 *                6. A sample whose id changes in StraboField keeps its links.
 *
 *              Fixtures: users 94892-94895, samples "elink-*". Everything is removed at the end.
 *
 *              Run inside the container:
 *                docker exec strabo-php php /srv/app/www/tests/strabosamples/e2e_external_links.php
 *
 * @package    StraboSpot Tests
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

chdir('/srv/app/www');
$_SERVER['DOCUMENT_ROOT'] = '/srv/app/www';
require_once 'includes/config.inc.php';
require_once 'db.php';
require_once 'neodb.php';
require_once 'samplesdb/services/SampleTabularService.php';
require_once 'samplesdb/lib/sample_public.php';

$OWNER = 94892; $EDITOR = 94893; $READER = 94894; $STRANGER = 94895;
$U = array($OWNER, $EDITOR, $READER, $STRANGER);
$sessionFiles = array(); $tmpFiles = array();
$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  [" . substr(is_string($detail) ? $detail : json_encode($detail), 0, 600) . "]" : '') . "\n"; }
}
function section($t) { echo "\n== $t\n"; }

function cleanup() {
	global $db, $U, $sessionFiles, $tmpFiles;
	$in = implode(',', array_map('intval', $U));
	$db->query("DELETE FROM strabosearch.item_hit WHERE item_type = 'spot' AND item_id LIKE 'elink-%'");
	$db->query("DELETE FROM strabosamples.sample_collaborators WHERE sample_userpkey IN ($in) OR collaborator_pkey IN ($in)");
	foreach (array('sample_changelog', 'sample_subsystem_links') as $t) {
		$db->query("DELETE FROM strabosamples.$t WHERE sample_userpkey IN ($in)");
	}
	if (samples_public_has_sesar_table($db)) $db->query("DELETE FROM strabosamples.sesar_registrations WHERE sample_userpkey IN ($in)");
	$db->query("DELETE FROM strabosamples.samples WHERE userpkey IN ($in)");
	$db->query("DELETE FROM users WHERE pkey IN ($in)");
	foreach (array_merge($sessionFiles, $tmpFiles) as $f) @unlink($f);
}
function forgeSession($pkey) {
	global $sessionFiles;
	$sid = substr(bin2hex(random_bytes(16)), 0, 26);
	$path = '/var/lib/php/sessions/sess_' . $sid;
	file_put_contents($path, 'loggedin|s:3:"yes";userpkey|i:' . (int)$pkey . ';LAST_ACTIVITY|i:' . time() . ';');
	chmod($path, 0600); @chown($path, 'www-data'); @chgrp($path, 'www-data');
	$sessionFiles[] = $path;
	return $sid;
}
function http($url, $sid = null, $json = null) {
	$ch = curl_init('http://localhost' . $url);
	$h = array();
	if ($sid !== null) $h[] = 'Cookie: PHPSESSID=' . $sid;
	$o = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false);
	if ($json !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = json_encode($json); $h[] = 'Content-Type: application/json'; }
	$o[CURLOPT_HTTPHEADER] = $h;
	curl_setopt_array($ch, $o);
	$body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
	return array($code, $body);
}
function edit($sid, $id, array $fields, $owner = null) {
	global $OWNER;
	list($code, $body) = http('/samples_edit.php', $sid, array_merge(array('sample_id' => $id, 'owner_pkey' => $owner === null ? $OWNER : $owner), $fields));
	return array($code, json_decode($body, true));
}
function stored($id, $owner = null) {
	global $db, $OWNER;
	$v = $db->get_var_prepared("SELECT external_links::text FROM strabosamples.samples WHERE id = $1 AND userpkey = $2", array($id, $owner === null ? $OWNER : $owner));
	return $v === null ? null : samples_external_links_stored($v);   // {name, url} order (JSONB does not keep it)
}
function page($id, $sid = null) {
	global $OWNER;
	list($code, $body) = http('/samples/' . $OWNER . '/' . rawurlencode($id), $sid);
	$payload = preg_match('#<script type="application/json" id="sd-data">(.*?)</script>#s', $body, $m) ? json_decode($m[1], true) : null;
	return array('status' => $code, 'body' => $body, 'p' => $payload);
}
function mk($id, $owner, $name, $links = null) {
	global $db;
	$db->prepare_query("INSERT INTO strabosamples.samples (id, userpkey, name, description, notes, external_links, created_by, modified_by)
		VALUES ($1, $2, $3, 'External links fixture', 'private notes', $4::jsonb, $2, $2)", array($id, $owner, $name, $links === null ? null : json_encode($links)));
}
function csvFile($csv) {
	global $tmpFiles;
	$p = tempnam(sys_get_temp_dir(), 'elink'); $tmpFiles[] = $p;
	$f = $p . '.csv'; file_put_contents($f, $csv); $tmpFiles[] = $f;
	return $f;
}
function readCsv($csv) {
	$csv = preg_replace('/^\xEF\xBB\xBF/', '', (string)$csv);
	$fh = fopen('php://temp', 'r+'); fwrite($fh, $csv); rewind($fh);
	$headers = fgetcsv($fh); $rows = array();
	while (($line = fgetcsv($fh)) !== false) {
		if (!is_array($headers) || count($line) !== count($headers)) continue;
		$r = array_combine($headers, $line);
		$rows[$r['strabo_internal_id']] = $r;
	}
	fclose($fh);
	return array('headers' => is_array($headers) ? $headers : array(), 'rows' => $rows);
}

cleanup();
foreach (array($OWNER => 'Owner', $EDITOR => 'Editor', $READER => 'Reader', $STRANGER => 'Stranger') as $u => $n) {
	$db->prepare_query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES ($1, 'Links', $2, $3, 'x', 'x', TRUE, FALSE)",
		array($u, $n, "elink$u@test.strabospot.org"));
}

try {

$MAGIC = 'https://earthref.org/MagIC/12345';
$EC = 'https://ecp.iedadata.org/sample/ABC-1?x=1&y=2;z';

section('1. the rules');
$n = samples_external_links_normalize(array(array('name' => '  MagIC  ', 'url' => " $MAGIC "), array('url' => 'http://www.earthchem.org/x')));
check('a list is tidied; a link without a name takes its site\'s name', $n === array('ok' => true, 'links' => array(array('name' => 'MagIC', 'url' => $MAGIC), array('name' => 'earthchem.org', 'url' => 'http://www.earthchem.org/x'))), $n);
check('nothing, an empty list and an empty row all mean no links', samples_external_links_normalize(null)['links'] === array() && samples_external_links_normalize(array())['links'] === array()
	&& samples_external_links_normalize(array(array('name' => '', 'url' => ' ')))['links'] === array());
check('the same address twice is kept once', count(samples_external_links_normalize(array(array('name' => 'A', 'url' => $MAGIC), array('name' => 'B', 'url' => $MAGIC)))['links']) === 1);
check('a JSON string of the list is taken too', samples_external_links_normalize(json_encode(array(array('name' => 'A', 'url' => $MAGIC))))['links'] === array(array('name' => 'A', 'url' => $MAGIC)));
$bad = array(
	'javascript:alert(1)' => 'url_invalid', 'JaVaScRiPt:alert(1)' => 'url_invalid', 'data:text/html,<b>x</b>' => 'url_invalid',
	'ftp://example.org/file' => 'url_invalid', 'earthref.org/MagIC/1' => 'url_invalid', '//earthref.org/x' => 'url_invalid',
	'https://' => 'url_invalid', 'https:///path' => 'url_invalid', 'https://exa mple.org/' => 'url_invalid',
	'https://example.org/"onmouseover="x' => 'url_invalid', "https://example.org/'x" => 'url_invalid', 'https://example.org/<script>' => 'url_invalid',
	'https://user:pw@example.org/' => 'url_invalid', "https://example.org/\nx" => 'url_invalid', 'https://exam_ple!.org/' => 'url_invalid',
	'https://example.org/' . str_repeat('a', 2000) => 'url_too_long',
);
$wrong = array();
foreach ($bad as $url => $reason) {
	$r = samples_external_links_normalize(array(array('name' => 'X', 'url' => $url)));
	if (!empty($r['ok']) || $r['reason'] !== $reason || $r['index'] !== 0) $wrong[] = array(substr($url, 0, 40), $r);
}
check('only whole http and https addresses are taken (' . count($bad) . ' refused)', !$wrong, $wrong);
check('a name without an address is refused', samples_external_links_normalize(array(array('name' => 'MagIC', 'url' => '')))['reason'] === 'url_missing');
check('a name over 100 characters is refused', samples_external_links_normalize(array(array('name' => str_repeat('n', 101), 'url' => $MAGIC)))['reason'] === 'name_too_long');
$many = array(); for ($i = 0; $i < 21; $i++) $many[] = array('name' => "N$i", 'url' => "https://example.org/$i");
check('more than 20 links are refused, 20 are taken', samples_external_links_normalize($many)['reason'] === 'too_many' && count(samples_external_links_normalize(array_slice($many, 0, 20))['links']) === 20);
check('something that is not a list is refused', samples_external_links_normalize('MagIC')['reason'] === 'not_a_list' && samples_external_links_normalize(array('name' => 'A', 'url' => $MAGIC))['reason'] === 'not_a_list'
	&& samples_external_links_normalize(array('just text'))['reason'] === 'not_an_entry');

$two = array(array('name' => 'MagIC', 'url' => $MAGIC), array('name' => 'EarthChem', 'url' => $EC));
$text = samples_external_links_to_text($two);
check('a list as one cell', $text === "MagIC: $MAGIC; EarthChem: $EC", $text);
check('and back, the same list (an address with ; and & inside it too)', samples_external_links_from_text($text) === array('ok' => true, 'links' => $two), samples_external_links_from_text($text));
$forms = array(
	"MagIC: $MAGIC\nEarthChem: $EC", "MagIC $MAGIC, EarthChem $EC", "MagIC - $MAGIC | EarthChem = $EC", "  MagIC:$MAGIC ;  EarthChem:  $EC ;",
);
$wrong = array();
foreach ($forms as $f) { if (samples_external_links_from_text($f) !== array('ok' => true, 'links' => $two)) $wrong[] = array($f, samples_external_links_from_text($f)); }
check('other ways people write it read the same (one per line, commas, bars, dashes)', !$wrong, $wrong);
check('bare addresses take their site\'s name', samples_external_links_from_text("$MAGIC https://www.earthchem.org/x")['links'] === array(array('name' => 'earthref.org', 'url' => $MAGIC), array('name' => 'earthchem.org', 'url' => 'https://www.earthchem.org/x')));
check('an empty cell is no links', samples_external_links_from_text('  ') === array('ok' => true, 'links' => array()));
check('words without an address are refused', samples_external_links_from_text('see MagIC')['reason'] === 'no_address' && samples_external_links_from_text("MagIC: $MAGIC; and EarthChem")['reason'] === 'no_address');
check('an address that is not http in a cell is refused', samples_external_links_from_text('MagIC: javascript:alert(1)')['reason'] === 'no_address');

// ---- Fixture ----
mk('elink-a', $OWNER, 'L-1');
mk('elink-b', $OWNER, 'L-2', $two);
mk('elink-pub', $OWNER, 'L-3', $two);     // public through a public StraboField project
mk('elink-igsn', $OWNER, 'L-4', $two);    // public through its IGSN only
mk('elink-priv', $OWNER, 'L-5', $two);    // private
foreach (array('elink-a' => array($EDITOR => 'edit', $READER => 'readonly')) as $id => $who) {
	foreach ($who as $pk => $level) {
		$db->prepare_query("INSERT INTO strabosamples.sample_collaborators (sample_id, sample_userpkey, collaborator_pkey, permission_level, uuid, accepted, accepted_at, added_by)
			VALUES ($1, $2, $3, $4, $5, TRUE, now(), $2)", array($id, $OWNER, $pk, $level, "elink-$pk"));
	}
}
$db->prepare_query("INSERT INTO strabosamples.sample_subsystem_links (sample_id, sample_userpkey, subsystem, reference_id, reference_userpkey, reference_metadata)
	VALUES ('elink-pub', $1, 'field', 'elink-spot', $1, '{}'::jsonb)", array($OWNER));
$db->prepare_query("INSERT INTO strabosearch.item_hit (item_type, item_id, item_userpkey, project_id, project_userpkey, project_subsystem, project_ispublic)
	VALUES ('spot', 'elink-spot', $1, 'elink-proj', $1, 'field', 't')", array($OWNER));
$hasSesar = samples_public_has_sesar_table($db);
if ($hasSesar) {
	$db->prepare_query("UPDATE strabosamples.samples SET igsn = '10.58052/IEELK0001' WHERE id = 'elink-igsn' AND userpkey = $1", array($OWNER));
	$db->prepare_query("INSERT INTO strabosamples.sesar_registrations (sample_id, sample_userpkey, environment, igsn, origin, state, created_by)
		VALUES ('elink-igsn', $1, 'production', '10.58052/IEELK0001', 'minted', 'active', $1)", array($OWNER));
}
$sOwner = forgeSession($OWNER); $sEditor = forgeSession($EDITOR); $sReader = forgeSession($READER); $sStranger = forgeSession($STRANGER);

section('2. saving from the Edit Metadata popup');
list($code, $r) = edit($sOwner, 'elink-a', array('name' => 'L-1', 'external_links' => array(array('name' => 'MagIC', 'url' => $MAGIC), array('name' => '', 'url' => 'https://www.earthchem.org/x'), array('name' => '', 'url' => ''))));
check('the owner saves two links (an empty row is dropped)', $code === 200 && !empty($r['ok']) && stored('elink-a') === array(array('name' => 'MagIC', 'url' => $MAGIC), array('name' => 'earthchem.org', 'url' => 'https://www.earthchem.org/x')), array($code, $r['error'] ?? null, stored('elink-a')));
check('the answer carries the saved list', ($r['sample']['external_links'] ?? null) === stored('elink-a'), $r['sample']['external_links'] ?? null);
$log = $db->get_row_prepared("SELECT change_type, changes::text AS changes, changed_by FROM strabosamples.sample_changelog WHERE sample_id = 'elink-a' AND sample_userpkey = $1 ORDER BY pkey DESC LIMIT 1", array($OWNER));
$ch = $log ? json_decode($log->changes, true) : null;
check('the change history names the links, before and after', $log && $log->change_type === 'update' && ($ch['external_links'] ?? null) == array('old' => null, 'new' => "MagIC: $MAGIC; earthchem.org: https://www.earthchem.org/x") && !isset($ch['name']), $ch);
$before = (int)$db->get_var_prepared("SELECT count(*) FROM strabosamples.sample_changelog WHERE sample_id = 'elink-a' AND sample_userpkey = $1", array($OWNER));
list($code, $r) = edit($sOwner, 'elink-a', array('description' => 'changed words only'));
check('a save that does not mention the links leaves them alone', $code === 200 && count(stored('elink-a')) === 2, stored('elink-a'));
list($code, $r) = edit($sOwner, 'elink-a', array('external_links' => stored('elink-a')));
$after = (int)$db->get_var_prepared("SELECT count(*) FROM strabosamples.sample_changelog WHERE sample_id = 'elink-a' AND sample_userpkey = $1", array($OWNER));
check('saving the same links again writes no history entry for them', $code === 200 && $after === $before + 1, array($before, $after));
foreach (array('javascript:alert(1)', 'earthref.org/MagIC/1', 'https://example.org/"x') as $badUrl) {
	list($code, $r) = edit($sOwner, 'elink-a', array('name' => 'SHOULD NOT SAVE', 'external_links' => array(array('name' => 'MagIC', 'url' => $MAGIC), array('name' => 'Bad', 'url' => $badUrl))));
	check("refused: $badUrl (400, a sentence for the person, nothing saved)", $code === 400 && ($r['error'] ?? null) === 'invalid_external_links' && ($r['detail'] ?? null) === array('index' => 1, 'reason' => 'url_invalid')
		&& strpos((string)($r['message'] ?? ''), 'http://') !== false && count(stored('elink-a')) === 2
		&& $db->get_var_prepared("SELECT name FROM strabosamples.samples WHERE id = 'elink-a' AND userpkey = $1", array($OWNER)) === 'L-1', array($code, $r));
}
list($code, $r) = edit($sEditor, 'elink-a', array('external_links' => array(array('name' => 'PetDB', 'url' => 'https://search.earthchem.org/petdb/1'))));
check('a collaborator who may edit saves links', $code === 200 && stored('elink-a') === array(array('name' => 'PetDB', 'url' => 'https://search.earthchem.org/petdb/1')), array($code, stored('elink-a')));
list($code, $r) = edit($sReader, 'elink-a', array('external_links' => array()));
check('a read-only collaborator may not (403)', $code === 403 && count(stored('elink-a')) === 1, array($code, $r));
list($code, $r) = edit($sStranger, 'elink-a', array('external_links' => array()));
check('a stranger may not (404)', $code === 404 && count(stored('elink-a')) === 1, array($code, $r));
list($code, $r) = http('/samples_edit.php', null, array('sample_id' => 'elink-a', 'owner_pkey' => $OWNER, 'external_links' => array()));
check('signed out: 401', $code === 401 && count(stored('elink-a')) === 1, $code);
list($code, $r) = edit($sOwner, 'elink-a', array('external_links' => array()));
check('an empty list removes the links (nothing is stored)', $code === 200 && stored('elink-a') === null && ($r['sample']['external_links'] ?? null) === array(), array($code, stored('elink-a')));
$log = $db->get_var_prepared("SELECT changes::text FROM strabosamples.sample_changelog WHERE sample_id = 'elink-a' AND sample_userpkey = $1 ORDER BY pkey DESC LIMIT 1", array($OWNER));
check('the history says what was removed', (json_decode($log, true)['external_links'] ?? null) == array('old' => 'PetDB: https://search.earthchem.org/petdb/1', 'new' => null), $log);

section('3. the Sample Overview');
$db->prepare_query("UPDATE strabosamples.samples SET external_links = $2::jsonb WHERE id = 'elink-b' AND userpkey = $1",
	array($OWNER, json_encode(array(array('name' => '</script><script>alert(1)</script>', 'url' => $MAGIC), array('name' => 'Old bad row', 'url' => 'javascript:alert(2)')))));
$p = page('elink-b', $sOwner);
check('the page opens and carries the links', $p['status'] === 200 && ($p['p']['sample']['external_links'] ?? null) === array(array('name' => '</script><script>alert(1)</script>', 'url' => $MAGIC)), $p['p']['sample']['external_links'] ?? null);
check('a stored row that is not a web address is never handed to the page', strpos($p['body'], 'javascript:alert(2)') === false);
check('a name with markup in it cannot break out of the page', strpos($p['body'], '<script>alert(1)</script>') === false);
$b = $p['body'];
check('the page draws the links as links that open elsewhere', strpos($b, 'function externalLinksHtml(sample)') !== false && strpos($b, 'rel="noopener noreferrer nofollow"') !== false
	&& substr_count($b, 'metaHtml += externalLinksHtml(sample);') === 2);
check('the Edit Metadata popup holds the External Links rows, the Add link button and the name suggestions',
	substr_count($b, 'id="em-links"') === 1 && substr_count($b, 'id="em-links-add"') === 1 && strpos($b, '<option value="MagIC"></option>') !== false && strpos($b, '<option value="EarthChem"></option>') !== false
	&& strpos($b, 'body.external_links = emLinks.links;') !== false && strpos($b, 'emFillLinks(sample.external_links);') !== false);
$a = strpos($b, '// ---- External links rows ----'); $z = strpos($b, '// ---- Parent picker state ----');
$newJs = ($a !== false && $z > $a) ? substr($b, $a, $z - $a) : '';
check('no em dash in the new code', $newJs !== '' && strpos($newJs, "\xE2\x80\x94") === false && strpos($newJs, '&mdash;') === false);
$db->prepare_query("UPDATE strabosamples.samples SET external_links = $2::jsonb WHERE id = 'elink-b' AND userpkey = $1", array($OWNER, json_encode($two)));

$pub = page('elink-pub');
check('logged out, a sample in a public project: the links show', $pub['status'] === 200 && ($pub['p']['sample']['external_links'] ?? null) === $two, array($pub['status'], $pub['p']['sample']['external_links'] ?? null));
if ($hasSesar) {
	$ig = page('elink-igsn');
	check('logged out, a sample public only through its IGSN: no links (as notes and custom fields)', $ig['status'] === 200 && ($ig['p']['sample']['external_links'] ?? null) === array() && array_key_exists('notes', $ig['p']['sample']) && $ig['p']['sample']['notes'] === null
		&& strpos($ig['body'], 'earthref.org') === false, array($ig['status'], $ig['p']['sample']['external_links'] ?? null));
	check('its owner still sees them', (page('elink-igsn', $sOwner)['p']['sample']['external_links'] ?? null) === $two);
}
$pr = page('elink-priv');
check('logged out, a private sample: nothing of it', strpos($pr['body'], 'earthref.org') === false && strpos($pr['body'], 'L-5') === false, $pr['status']);
$st = page('elink-priv', $sStranger);
check('a signed-in visitor sees the links exactly when they see the notes (the page\'s own rule)', (($st['p']['sample']['notes'] ?? null) !== null) === (($st['p']['sample']['external_links'] ?? array()) !== array()), array($st['status'], $st['p']['sample']['notes'] ?? null));

section('4. the service');
$svc = new StraboSamplesService($db, $neodb);
$svc->setUserpkey($OWNER);
check('getSample: a list of links', ($svc->getSample('elink-b', $OWNER)['external_links'] ?? null) === $two);
check('getSample: an empty list when there are none', ($svc->getSample('elink-a', $OWNER)['external_links'] ?? null) === array());
$c = $svc->createSample(array('id' => 'elink-new', 'name' => 'L-new', 'external_links' => $two));
check('createSample takes links', !empty($c['ok']) && stored('elink-new') === $two && ($c['sample']['external_links'] ?? null) === $two, $c['error'] ?? null);
$c = $svc->createSample(array('id' => 'elink-new2', 'name' => 'L-bad', 'external_links' => array(array('name' => 'X', 'url' => 'javascript:alert(1)'))));
check('createSample refuses a bad link and makes no sample', empty($c['ok']) && $c['error'] === 'invalid_external_links'
	&& !$db->get_var_prepared("SELECT 1 FROM strabosamples.samples WHERE id = 'elink-new2' AND userpkey = $1", array($OWNER)), $c);
$u = $svc->updateSample('elink-new', $OWNER, array('external_links' => null));
check('updateSample with null removes them', !empty($u['ok']) && stored('elink-new') === null);

section('5. export and import');
list($code, $csv) = http('/samples_tabular_download.php?what=export&format=csv', $sOwner);
$x = readCsv($csv);
$h = $x['headers'];
check('the export has an external_links column after longitude', $code === 200 && array_slice($h, 8, 3) === array('longitude', 'external_links', 'linked_systems'), $h);
check('a sample\'s links in one cell', ($x['rows']['elink-b']['external_links'] ?? null) === "MagIC: $MAGIC; EarthChem: $EC", $x['rows']['elink-b']['external_links'] ?? null);
check('an empty cell for a sample without links', ($x['rows']['elink-a']['external_links'] ?? null) === '');
list($code, $tpl) = http('/samples_tabular_download.php?what=template&format=csv', $sOwner);
check('the template has the column too', $code === 200 && in_array('external_links', readCsv($tpl)['headers'], true), readCsv($tpl)['headers']);
list($code, $xlsx) = http('/samples_tabular_download.php?what=export', $sOwner);
$xp = tempnam(sys_get_temp_dir(), 'elink'); $tmpFiles[] = $xp; $xp .= '.xlsx'; file_put_contents($xp, $xlsx); $tmpFiles[] = $xp;
require_once 'PHPExcel.php'; require_once 'PHPExcel/IOFactory.php';
$wb = PHPExcel_IOFactory::load($xp);
$grid = $wb->getSheetByName('Data')->toArray(null, false, false, false);
$col = array_search('external_links', $grid[0]); $cell = null;
foreach ($grid as $line) { if ((string)$line[0] === 'elink-b') $cell = (string)$line[$col]; }
$instr = implode("\n", array_map(function ($l) { return (string)$l[0]; }, $wb->getSheetByName('Instructions')->toArray(null, false, false, false)));
check('the spreadsheet holds the same cell, and its Instructions explain the column', $cell === "MagIC: $MAGIC; EarthChem: $EC" && strpos($instr, 'external_links') !== false, $cell);
$wb->disconnectWorksheets();

$tab = new SampleTabularService($db, $neodb);
$tab->setUserpkey($OWNER);
foreach (array('csv' => csvFile($csv), 'xlsx' => $xp) as $kind => $path) {
	$parsed = $tab->parseUpload($path, 'export.' . $kind);
	$plan = $tab->plan($parsed, array());
	check("$kind: uploading the export unchanged changes nothing", !empty($parsed['ok']) && $plan['clean'] === true && $plan['counts']['update'] === 0 && $plan['counts']['create'] === 0 && $plan['counts']['noop'] === count($x['rows']), $plan['counts'] ?? $parsed);
}
$up = "strabo_internal_id,sample_id,external_links\n"
	. "elink-a,L-1,\"MagIC: $MAGIC\nGEOROC https://georoc.eu/s/9\"\n"            // adds two
	. "elink-b,L-2,EarthChem: $EC\n"                                               // drops MagIC
	. "elink-pub,L-3,\n"                                                           // clears
	. "elink-priv,L-5,\"MagIC: $MAGIC; EarthChem: $EC\"\n"                         // the same: no change
	. ",L-created,PANGAEA: https://doi.pangaea.de/10.1594/PANGAEA.1\n"            // new sample with a link
	. ",L-created-plain,\n";                                                       // new sample without
$parsed = $tab->parseUpload(csvFile($up), 'links.csv');
$plan = $tab->plan($parsed, array());
check('an upload with the column: three changed, one the same, two new', !empty($parsed['ok']) && $plan['clean'] === true && $plan['counts'] === array('create' => 2, 'update' => 3, 'noop' => 1), array($plan['counts'] ?? null, $plan['hard_errors'] ?? null));
$chg = array();
foreach ($plan['rows'] as $row) { if ($row['action'] === 'update') $chg[$row['id']] = $row['changes']; }
check('the review names the change in the column\'s own words', ($chg['elink-b'] ?? null) === array(array('column' => 'external_links', 'old' => "MagIC: $MAGIC; EarthChem: $EC", 'new' => "EarthChem: $EC")), $chg['elink-b'] ?? null);
$res = $tab->commit($plan);
check('it saves', !empty($res['ok']) && $res['created'] === 2 && $res['updated'] === 3, $res);
check('links added from two lines of one cell', stored('elink-a') === array(array('name' => 'MagIC', 'url' => $MAGIC), array('name' => 'GEOROC', 'url' => 'https://georoc.eu/s/9')), stored('elink-a'));
check('one link dropped', stored('elink-b') === array(array('name' => 'EarthChem', 'url' => $EC)), stored('elink-b'));
check('an empty cell cleared the links', stored('elink-pub') === null, stored('elink-pub'));
check('an unchanged cell left its sample alone', stored('elink-priv') === $two);
$newId = $db->get_var_prepared("SELECT id FROM strabosamples.samples WHERE name = 'L-created' AND userpkey = $1", array($OWNER));
$plainId = $db->get_var_prepared("SELECT id FROM strabosamples.samples WHERE name = 'L-created-plain' AND userpkey = $1", array($OWNER));
check('a new sample came with its link, another without', $newId && stored($newId) === array(array('name' => 'PANGAEA', 'url' => 'https://doi.pangaea.de/10.1594/PANGAEA.1')) && $plainId && stored($plainId) === null, array($newId, $plainId));
$parsed = $tab->parseUpload(csvFile("strabo_internal_id,sample_id,notes\nelink-a,L-1,new notes\n"), 'nolinks.csv');
$plan = $tab->plan($parsed, array()); $tab->commit($plan);
check('an upload without the column leaves the links alone', count(stored('elink-a')) === 2 && $db->get_var_prepared("SELECT notes FROM strabosamples.samples WHERE id = 'elink-a' AND userpkey = $1", array($OWNER)) === 'new notes');
foreach (array('see MagIC' => 'no_address', 'MagIC: javascript:alert(1)' => 'no_address', 'X: https://exa"mple.org/' => 'url_invalid') as $cellText => $why) {
	$parsed = $tab->parseUpload(csvFile("strabo_internal_id,sample_id,external_links\nelink-a,L-1,\"" . str_replace('"', '""', $cellText) . "\"\n,L-other,PetDB: https://example.org/1\n"), 'bad.csv');
	$plan = $tab->plan($parsed, array());
	$err = $plan['hard_errors'][0] ?? array();
	check("a cell that cannot be read stops the whole file: $cellText", $plan['clean'] === false && ($err['column'] ?? null) === 'external_links' && ($err['code'] ?? null) === 'invalid_external_links' && ($err['row'] ?? null) === 2
		&& ($err['message'] ?? '') === samples_external_links_reason_text($why) && empty($tab->commit($plan)['ok']), $plan['hard_errors']);
}
check('and nothing of those files was saved', count(stored('elink-a')) === 2 && !$db->get_var_prepared("SELECT 1 FROM strabosamples.samples WHERE name = 'L-other' AND userpkey = $1", array($OWNER)));
$parsed = $tab->parseUpload(csvFile("strabo_internal_id,sample_id,External Database\nelink-a,L-1,$MAGIC\n"), 'alias.csv');
check('a column headed "External Database" is read as the links column, not as a custom field', !empty($parsed['ok']) && $parsed['custom_headers'] === array() && isset($parsed['rows'][0]['values']['external_links']), $parsed['custom_headers'] ?? $parsed);

section('6. a sample whose id changes in StraboField keeps its links');
mk('elink-old', $OWNER, 'L-9', $two);
mk('elink-newid', $OWNER, 'L-9');
mk('elink-old2', $OWNER, 'L-10', $two);
mk('elink-newid2', $OWNER, 'L-10', array(array('name' => 'Own', 'url' => 'https://example.org/own')));
$svc->adoptFieldSample('elink-old', 'elink-newid', $OWNER);
$svc->adoptFieldSample('elink-old2', 'elink-newid2', $OWNER);
check('the new row takes the old row\'s links', stored('elink-newid') === $two, stored('elink-newid'));
check('a new row with links of its own keeps them', stored('elink-newid2') === array(array('name' => 'Own', 'url' => 'https://example.org/own')), stored('elink-newid2'));

} catch (\Throwable $e) {
	$fail++;
	echo "\n  FAIL  the test stopped: " . $e->getMessage() . ' at line ' . $e->getLine() . "\n";
}

cleanup();
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
