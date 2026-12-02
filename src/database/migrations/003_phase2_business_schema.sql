-- =====================================================================
-- PHASE 2: BUSINESS SCHEMA (ASSETS/MACHINERY, FLEET & WORK ORDERS)
-- Target Engine: PostgreSQL 16+
-- Depends on: 001_phase1_core_schema.sql
-- =====================================================================

BEGIN;

-- ---------------------------------------------------------------------
-- 1. ASSETS & MACHINERY
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS asset_categories (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    organization_id UUID NOT NULL REFERENCES organizations(id) ON DELETE RESTRICT,
    code            VARCHAR(32) NOT NULL,
    name            VARCHAR(150) NOT NULL,
    domain_type     VARCHAR(32) NOT NULL DEFAULT 'general', -- 'it' | 'facility' | 'machinery' | 'general'
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    deleted_at      TIMESTAMPTZ NULL,
    CONSTRAINT uq_asset_categories_org_code UNIQUE (organization_id, code),
    CONSTRAINT chk_asset_categories_domain CHECK (domain_type IN ('it', 'facility', 'machinery', 'general'))
);

CREATE TABLE IF NOT EXISTS assets (
    id                  UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    organization_id     UUID NOT NULL REFERENCES organizations(id) ON DELETE RESTRICT,
    branch_id           UUID NOT NULL REFERENCES branches(id) ON DELETE RESTRICT,
    location_id         UUID NULL REFERENCES locations(id) ON DELETE RESTRICT,
    category_id         UUID NOT NULL REFERENCES asset_categories(id) ON DELETE RESTRICT,
    asset_code          VARCHAR(64) NOT NULL,
    name                VARCHAR(200) NOT NULL,
    brand               VARCHAR(100) NULL,
    model               VARCHAR(100) NULL,
    serial_number       VARCHAR(120) NULL,
    purchase_date       DATE NULL,
    warranty_end_date   DATE NULL,
    status              VARCHAR(32) NOT NULL DEFAULT 'active', -- 'active' | 'maintenance' | 'retired' | 'lost'
    is_machinery        BOOLEAN NOT NULL DEFAULT FALSE,
    meter_unit          VARCHAR(32) NULL, -- 'hours' | 'cycles' | 'km' | null
    current_meter       NUMERIC(14, 2) NOT NULL DEFAULT 0,
    notes               TEXT NULL,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    deleted_at          TIMESTAMPTZ NULL,
    CONSTRAINT uq_assets_org_code UNIQUE (organization_id, asset_code),
    CONSTRAINT chk_assets_status CHECK (status IN ('active', 'maintenance', 'retired', 'lost'))
);

CREATE TABLE IF NOT EXISTS asset_meter_logs (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    organization_id UUID NOT NULL REFERENCES organizations(id) ON DELETE RESTRICT,
    branch_id       UUID NOT NULL REFERENCES branches(id) ON DELETE RESTRICT,
    asset_id        UUID NOT NULL REFERENCES assets(id) ON DELETE CASCADE,
    recorded_by     UUID NULL REFERENCES users(id) ON DELETE SET NULL,
    meter_value     NUMERIC(14, 2) NOT NULL,
    source          VARCHAR(32) NOT NULL DEFAULT 'manual', -- 'manual' | 'work_order' | 'pm'
    notes           TEXT NULL,
    recorded_at     TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_asset_meter_value CHECK (meter_value >= 0)
);

