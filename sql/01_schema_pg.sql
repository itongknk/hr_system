CREATE EXTENSION IF NOT EXISTS pgcrypto;

CREATE TABLE IF NOT EXISTS organizations (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    code            varchar(50) NOT NULL UNIQUE,
    name            varchar(255) NOT NULL,
    is_active       boolean NOT NULL DEFAULT true,
    timezone        varchar(64) NOT NULL DEFAULT 'Asia/Bangkok',
    created_at      timestamptz NOT NULL DEFAULT now(),
    updated_at      timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS organization_line_channels (
    id                      uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id         uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    channel_name            varchar(120) NOT NULL,
    channel_secret_enc      text NOT NULL,
    channel_token_enc       text NOT NULL,
    liff_id                 varchar(120),
    is_primary              boolean NOT NULL DEFAULT true,
    is_active               boolean NOT NULL DEFAULT true,
    created_at              timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS branches (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    code            varchar(50) NOT NULL,
    name            varchar(255) NOT NULL,
    latitude        numeric(10,7),
    longitude       numeric(10,7),
    radius_meters   integer NOT NULL DEFAULT 100,
    is_active       boolean NOT NULL DEFAULT true,
    UNIQUE (organization_id, code),
    UNIQUE (organization_id, id)
);

CREATE TABLE IF NOT EXISTS departments (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    name            varchar(150) NOT NULL,
    is_active       boolean NOT NULL DEFAULT true,
    UNIQUE (organization_id, name)
);

CREATE TABLE IF NOT EXISTS shifts (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id     uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    name                varchar(120) NOT NULL,
    start_time          time NOT NULL,
    end_time            time NOT NULL,
    grace_late_minutes  integer NOT NULL DEFAULT 0,
    is_overnight        boolean NOT NULL DEFAULT false,
    is_active           boolean NOT NULL DEFAULT true,
    UNIQUE (organization_id, id)
);

CREATE TABLE IF NOT EXISTS employees (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id     uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    employee_code       varchar(64) NOT NULL,
    line_user_id        varchar(100),
    full_name           varchar(255) NOT NULL,
    role_code           varchar(32) NOT NULL CHECK (role_code IN ('super_admin','org_admin','hr','manager','employee')),
    department_id       uuid REFERENCES departments(id) ON DELETE SET NULL,
    default_branch_id   uuid,
    default_shift_id    uuid,
    allow_multi_branch  boolean NOT NULL DEFAULT false,
    status              varchar(32) NOT NULL DEFAULT 'pending',
    created_at          timestamptz NOT NULL DEFAULT now(),
    updated_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (organization_id, employee_code),
    UNIQUE (organization_id, id),
    CONSTRAINT fk_emp_branch FOREIGN KEY (organization_id, default_branch_id)
        REFERENCES branches(organization_id, id) ON DELETE SET NULL,
    CONSTRAINT fk_emp_shift FOREIGN KEY (organization_id, default_shift_id)
        REFERENCES shifts(organization_id, id) ON DELETE SET NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_employees_org_line
    ON employees (organization_id, line_user_id)
    WHERE line_user_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS employee_allowed_branches (
    organization_id uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    employee_id     uuid NOT NULL,
    branch_id       uuid NOT NULL,
    is_primary      boolean NOT NULL DEFAULT false,
    PRIMARY KEY (organization_id, employee_id, branch_id),
    FOREIGN KEY (organization_id, employee_id) REFERENCES employees(organization_id, id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS employee_schedules (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    employee_id     uuid NOT NULL,
    work_date       date NOT NULL,
    branch_id       uuid,
    shift_id        uuid,
    is_day_off      boolean NOT NULL DEFAULT false,
    note            text,
    updated_by      uuid,
    UNIQUE (organization_id, employee_id, work_date),
    FOREIGN KEY (organization_id, employee_id) REFERENCES employees(organization_id, id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id) ON DELETE SET NULL,
    FOREIGN KEY (organization_id, shift_id) REFERENCES shifts(organization_id, id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS time_logs (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    employee_id     uuid NOT NULL,
    branch_id       uuid,
    log_type        varchar(16) NOT NULL CHECK (log_type IN ('check_in','check_out','break_start','break_end')),
    logged_at       timestamptz NOT NULL,
    latitude        numeric(10,7),
    longitude       numeric(10,7),
    photo_key       text,
    source          varchar(32) NOT NULL DEFAULT 'line_liff',
    status          varchar(32) NOT NULL DEFAULT 'valid',
    created_at      timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (organization_id, employee_id) REFERENCES employees(organization_id, id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_time_logs_org_emp_time ON time_logs (organization_id, employee_id, logged_at DESC);

CREATE TABLE IF NOT EXISTS employee_leave_quotas (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    employee_id     uuid NOT NULL,
    leave_type      varchar(64) NOT NULL,
    quota_year      integer NOT NULL,
    total_days      numeric(5,2) NOT NULL DEFAULT 0,
    used_days       numeric(5,2) NOT NULL DEFAULT 0,
    UNIQUE (organization_id, employee_id, leave_type, quota_year),
    FOREIGN KEY (organization_id, employee_id) REFERENCES employees(organization_id, id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS leave_requests (
    id                      uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id         uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    employee_id             uuid NOT NULL,
    leave_type              varchar(64) NOT NULL,
    start_date              date NOT NULL,
    end_date                date NOT NULL,
    days_count              numeric(5,2) NOT NULL,
    reason                  text,
    attachment_key          text,
    manager_status          varchar(24) NOT NULL DEFAULT 'pending',
    hr_status               varchar(24) NOT NULL DEFAULT 'pending',
    approved_by_employee_id uuid,
    is_locked               boolean NOT NULL DEFAULT false,
    created_at              timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (organization_id, employee_id) REFERENCES employees(organization_id, id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id, approved_by_employee_id) REFERENCES employees(organization_id, id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS line_login_tokens (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    line_user_id    varchar(100) NOT NULL,
    token_hash      varchar(128) NOT NULL UNIQUE,
    expires_at      timestamptz NOT NULL,
    used_at         timestamptz,
    created_at      timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS report_export_logs (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id     uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    requested_by_id     uuid,
    report_type         varchar(64) NOT NULL,
    filters_json        jsonb NOT NULL DEFAULT '{}'::jsonb,
    created_at          timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (organization_id, requested_by_id) REFERENCES employees(organization_id, id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS organization_drive_connections (
    id                      uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id         uuid NOT NULL UNIQUE REFERENCES organizations(id) ON DELETE CASCADE,
    auth_mode               varchar(24) NOT NULL CHECK (auth_mode IN ('service_account','oauth_user')),
    account_email           varchar(255),
    credentials_enc         text NOT NULL,
    root_folder_id          varchar(128) NOT NULL,
    folder_map_json         jsonb NOT NULL DEFAULT '{}'::jsonb,
    is_enabled              boolean NOT NULL DEFAULT true,
    last_verified_at        timestamptz,
    updated_by_employee_id  uuid,
    created_at              timestamptz NOT NULL DEFAULT now(),
    updated_at              timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (organization_id, updated_by_employee_id)
        REFERENCES employees(organization_id, id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS drive_export_jobs (
    id                      uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id         uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    requested_by_id         uuid,
    report_type             varchar(64) NOT NULL,
    period_start            date,
    period_end              date,
    file_name               varchar(255) NOT NULL,
    mime_type               varchar(120) NOT NULL,
    drive_file_id           varchar(128),
    drive_web_view_link     text,
    file_sha256             varchar(64),
    status                  varchar(24) NOT NULL DEFAULT 'queued'
                            CHECK (status IN ('queued','uploading','uploaded','failed')),
    retry_count             integer NOT NULL DEFAULT 0,
    error_message           text,
    created_at              timestamptz NOT NULL DEFAULT now(),
    completed_at            timestamptz,
    FOREIGN KEY (organization_id, requested_by_id)
        REFERENCES employees(organization_id, id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_drive_jobs_org_status ON drive_export_jobs (organization_id, status, created_at DESC);

CREATE TABLE IF NOT EXISTS audit_logs (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id     uuid REFERENCES organizations(id) ON DELETE CASCADE,
    actor_employee_id   uuid,
    action              varchar(100) NOT NULL,
    entity_type         varchar(64) NOT NULL,
    entity_id           uuid,
    old_values          jsonb,
    new_values          jsonb,
    ip_address          inet,
    created_at          timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_audit_logs_entity ON audit_logs (organization_id, entity_type, entity_id, created_at DESC);

CREATE TABLE IF NOT EXISTS security_events (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id     uuid REFERENCES organizations(id) ON DELETE SET NULL,
    actor_employee_id   uuid,
    event_type          varchar(80) NOT NULL,
    severity            varchar(16) NOT NULL DEFAULT 'info'
                        CHECK (severity IN ('info','warning','critical')),
    request_path        text,
    ip_address          inet,
    metadata_json       jsonb NOT NULL DEFAULT '{}'::jsonb,
    created_at          timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_security_events_org_time ON security_events (organization_id, created_at DESC);
