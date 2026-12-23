-- =============================================================================
-- File: samplesdb/schema/sesar_compare.sql
-- Description: "Compare with SESAR", saved as the user goes (Claire Martin +
--              Christine Regalla, 12-23): one row per choice, so that a run
--              can be left and continued, and a difference that was kept on
--              purpose ("Change neither") is not asked again while both
--              values stay the same. Class: includes/sesar/SesarCompareProgress.php
--              (it lists the item names).
--
-- Apply (dev or prod), idempotent / safe to re-run, BEFORE the code:
--   cat samplesdb/schema/sesar_compare.sql | docker exec -i strabo-postgres \
--       psql -U postgres -d strabospot -v ON_ERROR_STOP=1
--
--              sesar_compare_runs  the changes the user applied, worked through
--              in the background (includes/sesar/SesarCompareRun.php): jobs =
--              what the browser sent, results = one entry per job done, in
--              order. Rows stay as history.
--
-- Rollback: DROP TABLE strabosamples.sesar_compare_runs, strabosamples.sesar_compare_choices;
--           (nothing else reads them)
-- =============================================================================

BEGIN;

CREATE TABLE IF NOT EXISTS strabosamples.sesar_compare_choices (
    userpkey     INTEGER     NOT NULL REFERENCES users(pkey) ON DELETE CASCADE,
    environment  TEXT        NOT NULL CHECK (environment IN ('sandbox', 'production')),
    item         TEXT        NOT NULL,
    value        JSONB       NOT NULL,
    updated_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (userpkey, environment, item)
);

GRANT SELECT, INSERT, UPDATE, DELETE ON strabosamples.sesar_compare_choices TO strabodbuser;

CREATE TABLE IF NOT EXISTS strabosamples.sesar_compare_runs (
    pkey            SERIAL      PRIMARY KEY,
    uuid            UUID        NOT NULL UNIQUE,
    userpkey        INTEGER     NOT NULL REFERENCES users(pkey) ON DELETE CASCADE,
    environment     TEXT        NOT NULL CHECK (environment IN ('sandbox', 'production')),
    status          TEXT        NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'running', 'done', 'stopped', 'failed')),
    jobs            JSONB       NOT NULL,
    results         JSONB       NOT NULL DEFAULT '[]',
    pos             INTEGER     NOT NULL DEFAULT 0,       -- jobs done so far
    total           INTEGER     NOT NULL,
    attempt         INTEGER     NOT NULL DEFAULT 0,       -- starts on the job at pos
    message         TEXT,                                 -- why it ended early
    email_on_done   BOOLEAN     NOT NULL DEFAULT FALSE,
    stop_requested  BOOLEAN     NOT NULL DEFAULT FALSE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    started_at      TIMESTAMPTZ,
    heartbeat_at    TIMESTAMPTZ,
    finished_at     TIMESTAMPTZ,
    seen_at         TIMESTAMPTZ                           -- the user closed the result
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_sesar_compare_run_open
    ON strabosamples.sesar_compare_runs (userpkey, environment) WHERE status IN ('queued', 'running');
CREATE INDEX IF NOT EXISTS idx_sesar_compare_run_user ON strabosamples.sesar_compare_runs (userpkey, environment, pkey);

GRANT SELECT, INSERT, UPDATE, DELETE ON strabosamples.sesar_compare_runs TO strabodbuser;
GRANT USAGE, SELECT ON SEQUENCE strabosamples.sesar_compare_runs_pkey_seq TO strabodbuser;

COMMIT;
