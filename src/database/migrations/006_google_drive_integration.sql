BEGIN;

CREATE TABLE IF NOT EXISTS public.google_drive_configs (
    id BIGSERIAL PRIMARY KEY,
    organization_id UUID NOT NULL REFERENCES public.organizations(id) ON DELETE CASCADE,
    branch_id UUID NULL,
    is_enabled BOOLEAN NOT NULL DEFAULT FALSE,
    auth_mode VARCHAR(32) NOT NULL DEFAULT 'service_account',
    root_folder_id VARCHAR(255) NULL,
    target_folder_id VARCHAR(255) NULL,
    credential_encrypted TEXT NULL,
    last_test_status VARCHAR(24) NULL,
    last_test_at TIMESTAMPTZ NULL,
    updated_by UUID NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_gd_auth_mode CHECK (auth_mode IN ('service_account', 'oauth')),
    CONSTRAINT chk_gd_test_status CHECK (last_test_status IS NULL OR last_test_status IN ('ok', 'failed'))
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_gd_configs_org_default
    ON public.google_drive_configs (organization_id)
    WHERE branch_id IS NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_gd_configs_org_branch
    ON public.google_drive_configs (organization_id, branch_id)
    WHERE branch_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_gd_configs_org_branch_enabled
    ON public.google_drive_configs (organization_id, branch_id, is_enabled);

ALTER TABLE IF EXISTS public.work_order_attachments
    ADD COLUMN IF NOT EXISTS drive_sync_status VARCHAR(24) NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS drive_file_id VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS drive_folder_id VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS drive_last_error TEXT NULL,
    ADD COLUMN IF NOT EXISTS drive_synced_at TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS drive_updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW();

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'chk_wo_att_drive_sync_status'
          AND conrelid = 'public.work_order_attachments'::regclass
    ) THEN
        ALTER TABLE public.work_order_attachments
            ADD CONSTRAINT chk_wo_att_drive_sync_status
            CHECK (drive_sync_status IN ('pending', 'synced', 'failed', 'skipped'));
    END IF;
END
$$;

CREATE INDEX IF NOT EXISTS idx_wo_att_org_sync_status
    ON public.work_order_attachments (organization_id, drive_sync_status, created_at DESC);

COMMIT;