<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once dirname(__DIR__) . '/includes/auth_check.php';

$employee = requireEmployeeAuth($pdo, false);
$lineUserId = (string)$employee['line_user_id'];
$csrf = csrfToken();

$message = '';
$msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf($_POST['csrf_token'] ?? null, false);
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'check_in_out') {
        $rawType = strtoupper(trim((string)($_POST['log_type'] ?? 'IN')));
        $checkType = in_array($rawType, ['IN', 'OUT', 'CHECK-IN', 'CHECK-OUT'], true)
            ? (str_contains($rawType, 'OUT') ? 'OUT' : 'IN')
            : 'IN';

        $lat = isset($_POST['latitude']) && is_numeric($_POST['latitude']) ? (float)$_POST['latitude'] : null;
        $lng = isset($_POST['longitude']) && is_numeric($_POST['longitude']) ? (float)$_POST['longitude'] : null;

        $ins = $pdo->prepare(
            'INSERT INTO time_logs (line_user_id, check_type, check_time, latitude, longitude, status)
             VALUES (:line_user_id, :check_type, NOW(), :latitude, :longitude, :status)'
        );
        $ins->execute([
            ':line_user_id' => $lineUserId,
            ':check_type'   => $checkType,
            ':latitude'     => $lat,
            ':longitude'    => $lng,
            ':status'       => 'Normal',
        ]);

        $message = "บันทึกเวลา ({$checkType}) สำเร็จเรียบร้อยแล้ว";
        $msgType = 'success';
    }

    if ($action === 'request_leave') {
        $leaveType = trim((string)($_POST['leave_type'] ?? ''));
        $startDate = trim((string)($_POST['start_date'] ?? ''));
        $endDate = trim((string)($_POST['end_date'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));

        if ($leaveType === '' || $startDate === '' || $endDate === '' || $reason === '') {
            $message = 'กรุณากรอกข้อมูลการลาให้ครบถ้วน';
            $msgType = 'danger';
        } else {
            $insLeave = $pdo->prepare(
                'INSERT INTO leave_requests (line_user_id, leave_type, start_date, end_date, reason, status, manager_status, hr_status)
                 VALUES (:line_user_id, :leave_type, :start_date, :end_date, :reason, :status, :mgr_status, :hr_status)'
            );
            $insLeave->execute([
                ':line_user_id' => $lineUserId,
                ':leave_type'   => $leaveType,
                ':start_date'   => $startDate,
                ':end_date'     => $endDate,
                ':reason'       => $reason,
                ':status'       => 'Pending',
                ':mgr_status'   => 'Pending',
                ':hr_status'    => 'Pending',
            ]);

            $targetOrgId = (string)($employee['organization_id'] ?? $orgId ?? '');
            $approverStmt = $pdo->prepare(
                "SELECT organization_id, line_user_id FROM employees
                 WHERE role IN ('admin', 'hr', 'manager')
                   AND status IN ('Approved', 'Active')
                   AND line_user_id IS NOT NULL
                   AND TRIM(line_user_id) <> ''
                   AND (:oid = '' OR organization_id::text = :oid)"
            );
            $approverStmt->execute([':oid' => $targetOrgId]);
            $approvers = $approverStmt->fetchAll(PDO::FETCH_ASSOC);

            $leaveMsg = "📋 มีคำขอลาหยุดใหม่รออนุมัติ!\nพนักงาน: {$employee['full_name']}\nประเภท: {$leaveType}\nช่วงวันที่: {$startDate} ถึง {$endDate}\nเหตุผล: {$reason}";

            foreach ($approvers as $approver) {
                if (function_exists('hrSendLineFlex') && isset($pdo) && $pdo instanceof PDO) { hrSendLineFlex($pdo, (string)($approver['organization_id'] ?? $orgId ?? ''), (string)$approver['line_user_id'], 'คำขอลาหยุดใหม่รออนุมัติ', '#D97706', $leaveMsg, []); } else { sendLinePushNotification((string)$approver['line_user_id'], $leaveMsg); }
            }

            $message = 'ส่งคำขอลาเรียบร้อยแล้ว รอการอนุมัติจากผู้ดูแลระบบ';
            $msgType = 'success';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ระบบลงเวลาและลาพนักงาน</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-light">
<div class="container py-4" style="max-width: 600px;">
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body text-center">
            <h4 class="fw-bold text-primary">ยินดีต้อนรับ, <?= htmlspecialchars((string)$employee['full_name'], ENT_QUOTES, 'UTF-8') ?></h4>
            <p class="text-muted small mb-2">
                แผนก: <?= htmlspecialchars((string)($employee['department'] ?? '-'), ENT_QUOTES, 'UTF-8') ?> |
                สาขา: <?= htmlspecialchars((string)($employee['branch'] ?? '-'), ENT_QUOTES, 'UTF-8') ?> |
                บทบาท: <?= htmlspecialchars((string)$employee['role'], ENT_QUOTES, 'UTF-8') ?>
            </p>
            <?php if (in_array($employee['role'], ['admin', 'hr', 'manager'], true)): ?>
                <div class="mt-2">
                    <a href="../admin/index.php" class="btn btn-danger btn-sm fw-bold me-1"><i class="fa fa-cogs"></i> Admin Panel</a>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($message !== ''): ?>
        <div class="alert alert-<?= htmlspecialchars($msgType, ENT_QUOTES, 'UTF-8') ?> shadow-sm">
            <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-primary text-white fw-bold"><i class="fa fa-clock"></i> บันทึกเวลาทำงาน (Check-in / Out)</div>
        <div class="card-body text-center">
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="check_in_out">
                <input type="hidden" name="latitude" id="latitude">
                <input type="hidden" name="longitude" id="longitude">

                <div class="mb-3">
                    <select name="log_type" class="form-select w-50 mx-auto">
                        <option value="IN">เข้างาน (IN)</option>
                        <option value="OUT">ออกงาน (OUT)</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-success fw-bold px-4 py-2 shadow-sm">
                    <i class="fa fa-map-marker-alt me-1"></i> บันทึกเวลาทันที
                </button>
            </form>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-warning text-dark fw-bold"><i class="fa fa-calendar-plus"></i> ยื่นคำขอลาหยุด</div>
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="request_leave">
                <div class="mb-3">
                    <label class="form-label small fw-bold">ประเภทการลา</label>
                    <select name="leave_type" class="form-select" required>
                        <option value="ลาป่วย">ลาป่วย</option>
                        <option value="ลากิจ">ลากิจส่วนตัว</option>
                        <option value="ลาพักร้อน">ลาพักร้อน</option>
                    </select>
                </div>
                <div class="row mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-bold">ตั้งแต่วันที่</label>
                        <input type="date" name="start_date" class="form-control" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold">ถึงวันที่</label>
                        <input type="date" name="end_date" class="form-control" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">เหตุผลการลา</label>
                    <textarea name="reason" class="form-control" rows="2" required></textarea>
                </div>
                <button type="submit" class="btn btn-warning w-100 fw-bold shadow-sm">ส่งคำขอลา</button>
            </form>
        </div>
    </div>
</div>

<script>
if (navigator.geolocation) {
    navigator.geolocation.getCurrentPosition(function(position) {
        document.getElementById('latitude').value = position.coords.latitude;
        document.getElementById('longitude').value = position.coords.longitude;
    });
}
</script>
</body>
</html>
