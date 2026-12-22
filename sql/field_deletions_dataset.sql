-- =============================================================================
-- File: sql/field_deletions_dataset.sql
-- Description: Lets field_deletions record deletes of datasets
--              (db/controllers/ProjectDeletionsController.php, type "dataset";
--              item_id = dataset id), and finds one by dataset id alone:
--              POST /db/dataset names no project.
--
-- Apply (dev or prod), idempotent / safe to re-run:
--   cat sql/field_deletions_dataset.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
--
-- Apply BEFORE pulling the code that uses it (without it a dataset delete is
-- offered by the server and then not recorded). The check only widens, so the
-- code from before it goes on working.
-- =============================================================================

BEGIN;
ALTER TABLE field_deletions DROP CONSTRAINT IF EXISTS field_deletions_item_type_check;
ALTER TABLE field_deletions ADD CONSTRAINT field_deletions_item_type_check
    CHECK (item_type IN ('report','tag','tag_spot','spot','template','dataset'));
CREATE INDEX IF NOT EXISTS field_deletions_dataset_idx ON field_deletions (item_id) WHERE item_type = 'dataset';
COMMIT;
