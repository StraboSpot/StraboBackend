<?php
/**
 * File: PasswordReset.php
 * Description: The link in a "Forgot password" email. Each request makes its own
 *              random token, good for 24 hours and for one new password. Before
 *              2026-12-31 the link held users.hash, which never changes: every
 *              old reset (and confirmation) email stayed a key to the account.
 *
 *              Table password_resets (sql/one_time_links.sql) keeps the SHA-256
 *              of the token only. A new password uses up every open link of the
 *              account.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class PasswordReset {

	const HOURS = 24;

	/** A new token for this account, or null when it cannot be stored. */
	public static function create($db, $userpkey) {
		$token = bin2hex(random_bytes(24));
		$db->prepare_query("DELETE FROM password_resets WHERE expires_at < now() - interval '7 days'", array());
		$stored = $db->get_var_prepared(
			"WITH i AS (INSERT INTO password_resets (token_hash, user_pkey, expires_at)
			 VALUES ($1, $2, now() + $3 * interval '1 hour') RETURNING user_pkey) SELECT user_pkey FROM i",
			array(hash('sha256', $token), (int)$userpkey, self::HOURS));
		return (int)$stored === (int)$userpkey ? $token : null;
	}

	/** The account a token may still change, or null. Does not use it up. */
	public static function account($db, $token) {
		if (!self::shape($token)) return null;
		$pkey = $db->get_var_prepared(
			"SELECT user_pkey FROM password_resets WHERE token_hash = $1 AND used_at IS NULL AND expires_at > now()",
			array(hash('sha256', $token)));
		return ($pkey === null || $pkey === '') ? null : (int)$pkey;
	}

	/** Set the password and use up the token, in one statement. False when the token no longer counts. */
	public static function setPassword($db, $token, $password) {
		if (!self::shape($token)) return false;
		$pkey = $db->get_var_prepared(
			"WITH t AS (
				UPDATE password_resets SET used_at = now()
				 WHERE token_hash = $1 AND used_at IS NULL AND expires_at > now()
				 RETURNING user_pkey
			 )
			 UPDATE users u SET password = crypt($2, gen_salt('md5')) FROM t WHERE u.pkey = t.user_pkey RETURNING u.pkey",
			array(hash('sha256', $token), (string)$password));
		if ($pkey === null || $pkey === '') return false;
		$db->prepare_query("UPDATE password_resets SET used_at = now() WHERE user_pkey = $1 AND used_at IS NULL", array((int)$pkey));
		return true;
	}

	private static function shape($token) {
		return is_string($token) && preg_match('/^[0-9a-f]{48}$/D', $token) === 1;
	}
}
