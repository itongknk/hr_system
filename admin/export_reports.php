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

if (!($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Database connection not initialized');
}

$actor = checkAccess(['admin', 'hr', 'manager'], $pdo, false);

$reportType = strtolower(trim((string)($_GET['report_type'] ?? ($_GET['type'] ?? 'attendance'))));
if ($reportType === 'time') {
    $reportType = 'attendance';
}
if (!in_array($reportType, ['attendance', 'leave', 'employees'], true)) {
    $reportType = 'attendance';
}

$startDate = trim((string)($_GET['start_date'] ?? date('Y-m-01')));
$endDate   = trim((string)($_GET['end_date'] ?? date('Y-m-t')));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
    $startDate = date('Y-m-01');
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
    $endDate = date('Y-m-t');
}
if ($startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}

$requestedBranch = trim((string)($_GET['branch'] ?? ''));
$branchScope = getBranchScope($actor, $requestedBranch !== '' ? $requestedBranch : null);

$deptFilter = trim((string)($_GET['department'] ?? ($_GET['department_id'] ?? '')));
$roleFilter = strtolower(trim((string)($_GET['role'] ?? '')));
if (!in_array($roleFilter, ['', 'employee', 'manager', 'hr', 'admin'], true)) {
    $roleFilter = '';
}

