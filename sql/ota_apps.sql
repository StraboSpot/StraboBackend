-- =============================================================================
-- File: sql/ota_apps.sql
-- Description: The update server (/ota/) serves more than one app (OTA_APPS in
--              includes/config.inc.php; includes/ota/Ota.php). Every release,
--              install row and crash report belongs to one app; everything
--              that existed before belongs to 'main', the app at /ota/ itself.
--
--              ota_asset_apps      which app uploaded which stored file. Files
--                                  are kept once by their hash, but an app only
--                                  knows of the files it uploaded itself.
--              ota_releases.update_id is unique per app (was unique overall).
--
-- Apply AFTER sql/ota.sql and BEFORE pulling the code that uses it. Idempotent,
-- and the code from before it keeps working with it in place (the new columns
-- have defaults):
--   cat sql/ota_apps.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
-- =============================================================================

ALTER TABLE ota_releases      ADD COLUMN IF NOT EXISTS app VARCHAR(24) NOT NULL DEFAULT 'main';
ALTER TABLE ota_daily_clients ADD COLUMN IF NOT EXISTS app VARCHAR(24) NOT NULL DEFAULT 'main';
ALTER TABLE ota_fatal_errors  ADD COLUMN IF NOT EXISTS app VARCHAR(24) NOT NULL DEFAULT 'main';

CREATE INDEX IF NOT EXISTS ota_releases_pick_app
    ON ota_releases (app, platform, runtime_version, channel, created_at DESC, pkey DESC);

ALTER TABLE ota_releases DROP CONSTRAINT IF EXISTS ota_releases_update_id_key;
CREATE UNIQUE INDEX IF NOT EXISTS ota_releases_app_update_id ON ota_releases (app, update_id);

CREATE TABLE IF NOT EXISTS ota_asset_apps (
    sha256  CHAR(64)    NOT NULL REFERENCES ota_assets(sha256) ON DELETE CASCADE,
    app     VARCHAR(24) NOT NULL,
    PRIMARY KEY (sha256, app)
);
INSERT INTO ota_asset_apps (sha256, app) SELECT sha256, 'main' FROM ota_assets ON CONFLICT DO NOTHING;

GRANT SELECT, INSERT, UPDATE, DELETE ON ota_asset_apps TO strabodbuser;
