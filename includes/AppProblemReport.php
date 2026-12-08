<?php
/**
 * File: includes/AppProblemReport.php
 * Description: Problem reports sent from the mobile app (2026-12-08):
 *              POST /db/problemReport (db/controllers/ProblemReportController.php).
 *
 *              A report is kept in app_problem_reports (sql/app_problem_reports.sql)
 *              and mailed to $app_problem_report_to (includes/config.inc.php;
 *              when that is not set the report is kept and nothing is mailed).
 *              The mail answers to the person who wrote the report, and carries
 *              the app's log as an attached text file.
 *
 *              A report is kept once: the app gives each report an id of its
 *              own and may send it again when the answer was lost on the way.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/StraboMail.php';

class AppProblemReport
{
	const MAX_MESSAGE = 10000;    // characters of the person's own words
	const MAX_LOG     = 300000;   // characters of the app's log kept (its end: the newest lines)
	const PER_HOUR    = 20;       // reports one account may send in an hour

	const TOO_MANY   = 'too_many';
	const NOT_SET_UP = 'not_set_up';
	const NO_ACCOUNT = 'no_account';

	/** A short text value of the report: trimmed, one line, cut to $max. '' when not a string or number. */
	private static function short($v, $max)
	{
		if (!is_string($v) && !is_int($v) && !is_float($v)) return '';
		$s = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v) ?? '');
		return mb_substr($s, 0, $max);
	}

	/**
	 * What a report body holds, checked.
	 *
	 * @param array $in  the request's JSON body
	 * @return array|string  the report's values, or a sentence saying what is wrong
	 */
	public static function read(array $in)
	{
		$message = isset($in['message']) && is_string($in['message']) ? trim(str_replace("\0", '', $in['message'])) : '';
		if ($message === '') return 'A report needs a message.';
		if (mb_strlen($message) > self::MAX_MESSAGE) return 'The message is too long (at most ' . self::MAX_MESSAGE . ' characters).';

		$id = isset($in['id']) && is_string($in['id']) ? $in['id'] : '';
		if (!preg_match('/^[A-Za-z0-9-]{8,64}$/', $id)) return 'A report needs an id of its own (8 to 64 letters, digits or hyphens).';

		$log = null;
		if (isset($in['log']) && is_string($in['log']) && $in['log'] !== '') {
			$log = str_replace("\0", '', $in['log']);
			// The end of a log holds the newest lines.
			if (mb_strlen($log) > self::MAX_LOG) $log = mb_substr($log, -self::MAX_LOG);
		}

		return array(
			'id'          => $id,
			'message'     => $message,
			'app'         => self::short($in['app'] ?? '', 60),
			'app_version' => self::short($in['app_version'] ?? '', 60),
			'platform'    => self::short($in['platform'] ?? '', 30),
			'device'      => self::short($in['device'] ?? '', 120),
			'os_version'  => self::short($in['os_version'] ?? '', 60),
			'log'         => $log,
		);
	}

	/** Where reports are mailed ($app_problem_report_to in config.inc.php), or '' when nowhere. */
	public static function recipient()
	{
		$to = isset($GLOBALS['app_problem_report_to']) ? trim((string)$GLOBALS['app_problem_report_to']) : '';
		return filter_var($to, FILTER_VALIDATE_EMAIL) ? $to : '';
	}

	/**
	 * Keep a report and mail it.
	 *
	 * @param object $db        PostgreSQL connection
	 * @param int    $userpkey  the signed-in account
	 * @param array  $r         from read()
	 * @param string $ip
	 * @return array|string  ['report' => number, 'again' => bool], or TOO_MANY | NOT_SET_UP | NO_ACCOUNT
	 */
	public static function keep($db, $userpkey, array $r, $ip = '')
	{
		$userpkey = (int)$userpkey;
		$user = $db->get_row_prepared("SELECT email, firstname, lastname FROM users WHERE pkey = $1 AND active = TRUE AND deleted = FALSE", array($userpkey));
		if (!$user) return self::NO_ACCOUNT;

		// (A count always answers with a number: no answer means the table is not there.)
		$recent = $db->get_var_prepared("SELECT count(*) FROM app_problem_reports WHERE user_pkey = $1 AND created_at > now() - interval '1 hour'", array($userpkey));
		if ($recent === null || $recent === false) return self::NOT_SET_UP;

		// The same report again (the app did not get the first answer): kept once, mailed once.
		$have = $db->get_var_prepared("SELECT pkey FROM app_problem_reports WHERE user_pkey = $1 AND client_id = $2", array($userpkey, $r['id']));
		if ($have) return array('report' => (int)$have, 'again' => true);

		if ((int)$recent >= self::PER_HOUR) return self::TOO_MANY;

		$name = trim(((string)$user->firstname) . ' ' . ((string)$user->lastname));
		// (WITH ... SELECT: the database class gives back rows only for a statement that does not start with INSERT.)
		$pkey = $db->get_var_prepared(
			"WITH made AS (
				INSERT INTO app_problem_reports (user_pkey, client_id, email, name, message, app, app_version, platform, device, os_version, app_log, created_ip)
				VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12)
				ON CONFLICT (user_pkey, client_id) DO NOTHING
				RETURNING pkey
			 ) SELECT pkey FROM made",
			array($userpkey, $r['id'], (string)$user->email, $name, $r['message'], $r['app'], $r['app_version'], $r['platform'], $r['device'], $r['os_version'], $r['log'], substr((string)$ip, 0, 64))
		);
		if (!$pkey) {
			// Two sends of one report arriving together: the other one kept it.
			$have = $db->get_var_prepared("SELECT pkey FROM app_problem_reports WHERE user_pkey = $1 AND client_id = $2", array($userpkey, $r['id']));
			return $have ? array('report' => (int)$have, 'again' => true) : self::NOT_SET_UP;
		}
		$pkey = (int)$pkey;

		// A mail that cannot go never loses the report: it is in the table.
		$via = 'none';
		try {
			$via = self::mail($pkey, $userpkey, (string)$user->email, $name, $r);
		} catch (\Throwable $e) {
			$via = 'failed';
			error_log("AppProblemReport $pkey: mail failed: " . $e->getMessage());
		}
		$went = ($via === 'smtp' || $via === 'file') ? 't' : 'f';
		$db->prepare_query("UPDATE app_problem_reports SET mailed_via = $1, mailed_at = CASE WHEN $2::boolean THEN now() ELSE NULL END WHERE pkey = $3", array($via, $went, $pkey));

		return array('report' => $pkey, 'again' => false);
	}

	/** The mail for a report: what it says. @return array [subject, rendered {html, text}] */
	public static function compose($pkey, $userpkey, $email, $name, array $r)
	{
		$app = $r['app'] !== '' ? $r['app'] : 'the app';
		$first = mb_substr(preg_replace('/\s+/u', ' ', $r['message']) ?? '', 0, 70);
		$subject = "Problem report #$pkey from $app: $first";

		$facts = array(
			'From'    => ($name !== '' ? "$name, " : '') . $email,
			'Account' => (string)$userpkey,
			'App'     => trim($app . ' ' . $r['app_version']),
			'Device'  => trim($r['device'] . ($r['os_version'] !== '' ? ', ' . trim($r['platform'] . ' ' . $r['os_version']) : '')),
			'Log'     => $r['log'] === null ? 'not included' : 'attached (' . number_format(substr_count($r['log'], "\n") + 1) . ' lines)',
		);
		foreach ($facts as $k => $v) if ($v === '') unset($facts[$k]);

		$paragraphs = array_values(array_filter(array_map('trim', preg_split('/\R{2,}/u', $r['message']) ?: array()), 'strlen'));
		$rendered = StraboMail::render(array(
			'title'   => "Problem report #$pkey",
			'intro'   => $paragraphs,
			'facts'   => $facts,
			'after'   => array('Reply to this message to answer the person who sent the report.'),
			'closing' => array(),
			'footer'  => 'Sent from the app (Account, Report a problem). The report is kept in app_problem_reports.',
		));
		return array($subject, $rendered);
	}

	/**
	 * The message a real send delivers, not yet sent: an answer goes to the person who wrote the
	 * report (not to the site's own address), and the log is an attached text file.
	 */
	public static function buildMail($to, $subject, array $rendered, $pkey, $email, $name, $log)
	{
		$mail = StraboMail::buildMailer($to, $subject, $rendered);
		if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$mail->clearReplyTos();
			$mail->addReplyTo($email, $name);
		}
		if ($log !== null) $mail->addStringAttachment($log, "problem-report-$pkey-log.txt", 'base64', 'text/plain');
		return $mail;
	}

	/** Mails a report. @return string smtp | file | none */
	private static function mail($pkey, $userpkey, $email, $name, array $r)
	{
		$to = self::recipient();
		if ($to === '') return 'none';
		list($subject, $rendered) = self::compose($pkey, $userpkey, $email, $name, $r);

		$transport = StraboMail::transport($to);
		if ($transport !== 'smtp') return StraboMail::send($to, $subject, $rendered);

		self::buildMail($to, $subject, $rendered, $pkey, $email, $name, $r['log'])->send();
		return 'smtp';
	}
}
