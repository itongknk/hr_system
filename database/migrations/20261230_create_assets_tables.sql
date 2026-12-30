CREATE TABLE IF NOT EXISTS public.asset_categories (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id UUID NOT NULL REFERENCES public.organizations(id) ON DELETE CASCADE,
    name            VARCHAR(120) NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_asset_categories_org_name UNIQUE (organization_id, name)
);

CREATE TABLE IF NOT EXISTS public.assets (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id UUID NOT NULL REFERENCES public.organizations(id) ON DELETE CASCADE,
    branch_id       UUID NOT NULL REFERENCES public.branches(id) ON DELETE CASCADE,
    category_id     UUID NULL REFERENCES public.asset_categories(id) ON DELETE SET NULL,
    asset_code      VARCHAR(64) NOT NULL,
    name            VARCHAR(200) NOT NULL,
    serial_number   VARCHAR(120) NULL,
    location_text   VARCHAR(200) NULL,
    status          VARCHAR(32) NOT NULL DEFAULT 'active',
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_assets_org_code UNIQUE (organization_id, asset_code),
    CONSTRAINT chk_assets_status CHECK (status IN ('active', 'maintenance', 'retired'))
);

CREATE INDEX IF NOT EXISTS idx_assets_org_branch_status
    ON public.assets (organization_id, branch_id, status);

ALTER TABLE public.maintenance_requests
    ADD COLUMN IF NOT EXISTS asset_id UUID NULL REFERENCES public.assets(id) ON DELETE SET NULL;

CREATE INDEX IF NOT EXISTS idx_maintenance_requests_asset_id
    ON public.maintenance_requests (asset_id);
