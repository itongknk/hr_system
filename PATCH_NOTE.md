# ชุดไฟล์ปรับปรุงระบบ HR & Time Attendance

ไฟล์ในชุดนี้รวมการแก้ไขปัญหาที่พบจากโค้ดรอบก่อนหน้า:
1. `includes/auth.php` — กำหนดปลายทางเริ่มต้นของ `requireLogin` และ `requireRole` เป็น `../register.php` พร้อมฟังก์ชัน `requireEmployeeAuth`, `checkAccess`, `getBranchScope`, `getAllowedBranchIds`, `csrfToken`, `csrf_field`, และ `verifyCsrf`
2. `includes/google_drive_service_account.php` — สร้าง JWT RS256 และอัปโหลดไฟล์ CSV เข้า Google Drive API v3 ผ่าน Service Account
3. `includes/ReportAndDriveService.php` — รองรับคอลัมน์ `time_logs` ได้ทั้งรูปแบบ `check_time`/`check_type` และ `log_date`/`log_time`/`log_type` พร้อมเมธอด `uploadCsvWithServiceAccount()` และ `recordExportLog()`
4. `admin/dashboard.php` — เปลี่ยน Redirect เป็น `../register.php`, แก้การตรวจสาขาให้ใช้ `effective_branch_id` ตรงกับ `allowedBranches`, และแก้การแสดงรหัสพนักงานให้ตรงกับ `employee_code`
