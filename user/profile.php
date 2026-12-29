<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';

$emp   = hrRequireLogin($pdo, '../register.php');
$empId = (string)$emp['id'];
$orgId = (string)$emp['organization_id'];

$stInfo = $pdo->prepare(
    "SELECT e.*, o.name AS org_name, b.name AS branch_name, d.name AS dept_name, s.name AS shift_name, s.start_time, s.end_time
     FROM employees e
     JOIN organizations o ON o.id = e.organization_id
     LEFT JOIN branches b ON b.id = e.default_branch_id
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN shifts s ON s.id = e.default_shift_id
     WHERE e.id = :eid LIMIT 1"
);
$stInfo->execute([':eid' => $empId]);
$info = $stInfo->fetch() ?: $emp;

$yr = (int)date('Y');
$stQ = $pdo->prepare(
    "SELECT lt.code, lt.name, COALESCE(q.total_days, lt.default_days) AS total_days, COALESCE(q.used_days, 0) AS used_days
     FROM leave_types lt
     LEFT JOIN employee_leave_quotas q ON q.organization_id = lt.organization_id AND q.employee_id = :eid AND q.leave_type = lt.code AND q.quota_year = :yr
     WHERE lt.organization_id = :oid AND lt.is_active = true
     ORDER BY lt.name ASC"
);
$stQ->execute([':eid' => $empId, ':yr' => $yr, ':oid' => $orgId]);
$quotas = $stQ->fetchAll();

$bsUrl = 'https://' . 'cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css';
?>
<!DOCTYPE html>
<html lang="th"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>โปรไฟล์ & วันลาคงเหลือ</title>
<link href="<?= $bsUrl ?>" rel="stylesheet"></head>
<body class="bg-light py-4"><div class="container" style="max-width:560px">
<div class="card border-0 shadow-sm rounded-4 p-4 mb-3">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h5 class="fw-bold mb-0"><?= e($info['full_name']) ?></h5>
            <small class="text-muted"><?= e($info['org_name']) ?> | รหัส: <?= e($info['employee_code']) ?></small>
        </div>
        <div class="d-flex gap-1">
            <?php if (in_array((string)$emp['role'], ['super_admin','executive','org_admin','hr','branch_manager','manager'], true)): ?>
                <a href="../admin/dashboard.php" class="btn btn-dark btn-sm">Admin</a>
            <?php endif; ?>
            <a href="timeclock.php" class="btn btn-success btn-sm">ลงเวลา</a>
            <a href="leave_request.php" class="btn btn-primary btn-sm">ยื่นใบลา</a>
        </div>
    </div>

    <ul class="list-group list-group-flush small mb-3">
        <li class="list-group-item px-0 d-flex justify-content-between"><span class="text-muted">ตำแหน่งสิทธิ์ (Role):</span><span class="badge bg-dark"><?= e($info['role_code']) ?></span></li>
        <li class="list-group-item px-0 d-flex justify-content-between"><span class="text-muted">สาขาประจำ:</span><strong><?= e($info['branch_name'] ?? '-') ?></strong></li>
        <li class="list-group-item px-0 d-flex justify-content-between"><span class="text-muted">แผนก:</span><strong><?= e($info['dept_name'] ?? '-') ?></strong></li>
        <li class="list-group-item px-0 d-flex justify-content-between"><span class="text-muted">กะเวลาทำงาน:</span><strong><?= e($info['shift_name'] ?? 'ปกติ') ?> <?= !empty($info['start_time']) ? '('.substr($info['start_time'],0,5).'-'.substr($info['end_time'],0,5).')' : '' ?></strong></li>
        <li class="list-group-item px-0 d-flex justify-content-between"><span class="text-muted">เงื่อนไข GPS:</span><span><?= !empty($info['enforce_gps']) ? 'บังคับเช็กพิกัดสาขา' : 'ไม่บังคับ GPS' ?></span></li>
    </ul>

    <h6 class="fw-bold mb-2">โควต้าวันลาคงเหลือประจำปี <?= $yr ?></h6>
    <div class="row g-2">
        <?php foreach ($quotas as $q):
            $rem = (float)$q['total_days'] - (float)$q['used_days'];
        ?>
        <div class="col-4">
            <div class="border rounded-3 p-2 text-center bg-white">
                <div class="small text-muted"><?= e($q['name']) ?></div>
                <div class="fs-5 fw-bold text-primary"><?= $rem ?></div>
                <div style="font-size:0.7rem" class="text-secondary">จาก <?= (float)$q['total_days'] ?> วัน</div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
</div></body></html>