<?php
/**
 * ProjectPass - signed project passes for nearby sharing between devices
 *
 * Devices that share a project with no connection must judge each other's changes by the
 * server's collaboration rules. The server signs two small statements with an Ed25519 key
 * (PHP sodium); the app ships the public key and checks them offline:
 *
 * - the ROSTER of a project: who is in it, at which level, who is halted, whether the whole
 *   collaboration is halted, and who made each dataset. The same for everyone in the project.
 * - a DEVICE PASS: device key K belongs to person P on this project.
 *
 * Both are JSON text signed as "strabo-pass-v1\n" + text. The device keeps the text exactly as
 * sent and checks the signature over it, so no JSON canonical form is needed. Both carry
 * issuedAt (server clock, ms) and expiresAt (issuedAt + 30 days, Jason 2026-11-24).
 *
 * The levels are those of CollaborationAuth::getProjectContext: the owner, and every accepted
 * collaborator with collaboration_level 'edit' or 'readonly'; a disabled collaborator is halted
 * (read-only); when every collaborator is disabled the collaboration is halted (the owner changes
 * everything, the others nothing). While the project is shared (any collaborator row) only a
 * dataset's maker (created_by, else the owner) changes it and its spots. The device applies
 * these rules itself; the roster says the facts.
 *
 * The private key lives outside the web root in a JSON file {"keyId": "...", "secret": base64}
 * named by $strabo_pass_key_file in includes/config.inc.php (scripts/make_pass_key.php makes one).
 */
class ProjectPass {

    const PREFIX = "strabo-pass-v1\n";
    const PROOF_PREFIX = "strabo-device-proof-v1\n";
    const LIFETIME_MS = 30 * 24 * 3600 * 1000;
    /** How far the time in a device's proof may be from the server's clock. */
    const PROOF_WINDOW_MS = 10 * 60 * 1000;

    private $db;
    private $neodb;
    private $auth;
    private $keyId;
    private $secret;

    public function __construct($db, $neodb, CollaborationAuth $auth, string $keyId, string $secret) {
        $this->db = $db;
        $this->neodb = $neodb;
        $this->auth = $auth;
        $this->keyId = $keyId;
        $this->secret = $secret;
    }

