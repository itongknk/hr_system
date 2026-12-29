ALTER TABLE organizations
    ADD COLUMN IF NOT EXISTS status varchar(24) NOT NULL DEFAULT 'active',
    ADD COLUMN IF NOT EXISTS plan_code varchar(32) NOT NULL DEFAULT 'starter',
    ADD COLUMN IF NOT EXISTS max_branches int NOT NULL DEFAULT 3,
    ADD COLUMN IF NOT EXISTS max_employees int NOT NULL DEFAULT 25,
    ADD COLUMN IF NOT EXISTS drive_export_daily_limit int NOT NULL DEFAULT 5,
    ADD COLUMN IF NOT EXISTS suspended_at timestamptz,
    ADD COLUMN IF NOT EXISTS expires_at timestamptz;

CREATE TABLE IF NOT EXISTS tenant_onboarding_requests (
    id                      uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    requested_org_name      varchar(160) NOT NULL,
    requested_slug          varchar(80) NOT NULL,
    contact_name            varchar(120) NOT NULL,
    contact_email           varchar(160),
    contact_phone           varchar(40),
    applicant_line_user_id  varchar(64) NOT NULL,
    estimated_employees     int NOT NULL DEFAULT 10,
    plan_code               varchar(32) NOT NULL DEFAULT 'starter',
    status                  varchar(24) NOT NULL DEFAULT 'pending_review',
    review_note             text,
    reviewed_by_actor_ref   varchar(128),
    reviewed_at             timestamptz,
    provisioned_org_id      uuid REFERENCES organizations(id),
    created_at              timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT chk_onboarding_status
        CHECK (status IN ('pending_review', 'approved', 'rejected', 'provisioned'))
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_onboarding_slug_active
    ON tenant_onboarding_requests (lower(requested_slug))
    WHERE status IN ('pending_review', 'approved', 'provisioned');

CREATE INDEX IF NOT EXISTS idx_onboarding_status_created
    ON tenant_onboarding_requests (status, created_at DESC);