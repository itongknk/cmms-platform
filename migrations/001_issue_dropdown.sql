BEGIN;

CREATE TABLE IF NOT EXISTS issue_categories (
    id SERIAL PRIMARY KEY,
    name VARCHAR(120) NOT NULL UNIQUE,
    service_domain VARCHAR(30),
    line_group_id VARCHAR(120),
    sort_order INT NOT NULL DEFAULT 0,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

ALTER TABLE issue_categories
    ADD COLUMN IF NOT EXISTS service_domain VARCHAR(30),
    ADD COLUMN IF NOT EXISTS line_group_id VARCHAR(120),
    ADD COLUMN IF NOT EXISTS sort_order INT NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS is_active BOOLEAN NOT NULL DEFAULT TRUE,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW();

CREATE TABLE IF NOT EXISTS issue_templates (
    id SERIAL PRIMARY KEY,
    category_id INT NOT NULL REFERENCES issue_categories(id) ON DELETE RESTRICT,
    title VARCHAR(200) NOT NULL,
    default_priority VARCHAR(30) NOT NULL DEFAULT 'normal',
    sort_order INT NOT NULL DEFAULT 0,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (category_id, title)
);

CREATE INDEX IF NOT EXISTS idx_issue_templates_cat_active
    ON issue_templates (category_id, is_active, sort_order);

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_name = 'work_orders') THEN
        ALTER TABLE work_orders
            ADD COLUMN IF NOT EXISTS issue_template_id INT REFERENCES issue_templates(id) ON DELETE SET NULL,
            ADD COLUMN IF NOT EXISTS issue_title_snapshot VARCHAR(200);
    END IF;
END $$;

DELETE FROM issue_templates;
DELETE FROM issue_categories;

INSERT INTO issue_categories (name, service_domain, sort_order, is_active)
VALUES
    ('คอมพิวเตอร์ / โน้ตบุ๊ก', 'it', 1, TRUE),
    ('อินเทอร์เน็ต / เครือข่าย', 'it', 2, TRUE),
    ('เครื่องพิมพ์ / สแกนเนอร์', 'it', 3, TRUE),
    ('ระบบซอฟต์แวร์ / บัญชีผู้ใช้', 'it', 4, TRUE),
    ('อื่นๆ', 'it', 99, TRUE)
ON CONFLICT (name) DO UPDATE
SET service_domain = EXCLUDED.service_domain,
    sort_order = EXCLUDED.sort_order,
    is_active = EXCLUDED.is_active,
    updated_at = NOW();

INSERT INTO issue_templates (category_id, title, default_priority, sort_order, is_active)
SELECT c.id, v.title, v.priority, v.sort_order, TRUE
FROM (VALUES
    ('คอมพิวเตอร์ / โน้ตบุ๊ก', 'เปิดเครื่องไม่ติด / ไฟไม่เข้า', 'high', 1),
    ('คอมพิวเตอร์ / โน้ตบุ๊ก', 'หน้าจอฟ้า / เครื่องค้าง / รีสตาร์ทเอง', 'high', 2),
    ('คอมพิวเตอร์ / โน้ตบุ๊ก', 'เมาส์ / คีย์บอร์ด / หน้าจอมีปัญหา', 'normal', 3),
    ('อินเทอร์เน็ต / เครือข่าย', 'เชื่อมต่อ Wi-Fi ไม่ได้', 'high', 1),
    ('อินเทอร์เน็ต / เครือข่าย', 'อินเทอร์เน็ตช้า / หลุดบ่อย', 'normal', 2),
    ('อินเทอร์เน็ต / เครือข่าย', 'สาย LAN ชำรุด / ไม่มีสัญญาณ', 'normal', 3),
    ('เครื่องพิมพ์ / สแกนเนอร์', 'ปริ้นไม่ออก / ค้างคิวพิมพ์', 'normal', 1),
    ('เครื่องพิมพ์ / สแกนเนอร์', 'หมึกหมด / กระดาษติด', 'low', 2),
    ('เครื่องพิมพ์ / สแกนเนอร์', 'แชร์เครื่องปริ้น / สแกนไม่ได้', 'normal', 3),
    ('ระบบซอฟต์แวร์ / บัญชีผู้ใช้', 'ลืมรหัสผ่าน / เข้าสู่ระบบไม่ได้', 'high', 1),
    ('ระบบซอฟต์แวร์ / บัญชีผู้ใช้', 'โปรแกรม Error / ใช้งานไม่ได้', 'high', 2),
    ('อื่นๆ', 'อื่นๆ (โปรดระบุรายละเอียดเพิ่มเติม)', 'normal', 99)
) AS v(cat_name, title, priority, sort_order)
JOIN issue_categories c ON c.name = v.cat_name
ON CONFLICT (category_id, title) DO UPDATE
SET default_priority = EXCLUDED.default_priority,
    sort_order = EXCLUDED.sort_order,
    is_active = EXCLUDED.is_active,
    updated_at = NOW();

COMMIT;