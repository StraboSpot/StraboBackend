<?php
/**
 * File: ProjectGuestJoinController.php
 * Description: A guest the project's owner let in with no connection has signed in and becomes a
 *              collaborator (db/services/ProjectGuests.php).
 *
 *   POST /db/projectGuestJoin/{project id}   (also /jwtdb/)
 *   {"deviceKey": "...", "at": <ms>, "proof": "...",        as for /db/projectPass
 *    "approval":  {"text": "...", "sig": "..."},            signed by the owner's device
 *    "ownerPass": {"text": "...", "sig": "..."}}            this server's pass of that device
 *
 * Answer: {"joined": true, "level": "edit" | "readonly" | "owner"}. Safe to send again. Refused with
 * 400 (proof or approval not good) or 403 {"Error": <words>, "why": "taken-out" | "used" |
 * "own-copy" | "removed" | "gone" | "not-allowed" | "failed"}. 503 when not set up here.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once(__DIR__ . '/../services/ProjectGuests.php');

class ProjectGuestJoinController extends MyController
{
	private function bad($words) {
		header("Bad Request", true, 400);
		return ["Error" => $words, "why" => "bad"];
	}

	public function postAction($request) {
		global $strabo_pass_key_file;
		$projectid = isset($request->url_elements[2]) ? (string)$request->url_elements[2] : '';
		if (!preg_match('/^[0-9]{1,20}$/', $projectid)) return $this->bad("Project ID must be provided.");
		$passes = ProjectPass::fromKeyFile($this->strabo->db, $this->strabo->neodb, $this->auth, $strabo_pass_key_file ?? null);
		if (!$passes || !ProjectGuests::ready($this->strabo->db)) {
			header("Service Unavailable", true, 503);
			return ["Error" => "Guests are not set up on this server."];
		}
		// (Request gives nested JSON as objects.)
		$p = json_decode(json_encode($request->parameters), true) ?: [];
		$now = (int)floor(microtime(true) * 1000);
		$bad = ProjectPass::checkProof($projectid, $p['deviceKey'] ?? null, $p['at'] ?? null, $p['proof'] ?? null, $now);
		if ($bad !== null) return $this->bad($bad);

		$guests = new ProjectGuests($this->strabo->db, $this->strabo->neodb, $this->auth, $passes);
		$approval = $guests->approved($p['approval'] ?? null, $p['ownerPass'] ?? null, $projectid);
		if (!$approval || $approval['deviceKey'] !== $p['deviceKey']) return $this->bad("The owner's approval is not good for this device and project.");

		$r = $guests->join($approval, $p['approval'], (int)$this->strabo->userpkey);
		if (!$r['ok']) {
			header("Forbidden", true, 403);
			return ["Error" => $r['reason'], "why" => $r['why']];
		}
		return ["joined" => true, "level" => $r['level']];
	}
}
