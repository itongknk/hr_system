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

if (!function_exists('hrRequireRole')) {
    require_once __DIR__ . '/../includes/auth.php';
}
$actor = hrRequireRole($pdo, ['super_admin', 'org_admin', 'hr', 'branch_manager', 'manager']);
$orgId = (string)($actor['organization_id'] ?? $_SESSION['organization_id'] ?? '');
if ($orgId === '') {
    http_response_code(403);
    exit('Forbidden');
}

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
if (!in_array($roleFilter, ['', 'employee', 'manager', 'branch_manager', 'technician', 'hr', 'executive', 'org_admin', 'super_admin', 'admin'], true)) {
    $roleFilter = '';
}

$filename = sprintf('%s_report_%s_to_%s_%s.csv', $reportType, $startDate, $endDate, date('Ymd_His'));

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . basename($filename) . '"');
header('X-Content-Type-Options: nosniff');

$output = fopen('php://output', 'w');
if ($output === false) {
    exit;
}

fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

try {
    if ($reportType === 'attendance') {
        fputcsv($output, ['รหัสพนักงาน', 'ชื่อ - นามสกุล', 'แผนก', 'สาขา', 'สิทธิ์', 'ประเภทบันทึก', 'เวลาที่บันทึก', 'สถานะ']);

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
                LEFT JOIN employees e ON e.id = t.employee_id AND e.organization_id = t.organization_id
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
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, [
                $row['employee_code'],
                $row['full_name'],
                $row['department'],
                $row['branch'],
                $row['role'],
                $row['check_type'] !== '' ? $row['check_type'] : '-',
                $row['check_time'],
                $row['status'],
            ]);
        }
    } elseif ($reportType === 'leave') {
        fputcsv($output, ['รหัสพนักงาน', 'ชื่อ - นามสกุล', 'แผนก', 'สาขา', 'ประเภทการลา', 'วันที่เริ่มลา', 'ถึงวันที่', 'จำนวนวัน', 'สถานะ']);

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
                LEFT JOIN employees e ON e.id = l.employee_id AND e.organization_id = l.organization_id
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
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $days = max(1, (int)($row['calc_days'] ?? 1));
            fputcsv($output, [
                $row['employee_code'],
                $row['full_name'],
                $row['department'],
                $row['branch'],
                $row['leave_type'],
                $row['start_date'],
                $row['end_date'],
                $days,
                $row['status'],
            ]);
        }
    } else {
        fputcsv($output, ['รหัสพนักงาน', 'ชื่อ - นามสกุล', 'อีเมล', 'แผนก', 'สาขา', 'บทบาท', 'สถานะบัญชี']);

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
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, [
                $row['employee_code'],
                $row['full_name'],
                $row['email'],
                $row['department'],
                $row['branch'],
                $row['role'],
                $row['status'],
            ]);
        }
    }
} catch (Throwable $e) {
    error_log('export_excel error: ' . $e->getMessage());
    fputcsv($output, ['เกิดข้อผิดพลาดในการสร้างไฟล์รายงาน']);
}

fclose($output);
exit;
