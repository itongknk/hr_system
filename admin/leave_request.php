<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Bangkok');

$configPath = file_exists(__DIR__ . '/../config/config.php')
    ? __DIR__ . '/../config/config.php'
    : __DIR__ . '/config.php';
$authPath = file_exists(__DIR__ . '/../config/auth.php')
    ? __DIR__ . '/../config/auth.php'
    : __DIR__ . '/auth.php';

require_once $configPath;
require_once $authPath;

if (!isset($pdo) && isset($conn)) {
    $pdo = $conn;
}

$employee = requireEmployeeAuth($pdo, false);
$lineUserId = (string)$employee['line_user_id'];
$orgId      = trim((string)($employee['organization_id'] ?? ''));
$empId      = trim((string)($employee['id'] ?? ''));
if ($orgId === '' || $empId === '') {
    http_response_code(403);
    exit('Organization scope missing.');
}
$csrf = csrfToken();

$leaveTypesList = [];
try {
    $leaveTypesList = $pdo->query('SELECT id, type_name, default_days FROM leave_types ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $leaveTypesList = [];
}

$successMsg = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_leave'])) {
    verifyCsrf($_POST['csrf_token'] ?? null, false);

    $leaveType = trim((string)($_POST['leave_type'] ?? ''));
    $startDate = trim((string)($_POST['start_date'] ?? ''));
    $endDate   = trim((string)($_POST['end_date'] ?? ''));
    $reason    = trim((string)($_POST['reason'] ?? ''));

    if ($leaveType === '' || $startDate === '' || $endDate === '' || $reason === '') {
        $errorMsg = 'กรุณากรอกข้อมูลการลาให้ครบถ้วน';
    } elseif ($startDate > $endDate) {
        $errorMsg = 'วันที่เริ่มลาต้องไม่เกินวันที่สิ้นสุดการลา';
    } else {
        try {
            $pdo->beginTransaction();

            $ins = $pdo->prepare(
                "INSERT INTO leave_requests
                 (organization_id, employee_id, line_user_id, leave_type, start_date, end_date, reason, status, manager_status, hr_status, is_locked)
                 VALUES (:organization_id, :employee_id, :line_user_id, :leave_type, :start_date, :end_date, :reason, 'Pending', 'Pending', 'Pending', 0)"
            );
            $ins->execute([
                ':organization_id' => $orgId,
                ':employee_id'     => $empId,
                ':line_user_id'    => $lineUserId,
                ':leave_type'      => $leaveType,
                ':start_date'      => $startDate,
                ':end_date'        => $endDate,
                ':reason'          => $reason,
            ]);

            $pdo->commit();
            $successMsg = 'ส่งคำขอการลาเรียบร้อยแล้ว';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('leave_request error: ' . $e->getMessage());
            $errorMsg = 'เกิดข้อผิดพลาดในการบันทึกข้อมูล';
        }
    }
}

$myLeaves = [];
try {
    $q = $pdo->prepare(
        'SELECT id, leave_type, start_date, end_date, reason, status, manager_status, hr_status, is_locked
         FROM leave_requests
         WHERE organization_id = :organization_id AND employee_id = :employee_id AND line_user_id = :line_user_id
         ORDER BY id DESC
         LIMIT 15'
    );
    $q->execute([':organization_id' => $orgId, ':employee_id' => $empId, ':line_user_id' => $lineUserId]);
    $myLeaves = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $myLeaves = [];
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ยื่นใบลาหยุดงาน</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light py-4">
<div class="container" style="max-width: 680px;">
    <div class="card shadow-sm border-0 p-4">
        <h4 class="fw-bold mb-1">ยื่นใบลาหยุดงาน</h4>
        <p class="text-muted small mb-4">
            ผู้ยื่นคำขอ: <strong><?= htmlspecialchars((string)$employee['full_name'], ENT_QUOTES, 'UTF-8') ?></strong> |
            สาขา: <?= htmlspecialchars((string)($employee['branch'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>
        </p>

        <?php if ($successMsg !== ''): ?>
            <div class="alert alert-success"><?= htmlspecialchars($successMsg, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php if ($errorMsg !== ''): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

            <div class="mb-3">
                <label class="form-label fw-bold">ประเภทการลา</label>
                <select name="leave_type" class="form-select" required>
                    <option value="">-- เลือกประเภทการลา --</option>
                    <?php foreach ($leaveTypesList as $lt): ?>
                        <?php $tName = (string)($lt['type_name'] ?? ''); ?>
                        <?php if ($tName !== ''): ?>
                            <option value="<?= htmlspecialchars($tName, ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($tName, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-bold">วันที่เริ่มลา</label>
                    <input type="date" name="start_date" class="form-control" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold">ถึงวันที่</label>
                    <input type="date" name="end_date" class="form-control" required>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label fw-bold">เหตุผลการลา</label>
                <textarea name="reason" class="form-control" rows="3" required></textarea>
            </div>

            <button type="submit" name="submit_leave" class="btn btn-primary w-100 fw-bold">ส่งใบลาหยุด</button>
        </form>

        <hr class="my-4">
        <h6 class="fw-bold mb-3">ประวัติการยื่นใบลา</h6>
        <div class="table-responsive">
            <table class="table table-bordered table-sm align-middle text-center small">
                <thead class="table-light">
                    <tr>
                        <th>ประเภท</th>
                        <th>ช่วงวันที่</th>
                        <th>Manager</th>
                        <th>HR</th>
                        <th>สถานะ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($myLeaves)): ?>
                        <tr><td colspan="5" class="text-muted py-3">ยังไม่มีประวัติการยื่นใบลา</td></tr>
                    <?php else: foreach ($myLeaves as $l): ?>
                        <tr>
                            <td><?= htmlspecialchars((string)$l['leave_type'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)$l['start_date'], ENT_QUOTES, 'UTF-8') ?> ถึง <?= htmlspecialchars((string)$l['end_date'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)($l['manager_status'] ?? 'Pending'), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)($l['hr_status'] ?? 'Pending'), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?php if (!function_exists('getStatusBadgeClass')) { require_once __DIR__ . '/../includes/functions.php'; } $badgeStatus = (string)($l['hr_status'] ?? $l['manager_status'] ?? $l['status'] ?? 'pending'); ?><span class="badge <?= htmlspecialchars(getStatusBadgeClass($badgeStatus), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($badgeStatus, ENT_QUOTES, 'UTF-8') ?></span></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>
