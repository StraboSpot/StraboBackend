-- =============================================================================
-- File: sql/project_guests.sql
-- Description: Guests a project's owner let in with no connection (2026-12-15,
--              db/services/ProjectGuests.php, POST /db/projectGuests and
--              POST /db/projectGuestJoin).
--
--              At the outcrop the owner's device signs an approval for another
--              device. The owner's next Sync records it here; the guest shows
--              the same approval after signing in, and becomes a collaborator.
--
--              project_guests  one row per project per approved device: the
--                              owner's newest approval known to the server
--                              (level 'none' = taken out again), and the
--                              account that device has become (joined_user_pkey).
--
-- Apply (dev or prod), idempotent / safe to re-run:
--   cat sql/project_guests.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
--
-- DDL needs the superuser role on prod (-U postgres); the GRANT at the end
-- gives the web user what it needs. Apply BEFORE pulling the code that uses it
-- (without the table the roster says nothing about guests, and both requests
-- answer that guests are not set up).
-- =============================================================================

CREATE TABLE IF NOT EXISTS project_guests (
    strabo_project_id        VARCHAR(64)   NOT NULL,
    project_owner_user_pkey  INTEGER       NOT NULL,
    device_key               VARCHAR(64)   NOT NULL,   -- the guest device's Ed25519 public key, base64
    name                     VARCHAR(400)  NOT NULL,   -- as typed at joining
    level                    VARCHAR(16)   NOT NULL CHECK (level IN ('edit', 'readonly', 'none')),
    issued_at                BIGINT        NOT NULL,   -- ms, the owner's device clock
    approval_text            TEXT          NOT NULL,   -- as signed
    approval_sig             VARCHAR(128)  NOT NULL,
    joined_user_pkey         INTEGER,
    joined_at                TIMESTAMPTZ,
    recorded_at              TIMESTAMPTZ   NOT NULL DEFAULT now(),
    PRIMARY KEY (strabo_project_id, project_owner_user_pkey, device_key)
);

GRANT SELECT, INSERT, UPDATE, DELETE ON project_guests TO strabodbuser;
