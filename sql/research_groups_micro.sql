-- StraboMicro projects in Research Groups (2026-12-29).
--
-- A research group fills in the member list StraboMicro already uses
-- (strabomicro.micro_members), so the app needs no change. group_id says that
-- a person is on a project's list through that group: set only while the row
-- is active, cleared when the group's access ends. Rows without it were made
-- by hand (invitations, join links, the owner) and the group never changes them.
-- No foreign key: a group is never deleted for good by the site, and losing
-- the mark would turn a group's row into one made by hand.
--
-- Written by microsync/lib/MsGroups.php; tools: researchgroups/tools/check_micro.php.
--
-- Deploy: apply BEFORE pulling the code that references it, as postgres.
-- Additive and safe to run more than once:
--   docker exec -i strabo-postgres psql -U postgres -d strabospot \
--     -v ON_ERROR_STOP=1 < sql/research_groups_micro.sql

BEGIN;

ALTER TABLE strabomicro.micro_members
  ADD COLUMN IF NOT EXISTS group_id integer;

CREATE INDEX IF NOT EXISTS micro_members_group
  ON strabomicro.micro_members (group_id) WHERE group_id IS NOT NULL;

COMMIT;
