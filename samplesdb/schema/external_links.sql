-- ============================================================================
-- strabosamples.samples.external_links
-- ============================================================================
-- A sample's links to records in outside databases (MagIC, EarthChem and the
-- like), asked for by Ellen Nelson 2026-12-07. A list of {"name", "url"};
-- NULL when the sample has none. Checked and tidied by
-- samplesdb/lib/external_links.php before every write.
--
-- Adding a nullable column without a default does not rewrite the table.
-- Safe to run twice.

ALTER TABLE strabosamples.samples ADD COLUMN IF NOT EXISTS external_links JSONB;
