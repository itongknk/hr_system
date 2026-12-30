# HR System (Docker + PostgreSQL + PHP)

ระบบบริหารงานบุคคลแบบ Multi-Tenant บน Docker Compose และ PostgreSQL 16 พร้อมระบบคุมสิทธิ์รายองค์กร (`organization_modules`), นโยบายสลับกะ/ลงเวลา (`organization_settings`), โมดูลสลับกะ (`shift_swap_requests`), และโมดูลแจ้งซ่อม (`maintenance_requests`)

## สถาปัตยกรรมและพอร์ตจริง
- **Web / Nginx:** `hr_nginx` (`0.0.0.0:8082->80/tcp`)
- **PHP-FPM App:** `hr_app` (`9000/tcp`)
- **Database:** `hr_postgres` (`postgres:16-alpine`, DB: `hr_system_db`, User: `hr_user`)
- **Worker:** `hr_worker_drive_export` (`9000/tcp`)
- **Deploy:** PHP stateful + PostgreSQL + Worker เหมาะกับ GitHub Actions + VPS/Docker ส่วน Vercel เหมาะกับ Frontend/UI แยก (React/Next.js)

## โครงสร้างไฟล์หลัก
- `includes/rbac_guard.php` — `hrRequireRole()`, `hrIsOrgModuleEnabled()`, `hrRequireOrgModule()`
- `includes/admin_nav.php` — เมนูแอดมินและ Guard ซ่อน/แสดง `shift_swap.php` กับ `maintenance.php`
- `admin/manage_organizations.php` — Super Admin จัดการองค์กรและ `toggle_module`
- `admin/org_settings.php` — ตั้งค่าโครงสร้างองค์กรและ `save_org_settings`
- `admin/shift_swap.php` — โมดูลสลับกะ (`pending_peer` -> `pending_manager` -> `approved` / `rejected` / `cancelled`)
- `admin/maintenance.php` — โมดูลแจ้งซ่อม (`open` / `in_progress` / `resolved` / `closed`)
- `database/migrations/` — SQL แบบ idempotent (`CREATE TABLE IF NOT EXISTS`, `ON CONFLICT`)
