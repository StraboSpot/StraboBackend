<?php
/**
 * File: SignInLimit.php
 * Description: Slows down password guessing, for every door that checks a password.
 *
 *              One account from one address: after 10 different wrong passwords
 *              within 15 minutes, wait. One address over all accounts: 100 (a
 *              field camp shares one address, and students mistype).
 *              - Only DIFFERENT wrong passwords count: an app that keeps sending
 *                an old saved password does not shut its owner out.
 *              - The account itself is never locked, so nobody can lock out a
 *                colleague. Exception: /db/ (extauth.php). Apache does not tell it
 *                who is asking, so it counts per account, 30 different passwords.
 *              - While waiting, even the right password is answered like a wrong
 *                one: the doors keep their old answers, which the apps know.
 *
 *              Use:  $password = SignInLimit::gate($db, $email, $password);
 *                    ... check $password as always ...
 *                    SignInLimit::right($db);  or  SignInLimit::wrong($db);
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class SignInLimit {

	const MINUTES     = 15;
	const PER_ACCOUNT = 10;
	const PER_ADDRESS = 100;
	const PER_ACCOUNT_NO_ADDRESS = 30;
	const NO_ADDRESS  = 'db';

	private static $address, $account, $guess, $seen = 0, $wait = 0;

	/** The password to check: the one given, or, while the caller has to wait, one that cannot be right. */
	public static function gate($db, $account, $password, $address = null) {
		$password = is_string($password) ? $password : '';
		self::$address = $address ?? self::address($_SERVER);
		self::$account = substr(self::keyed(strtolower(trim((string)$account))), 0, 32);
		self::$guess = substr(self::keyed(self::$account . "\0" . $password), 0, 4);
		self::$wait = 0;
		$perAccount = self::$address === self::NO_ADDRESS ? self::PER_ACCOUNT_NO_ADDRESS : self::PER_ACCOUNT;

		// Each different guess counts once, at its latest time. The wait ends when
		// fewer than the limit are left within the window.
		$row = $db->get_row_prepared(
			"WITH g AS (
				SELECT account, guess, max(at) AS at FROM sign_in_failures
				 WHERE address = $1 AND at > now() - $3 * interval '1 minute' GROUP BY account, guess
			 )
			 SELECT (SELECT count(*) FROM g WHERE account = $2) AS mine, (SELECT count(*) FROM g) AS everyone,
			        (SELECT ceil(extract(epoch FROM at + $3 * interval '1 minute' - now()) / 60) FROM g WHERE account = $2 ORDER BY at DESC OFFSET $4 LIMIT 1) AS wait_mine,
			        (SELECT ceil(extract(epoch FROM at + $3 * interval '1 minute' - now()) / 60) FROM g ORDER BY at DESC OFFSET $5 LIMIT 1) AS wait_everyone",
			array(self::$address, self::$account, self::MINUTES, $perAccount - 1, self::PER_ADDRESS - 1));
		if (!$row) return $password;   // no table: sign-in works as before
		self::$seen = (int)$row->mine;
		self::$wait = (int)$row->wait_mine;
		if (self::$address !== self::NO_ADDRESS) self::$wait = max(self::$wait, (int)$row->wait_everyone);
		return self::$wait > 0 ? bin2hex(random_bytes(24)) : $password;
	}

	/** The password was wrong. */
	public static function wrong($db) {
		if (self::$account === null || self::$wait > 0) return;
		$db->prepare_query("DELETE FROM sign_in_failures WHERE at < now() - interval '1 day'", array());
		$db->prepare_query("INSERT INTO sign_in_failures (address, account, guess) VALUES ($1, $2, $3)", array(self::$address, self::$account, self::$guess));
	}

	/** The password was right: this account's wrong ones from here are forgotten. */
	public static function right($db) {
		if (self::$account === null || self::$seen === 0 || self::$wait > 0) return;
		$db->prepare_query("DELETE FROM sign_in_failures WHERE address = $1 AND account = $2", array(self::$address, self::$account));
	}

	/** A sentence for the web pages while the caller has to wait, else ''. */
	public static function message() {
		if (self::$wait <= 0) return '';
		return 'Too many wrong passwords. Please try again in ' . self::$wait . ' minute' . (self::$wait === 1 ? '' : 's') . '. If you have forgotten your password, you can reset it.';
	}

	/**
	 * Who is asking. On production every request comes through the front server,
	 * which adds the visitor's address at the END of X-Forwarded-For; what stands
	 * before it was sent by the visitor and proves nothing. The header counts only
	 * when the direct caller is a machine of our own (a private address).
	 */
	public static function address($server) {
		$ip = trim((string)($server['REMOTE_ADDR'] ?? ''));
		$given = trim((string)($server['HTTP_X_FORWARDED_FOR'] ?? ''));
		if ($given !== '' && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			$parts = explode(',', $given);
			$last = trim(end($parts));
			if (filter_var($last, FILTER_VALIDATE_IP)) $ip = $last;
		}
		// One IPv6 connection owns a whole /64
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) $ip = bin2hex(substr(inet_pton($ip), 0, 8)) . '/64';
		return $ip === '' ? 'unknown' : $ip;
	}

	private static function keyed($text) {
		return hash_hmac('sha256', 'sign-in-limit:' . $text, defined('JWT_SECRET') ? JWT_SECRET : 'strabospot');
	}
}