    /**
     * From the key file. Null when passes are not set up on this server (no file, bad file).
     */
    public static function fromKeyFile($db, $neodb, CollaborationAuth $auth, ?string $path): ?ProjectPass {
        if (!$path || !is_readable($path)) return null;
        $key = json_decode((string)file_get_contents($path), true);
        if (!is_array($key) || empty($key['keyId']) || empty($key['secret'])) return null;
        $secret = base64_decode($key['secret'], true);
        if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) return null;
        return new ProjectPass($db, $neodb, $auth, (string)$key['keyId'], $secret);
    }

    public function keyId(): string {
        return $this->keyId;
    }

    public function publicKey(): string {
        return base64_encode(sodium_crypto_sign_publickey_from_secretkey($this->secret));
    }

    /** {text, sig}: the text and its signature (base64). */
    public function sign(string $text): array {
        return ['text' => $text, 'sig' => base64_encode(sodium_crypto_sign_detached(self::PREFIX . $text, $this->secret))];
    }

    /** True when $sig (base64) is this key's signature over the text. */
    public static function verify(string $text, string $sig, string $publicKey): bool {
        $s = base64_decode($sig, true);
        $k = base64_decode($publicKey, true);
        if ($s === false || $k === false || strlen($s) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($k) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) return false;
        return sodium_crypto_sign_verify_detached($s, self::PREFIX . $text, $k);
    }

    /**
     * The device proves it holds the private half of $deviceKey: its signature over
     * "strabo-device-proof-v1\n<project id>\n<device key>\n<at>", with <at> (ms) near the server's
     * clock. Returns an error text, or null when the proof is good.
     */
    public static function checkProof(string $projectId, $deviceKey, $at, $proof, int $nowMs): ?string {
        if (!is_string($deviceKey) || !is_string($proof) || !is_numeric($at)) return 'deviceKey, at and proof must be given.';
        $k = base64_decode($deviceKey, true);
        $p = base64_decode($proof, true);
        if ($k === false || strlen($k) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) return 'deviceKey must be an Ed25519 public key (base64).';
        if ($p === false || strlen($p) !== SODIUM_CRYPTO_SIGN_BYTES) return 'proof must be an Ed25519 signature (base64).';
        $at = (int)$at;
        if (abs($nowMs - $at) > self::PROOF_WINDOW_MS) return 'The time in the proof is too far from the server clock; check the device clock.';
        $message = self::PROOF_PREFIX . $projectId . "\n" . $deviceKey . "\n" . $at;
        if (!sodium_crypto_sign_verify_detached($p, $message, $k)) return 'The proof does not match the device key.';
        return null;
    }

    /**
     * The roster of a project, by its owner. Facts only, as the server holds them now.
     */
    public function roster(string $projectId, int $ownerPkey, int $nowMs): array {
        $rows = $this->db->get_results_prepared(
            "SELECT c.collaborator_user_pkey AS pkey, c.collaboration_level AS level, c.disabled,
                    u.firstname, u.lastname
             FROM collaborators c JOIN users u ON u.pkey = c.collaborator_user_pkey
             WHERE c.strabo_project_id = $1 AND c.project_owner_user_pkey = $2 AND c.accepted = true
             ORDER BY c.collaborator_user_pkey",
            array($projectId, $ownerPkey)
        );
        $status = $this->auth->getCollaborationStatus($projectId, $ownerPkey);

        $people = [['id' => $ownerPkey, 'name' => $this->nameOf($ownerPkey), 'level' => 'owner', 'halted' => false]];
        foreach ($rows ?: [] as $r) {
            $disabled = ($r->disabled === true || $r->disabled === 't');
            $people[] = [
                'id' => (int)$r->pkey,
                'name' => trim($r->firstname . ' ' . $r->lastname),
                'level' => $r->level === 'edit' ? 'edit' : 'readonly',
                'halted' => $disabled,
            ];
        }

        $pid = (int)$projectId;
        $owner = (int)$ownerPkey;
        $records = $this->neodb->get_results(
            "MATCH (p:Project)-[:HAS_DATASET]->(d:Dataset) WHERE p.id = $pid AND p.userpkey = $owner
             RETURN DISTINCT d.id AS id, d.created_by AS cb"
        );
        $datasets = [];
        foreach ($records ?: [] as $rec) {
            $cb = $rec->get('cb');
            $datasets[] = ['id' => (string)$rec->get('id'), 'madeBy' => $cb ? (int)$cb : $owner];
        }
        usort($datasets, function ($a, $b) { return strcmp($a['id'], $b['id']); });

        // Guests let in with no connection (ProjectGuests.php): whether this owner may, and which
        // approved devices are accounts by now. Left out where the server has no guests.
        require_once(__DIR__ . '/ProjectGuests.php');
        $guests = ProjectGuests::ready($this->db)
            ? ['guestsAllowed' => ProjectGuests::ownerMay($ownerPkey), 'joined' => ProjectGuests::joined($this->db, $projectId, $ownerPkey)]
            : [];

        return [
            'v' => 1,
            'kind' => 'roster',
            'projectId' => (string)$projectId,
            'ownerId' => $owner,
            'issuedAt' => $nowMs,
            'expiresAt' => $nowMs + self::LIFETIME_MS,
            'shared' => $status['isCollaborative'],
            'halted' => $status['isHalted'],
            'people' => $people,
            'datasets' => $datasets,
        ] + $guests;
    }

    /** A device pass: this device key is this person's, on this project. */
    public function devicePass(string $projectId, int $ownerPkey, int $personPkey, string $deviceKey, int $nowMs): array {
        return [
            'v' => 1,
            'kind' => 'device',
            'projectId' => (string)$projectId,
            'ownerId' => $ownerPkey,
            'personId' => $personPkey,
            'deviceKey' => $deviceKey,
            'issuedAt' => $nowMs,
            'expiresAt' => $nowMs + self::LIFETIME_MS,
        ];
    }

    private function nameOf(int $pkey): string {
        $u = $this->db->get_row_prepared("SELECT firstname, lastname FROM users WHERE pkey = $1", array($pkey));
        return $u ? trim($u->firstname . ' ' . $u->lastname) : '';
    }
}
