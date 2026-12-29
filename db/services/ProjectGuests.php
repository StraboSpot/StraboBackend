<?php
/**
 * ProjectGuests - people a project's owner let in with no connection
 *
 * The owner's device signs an approval for another device (StraboField Lite, Jason 2026-12-15):
 * JSON text signed as "strabo-guest-v1\n" + text with the owner's DEVICE key. The server trusts it
 * through the device pass it gave the owner's device earlier (ProjectPass): the server vouches for
 * the owner's device, the owner's device vouches for the guest.
 *
 * - record(): the owner's Sync hands in the approvals its devices signed, also the ones that take
 *   a guest out again (level 'none').
 * - join(): a guest who has signed in shows the approval and becomes an accepted collaborator.
 *
 * Rules:
 * - Only owners on the Field collaboration pilot list (adminkeys.php, the list of the website's
 *   Invite Collaborators button) may let guests in.
 * - The newest approval of a device counts, whoever brings it. One device becomes one account.
 * - An approval is good for joining after its 30 days too: those bound what devices accept from
 *   each other. Refusing here would leave the guest's work with no way to the server.
 * - Once somebody is a collaborator the website's word counts. A later approval can only take
 *   away: 'none' removes them, as Remove on the website does.
 * - A paused project stays paused: the guest comes in paused like the others.
 * - Somebody the owner removed on the website (or who declined) does not come back this way.
 */
require_once(__DIR__ . '/ProjectPass.php');

class ProjectGuests {

    const PREFIX = "strabo-guest-v1\n";
    const LIFETIME_MS = ProjectPass::LIFETIME_MS;

    private $db;
    private $neodb;
    private $auth;
    private $passes;

    public function __construct($db, $neodb, CollaborationAuth $auth, ProjectPass $passes) {
        $this->db = $db;
        $this->neodb = $neodb;
        $this->auth = $auth;
        $this->passes = $passes;
    }

    /** The table is there (sql/project_guests.sql). */
    public static function ready($db): bool {
        return $db->get_var_prepared("SELECT to_regclass($1)", array('public.project_guests')) !== null
            && $db->get_var_prepared("SELECT to_regclass($1)", array('public.project_guests')) !== '';
    }

    /**
     * Whether this person may send the file of a photo that has none yet, in a dataset that is the
     * owner's: somebody who was a guest here. The owner may have taken their work in before they
     * signed in, and the pictures were only ever on the guest's device (Jason 2026-12-15).
     */
    public static function mayFillPhoto($db, ProjectContext $context, string $projectId, int $me): bool {
        if ($context->permissionLevel !== 'edit' || $context->isHalted || !self::ready($db)) return false;
        return (int)$db->get_var_prepared("SELECT count(*) FROM project_guests WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 AND joined_user_pkey = $3",
            array($projectId, (int)$context->effectiveOwner, $me)) > 0;
    }

    /** This owner is on the Field collaboration pilot list. */
    public static function ownerMay(int $ownerPkey): bool {
        $file = __DIR__ . '/../../adminkeys.php';
        if (!is_readable($file)) return false;
        $acollaboration_testing_pkeys = array();
        include($file);
        return in_array($ownerPkey, $acollaboration_testing_pkeys);
    }

    /** Which approved devices have become which accounts, for the roster. */
    public static function joined($db, string $projectId, int $ownerPkey): array {
        $rows = $db->get_results_prepared(
            "SELECT device_key, joined_user_pkey FROM project_guests
             WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 AND joined_user_pkey IS NOT NULL
             ORDER BY device_key",
            array($projectId, $ownerPkey)
        );
        $out = array();
        foreach ($rows ?: array() as $r) $out[] = array('deviceKey' => $r->device_key, 'id' => (int)$r->joined_user_pkey);
        return $out;
    }