-- ---------------------------------------------------------------------
-- 2. FLEET (VEHICLES, ODOMETER, FUEL & INSPECTIONS)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS vehicles (
    id                  UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    organization_id     UUID NOT NULL REFERENCES organizations(id) ON DELETE RESTRICT,
    branch_id           UUID NOT NULL REFERENCES branches(id) ON DELETE RESTRICT,
    vehicle_code        VARCHAR(64) NOT NULL,
    license_plate       VARCHAR(40) NOT NULL,
    province            VARCHAR(100) NULL,
    vehicle_type        VARCHAR(64) NOT NULL, -- 'pickup' | 'truck' | 'van' | 'motorcycle' | 'other'
    brand               VARCHAR(100) NULL,
    model               VARCHAR(100) NULL,
    year_mfg            SMALLINT NULL,
    fuel_type           VARCHAR(32) NOT NULL DEFAULT 'diesel', -- 'diesel' | 'gasoline' | 'ev' | 'hybrid'
    current_odometer_km NUMERIC(12, 1) NOT NULL DEFAULT 0,
    tax_due_date        DATE NULL,
    insurance_due_date  DATE NULL,
    status              VARCHAR(32) NOT NULL DEFAULT 'available', -- 'available' | 'in_use' | 'maintenance' | 'inactive'
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    deleted_at          TIMESTAMPTZ NULL,
    CONSTRAINT uq_vehicles_org_code UNIQUE (organization_id, vehicle_code),
    CONSTRAINT chk_vehicles_odometer CHECK (current_odometer_km >= 0),
    CONSTRAINT chk_vehicles_status CHECK (status IN ('available', 'in_use', 'maintenance', 'inactive'))
);

CREATE TABLE IF NOT EXISTS vehicle_fuel_logs (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    organization_id UUID NOT NULL REFERENCES organizations(id) ON DELETE RESTRICT,
    branch_id       UUID NOT NULL REFERENCES branches(id) ON DELETE RESTRICT,
    vehicle_id      UUID NOT NULL REFERENCES vehicles(id) ON DELETE CASCADE,
    driver_user_id  UUID NULL REFERENCES users(id) ON DELETE SET NULL,
    odometer_km     NUMERIC(12, 1) NOT NULL,
    liters          NUMERIC(10, 2) NOT NULL,
    total_cost      NUMERIC(12, 2) NOT NULL DEFAULT 0,
    is_full_tank    BOOLEAN NOT NULL DEFAULT TRUE,
    station_name    VARCHAR(150) NULL,
    fueled_at       TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_fuel_odometer CHECK (odometer_km >= 0),
    CONSTRAINT chk_fuel_liters CHECK (liters > 0),
    CONSTRAINT chk_fuel_cost CHECK (total_cost >= 0)
);

CREATE TABLE IF NOT EXISTS vehicle_inspections (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    organization_id UUID NOT NULL REFERENCES organizations(id) ON DELETE RESTRICT,
    branch_id       UUID NOT NULL REFERENCES branches(id) ON DELETE RESTRICT,
    vehicle_id      UUID NOT NULL REFERENCES vehicles(id) ON DELETE CASCADE,
    inspector_id    UUID NULL REFERENCES users(id) ON DELETE SET NULL,
    odometer_km     NUMERIC(12, 1) NULL,
    result_status   VARCHAR(32) NOT NULL DEFAULT 'pass', -- 'pass' | 'pass_with_notes' | 'fail'
    checklist_data  JSONB NOT NULL DEFAULT '{}'::jsonb,
    notes           TEXT NULL,
    inspected_at    TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_inspection_result CHECK (result_status IN ('pass', 'pass_with_notes', 'fail'))
);

