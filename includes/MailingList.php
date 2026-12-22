<?php
/**
 * File: MailingList.php
 * Description: Adds people to, and removes them from, the StraboSpot mailing list (MailChimp).
 *              Names and email addresses are typed by the public, so nothing of theirs may reach
 *              the shell unquoted: every argument goes through escapeshellarg, the body through
 *              json_encode and the address in the URL through rawurlencode.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

class MailingList
{
	const MEMBERS = 'https://us8.api.mailchimp.com/3.0/lists/693e23d78d/members';

	/** The command that adds a person, null when the text cannot be sent. */
	public static function addCommand($key, $email, $firstname, $lastname)
	{
		$body = json_encode(array(
			'email_address' => (string)$email,
			'email_type' => 'html',
			'status' => 'subscribed',
			'merge_fields' => array(
				'FNAME' => (string)$firstname,
				'LNAME' => (string)$lastname,
				'BIRTHDAY' => '',
				'ADDRESS' => array('addr1' => '', 'city' => '', 'state' => '', 'zip' => ''),
			),
		));
		if ($body === false) return null;
		// --data-raw: a body can never be read as "@file".
		return self::command('POST', self::MEMBERS . '?skip_merge_validation=false', $key, ' --data-raw ' . escapeshellarg($body));
	}

	/** The command that removes an address. */
	public static function removeCommand($key, $email)
	{
		return self::command('DELETE', self::MEMBERS . '/' . rawurlencode((string)$email), $key, '');
	}

	public static function add($key, $email, $firstname, $lastname)
	{
		self::run(self::addCommand($key, $email, $firstname, $lastname));
	}

	public static function remove($key, $email)
	{
		self::run(self::removeCommand($key, $email));
	}

	private static function command($method, $url, $key, $more)
	{
		return 'curl -X ' . $method . ' ' . escapeshellarg($url) . ' --user ' . escapeshellarg('key:' . $key) . $more;
	}

	/** In the background: the page does not wait for MailChimp. */
	private static function run($command)
	{
		if ($command !== null) exec($command . ' > /dev/null 2>&1 &');
	}
}
