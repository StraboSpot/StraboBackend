<?php
/**
 * File: includes/WebLoginToken.php
 * Description: One-time web sign-in links for the mobile app (2026-11-30).
 *
 *   The app holds the user's login but cannot hand it to the system browser.
 *   It asks POST /db/webLoginToken for a token and opens
 *   /auto_login?token=<token>&next=<page>; auto_login.php signs the browser in
 *   and sends it on to the page without the token.
 *
 *   A token is 32 random bytes (43 characters), works once, and runs out
 *   TTL seconds after it was made. The table (sql/web_login_tokens.sql) keeps
 *   only a hash of it.
 *
 *   The web site keeps the login in the session for the pages that call the
 *   API from the browser ($_SESSION['credentials']), so a token carries the
 *   login the app used: encrypted with a key made from the token, which the
 *   server does not keep, and removed when the token is used or runs out.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class WebLoginToken
{
	/** Seconds a token can be used after it was made. */
	const TTL = 60;
	/** Tokens one account may ask for in any one minute. */
	const MAX_PER_MINUTE = 10;

	const TOO_MANY = 'too_many';
	const NOT_SET_UP = 'not_set_up';
	const NO_ACCOUNT = 'no_account';

	public static function wellFormed($token)
	{
		return is_string($token) && preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1;
	}

	private static function raw($token)
	{
		$raw = base64_decode(strtr($token, '-_', '+/') . '=', true);
		return (is_string($raw) && strlen($raw) === 32) ? $raw : null;
	}

	private static function lookup($raw)
	{
		return hash('sha256', "strabo-web-login-lookup-v1\n" . $raw);
	}

	private static function key($raw)
	{
		return sodium_crypto_generichash("strabo-web-login-key-v1\n" . $raw, '', SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
	}

	/**
	 * Make a token for an account.
	 *
	 * @param object $db        PostgreSQL connection
	 * @param int    $userpkey  the account the API call was authenticated as
	 * @param string $password  the password part of the app's login, kept for the web session
	 * @param string $ip        the caller's address (for the record only)
	 * @return array|string  ['token' => ..., 'expires_in' => seconds], or one of the error constants
	 */
	public static function mint($db, $userpkey, $password, $ip = '')
	{
		$userpkey = (int)$userpkey;
		if ($userpkey <= 0 || !is_string($password) || $password === '') return self::NO_ACCOUNT;

		$ok = $db->get_var_prepared("SELECT count(*) FROM users WHERE pkey = $1 AND active = TRUE AND deleted = FALSE", array($userpkey));
		if ((int)$ok !== 1) return self::NO_ACCOUNT;

		// Housekeeping: a token that ran out gives up its sealed login at once and its row after ten minutes.
		if ($db->prepare_query("UPDATE web_login_tokens SET sealed = NULL WHERE sealed IS NOT NULL AND expires_at < now()", array()) === false) {
			return self::NOT_SET_UP;
		}
		$db->prepare_query("DELETE FROM web_login_tokens WHERE expires_at < now() - interval '10 minutes'", array());

		$recent = $db->get_var_prepared("SELECT count(*) FROM web_login_tokens WHERE user_pkey = $1 AND created_at > now() - interval '1 minute'", array($userpkey));
		if ((int)$recent >= self::MAX_PER_MINUTE) return self::TOO_MANY;

		$raw = random_bytes(32);
		$token = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
		$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		$sealed = base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($password, 'user:' . $userpkey, $nonce, self::key($raw)));

		$made = $db->prepare_query(
			"INSERT INTO web_login_tokens (token_hash, user_pkey, sealed, expires_at, created_ip) VALUES ($1, $2, $3, now() + ($4 || ' seconds')::interval, $5)",
			array(self::lookup($raw), $userpkey, $sealed, (string)self::TTL, substr((string)$ip, 0, 64))
		);
		if ($made !== 1) return self::NOT_SET_UP;

		return array('token' => $token, 'expires_in' => self::TTL);
	}

	/**
	 * Use a token up. Only the first call for a token that has not run out gets the account.
	 *
	 * @return array|null  ['userpkey' => int, 'password' => string], or null (unknown, used, run out, account gone)
	 */
	public static function redeem($db, $token, $ip = '')
	{
		if (!self::wellFormed($token)) return null;
		$raw = self::raw($token);
		if ($raw === null) return null;

		// One statement: the row lock makes a second request for the same token wait, then find it used.
		$row = $db->get_row_prepared(
			"WITH t AS (
				SELECT pkey, user_pkey, sealed FROM web_login_tokens
				WHERE token_hash = $1 AND used_at IS NULL AND expires_at > now()
				FOR UPDATE
			)
			UPDATE web_login_tokens w SET used_at = now(), used_ip = $2, sealed = NULL
			FROM t WHERE w.pkey = t.pkey
			RETURNING t.user_pkey AS user_pkey, t.sealed AS sealed",
			array(self::lookup($raw), substr((string)$ip, 0, 64))
		);
		if (!$row || !isset($row->sealed) || $row->sealed === null) return null;

		$userpkey = (int)$row->user_pkey;
		$box = base64_decode((string)$row->sealed, true);
		$n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		if (!is_string($box) || strlen($box) <= $n) return null;
		$password = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($box, $n), 'user:' . $userpkey, substr($box, 0, $n), self::key($raw));
		if (!is_string($password) || $password === '') return null;

		return array('userpkey' => $userpkey, 'password' => $password);
	}
}
