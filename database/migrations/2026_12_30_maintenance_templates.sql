CREATE TABLE IF NOT EXISTS public.maintenance_templates (
    id SERIAL PRIMARY KEY,
    organization_id INTEGER NOT NULL,
    name VARCHAR(120) NOT NULL,
    category VARCHAR(60) NOT NULL DEFAULT 'general',
    default_priority VARCHAR(20) NOT NULL DEFAULT 'normal',
    description_template TEXT NOT NULL DEFAULT '',
    checklist_json JSONB NOT NULL DEFAULT '[]'::jsonb,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_maintenance_templates_org_active
    ON public.maintenance_templates (organization_id, is_active);
