-- =============================================================================
-- File: sql/web_login_tokens.sql
-- Description: One-time web sign-in links for the mobile app (2026-11-30).
--
--              The app asks POST /db/webLoginToken (its usual login) for a
--              token, then opens /auto_login?token=...&next=/samples/... in
--              the system browser; the browser is signed in as that account
--              without typing the password again (includes/WebLoginToken.php).
--
--              web_login_tokens  one row per token handed out.
--                token_hash  SHA-256 of the token; the token itself is never
--                            stored, so a copy of this table signs nobody in.
--                sealed      the login the app used, encrypted with a key made
--                            from the token (unreadable without it); emptied
--                            when the token is used or has run out.
--                Rows are removed ten minutes after they run out.
--
-- Apply (dev or prod), idempotent / safe to re-run:
--   cat sql/web_login_tokens.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
--
-- DDL needs the superuser role on prod (-U postgres); the GRANTs at the end
-- give the web user what it needs. Apply BEFORE pulling the code that uses it
-- (without the table the endpoint answers 503 and nothing else changes).
-- =============================================================================

CREATE TABLE IF NOT EXISTS web_login_tokens (
    pkey        BIGSERIAL    PRIMARY KEY,
    token_hash  CHAR(64)     NOT NULL UNIQUE,
    user_pkey   INTEGER      NOT NULL,
    sealed      TEXT,
    created_at  TIMESTAMPTZ  NOT NULL DEFAULT now(),
    expires_at  TIMESTAMPTZ  NOT NULL,
    used_at     TIMESTAMPTZ,
    created_ip  VARCHAR(64),
    used_ip     VARCHAR(64)
);

CREATE INDEX IF NOT EXISTS web_login_tokens_user_idx ON web_login_tokens (user_pkey, created_at);

GRANT SELECT, INSERT, UPDATE, DELETE ON web_login_tokens TO strabodbuser;
GRANT USAGE, SELECT ON SEQUENCE web_login_tokens_pkey_seq TO strabodbuser;
