<?php
/**
 * File: ProjectPassController.php
 * Description: Signed project passes for nearby sharing between devices (db/services/ProjectPass.php).
 *
 *   POST /db/projectPass/{project id}   (also /jwtdb/)
 *   {"deviceKey": "<Ed25519 public key, base64>", "at": <ms>,
 *    "proof": "<signature by the device key over
 *               'strabo-device-proof-v1\n<project id>\n<deviceKey>\n<at>', base64>"}
 *
 * Any person who may read the project (owner, accepted collaborator, halted or not) gets:
 *   {"keyId": "...", "roster": {"text": "...", "sig": "..."}, "devicePass": {"text": "...", "sig": "..."}}
 * Signatures are over "strabo-pass-v1\n" + text with the server's pass key.
 *
 *   GET /db/projectPass   the server's pass key id and public key (for setting up an app build;
 *                         the app trusts only the key it ships with).
 *
 * 503 when passes are not set up on this server ($strabo_pass_key_file).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once(__DIR__ . '/../services/ProjectPass.php');

class ProjectPassController extends MyController
{
	private function passes() {
		global $strabo_pass_key_file;
		return ProjectPass::fromKeyFile($this->strabo->db, $this->strabo->neodb, $this->auth, $strabo_pass_key_file ?? null);
	}

	private function notSetUp() {
		header("Service Unavailable", true, 503);
		return ["Error" => "Project passes are not set up on this server."];
	}

	public function getAction($request) {
		$passes = $this->passes();
		if (!$passes) return $this->notSetUp();
		return ['keyId' => $passes->keyId(), 'publicKey' => $passes->publicKey()];
	}

	public function postAction($request) {
		$projectid = isset($request->url_elements[2]) ? (string)$request->url_elements[2] : '';
		if (!preg_match('/^[0-9]{1,20}$/', $projectid)) {
			header("Bad Request", true, 400);
			return ["Error" => "Project ID must be provided."];
		}
		$passes = $this->passes();
		if (!$passes) return $this->notSetUp();

		$p = is_array($request->parameters) ? $request->parameters : [];
		$now = (int)floor(microtime(true) * 1000);
		$bad = ProjectPass::checkProof($projectid, $p['deviceKey'] ?? null, $p['at'] ?? null, $p['proof'] ?? null, $now);
		if ($bad !== null) {
			header("Bad Request", true, 400);
			return ["Error" => $bad];
		}

		$me = (int)$this->strabo->userpkey;
		$context = $this->auth->getProjectContext($me, $projectid);
		if (!$context->canRead() || !$context->effectiveOwner) {
			return $this->notFound("Project not found");
		}
		$owner = (int)$context->effectiveOwner;

		$roster = $passes->roster($projectid, $owner, $now);
		$device = $passes->devicePass($projectid, $owner, $me, (string)$p['deviceKey'], $now);
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		return [
			'keyId' => $passes->keyId(),
			'roster' => $passes->sign(json_encode($roster, $flags)),
			'devicePass' => $passes->sign(json_encode($device, $flags)),
		];
	}
}