-- ---------------------------------------------------------------------
-- 3. WORK ORDERS & LIFECYCLE HISTORY
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS work_orders (
    id                  UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    organization_id     UUID NOT NULL REFERENCES organizations(id) ON DELETE RESTRICT,
    branch_id           UUID NOT NULL REFERENCES branches(id) ON DELETE RESTRICT,
    department_id       UUID NULL REFERENCES departments(id) ON DELETE RESTRICT,
    location_id         UUID NULL REFERENCES locations(id) ON DELETE RESTRICT,
    asset_id            UUID NULL REFERENCES assets(id) ON DELETE RESTRICT,
    vehicle_id          UUID NULL REFERENCES vehicles(id) ON DELETE RESTRICT,
    assigned_team_id    UUID NULL REFERENCES teams(id) ON DELETE SET NULL,
    assigned_user_id    UUID NULL REFERENCES users(id) ON DELETE SET NULL,
    requester_user_id   UUID NULL REFERENCES users(id) ON DELETE SET NULL,
    approved_by_user_id UUID NULL REFERENCES users(id) ON DELETE SET NULL,
    wo_number           VARCHAR(50) NOT NULL UNIQUE,
    service_domain      VARCHAR(32) NOT NULL, -- 'it' | 'facility' | 'machinery' | 'fleet'
    wo_type             VARCHAR(32) NOT NULL DEFAULT 'corrective', -- 'corrective' | 'preventive' | 'inspection' | 'request'
    priority            VARCHAR(20) NOT NULL DEFAULT 'normal', -- 'low' | 'normal' | 'high' | 'critical'
    status              VARCHAR(32) NOT NULL DEFAULT 'draft',
    title               VARCHAR(255) NOT NULL,
    description         TEXT NULL,
    resolution_notes    TEXT NULL,
    estimated_cost      NUMERIC(12, 2) NOT NULL DEFAULT 0,
    actual_cost         NUMERIC(12, 2) NOT NULL DEFAULT 0,
    due_at              TIMESTAMPTZ NULL,
    started_at          TIMESTAMPTZ NULL,
    completed_at        TIMESTAMPTZ NULL,
    closed_at           TIMESTAMPTZ NULL,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    deleted_at          TIMESTAMPTZ NULL,
    CONSTRAINT chk_wo_domain CHECK (service_domain IN ('it', 'facility', 'machinery', 'fleet')),
    CONSTRAINT chk_wo_type CHECK (wo_type IN ('corrective', 'preventive', 'inspection', 'request')),
    CONSTRAINT chk_wo_priority CHECK (priority IN ('low', 'normal', 'high', 'critical')),
    CONSTRAINT chk_wo_status CHECK (status IN (
        'draft', 'submitted', 'pending_approval', 'approved',
        'assigned', 'in_progress', 'on_hold', 'completed',
        'verified', 'closed', 'cancelled', 'rejected'
    )),
    CONSTRAINT chk_wo_target_exclusive CHECK (NOT (asset_id IS NOT NULL AND vehicle_id IS NOT NULL))
);

CREATE TABLE IF NOT EXISTS work_order_status_logs (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    work_order_id   UUID NOT NULL REFERENCES work_orders(id) ON DELETE CASCADE,
    changed_by      UUID NULL REFERENCES users(id) ON DELETE SET NULL,
    from_status     VARCHAR(32) NULL,
    to_status       VARCHAR(32) NOT NULL,
    comment         TEXT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS work_order_comments (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    work_order_id   UUID NOT NULL REFERENCES work_orders(id) ON DELETE CASCADE,
    author_user_id  UUID NULL REFERENCES users(id) ON DELETE SET NULL,
    is_internal     BOOLEAN NOT NULL DEFAULT FALSE,
    body            TEXT NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- ---------------------------------------------------------------------
-- 4. INDEXES
-- ---------------------------------------------------------------------
CREATE INDEX IF NOT EXISTS idx_assets_org_branch_status
    ON assets (organization_id, branch_id, status) WHERE deleted_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_assets_category
    ON assets (category_id) WHERE deleted_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_asset_meter_logs_asset_time
    ON asset_meter_logs (asset_id, recorded_at DESC);

CREATE INDEX IF NOT EXISTS idx_vehicles_org_branch_status
    ON vehicles (organization_id, branch_id, status) WHERE deleted_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_vehicle_fuel_logs_vehicle_time
    ON vehicle_fuel_logs (vehicle_id, fueled_at DESC);

CREATE INDEX IF NOT EXISTS idx_vehicle_inspections_vehicle_time
    ON vehicle_inspections (vehicle_id, inspected_at DESC);

CREATE INDEX IF NOT EXISTS idx_work_orders_org_branch_status
    ON work_orders (organization_id, branch_id, status) WHERE deleted_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_work_orders_domain_priority
    ON work_orders (service_domain, priority, status) WHERE deleted_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_work_orders_assignee_status
    ON work_orders (assigned_user_id, status) WHERE deleted_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_work_order_status_logs_wo_time
    ON work_order_status_logs (work_order_id, created_at DESC);

CREATE INDEX IF NOT EXISTS idx_work_order_comments_wo_time
    ON work_order_comments (work_order_id, created_at ASC);

COMMIT;