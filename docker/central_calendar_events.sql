CREATE EXTENSION IF NOT EXISTS pgcrypto;

CREATE TABLE IF NOT EXISTS central_calendar_events (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id UUID,
    branch_id UUID REFERENCES branches(id) ON DELETE SET NULL,
    department_code VARCHAR(64),
    event_type VARCHAR(32) NOT NULL DEFAULT 'central_task',
    title VARCHAR(255) NOT NULL,
    description TEXT,
    location_detail VARCHAR(255),
    priority VARCHAR(24) NOT NULL DEFAULT 'normal',
    status VARCHAR(32) NOT NULL DEFAULT 'scheduled',
    starts_at TIMESTAMPTZ NOT NULL,
    ends_at TIMESTAMPTZ,
    assigned_label VARCHAR(120),
    created_by VARCHAR(120),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_calendar_events_starts_at ON central_calendar_events(starts_at);
CREATE INDEX IF NOT EXISTS idx_calendar_events_branch_status ON central_calendar_events(branch_id, status);

CREATE OR REPLACE VIEW v_executive_calendar_events AS
SELECT
    'wo:' || wo.id::text AS event_uid,
    'work_order'::text AS source_type,
    wo.id::text AS source_id,
    wo.wo_number AS ref_code,
    wo.branch_id,
    b.name AS branch_name,
    COALESCE(wo.service_domain::text, wo.wo_type::text, 'general') AS category_code,
    wo.title,
    wo.description,
    COALESCE(wo.priority::text, 'normal') AS priority,
    CASE
        WHEN wo.status::text NOT IN ('completed', 'closed', 'cancelled')
             AND wo.due_at IS NOT NULL AND wo.due_at < NOW()
        THEN 'overdue'
        ELSE COALESCE(wo.status::text, 'submitted')
    END AS status,
    COALESCE(wo.due_at, wo.started_at, wo.created_at) AS event_date,
    wo.due_at,
    wo.completed_at,
    wo.created_at
FROM work_orders wo
LEFT JOIN branches b ON b.id = wo.branch_id
WHERE wo.deleted_at IS NULL

UNION ALL

SELECT
    'cal:' || ce.id::text AS event_uid,
    'central_event'::text AS source_type,
    ce.id::text AS source_id,
    UPPER(ce.event_type) AS ref_code,
    ce.branch_id,
    b.name AS branch_name,
    COALESCE(ce.department_code, ce.event_type) AS category_code,
    ce.title,
    ce.description,
    ce.priority,
    CASE
        WHEN ce.status NOT IN ('completed', 'cancelled')
             AND ce.ends_at IS NOT NULL AND ce.ends_at < NOW()
        THEN 'overdue'
        ELSE ce.status
    END AS status,
    ce.starts_at AS event_date,
    ce.ends_at AS due_at,
    CASE WHEN ce.status = 'completed' THEN ce.updated_at ELSE NULL END AS completed_at,
    ce.created_at
FROM central_calendar_events ce
LEFT JOIN branches b ON b.id = ce.branch_id;