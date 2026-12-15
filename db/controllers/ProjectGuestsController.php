<?php
/**
 * File: ProjectGuestsController.php
 * Description: The project's owner hands in the approvals their devices signed for guests
 *              (db/services/ProjectGuests.php), also those that take a guest out again.
 *
 *   POST /db/projectGuests/{project id}   (also /jwtdb/)
 *   {"approvals": [{"text": "...", "sig": "..."}, ...]}
 *
 * Answer: {"known": <how many of them the server has now>}. 403 for anybody but the owner, and for
 * an owner who may not let guests in. 503 when guests are not set up on this server.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once(__DIR__ . '/../services/ProjectGuests.php');

class ProjectGuestsController extends MyController
{
	const MAX_APPROVALS = 500;

	public function postAction($request) {
		global $strabo_pass_key_file;
		$projectid = isset($request->url_elements[2]) ? (string)$request->url_elements[2] : '';
		// (Request gives nested JSON as objects.)
		$approvals = json_decode(json_encode($request->parameters['approvals'] ?? null), true);
		if (!preg_match('/^[0-9]{1,20}$/', $projectid) || !is_array($approvals) || count($approvals) > self::MAX_APPROVALS) {
			header("Bad Request", true, 400);
			return ["Error" => "Project ID and a list of approvals must be provided."];
		}
		$passes = ProjectPass::fromKeyFile($this->strabo->db, $this->strabo->neodb, $this->auth, $strabo_pass_key_file ?? null);
		if (!$passes || !ProjectGuests::ready($this->strabo->db)) {
			header("Service Unavailable", true, 503);
			return ["Error" => "Guests are not set up on this server."];
		}
		$me = (int)$this->strabo->userpkey;
		if ($this->auth->getProjectContext($me, $projectid)->permissionLevel !== 'owner') return $this->forbidden();
		if (!ProjectGuests::ownerMay($me)) return $this->forbidden("This account cannot let guests in.");

		$guests = new ProjectGuests($this->strabo->db, $this->strabo->neodb, $this->auth, $passes);
		return ['known' => $guests->record($projectid, $me, $approvals)];
	}
}
