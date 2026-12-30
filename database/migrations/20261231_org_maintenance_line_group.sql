ALTER TABLE public.organizations
    ADD COLUMN IF NOT EXISTS maintenance_line_group_id VARCHAR(128);

CREATE INDEX IF NOT EXISTS idx_organizations_maintenance_line_group
    ON public.organizations (maintenance_line_group_id)
    WHERE maintenance_line_group_id IS NOT NULL;
