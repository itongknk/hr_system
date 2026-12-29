CREATE TABLE IF NOT EXISTS drive_export_jobs (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id     uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    requested_by        uuid NOT NULL REFERENCES employees(id),
    export_scope        varchar(32) NOT NULL DEFAULT 'time_logs',
    date_from           date NOT NULL,
    date_to             date NOT NULL,
    status              varchar(24) NOT NULL DEFAULT 'queued',
    attempts            int NOT NULL DEFAULT 0,
    max_attempts        int NOT NULL DEFAULT 5,
    next_run_at         timestamptz NOT NULL DEFAULT now(),
    locked_at           timestamptz,
    drive_folder_id     varchar(128),
    drive_file_id       varchar(128),
    drive_web_link      text,
    checksum_sha256     char(64),
    error_message       text,
    created_at          timestamptz NOT NULL DEFAULT now(),
    completed_at        timestamptz,
    CONSTRAINT chk_drive_export_status
        CHECK (status IN ('queued', 'processing', 'completed', 'failed')),
    CONSTRAINT chk_drive_export_scope
        CHECK (export_scope IN ('time_logs', 'leave_requests', 'full_bundle'))
);

CREATE INDEX IF NOT EXISTS idx_drive_export_jobs_poll
    ON drive_export_jobs (status, next_run_at, created_at);

CREATE INDEX IF NOT EXISTS idx_drive_export_jobs_org_date
    ON drive_export_jobs (organization_id, created_at DESC);