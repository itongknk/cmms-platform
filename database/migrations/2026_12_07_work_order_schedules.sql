BEGIN;

CREATE TABLE IF NOT EXISTS public.work_order_schedules (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id UUID NOT NULL,
    branch_id UUID NOT NULL,
    work_order_id UUID NOT NULL REFERENCES public.work_orders(id) ON DELETE CASCADE,
    assigned_user_id UUID NULL REFERENCES public.users(id) ON DELETE SET NULL,
    scheduled_start TIMESTAMPTZ NOT NULL,
    scheduled_end TIMESTAMPTZ NOT NULL,
    schedule_status VARCHAR(24) NOT NULL DEFAULT 'planned',
    estimated_minutes INTEGER NULL,
    note TEXT NULL,
    created_by UUID NULL REFERENCES public.users(id) ON DELETE SET NULL,
    updated_by UUID NULL REFERENCES public.users(id) ON DELETE SET NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_wo_schedule_time_range CHECK (scheduled_end > scheduled_start),
    CONSTRAINT chk_wo_schedule_status CHECK (
        schedule_status IN ('planned', 'confirmed', 'in_progress', 'completed', 'rescheduled', 'cancelled')
    ),
    CONSTRAINT chk_wo_schedule_est_minutes CHECK (estimated_minutes IS NULL OR estimated_minutes > 0)
);

CREATE INDEX IF NOT EXISTS idx_wo_schedules_org_branch_tech_start
    ON public.work_order_schedules (organization_id, branch_id, assigned_user_id, scheduled_start)
    WHERE schedule_status <> 'cancelled';

CREATE INDEX IF NOT EXISTS idx_wo_schedules_wo_start
    ON public.work_order_schedules (work_order_id, scheduled_start);

CREATE TABLE IF NOT EXISTS public.work_order_assignment_logs (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id UUID NOT NULL,
    branch_id UUID NOT NULL,
    work_order_id UUID NOT NULL REFERENCES public.work_orders(id) ON DELETE CASCADE,
    schedule_id UUID NULL REFERENCES public.work_order_schedules(id) ON DELETE SET NULL,
    from_user_id UUID NULL REFERENCES public.users(id) ON DELETE SET NULL,
    to_user_id UUID NULL REFERENCES public.users(id) ON DELETE SET NULL,
    old_start TIMESTAMPTZ NULL,
    old_end TIMESTAMPTZ NULL,
    new_start TIMESTAMPTZ NULL,
    new_end TIMESTAMPTZ NULL,
    reason TEXT NULL,
    changed_by UUID NULL REFERENCES public.users(id) ON DELETE SET NULL,
    changed_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_wo_assign_logs_wo_changed
    ON public.work_order_assignment_logs (work_order_id, changed_at DESC);

CREATE INDEX IF NOT EXISTS idx_wo_assign_logs_org_branch_changed
    ON public.work_order_assignment_logs (organization_id, branch_id, changed_at DESC);

COMMIT;
