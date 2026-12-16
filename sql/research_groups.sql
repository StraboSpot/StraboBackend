-- Research Groups (2026-12-14).
--
-- A Research Group is a lab: one owner, optional managers, and members with a
-- permission level (editor, contributor, viewer). Everyone but a viewer can add
-- projects they own to the group, and every active member then works in those
-- projects at their level. A member's level can differ on one project
-- (project_access), including no access at all.
--
-- Projects keep their own owner (straboexp.project.userpkey and so on); the
-- group only grants access. The app column lets StraboField and StraboMicro
-- projects join later without a schema change. StraboExperimental is first.
--
-- Deploy: apply BEFORE pulling the code that references it, as postgres.
-- Safe to run more than once:
--   docker exec -i strabo-postgres psql -U postgres -d strabospot \
--     -v ON_ERROR_STOP=1 < sql/research_groups.sql

CREATE SCHEMA IF NOT EXISTS strabogroups;

CREATE TABLE IF NOT EXISTS strabogroups.groups (
	id          serial PRIMARY KEY,
	uuid        varchar NOT NULL UNIQUE,
	name        varchar NOT NULL,
	description text NOT NULL DEFAULT '',
	created_by  integer NOT NULL REFERENCES public.users(pkey),
	created_at  timestamptz NOT NULL DEFAULT now(),
	modified_at timestamptz NOT NULL DEFAULT now(),
	-- A deleted group is kept (its member and project rows too) and grants nothing.
	deleted_at  timestamptz,
	deleted_by  integer REFERENCES public.users(pkey)
);

CREATE TABLE IF NOT EXISTS strabogroups.members (
	id              serial PRIMARY KEY,
	group_id        integer NOT NULL REFERENCES strabogroups.groups(id) ON DELETE CASCADE,
	user_pkey       integer NOT NULL REFERENCES public.users(pkey),
	role            varchar NOT NULL,
	state           varchar NOT NULL,
	invited_by      integer REFERENCES public.users(pkey),
	invited_at      timestamptz NOT NULL DEFAULT now(),
	responded_at    timestamptz,
	removed_at      timestamptz,
	removed_by      integer REFERENCES public.users(pkey),
	role_changed_at timestamptz,
	invite_token    varchar,
	CONSTRAINT members_group_user_key UNIQUE (group_id, user_pkey),
	CONSTRAINT members_role_check CHECK (role IN ('owner', 'manager', 'editor', 'contributor', 'viewer')),
	-- removed = taken out by the owner or a manager; left = went on their own
	CONSTRAINT members_state_check CHECK (state IN ('invited', 'active', 'declined', 'removed', 'left'))
);

CREATE UNIQUE INDEX IF NOT EXISTS members_one_owner
	ON strabogroups.members (group_id) WHERE role = 'owner' AND state = 'active';
CREATE INDEX IF NOT EXISTS members_user_open
	ON strabogroups.members (user_pkey) WHERE state IN ('active', 'invited');

-- A project sits in at most one group. project_id is text because the three
-- applications name their projects differently. StraboExperimental: the
-- project's uuid (its pkey changes when a version is restored, the uuid stays).
CREATE TABLE IF NOT EXISTS strabogroups.projects (
	id         serial PRIMARY KEY,
	group_id   integer NOT NULL REFERENCES strabogroups.groups(id) ON DELETE CASCADE,
	app        varchar NOT NULL,
	project_id varchar NOT NULL,
	added_by   integer NOT NULL REFERENCES public.users(pkey),
	added_at   timestamptz NOT NULL DEFAULT now(),
	CONSTRAINT projects_app_project_key UNIQUE (app, project_id),
	CONSTRAINT projects_app_check CHECK (app IN ('experimental', 'field', 'micro'))
);

CREATE INDEX IF NOT EXISTS projects_group ON strabogroups.projects (group_id);

