ALTER TABLE leave_requests
    ADD COLUMN IF NOT EXISTS leave_scope varchar(24) NOT NULL DEFAULT 'full_day',
    ADD COLUMN IF NOT EXISTS start_at timestamptz,
    ADD COLUMN IF NOT EXISTS end_at timestamptz;

ALTER TABLE organization_settings
    ADD COLUMN IF NOT EXISTS late_grace_mode varchar(24) NOT NULL DEFAULT 'grace_only',
    ADD COLUMN IF NOT EXISTS early_leave_grace_minutes integer NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS count_leave_as_worked_for_ot boolean NOT NULL DEFAULT false;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'chk_leave_requests_scope'
    ) THEN
        ALTER TABLE leave_requests
            ADD CONSTRAINT chk_leave_requests_scope
            CHECK (leave_scope IN ('full_day', 'morning', 'afternoon', 'custom_window'));
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'chk_org_settings_late_grace_mode'
    ) THEN
        ALTER TABLE organization_settings
            ADD CONSTRAINT chk_org_settings_late_grace_mode
            CHECK (late_grace_mode IN ('grace_only', 'strict_after_grace'));
    END IF;
END
$$;