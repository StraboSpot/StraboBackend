<?php
/** The old StraboField ORCID page is retired: docker exec strabo-php php /srv/app/www/tests/security/orcid_retired_test.php */
$bad = 0; function t($ok, $w) { global $bad; if (!$ok) $bad++; echo ($ok ? '  PASS  ' : '  FAIL  ') . "$w\n"; }
$creds = base64_encode('someone@test.strabospot.org:Secret-Word-77'); $code = 'CODE77"><script>alert(1)</script>';
foreach (array('/orcid_callback', '/orcid_callback.php', '/orcid_callback?creds=' . urlencode($creds) . '&code=' . urlencode($code)) as $u) {
	$r = shell_exec('curl -si -m 20 ' . escapeshellarg('http://localhost' . $u));
	t(strpos($r, '410 Gone') !== false && strpos($r, 'Please Update StraboField') !== false, substr($u, 0, 30) . ' says to update the app');
	t(strpos($r, 'CODE77') === false && strpos($r, $creds) === false && strpos($r, 'Warning') === false, substr($u, 0, 30) . ' repeats nothing of the request');
}
foreach (array('/my_samples' => array(200, 302), '/help_igsn' => array(200), '/includes/images/strabo_front_page_banner.jpg' => array(200)) as $u => $ok)
	t(in_array((int)shell_exec('curl -s -o /dev/null -m 20 -w "%{http_code}" ' . escapeshellarg('http://localhost' . $u)), $ok, true), "$u is there");
$src = file_get_contents('/srv/app/www/orcid_callback.php');
t(!preg_match('/client_secret|\$_(GET|POST|REQUEST)|exec\(/', $src), 'no secret, no input and no command in the page');
t(is_file('/srv/app/www/sesar_orcid_callback.php') && (int)shell_exec('curl -s -o /dev/null -w "%{http_code}" "http://localhost/sesar_orcid_callback.php?code=a&state=b"') !== 410, "the website's own ORCID page is untouched");
echo $bad ? "$bad FAILED\n" : "ALL PASSED\n"; exit($bad ? 1 : 0);
