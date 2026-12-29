<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
$prefillLineUid = trim((string)($_GET['userid'] ?? $_SESSION['line_user_id'] ?? ''));
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สมัครเปิดใช้งานระบบ HR องค์กร</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light py-5">
<div class="container" style="max-width: 560px;">
    <div class="card border-0 shadow-sm rounded-4 p-4">
        <h4 class="fw-bold mb-1">สมัครเปิดใช้งานระบบ HR & ลงเวลา</h4>
        <p class="text-muted small mb-4">กรอกข้อมูลองค์กรของคุณเพื่อขออนุมัติเปิดบัญชีผู้ดูแลระบบ (Org Admin)</p>

        <div id="alertBox" class="alert d-none"></div>

        <form id="onboardForm">
            <div class="mb-3">
                <label class="form-label fw-bold">ชื่อบริษัท / องค์กร *</label>
                <input type="text" name="org_name" class="form-control" placeholder="เช่น บริษัท บิ๊กแคท จำกัด" required>
            </div>
            <div class="mb-3">
                <label class="form-label fw-bold">รหัสองค์กร (ภาษาอังกฤษตัวเล็ก/ตัวเลข) *</label>
                <input type="text" name="slug" class="form-control" placeholder="เช่น bigcat" pattern="[a-z0-9-]{3,50}" required>
                <div class="form-text">ใช้สำหรับให้พนักงานกรอกเชื่อมเข้าบริษัทของคุณ</div>
            </div>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-bold">ชื่อผู้ติดต่อ (Admin) *</label>
                    <input type="text" name="contact_name" class="form-control" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold">เบอร์โทรศัพท์</label>
                    <input type="text" name="contact_phone" class="form-control">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label fw-bold">อีเมลติดต่อ</label>
                <input type="email" name="contact_email" class="form-control">
            </div>
            <div class="mb-3">
                <label class="form-label fw-bold">LINE User ID ของผู้ดูแลระบบ *</label>
                <input type="text" name="line_user_id" class="form-control" value="<?= e($prefillLineUid) ?>" placeholder="ขึ้นต้นด้วย U..." required>
            </div>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label fw-bold">จำนวนพนักงานโดยประมาณ</label>
                    <input type="number" name="estimated_employees" class="form-control" value="15" min="1" max="5000">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold">แพ็กเกจที่สนใจ</label>
                    <select name="plan_code" class="form-select">
                        <option value="starter">Starter (สูงสุด 25 คน / 3 สาขา)</option>
                        <option value="growth">Growth (สูงสุด 100 คน / 10 สาขา)</option>
                        <option value="enterprise">Enterprise (สูงสุด 500 คน / 50 สาขา)</option>
                    </select>
                </div>
            </div>
            <button type="submit" class="btn btn-primary w-100 py-2 fw-bold">ส่งคำขอเปิดใช้งานองค์กร</button>
        </form>
    </div>
</div>
<script>
document.getElementById('onboardForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const box = document.getElementById('alertBox');
    const data = Object.fromEntries(new FormData(e.target).entries());
    const res = await fetch('request_onboarding.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(data)
    });
    const json = await res.json();
    box.classList.remove('d-none', 'alert-success', 'alert-danger');
    if (res.ok && json.ok) {
        box.classList.add('alert-success');
        box.textContent = 'ส่งคำขอสำเร็จ! กรุณารอ Super Admin อนุมัติ ระบบจะแจ้งเตือนกลับทาง LINE ทันที';
        e.target.reset();
    } else {
        box.classList.add('alert-danger');
        box.textContent = json.error || 'เกิดข้อผิดพลาดในการส่งข้อมูล';
    }
});
</script>
</body>
</html>
