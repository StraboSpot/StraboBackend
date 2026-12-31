-- =============================================================================
-- File: sql/sign_in_failures.sql
-- Description: Wrong passwords of the last day, for the limit on sign-in
--              attempts (includes/SignInLimit.php, 2026-12-31). Holds no
--              password and no email address: account and guess are keyed hashes.
--
-- Apply (dev or prod), idempotent / safe to re-run, BEFORE pulling the code:
--   cat sql/sign_in_failures.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
-- =============================================================================

CREATE TABLE IF NOT EXISTS public.sign_in_failures (
    address  TEXT         NOT NULL,
    account  CHAR(32)     NOT NULL,
    guess    CHAR(4)      NOT NULL,
    at       TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS sign_in_failures_address ON public.sign_in_failures (address, at);
CREATE INDEX IF NOT EXISTS sign_in_failures_at ON public.sign_in_failures (at);

GRANT SELECT, INSERT, DELETE ON public.sign_in_failures TO strabodbuser;
