-- 1. อัปเดต role_code ให้รองรับครบ 7 Role (เพิ่ม executive และ branch_manager)
ALTER TABLE employees DROP CONSTRAINT IF EXISTS employees_role_code_check;
ALTER TABLE employees ADD CONSTRAINT employees_role_code_check
    CHECK (role_code IN ('super_admin', 'executive', 'org_admin', 'hr', 'branch_manager', 'manager', 'employee'));

-- 2. เพิ่มข้อมูลติดต่อพนักงานและวันเริ่มงาน
ALTER TABLE employees
    ADD COLUMN IF NOT EXISTS email varchar(150),
    ADD COLUMN IF NOT EXISTS phone varchar(32),
    ADD COLUMN IF NOT EXISTS hire_date date,
    ADD COLUMN IF NOT EXISTS bio text;

-- 3. เพิ่มคอลัมน์แยกผู้อนุมัติ 2 ขั้น (Manager -> HR) และเหตุผลไม่อนุมัติใน leave_requests
ALTER TABLE leave_requests
    ADD COLUMN IF NOT EXISTS manager_approved_by uuid REFERENCES employees(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS manager_approved_at timestamptz,
    ADD COLUMN IF NOT EXISTS hr_approved_by uuid REFERENCES employees(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS hr_approved_at timestamptz,
    ADD COLUMN IF NOT EXISTS reject_reason text,
    ADD COLUMN IF NOT EXISTS attachment_name varchar(255),
    ADD COLUMN IF NOT EXISTS attachment_mime varchar(100);

-- 4. สร้างตารางประเภทการลาประจำองค์กร (Leave Types)
CREATE TABLE IF NOT EXISTS leave_types (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id     uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    code                varchar(50) NOT NULL,
    name                varchar(120) NOT NULL,
    default_days        numeric(5,2) NOT NULL DEFAULT 0,
    require_attachment  boolean NOT NULL DEFAULT false,
    is_paid             boolean NOT NULL DEFAULT true,
    is_active           boolean NOT NULL DEFAULT true,
    created_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (organization_id, code)
);

-- 5. สร้างตารางวันหยุดประจำปีบริษัท (Company Holidays)
CREATE TABLE IF NOT EXISTS company_holidays (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    organization_id     uuid NOT NULL REFERENCES organizations(id) ON DELETE CASCADE,
    holiday_date        date NOT NULL,
    name                varchar(255) NOT NULL,
    is_active           boolean NOT NULL DEFAULT true,
    created_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (organization_id, holiday_date)
);

-- 6. สร้างตารางตั้งค่านโยบายระดับองค์กร
CREATE TABLE IF NOT EXISTS organization_settings (
    organization_id     uuid PRIMARY KEY REFERENCES organizations(id) ON DELETE CASCADE,
    enforce_gps         boolean NOT NULL DEFAULT true,
    anti_fake_gps       boolean NOT NULL DEFAULT true,
    max_gps_accuracy    integer NOT NULL DEFAULT 100,
    allow_web_checkin   boolean NOT NULL DEFAULT true,
    max_daily_checkins  integer NOT NULL DEFAULT 8,
    updated_at          timestamptz NOT NULL DEFAULT now()
);
