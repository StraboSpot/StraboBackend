-- =============================================================================
-- File: sql/field_deletions_template.sql
-- Description: Lets field_deletions record deletes of templates
--              (db/controllers/ProjectDeletionsController.php, type "template";
--              item_id = template id).
--
-- Apply (dev or prod), idempotent / safe to re-run:
--   cat sql/field_deletions_template.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
--
-- Apply BEFORE pulling the code that uses it (without it a template delete is
-- offered by the server and then not recorded). The check only widens, so the
-- code from before it goes on working.
-- =============================================================================

BEGIN;
ALTER TABLE field_deletions DROP CONSTRAINT IF EXISTS field_deletions_item_type_check;
ALTER TABLE field_deletions ADD CONSTRAINT field_deletions_item_type_check
    CHECK (item_type IN ('report','tag','tag_spot','spot','template'));
COMMIT;