    /** The approval in a signed text when the device it names signed it, for this project; else null. */
    public static function readApproval($signed, string $projectId): ?array {
        if (!is_array($signed) || !isset($signed['text'], $signed['sig']) || !is_string($signed['text']) || !is_string($signed['sig'])) return null;
        if (strlen($signed['text']) > 4000) return null;
        $g = json_decode($signed['text'], true);
        if (!is_array($g) || ($g['v'] ?? null) !== 1 || ($g['kind'] ?? null) !== 'guest' || ($g['projectId'] ?? null) !== $projectId) return null;
        foreach (array('ownerDeviceKey', 'deviceKey', 'name', 'level') as $k) if (!isset($g[$k]) || !is_string($g[$k]) || $g[$k] === '') return null;
        foreach (array('ownerId', 'issuedAt', 'expiresAt') as $k) if (!isset($g[$k]) || !is_int($g[$k])) return null;
        if (!in_array($g['level'], array('edit', 'readonly', 'none'), true) || mb_strlen($g['name']) > 100) return null;
        if ($g['expiresAt'] > $g['issuedAt'] + self::LIFETIME_MS) return null;
        $sig = base64_decode($signed['sig'], true);
        $key = base64_decode($g['ownerDeviceKey'], true);
        $device = base64_decode($g['deviceKey'], true);
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) return null;
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) return null;
        if ($device === false || strlen($device) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || base64_encode($device) !== $g['deviceKey']) return null;
        return sodium_crypto_sign_verify_detached($sig, self::PREFIX . $signed['text'], $key) ? $g : null;
    }

    /**
     * The approval, when this server's own pass says the device that signed it is the owner's.
     * A pass that has run out since counts: it was good when the approval was signed.
     */
    public function approved($approval, $ownerPass, string $projectId): ?array {
        $g = self::readApproval($approval, $projectId);
        if (!$g || !is_array($ownerPass) || !is_string($ownerPass['text'] ?? null) || !is_string($ownerPass['sig'] ?? null)) return null;
        if (!ProjectPass::verify($ownerPass['text'], $ownerPass['sig'], $this->passes->publicKey())) return null;
        $p = json_decode($ownerPass['text'], true);
        if (!is_array($p) || ($p['kind'] ?? null) !== 'device' || ($p['projectId'] ?? null) !== $projectId) return null;
        if (($p['personId'] ?? null) !== ($p['ownerId'] ?? false) || $p['ownerId'] !== $g['ownerId']) return null;
        if (($p['deviceKey'] ?? null) !== $g['ownerDeviceKey'] || $g['issuedAt'] > ($p['expiresAt'] ?? 0)) return null;
        return $g;
    }

    /** Keeps an approval when it is newer than the one known for that device. Returns whether it was. */
    private function keep(array $g, array $signed): bool {
        $n = $this->db->prepare_query(
            "INSERT INTO project_guests (strabo_project_id, project_owner_user_pkey, device_key, name, level, issued_at, approval_text, approval_sig)
             VALUES ($1, $2, $3, $4, $5, $6, $7, $8)
             ON CONFLICT (strabo_project_id, project_owner_user_pkey, device_key) DO UPDATE
             SET name = EXCLUDED.name, level = EXCLUDED.level, issued_at = EXCLUDED.issued_at,
                 approval_text = EXCLUDED.approval_text, approval_sig = EXCLUDED.approval_sig, recorded_at = now()
             WHERE project_guests.issued_at < EXCLUDED.issued_at",
            array($g['projectId'], $g['ownerId'], $g['deviceKey'], $g['name'], $g['level'], $g['issuedAt'], $signed['text'], $signed['sig'])
        );
        return $n > 0;
    }

    /** A collaborator row's id in the website's links (v4). */
    private static function uuid(): string {
        $b = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private function row(string $projectId, int $owner, string $deviceKey) {
        return $this->db->get_row_prepared(
            "SELECT * FROM project_guests WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 AND device_key = $3",
            array($projectId, $owner, $deviceKey)
        );
    }

    /**
     * The owner's Sync: the approvals the owner's devices signed. Each is kept when it is newer than
     * the one known. Returns how many of them the server now has (the others were not readable).
     */
    public function record(string $projectId, int $owner, array $approvals): int {
        $known = 0;
        foreach ($approvals as $signed) {
            $g = self::readApproval($signed, $projectId);
            if (!$g || $g['ownerId'] !== $owner) continue;
            $known++;
            if (!$this->keep($g, $signed) || $g['level'] !== 'none') continue;
            // Taken out at the outcrop, and an account by now: out of the project on the server too.
            $row = $this->row($projectId, $owner, $g['deviceKey']);
            if ($row && $row->joined_user_pkey) {
                $this->db->prepare_query(
                    "UPDATE collaborators SET disabled = TRUE, accepted = false, collaboration_level = 'readonly'
                     WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 AND collaborator_user_pkey = $3
                     AND group_id IS NULL", // (in through a research group by now: the group decides)
                    array($projectId, $owner, (int)$row->joined_user_pkey)
                );
            }
        }
        return $known;
    }

    /**
     * A guest who has signed in becomes a collaborator. $g: the approval (approved()), for the
     * device that proved its key. Returns ['ok' => true, 'level' => ...] or ['ok' => false,
     * 'why' => <code for the app>, 'reason' => <words>].
     */
    public function join(array $g, array $signed, int $me): array {
        $projectId = $g['projectId'];
        $owner = $g['ownerId'];
        $no = function ($why, $reason) { return array('ok' => false, 'why' => $why, 'reason' => $reason); };

        $pid = (int)$projectId;
        if (!$this->neodb->get_var("MATCH (p:Project) WHERE p.id = $pid AND p.userpkey = $owner RETURN p.userpkey")) {
            return $no('gone', "The person who let you in no longer has this project on the server.");
        }
        if (!self::ownerMay($owner)) return $no('not-allowed', "This project's owner cannot let guests in.");

        $this->keep($g, $signed);
        $row = $this->row($projectId, $owner, $g['deviceKey']);
        if (!$row) return $no('failed', "The server could not keep the owner's approval.");
        if ($row->level === 'none') return $no('taken-out', "The project's owner took you out of the project.");
        if ($row->joined_user_pkey && (int)$row->joined_user_pkey !== $me) {
            return $no('used', "This device already joined the project with another StraboSpot account.");
        }

        // The device is claimed first: two accounts at once must not both come in with it.
        $won = $this->db->prepare_query(
            "UPDATE project_guests SET joined_user_pkey = $4, joined_at = COALESCE(joined_at, now())
             WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 AND device_key = $3
             AND (joined_user_pkey IS NULL OR joined_user_pkey = $4)",
            array($projectId, $owner, $g['deviceKey'], $me)
        );
        if (!$won) return $no('used', "This device already joined the project with another StraboSpot account.");

        // The owner signed in on the device they had let in: their own project.
        if ($me !== $owner) {
            $why = $this->collaborate($projectId, $owner, $me, $row->level, (int)$row->issued_at);
            // (Said to be in only when the server's own rules say so now, of this owner's project.)
            $now = $this->auth->getProjectContext($me, $projectId);
            if (!$why && ($now->permissionLevel === 'none' || (int)$now->effectiveOwner !== $owner)) $why = array('failed', "The server could not add you to the project. Try again.");
            if ($why) {
                // (Not in: the device is free again, unless it was this person's already.)
                if (!$row->joined_user_pkey) {
                    $this->db->prepare_query(
                        "UPDATE project_guests SET joined_user_pkey = NULL, joined_at = NULL
                         WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 AND device_key = $3 AND joined_user_pkey = $4",
                        array($projectId, $owner, $g['deviceKey'], $me)
                    );
                }
                return $no($why[0], $why[1]);
            }
        }
        return array('ok' => true, 'level' => $this->auth->getProjectContext($me, $projectId)->permissionLevel);
    }

    /** Makes the person an accepted collaborator. Returns [why, reason] when they cannot be. */
    private function collaborate(string $projectId, int $owner, int $me, string $level, int $issuedAt): ?array {
        $had = $this->db->get_row_prepared(
            "SELECT pkey, accepted, disabled, extract(epoch FROM created_date) * 1000 AS invited_ms FROM collaborators
             WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2 AND collaborator_user_pkey = $3",
            array($projectId, $owner, $me)
        );
        // In it already (also while it is paused): what the website says stays.
        if ($had && $had->accepted === 't') return null;
        if ($had && $had->disabled === 't') {
            return array('removed', "You were removed from this project, or declined it. Ask its owner to invite you again on strabospot.org.");
        }
        $can = $this->auth->canAcceptInvitation($projectId, $me);
        if (!$can['allowed']) {
            return array('own-copy', "Your StraboSpot account has its own copy of this project (or a saved version of one). Remove that copy on strabospot.org first.");
        }
        if ($had) {
            // Invited on the website as well: the owner's later word is the level.
            $later = $issuedAt > (float)$had->invited_ms;
            $this->db->prepare_query(
                "UPDATE collaborators SET accepted = true, accepted_date = now(), collaboration_level = CASE WHEN $2 = 't' THEN $3 ELSE collaboration_level END
                 WHERE pkey = $1 AND disabled = false",
                array($had->pkey, $later ? 't' : 'f', $level)
            );
            return null;
        }
        // Paused = everybody in it is switched off. One more person switched on would end the pause.
        $paused = $this->db->get_var_prepared(
            "SELECT count(*) FILTER (WHERE accepted AND disabled) > 0 AND count(*) FILTER (WHERE NOT disabled) = 0
             FROM collaborators WHERE strabo_project_id = $1 AND project_owner_user_pkey = $2",
            array($projectId, $owner)
        ) === 't';
        $this->db->prepare_query(
            "INSERT INTO collaborators (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey, collaboration_level, accepted, accepted_date, disabled, uuid)
             VALUES ($1, $2, $3, $4, true, now(), $5, $6)
             ON CONFLICT (strabo_project_id, project_owner_user_pkey, collaborator_user_pkey) DO NOTHING",
            array($projectId, $owner, $me, $level, $paused ? 't' : 'f', self::uuid())
        );
        return null;
    }
}
