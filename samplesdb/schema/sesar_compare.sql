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
-- Rollback: DROP TABLE strabosamples.sesar_compare_choices;  (nothing else reads it)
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

COMMIT;
