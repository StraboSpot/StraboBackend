-- =============================================================================
-- File: sql/one_time_links.sql
-- Description: Two small tables for links that run out (2026-12-31).
--
--              micro_download_tickets  a StraboMicro project download handed to
--                an app (microdb/lib/download_ticket.php), good for some hours.
--              password_resets  a "Forgot password" link (includes/PasswordReset.php):
--                works once, for 24 hours.
--              Both keep only the SHA-256 of what is in the link.
--
-- Apply (dev or prod), idempotent / safe to re-run, BEFORE pulling the code:
--   cat sql/one_time_links.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
-- =============================================================================

CREATE TABLE IF NOT EXISTS public.micro_download_tickets (
    ticket_hash CHAR(64)     PRIMARY KEY,
    project_id  INTEGER      NOT NULL,
    user_pkey   INTEGER      NOT NULL,
    created_at  TIMESTAMPTZ  NOT NULL DEFAULT now(),
    expires_at  TIMESTAMPTZ  NOT NULL
);
CREATE INDEX IF NOT EXISTS micro_download_tickets_expires ON public.micro_download_tickets (expires_at);

CREATE TABLE IF NOT EXISTS public.password_resets (
    token_hash  CHAR(64)     PRIMARY KEY,
    user_pkey   INTEGER      NOT NULL,
    created_at  TIMESTAMPTZ  NOT NULL DEFAULT now(),
    expires_at  TIMESTAMPTZ  NOT NULL,
    used_at     TIMESTAMPTZ
);
CREATE INDEX IF NOT EXISTS password_resets_user ON public.password_resets (user_pkey);

GRANT SELECT, INSERT, UPDATE, DELETE ON public.micro_download_tickets TO strabodbuser;
GRANT SELECT, INSERT, UPDATE, DELETE ON public.password_resets TO strabodbuser;
