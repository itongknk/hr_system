BEGIN;
ALTER TABLE public.employees DROP CONSTRAINT IF EXISTS employees_role_code_check;
ALTER TABLE public.employees ADD CONSTRAINT employees_role_code_check
  CHECK ((role_code)::text = ANY (ARRAY[
    'super_admin','executive','org_admin','hr','branch_manager','manager','technician','employee'
  ]::text[]));
COMMIT;
