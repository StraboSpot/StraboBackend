-- StraboField projects in Research Groups (2026-12-29).
--
-- A research group fills in the collaborator list StraboField already uses
-- (public.collaborators), so the apps need no change. group_id says that a
-- person is on a project's list through that group: set only while the row is
-- live, cleared when the group's access ends. Rows without it were made by
-- hand (invitations, guests let in from StraboField Lite) and the group leaves
-- them alone. No foreign key: a group is never deleted for good by the site,
-- and losing the mark would turn a group's row into one made by hand.
--
-- strabogroups.projects.project_id of a StraboField project is
-- "<owner's pkey>-<project id>": StraboField ids are unique per account only.
--
-- leave_*: a StraboField project others can change leaves its group some days
-- after somebody asked for it, so that unsent field work can still be uploaded.
-- leave_at says when; NULL = not leaving.
-- leave_copy NULL while leaving: a copy only if others worked in it by then. leave_half: the copy being made right
-- now, so that one a dead worker left half done is found and taken out.
--
-- Written by researchgroups/lib/RgField.php; tools: researchgroups/tools/
-- check_field.php and run_field_leaving.php (cron).
--
-- Deploy: apply BEFORE pulling the code that references it, as postgres.
-- Additive and safe to run more than once:
--   docker exec -i strabo-postgres psql -U postgres -d strabospot \
--     -v ON_ERROR_STOP=1 < sql/research_groups_field.sql

BEGIN;

ALTER TABLE public.collaborators
  ADD COLUMN IF NOT EXISTS group_id integer;

CREATE INDEX IF NOT EXISTS collaborators_group
  ON public.collaborators (group_id) WHERE group_id IS NOT NULL;

ALTER TABLE strabogroups.projects
  ADD COLUMN IF NOT EXISTS leave_at     timestamptz,
  ADD COLUMN IF NOT EXISTS leave_copy   boolean,
  ADD COLUMN IF NOT EXISTS leave_reason varchar,
  ADD COLUMN IF NOT EXISTS leave_by     integer REFERENCES public.users(pkey),
  ADD COLUMN IF NOT EXISTS leave_error  text,
  ADD COLUMN IF NOT EXISTS leave_half   varchar;

CREATE INDEX IF NOT EXISTS projects_leaving
  ON strabogroups.projects (leave_at) WHERE leave_at IS NOT NULL;

COMMIT;
