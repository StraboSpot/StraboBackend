-- =============================================================================
-- File: sql/spot_delete_marks.sql
-- Description: Which versions a spot delete stands on, for clients with nearby
--              sharing (POST /db/projectDeletions spotMarks, 2026-11-24).
--
--              A deleted spot has no copy left on the server to carry the
--              version marker (the "rev" key clients put on what they upload).
--              A device that got a change to the spot from a nearby device and
--              then fetches the project could not tell whether the delete came
--              after that change, and kept the spot. The device that deleted
--              the spot now records the marker its delete stands on; the others
--              read it with GET /db/projectDeletions.
--
--              The marker is advice to clients only: the server deletes nothing
--              because of it (a spot is deleted by its dataset upload, as
--              before) and returns every mark it holds; a client ignores a mark
--              for a spot that is in the project.
--
--              spot_delete_marks  one row per project per spot id (the newest
--                                 mark sent replaces the one before).
--
-- Apply (dev or prod), idempotent / safe to re-run:
--   cat sql/spot_delete_marks.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
--
-- DDL needs the superuser role on prod (-U postgres); the GRANT at the end
-- gives the web user what it needs. Apply BEFORE pulling the code that uses it
-- (the code also works without the table: no marks are known or kept then).
-- =============================================================================

CREATE TABLE IF NOT EXISTS spot_delete_marks (
    strabo_project_id        VARCHAR(64)   NOT NULL,
    project_owner_user_pkey  INTEGER       NOT NULL,
    spot_id                  VARCHAR(64)   NOT NULL,
    mark                     VARCHAR(1024) NOT NULL,
    deleted_at               BIGINT        NOT NULL,   -- ms, the deleting device's clock
    deleted_by_user_pkey     INTEGER       NOT NULL,
    recorded_at              TIMESTAMPTZ   NOT NULL DEFAULT now(),
    PRIMARY KEY (strabo_project_id, project_owner_user_pkey, spot_id)
);

GRANT SELECT, INSERT, UPDATE, DELETE ON spot_delete_marks TO strabodbuser;
