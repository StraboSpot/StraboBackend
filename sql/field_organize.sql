-- =============================================================================
-- File: sql/field_organize.sql
-- Description: StraboField data management tools, phase 2 (2026-12-02):
--              "Organize Datasets" on My Field Data (includes/fieldorganize/):
--              merge datasets, move chosen spots to another dataset, undo.
--
--              field_organize  one row per change asked for. It is the job the
--                              background worker runs (status, progress) and,
--                              once done, the record of what was changed,
--                              exact enough to put everything back (Undo).
--                kind          merge | move | undo
--                request       what was asked (JSON): the spots or datasets
--                              and the dataset they go to.
--                record        what was changed (JSON): every spot with the
--                              dataset it came from, the datasets a merge
--                              removed (their stored values), the dataset a
--                              move made. Written before each step is done,
--                              so a worker that dies can be put right.
--                version_uuid  the version of the project saved first.
--                undo_of       for an undo: the row it puts back.
--                undone_by     for a merge or move: the undo that put it back.
--                status        queued | running | done | failed
--                heartbeat     touched by the worker as it goes; a running row
--                              with an old heartbeat is a worker that died.
--
-- Apply (dev or prod), idempotent / safe to re-run:
--   cat sql/field_organize.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
--
-- DDL needs the superuser role on prod (-U postgres); the GRANTs at the end
-- give the web user what it needs. Apply BEFORE pulling the code that uses it.
-- =============================================================================

CREATE TABLE IF NOT EXISTS field_organize (
    pkey          BIGSERIAL    PRIMARY KEY,
    user_pkey     INTEGER      NOT NULL,
    kind          VARCHAR(16)  NOT NULL,
    project_id    VARCHAR(32)  NOT NULL,
    project_name  TEXT,
    request       JSONB        NOT NULL,
    status        VARCHAR(16)  NOT NULL DEFAULT 'queued',
    stage         VARCHAR(32),
    done_count    INTEGER      NOT NULL DEFAULT 0,
    total_count   INTEGER      NOT NULL DEFAULT 0,
    message       TEXT,
    record        JSONB,
    result        JSONB,
    version_uuid  VARCHAR(64),
    undo_of       BIGINT,
    undone_by     BIGINT,
    created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
    started_at    TIMESTAMPTZ,
    heartbeat     TIMESTAMPTZ,
    finished_at   TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS field_organize_user_idx ON field_organize (user_pkey, created_at);
CREATE INDEX IF NOT EXISTS field_organize_project_idx ON field_organize (user_pkey, project_id, pkey);

GRANT SELECT, INSERT, UPDATE, DELETE ON field_organize TO strabodbuser;
GRANT USAGE, SELECT ON SEQUENCE field_organize_pkey_seq TO strabodbuser;

-- -----------------------------------------------------------------------------
-- field_rename   one row per project or dataset renamed on My Field Data
--                (includes/fieldrename/, /field_rename). The name itself is
--                changed at once; the row is the note of who renamed what, and
--                the job of the background worker that writes the new name
--                into the search text of every spot (PG mirror keywords and
--                the search index).
--                It is also the note and job of "Move Dataset" (a dataset moved
--                to another project, includes/fieldmove/, /field_move): the
--                move itself is made at once, the worker rewrites the spots'
--                mirror rows, search rows and sample links for the new project.
--   kind         project | dataset | move
--   item_id      the project's or the dataset's id
--   project_id   the project (for a move: the project the dataset went to)
--   from_project_id  for a move: the project the dataset came from
--   old_name / new_name  for a move: the names of those two projects
--   status       queued | running | done | failed   (of the search text refresh)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS field_rename (
    pkey          BIGSERIAL    PRIMARY KEY,
    user_pkey     INTEGER      NOT NULL,
    kind          VARCHAR(16)  NOT NULL,
    item_id       VARCHAR(32)  NOT NULL,
    project_id    VARCHAR(32)  NOT NULL,
    from_project_id VARCHAR(32),
    old_name      TEXT,
    new_name      TEXT         NOT NULL,
    status        VARCHAR(16)  NOT NULL DEFAULT 'queued',
    done_count    INTEGER      NOT NULL DEFAULT 0,
    total_count   INTEGER      NOT NULL DEFAULT 0,
    message       TEXT,
    created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
    started_at    TIMESTAMPTZ,
    finished_at   TIMESTAMPTZ
);

ALTER TABLE field_rename ADD COLUMN IF NOT EXISTS from_project_id VARCHAR(32);

CREATE INDEX IF NOT EXISTS field_rename_user_idx ON field_rename (user_pkey, created_at);

GRANT SELECT, INSERT, UPDATE, DELETE ON field_rename TO strabodbuser;
GRANT USAGE, SELECT ON SEQUENCE field_rename_pkey_seq TO strabodbuser;
