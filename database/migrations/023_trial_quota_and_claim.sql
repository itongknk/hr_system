ALTER TABLE organizations
    ADD COLUMN IF NOT EXISTS trial_ends_at timestamptz,
    ADD COLUMN IF NOT EXISTS owner_line_user_id varchar(64),
    ADD COLUMN IF NOT EXISTS feature_flags jsonb NOT NULL DEFAULT '{}'::jsonb;

CREATE INDEX IF NOT EXISTS idx_organizations_status_trial_ends
    ON organizations (status, trial_ends_at);

CREATE UNIQUE INDEX IF NOT EXISTS uq_organizations_trial_owner_line
    ON organizations (owner_line_user_id)
    WHERE owner_line_user_id IS NOT NULL AND status IN ('trial', 'active');