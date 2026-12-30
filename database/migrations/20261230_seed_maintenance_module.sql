INSERT INTO public.organization_modules (organization_id, module_code, is_enabled)
SELECT id, 'maintenance', true
FROM public.organizations
ON CONFLICT (organization_id, module_code)
DO UPDATE SET is_enabled = EXCLUDED.is_enabled;