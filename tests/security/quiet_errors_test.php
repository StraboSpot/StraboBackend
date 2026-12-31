<?php
/**
 * File: quiet_errors_test.php
 * Description: A failing query or a crash never shows its own message to a visitor.
 *              Writes one small page with a random name in the web root, asks for it
 *              over HTTP, and removes that one file again.
 *              Run: docker exec -w /srv/app/www strabo-php php tests/security/quiet_errors_test.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = dirname(__DIR__, 2);
$name = 'zz_quiet_errors_' . bin2hex(random_bytes(8)) . '.php';
$page = $root . '/' . $name;
register_shutdown_function(function () use ($page) { if (is_file($page)) unlink($page); });
file_put_contents($page, <<<'P'
<?php
require 'includes/config.inc.php'; require 'db.php'; require 'neodb.php';
$c = $_GET['c'] ?? '';
if ($c === 'json' || $c === 'jsonquery') header('Content-Type: application/json');
if ($c === 'half') { echo 'first half'; flush(); }
if ($c === 'halfjson') { header('Content-Type: application/json'); echo '{"a":1'; flush(); }
if ($c === 'query' || $c === 'jsonquery') { $db->query("select * from qe_secret_table"); echo $c === 'query' ? 'page goes on' : '{"ok":true}'; exit; }
if ($c === 'prepared') { $db->get_var_prepared("select qe_secret_column from users where pkey = $1", array(1)); echo 'page goes on'; exit; }
if ($c === 'cypher') { $neodb->query("match (qe_secret_node return 1"); exit; }
if ($c === 'fine') { echo 'all is well'; exit; }
throw new Exception('qe_secret_message');
P);
$pass = 0; $fail = 0;
function check($what, $ok, $more = '') { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok ? '' : '  ' . substr($more, 0, 200)) . PHP_EOL; }
function ask($path) {
	$ch = curl_init('http://localhost' . $path);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30));
	$b = (string)curl_exec($ch);
	return array(curl_getinfo($ch, CURLINFO_HTTP_CODE), $b, (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
}
$leak = '/qe_secret|Stack trace|Fatal error|Warning:|syntax error|\/srv\/app|LINE 1/i';
foreach (array('query', 'jsonquery', 'prepared', 'cypher', 'json', 'html', 'half', 'halfjson') as $c) {
	list($code, $b, $type) = ask("/$name?c=$c");
	check("$c: nothing of the error is shown", !preg_match($leak, $b), $b);
	if ($c === 'query' || $c === 'prepared') check("$c: the page goes on", $code === 200 && trim($b) === 'page goes on', "$code $b");
	if ($c === 'jsonquery') check("$c: the answer is clean JSON", $code === 200 && json_decode($b, true) === array('ok' => true), "$code $b");
	if ($c === 'json') check("$c: 500 with a JSON message", $code === 500 && isset(json_decode($b, true)['Error']), "$code $b");
	if ($c === 'html' || $c === 'cypher') check("$c: 500 with a plain page", $code === 500 && strpos($b, 'Something went wrong on our side') !== false && stripos($type, 'text/html') === 0, "$code $type $b");
	if ($c === 'half') check("$c: a page already started ends with a sentence", strpos($b, 'first half') === 0 && strpos($b, 'Something went wrong') !== false, $b);
	if ($c === 'halfjson') check("$c: nothing is added to an answer already started", $b === '{"a":1', $b);
}
list($code, $b) = ask("/$name?c=fine");
check('a page without errors is unchanged', $code === 200 && $b === 'all is well', "$code $b");
echo "$pass passed, $fail failed" . PHP_EOL;
exit($fail ? 1 : 0);
