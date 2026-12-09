<?php
// admin/dashboard.php
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';

$user = requireRole($pdo, ['admin', 'hr', 'manager'], '../register.php');
$role = normalizeRole((string)($user['role'] ?? 'employee'));
$allowedBranches = getAllowedBranchIds($pdo, $user);

$leaveCols   = dbGetColumns($pdo, 'leave_requests');
$hasHrStatus = in_array('hr_status', $leaveCols, true);
$hasLocked   = in_array('is_locked', $leaveCols, true);
$fileCol     = dbPickColumn($pdo, 'leave_requests', ['attachment_path', 'file_path', 'attachment']);

$branchTable = dbPickTable($pdo, ['branch_locations', 'branches']);
$branchNameCol = $branchTable ? (dbPickColumn($pdo, $branchTable, ['branch_name', 'name', 'title']) ?? 'id') : null;

$attTable = dbPickTable($pdo, ['time_logs', 'attendance_logs', 'attendance']);
$attTimeCol = $attTable ? dbPickColumn($pdo, $attTable, ['check_time', 'punch_time', 'log_time', 'created_at']) : null;
$attDateCol = $attTable ? dbPickColumn($pdo, $attTable, ['log_date']) : null;
$attUserCol = $attTable ? (dbPickColumn($pdo, $attTable, ['line_user_id', 'employee_id', 'user_id']) ?? 'line_user_id') : null;

$flashSuccess = '';
$flashError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['leave_id'])) {
    require_csrf();
    $leaveId = (int)$_POST['leave_id'];
    $action  = (string)$_POST['action'];
    $remark  = trim((string)($_POST['remark'] ?? ''));

    $branchIdSelect = in_array('branch_id', $leaveCols, true)
        ? 'COALESCE(l.branch_id, e.default_branch_id) AS effective_branch_id'
        : 'e.default_branch_id AS effective_branch_id';

    $stmt = $pdo->prepare("
        SELECT l.*, e.default_branch_id, {$branchIdSelect}
        FROM leave_requests l
        LEFT JOIN employees e ON e.line_user_id = l.line_user_id
        WHERE l.id = :id LIMIT 1
    ");
    $stmt->execute([':id' => $leaveId]);
    $leave = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$leave) {
        $flashError = 'ไม่พบข้อมูลใบลาที่ระบุ';
    } elseif ($allowedBranches !== null && !in_array((int)($leave['effective_branch_id'] ?? 0), $allowedBranches, true)) {
        $flashError = 'คุณไม่มีสิทธิ์จัดการใบลาของสาขานี้';
    } elseif ($hasLocked && !empty($leave['is_locked']) && !in_array($role, ['admin', 'hr'], true)) {
        $flashError = 'ใบลานี้ถูกล็อกแล้ว ไม่สามารถแก้ไขได้';
    } else {
        try {
            $sets   = [];
            $params = [':id' => $leaveId];

            if ($action === 'approve_manager') {
                $sets[] = "status = 'Approved'";
                if ($hasHrStatus && in_array($role, ['admin', 'hr'], true)) {
                    $sets[] = "hr_status = 'Approved'";
                    if ($hasLocked) {
                        $sets[] = "is_locked = 1";
                    }
                }
            } elseif ($action === 'approve_hr' && in_array($role, ['admin', 'hr'], true)) {
                $sets[] = "status = 'Approved'";
                if ($hasHrStatus) {
                    $sets[] = "hr_status = 'Approved'";
                }
                if ($hasLocked) {
                    $sets[] = "is_locked = 1";
                }
            } elseif ($action === 'reject') {
                $sets[] = "status = 'Rejected'";
                if ($hasHrStatus) {
                    $sets[] = "hr_status = 'Rejected'";
                }
                if ($hasLocked) {
                    $sets[] = "is_locked = 1";
                }
            }

            if (in_array('approver_remark', $leaveCols, true) && $remark !== '') {
                $sets[] = "approver_remark = :remark";
                $params[':remark'] = $remark;
            }
            if (in_array('approved_by', $leaveCols, true)) {
                $sets[] = "approved_by = :by";
                $params[':by'] = $user['id'];
            }
            if (in_array('approved_at', $leaveCols, true)) {
                $sets[] = "approved_at = NOW()";
            }

            if (!empty($sets)) {
                $sql = "UPDATE leave_requests SET " . implode(', ', $sets) . " WHERE id = :id";
                $pdo->prepare($sql)->execute($params);
                $flashSuccess = 'อัปเดตสถานะใบลาเรียบร้อยแล้ว';
            }
        } catch (Throwable $e) {
            $flashError = 'เกิดข้อผิดพลาดในการบันทึก: ' . $e->getMessage();
        }
    }
}

