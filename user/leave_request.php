<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/line_notifier.php';

$emp   = hrRequireLogin($pdo, '../register.php');
$empId = (string)$emp['id'];
$orgId = (string)$emp['organization_id'];

$stTypes = $pdo->prepare("SELECT * FROM leave_types WHERE organization_id = :oid AND is_active = true ORDER BY name ASC");
$stTypes->execute([':oid' => $orgId]);
$leaveTypes = $stTypes->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_leave'])) {
    require_csrf();
    $leaveCode = trim((string)($_POST['leave_type'] ?? ''));
    $startDate = trim((string)($_POST['start_date'] ?? ''));
    $endDate   = trim((string)($_POST['end_date'] ?? ''));
    $reason    = trim((string)($_POST['reason'] ?? ''));

    try {
        if ($leaveCode === '' || $startDate === '' || $endDate === '' || $reason === '') {
            throw new RuntimeException('กรุณากรอกข้อมูลการลาให้ครบถ้วน');
        }
        if ($startDate > $endDate) {
            throw new RuntimeException('วันที่เริ่มลาต้องไม่เกินวันที่สิ้นสุด');
        }

        $stOv = $pdo->prepare("SELECT id FROM leave_requests WHERE organization_id = :oid AND employee_id = :eid AND manager_status != 'rejected' AND hr_status != 'rejected' AND daterange(start_date, end_date, '[]') && daterange(:s::date, :e::date, '[]') LIMIT 1");
        $stOv->execute([':oid' => $orgId, ':eid' => $empId, ':s' => $startDate, ':e' => $endDate]);
        if ($stOv->fetch()) {
            throw new RuntimeException('คุณมีรายการลาในช่วงวันที่ดังกล่าวอยู่แล้ว ไม่สามารถยื่นซ้ำได้');
        }

        $stHol = $pdo->prepare("SELECT holiday_date FROM company_holidays WHERE organization_id = :oid AND is_active = true AND holiday_date BETWEEN :s AND :e");
        $stHol->execute([':oid' => $orgId, ':s' => $startDate, ':e' => $endDate]);
        $holidays = $stHol->fetchAll(PDO::FETCH_COLUMN);

        $daysCount = 0;
        $cur = strtotime($startDate);
        $end = strtotime($endDate);
        while ($cur <= $end) {
            if ((int)date('N', $cur) < 6 && !in_array(date('Y-m-d', $cur), $holidays, true)) {
                $daysCount++;
            }
            $cur = strtotime('+1 day', $cur);
        }
        if ($daysCount <= 0) { $daysCount = 1; }

        if (strtoupper($leaveCode) === 'SICK' && $daysCount >= 3 && empty($_FILES['attachment']['tmp_name'])) {
            throw new RuntimeException('การลาป่วยตั้งแต่ 3 วันขึ้นไป กรุณาแนบไฟล์ใบรับรองแพทย์');
        }

        $year = (int)date('Y', strtotime($startDate));
        $stQ = $pdo->prepare("SELECT total_days, used_days FROM employee_leave_quotas WHERE organization_id = :oid AND employee_id = :eid AND leave_type = :lt AND quota_year = :yr LIMIT 1");
        $stQ->execute([':oid' => $orgId, ':eid' => $empId, ':lt' => $leaveCode, ':yr' => $year]);
        $quota = $stQ->fetch();
        if ($quota && ((float)$quota['total_days'] - (float)$quota['used_days']) < $daysCount) {
            throw new RuntimeException('วันลาคงเหลือไม่เพียงพอ (เหลือ ' . ((float)$quota['total_days'] - (float)$quota['used_days']) . ' วัน)');
        }

        $attachKey = null; $attachName = null; $attachMime = null;
        $upErr = (int)($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($upErr !== UPLOAD_ERR_NO_FILE) {
            if ($upErr !== UPLOAD_ERR_OK) {
                throw new RuntimeException($upErr === UPLOAD_ERR_INI_SIZE ? 'ไฟล์แนบเกินขนาดสูงสุด 10MB' : 'อัปโหลดไฟล์แนบไม่สำเร็จ');
            }
            $tmpPath = (string)$_FILES['attachment']['tmp_name'];
            $fsize   = (int)($_FILES['attachment']['size'] ?? 0);
            if ($fsize <= 0 || $fsize > 10 * 1024 * 1024) {
                throw new RuntimeException('ขนาดไฟล์แนบต้องไม่เกิน 10MB');
            }
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detectedMime = (string)$finfo->file($tmpPath);
            $allowedMap = [
                'application/pdf' => 'pdf',
                'image/jpeg'      => 'jpg',
                'image/png'       => 'png',
                'image/webp'      => 'webp',
            ];
            if (!isset($allowedMap[$detectedMime])) {
                throw new RuntimeException('รองรับเฉพาะไฟล์ PDF, JPG, PNG หรือ WEBP');
            }
        }
        if (!empty($_FILES['attachment']['tmp_name']) && $upErr === UPLOAD_ERR_OK) {
            $origName = basename((string)$_FILES['attachment']['name']);
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
                throw new RuntimeException('อนุญาตเฉพาะไฟล์ PDF, JPG, PNG เท่านั้น');
            }
            $dir = dirname(__DIR__) . '/uploads/leaves/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $orgId);
            if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
            $newName = bin2hex(random_bytes(16)) . '.' . $ext;
            if (move_uploaded_file($_FILES['attachment']['tmp_name'], $dir . '/' . $newName)) {
                $attachKey = 'uploads/leaves/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $orgId) . '/' . $newName; $attachName = $origName; $attachMime = $detectedMime;
            }
        }

        $pdo->prepare("INSERT INTO leave_requests (organization_id, employee_id, leave_type, start_date, end_date, days_count, reason, attachment_key, attachment_name, attachment_mime, manager_status, hr_status) VALUES (:oid, :eid, :lt, :sd, :ed, :dc, :rs, :ak, :an, :am, 'pending', 'pending')")
            ->execute([':oid' => $orgId, ':eid' => $empId, ':lt' => $leaveCode, ':sd' => $startDate, ':ed' => $endDate, ':dc' => $daysCount, ':rs' => $reason, ':ak' => $attachKey, ':an' => $attachName, ':am' => $attachMime]);

        if (function_exists('hrSendLineFlex')) {
            $stMgr = $pdo->prepare("SELECT line_user_id FROM employees WHERE organization_id = :oid AND status = 'active' AND line_user_id IS NOT NULL AND id != :eid AND (role_code IN ('org_admin', 'hr') OR (role_code = 'branch_manager' AND default_branch_id = :bid) OR (role_code = 'manager' AND default_branch_id = :bid AND department_id = :did))");
            $stMgr->execute([':oid' => $orgId, ':eid' => $empId, ':bid' => $emp['default_branch_id'], ':did' => $emp['department_id']]);
            foreach ($stMgr->fetchAll(PDO::FETCH_COLUMN) as $mgrUid) {
                hrSendLineFlex($pdo, $orgId, (string)$mgrUid, 'คำขออนุมัติการลาใหม่', '#FD7E14', (string)$emp['full_name'], ['ประเภทการลา' => $leaveCode, 'จำนวนวัน' => $daysCount . ' วัน', 'ช่วงวันที่' => $startDate . ' ถึง ' . $endDate, 'เหตุผล' => $reason]);
            }
        }
        $_SESSION['lr_flash_ok'] = "ยื่นใบลาสำเร็จ ({$daysCount} วันทำการ) และส่งแจ้งเตือนผู้อนุมัติแล้ว";
    } catch (Throwable $e) {
        $_SESSION['lr_flash_err'] = $e->getMessage();
    }
    header('Location: leave_request.php');
    exit;
}

