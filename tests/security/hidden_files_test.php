<?php
/** Hidden work files and debug logs are not served; ordinary pages still are.
 *  docker exec strabo-php php /srv/app/www/tests/security/hidden_files_test.php */
$bad = 0; $base = getenv('BASE') ?: 'http://localhost';
foreach (array('/.git' => 403, '/.git/' => 403, '/.git/config' => 403, '/.git/HEAD' => 403, '/.gitignore' => 403, '/.DS_Store' => 403, '/.claude/' => 403, '/.env' => 403,
	'/log.txt' => 403, '/fullsearch/log.txt' => 403, '/geotiff/upload/log.txt' => 403, '/microdb/uploadLog.txt' => 403, '/jwtmicrodb/uploadLog.txt' => 403,
	'/' => 200, '/login' => 200, '/help' => 200, '/strabosearch/' => 200, '/my_field_data' => 302, '/db/myProjects' => 401, '/jwtdb/myProjects' => 401) as $u => $want) {
	$got = (int)shell_exec('curl -s -o /dev/null -m 30 -w "%{http_code}" ' . escapeshellarg($base . $u));
	if ($got !== $want) $bad++;
	echo ($got === $want ? '  PASS  ' : '  FAIL  ') . "$u $got" . ($got === $want ? '' : ", expected $want") . "\n";
}
echo $bad ? "$bad FAILED\n" : "ALL PASSED\n"; exit($bad ? 1 : 0);
