<?php
/**
 * File: ProblemReportController.php
 * Description: Problem reports from the mobile app (includes/AppProblemReport.php).
 *
 *   POST /db/problemReport      (the app's usual login; JSON body)
 *     {"id": "<an id the app makes for this report, 8 to 64 letters, digits or hyphens>",
 *      "message": "<what happened, in the person's words>",
 *      "app": "...", "app_version": "...", "platform": "ios", "device": "iPad Pro", "os_version": "26.5",
 *      "log": "<the app's recent log, optional>"}
 *   200 {"report": <number>, "again": false}
 *
 * The report is kept and mailed to the address in $app_problem_report_to. Sending
 * the same id again answers 200 with "again": true and keeps nothing new.
 *
 *   400  no message, or no id
 *   429  more than twenty reports from the account within an hour
 *   503  not set up on this server (sql/app_problem_reports.sql)
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once(__DIR__ . '/../../includes/AppProblemReport.php');

class ProblemReportController extends MyController
{
	public function getAction($request) {
		header("Method Not Allowed", true, 405);
		return ["Error" => "Send a report with POST."];
	}

	public function deleteAction($request) {
		header("Method Not Allowed", true, 405);
		return ["Error" => "Send a report with POST."];
	}

	public function postAction($request) {
		header('Cache-Control: no-store');

		$body = is_array($request->parameters) ? $request->parameters : array();
		$report = AppProblemReport::read($body);
		if (is_string($report)) {
			header("Bad Request", true, 400);
			return ["Error" => $report];
		}

		$kept = AppProblemReport::keep($this->strabo->db, (int)$this->strabo->userpkey, $report, (string)($_SERVER['REMOTE_ADDR'] ?? ''));

		if ($kept === AppProblemReport::TOO_MANY) {
			header("Too Many Requests", true, 429);
			header('Retry-After: 3600');
			return ["Error" => "Too many reports were sent from this account. Try again in an hour."];
		}
		if ($kept === AppProblemReport::NO_ACCOUNT) {
			return $this->forbidden("This account cannot send a report.");
		}
		if (!is_array($kept)) {
			header("Service Unavailable", true, 503);
			return ["Error" => "Problem reports are not set up on this server."];
		}
		return $kept;
	}
}
