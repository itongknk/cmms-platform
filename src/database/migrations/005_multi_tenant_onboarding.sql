BEGIN;

-- 1. รองรับสถานะหน่วยงาน แพ็กเกจ และสถานะ Quick Setup บนตาราง organizations
ALTER TABLE IF EXISTS public.organizations
    ADD COLUMN IF NOT EXISTS status VARCHAR(32) NOT NULL DEFAULT 'active',
    ADD COLUMN IF NOT EXISTS plan_code VARCHAR(32) NOT NULL DEFAULT 'starter',
    ADD COLUMN IF NOT EXISTS onboarding_completed_at TIMESTAMPTZ NULL;

-- 2. แยกสิทธิ์ระดับแพลตฟอร์ม (Super Admin) ออกจากผู้ใช้งาน/แอดมินประจำหน่วย
ALTER TABLE IF EXISTS public.users
    ADD COLUMN IF NOT EXISTS is_platform_admin BOOLEAN NOT NULL DEFAULT FALSE;

-- 3. สร้างตารางคำขอเปิดหน่วยงานผ่าน LINE (เก็บแยกก่อนอนุมัติสร้าง Sub-data จริง)
CREATE TABLE IF NOT EXISTS public.tenant_requests (
    id BIGSERIAL PRIMARY KEY,
    trace_id VARCHAR(64) NOT NULL,
    line_user_id VARCHAR(64) NOT NULL,
    line_display_name VARCHAR(255) NULL,
    line_picture_url TEXT NULL,
    org_name VARCHAR(255) NOT NULL,
    business_type VARCHAR(64) NOT NULL DEFAULT 'general',
    contact_name VARCHAR(255) NOT NULL,
    contact_phone VARCHAR(32) NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'pending',
    reviewed_by BIGINT NULL,
    reviewed_at TIMESTAMPTZ NULL,
    reject_reason TEXT NULL,
    created_organization_id BIGINT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_tenant_requests_pending_line
    ON public.tenant_requests (line_user_id)
    WHERE status = 'pending';

CREATE INDEX IF NOT EXISTS idx_tenant_requests_status_created
    ON public.tenant_requests (status, created_at DESC);

COMMIT;