-- One member's level on one project, where it differs from their level in the
-- group. Rows go away with the project's place in the group.
CREATE TABLE IF NOT EXISTS strabogroups.project_access (
	id               serial PRIMARY KEY,
	group_project_id integer NOT NULL REFERENCES strabogroups.projects(id) ON DELETE CASCADE,
	user_pkey        integer NOT NULL REFERENCES public.users(pkey),
	access           varchar NOT NULL,
	set_by           integer NOT NULL REFERENCES public.users(pkey),
	set_at           timestamptz NOT NULL DEFAULT now(),
	CONSTRAINT project_access_project_user_key UNIQUE (group_project_id, user_pkey),
	CONSTRAINT project_access_check CHECK (access IN ('editor', 'contributor', 'viewer', 'none', 'default'))
);

-- 'default' = set back to the group role. The project's owner and the group's
-- owner both set levels, so the row stays to say who did that and when.
ALTER TABLE strabogroups.project_access DROP CONSTRAINT IF EXISTS project_access_check;
ALTER TABLE strabogroups.project_access ADD CONSTRAINT project_access_check
	CHECK (access IN ('editor', 'contributor', 'viewer', 'none', 'default'));

GRANT USAGE ON SCHEMA strabogroups TO strabodbuser;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA strabogroups TO strabodbuser;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA strabogroups TO strabodbuser;

-- StraboExperimental in groups. An experiment always belongs to its project's
-- owner (userpkey, as before); these two say which person entered it and who
-- saved it last, so a Contributor can be held to their own experiments and a
-- refused save can name who saved first. NULL = the project's owner.
ALTER TABLE straboexp.experiment
	ADD COLUMN IF NOT EXISTS created_by  integer REFERENCES public.users(pkey),
	ADD COLUMN IF NOT EXISTS modified_by integer REFERENCES public.users(pkey);

-- Two people in one experiment (12-14). A save from the web app carries only
-- the sections the person changed; a section someone else changed in the
-- meantime is refused, the others are saved.
-- section_meta: who saved each section last, {"daq": {"by": 12, "at": "..."}},
-- so a refused section can name the person. Missing = modified_by.
ALTER TABLE straboexp.experiment
	ADD COLUMN IF NOT EXISTS section_meta jsonb;

-- Who has an experiment open for editing right now ("Maria is editing this").
-- A row is kept fresh by the edit page while it is open; old rows mean nothing.
CREATE TABLE IF NOT EXISTS straboexp.experiment_editing (
	experiment_pkey integer NOT NULL REFERENCES straboexp.experiment(pkey) ON DELETE CASCADE,
	user_pkey       integer NOT NULL REFERENCES public.users(pkey),
	opened_at       timestamptz NOT NULL DEFAULT now(),
	seen_at         timestamptz NOT NULL DEFAULT now(),
	PRIMARY KEY (experiment_pkey, user_pkey)
);

-- What happened between people, to count it later instead of guessing:
--   collision  a section's save was refused (section; by_user = the refused
--              person; other_user / other_at = who had saved it and when)
--   deleted    an experiment was deleted (by_user), so that a save from a page
--              still open on it can say so
-- No foreign keys to the experiment or project: both may be gone.
CREATE TABLE IF NOT EXISTS straboexp.collab_log (
	id               bigserial PRIMARY KEY,
	at               timestamptz NOT NULL DEFAULT now(),
	kind             varchar NOT NULL,
	project_uuid     varchar,
	experiment_pkey  integer,
	experiment_uuid  varchar,
	experiment_id    varchar,
	section          varchar,
	by_user          integer,
	other_user       integer,
	other_at         timestamptz,
	CONSTRAINT collab_log_kind_check CHECK (kind IN ('collision', 'deleted'))
);
CREATE INDEX IF NOT EXISTS collab_log_experiment ON straboexp.collab_log (experiment_pkey, kind);
CREATE INDEX IF NOT EXISTS collab_log_at ON straboexp.collab_log (at);

GRANT SELECT, INSERT, UPDATE, DELETE ON straboexp.experiment_editing, straboexp.collab_log TO strabodbuser;
GRANT USAGE, SELECT ON SEQUENCE straboexp.collab_log_id_seq TO strabodbuser;

