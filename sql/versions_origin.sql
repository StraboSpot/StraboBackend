-- Which versions were saved before an edit in the web app ('web'); null for all others.
-- Read and written by createVersionBeforeWebEdit() in db/strabospotclass.php.
-- Adding it changes no row, and the code before 2026-12-27 does not look at it.
ALTER TABLE versions ADD COLUMN IF NOT EXISTS origin varchar(16);
