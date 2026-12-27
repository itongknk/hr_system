# HR System & LINE Time Attendance (Multi-Tenant Edition)

ระบบบริหารจัดการทรัพยากรบุคคล (HR) และลงเวลาทำงานผ่าน LINE รองรับการใช้งานหลายองค์กร (Multi-Tenant) และการติดตั้งผ่าน Docker

## 📋 ตารางโครงสร้างฟีเจอร์และโมดูลของระบบ

| หมวดหมู่ (Module) | ไฟล์หลักที่เกี่ยวข้อง | รายละเอียดการทำงาน |
| :--- | :--- | :--- |
| **1. ลงเวลา & ข้อมูลพนักงาน** | user/timeclock.php, user/profile.php, egister.php | ลงเวลาเข้า-ออกงาน, จัดการโปรไฟล์, และลงทะเบียนพนักงานใหม่ |
| **2. ระบบลางาน & อนุมัติ** | user/leave_request.php, dmin/approve_leave.php, dmin/cancel_leave.php | ยื่นใบลาออนไลน์, แนบเอกสาร (download_attachment.php), อนุมัติและยกเลิกวันลา |
| **3. หลายองค์กร (Multi-Tenant)** | dmin/manage_organizations.php, dmin/org_settings.php, public/apply_organization.php | สร้างและตั้งค่าองค์กรแยกอิสระ, ระบบขอเปิดใช้งานองค์กรใหม่ (pprove_onboarding.php) |
| **4. สิทธิ์การใช้งาน & Audit** | includes/rbac_guard.php, includes/auth.php, includes/audit.php | ควบคุมสิทธิ์การเข้าถึงตามบทบาท (RBAC) และบันทึกประวัติการใช้งานระบบ |
| **5. เชื่อมต่อ LINE & Drive** | pi/line-webhook.php, includes/line_notifier.php, includes/drive_service.php | รับคำสั่งจาก LINE Bot, ส่งแจ้งเตือนอัตโนมัติ, และส่งออกรายงานขึ้น Google Drive (worker_drive_export.php) |
| **6. ฐานข้อมูล & โครงสร้าง** | Dockerfile, docker-compose.yml, sql/01_schema_pg.sql | รันระบบผ่าน Docker Container พร้อมสคริปต์ Migration ฐานข้อมูล PostgreSQL |

---

## 🚀 วิธีการติดตั้งและรันระบบ (Docker)

1. **เตรียมไฟล์ตั้งค่า:** คัดลอกไฟล์ตัวอย่าง .env.example เป็น .env และกรอกค่าเชื่อมต่อฐานข้อมูล / LINE API
   `ash
   cp .env.example .env
   `
2. **สั่งรัน Container:**
   `ash
   docker-compose up -d --build
   `
3. **นำเข้าฐานข้อมูลเริ่มต้น:** รันไฟล์ SQL ในโฟลเดอร์ sql/ และ database/migrations/ ตามลำดับ

---

## 🔒 ข้อควรระวังด้านความปลอดภัย
* ห้ามอัปโหลดไฟล์ .env หรือไฟล์ที่เก็บค่า Token จริงขึ้น Repository สาธารณะ
* ตั้งค่าสิทธิ์โฟลเดอร์ storage/ และ uploads/ ให้เหมาะสมก่อนนำขึ้นระบบจริง (Production)
