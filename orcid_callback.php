<?php
/**
 * File: orcid_callback.php
 * Description: Retired 2026-12-31. StraboField up to 2.31.8 signed in at ORCID
 *              through this page to register IGSNs from the app. IGSNs are made on
 *              the website now (sesar_orcid_callback.php, a different ORCID client),
 *              and StraboField 2.32.0 dropped the sign-in. Old apps still land here,
 *              with the person's sign-in details in the address: nothing of the
 *              request is read, and the address is cleared from the browser.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

http_response_code(410);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex">
	<title>Please Update StraboField</title>
	<script>history.replaceState(null, '', '/orcid_callback');</script>
	<style>
		body { margin:0; padding:50px 20px; text-align:center; font-family:Arial, Helvetica, sans-serif; color:#333; }
		img { width:400px; max-width:100%; }
		h1 { font-size:1.6em; margin:40px 0 20px; }
		p { font-size:1.2em; line-height:1.5; max-width:600px; margin:0 auto 20px; }
	</style>
</head>
<body>
	<img src="/includes/images/strabo_front_page_banner.jpg" alt="StraboSpot">
	<h1>Please Update StraboField</h1>
	<p>This version of StraboField can no longer sign in to ORCID. IGSNs are now made on the StraboSpot website, so the app does not need it.</p>
	<p>Update StraboField from the App Store or Google Play, upload your project, then register your samples at <a href="/my_samples">My Samples</a>.</p>
	<p><a href="/help_igsn">How to get an IGSN</a></p>
</body>
</html>
