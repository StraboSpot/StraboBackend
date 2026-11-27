-- =============================================================================
-- File: sql/field_deletions_spot.sql
-- Description: Lets field_deletions hold explicit deletes of spots (item type
--              "spot", POST /db/projectDeletions, 2026-11-27), beside those of
--              memos, tags and tag memberships (sql/field_deletions.sql).
--
--              For a table made before 2026-11-27: widens the check on
--              item_type. A table made from today's sql/field_deletions.sql
--              already allows it (this file then changes nothing).
--
-- Apply (dev or prod), idempotent / safe to re-run:
--   cat sql/field_deletions_spot.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
--
-- DDL needs the superuser role on prod (-U postgres). Apply BEFORE pulling the
-- code that uses it (without it a spot delete is refused by the check and not
-- recorded; everything else works as before).
-- =============================================================================

BEGIN;
ALTER TABLE field_deletions DROP CONSTRAINT IF EXISTS field_deletions_item_type_check;
ALTER TABLE field_deletions ADD CONSTRAINT field_deletions_item_type_check
    CHECK (item_type IN ('report','tag','tag_spot','spot'));
COMMIT;
