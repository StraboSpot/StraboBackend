<?php
/**
 * File: includes/sesar/SesarAccess.php
 * Description: Access gate and configuration for the StraboSamples IGSN
 *              (SESAR) integration (docs/StraboSamples_IGSN_Feature_Request/
 *              IGSN_Design_Decisions.md D10).
 *
 *              canUse() is the ONE gate. Every surface checks it: the IGSN
 *              page, the My Samples button, the Sample Overview actions and
 *              every endpoint (server-side refusal, not just hidden buttons).
 *              Public since 10-26: any logged-in user. SESAR itself still
 *              approves each account's API access by hand (Sean, 10-26), so a
 *              new user's first stop is the in-app access request.
 *              Rollback = return to the pilot list in canUse() (one line).
 *
 *              Configuration comes from includes/config.inc.php globals:
 *                $sesar_env                  'sandbox' | 'production'
 *                $sesar_orcid_client_id      ORCID Public API client (web only)
 *                $sesar_orcid_client_secret
 *                $sesar_orcid_sandbox_client_id      the same, registered at sandbox.orcid.org:
 *                $sesar_orcid_sandbox_client_secret  used when $sesar_env is 'sandbox' (dev only)
 *                $sesar_token_key            base64 32-byte secretbox key
 *                $sesar_dev_paste_code       true on DEV only: ORCID refuses a
 *                                            localhost redirect, so dev pastes
 *                                            the ?code= from the prod callback URL
 *              A missing or unknown $sesar_env means 'sandbox', so a config
 *              slip can never register real IGSNs.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class SesarAccess
{
	/** Pilot testers (D10): Jason, Claire (7217). Since the public launch only the sandbox cleanup's tester list. */
	const PILOT_USERPKEYS = array(3, 7217);

	/** ORCID redirect URI registered on the web ORCID client (exact match required by ORCID). */
	const ORCID_REDIRECT_URI = 'https://strabospot.org/sesar_orcid_callback.php';

	/** SESAR JWT connection claim for the web (the Field app uses 'strabospot'; D1). */
	const CONNECTION_NAME = 'strabospot-web';

	const API_BASES = array(
		'sandbox'    => 'https://api-sandbox.geosamples.org/api/',
		'production' => 'https://api.geosamples.org/api/',
	);

	const APP_BASES = array(
		'sandbox'    => 'https://app-sandbox.geosamples.org/',
		'production' => 'https://app.geosamples.org/',
	);

	/**
	 * Each SESAR signs people in at its own ORCID (seen 12-17: the sandbox moved to ORCID's
	 * test site, where people have other accounts and other iDs). A token of the other ORCID
	 * is refused with the same answer as "no account".
	 */
	const ORCID_BASES = array(
		'sandbox'    => 'https://sandbox.orcid.org',
		'production' => 'https://orcid.org',
	);

	/** Test hook: tests pin the environment without touching config.inc.php. */
	private static $envOverride = null;

	public static function canUse($userpkey)
	{
		return (int)$userpkey > 0;   // any logged-in user (public launch 10-26)
	}

	public static function environment()
	{
		if (self::$envOverride !== null) return self::$envOverride;
		$env = isset($GLOBALS['sesar_env']) ? $GLOBALS['sesar_env'] : 'sandbox';
		return $env === 'production' ? 'production' : 'sandbox';
	}

	public static function setEnvironmentForTests($env)
	{
		self::$envOverride = ($env === null) ? null : ($env === 'production' ? 'production' : 'sandbox');
	}

	public static function apiBase($env = null)
	{
		return self::API_BASES[$env === null ? self::environment() : $env];
	}

	public static function appBase($env = null)
	{
		return self::APP_BASES[$env === null ? self::environment() : $env];
	}

	/** Public SESAR landing page for an IGSN ("10.58052/IEJMA0001"). */
	public static function landingUrl($igsn, $env = null)
	{
		return self::appBase($env) . 'sample/igsn/' . $igsn;
	}

	/** ORCID site of this SESAR, no trailing slash; also the issuer of its id_tokens. */
	public static function orcidBase($env = null)
	{
		return self::ORCID_BASES[$env === null ? self::environment() : $env];
	}

	public static function orcidClientId()
	{
		$k = self::environment() === 'production' ? 'sesar_orcid_client_id' : 'sesar_orcid_sandbox_client_id';
		return isset($GLOBALS[$k]) ? (string)$GLOBALS[$k] : '';
	}

	public static function orcidClientSecret()
	{
		$k = self::environment() === 'production' ? 'sesar_orcid_client_secret' : 'sesar_orcid_sandbox_client_secret';
		return isset($GLOBALS[$k]) ? (string)$GLOBALS[$k] : '';
	}

	/** Raw 32-byte key, or null when unset / malformed (callers refuse to store tokens). */
	public static function tokenKey()
	{
		if (!isset($GLOBALS['sesar_token_key'])) return null;
		$raw = base64_decode((string)$GLOBALS['sesar_token_key'], true);
		return ($raw !== false && strlen($raw) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) ? $raw : null;
	}

	/** Dev-only "paste the ORCID code" box (never set on prod). */
	public static function devCodePaste()
	{
		return isset($GLOBALS['sesar_dev_paste_code']) && $GLOBALS['sesar_dev_paste_code'] === true;
	}

	/** True when everything the connect flow needs is configured. */
	public static function isConfigured()
	{
		return self::orcidClientId() !== '' && self::orcidClientSecret() !== '' && self::tokenKey() !== null;
	}
}