$filterDate = $_GET['date'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterDate)) {
    $filterDate = date('Y-m-d');
}

$branchWhere = '';
$branchParams = [];
if ($allowedBranches !== null) {
    if (empty($allowedBranches)) {
        $branchWhere = ' AND 1=0 ';
    } else {
        $placeholders = implode(',', array_fill(0, count($allowedBranches), '?'));
        $branchWhere = " AND e.default_branch_id IN ({$placeholders}) ";
        $branchParams = $allowedBranches;
    }
}

$stmtEmp = $pdo->prepare("SELECT COUNT(*) FROM employees e WHERE LOWER(COALESCE(e.status, 'active')) IN ('active', 'approved') {$branchWhere}");
$stmtEmp->execute($branchParams);
$totalEmployees = (int)$stmtEmp->fetchColumn();

$checkedInCount = 0;
if ($attTable && $attUserCol && ($attDateCol || $attTimeCol)) {
    $joinEmpCond = ($attUserCol === 'line_user_id') ? 'e.line_user_id = a.line_user_id' : "e.{$attUserCol} = a.{$attUserCol}";
    $dateCond = $attDateCol ? "a.{$attDateCol} = ?" : "DATE(a.{$attTimeCol}) = ?";
    $attParams = array_merge([$filterDate], $branchParams);
    $stmtAtt = $pdo->prepare("
        SELECT COUNT(DISTINCT a.{$attUserCol})
        FROM {$attTable} a
        INNER JOIN employees e ON {$joinEmpCond}
        WHERE {$dateCond} {$branchWhere}
    ");
    $stmtAtt->execute($attParams);
    $checkedInCount = (int)$stmtAtt->fetchColumn();
}

$pendingCond = $hasHrStatus
    ? "(l.status = 'Pending' OR (l.status = 'Approved' AND COALESCE(l.hr_status, 'Pending') = 'Pending'))"
    : "l.status = 'Pending'";

$branchJoin = ($branchTable && $branchNameCol)
    ? "LEFT JOIN {$branchTable} b ON b.id = e.default_branch_id"
    : "";
$branchSelect = ($branchTable && $branchNameCol)
    ? ", COALESCE(b.{$branchNameCol}, e.branch) AS branch_name"
    : ", e.branch AS branch_name";

$orderCol = in_array('created_at', $leaveCols, true) ? 'l.created_at DESC, l.id DESC' : 'l.id DESC';

$stmtLeaves = $pdo->prepare("
    SELECT l.*, e.full_name, e.employee_code {$branchSelect}
    FROM leave_requests l
    INNER JOIN employees e ON e.line_user_id = l.line_user_id
    {$branchJoin}
    WHERE {$pendingCond} {$branchWhere}
    ORDER BY {$orderCol}
    LIMIT 30
");
$stmtLeaves->execute($branchParams);
$pendingLeaves = $stmtLeaves->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>แดชบอร์ดผู้ดูแลระบบ - <?= e(APP_NAME) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
</head>
<body class="bg-light">
<nav class="navbar navbar-expand-lg navbar-dark bg-primary shadow-sm">
    <div class="container-fluid">
        <a class="navbar-brand fw-bold" href="dashboard.php"><i class="fa-solid fa-gauge-high me-2"></i>HR Dashboard</a>
        <div class="d-flex gap-2">
            <a href="index.php" class="btn btn-outline-light btn-sm"><i class="fa-solid fa-sliders me-1"></i>จัดการระบบเต็มรูปแบบ</a>
        </div>
    </div>
</nav>

<div class="container-fluid py-4">
    <?php if ($flashSuccess): ?>
        <div class="alert alert-success alert-dismissible fade show"><?= e($flashSuccess) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>
    <?php if ($flashError): ?>
        <div class="alert alert-danger alert-dismissible fade show"><?= e($flashError) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>

    <form method="get" class="row g-2 align-items-center mb-4">
        <div class="col-auto">
            <label class="col-form-label fw-semibold">วันที่ตรวจสอบ:</label>
        </div>
        <div class="col-auto">
            <input type="date" name="date" value="<?= e($filterDate) ?>" class="form-control form-control-sm">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter me-1"></i>แสดงข้อมูล</button>
        </div>
    </form>

    <div class="row g-3 mb-4">
        <div class="col-6 col-md-4">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">พนักงานทั้งหมด (Active/Approved)</div>
                    <div class="fs-3 fw-bold text-primary"><?= number_format($totalEmployees) ?> <span class="fs-6 fw-normal">คน</span></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-4">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">ลงเวลาเข้างาน (<?= e($filterDate) ?>)</div>
                    <div class="fs-3 fw-bold text-success"><?= number_format($checkedInCount) ?> <span class="fs-6 fw-normal">คน</span></div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">ใบลารออนุมัติทั้งหมด</div>
                    <div class="fs-3 fw-bold text-warning"><?= number_format(count($pendingLeaves)) ?> <span class="fs-6 fw-normal">รายการ</span></div>
                </div>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h6 class="mb-0 fw-bold"><i class="fa-solid fa-file-signature me-2 text-primary"></i>รายการใบลารอดำเนินการ</h6>
            <a href="index.php?tab=leave-panel" class="btn btn-sm btn-outline-primary">ดูทั้งหมด</a>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>พนักงาน</th>
                        <th>สาขา</th>
                        <th>ประเภทการลา</th>
                        <th>วันที่ลา</th>
                        <th>สถานะหัวหน้า</th>
                        <?php if ($hasHrStatus): ?><th>สถานะ HR</th><?php endif; ?>
                        <th>ไฟล์แนบ</th>
                        <th class="text-end">จัดการ</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($pendingLeaves)): ?>
                    <tr><td colspan="8" class="text-center text-muted py-4">ไม่มีรายการใบลารออนุมัติ</td></tr>
                <?php else: ?>
                    <?php foreach ($pendingLeaves as $lv): ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e($lv['full_name'] ?? '-') ?></div>
                                <small class="text-muted"><?= e($lv['employee_code'] ?? '-') ?></small>
                            </td>
                            <td><?= e($lv['branch_name'] ?: '-') ?></td>
                            <td><?= e($lv['leave_type'] ?? '-') ?></td>
                            <td><?= e(($lv['start_date'] ?? '') . ' ถึง ' . ($lv['end_date'] ?? '')) ?></td>
                            <td><span class="badge bg-secondary"><?= e($lv['status'] ?? 'Pending') ?></span></td>
                            <?php if ($hasHrStatus): ?>
                                <td><span class="badge bg-info text-dark"><?= e($lv['hr_status'] ?? 'Pending') ?></span></td>
                            <?php endif; ?>
                            <td>
                                <?php if ($fileCol && !empty($lv[$fileCol])): ?>
                                    <a href="../user/download_attachment.php?id=<?= (int)$lv['id'] ?>&action=view" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary">
                                        <i class="fa-solid fa-paperclip"></i> ดูไฟล์
                                    </a>
                                <?php else: ?>
                                    <span class="text-muted small">-</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <form method="post" class="d-inline-flex gap-1">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="leave_id" value="<?= (int)$lv['id'] ?>">
                                    <?php if (($lv['status'] ?? 'Pending') === 'Pending'): ?>
                                        <button type="submit" name="action" value="approve_manager" class="btn btn-sm btn-success" title="อนุมัติ">
                                            <i class="fa-solid fa-check"></i> อนุมัติ
                                        </button>
                                    <?php elseif ($hasHrStatus && in_array($role, ['admin', 'hr'], true)): ?>
                                        <button type="submit" name="action" value="approve_hr" class="btn btn-sm btn-primary" title="HR ยืนยัน">
                                            <i class="fa-solid fa-check-double"></i> HR ยืนยัน
                                        </button>
                                    <?php endif; ?>
                                    <button type="submit" name="action" value="reject" class="btn btn-sm btn-outline-danger" title="ไม่อนุมัติ">
                                        <i class="fa-solid fa-xmark"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