-- Direct collaborators on one StraboExperimental project (12-15): the usual
-- "work on this with one colleague", without a research group. A project is
-- shared one way only, with collaborators or through a group; the code keeps
-- that rule (experimental/lib/ExpCollab.php, RgProjects::add). Named by the
-- project's uuid, like strabogroups.projects.
CREATE TABLE IF NOT EXISTS straboexp.collaborators (
	id           serial PRIMARY KEY,
	project_uuid varchar NOT NULL,
	user_pkey    integer NOT NULL REFERENCES public.users(pkey),
	role         varchar NOT NULL,
	state        varchar NOT NULL,
	invited_by   integer REFERENCES public.users(pkey),
	invited_at   timestamptz NOT NULL DEFAULT now(),
	responded_at timestamptz,
	removed_at   timestamptz,
	invite_token varchar,
	CONSTRAINT collaborators_project_user_key UNIQUE (project_uuid, user_pkey),
	CONSTRAINT collaborators_role_check CHECK (role IN ('editor', 'contributor', 'viewer')),
	-- removed = taken out by the owner; left = went on their own
	CONSTRAINT collaborators_state_check CHECK (state IN ('invited', 'active', 'declined', 'removed', 'left'))
);
CREATE INDEX IF NOT EXISTS collaborators_user_open
	ON straboexp.collaborators (user_pkey) WHERE state IN ('active', 'invited');

GRANT SELECT, INSERT, UPDATE, DELETE ON straboexp.collaborators TO strabodbuser;
GRANT USAGE, SELECT ON SEQUENCE straboexp.collaborators_id_seq TO strabodbuser;

-- Samples of other people in an experiment (12-15). sample_owner = the account
-- the StraboSamples sample belongs to, when that is not the experiment's
-- owner; NULL = the experiment's owner.
ALTER TABLE straboexp.sample
	ADD COLUMN IF NOT EXISTS sample_owner integer REFERENCES public.users(pkey);

-- StraboSamples ids are text: samples from StraboField have number ids, which
-- a uuid column cannot hold, so linking one was silently dropped.
DO $$
BEGIN
	IF (SELECT data_type FROM information_schema.columns
	     WHERE table_schema = 'straboexp' AND table_name = 'sample' AND column_name = 'strabo_id') = 'uuid' THEN
		ALTER TABLE straboexp.sample ALTER COLUMN strabo_id TYPE text USING strabo_id::text;
	END IF;
END $$;

-- The group keeps a copy of a member's project when it leaves the group
-- (12-15; experimental/lib/ExpProjectCopy.php). One row per copy: what it was
-- copied from and why. No foreign key to the projects: the original may be
-- deleted later, and the copy still says where it came from.
CREATE TABLE IF NOT EXISTS strabogroups.project_copies (
	id                serial PRIMARY KEY,
	app               varchar NOT NULL,
	source_project_id varchar NOT NULL,
	source_owner      integer NOT NULL REFERENCES public.users(pkey),
	copy_project_id   varchar NOT NULL,
	copy_owner        integer NOT NULL REFERENCES public.users(pkey),
	group_id          integer REFERENCES strabogroups.groups(id) ON DELETE SET NULL,
	-- left, removed, account = the member's account was closed, taken_out = by
	-- the project's owner, released = by the group's owner
	reason            varchar NOT NULL,
	made_by           integer REFERENCES public.users(pkey),
	made_at           timestamptz NOT NULL DEFAULT now(),
	CONSTRAINT project_copies_copy_key UNIQUE (app, copy_project_id),
	CONSTRAINT project_copies_reason_check CHECK (reason IN ('left', 'removed', 'account', 'taken_out', 'released'))
);
CREATE INDEX IF NOT EXISTS project_copies_source ON strabogroups.project_copies (app, source_project_id);

-- Has someone other than the project's owner worked in it while it was in the
-- group? Then the group keeps a copy when its owner takes it out.
ALTER TABLE strabogroups.projects
	ADD COLUMN IF NOT EXISTS others_worked boolean NOT NULL DEFAULT false;

GRANT SELECT, INSERT, UPDATE, DELETE ON strabogroups.project_copies TO strabodbuser;
GRANT USAGE, SELECT ON SEQUENCE strabogroups.project_copies_id_seq TO strabodbuser;
