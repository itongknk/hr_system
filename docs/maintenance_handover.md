# HR System — Maintenance & LINE Group Handover (`fefcaf6`)

- **สภาพแวดล้อม:** Local Docker (`hr_app`, `hr_nginx` พอร์ต `8082`, `hr_postgres`), สาขา `main` ตรงกับ `origin/main` (ยังไม่ย้ายขึ้น VPS)
- **ฐานข้อมูล & Migrations:**
  - `database/migrations/20261230_create_assets_tables.sql` — ตาราง `asset_categories`, `assets` และคอลัมน์ `asset_id`, `assigned_employee_id` บน `maintenance_requests`
  - `database/migrations/20261231_org_maintenance_line_group.sql` — คอลัมน์ `maintenance_line_group_id` และ partial index บน `public.organizations`
- **แอปพลิเคชัน:**
  - `includes/maintenance_guard.php` — Guard ตรวจอุปกรณ์ข้ามองค์กร, ช่างรับผิดชอบ (`active` + org scope) และ resolve หมวดหมู่
  - `admin/assets.php` — จัดการอุปกรณ์ (`HTTP 200`)
  - `admin/maintenance.php` — ผูก `:aid`, `:asg`, `$category` ใน `INSERT`, dropdown อุปกรณ์/ช่าง, dedupe ผู้รับ LINE และ fallback `maintenance_line_group_id` ก่อน `owner_line_user_id` (`HTTP 200`, `php -l` ผ่าน)
- **ผลทดสอบ Guard ล่าสุด:**
  - `PASS_INVALID_ASSIGNEE: ไม่พบช่างรับผิดชอบในองค์กรนี้`
  - `CAT_FALLBACK=general`
  - `SKIP_NO_ASSET_B` (องค์กรที่สองยังไม่มีอุปกรณ์ใน `assets`)
- **ขั้นตอนย้ายขึ้น VPS (เมื่อพร้อม):**
  1. `git pull origin main`
  2. รัน migration ทั้ง 2 ไฟล์แบบ idempotent (`psql -v ON_ERROR_STOP=1`)
  3. Smoke test `admin/maintenance.php` และ `admin/assets.php` + ตรวจ error log
