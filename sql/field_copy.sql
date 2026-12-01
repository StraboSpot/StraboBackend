-- =============================================================================
-- File: sql/field_copy.sql
-- Description: StraboField data management tools, phase 1 (2026-12-01):
--              "Copy Project" on My Field Data (includes/fieldcopy/).
--
--              field_copy  one row per copy asked for. It is the job the
--                          background worker runs (status, progress) and,
--                          once done, the record of where a copy came from
--                          (source_project_id -> new_project_id, by whom, when).
--                kind      'project' (a whole project). 'dataset' is kept for
--                          the Copy Dataset tool that follows.
--                status    queued | running | done | failed
--                heartbeat touched by the worker as it goes; a running row
--                          with an old heartbeat is a worker that died.
--                result    counts and notes of the finished copy (JSON).
--
-- Apply (dev or prod), idempotent / safe to re-run:
--   cat sql/field_copy.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
--
-- DDL needs the superuser role on prod (-U postgres); the GRANTs at the end
-- give the web user what it needs. Apply BEFORE pulling the code that uses it.
-- =============================================================================

CREATE TABLE IF NOT EXISTS field_copy (
    pkey               BIGSERIAL    PRIMARY KEY,
    user_pkey          INTEGER      NOT NULL,
    kind               VARCHAR(16)  NOT NULL DEFAULT 'project',
    source_project_id  VARCHAR(32)  NOT NULL,
    source_dataset_id  VARCHAR(32),
    source_name        TEXT,
    target_project_id  VARCHAR(32),
    new_project_id     VARCHAR(32),
    new_dataset_id     VARCHAR(32),
    new_name           TEXT,
    status             VARCHAR(16)  NOT NULL DEFAULT 'queued',
    stage              VARCHAR(32),
    done_count         INTEGER      NOT NULL DEFAULT 0,
    total_count        INTEGER      NOT NULL DEFAULT 0,
    message            TEXT,
    result             JSONB,
    created_at         TIMESTAMPTZ  NOT NULL DEFAULT now(),
    started_at         TIMESTAMPTZ,
    heartbeat          TIMESTAMPTZ,
    finished_at        TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS field_copy_user_idx ON field_copy (user_pkey, created_at);
CREATE INDEX IF NOT EXISTS field_copy_new_project_idx ON field_copy (new_project_id);

GRANT SELECT, INSERT, UPDATE, DELETE ON field_copy TO strabodbuser;
GRANT USAGE, SELECT ON SEQUENCE field_copy_pkey_seq TO strabodbuser;
