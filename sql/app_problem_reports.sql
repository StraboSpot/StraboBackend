-- =============================================================================
-- File: sql/app_problem_reports.sql
-- Description: Problem reports sent from the mobile app (2026-12-08).
--
--              A signed-in person writes what happened in the app; the app
--              sends it with its version, the device and (when the person
--              leaves that on) its recent log: POST /db/problemReport
--              (includes/AppProblemReport.php). The report is kept here and
--              mailed to $app_problem_report_to (includes/config.inc.php).
--
--              app_problem_reports  one row per report.
--                client_id   made by the app for each report, so a report sent
--                            twice (the answer was lost on the way) is kept once.
--                app_log     the app's recent log as sent (the last
--                            AppProblemReport::MAX_LOG characters), or NULL.
--                mailed_via  how the mail went: smtp | file | none | failed.
--
-- Apply (dev or prod), idempotent / safe to re-run:
--   cat sql/app_problem_reports.sql | docker exec -i strabo-postgres psql -U postgres -d strabospot
--
-- DDL needs the superuser role on prod (-U postgres); the GRANTs at the end
-- give the web user what it needs. Apply BEFORE pulling the code that uses it
-- (without the table the endpoint answers 503 and nothing else changes).
-- =============================================================================

CREATE TABLE IF NOT EXISTS app_problem_reports (
    pkey         BIGSERIAL    PRIMARY KEY,
    user_pkey    INTEGER      NOT NULL,
    client_id    VARCHAR(64)  NOT NULL,
    email        TEXT,
    name         TEXT,
    message      TEXT         NOT NULL,
    app          VARCHAR(60),
    app_version  VARCHAR(60),
    platform     VARCHAR(30),
    device       VARCHAR(120),
    os_version   VARCHAR(60),
    app_log      TEXT,
    created_at   TIMESTAMPTZ  NOT NULL DEFAULT now(),
    created_ip   VARCHAR(64),
    mailed_at    TIMESTAMPTZ,
    mailed_via   VARCHAR(10),
    UNIQUE (user_pkey, client_id)
);

CREATE INDEX IF NOT EXISTS app_problem_reports_user_idx ON app_problem_reports (user_pkey, created_at);

GRANT SELECT, INSERT, UPDATE, DELETE ON app_problem_reports TO strabodbuser;
GRANT USAGE, SELECT ON SEQUENCE app_problem_reports_pkey_seq TO strabodbuser;