$msg = (string)($_SESSION['lr_flash_ok'] ?? '');
$err = (string)($_SESSION['lr_flash_err'] ?? '');
unset($_SESSION['lr_flash_ok'], $_SESSION['lr_flash_err']);

$stHist = $pdo->prepare("SELECT * FROM leave_requests WHERE organization_id = :oid AND employee_id = :eid ORDER BY created_at DESC LIMIT 15");
$stHist->execute([':oid' => $orgId, ':eid' => $empId]);
$myLeaves = $stHist->fetchAll();
$bsUrl = 'https://' . 'cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css';
?><!DOCTYPE html>
<html lang="th"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>ยื่นใบลาออนไลน์</title>
<link href="<?= $bsUrl ?>" rel="stylesheet"></head>
<body class="bg-light py-4"><div class="container" style="max-width:600px">
<div class="card border-0 shadow-sm rounded-4 p-4 mb-3">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div><h5 class="fw-bold mb-0">ยื่นใบลาออนไลน์</h5><small class="text-muted"><?= e($emp['full_name']) ?></small></div>
        <div class="d-flex gap-1">
            <?php if (in_array((string)$emp['role'], ['super_admin','executive','org_admin','hr','branch_manager','manager'], true)): ?>
                <a href="../admin/dashboard.php" class="btn btn-dark btn-sm">Admin</a>
            <?php endif; ?>
            <a href="timeclock.php" class="btn btn-outline-success btn-sm">ลงเวลา</a>
        </div>
    </div>
    <?php if ($msg): ?><div class="alert alert-success py-2 small"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="alert alert-danger py-2 small"><?= e($err) ?></div><?php endif; ?>
    <form method="POST" enctype="multipart/form-data"><?= csrf_field() ?>
        <div class="mb-2"><label class="form-label small fw-bold">ประเภทการลา *</label><select name="leave_type" class="form-select" required>
            <?php foreach ($leaveTypes as $lt): ?><option value="<?= e($lt['code']) ?>"><?= e($lt['name']) ?> (สิทธิ์ <?= (float)$lt['default_days'] ?> วัน)</option><?php endforeach; ?>
        </select></div>
        <div class="row g-2 mb-2">
            <div class="col-6"><label class="form-label small fw-bold">ตั้งแต่วันที่ *</label><input type="date" name="start_date" class="form-control" required></div>
            <div class="col-6"><label class="form-label small fw-bold">ถึงวันที่ *</label><input type="date" name="end_date" class="form-control" required></div>
        </div>
        <div class="mb-2"><label class="form-label small fw-bold">เหตุผลการลา *</label><textarea name="reason" class="form-control" rows="2" required></textarea></div>
        <div class="mb-3"><label class="form-label small fw-bold">ไฟล์แนบ (PDF/JPG/PNG — บังคับหากลาป่วย 3 วันขึ้นไป)</label><input type="file" name="attachment" class="form-control form-control-sm"></div>
        <button name="submit_leave" class="btn btn-primary w-100 fw-bold">ส่งคำขอลา</button>
    </form>
</div>
<div class="card border-0 shadow-sm rounded-4 p-3">
    <h6 class="fw-bold mb-2">ประวัติการลาล่าสุด</h6>
    <table class="table table-sm small mb-0"><thead><tr><th>ประเภท</th><th>วันที่</th><th>วัน</th><th>หัวหน้า</th><th>HR</th></tr></thead><tbody>
    <?php if (!$myLeaves): ?><tr><td colspan="5" class="text-center text-muted py-2">ยังไม่มีประวัติการลา</td></tr>
    <?php else: foreach ($myLeaves as $lv): ?>
        <tr><td><?= e($lv['leave_type']) ?></td><td><?= e($lv['start_date']) ?> - <?= e($lv['end_date']) ?></td><td><?= (float)$lv['days_count'] ?></td><td><?= e($lv['manager_status']) ?></td><td><?= e($lv['hr_status']) ?></td></tr>
    <?php endforeach; endif; ?>
    </tbody></table>
</div></div></body></html>