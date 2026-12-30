DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'fk_maint_req_assigned_emp'
    ) THEN
        ALTER TABLE public.maintenance_requests
            ADD CONSTRAINT fk_maint_req_assigned_emp
            FOREIGN KEY (assigned_employee_id) REFERENCES public.employees(id) ON DELETE SET NULL
            NOT VALID;
    END IF;
END $$;

CREATE INDEX IF NOT EXISTS idx_maint_req_org_assigned_status
    ON public.maintenance_requests (organization_id, assigned_employee_id, status);

CREATE INDEX IF NOT EXISTS idx_maint_req_org_asset
    ON public.maintenance_requests (organization_id, asset_id);

CREATE INDEX IF NOT EXISTS idx_maint_req_org_category
    ON public.maintenance_requests (organization_id, category);