$departments = [];
$branches = [];
try {
    $departments = $pdo->query('SELECT id, department_name FROM departments ORDER BY department_name ASC')->fetchAll(PDO::FETCH_ASSOC);
    $branches = $pdo->query('SELECT id, branch_name FROM branch_locations ORDER BY branch_name ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('export_reports lookup error: ' . $e->getMessage());
}

$rows = [];
try {
    if ($reportType === 'attendance') {
        $sql = "SELECT
                    COALESCE(e.employee_code, '-') AS employee_code,
                    COALESCE(e.full_name, t.line_user_id) AS full_name,
                    COALESCE(e.department, '-') AS department,
                    COALESCE(e.branch, '-') AS branch,
                    COALESCE(e.role, 'employee') AS role,
                    t.check_type,
                    t.check_time,
                    COALESCE(NULLIF(t.status, ''), 'Normal') AS status
                FROM time_logs t
                LEFT JOIN employees e ON e.line_user_id = t.line_user_id
                WHERE DATE(t.check_time) BETWEEN :start_date AND :end_date";
        $params = [
            ':start_date' => $startDate,
            ':end_date'   => $endDate,
        ];

        if (!$branchScope['all_branches']) {
            $sql .= " AND COALESCE(e.branch, '') = :scope_branch";
            $params[':scope_branch'] = (string)$branchScope['branch'];
        }
        if ($deptFilter !== '') {
            $sql .= " AND e.department = :department";
            $params[':department'] = $deptFilter;
        }
        if ($roleFilter !== '') {
            $sql .= " AND LOWER(COALESCE(e.role, 'employee')) = :role";
            $params[':role'] = $roleFilter;
        }
        $sql .= " ORDER BY t.check_time DESC, t.id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($reportType === 'leave') {
        $sql = "SELECT
                    COALESCE(e.employee_code, '-') AS employee_code,
                    COALESCE(e.full_name, l.line_user_id) AS full_name,
                    COALESCE(e.department, '-') AS department,
                    COALESCE(e.branch, '-') AS branch,
                    l.leave_type,
                    l.start_date,
                    l.end_date,
                    (DATEDIFF(l.end_date, l.start_date) + 1) AS calc_days,
                    l.status
                FROM leave_requests l
                LEFT JOIN employees e ON e.line_user_id = l.line_user_id
                WHERE (l.start_date <= :end_date AND l.end_date >= :start_date)";
        $params = [
            ':start_date' => $startDate,
            ':end_date'   => $endDate,
        ];

        if (!$branchScope['all_branches']) {
            $sql .= " AND COALESCE(e.branch, '') = :scope_branch";
            $params[':scope_branch'] = (string)$branchScope['branch'];
        }
        if ($deptFilter !== '') {
            $sql .= " AND e.department = :department";
            $params[':department'] = $deptFilter;
        }
        if ($roleFilter !== '') {
            $sql .= " AND LOWER(COALESCE(e.role, 'employee')) = :role";
            $params[':role'] = $roleFilter;
        }
        $sql .= " ORDER BY l.start_date DESC, l.id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $sql = "SELECT
                    COALESCE(employee_code, '-') AS employee_code,
                    full_name,
                    COALESCE(email, '-') AS email,
                    COALESCE(department, '-') AS department,
                    COALESCE(branch, '-') AS branch,
                    role,
                    COALESCE(status, 'Pending') AS status
                FROM employees
                WHERE 1=1";
        $params = [];

        if (!$branchScope['all_branches']) {
            $sql .= " AND COALESCE(branch, '') = :scope_branch";
            $params[':scope_branch'] = (string)$branchScope['branch'];
        }
        if ($deptFilter !== '') {
            $sql .= " AND department = :department";
            $params[':department'] = $deptFilter;
        }
        if ($roleFilter !== '') {
            $sql .= " AND LOWER(COALESCE(role, 'employee')) = :role";
            $params[':role'] = $roleFilter;
        }
        $sql .= " ORDER BY id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    error_log('export_reports query error: ' . $e->getMessage());
    $rows = [];
}

$exportQuery = http_build_query([
    'report_type' => $reportType,
    'start_date'  => $startDate,
    'end_date'    => $endDate,
    'branch'      => $branchScope['all_branches'] ? $requestedBranch : (string)$branchScope['branch'],
    'department'  => $deptFilter,
    'role'        => $roleFilter,
]);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ระบบรายงานและส่งออกข้อมูล</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-light">
<div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="mb-0"><i class="fa fa-file-excel text-success"></i> ระบบรายงานและส่งออกข้อมูล</h2>
            <small class="text-muted">
                ผู้ใช้งาน: <?= htmlspecialchars((string)$actor['full_name'], ENT_QUOTES, 'UTF-8') ?>
                (บทบาท: <?= htmlspecialchars((string)$actor['role'], ENT_QUOTES, 'UTF-8') ?><?= !$branchScope['all_branches'] ? ' | สาขา: ' . htmlspecialchars((string)$branchScope['branch'], ENT_QUOTES, 'UTF-8') : '' ?>)
            </small>
        </div>
        <a href="index.php" class="btn btn-secondary btn-sm"><i class="fa fa-arrow-left"></i> กลับหน้าหลัก</a>
    </div>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <form method="GET" class="row g-3">
                <div class="col-md-3">
                    <label class="form-label fw-bold small">ประเภทรายงาน</label>
                    <select name="report_type" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="attendance" <?= $reportType === 'attendance' ? 'selected' : '' ?>>รายงานการลงเวลา (Attendance)</option>
                        <option value="leave" <?= $reportType === 'leave' ? 'selected' : '' ?>>รายงานการลา (Leave Requests)</option>
                        <option value="employees" <?= $reportType === 'employees' ? 'selected' : '' ?>>รายงานข้อมูลพนักงาน (Employees)</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">ตั้งแต่วันที่</label>
                    <input type="date" name="start_date" class="form-control form-control-sm" value="<?= htmlspecialchars($startDate, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">ถึงวันที่</label>
                    <input type="date" name="end_date" class="form-control form-control-sm" value="<?= htmlspecialchars($endDate, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">สิทธิ์ใช้งาน (Role)</label>
                    <select name="role" class="form-select form-select-sm">
                        <option value="">-- ทุก Role --</option>
                        <option value="employee" <?= $roleFilter === 'employee' ? 'selected' : '' ?>>employee</option>
                        <option value="manager" <?= $roleFilter === 'manager' ? 'selected' : '' ?>>manager</option>
                        <option value="hr" <?= $roleFilter === 'hr' ? 'selected' : '' ?>>hr</option>
                        <option value="admin" <?= $roleFilter === 'admin' ? 'selected' : '' ?>>admin</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold small">แผนก</label>
                    <select name="department" class="form-select form-select-sm">
                        <option value="">-- ทุกแผนก --</option>
                        <?php foreach ($departments as $dept): ?>
                            <?php $dName = (string)($dept['department_name'] ?? ''); ?>
                            <option value="<?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?>" <?= $deptFilter === $dName ? 'selected' : '' ?>>
                                <?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php if ($branchScope['all_branches']): ?>
                <div class="col-md-3">
                    <label class="form-label fw-bold small">สาขา</label>
                    <select name="branch" class="form-select form-select-sm">
                        <option value="">-- ทุกสาขา --</option>
                        <?php foreach ($branches as $br): ?>
                            <?php $bName = (string)($br['branch_name'] ?? ''); ?>
                            <option value="<?= htmlspecialchars($bName, ENT_QUOTES, 'UTF-8') ?>" <?= $requestedBranch === $bName ? 'selected' : '' ?>>
                                <?= htmlspecialchars($bName, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <div class="col text-end align-self-end">
                    <button type="submit" class="btn btn-primary btn-sm px-4"><i class="fa fa-search"></i> กรองข้อมูล</button>
                    <a href="export_excel.php?<?= htmlspecialchars($exportQuery, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-success btn-sm px-4">
                        <i class="fa fa-file-excel"></i> ดาวน์โหลด Excel (CSV)
                    </a>
                </div>
            </form>
        </div>
    </div>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white py-3">
            <h5 class="mb-0 text-primary fw-bold"><i class="fa fa-table"></i> แสดงตัวอย่างข้อมูล [<?= strtoupper(htmlspecialchars($reportType, ENT_QUOTES, 'UTF-8')) ?>] (<?= count($rows) ?> รายการ)</h5>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-striped table-hover mb-0 align-middle small text-center">
                    <thead class="table-dark">
                        <tr>
                            <?php if ($reportType === 'attendance'): ?>
                                <th>รหัสพนักงาน</th>
                                <th>ชื่อ - นามสกุล</th>
                                <th>แผนก</th>
                                <th>สาขา</th>
                                <th>สิทธิ์</th>
                                <th>ประเภทบันทึก</th>
                                <th>เวลาที่บันทึก</th>
                                <th>สถานะ</th>
                            <?php elseif ($reportType === 'leave'): ?>
                                <th>รหัสพนักงาน</th>
                                <th>ชื่อ - นามสกุล</th>
                                <th>แผนก</th>
                                <th>สาขา</th>
                                <th>ประเภทการลา</th>
                                <th>ช่วงวันที่</th>
                                <th>จำนวนวัน</th>
                                <th>สถานะ</th>
                            <?php else: ?>
                                <th>รหัสพนักงาน</th>
                                <th>ชื่อ - นามสกุล</th>
                                <th>อีเมล</th>
                                <th>แผนก</th>
                                <th>สาขา</th>
                                <th>บทบาท</th>
                                <th>สถานะบัญชี</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rows)): ?>
                            <tr><td colspan="8" class="py-4 text-muted">ไม่พบข้อมูลตามเงื่อนไขที่เลือก</td></tr>
                        <?php else: foreach ($rows as $row): ?>
                            <tr>
                                <?php if ($reportType === 'attendance'): ?>
                                    <td><?= htmlspecialchars((string)($row['employee_code'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-start"><?= htmlspecialchars((string)($row['full_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string)($row['department'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string)($row['branch'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><span class="badge bg-secondary"><?= htmlspecialchars((string)($row['role'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><span class="badge bg-info text-dark"><?= htmlspecialchars((string)(($row['check_type'] ?? '') !== '' ? $row['check_type'] : '-'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><?= htmlspecialchars((string)($row['check_time'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><span class="badge bg-success"><?= htmlspecialchars((string)(($row['status'] ?? '') !== '' ? $row['status'] : 'Normal'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                <?php elseif ($reportType === 'leave'): ?>
                                    <td><?= htmlspecialchars((string)($row['employee_code'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-start"><?= htmlspecialchars((string)($row['full_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string)($row['department'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string)($row['branch'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string)($row['leave_type'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string)($row['start_date'] ?? '-'), ENT_QUOTES, 'UTF-8') ?> ถึง <?= htmlspecialchars((string)($row['end_date'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= max(1, (int)($row['calc_days'] ?? 1)) ?> วัน</td>
                                    <td><span class="badge bg-warning text-dark"><?= htmlspecialchars((string)($row['status'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                <?php else: ?>
                                    <td><?= htmlspecialchars((string)($row['employee_code'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-start"><?= htmlspecialchars((string)($row['full_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string)($row['email'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string)($row['department'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string)($row['branch'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><span class="badge bg-secondary"><?= htmlspecialchars((string)($row['role'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><span class="badge bg-success"><?= htmlspecialchars((string)($row['status'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</body>
</html>
