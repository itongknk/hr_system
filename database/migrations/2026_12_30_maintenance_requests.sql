CREATE TABLE IF NOT EXISTS public.maintenance_requests (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id uuid NOT NULL REFERENCES public.organizations(id) ON DELETE CASCADE,
    branch_id uuid REFERENCES public.branches(id) ON DELETE SET NULL,
    reporter_employee_id uuid REFERENCES public.employees(id) ON DELETE SET NULL,
    assigned_employee_id uuid REFERENCES public.employees(id) ON DELETE SET NULL,
    title varchar(200) NOT NULL,
    category varchar(64) NOT NULL DEFAULT 'general',
    priority varchar(20) NOT NULL DEFAULT 'normal',
    status varchar(24) NOT NULL DEFAULT 'open',
    description text,
    resolved_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT chk_maintenance_priority CHECK (priority IN ('low', 'normal', 'high', 'urgent')),
    CONSTRAINT chk_maintenance_status CHECK (status IN ('open', 'in_progress', 'resolved', 'closed'))
);

CREATE INDEX IF NOT EXISTS idx_maintenance_org_status
    ON public.maintenance_requests (organization_id, status, created_at DESC);