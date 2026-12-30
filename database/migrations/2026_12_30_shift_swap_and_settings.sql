BEGIN;

ALTER TABLE public.organization_settings
  ADD COLUMN IF NOT EXISTS allow_shift_swap boolean NOT NULL DEFAULT true,
  ADD COLUMN IF NOT EXISTS shift_swap_requires_manager boolean NOT NULL DEFAULT true,
  ADD COLUMN IF NOT EXISTS shift_swap_min_hours integer NOT NULL DEFAULT 12,
  ADD COLUMN IF NOT EXISTS timeclock_cooldown_seconds integer NOT NULL DEFAULT 60;

ALTER TABLE public.organization_settings
  DROP CONSTRAINT IF EXISTS chk_org_shift_swap_min_hours_nonneg;

ALTER TABLE public.organization_settings
  ADD CONSTRAINT chk_org_shift_swap_min_hours_nonneg CHECK (shift_swap_min_hours >= 0);

CREATE TABLE IF NOT EXISTS public.shift_swap_requests (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  organization_id uuid NOT NULL REFERENCES public.organizations(id) ON DELETE CASCADE,
  requester_schedule_id uuid NOT NULL REFERENCES public.employee_schedules(id) ON DELETE CASCADE,
  requester_employee_id uuid NOT NULL REFERENCES public.employees(id) ON DELETE CASCADE,
  target_employee_id uuid NOT NULL REFERENCES public.employees(id) ON DELETE CASCADE,
  target_schedule_id uuid REFERENCES public.employee_schedules(id) ON DELETE SET NULL,
  status character varying(32) NOT NULL DEFAULT 'pending_peer',
  reason text,
  peer_responded_at timestamp with time zone,
  manager_approved_by uuid REFERENCES public.employees(id) ON DELETE SET NULL,
  manager_responded_at timestamp with time zone,
  created_at timestamp with time zone NOT NULL DEFAULT now(),
  updated_at timestamp with time zone NOT NULL DEFAULT now(),
  CONSTRAINT chk_shift_swap_different_employee CHECK (requester_employee_id <> target_employee_id),
  CONSTRAINT chk_shift_swap_status CHECK (
    status IN ('pending_peer', 'pending_manager', 'approved', 'rejected', 'cancelled')
  )
);

ALTER TABLE public.shift_swap_requests
  DROP CONSTRAINT IF EXISTS chk_shift_swap_min_hours_nonneg;

CREATE UNIQUE INDEX IF NOT EXISTS uq_shift_swap_active_requester_schedule
  ON public.shift_swap_requests (requester_schedule_id)
  WHERE status IN ('pending_peer', 'pending_manager');

CREATE INDEX IF NOT EXISTS idx_shift_swap_org_status
  ON public.shift_swap_requests (organization_id, status, created_at DESC);

COMMIT;