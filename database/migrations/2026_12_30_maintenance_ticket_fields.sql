ALTER TABLE public.maintenance_requests ADD COLUMN IF NOT EXISTS ticket_code varchar(32);
ALTER TABLE public.maintenance_requests ADD COLUMN IF NOT EXISTS resolution_note text;
CREATE INDEX IF NOT EXISTS idx_maintenance_org_ticket_code ON public.maintenance_requests (organization_id, ticket_code);
