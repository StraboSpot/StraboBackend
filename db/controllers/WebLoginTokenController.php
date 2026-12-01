<?php
/**
 * File: WebLoginTokenController.php
 * Description: One-time web sign-in links for the mobile app (includes/WebLoginToken.php).
 *
 *   POST /db/webLoginToken      (the app's usual Basic login; no body)
 *   200 {"token": "<43 characters>", "expires_in": 60}
 *
 * The app then opens, in the system browser,
 *   https://strabospot.org/auto_login?token=<token>&next=<path on this site, URL-encoded>
 * for example next=/samples/123/456. The browser is signed in as the account
 * and sent on to the page; the token works once and for expires_in seconds.
 * When it is used up, run out or wrong, the user gets the login page and
 * then the page.
 *
 * Open the link straight away and nowhere else: whatever fetches it first
 * uses it up. Ask for a new token for every link.
 *
 *   400  the call did not come with a Basic login (/jwtdb/ cannot make one)
 *   429  more than ten tokens for the account within a minute
 *   503  not set up on this server (sql/web_login_tokens.sql)
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once(__DIR__ . '/../../includes/WebLoginToken.php');

class WebLoginTokenController extends MyController
{
	/** The password part of the Basic login, whole (a password may hold a colon). */
	private function basicPassword() {
		$h = isset($_SERVER['HTTP_AUTHORIZATION']) ? (string)$_SERVER['HTTP_AUTHORIZATION'] : '';
		if (stripos($h, 'Basic ') !== 0) return null;
		$pair = base64_decode(trim(substr($h, 6)), true);
		if (!is_string($pair) || strpos($pair, ':') === false) return null;
		$parts = explode(':', $pair, 2);
		return $parts[1] === '' ? null : $parts[1];
	}

	public function getAction($request) {
		header("Method Not Allowed", true, 405);
		return ["Error" => "Ask for a token with POST."];
	}

	public function postAction($request) {
		header('Cache-Control: no-store');

		$password = $this->basicPassword();
		if ($password === null) {
			header("Bad Request", true, 400);
			return ["Error" => "A web sign-in token needs the account's Basic login."];
		}

		$made = WebLoginToken::mint($this->strabo->db, (int)$this->strabo->userpkey, $password, (string)($_SERVER['REMOTE_ADDR'] ?? ''));

		if ($made === WebLoginToken::TOO_MANY) {
			header("Too Many Requests", true, 429);
			header('Retry-After: 60');
			return ["Error" => "Too many sign-in tokens were asked for. Try again in a minute."];
		}
		if ($made === WebLoginToken::NO_ACCOUNT) {
			return $this->forbidden("This account cannot sign in.");
		}
		if (!is_array($made)) {
			header("Service Unavailable", true, 503);
			return ["Error" => "Web sign-in tokens are not set up on this server."];
		}
		return $made;
	}
}
