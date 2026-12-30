BEGIN;

CREATE TABLE IF NOT EXISTS public.organization_modules (
  organization_id uuid NOT NULL REFERENCES public.organizations(id) ON DELETE CASCADE,
  module_code character varying(50) NOT NULL,
  is_enabled boolean NOT NULL DEFAULT false,
  enabled_by uuid REFERENCES public.employees(id) ON DELETE SET NULL,
  enabled_at timestamp with time zone,
  updated_at timestamp with time zone NOT NULL DEFAULT now(),
  CONSTRAINT pk_organization_modules PRIMARY KEY (organization_id, module_code),
  CONSTRAINT chk_org_module_code_nonempty CHECK (length(trim(module_code)) > 0)
);

CREATE INDEX IF NOT EXISTS idx_organization_modules_enabled
  ON public.organization_modules (module_code, is_enabled);

COMMIT;