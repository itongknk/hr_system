<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

date_default_timezone_set('Asia/Bangkok');

// 1. โหลดไฟล์ตั้งค่า / ฐานข้อมูล / สิทธิ์ของระบบที่มีอยู่จริง
foreach ([
    __DIR__ . '/../config/config.php',
    __DIR__ . '/../includes/auth_check.php',
    __DIR__ . '/../includes/google_drive_service_account.php',
    __DIR__ . '/../includes/ReportAndDriveService.php',
    __DIR__ . '/../config/db.php',
    __DIR__ . '/../config/database.php',
    __DIR__ . '/../includes/db.php',
] as $bootFile) {
    if (file_exists($bootFile)) {
        require_once $bootFile;
    }
}

// 2. เชื่อมต่อฐานข้อมูลจริง company_db (ไม่สร้าง mockdata หรือ seed ข้อมูลเริ่มต้น)
if (!isset($pdo) || !($pdo instanceof PDO)) {
    if (defined('DB_DSN') && defined('DB_USER')) {
        $pdo = new PDO(DB_DSN, DB_USER, defined('DB_PASS') ? DB_PASS : '');
    } else {
        $pdo = new PDO('mysql:host=127.0.0.1;dbname=company_db;charset=utf8mb4', 'root', '');
    }
}
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$driverName = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
$isSqlite   = ($driverName === 'sqlite');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf_token'];

function sanitizeHttpUrl(string $url): string {
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (preg_match('#^(https?://|/|\.\./)#i', $url)) {
        return $url;
    }
    return '';
}

function normalizeAdminRole(string $role): string {
    $r = strtolower(trim($role));
    if ($r === '') {
        return 'employee';
    }
    $aliases = [
        'admin'          => 'admin',
        'superadmin'     => 'admin',
        'super_admin'    => 'admin',
        'org_admin'      => 'admin',
        'executive'      => 'hr',
        'hr'             => 'hr',
        'hr_admin'       => 'hr',
        'manager'        => 'manager',
        'branch_manager' => 'manager',
        'supervisor'     => 'manager',
        'staff'          => 'manager',
        'technician'       => 'technician',
        'tech'             => 'technician',
        'maintenance_tech' => 'technician',
        'employee'       => 'employee',
    ];
    return $aliases[$r] ?? 'employee';
}

function getAdminRoleMeta(string $role): array {
    $map = [
        'admin'    => ['label' => 'Super Admin'],
        'hr'       => ['label' => 'Company / HR Admin'],
        'manager'  => ['label' => 'Branch Manager / Supervisor'],
        'employee' => ['label' => 'Employee'],
    ];
    $norm = normalizeAdminRole($role);
    return $map[$norm] ?? ['label' => 'Employee'];
}

function validateBranchCoordinates(float $lat, float $lng): ?string {
    if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
        return 'ละติจูดหรือลองจิจูดอยู่นอกช่วงที่ถูกต้อง';
    }
    if (abs($lat) < 0.00001 && abs($lng) < 0.00001) {
        return 'พิกัดเป็น 0,0 กรุณาตรวจสอบตำแหน่งสาขา';
    }
    return null;
}

function maskSecretValue(string $val): string {
    $val = trim($val);
    if ($val === '') {
        return 'ยังไม่ได้ตั้งค่า';
    }
    $len = mb_strlen($val);
    if ($len <= 6) {
        return str_repeat('*', $len);
    }
    return mb_substr($val, 0, 3) . str_repeat('*', min(8, $len - 6)) . mb_substr($val, -3);
}

if (!function_exists('dbTableExists')) {
    function dbTableExists(PDO $pdo, string $tableName): bool {
        try {
            $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name = :t");
                $stmt->execute([':t' => $tableName]);
                return (bool)$stmt->fetchColumn();
            }
            $stmt = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = :t LIMIT 1");
            $stmt->execute([':t' => $tableName]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('dbGetColumns')) {
    function dbGetColumns(PDO $pdo, string $tableName): array {
        if (!dbTableExists($pdo, $tableName)) {
            return [];
        }
        try {
            $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $cols = [];
            if ($driver === 'sqlite') {
                $stmt = $pdo->query("PRAGMA table_info(" . $tableName . ")");
                foreach ($stmt->fetchAll() as $row) {
                    if (!empty($row['name'])) {
                        $cols[] = (string)$row['name'];
                    }
                }
            } else {
                $stmt = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :t ORDER BY ordinal_position");
                $stmt->execute([':t' => $tableName]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $colName) {
                    if ($colName !== '') {
                        $cols[] = (string)$colName;
                    }
                }
                return $cols;
                foreach ([] as $row) {
                    if (false) {
                        $cols[] = (string)$row['Field'];
                    }
                }
            }
            return $cols;
        } catch (Throwable $e) {
            return [];
        }
    }
}

function safeFetchAll(PDO $pdo, string $sql, array $params = []): array {
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

function safeFetchColumn(PDO $pdo, string $sql, array $params = [], $default = 0) {
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $val = $stmt->fetchColumn();
        return ($val === false || $val === null) ? $default : $val;
    } catch (Throwable $e) {
        return $default;
    }
}

function resolveTimeLogsSchema(PDO $pdo): array {
    $cols = dbGetColumns($pdo, 'time_logs');
    $hasCheckTime = in_array('check_time', $cols, true);
    $hasLogTime   = in_array('log_time', $cols, true);
    $hasLogDate   = in_array('log_date', $cols, true);
    $hasCreatedAt = in_array('created_at', $cols, true);

    if ($hasCheckTime) {
        $dateExpr = 'DATE(tl.check_time)';
        $timeExpr = 'tl.check_time';
    } elseif ($hasLogDate && $hasLogTime) {
        $dateExpr = 'tl.log_date';
        $timeExpr = "CONCAT(tl.log_date, ' ', tl.log_time)";
    } elseif ($hasLogDate) {
        $dateExpr = 'tl.log_date';
        $timeExpr = 'tl.log_date';
    } elseif ($hasLogTime) {
        $dateExpr = 'DATE(tl.log_time)';
        $timeExpr = 'tl.log_time';
    } elseif ($hasCreatedAt) {
        $dateExpr = 'DATE(tl.created_at)';
        $timeExpr = 'tl.created_at';
    } else {
        $dateExpr = 'CURDATE()';
        $timeExpr = 'NOW()';
    }

    if (in_array('check_type', $cols, true) && in_array('log_type', $cols, true)) {
        $typeExpr = "COALESCE(NULLIF(tl.check_type, ''), NULLIF(tl.log_type, ''), '-')";
    } elseif (in_array('check_type', $cols, true)) {
        $typeExpr = "COALESCE(NULLIF(tl.check_type, ''), '-')";
    } elseif (in_array('log_type', $cols, true)) {
        $typeExpr = "COALESCE(NULLIF(tl.log_type, ''), '-')";
    } else {
        $typeExpr = "'-'";
    }

    $statusExpr = in_array('status', $cols, true) ? "COALESCE(NULLIF(tl.status, ''), 'Normal')" : "'Normal'";

    return [
        'cols'        => $cols,
        'date_expr'   => $dateExpr,
        'time_expr'   => $timeExpr,
        'type_expr'   => $typeExpr,
        'status_expr' => $statusExpr,
    ];
}

function buildReportDataset(
    PDO $pdo,
    string $type,
    string $startDate,
    string $endDate,
    string $branch,
    string $dept,
    string $role,
    string $userId,
    array $branchScope = ['all_branches' => true, 'branch' => '']
): array {
    $type = $type !== '' ? $type : 'time_logs';
    $startDate = $startDate !== '' ? $startDate : date('Y-m-01');
    $endDate = $endDate !== '' ? $endDate : date('Y-m-t');

    $effectiveBranch = empty($branchScope['all_branches'])
        ? (string)($branchScope['branch'] ?? '')
        : $branch;
    $effectiveRole = $role !== '' ? normalizeAdminRole($role) : '';

    if ($type === 'employee_master') {
        $empCols = dbGetColumns($pdo, 'employees');
        $hasGps  = in_array('enforce_gps', $empCols, true);
        $hasMb   = in_array('allow_multi_branch', $empCols, true);
        $hasHire = in_array('hire_date', $empCols, true);
        $sql = "SELECT id, line_user_id, full_name, role_code, default_branch_id, status"
             . ($hasHire ? ", hire_date" : ", '' AS hire_date")
             . ($hasGps ? ", enforce_gps" : ", 0 AS enforce_gps")
             . ($hasMb ? ", allow_multi_branch" : ", 0 AS allow_multi_branch")
             . " FROM employees WHERE 1=1";
        $params = [];
        if ($effectiveBranch !== '') {
            $sql .= " AND COALESCE(branch, '') = :branch";
            $params[':branch'] = $effectiveBranch;
        }
        if ($dept !== '') {
            $sql .= " AND department = :dept";
            $params[':dept'] = $dept;
        }
        if ($effectiveRole !== '') {
            $sql .= " AND LOWER(COALESCE(role, 'employee')) = :role";
            $params[':role'] = $effectiveRole;
        }
        if ($userId !== '') {
            $sql .= " AND line_user_id = :uid";
            $params[':uid'] = $userId;
        }
        $sql .= " ORDER BY id ASC";
        $rows = [];
        foreach (safeFetchAll($pdo, $sql, $params) as $r) {
            $rows[] = [
                $r['id'] ?? '',
                $r['line_user_id'] ?? '',
                $r['full_name'] ?? '',
                $r['department'] ?? '',
                $r['branch'] ?? '',
                $r['role'] ?? '',
                $r['status'] ?? '',
                $r['hire_date'] ?? '',
                ((int)($r['enforce_gps'] ?? 0) === 1 ? 'บังคับ' : 'ไม่บังคับ'),
                ((int)($r['allow_multi_branch'] ?? 0) === 1 ? 'อนุญาต' : 'ไม่อนุญาต'),
            ];
        }
        return [
            'title'   => 'รายงานทะเบียนข้อมูลพนักงาน (Employee Master)',
            'headers' => ['รหัส', 'LINE ID', 'ชื่อ-นามสกุล', 'แผนก', 'สาขา', 'สิทธิ์', 'สถานะ', 'วันเริ่มงาน', 'ตรวจ GPS', 'ข้ามสาขา'],
            'rows'    => $rows,
        ];
    }

    if ($type === 'leave_requests') {
        $lrCols = dbGetColumns($pdo, 'leave_requests');
        $hasLrName   = in_array('full_name', $lrCols, true);
        $hasLrBranch = in_array('owner_branch', $lrCols, true);
        $hasMgrSt    = in_array('manager_status', $lrCols, true);
        $hasHrSt     = in_array('hr_status', $lrCols, true);
        $hasSt       = in_array('status', $lrCols, true);
        $hasRsn      = in_array('reason', $lrCols, true);

        $nameCol   = $hasLrName ? "COALESCE(NULLIF(lr.full_name, ''), NULLIF(e.full_name, ''), lr.line_user_id)" : "COALESCE(NULLIF(e.full_name, ''), lr.line_user_id)";
        $branchCol = $hasLrBranch ? "COALESCE(NULLIF(lr.owner_branch, ''), NULLIF(e.branch, ''), '')" : "COALESCE(NULLIF(e.branch, ''), '')";

        $sql = "SELECT lr.id, {$nameCol} AS full_name, {$branchCol} AS branch_name,
                       COALESCE(e.department, '') AS dept_name,
                       lr.leave_type, lr.start_date, lr.end_date,
                       " . ($hasMgrSt ? "lr.manager_status" : "'' AS manager_status") . ",
                       " . ($hasHrSt ? "lr.hr_status" : "'' AS hr_status") . ",
                       " . ($hasSt ? "lr.status" : "'' AS status") . ",
                       " . ($hasRsn ? "lr.reason" : "'' AS reason") . "
                FROM leave_requests lr
                LEFT JOIN employees e ON e.line_user_id = lr.line_user_id
                WHERE lr.start_date >= :s AND lr.end_date <= :e";
        $params = [':s' => $startDate, ':e' => $endDate];
        if ($effectiveBranch !== '') {
            $sql .= " AND {$branchCol} = :branch";
            $params[':branch'] = $effectiveBranch;
        }
        if ($dept !== '') {
            $sql .= " AND COALESCE(e.department, '') = :dept";
            $params[':dept'] = $dept;
        }
        if ($effectiveRole !== '') {
            $sql .= " AND LOWER(COALESCE(e.role, 'employee')) = :role";
            $params[':role'] = $effectiveRole;
        }
        if ($userId !== '') {
            $sql .= " AND lr.line_user_id = :uid";
            $params[':uid'] = $userId;
        }
        $sql .= " ORDER BY lr.id DESC";
        $rows = [];
        foreach (safeFetchAll($pdo, $sql, $params) as $r) {
            $rows[] = [
                $r['id'] ?? '',
                $r['full_name'] ?? '',
                $r['branch_name'] ?? '',
                $r['dept_name'] ?? '',
                $r['leave_type'] ?? '',
                ($r['start_date'] ?? '') . ' ถึง ' . ($r['end_date'] ?? ''),
                $r['manager_status'] ?? '',
                $r['hr_status'] ?? '',
                $r['status'] ?? '',
                $r['reason'] ?? '',
            ];
        }
        return [
            'title'   => 'รายงานการลารายละเอียด (Leave Requests)',
            'headers' => ['เลขที่', 'พนักงาน', 'สาขา', 'แผนก', 'ประเภทการลา', 'ช่วงวันที่', 'Manager', 'HR', 'สถานะรวม', 'เหตุผล'],
            'rows'    => $rows,
        ];
    }

    if ($type === 'leave_balance') {
        $orgId = (string)($_SESSION['organization_id'] ?? '');
        $typesRows = safeFetchAll($pdo, "SELECT type_name, default_days FROM leave_types ORDER BY id ASC");
        $quotaTable = dbTableExists($pdo, 'employee_leave_quotas') ? 'employee_leave_quotas' : (dbTableExists($pdo, 'leave_quotas') ? 'leave_quotas' : '');
        $quotaMap = [];
        if ($quotaTable !== '') {
            foreach (safeFetchAll($pdo, "SELECT * FROM `{$quotaTable}` WHERE organization_id = :oid", [':oid' => $orgId]) as $qRow) {
                $uidKey = (string)($qRow['line_user_id'] ?? $qRow['employee_id'] ?? '');
                $ltKey  = (string)($qRow['leave_type'] ?? $qRow['type_name'] ?? '');
                if ($uidKey !== '' && $ltKey !== '') {
                    $quotaMap[$uidKey][$ltKey] = (float)($qRow['quota_days'] ?? $qRow['days'] ?? 0);
                }
            }
        }
        $usedMap = [];
        $lrColsStmt = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'leave_requests'");
        $lrColsList = $lrColsStmt ? $lrColsStmt->fetchAll(PDO::FETCH_COLUMN) : [];
        $empCol     = in_array('line_user_id', $lrColsList, true) ? 'line_user_id' : (in_array('employee_id', $lrColsList, true) ? 'employee_id' : '');
        $hasStatus  = in_array('status', $lrColsList, true);
        $hasHrSt    = in_array('hr_status', $lrColsList, true);
        $hasMgrSt   = in_array('manager_status', $lrColsList, true);
        $notRejExpr = $hasStatus ? "LOWER(COALESCE(status, '')) != 'rejected'" : ($hasHrSt ? "LOWER(COALESCE(hr_status, '')) != 'rejected'" : ($hasMgrSt ? "LOWER(COALESCE(manager_status, '')) != 'rejected'" : '1=1'));
        $usedRows   = ($empCol !== '' && $orgId !== '')
            ? safeFetchAll($pdo, "SELECT {$empCol} AS emp_key, leave_type, COUNT(*) AS cnt FROM leave_requests WHERE organization_id = :oid AND {$notRejExpr} AND start_date >= :s AND end_date <= :e GROUP BY {$empCol}, leave_type", [':oid' => $orgId, ':s' => $startDate, ':e' => $endDate])
            : [];
        foreach ($usedRows as $uRow) {
            $usedMap[(string)$uRow['line_user_id']][(string)$uRow['leave_type']] = (float)$uRow['cnt'];
        }

        $sqlEmp = "SELECT line_user_id, full_name, branch, department FROM employees WHERE 1=1";
        $pEmp = [];
        if ($effectiveBranch !== '') {
            $sqlEmp .= " AND COALESCE(branch, '') = :b";
            $pEmp[':b'] = $effectiveBranch;
        }
        if ($dept !== '') {
            $sqlEmp .= " AND department = :d";
            $pEmp[':d'] = $dept;
        }
        if ($effectiveRole !== '') {
            $sqlEmp .= " AND LOWER(COALESCE(role, 'employee')) = :r";
            $pEmp[':r'] = $effectiveRole;
        }
        if ($userId !== '') {
            $sqlEmp .= " AND line_user_id = :u";
            $pEmp[':u'] = $userId;
        }
        $sqlEmp .= " ORDER BY full_name ASC";
        $rows = [];
        foreach (safeFetchAll($pdo, $sqlEmp, $pEmp) as $empRow) {
            $uid = (string)($empRow['line_user_id'] ?? '');
            foreach ($typesRows as $tRow) {
                $tName = (string)($tRow['type_name'] ?? '');
                $quota = $quotaMap[$uid][$tName] ?? (float)($tRow['default_days'] ?? 0);
                $used  = $usedMap[$uid][$tName] ?? 0.0;
                $rem   = max(0.0, $quota - $used);
                $rows[] = [
                    $empRow['full_name'] ?? '',
                    $empRow['branch'] ?? '',
                    $empRow['department'] ?? '',
                    $tName,
                    $quota,
                    $used,
                    $rem,
                ];
            }
        }
        return [
            'title'   => 'รายงานสรุปวันลาคงเหลือรายบุคคล (Leave Balance)',
            'headers' => ['พนักงาน', 'สาขา', 'แผนก', 'ประเภทการลา', 'โควตา (วัน)', 'ใช้ไป (วัน)', 'คงเหลือ (วัน)'],
            'rows'    => $rows,
        ];
    }

    $tlSchema = resolveTimeLogsSchema($pdo);
    $tlCols    = $tlSchema['cols'];
    $hasDeptTl = in_array('department', $tlCols, true);
    $hasNameTl = in_array('full_name', $tlCols, true);
    $hasBrTl   = in_array('branch', $tlCols, true);
    $nameTlSql = $hasNameTl ? "COALESCE(NULLIF(e.full_name, ''), NULLIF(tl.full_name, ''), tl.line_user_id)" : "COALESCE(NULLIF(e.full_name, ''), tl.line_user_id)";
    $brTlSql   = $hasBrTl ? "COALESCE(NULLIF(e.branch, ''), NULLIF(tl.branch, ''), '')" : "COALESCE(NULLIF(e.branch, ''), '')";
    $deptTlSql = $hasDeptTl ? "COALESCE(NULLIF(e.department, ''), NULLIF(tl.department, ''), '')" : "COALESCE(NULLIF(e.department, ''), '')";

    if ($type === 'attendance_summary') {
        $sql = "SELECT tl.line_user_id, {$nameTlSql} AS full_name,
                       {$brTlSql} AS branch_name,
                       {$deptTlSql} AS dept_name,
                       COUNT(*) AS total_logs,
                       MIN({$tlSchema['time_expr']}) AS first_log,
                       MAX({$tlSchema['time_expr']}) AS last_log
                FROM time_logs tl
                LEFT JOIN employees e ON e.line_user_id = tl.line_user_id
                WHERE {$tlSchema['date_expr']} BETWEEN :s AND :e";
        $params = [':s' => $startDate, ':e' => $endDate];
        if ($effectiveBranch !== '') {
            $sql .= " AND {$brTlSql} = :branch";
            $params[':branch'] = $effectiveBranch;
        }
        if ($dept !== '') {
            $sql .= " AND {$deptTlSql} = :dept";
            $params[':dept'] = $dept;
        }
        if ($effectiveRole !== '') {
            $sql .= " AND LOWER(COALESCE(e.role, 'employee')) = :role";
            $params[':role'] = $effectiveRole;
        }
        if ($userId !== '') {
            $sql .= " AND tl.line_user_id = :uid";
            $params[':uid'] = $userId;
        }
        $sql .= " GROUP BY tl.line_user_id, full_name, branch_name, dept_name ORDER BY full_name ASC";
        $rows = [];
        foreach (safeFetchAll($pdo, $sql, $params) as $r) {
            $rows[] = [
                $r['full_name'] ?? '',
                $r['branch_name'] ?? '',
                $r['dept_name'] ?? '',
                $r['total_logs'] ?? 0,
                $r['first_log'] ?? '',
                $r['last_log'] ?? '',
            ];
        }
        return [
            'title'   => 'รายงานสรุปการเข้างาน / มาสาย / ออกก่อน',
            'headers' => ['พนักงาน', 'สาขา', 'แผนก', 'จำนวนครั้งลงเวลา', 'เวลาแรกสุด', 'เวลาล่าสุด'],
            'rows'    => $rows,
        ];
    }

    // Default: time_logs
    $sql = "SELECT tl.id, {$tlSchema['date_expr']} AS log_date, {$tlSchema['time_expr']} AS log_time,
                   {$nameTlSql} AS full_name, {$brTlSql} AS branch_name, {$deptTlSql} AS dept_name,
                   {$tlSchema['type_expr']} AS log_type, {$tlSchema['status_expr']} AS log_status
            FROM time_logs tl
            LEFT JOIN employees e ON e.line_user_id = tl.line_user_id
            WHERE {$tlSchema['date_expr']} BETWEEN :s AND :e";
    $params = [':s' => $startDate, ':e' => $endDate];
    if ($effectiveBranch !== '') {
        $sql .= " AND {$brTlSql} = :branch";
        $params[':branch'] = $effectiveBranch;
    }
    if ($dept !== '') {
        $sql .= " AND {$deptTlSql} = :dept";
        $params[':dept'] = $dept;
    }
    if ($effectiveRole !== '') {
        $sql .= " AND LOWER(COALESCE(e.role, 'employee')) = :role";
        $params[':role'] = $effectiveRole;
    }
    if ($userId !== '') {
        $sql .= " AND tl.line_user_id = :uid";
        $params[':uid'] = $userId;
    }
    $sql .= " ORDER BY tl.id DESC";
    $rows = [];
    foreach (safeFetchAll($pdo, $sql, $params) as $r) {
        $rows[] = [
            $r['id'] ?? '',
            $r['log_date'] ?? '',
            $r['log_time'] ?? '',
            $r['full_name'] ?? '',
            $r['branch_name'] ?? '',
            $r['dept_name'] ?? '',
            $r['log_type'] ?? '',
            $r['log_status'] ?? 'Normal',
        ];
    }
    return [
        'title'   => 'รายงานประวัติการลงเวลา (Time Logs Detail)',
        'headers' => ['ลำดับ', 'วันที่', 'เวลา', 'พนักงาน', 'สาขา', 'แผนก', 'ประเภท', 'สถานะ'],
        'rows'    => $rows,
    ];
}

function buildCsvContent(array $headers, array $rows): string {
    $fp = fopen('php://temp', 'w+b');
    if ($fp === false) {
        return '';
    }
    fwrite($fp, "\xEF\xBB\xBF");
    fputcsv($fp, $headers);
    foreach ($rows as $r) {
        fputcsv($fp, $r);
    }
    rewind($fp);
    $csv = (string)stream_get_contents($fp);
    fclose($fp);
    return $csv;
}

$authUserRow = $currentAuthUser ?? (function_exists('getCurrentUser') ? getCurrentUser($pdo) : null);
if (is_array($authUserRow) && !empty($authUserRow)) {
    $cleanAuthRole = normalizeAdminRole((string)($authUserRow['role'] ?? $_SESSION['role'] ?? 'employee'));
    $_SESSION['full_name'] = (string)($authUserRow['full_name'] ?? '');
    $_SESSION['role']      = $cleanAuthRole;
    $_SESSION['user_role'] = $cleanAuthRole;
    $_SESSION['branch']    = (string)($authUserRow['branch'] ?? '');
    if (!empty($authUserRow['organization_id'])) {
        $_SESSION['organization_id'] = (string)$authUserRow['organization_id'];
    }
}
$actorFullName     = (string)($authUserRow['full_name'] ?? $_SESSION['full_name'] ?? $_SESSION['user_name'] ?? 'ผู้ดูแลระบบ');
$actorLineId       = (string)($authUserRow['line_user_id'] ?? $_SESSION['line_user_id'] ?? $_SESSION['user_id'] ?? '');
$actor             = is_array($authUserRow) ? $authUserRow : ['full_name' => $actorFullName];
$current_user_role = normalizeAdminRole((string)($authUserRow['role'] ?? $_SESSION['role'] ?? 'employee'));
if (!in_array($current_user_role, ['admin', 'hr', 'manager'], true)) {
    http_response_code(403);
    exit('คุณไม่มีสิทธิ์เข้าถึงแผงควบคุมผู้ดูแลระบบ');
}
$roleMeta          = getAdminRoleMeta($current_user_role);
$is_admin_or_hr    = in_array($current_user_role, ['admin', 'hr'], true);
$is_manager        = ($is_admin_or_hr || $current_user_role === 'manager');
$branchScope       = [
    'all_branches' => $is_admin_or_hr,
    'branch'       => (string)($authUserRow['branch'] ?? $_SESSION['branch'] ?? ''),
];

// โหลดการตั้งค่าจากตารางที่มีอยู่จริงใน company_db (settings หรือ system_settings)
$settings_data = [];
$settingsTable = dbTableExists($pdo, 'settings') ? 'settings' : (dbTableExists($pdo, 'system_settings') ? 'system_settings' : '');
if ($settingsTable !== '') {
    $sCols = dbGetColumns($pdo, $settingsTable);
    if (in_array('setting_key', $sCols, true) && in_array('setting_value', $sCols, true)) {
        foreach (safeFetchAll($pdo, "SELECT setting_key, setting_value FROM `{$settingsTable}`") as $sRow) {
            $settings_data[(string)$sRow['setting_key']] = (string)($sRow['setting_value'] ?? '');
        }
    } elseif (!empty($sCols)) {
        $firstRow = safeFetchAll($pdo, "SELECT * FROM `{$settingsTable}` LIMIT 1");
        if (!empty($firstRow[0]) && is_array($firstRow[0])) {
            foreach ($firstRow[0] as $k => $v) {
                $settings_data[(string)$k] = (string)($v ?? '');
            }
        }
    }
}

$shiftTable = dbTableExists($pdo, 'work_shifts') ? 'work_shifts' : (dbTableExists($pdo, 'shifts') ? 'shifts' : '');
$quotaTable = dbTableExists($pdo, 'employee_leave_quotas') ? 'employee_leave_quotas' : (dbTableExists($pdo, 'leave_quotas') ? 'leave_quotas' : '');

// จัดการคำขอ POST ทั้งหมดกับฐานข้อมูลจริงใน company_db
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $postedCsrf)) {
        header('Location: index.php?msg=action_failed&type=danger&detail=' . urlencode('โทเคนความปลอดภัยไม่ถูกต้อง'));
        exit;
    }

    try {
        // อนุมัติ / ปฏิเสธคำขอลา
        if (isset($_POST['leave_action'], $_POST['leave_id'])) {
            $leaveId = (int)$_POST['leave_id'];
            $action  = (string)$_POST['leave_action'];
            $lrCols  = dbGetColumns($pdo, 'leave_requests');
            $orgId = (string)($orgId ?? $_SESSION['organization_id'] ?? '');
            if ($orgId === '') { http_response_code(403); exit('Forbidden'); }
            $hasMgr  = in_array('manager_status', $lrCols, true);
            $hasHr   = in_array('hr_status', $lrCols, true);
            $hasSt   = in_array('status', $lrCols, true);

            if ($action === 'approve_manager' && $is_manager && $hasMgr) {
                $pdo->prepare("UPDATE leave_requests SET manager_status = 'Approved' WHERE id = :id AND organization_id = :oid")->execute([':id' => $leaveId, ':oid' => $orgId]);
            } elseif ($action === 'approve_hr' && $is_admin_or_hr) {
                $sets = [];
                if ($hasHr) {
                    $sets[] = "hr_status = 'Approved'";
                }
                if ($hasSt) {
                    $sets[] = "status = 'Approved'";
                }
                if (!empty($sets)) {
                    $pdo->prepare("UPDATE leave_requests SET " . implode(', ', $sets) . " WHERE id = :id AND organization_id = :oid")->execute([':id' => $leaveId, ':oid' => $orgId]);
                }
            } elseif ($action === 'reject_leave' && ($is_manager || $is_admin_or_hr)) {
                $sets = [];
                if ($hasSt) {
                    $sets[] = "status = 'Rejected'";
                }
                if ($hasHr) {
                    $sets[] = "hr_status = 'Rejected'";
                }
                if (!empty($sets)) {
                    $pdo->prepare("UPDATE leave_requests SET " . implode(', ', $sets) . " WHERE id = :id AND organization_id = :oid")->execute([':id' => $leaveId, ':oid' => $orgId]);
                }
            }
            header('Location: index.php?tab=leave-panel&msg=leave_updated');
            exit;
        }

        // ทำรายการลาแทนพนักงาน
        if (!empty($_POST['manager_create_leave'])) {
            $targetUid  = trim((string)($_POST['target_line_user_id'] ?? ''));
            $leaveType  = trim((string)($_POST['leave_type'] ?? ''));
            $startDate  = trim((string)($_POST['start_date'] ?? date('Y-m-d')));
            $endDate    = trim((string)($_POST['end_date'] ?? date('Y-m-d')));
            $reason     = trim((string)($_POST['reason'] ?? ''));

            $empStmt = $pdo->prepare("SELECT full_name, branch FROM employees WHERE line_user_id = :uid LIMIT 1");
            $empStmt->execute([':uid' => $targetUid]);
            $empRow = $empStmt->fetch();

            $lrCols = dbGetColumns($pdo, 'leave_requests');
            $insCols = ['line_user_id', 'leave_type', 'start_date', 'end_date'];
            $insVals = [':uid', ':lt', ':sd', ':ed'];
            $insParams = [
                ':uid' => $targetUid,
                ':lt'  => $leaveType,
                ':sd'  => $startDate,
                ':ed'  => $endDate,
            ];
            if (in_array('full_name', $lrCols, true)) {
                $insCols[] = 'full_name';
                $insVals[] = ':name';
                $insParams[':name'] = (string)($empRow['full_name'] ?? $targetUid);
            }
            if (in_array('owner_branch', $lrCols, true)) {
                $insCols[] = 'owner_branch';
                $insVals[] = ':br';
                $insParams[':br'] = (string)($empRow['branch'] ?? '');
            }
            if (in_array('reason', $lrCols, true)) {
                $insCols[] = 'reason';
                $insVals[] = ':rsn';
                $insParams[':rsn'] = $reason;
            }
            if (in_array('manager_status', $lrCols, true)) {
                $insCols[] = 'manager_status';
                $insVals[] = "'Approved'";
            }
            if (in_array('hr_status', $lrCols, true)) {
                $insCols[] = 'hr_status';
                $insVals[] = "'Pending'";
            }
            if (in_array('status', $lrCols, true)) {
                $insCols[] = 'status';
                $insVals[] = "'Pending'";
            }

            $pdo->prepare("INSERT INTO leave_requests (" . implode(', ', $insCols) . ") VALUES (" . implode(', ', $insVals) . ")")
                ->execute($insParams);
            header('Location: index.php?tab=mgr-leave-panel&msg=leave_created_by_manager');
            exit;
        }

        // อนุมัติพนักงานใหม่
        if ($is_admin_or_hr && isset($_POST['approve_emp_id'])) {
            $appId = (int)$_POST['approve_emp_id'];
            if ($orgId !== '') { $stApp = $pdo->prepare("UPDATE employees SET status = 'Approved' WHERE id = :id AND organization_id = :oid"); $stApp->execute([':id' => $appId, ':oid' => $orgId]); }
            header('Location: index.php?tab=emp-app-panel&msg=emp_approved');
            exit;
        }

        // บันทึกข้อมูลพนักงาน
        if ($is_admin_or_hr && isset($_POST['save_employee'], $_POST['emp_id'])) {
            $empId        = (int)$_POST['emp_id'];
            $fullName     = trim((string)($_POST['full_name'] ?? ''));
            $department   = trim((string)($_POST['department'] ?? ''));
            $branch       = trim((string)($_POST['branch'] ?? ''));
            $shiftIdRaw   = trim((string)($_POST['shift_id'] ?? ''));
            $shiftId      = $shiftIdRaw !== '' ? (int)$shiftIdRaw : null;
            $role         = normalizeAdminRole((string)($_POST['role'] ?? 'employee'));
            $avatar       = trim((string)($_POST['avatar'] ?? ''));
            $hireDate     = trim((string)($_POST['hire_date'] ?? ''));
            $bio          = trim((string)($_POST['bio'] ?? ''));
            $enforceGps   = isset($_POST['enforce_gps']) ? 1 : 0;
            $allowMultiBr = isset($_POST['allow_multi_branch']) ? 1 : 0;

            $dbRole = normalizeAdminRole((string)($_POST['role'] ?? 'employee'));
            if ($current_user_role !== 'admin' && $dbRole === 'admin') {
                $dbRole = 'hr';
            }
            if (!in_array($dbRole, ['employee', 'manager', 'hr', 'admin', 'technician'], true)) {
                $dbRole = 'employee';
            }

            $empCols = dbGetColumns($pdo, 'employees');
            $defaultBranchId = null;
            if ($branch !== '' && dbTableExists($pdo, 'branch_locations')) {
                $bLookup = $pdo->prepare("SELECT id FROM branch_locations WHERE branch_name = :bn LIMIT 1");
                $bLookup->execute([':bn' => $branch]);
                $foundBId = $bLookup->fetchColumn();
                if ($foundBId !== false) {
                    $defaultBranchId = (int)$foundBId;
                }
            }

            $setParts = ["full_name = :fn", "department = :dp", "branch = :br", "role = :rl"];
            $params   = [':fn' => $fullName, ':dp' => $department, ':br' => $branch, ':rl' => $dbRole, ':id' => $empId];
            if (in_array('default_branch_id', $empCols, true)) { $setParts[] = "default_branch_id = :dbid"; $params[':dbid'] = $defaultBranchId; }
            if (in_array('shift_id', $empCols, true)) { $setParts[] = "shift_id = :sid"; $params[':sid'] = $shiftId; }
            if (in_array('avatar', $empCols, true)) { $setParts[] = "avatar = :av"; $params[':av'] = $avatar; }
            if (in_array('hire_date', $empCols, true)) { $setParts[] = "hire_date = :hd"; $params[':hd'] = ($hireDate !== '' ? $hireDate : null); }
            if (in_array('bio', $empCols, true)) { $setParts[] = "bio = :bio"; $params[':bio'] = $bio; }
            if (in_array('enforce_gps', $empCols, true)) { $setParts[] = "enforce_gps = :eg"; $params[':eg'] = $enforceGps; }
            if (in_array('allow_multi_branch', $empCols, true)) { $setParts[] = "allow_multi_branch = :mb"; $params[':mb'] = $allowMultiBr; }

            $pdo->prepare("UPDATE employees SET " . implode(', ', $setParts) . " WHERE id = :id")->execute($params);

            $targetRowStmt = $pdo->prepare("SELECT id, line_user_id, role_code, default_branch_id FROM employees WHERE id = :id AND organization_id = :oid LIMIT 1");
            $targetRowStmt->execute([':id' => $empId, ':oid' => $orgId]);
            $savedEmpRow = $targetRowStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($savedEmpRow)) {
                $sessionLineId = (string)($_SESSION['line_user_id'] ?? '');
                $sessionEmpId  = (int)($_SESSION['employee_id'] ?? $_SESSION['user_id'] ?? 0);
                $isSelfAccount = ($sessionEmpId === $empId)
                    || ($sessionLineId !== '' && $sessionLineId === (string)($savedEmpRow['line_user_id'] ?? ''));
                if ($isSelfAccount) {
                    $syncedRole   = normalizeAdminRole((string)($savedEmpRow['role'] ?? $dbRole));
                    $syncedBranch = (string)($savedEmpRow['branch'] ?? $branch);
                    $_SESSION['role']      = $syncedRole;
                    $_SESSION['user_role'] = $syncedRole;
                    $_SESSION['branch']    = $syncedBranch;
                }
            }

            if (dbTableExists($pdo, 'employee_allowed_branches')) {
                if ($orgId !== '' && dbColumnExists($pdo, 'employee_allowed_branches', 'organization_id')) { $st = $pdo->prepare("DELETE FROM employee_allowed_branches WHERE employee_id = :id AND organization_id = :oid"); $st->execute([':id' => $empId, ':oid' => $orgId]); } else { $pdo->prepare("DELETE FROM employee_allowed_branches WHERE employee_id = :id")->execute([':id' => $empId]); }
                if (!empty($_POST['allowed_branch_ids']) && is_array($_POST['allowed_branch_ids'])) {
                    $insB = $pdo->prepare("INSERT INTO employee_allowed_branches (employee_id, branch_id) VALUES (:eid, :bid)");
                    foreach ($_POST['allowed_branch_ids'] as $bIdVal) {
                        $insB->execute([':eid' => $empId, ':bid' => (int)$bIdVal]);
                    }
                }
            }

            if (dbTableExists($pdo, 'employee_allowed_shifts')) {
                if ($orgId !== '' && dbColumnExists($pdo, 'employee_allowed_shifts', 'organization_id')) { $st = $pdo->prepare("DELETE FROM employee_allowed_shifts WHERE employee_id = :id AND organization_id = :oid"); $st->execute([':id' => $empId, ':oid' => $orgId]); } else { $pdo->prepare("DELETE FROM employee_allowed_shifts WHERE employee_id = :id")->execute([':id' => $empId]); }
                if (!empty($_POST['allowed_shift_ids']) && is_array($_POST['allowed_shift_ids'])) {
                    $insS = $pdo->prepare("INSERT INTO employee_allowed_shifts (employee_id, shift_id) VALUES (:eid, :sid)");
                    foreach ($_POST['allowed_shift_ids'] as $sIdVal) {
                        $insS->execute([':eid' => $empId, ':sid' => (int)$sIdVal]);
                    }
                }
            }

            if (dbTableExists($pdo, 'employee_case_rules')) {
                $crCols = dbGetColumns($pdo, 'employee_case_rules');
                if (in_array('employee_id', $crCols, true)) {
                    if ($orgId !== '' && dbColumnExists($pdo, 'employee_case_rules', 'organization_id')) { $st = $pdo->prepare("DELETE FROM employee_case_rules WHERE employee_id = :id AND organization_id = :oid"); $st->execute([':id' => $empId, ':oid' => $orgId]); } else { $st = $pdo->prepare("DELETE FROM employee_case_rules WHERE employee_id IN (SELECT id FROM employees WHERE id::text = :id AND organization_id = :oid)"); $st->execute([':id' => (string)$empId, ':oid' => $orgId]); }
                    if (!empty($_POST['case_rules']) && is_array($_POST['case_rules'])) {
                        $insCols = ['employee_id', 'rule_code', 'rule_value'];
                        $insVals = [':eid', ':rc', ':rv'];
                        $hasEf  = in_array('effective_from', $crCols, true);
                        $hasEt  = in_array('effective_to', $crCols, true);
                        $hasRm  = in_array('remark', $crCols, true);
                        $hasAct = in_array('is_active', $crCols, true);
                        if ($hasEf)  { $insCols[] = 'effective_from'; $insVals[] = ':ef'; }
                        if ($hasEt)  { $insCols[] = 'effective_to';   $insVals[] = ':et'; }
                        if ($hasRm)  { $insCols[] = 'remark';         $insVals[] = ':rm'; }
                        if ($hasAct) { $insCols[] = 'is_active';      $insVals[] = ':act'; }

                        $insR = $pdo->prepare("INSERT INTO employee_case_rules (" . implode(', ', $insCols) . ") VALUES (" . implode(', ', $insVals) . ")");
                        foreach ($_POST['case_rules'] as $crItem) {
                            if (!is_array($crItem)) {
                                continue;
                            }
                            $rCode = trim((string)($crItem['rule_code'] ?? ''));
                            $rVal  = trim((string)($crItem['rule_value'] ?? ''));
                            $rRem  = trim((string)($crItem['remark'] ?? ''));
                            if ($rCode === '' && $rVal === '' && $rRem === '') {
                                continue;
                            }
                            $rParams = [':eid' => $empId, ':rc' => $rCode, ':rv' => $rVal];
                            if ($hasEf)  { $efv = trim((string)($crItem['effective_from'] ?? '')); $rParams[':ef'] = ($efv !== '' ? $efv : null); }
                            if ($hasEt)  { $etv = trim((string)($crItem['effective_to'] ?? ''));   $rParams[':et'] = ($etv !== '' ? $etv : null); }
                            if ($hasRm)  { $rParams[':rm'] = $rRem; }
                            if ($hasAct) { $rParams[':act'] = isset($crItem['is_active']) ? 1 : 0; }
                            $insR->execute($rParams);
                        }
                    }
                }
            }

            if ($quotaTable !== '' && !empty($_POST['leave_quota']) && is_array($_POST['leave_quota'])) {
                $qCols = dbGetColumns($pdo, $quotaTable);
                $uStmt = $pdo->prepare("SELECT line_user_id FROM employees WHERE id = :id LIMIT 1");
                $uStmt->execute([':id' => $empId]);
                $uLineId = (string)$uStmt->fetchColumn();
                $uidCol = in_array('line_user_id', $qCols, true) ? 'line_user_id' : (in_array('employee_id', $qCols, true) ? 'employee_id' : '');
                $uidVal = ($uidCol === 'employee_id') ? (string)$empId : $uLineId;
                $ltCol  = in_array('leave_type', $qCols, true) ? 'leave_type' : (in_array('type_name', $qCols, true) ? 'type_name' : '');
                $qdCol  = in_array('quota_days', $qCols, true) ? 'quota_days' : (in_array('days', $qCols, true) ? 'days' : '');
                if ($uidCol !== '' && $ltCol !== '' && $qdCol !== '' && $uidVal !== '') {
                    if ($orgId !== '' && dbColumnExists($pdo, (string)$quotaTable, 'organization_id')) { $st = $pdo->prepare("DELETE FROM \"{$quotaTable}\" WHERE \"{$uidCol}\" = :uid AND organization_id = :oid"); $st->execute([':uid' => $uidVal, ':oid' => $orgId]); } elseif ($orgId !== '') { $st = $pdo->prepare("DELETE FROM \"{$quotaTable}\" WHERE \"{$uidCol}\" = :uid AND EXISTS (SELECT 1 FROM employees e WHERE e.id::text = \"{$quotaTable}\".\"{$uidCol}\"::text AND e.organization_id = :oid)"); $st->execute([':uid' => $uidVal, ':oid' => $orgId]); }
                    $insQ = $pdo->prepare("INSERT INTO `{$quotaTable}` (`{$uidCol}`, `{$ltCol}`, `{$qdCol}`) VALUES (:uid, :lt, :qd)");
                    foreach ($_POST['leave_quota'] as $ltKey => $qDays) {
                        $insQ->execute([':uid' => $uidVal, ':lt' => (string)$ltKey, ':qd' => (float)$qDays]);
                    }
                }
            }

            header('Location: index.php?tab=emp-manage-panel&msg=emp_saved');
            exit;
        }

        // แผนก
        if ($is_admin_or_hr && isset($_POST['action_department']) && $_POST['action_department'] === 'add') {
            $dName = trim((string)($_POST['department_name'] ?? ''));
            if ($dName !== '') {
                $pdo->prepare("INSERT INTO departments (department_name) VALUES (:n)")->execute([':n' => $dName]);
            }
            header('Location: index.php?tab=dept-panel&msg=dept_saved');
            exit;
        }
        if ($is_admin_or_hr && isset($_POST['update_dept_id'])) {
            $dId   = (int)$_POST['update_dept_id'];
            $dName = trim((string)($_POST['department_name'] ?? ''));
            if ($dName !== '') {
                $pdo->prepare("UPDATE departments SET department_name = :n WHERE id = :id")->execute([':n' => $dName, ':id' => $dId]);
            }
            header('Location: index.php?tab=dept-panel&msg=dept_updated');
            exit;
        }
        if ($is_admin_or_hr && isset($_POST['delete_dept_id'])) {
            $delDeptId = trim((string)($_POST['delete_dept_id'] ?? '')); if ($delDeptId !== '' && $orgId !== '') { $st = $pdo->prepare("DELETE FROM departments WHERE id::text = :id AND organization_id = :oid"); $st->execute([':id' => $delDeptId, ':oid' => $orgId]); }
            header('Location: index.php?tab=dept-panel&msg=dept_deleted');
            exit;
        }

        // ประเภทการลา
        if ($is_admin_or_hr && isset($_POST['action_leave_type']) && $_POST['action_leave_type'] === 'add') {
            $tName = trim((string)($_POST['type_name'] ?? ''));
            $tDays = (float)($_POST['default_days'] ?? 0);
            if ($tName !== '') {
                $pdo->prepare("INSERT INTO leave_types (type_name, default_days) VALUES (:n, :d)")->execute([':n' => $tName, ':d' => $tDays]);
            }
            header('Location: index.php?tab=leave-type-panel&msg=leavetype_saved');
            exit;
        }
        if ($is_admin_or_hr && isset($_POST['update_leavetype_id'])) {
            $ltId  = (int)$_POST['update_leavetype_id'];
            $tName = trim((string)($_POST['type_name'] ?? ''));
            $tDays = (float)($_POST['default_days'] ?? 0);
            if ($tName !== '') {
                $pdo->prepare("UPDATE leave_types SET type_name = :n, default_days = :d WHERE id = :id")->execute([':n' => $tName, ':d' => $tDays, ':id' => $ltId]);
            }
            header('Location: index.php?tab=leave-type-panel&msg=leavetype_updated');
            exit;
        }
        if ($is_admin_or_hr && isset($_POST['delete_leavetype_id'])) {
            $delLtId = trim((string)($_POST['delete_leavetype_id'] ?? '')); if ($delLtId !== '' && $orgId !== '') { $st = $pdo->prepare("DELETE FROM leave_types WHERE id::text = :id AND organization_id = :oid"); $st->execute([':id' => $delLtId, ':oid' => $orgId]); }
            header('Location: index.php?tab=leave-type-panel&msg=leavetype_deleted');
            exit;
        }

        // สาขาและพิกัด GPS
        if ($is_admin_or_hr && isset($_POST['action_branch']) && $_POST['action_branch'] === 'add') {
            $bName   = trim((string)($_POST['branch_name'] ?? ''));
            $lat     = (float)($_POST['latitude'] ?? 0);
            $lng     = (float)($_POST['longitude'] ?? 0);
            $rad     = max(10, min(100000, (int)($_POST['radius_meters'] ?? 100)));
            $mapsUrl = trim((string)($_POST['google_maps_url'] ?? ''));
            $active  = isset($_POST['is_active']) ? 1 : 0;

            $errCoord = validateBranchCoordinates($lat, $lng);
            if ($errCoord !== null) {
                header('Location: index.php?tab=location-panel&msg=invalid_gps&type=danger&detail=' . urlencode($errCoord));
                exit;
            }
            if (dbTableExists($pdo, 'branch_locations')) { $pdo->prepare("INSERT INTO branch_locations (branch_name, latitude, longitude, radius_meters, google_maps_url, is_active) VALUES (:n, :lat, :lng, :rad, :url, :act)")
                ->execute([':n' => $bName, ':lat' => $lat, ':lng' => $lng, ':rad' => $rad, ':url' => $mapsUrl, ':act' => $active]); }
            header('Location: index.php?tab=location-panel&msg=branch_saved');
            exit;
        }
        if ($is_admin_or_hr && isset($_POST['update_branch_id'])) {
            $bId     = (int)$_POST['update_branch_id'];
            $bName   = trim((string)($_POST['branch_name'] ?? ''));
            $lat     = (float)($_POST['latitude'] ?? 0);
            $lng     = (float)($_POST['longitude'] ?? 0);
            $rad     = max(10, min(100000, (int)($_POST['radius_meters'] ?? 100)));
            $mapsUrl = trim((string)($_POST['google_maps_url'] ?? ''));
            $active  = isset($_POST['is_active']) ? 1 : 0;

            $errCoord = validateBranchCoordinates($lat, $lng);
            if ($errCoord !== null) {
                header('Location: index.php?tab=location-panel&msg=invalid_gps&type=danger&detail=' . urlencode($errCoord));
                exit;
            }
            if (dbTableExists($pdo, 'branch_locations')) { $pdo->prepare("UPDATE branch_locations SET branch_name = :n, latitude = :lat, longitude = :lng, radius_meters = :rad, google_maps_url = :url, is_active = :act WHERE id = :id")
                ->execute([':n' => $bName, ':lat' => $lat, ':lng' => $lng, ':rad' => $rad, ':url' => $mapsUrl, ':act' => $active, ':id' => $bId]); }
            header('Location: index.php?tab=location-panel&msg=branch_updated');
            exit;
        }
        if ($is_admin_or_hr && isset($_POST['delete_branch_id'])) {
            $delBrId = trim((string)($_POST['delete_branch_id'] ?? '')); if ($delBrId !== '' && $orgId !== '' && dbTableExists($pdo, 'branch_locations')) { $st = $pdo->prepare("DELETE FROM branch_locations WHERE id::text = :id AND organization_id = :oid"); $st->execute([':id' => $delBrId, ':oid' => $orgId]); }
            header('Location: index.php?tab=location-panel&msg=branch_deleted');
            exit;
        }

        // กะเวลาทำงาน
        if ($is_admin_or_hr && $shiftTable !== '' && isset($_POST['action_shift']) && $_POST['action_shift'] === 'add') {
            $sName  = trim((string)($_POST['shift_name'] ?? ''));
            $sStart = substr(trim((string)($_POST['start_time'] ?? '08:30')) . ':00', 0, 8);
            $sEnd   = substr(trim((string)($_POST['end_time'] ?? '17:30')) . ':00', 0, 8);
            if ($sName !== '') {
                $pdo->prepare("INSERT INTO `{$shiftTable}` (shift_name, work_start_time, work_end_time) VALUES (:n, :st, :et)")
                    ->execute([':n' => $sName, ':st' => $sStart, ':et' => $sEnd]);
            }
            header('Location: index.php?tab=location-panel&msg=shift_saved');
            exit;
        }
        if ($is_admin_or_hr && $shiftTable !== '' && isset($_POST['update_shift_id'])) {
            $sId    = (int)$_POST['update_shift_id'];
            $sName  = trim((string)($_POST['shift_name'] ?? ''));
            $sStart = substr(trim((string)($_POST['start_time'] ?? '08:30')) . ':00', 0, 8);
            $sEnd   = substr(trim((string)($_POST['end_time'] ?? '17:30')) . ':00', 0, 8);
            if ($sName !== '') {
                $pdo->prepare("UPDATE `{$shiftTable}` SET shift_name = :n, work_start_time = :st, work_end_time = :et WHERE id = :id")
                    ->execute([':n' => $sName, ':st' => $sStart, ':et' => $sEnd, ':id' => $sId]);
            }
            header('Location: index.php?tab=location-panel&msg=shift_updated');
            exit;
        }
        if ($is_admin_or_hr && $shiftTable !== '' && isset($_POST['delete_shift_id'])) {
            $delShiftId = trim((string)($_POST['delete_shift_id'] ?? '')); if ($delShiftId !== '' && $orgId !== '' && dbColumnExists($pdo, (string)$shiftTable, 'organization_id')) { $st = $pdo->prepare("DELETE FROM \"{$shiftTable}\" WHERE id::text = :id AND organization_id = :oid"); $st->execute([':id' => $delShiftId, ':oid' => $orgId]); }
            header('Location: index.php?tab=location-panel&msg=shift_deleted');
            exit;
        }

        // บันทึกการตั้งค่าระบบกลาง + บันทึก Audit Log ลง settings_audit_logs
        if ($is_admin_or_hr && isset($_POST['save_settings']) && !empty($_POST['settings']) && is_array($_POST['settings']) && $settingsTable !== '') {
            $incoming = $_POST['settings'];
            $checkboxKeys = ['require_line_app_timeclock', 'allow_browser_timeclock', 'enforce_gps', 'anti_fake_gps_enabled'];
            foreach ($checkboxKeys as $cbKey) {
                $incoming[$cbKey] = isset($incoming[$cbKey]) ? '1' : '0';
            }
            if (($incoming['require_line_app_timeclock'] ?? '0') === '1') {
                $incoming['allow_browser_timeclock'] = '0';
            }

            $secretKeys = ['line_access_token', 'line_channel_secret', 'google_drive_service_account_json'];
            $selExisting = $pdo->prepare("SELECT id, setting_value FROM `{$settingsTable}` WHERE setting_key = :k LIMIT 1");
            $updSetting  = $pdo->prepare("UPDATE `{$settingsTable}` SET setting_value = :v WHERE id = :id");
            $insSetting  = $pdo->prepare("INSERT INTO `{$settingsTable}` (setting_key, setting_value) VALUES (:k, :v)");

            $auditCols = dbGetColumns($pdo, 'settings_audit_logs');
            $hasAuditTable = !empty($auditCols);
            $auditIns = null;
            if ($hasAuditTable) {
                $colsList = ['setting_key', 'old_value', 'new_value'];
                $valsList = [':k', ':ov', ':nv'];
                if (in_array('changed_by_line_id', $auditCols, true)) {
                    $colsList[] = 'changed_by_line_id';
                    $valsList[] = ':uid';
                }
                if (in_array('changed_by_name', $auditCols, true)) {
                    $colsList[] = 'changed_by_name';
                    $valsList[] = ':by';
                }
                if (in_array('changed_at', $auditCols, true)) {
                    $colsList[] = 'changed_at';
                    $valsList[] = ':at';
                }
                $auditIns = $pdo->prepare(
                    "INSERT INTO settings_audit_logs (" . implode(', ', $colsList) . ") VALUES (" . implode(', ', $valsList) . ")"
                );
            }
            $nowStr = date('Y-m-d H:i:s');

            foreach ($incoming as $k => $rawVal) {
                $key = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$k);
                if ($key === '') {
                    continue;
                }
                $newVal = trim((string)$rawVal);

                $selExisting->execute([':k' => $key]);
                $existRow = $selExisting->fetch();
                $oldVal = $existRow ? (string)($existRow['setting_value'] ?? '') : (string)($settings_data[$key] ?? '');

                if (in_array($key, $secretKeys, true) && $newVal === '') {
                    continue;
                }
                if ($newVal === $oldVal) {
                    continue;
                }

                if ($existRow && !empty($existRow['id'])) {
                    $updSetting->execute([
                        ':v'  => $newVal,
                        ':id' => (int)$existRow['id'],
                    ]);
                } else {
                    $insSetting->execute([
                        ':k' => $key,
                        ':v' => $newVal,
                    ]);
                }

                if ($auditIns !== null) {
                    $logParams = [
                        ':k'  => $key,
                        ':ov' => in_array($key, $secretKeys, true) ? maskSecretValue($oldVal) : $oldVal,
                        ':nv' => in_array($key, $secretKeys, true) ? maskSecretValue($newVal) : $newVal,
                    ];
                    if (in_array('changed_by_line_id', $auditCols, true)) {
                        $logParams[':uid'] = $actorLineId;
                    }
                    if (in_array('changed_by_name', $auditCols, true)) {
                        $logParams[':by'] = $actorFullName;
                    }
                    if (in_array('changed_at', $auditCols, true)) {
                        $logParams[':at'] = $nowStr;
                    }
                    $auditIns->execute($logParams);
                }
            }

            header('Location: index.php?tab=settings-panel&msg=settings_saved');
            exit;
        }

        // ส่งออกรายงานไปยัง Google Drive (พร้อมสำรองไฟล์ใน exports/ และบันทึก Log)
        if ($is_admin_or_hr && isset($_POST['export_google_drive'])) {
            $rType   = trim((string)($_POST['report_type'] ?? 'time_logs'));
            $sDate   = trim((string)($_POST['start_date'] ?? date('Y-m-01')));
            $eDate   = trim((string)($_POST['end_date'] ?? date('Y-m-t')));
            $fBranch = trim((string)($_POST['branch'] ?? ''));
            $fDept   = trim((string)($_POST['department'] ?? ''));
            $fRole   = trim((string)($_POST['role'] ?? ''));
            $fUser   = trim((string)($_POST['employee_id'] ?? ''));

            $ds = buildReportDataset($pdo, $rType, $sDate, $eDate, $fBranch, $fDept, $fRole, $fUser, $branchScope);
            $csvContent = buildCsvContent($ds['headers'] ?? [], $ds['rows'] ?? []);
            $fileName = 'report_' . $rType . '_' . date('Ymd_His') . '.csv';

            $exportDir = __DIR__ . '/../exports';
            if (!is_dir($exportDir)) {
                @mkdir($exportDir, 0777, true);
            }
            @file_put_contents($exportDir . '/' . $fileName, $csvContent);
            $localUrl = '../exports/' . rawurlencode($fileName);

            $saJson   = trim((string)($settings_data['google_drive_service_account_json'] ?? ''));
            $folderId = trim((string)($settings_data['google_drive_folder_id'] ?? ''));

            $service = class_exists('ReportAndDriveService') ? new ReportAndDriveService($pdo) : null;
            $filterSnapshot = [
                'type'       => $rType,
                'start_date' => $sDate,
                'end_date'   => $eDate,
                'branch'     => empty($branchScope['all_branches']) ? (string)$branchScope['branch'] : $fBranch,
                'department' => $fDept,
                'role'       => $fRole,
                'user_id'    => $fUser,
            ];

            if ($saJson === '' || !function_exists('uploadContentToGoogleDrive')) {
                if ($service !== null && dbTableExists($pdo, 'report_export_logs')) {
                    $service->recordExportLog([
                        'report_code'            => strtoupper($rType),
                        'requested_by_line_user_id' => $actorLineId,
                        'actor_role'             => $current_user_role,
                        'branch_scope'           => empty($branchScope['all_branches']) ? (string)$branchScope['branch'] : 'ALL',
                        'filter_params'          => $filterSnapshot,
                        'file_format'            => 'csv',
                        'row_count'              => count($ds['rows'] ?? []),
                        'delivery_target'        => 'local_exports',
                        'google_drive_file_id'   => null,
                        'google_drive_web_link'  => $localUrl,
                        'status'                 => 'local_only',
                        'error_message'          => 'Google Drive Service Account is not configured',
                    ]);
                }
                header('Location: index.php?tab=report-panel&msg=drive_exported&drive_name=' . urlencode($fileName) . '&drive_link=' . urlencode($localUrl));
                exit;
            }

            try {
                $uploaded = uploadContentToGoogleDrive($saJson, $folderId, $fileName, $csvContent, 'text/csv; charset=UTF-8');
                $driveFileId = (string)($uploaded['id'] ?? '');
                $driveLinkOut = sanitizeHttpUrl((string)($uploaded['webViewLink'] ?? '')) ?: $localUrl;

                if ($service !== null && dbTableExists($pdo, 'report_export_logs')) {
                    $service->recordExportLog([
                        'report_code'            => strtoupper($rType),
                        'requested_by_line_user_id' => $actorLineId,
                        'actor_role'             => $current_user_role,
                        'branch_scope'           => empty($branchScope['all_branches']) ? (string)$branchScope['branch'] : 'ALL',
                        'filter_params'          => $filterSnapshot,
                        'file_format'            => 'csv',
                        'row_count'              => count($ds['rows'] ?? []),
                        'delivery_target'        => 'google_drive',
                        'google_drive_file_id'   => $driveFileId,
                        'google_drive_web_link'  => $driveLinkOut,
                        'status'                 => 'success',
                        'error_message'          => null,
                    ]);
                }

                header('Location: index.php?tab=report-panel&msg=drive_exported&drive_name=' . urlencode((string)($uploaded['name'] ?? $fileName)) . '&drive_link=' . urlencode($driveLinkOut));
                exit;
            } catch (Throwable $driveErr) {
                if ($service !== null && dbTableExists($pdo, 'report_export_logs')) {
                    $service->recordExportLog([
                        'report_code'            => strtoupper($rType),
                        'requested_by_line_user_id' => $actorLineId,
                        'actor_role'             => $current_user_role,
                        'branch_scope'           => empty($branchScope['all_branches']) ? (string)$branchScope['branch'] : 'ALL',
                        'filter_params'          => $filterSnapshot,
                        'file_format'            => 'csv',
                        'row_count'              => count($ds['rows'] ?? []),
                        'delivery_target'        => 'google_drive',
                        'google_drive_file_id'   => null,
                        'google_drive_web_link'  => $localUrl,
                        'status'                 => 'failed',
                        'error_message'          => $driveErr->getMessage(),
                    ]);
                }
                header('Location: index.php?tab=report-panel&msg=action_failed&type=danger&detail=' . urlencode($driveErr->getMessage()));
                exit;
            }
        }
    } catch (Throwable $e) {
        header('Location: index.php?msg=action_failed&type=danger&detail=' . urlencode($e->getMessage()));
        exit;
    }
}

// ดึงข้อมูลสำหรับแสดงผลจากตารางจริงใน company_db
$employees = dbTableExists($pdo, 'employees')
    ? (is_array($empCols ?? null) && in_array('organization_id', $empCols, true) && $orgId !== '') ? safeFetchAll($pdo, "SELECT * FROM employees WHERE organization_id = :oid ORDER BY id ASC", [':oid' => $orgId]) : safeFetchAll($pdo, "SELECT * FROM employees ORDER BY id ASC")
    : [];

$leave_status_filter = trim((string)($_GET['leave_status'] ?? 'pending'));
if (!in_array($leave_status_filter, ['all', 'pending', 'approved', 'rejected'], true)) {
    $leave_status_filter = 'pending';
}
$leave_start_date = trim((string)($_GET['leave_start_date'] ?? ''));
$leave_end_date   = trim((string)($_GET['leave_end_date'] ?? ''));

$pending_leaves = [];
$pending_leaves_count = 0;

if (dbTableExists($pdo, 'leave_requests')) {
    $lrCols = dbGetColumns($pdo, 'leave_requests');
    $hasLrName   = in_array('full_name', $lrCols, true);
    $hasLrBranch = in_array('owner_branch', $lrCols, true);
    $hasHrStatus = in_array('hr_status', $lrCols, true);
    $hasStatus   = in_array('status', $lrCols, true);

    $nameExpr   = $hasLrName
        ? "COALESCE(NULLIF(lr.full_name, ''), NULLIF(e.full_name, ''), lr.line_user_id)"
        : "COALESCE(NULLIF(e.full_name, ''), lr.line_user_id)";
    $branchExpr = $hasLrBranch
        ? "COALESCE(NULLIF(lr.owner_branch, ''), NULLIF(e.branch, ''), '-')"
        : "COALESCE(NULLIF(e.branch, ''), '-')";

    $pendConds = [];
    if ($hasStatus) {
        $pendConds[] = "LOWER(COALESCE(lr.status, 'pending')) = 'pending'";
    }
    if ($hasHrStatus) {
        $pendConds[] = "LOWER(COALESCE(lr.hr_status, 'pending')) = 'pending'";
    }
    $pendWhere = !empty($pendConds) ? ('WHERE (' . implode(' OR ', $pendConds) . ')') : '';
    if ($hasStatus) {
        $pendWhere .= ($pendWhere !== '' ? ' AND ' : 'WHERE ') . "LOWER(COALESCE(lr.hr_status, lr.manager_status, '')) != 'rejected'";
    }
    $orgId = isset($orgId) ? trim((string)$orgId) : trim((string)($targetOrgId ?? $actor['organization_id'] ?? $_SESSION['organization_id'] ?? ''));
if (!function_exists('hrHasColumn')) {
    function hrHasColumn(PDO $pdo, string $table, string $col): bool {
        if (!function_exists('dbGetColumns')) { return false; }
        $cols = dbGetColumns($pdo, $table);
        if (!is_array($cols)) { return false; }
        return in_array($col, $cols, true) || array_key_exists($col, $cols);
    }
}
$pendOrgClause = ($pendWhere !== '' ? ' AND ' : 'WHERE ') . 'lr.organization_id = :oid'; $pending_leaves_count = (int)safeFetchColumn($pdo, "SELECT COUNT(*) FROM leave_requests lr {$pendWhere} {$pendOrgClause}", [':oid' => $orgId], 0);

    $filterConds  = [];
    $filterParams = [];

    if ($leave_status_filter === 'pending') {
        if (!empty($pendConds)) {
            $filterConds[] = '(' . implode(' OR ', $pendConds) . ')';
        }
        if ($hasStatus) {
            $filterConds[] = "LOWER(COALESCE(lr.hr_status, lr.manager_status, '')) != 'rejected'";
        }
    } elseif ($leave_status_filter === 'approved') {
        if ($hasStatus && $hasHrStatus) {
            $filterConds[] = "(LOWER(COALESCE(lr.status, '')) = 'approved' OR LOWER(COALESCE(lr.hr_status, '')) = 'approved')";
        } elseif ($hasStatus) {
            $filterConds[] = "LOWER(COALESCE(lr.status, '')) = 'approved'";
        } elseif ($hasHrStatus) {
            $filterConds[] = "LOWER(COALESCE(lr.hr_status, '')) = 'approved'";
        }
    } elseif ($leave_status_filter === 'rejected') {
        if ($hasStatus && $hasHrStatus) {
            $filterConds[] = "(LOWER(COALESCE(lr.status, '')) = 'rejected' OR LOWER(COALESCE(lr.hr_status, '')) = 'rejected')";
        } elseif ($hasStatus) {
            $filterConds[] = "LOWER(COALESCE(lr.status, '')) = 'rejected'";
        } elseif ($hasHrStatus) {
            $filterConds[] = "LOWER(COALESCE(lr.hr_status, '')) = 'rejected'";
        }
    }

    if ($leave_start_date !== '' && in_array('end_date', $lrCols, true)) {
        $filterConds[] = "lr.end_date >= :l_start";
        $filterParams[':l_start'] = $leave_start_date;
    }
    if ($leave_end_date !== '' && in_array('start_date', $lrCols, true)) {
        $filterConds[] = "lr.start_date <= :l_end";
        $filterParams[':l_end'] = $leave_end_date;
    }

    $whereSql = !empty($filterConds) ? ('WHERE ' . implode(' AND ', $filterConds)) : '';

    $pending_leaves = safeFetchAll(
        $pdo,
        "SELECT lr.*,
                {$nameExpr} AS full_name,
                {$branchExpr} AS owner_branch
         FROM leave_requests lr
         LEFT JOIN employees e ON e.line_user_id = lr.line_user_id
         {$whereSql}
         ORDER BY lr.id DESC",
        $filterParams
    );
}

$empCols = dbGetColumns($pdo, 'employees');
$pending_emps = (dbTableExists($pdo, 'employees') && is_array($empCols ?? null) && in_array('status', $empCols, true))
    ? (is_array($empCols ?? null) && in_array('organization_id', $empCols, true) && $orgId !== '') ? safeFetchAll($pdo, "SELECT * FROM employees WHERE organization_id = :oid AND LOWER(COALESCE(status, '')) IN ('pending', 'waiting', 'unapproved') ORDER BY id DESC", [':oid' => $orgId]) : safeFetchAll($pdo, "SELECT * FROM employees WHERE LOWER(COALESCE(status, '')) IN ('pending', 'waiting', 'unapproved') ORDER BY id DESC")
    : [];

$departments = dbTableExists($pdo, 'departments')
    ? ($orgId !== '' && hrHasColumn($pdo, 'departments', 'organization_id')) ? safeFetchAll($pdo, "SELECT * FROM departments WHERE organization_id = :oid ORDER BY id ASC", [':oid' => $orgId]) : safeFetchAll($pdo, "SELECT * FROM departments ORDER BY id ASC")
    : [];

$leave_types = dbTableExists($pdo, 'leave_types')
    ? ($orgId !== '' && hrHasColumn($pdo, 'leave_types', 'organization_id')) ? safeFetchAll($pdo, "SELECT * FROM leave_types WHERE organization_id = :oid ORDER BY id ASC", [':oid' => $orgId]) : safeFetchAll($pdo, "SELECT * FROM leave_types ORDER BY id ASC")
    : [];

$branch_locs = dbTableExists($pdo, 'branch_locations')
    ? ($orgId !== '' && hrHasColumn($pdo, 'branch_locations', 'organization_id')) ? safeFetchAll($pdo, "SELECT * FROM branch_locations WHERE organization_id = :oid ORDER BY id ASC", [':oid' => $orgId]) : safeFetchAll($pdo, "SELECT * FROM branch_locations ORDER BY id ASC")
    : [];

$shifts = $shiftTable !== ''
    ? safeFetchAll($pdo, "SELECT * FROM `{$shiftTable}` ORDER BY id ASC")
    : [];

$settings_audit_logs = dbTableExists($pdo, 'settings_audit_logs')
    ? safeFetchAll($pdo, "SELECT * FROM settings_audit_logs ORDER BY id DESC LIMIT 30")
    : [];

$allEmployeeQuotas = [];
if ($quotaTable !== '') {
    foreach (safeFetchAll($pdo, "SELECT * FROM `{$quotaTable}` WHERE organization_id = :oid", [':oid' => $orgId]) as $qRow) {
        $uidKey = (string)($qRow['line_user_id'] ?? $qRow['employee_id'] ?? '');
        $ltKey  = (string)($qRow['leave_type'] ?? $qRow['type_name'] ?? '');
        $qVal   = $qRow['quota_days'] ?? $qRow['days'] ?? 0;
        if ($uidKey !== '' && $ltKey !== '') {
            $allEmployeeQuotas[$uidKey][$ltKey] = $qVal;
        }
    }
}

$empAllowedBranchesMap = [];
if (dbTableExists($pdo, 'employee_allowed_branches')) {
    foreach (safeFetchAll($pdo, "SELECT employee_id, branch_id FROM employee_allowed_branches") as $abRow) {
        $empAllowedBranchesMap[(int)$abRow['employee_id']][] = (int)$abRow['branch_id'];
    }
}

$empAllowedShiftsMap = [];
if (dbTableExists($pdo, 'employee_allowed_shifts')) {
    foreach (safeFetchAll($pdo, "SELECT employee_id, shift_id FROM employee_allowed_shifts") as $asRow) {
        $empAllowedShiftsMap[(int)$asRow['employee_id']][] = (int)$asRow['shift_id'];
    }
}

$empCaseRulesMap = [];
if (dbTableExists($pdo, 'employee_case_rules')) {
    foreach (($orgId !== '' && dbColumnExists($pdo, 'employee_case_rules', 'organization_id')) ? safeFetchAll($pdo, "SELECT * FROM employee_case_rules WHERE organization_id = :oid ORDER BY id ASC", [':oid' => $orgId]) : safeFetchAll($pdo, "SELECT * FROM employee_case_rules ORDER BY id ASC") as $crRow) {
        $empCaseRulesMap[(int)$crRow['employee_id']][] = $crRow;
    }
}

$todayStr     = date('Y-m-d');
$totalEmps    = count($employees);
$tlSummarySchema = resolveTimeLogsSchema($pdo);
$todayClockIn = dbTableExists($pdo, 'time_logs')
    ? (int)safeFetchColumn($pdo, "SELECT COUNT(DISTINCT line_user_id) FROM time_logs tl WHERE {$tlSummarySchema['date_expr']} = :d", [':d' => $todayStr], 0)
    : 0;
$todayLeaves  = dbTableExists($pdo, 'leave_requests')
    ? (int)safeFetchColumn($pdo, "SELECT COUNT(DISTINCT employee_id) FROM leave_requests WHERE organization_id = :oid AND LOWER(COALESCE(hr_status, '')) = 'approved' AND start_date <= :d AND end_date >= :d", [':oid' => $orgId, ':d' => $todayStr], 0)
    : 0;

$report_type   = trim((string)($_GET['type'] ?? ''));
$start_date    = trim((string)($_GET['start_date'] ?? date('Y-m-01')));
$end_date      = trim((string)($_GET['end_date'] ?? date('Y-m-t')));
$filter_branch = trim((string)($_GET['branch'] ?? ''));
$filter_dept   = trim((string)($_GET['department'] ?? ''));
$filter_role   = trim((string)($_GET['role'] ?? ''));
$filter_user   = trim((string)($_GET['employee_id'] ?? ''));
$downloadMode  = trim((string)($_GET['download'] ?? ''));
$reportDataset = null;

if ($report_type !== '' || $downloadMode === 'csv') {
    $reportDataset = buildReportDataset(
        $pdo,
        $report_type !== '' ? $report_type : 'time_logs',
        $start_date,
        $end_date,
        $filter_branch,
        $filter_dept,
        $filter_role,
        $filter_user,
        $branchScope
    );
    if ($downloadMode === 'csv') {
        $csvFile = 'report_' . ($report_type !== '' ? $report_type : 'time_logs') . '_' . date('Ymd_His') . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $csvFile . '"');
        echo buildCsvContent($reportDataset['headers'] ?? [], $reportDataset['rows'] ?? []);
        exit;
    }
}

$validTabs = [
    'leave-panel',
    'mgr-leave-panel',
    'emp-app-panel',
    'emp-manage-panel',
    'dept-panel',
    'leave-type-panel',
    'location-panel',
    'report-panel',
    'settings-panel',
];
$requestedTab = trim((string)($_GET['tab'] ?? ''));
if ($requestedTab !== '' && in_array($requestedTab, $validTabs, true)) {
    $activeTab = $requestedTab;
} elseif ($report_type !== '') {
    $activeTab = 'report-panel';
} else {
    $activeTab = 'leave-panel';
}

$hasGoogleDriveSa = trim((string)($settings_data['google_drive_service_account_json'] ?? '')) !== '';
$googleSaEmail    = '';
if ($hasGoogleDriveSa) {
    $parsedSa = json_decode((string)$settings_data['google_drive_service_account_json'], true);
    if (is_array($parsedSa)) {
        $googleSaEmail = (string)($parsedSa['client_email'] ?? '');
    }
}
$hasLineToken   = trim((string)($settings_data['line_access_token'] ?? '')) !== '';
$hasLineSecret  = trim((string)($settings_data['line_channel_secret'] ?? '')) !== '';
$reqLineApp     = (($settings_data['require_line_app_timeclock'] ?? '1') === '1');
$allowBrowserTc = ((!$reqLineApp) && (($settings_data['allow_browser_timeclock'] ?? '0') === '1'));

$msgCode   = trim((string)($_GET['msg'] ?? ''));
$detailMsg = trim((string)($_GET['detail'] ?? ''));
$driveLink = sanitizeHttpUrl((string)($_GET['drive_link'] ?? ''));
$driveName = trim((string)($_GET['drive_name'] ?? ''));
$alertType = (trim((string)($_GET['type'] ?? '')) === 'danger') ? 'danger' : 'success';

$msgMap = [
    'leave_updated'            => 'อัปเดตสถานะคำขอลาเรียบร้อยแล้ว',
    'emp_approved'             => 'อนุมัติพนักงานใหม่เรียบร้อยแล้ว',
    'emp_saved'                => 'บันทึกข้อมูลพนักงานเรียบร้อยแล้ว',
    'dept_saved'               => 'เพิ่มแผนกเรียบร้อยแล้ว',
    'dept_updated'             => 'แก้ไขชื่อแผนกเรียบร้อยแล้ว',
    'dept_deleted'             => 'ลบแผนกเรียบร้อยแล้ว',
    'branch_saved'             => 'เพิ่มสาขาและพิกัด GPS เรียบร้อยแล้ว',
    'branch_updated'           => 'อัปเดตข้อมูลสาขาและพิกัด GPS เรียบร้อยแล้ว',
    'branch_deleted'           => 'ลบสาขาเรียบร้อยแล้ว',
    'invalid_gps'              => 'ไม่สามารถบันทึกพิกัดสาขาได้: ' . ($detailMsg !== '' ? $detailMsg : 'พิกัดไม่ถูกต้อง'),
    'leavetype_saved'          => 'เพิ่มประเภทการลาเรียบร้อยแล้ว',
    'leavetype_updated'        => 'แก้ไขประเภทการลาเรียบร้อยแล้ว',
    'leavetype_deleted'        => 'ลบประเภทการลาเรียบร้อยแล้ว',
    'shift_saved'              => 'เพิ่มกะเวลาเรียบร้อยแล้ว',
    'shift_updated'            => 'แก้ไขกะเวลาทำงานเรียบร้อยแล้ว',
    'shift_deleted'            => 'ลบกะเวลาเรียบร้อยแล้ว',
    'settings_saved'           => 'บันทึกการตั้งค่าระบบและประวัติการแก้ไขเรียบร้อยแล้ว',
    'leave_created_by_manager' => 'สร้างรายการลาแทนพนักงานเรียบร้อยแล้ว',
    'drive_exported'           => 'ส่งออกรายงานเรียบร้อยแล้ว',
    'action_failed'            => 'ไม่สามารถดำเนินการได้' . ($detailMsg !== '' ? ': ' . $detailMsg : ''),
];
$alertText = $msgMap[$msgCode] ?? '';
$sharedStyleRelPath = file_exists(__DIR__ . '/../assets/style.css') ? '../assets/style.css' : '../assets/style .css';
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>แผงควบคุมระบบ (Admin Control Panel)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= htmlspecialchars($sharedStyleRelPath, ENT_QUOTES, 'UTF-8') ?>">
</head>
<body class="hr-admin-page">

<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4 shadow-sm">
    <div class="container-fluid px-4">
        <a class="navbar-brand fw-bold" href="index.php"><i class="fa fa-cogs text-warning me-1"></i> ระบบบริหารจัดการ HR &amp; ลงเวลา</a>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <a href="dashboard.php" class="btn btn-outline-info btn-sm">
                <i class="fa fa-gauge-high me-1"></i> ภาพรวม Dashboard
            </a>
            <a href="../user/profile.php" class="btn btn-outline-light btn-sm me-2">
                <i class="fa fa-home me-1"></i> กลับหน้าโปรไฟล์
            </a>
            <span class="navbar-text text-white small">
                <?= htmlspecialchars((string)($actor['full_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                (<?= htmlspecialchars((string)($roleMeta['label'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)
            </span>
        </div>
    </div>
</nav>

<div class="container-fluid px-4 mb-5">

<?php if ($alertText !== ''): ?>
    <div class="alert alert-<?= htmlspecialchars($alertType, ENT_QUOTES, 'UTF-8') ?> alert-dismissible fade show shadow-sm" role="alert">
        <?= htmlspecialchars($alertText, ENT_QUOTES, 'UTF-8') ?>
        <?php if ($msgCode === 'drive_exported' && $driveLink !== ''): ?>
            — <a href="<?= htmlspecialchars($driveLink, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" class="alert-link fw-bold">
                <i class="fa-brands fa-google-drive"></i> เปิดไฟล์ <?= htmlspecialchars($driveName !== '' ? $driveName : 'ใน Google Drive', ENT_QUOTES, 'UTF-8') ?>
            </a>
        <?php endif; ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<?php if ($is_admin_or_hr): ?>
<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card p-3 border-start border-primary border-4 bg-white">
            <div class="text-muted small fw-bold">👥 พนักงานทั้งหมด</div>
            <div class="fs-3 fw-bold text-primary"><?= (int)$totalEmps ?> <span class="fs-6 text-muted">คน</span></div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card p-3 border-start border-success border-4 bg-white">
            <div class="text-muted small fw-bold">⏰ ลงเวลาวันนี้</div>
            <div class="fs-3 fw-bold text-success"><?= (int)$todayClockIn ?> <span class="fs-6 text-muted">คน</span></div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card p-3 border-start border-warning border-4 bg-white">
            <div class="text-muted small fw-bold">📝 ลาหยุดวันนี้</div>
            <div class="fs-3 fw-bold text-warning"><?= (int)$todayLeaves ?> <span class="fs-6 text-muted">คน</span></div>
        </div>
    </div>
</div>
<?php endif; ?>

<ul class="nav nav-tabs mb-4 flex-nowrap overflow-auto pb-1" id="adminTab" role="tablist">
    <li class="nav-item">
        <button class="nav-link <?= $activeTab === 'leave-panel' ? 'active' : '' ?>" id="leave-tab" data-bs-toggle="tab" data-bs-target="#leave-panel" type="button">
            <i class="fa fa-calendar-check text-warning me-1"></i> อนุมัติการลา <span class="badge bg-danger"><?= (int)$pending_leaves_count ?></span>
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link <?= $activeTab === 'mgr-leave-panel' ? 'active' : '' ?>" id="mgr-leave-tab" data-bs-toggle="tab" data-bs-target="#mgr-leave-panel" type="button">
            <i class="fa fa-user-pen text-primary me-1"></i> ทำรายการลาแทน
        </button>
    </li>

    <?php if ($is_admin_or_hr): ?>
    <li class="nav-item">
        <button class="nav-link <?= $activeTab === 'emp-app-panel' ? 'active' : '' ?>" id="emp-app-tab" data-bs-toggle="tab" data-bs-target="#emp-app-panel" type="button">
            <i class="fa fa-user-plus text-success me-1"></i> อนุมัติพนักงานใหม่ <span class="badge bg-primary"><?= count($pending_emps) ?></span>
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link <?= $activeTab === 'emp-manage-panel' ? 'active' : '' ?>" id="emp-manage-tab" data-bs-toggle="tab" data-bs-target="#emp-manage-panel" type="button">
            <i class="fa fa-users text-primary me-1"></i> จัดการพนักงาน
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link <?= $activeTab === 'dept-panel' ? 'active' : '' ?>" id="dept-tab" data-bs-toggle="tab" data-bs-target="#dept-panel" type="button">
            <i class="fa fa-sitemap text-info me-1"></i> แผนก
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link <?= $activeTab === 'leave-type-panel' ? 'active' : '' ?>" id="leave-type-tab" data-bs-toggle="tab" data-bs-target="#leave-type-panel" type="button">
            <i class="fa fa-list-alt text-secondary me-1"></i> ประเภทการลา
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link <?= $activeTab === 'location-panel' ? 'active' : '' ?>" id="location-tab" data-bs-toggle="tab" data-bs-target="#location-panel" type="button">
            <i class="fa fa-map-marker-alt text-danger me-1"></i> สาขา/พิกัด &amp; กะเวลา
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link <?= $activeTab === 'report-panel' ? 'active' : '' ?>" id="report-tab" data-bs-toggle="tab" data-bs-target="#report-panel" type="button">
            <i class="fa fa-chart-bar text-success me-1"></i> ระบบรายงาน
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link <?= $activeTab === 'settings-panel' ? 'active' : '' ?>" id="settings-tab" data-bs-toggle="tab" data-bs-target="#settings-panel" type="button">
            <i class="fa fa-cog text-dark me-1"></i> ตั้งค่าระบบกลาง &amp; กฎ GPS
        </button>
    </li>
    <?php endif; ?>
</ul>

<div class="tab-content" id="adminTabContent">

    <!-- 1. อนุมัติการลา & ประวัติคำขอลา -->
    <div class="tab-pane fade <?= $activeTab === 'leave-panel' ? 'show active' : '' ?>" id="leave-panel">
        <div class="card border-0">
            <div class="card-header bg-white py-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div class="fw-bold">
                        <i class="fa fa-list text-primary me-1"></i> รายการคำขอลา
                        <span class="badge bg-secondary ms-1"><?= count($pending_leaves) ?> รายการ</span>
                    </div>
                </div>
                <form method="GET" action="index.php" class="row g-2 align-items-end bg-light p-3 rounded border">
                    <input type="hidden" name="tab" value="leave-panel">
                    <div class="col-12 col-md-3">
                        <label class="form-label fw-bold small mb-1">สถานะคำขอลา</label>
                        <select name="leave_status" class="form-select form-select-sm">
                            <option value="pending" <?= $leave_status_filter === 'pending' ? 'selected' : '' ?>>⏳ รออนุมัติ (Pending)</option>
                            <option value="all" <?= $leave_status_filter === 'all' ? 'selected' : '' ?>>📋 รายการทั้งหมด (All)</option>
                            <option value="approved" <?= $leave_status_filter === 'approved' ? 'selected' : '' ?>>✅ อนุมัติแล้ว (Approved)</option>
                            <option value="rejected" <?= $leave_status_filter === 'rejected' ? 'selected' : '' ?>>❌ ปฏิเสธแล้ว (Rejected)</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label fw-bold small mb-1">ตั้งแต่วันที่</label>
                        <input type="date" name="leave_start_date" class="form-control form-control-sm" value="<?= htmlspecialchars($leave_start_date, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label fw-bold small mb-1">ถึงวันที่</label>
                        <input type="date" name="leave_end_date" class="form-control form-control-sm" value="<?= htmlspecialchars($leave_end_date, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-12 col-md-3 d-flex gap-2">
                        <button type="submit" class="btn btn-sm btn-primary fw-bold flex-fill">
                            <i class="fa fa-filter me-1"></i> เรียกดูข้อมูล
                        </button>
                        <a href="index.php?tab=leave-panel" class="btn btn-sm btn-outline-secondary" title="ล้างตัวกรอง">
                            <i class="fa fa-rotate-left"></i>
                        </a>
                    </div>
                </form>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 text-center">
                        <thead class="table-light">
                            <tr>
                                <th>พนักงาน</th>
                                <th>สาขา</th>
                                <th>ประเภท</th>
                                <th>ช่วงวันที่</th>
                                <th>ไฟล์แนบ</th>
                                <th>Manager</th>
                                <th>HR Status</th>
                                <th>การอนุมัติ / สถานะ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($pending_leaves)): ?>
                                <tr><td colspan="8" class="py-4 text-muted">ไม่พบรายการคำขอลาตามเงื่อนไขที่เลือก</td></tr>
                            <?php else: foreach ($pending_leaves as $pl):
                                $rowStatus = strtolower(trim((string)($pl['status'] ?? 'pending')));
                                $mgrStatus = strtolower(trim((string)($pl['manager_status'] ?? 'pending')));
                                $hrStatus  = strtolower(trim((string)($pl['hr_status'] ?? 'pending')));
                                $isRejectedRow = ($rowStatus === 'rejected' || $hrStatus === 'rejected');
                                $isApprovedRow = ($rowStatus === 'approved' || $hrStatus === 'approved');
                            ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars((string)($pl['full_name'] ?? $pl['line_user_id'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td><?= htmlspecialchars((string)($pl['owner_branch'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><span class="badge bg-info text-dark"><?= htmlspecialchars((string)($pl['leave_type'] ?? 'ลาทั่วไป'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><?= htmlspecialchars(date('d/m/Y', strtotime((string)$pl['start_date'])), ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars(date('d/m/Y', strtotime((string)$pl['end_date'])), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <?php if (!empty($pl['has_file'])): ?>
                                            <a href="../user/download_attachment.php?id=<?= (int)$pl['id'] ?>&action=view" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary"><i class="fa fa-file"></i> ดูไฟล์</a>
                                        <?php else: ?> - <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($mgrStatus === 'approved'): ?>
                                            <span class="badge bg-success">✅ อนุมัติแล้ว</span>
                                        <?php elseif ($isRejectedRow): ?>
                                            <span class="badge bg-secondary">-</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">⏳ รอ Manager</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($hrStatus === 'approved' || $isApprovedRow): ?>
                                            <span class="badge bg-success">✅ อนุมัติแล้ว</span>
                                        <?php elseif ($isRejectedRow): ?>
                                            <span class="badge bg-danger">❌ ปฏิเสธ</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">⏳ รอ HR</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isApprovedRow): ?>
                                            <span class="badge bg-success px-3 py-2">อนุมัติเรียบร้อย</span>
                                        <?php elseif ($isRejectedRow): ?>
                                            <span class="badge bg-danger px-3 py-2">ปฏิเสธคำขอแล้ว</span>
                                        <?php else: ?>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="leave_id" value="<?= (int)$pl['id'] ?>">
                                                <?php if ($mgrStatus === 'pending' && $is_manager): ?>
                                                    <button type="submit" name="leave_action" value="approve_manager" class="btn btn-sm btn-warning fw-bold">1️⃣ Manager อนุมัติ</button>
                                                <?php elseif ($mgrStatus === 'approved' && $hrStatus === 'pending' && $is_admin_or_hr): ?>
                                                    <button type="submit" name="leave_action" value="approve_hr" class="btn btn-sm btn-success fw-bold">2️⃣ HR อนุมัติ</button>
                                                <?php endif; ?>
                                                <button type="submit" name="leave_action" value="reject_leave" class="btn btn-sm btn-danger" onclick="return confirm('ปฏิเสธคำขอนี้?');"><i class="fa fa-times"></i> ปฏิเสธ</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- 2. ทำรายการลาแทน -->
    <div class="tab-pane fade <?= $activeTab === 'mgr-leave-panel' ? 'show active' : '' ?>" id="mgr-leave-panel">
        <div class="card border-0 shadow-sm p-4">
            <h5 class="fw-bold mb-3"><i class="fa fa-pen-to-square text-primary"></i> ฟอร์มทำรายการลาแทนพนักงานในสังกัด</h5>
            <form method="POST" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="manager_create_leave" value="1">

                <div class="col-md-6">
                    <label class="form-label fw-bold small">เลือกพนักงานในสังกัด</label>
                    <select name="target_line_user_id" class="form-select" required>
                        <option value="">-- เลือกพนักงาน --</option>
                        <?php foreach ($employees as $empOption):
                            if (empty($empOption['line_user_id'])) {
                                continue;
                            }
                        ?>
                            <option value="<?= htmlspecialchars((string)$empOption['line_user_id'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars((string)$empOption['full_name'], ENT_QUOTES, 'UTF-8') ?> (แผนก: <?= htmlspecialchars((string)($empOption['department'] ?? '-'), ENT_QUOTES, 'UTF-8') ?> · สาขา: <?= htmlspecialchars((string)($empOption['branch'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-6">
                    <label class="form-label fw-bold small">ประเภทการลา</label>
                    <select name="leave_type" class="form-select" required>
                        <option value="">-- เลือกประเภทการลา --</option>
                        <?php foreach ($leave_types as $lt):
                            $ltName = (string)($lt['type_name'] ?? $lt['leave_name'] ?? $lt['name'] ?? '');
                        ?>
                            <option value="<?= htmlspecialchars($ltName, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($ltName, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-6">
                    <label class="form-label fw-bold small">ตั้งแต่วันที่</label>
                    <input type="date" name="start_date" class="form-control" required value="<?= htmlspecialchars(date('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>">
                </div>

                <div class="col-md-6">
                    <label class="form-label fw-bold small">ถึงวันที่</label>
                    <input type="date" name="end_date" class="form-control" required value="<?= htmlspecialchars(date('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>">
                </div>

                <div class="col-12">
                    <label class="form-label fw-bold small">เหตุผลการลา</label>
                    <textarea name="reason" class="form-control" rows="2" placeholder="ระบุเหตุผล..."></textarea>
                </div>

                <div class="col-12 text-end mt-4">
                    <button type="submit" class="btn btn-primary px-4 fw-bold">
                        <i class="fa fa-paper-plane"></i> ยื่นคำขอลาแทนพนักงาน
                    </button>
                </div>
            </form>
        </div>
    </div>

    <?php if ($is_admin_or_hr): ?>
    <!-- 3. อนุมัติพนักงานใหม่ -->
    <div class="tab-pane fade <?= $activeTab === 'emp-app-panel' ? 'show active' : '' ?>" id="emp-app-panel">
        <div class="card border-0">
            <div class="card-header bg-white fw-bold"><i class="fa fa-user-check"></i> รายชื่อสมัครใหม่ที่รออนุมัติ</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr><th>ชื่อ-นามสกุล</th><th>แผนก</th><th class="text-center">การอนุมัติ</th></tr>
                        </thead>
                        <tbody>
                            <?php if (empty($pending_emps)): ?>
                                <tr><td colspan="3" class="text-center py-4 text-muted">ไม่มีพนักงานใหม่รออนุมัติ</td></tr>
                            <?php else: foreach ($pending_emps as $pe): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars((string)($pe['full_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td><?= htmlspecialchars((string)($pe['department'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-center">
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="approve_emp_id" value="<?= (int)$pe['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-success"><i class="fa fa-check"></i> อนุมัติสิทธิ์เข้าใช้งาน</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- 4. จัดการพนักงาน -->
    <div class="tab-pane fade <?= $activeTab === 'emp-manage-panel' ? 'show active' : '' ?>" id="emp-manage-panel">
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body p-3 bg-light rounded">
                <div class="row g-2 align-items-center">
                    <div class="col-md-6">
                        <div class="input-group">
                            <span class="input-group-text bg-white"><i class="fa fa-search text-muted"></i></span>
                            <input type="text" id="searchEmpInput" class="form-control" placeholder="ค้นหาชื่อ-นามสกุล...">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <select id="filterDeptSelect" class="form-select">
                            <option value="">-- กรองตามแผนก (ทั้งหมด) --</option>
                            <?php foreach ($departments as $d):
                                $dName = (string)($d['department_name'] ?? $d['name'] ?? ''); ?>
                                <option value="<?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2 text-end">
                        <span class="badge bg-secondary" id="empCountBadge">ทั้งหมด <?= count($employees) ?> คน</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="accordion" id="empAccordion">
            <?php foreach ($employees as $emp):
                $empId = (int)$emp['id'];
                $empLineId = (string)($emp['line_user_id'] ?? '');
                $empRole = normalizeAdminRole((string)($emp['role'] ?? 'employee'));
                $badgeColor = 'info';
                if ($empRole === 'admin') {
                    $badgeColor = 'danger';
                } elseif ($empRole === 'manager') {
                    $badgeColor = 'warning text-dark';
                } elseif ($empRole === 'hr') {
                    $badgeColor = 'success';
                }
                $curAllowedB = $empAllowedBranchesMap[$empId] ?? [];
                $curAllowedS = $empAllowedShiftsMap[$empId] ?? [];
                $curCaseRules = !empty($empCaseRulesMap[$empId]) ? $empCaseRulesMap[$empId] : [[]];
            ?>
            <div class="accordion-item mb-2 border rounded emp-item" data-dept="<?= htmlspecialchars((string)($emp['department'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed py-2" type="button" data-bs-toggle="collapse" data-bs-target="#collapse<?= $empId ?>">
                        <div class="d-flex w-100 justify-content-between align-items-center me-3">
                            <div>
                                <strong><?= htmlspecialchars((string)($emp['full_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></strong>
                                <small class="text-muted ms-2">(แผนก: <?= htmlspecialchars((string)($emp['department'] ?? '-'), ENT_QUOTES, 'UTF-8') ?> | สาขา: <?= htmlspecialchars((string)($emp['branch'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>)</small>
                            </div>
                            <span class="badge bg-<?= $badgeColor ?>"><?= htmlspecialchars(getAdminRoleMeta($empRole)['label'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                    </button>
                </h2>
                <div id="collapse<?= $empId ?>" class="accordion-collapse collapse" data-bs-parent="#empAccordion">
                    <div class="accordion-body bg-light">
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="emp_id" value="<?= $empId ?>">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">ชื่อ-นามสกุล</label>
                                    <input type="text" name="full_name" class="form-control form-control-sm" value="<?= htmlspecialchars((string)($emp['full_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-bold">แผนก</label>
                                    <select name="department" class="form-select form-select-sm">
                                        <option value="">-- เลือกแผนก --</option>
                                        <?php foreach ($departments as $d):
                                            $dName = (string)($d['department_name'] ?? $d['name'] ?? ''); ?>
                                            <option value="<?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?>" <?= (trim((string)($emp['department'] ?? '')) === trim($dName)) ? 'selected' : '' ?>><?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label fw-bold">สาขาหลัก (Default Branch)</label>
                                    <select name="branch" class="form-select form-select-sm">
                                        <option value="">-- เลือกสาขาหลัก --</option>
                                        <?php foreach ($branch_locs as $loc):
                                            $bName = (string)($loc['branch_name'] ?? '');
                                        ?>
                                            <option value="<?= htmlspecialchars($bName, ENT_QUOTES, 'UTF-8') ?>" <?= (trim((string)($emp['branch'] ?? '')) === trim($bName)) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($bName, ENT_QUOTES, 'UTF-8') ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label fw-bold">กะเวลาทำงานหลัก (Default Shift)</label>
                                    <select name="shift_id" class="form-select form-select-sm">
                                        <option value="">-- ไม่ระบุกะเวลา --</option>
                                        <?php foreach ($shifts as $sf): ?>
                                            <option value="<?= (int)$sf['id'] ?>" <?= (string)($emp['shift_id'] ?? '') === (string)$sf['id'] ? 'selected' : '' ?>>
                                                <?= htmlspecialchars((string)$sf['shift_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars(substr((string)$sf['work_start_time'], 0, 5), ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars(substr((string)$sf['work_end_time'], 0, 5), ENT_QUOTES, 'UTF-8') ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label fw-bold">สิทธิ์ใช้งาน (Role)</label>
                                    <select name="role" class="form-select form-select-sm">
                                        <option value="employee" <?= ($empRole === 'employee') ? 'selected' : '' ?>>Employee</option>
                                        <option value="manager" <?= ($empRole === 'manager') ? 'selected' : '' ?>>Branch Manager / Supervisor</option>
                                        <option value="hr" <?= ($empRole === 'hr') ? 'selected' : '' ?>>Company / HR Admin</option>
                                        <?php if ($current_user_role === 'admin'): ?>
                                            <option value="admin" <?= ($empRole === 'admin') ? 'selected' : '' ?>>Super Admin</option>
                                        <?php endif; ?>
                                    </select>
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label fw-bold">รูปโปรไฟล์ (Avatar URL)</label>
                                    <input type="text" name="avatar" class="form-control form-control-sm" value="<?= htmlspecialchars((string)($emp['avatar'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="https://...">
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label fw-bold">วันเริ่มงาน (Hire Date)</label>
                                    <input type="date" name="hire_date" class="form-control form-control-sm" value="<?= htmlspecialchars((string)($emp['hire_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                </div>

                                <div class="col-md-8">
                                    <label class="form-label fw-bold">ประวัติย่อ (Bio)</label>
                                    <input type="text" name="bio" class="form-control form-control-sm" value="<?= htmlspecialchars((string)($emp['bio'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="แนะนำตัวสั้นๆ...">
                                </div>

                                <div class="col-md-12">
                                    <div class="d-flex flex-wrap gap-4 mt-2">
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" name="enforce_gps" value="1" id="enforceGps<?= $empId ?>" <?= (int)($emp['enforce_gps'] ?? 0) === 1 ? 'checked' : '' ?>>
                                            <label class="form-check-label fw-bold text-danger" for="enforceGps<?= $empId ?>">🛡️ บังคับตรวจสอบ GPS</label>
                                        </div>
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" name="allow_multi_branch" value="1" id="allowMultiBranch<?= $empId ?>" <?= (int)($emp['allow_multi_branch'] ?? 0) === 1 ? 'checked' : '' ?>>
                                            <label class="form-check-label fw-bold text-primary" for="allowMultiBranch<?= $empId ?>">🏢 อนุญาตลงเวลาข้ามสาขา</label>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <label class="form-label fw-bold small text-dark">สาขาที่ลงเวลาได้มากกว่า 1 สาขา</label>
                                    <div class="border rounded p-2 bg-white" style="max-height: 150px; overflow-y: auto;">
                                        <?php foreach ($branch_locs as $locOpt):
                                            $bOptId = (int)$locOpt['id'];
                                            $bOptName = (string)($locOpt['branch_name'] ?? '');
                                        ?>
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="allowed_branch_ids[]" value="<?= $bOptId ?>" id="ab<?= $empId ?>_<?= $bOptId ?>" <?= in_array($bOptId, $curAllowedB, true) ? 'checked' : '' ?>>
                                                <label class="form-check-label small" for="ab<?= $empId ?>_<?= $bOptId ?>"><?= htmlspecialchars($bOptName, ENT_QUOTES, 'UTF-8') ?></label>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <label class="form-label fw-bold small text-dark">กะเวลาทำงานที่เข้าได้หลายกะ</label>
                                    <div class="border rounded p-2 bg-white" style="max-height: 150px; overflow-y: auto;">
                                        <?php foreach ($shifts as $sfOpt):
                                            $sOptId = (int)$sfOpt['id'];
                                        ?>
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="allowed_shift_ids[]" value="<?= $sOptId ?>" id="as<?= $empId ?>_<?= $sOptId ?>" <?= in_array($sOptId, $curAllowedS, true) ? 'checked' : '' ?>>
                                                <label class="form-check-label small" for="as<?= $empId ?>_<?= $sOptId ?>">
                                                    <?= htmlspecialchars((string)$sfOpt['shift_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars(substr((string)$sfOpt['work_start_time'], 0, 5), ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars(substr((string)$sfOpt['work_end_time'], 0, 5), ENT_QUOTES, 'UTF-8') ?>)
                                                </label>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <div class="col-12">
                                    <div class="border rounded p-2 bg-white">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <span class="fw-bold small text-dark"><i class="fa fa-sliders text-warning"></i> เงื่อนไขรายเคสเฉพาะบุคคล (Rule Overrides)</span>
                                            <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" onclick="addEmpCaseRule(<?= $empId ?>)">+ เพิ่มเงื่อนไข</button>
                                        </div>
                                        <div id="caseRulesBox<?= $empId ?>">
                                            <?php foreach ($curCaseRules as $rIdx => $cr):
                                                $cCode = (string)($cr['rule_code'] ?? '');
                                                $cVal  = (string)($cr['rule_value'] ?? '');
                                                $cFrom = (string)($cr['effective_from'] ?? '');
                                                $cTo   = (string)($cr['effective_to'] ?? '');
                                                $cRem  = (string)($cr['remark'] ?? '');
                                                $cAct  = isset($cr['is_active']) ? ((int)$cr['is_active'] === 1) : true;
                                            ?>
                                                <div class="row g-2 align-items-center mb-1 case-rule-item">
                                                    <div class="col-12 col-md-3">
                                                        <select name="case_rules[<?= $rIdx ?>][rule_code]" class="form-select form-select-sm">
                                                            <option value="">-- เงื่อนไขรายเคส --</option>
                                                            <option value="grace_minutes_override" <?= $cCode === 'grace_minutes_override' ? 'selected' : '' ?>>อนุโลมสายพิเศษ (นาที)</option>
                                                            <option value="dedup_minutes_override" <?= $cCode === 'dedup_minutes_override' ? 'selected' : '' ?>>กันสแกนซ้ำ (นาที)</option>
                                                            <option value="gps_strict_scheduled_branch" <?= $cCode === 'gps_strict_scheduled_branch' ? 'selected' : '' ?>>ตรวจ GPS เฉพาะสาขาลงกะ (1/0)</option>
                                                            <option value="attendance_source_priority" <?= $cCode === 'attendance_source_priority' ? 'selected' : '' ?>>ลำดับเวลา (scanner_first/online_first)</option>
                                                            <option value="custom_case_note" <?= $cCode === 'custom_case_note' ? 'selected' : '' ?>>หมายเหตุพิเศษ</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-6 col-md-2"><input type="text" name="case_rules[<?= $rIdx ?>][rule_value]" class="form-control form-control-sm" placeholder="ค่า" value="<?= htmlspecialchars($cVal, ENT_QUOTES, 'UTF-8') ?>"></div>
                                                    <div class="col-6 col-md-2"><input type="date" name="case_rules[<?= $rIdx ?>][effective_from]" class="form-control form-control-sm" value="<?= htmlspecialchars($cFrom, ENT_QUOTES, 'UTF-8') ?>"></div>
                                                    <div class="col-6 col-md-2"><input type="date" name="case_rules[<?= $rIdx ?>][effective_to]" class="form-control form-control-sm" value="<?= htmlspecialchars($cTo, ENT_QUOTES, 'UTF-8') ?>"></div>
                                                    <div class="col-6 col-md-2"><input type="text" name="case_rules[<?= $rIdx ?>][remark]" class="form-control form-control-sm" placeholder="หมายเหตุ" value="<?= htmlspecialchars($cRem, ENT_QUOTES, 'UTF-8') ?>"></div>
                                                    <div class="col-12 col-md-1 d-flex align-items-center justify-content-end gap-2">
                                                        <input type="checkbox" class="form-check-input mt-0" name="case_rules[<?= $rIdx ?>][is_active]" value="1" <?= $cAct ? 'checked' : '' ?>>
                                                        <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="removeEmpCaseRule(this)">&times;</button>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-12"><hr class="my-2"><h6 class="fw-bold text-secondary"><i class="fa fa-calendar-days"></i> โควตาวันลาประจำปี (วัน)</h6></div>
                                <?php foreach ($leave_types as $lt):
                                    $ltName = (string)($lt['type_name'] ?? $lt['leave_name'] ?? $lt['name'] ?? 'ลา');
                                    $defaultDays = $lt['default_days'] ?? 0;
                                    $val = $allEmployeeQuotas[$empLineId][$ltName] ?? ($allEmployeeQuotas[(string)$empId][$ltName] ?? $defaultDays);
                                ?>
                                    <div class="col-md-4">
                                        <label class="form-label text-muted small">โควตา<?= htmlspecialchars($ltName, ENT_QUOTES, 'UTF-8') ?></label>
                                        <input type="number" step="0.5" name="leave_quota[<?= htmlspecialchars($ltName, ENT_QUOTES, 'UTF-8') ?>]" class="form-control form-control-sm" value="<?= htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8') ?>">
                                    </div>
                                <?php endforeach; ?>

                                <div class="col-12 text-end mt-3">
                                    <button type="submit" name="save_employee" class="btn btn-sm btn-primary px-4 fw-bold"><i class="fa fa-save"></i> บันทึกข้อมูลพนักงาน</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- 5. แผนก -->
    <div class="tab-pane fade <?= $activeTab === 'dept-panel' ? 'show active' : '' ?>" id="dept-panel">
        <div class="card p-3">
            <h5 class="fw-bold"><i class="fa fa-sitemap"></i> จัดการแผนก (Departments)</h5>
            <form method="POST" class="d-flex flex-column flex-sm-row gap-2 my-3">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action_department" value="add">
                <input type="text" name="department_name" class="form-control" placeholder="ชื่อแผนกใหม่..." required>
                <button type="submit" class="btn btn-success text-nowrap"><i class="fa fa-plus"></i> เพิ่มแผนก</button>
            </form>
            <ul class="list-group">
                <?php foreach($departments as $d):
                    $dId = (int)$d['id'];
                    $dName = (string)($d['department_name'] ?? $d['name'] ?? '');
                ?>
                    <li class="list-group-item">
                        <div class="d-flex justify-content-between align-items-center gap-2">
                            <span><?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?></span>
                            <div class="d-flex gap-1">
                                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#editDeptBox<?= $dId ?>" title="แก้ไขชื่อแผนก">
                                    <i class="fa fa-pen"></i> แก้ไข
                                </button>
                                <form method="POST" class="d-inline" onsubmit="return confirm('ยืนยันลบแผนกนี้?');">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="delete_dept_id" value="<?= $dId ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fa fa-trash"></i></button>
                                </form>
                            </div>
                        </div>
                        <div class="collapse mt-2 pt-2 border-top" id="editDeptBox<?= $dId ?>">
                            <form method="POST" class="d-flex flex-column flex-sm-row gap-2">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="update_dept_id" value="<?= $dId ?>">
                                <input type="text" name="department_name" class="form-control form-control-sm" value="<?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?>" required>
                                <button type="submit" class="btn btn-sm btn-primary text-nowrap fw-bold"><i class="fa fa-save"></i> บันทึก</button>
                            </form>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>

    <!-- 6. ประเภทการลา -->
    <div class="tab-pane fade <?= $activeTab === 'leave-type-panel' ? 'show active' : '' ?>" id="leave-type-panel">
        <div class="card p-3">
            <h5 class="fw-bold mb-3"><i class="fa fa-list-alt"></i> ตั้งค่าประเภทการลา &amp; สิทธิ์ตั้งต้น</h5>
            <form method="POST" class="row g-2 mb-4">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action_leave_type" value="add">
                <div class="col-md-6"><input type="text" name="type_name" class="form-control" placeholder="ชื่อประเภทการลา..." required></div>
                <div class="col-md-4"><input type="number" step="0.5" min="0" name="default_days" class="form-control" placeholder="จำนวนวันตั้งต้น/ปี" required></div>
                <div class="col-md-2"><button type="submit" class="btn btn-success w-100"><i class="fa fa-plus"></i> เพิ่มประเภท</button></div>
            </form>
            <div class="table-responsive">
                <table class="table table-bordered align-middle text-center">
                    <thead class="table-light"><tr><th>ชื่อประเภทการลา</th><th>โควตาตั้งต้น (วัน/ปี)</th><th>จัดการ</th></tr></thead>
                    <tbody>
                        <?php foreach($leave_types as $lt):
                            $ltId = (int)$lt['id'];
                            $ltName = (string)($lt['type_name'] ?? $lt['leave_name'] ?? $lt['name'] ?? '');
                            $ltDays = $lt['default_days'] ?? 0;
                        ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($ltName, ENT_QUOTES, 'UTF-8') ?></strong></td>
                            <td><?= htmlspecialchars((string)$ltDays, ENT_QUOTES, 'UTF-8') ?> วัน</td>
                            <td>
                                <button type="button" class="btn btn-sm btn-outline-primary me-1" data-bs-toggle="collapse" data-bs-target="#editLtRow<?= $ltId ?>">
                                    <i class="fa fa-pen"></i> แก้ไข
                                </button>
                                <form method="POST" class="d-inline" onsubmit="return confirm('ยืนยันลบ?');">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="delete_leavetype_id" value="<?= $ltId ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fa fa-trash"></i> ลบ</button>
                                </form>
                            </td>
                        </tr>
                        <tr class="collapse bg-light" id="editLtRow<?= $ltId ?>">
                            <td colspan="3">
                                <form method="POST" class="row g-2 align-items-center justify-content-center">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="update_leavetype_id" value="<?= $ltId ?>">
                                    <div class="col-md-5">
                                        <input type="text" name="type_name" class="form-control form-control-sm" value="<?= htmlspecialchars($ltName, ENT_QUOTES, 'UTF-8') ?>" required>
                                    </div>
                                    <div class="col-md-3">
                                        <input type="number" step="0.5" min="0" name="default_days" class="form-control form-control-sm" value="<?= htmlspecialchars((string)$ltDays, ENT_QUOTES, 'UTF-8') ?>" required>
                                    </div>
                                    <div class="col-md-2">
                                        <button type="submit" class="btn btn-sm btn-primary w-100 fw-bold"><i class="fa fa-save"></i> บันทึก</button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- 7. สาขา/พิกัด & กะเวลา -->
    <div class="tab-pane fade <?= $activeTab === 'location-panel' ? 'show active' : '' ?>" id="location-panel">
        <div class="row g-4">
            <div class="col-lg-6">
                <div class="card p-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <h5 class="fw-bold mb-0"><i class="fa fa-map-marked-alt text-danger"></i> จัดการสาขา &amp; พิกัด GPS</h5>
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="detectCurrentGps('addBranchLat', 'addBranchLng', 'addBranchGpsStatus', true)">
                            <i class="fa fa-location-crosshairs"></i> ดึงพิกัดปัจจุบัน
                        </button>
                    </div>

                    <form method="POST" class="row g-2 mb-3 p-3 bg-light rounded border">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action_branch" value="add">
                        <div class="col-12">
                            <label class="small fw-bold text-secondary">ชื่อสาขา (ห้ามซ้ำกัน)</label>
                            <input type="text" name="branch_name" class="form-control form-control-sm" placeholder="เช่น สำนักงานใหญ่ / สาขายโสธร" required>
                        </div>

                        <div class="col-12">
                            <label class="small fw-bold text-primary"><i class="fa-brands fa-google"></i> วางลิงก์ Google Maps หรือพิกัด (ดึงค่าให้อัตโนมัติ)</label>
                            <div class="input-group input-group-sm">
                                <input type="text" name="google_maps_url" id="addGoogleMapsInput" class="form-control" placeholder="วางลิงก์จาก Google Maps หรือพิมพ์ 15.8043358, 104.1506568" oninput="parseMapsUrlToInputs(this.value, 'addBranchLat', 'addBranchLng', 'addBranchGpsStatus', true)">
                                <a href="https://www.google.com/maps" target="_blank" rel="noopener" class="btn btn-outline-secondary">เปิด Maps</a>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="small fw-bold text-secondary">Latitude (ละติจูด)</label>
                            <input type="text" name="latitude" id="addBranchLat" class="form-control form-control-sm" placeholder="15.8043358" required onchange="syncPickerFromInputs()">
                        </div>
                        <div class="col-md-6">
                            <label class="small fw-bold text-secondary">Longitude (ลองจิจูด)</label>
                            <input type="text" name="longitude" id="addBranchLng" class="form-control form-control-sm" placeholder="104.1506568" required onchange="syncPickerFromInputs()">
                        </div>
                        <div class="col-md-6">
                            <label class="small fw-bold text-secondary">รัศมีจุดลงเวลา (เมตร)</label>
                            <input type="number" name="radius_meters" id="addBranchRadius" class="form-control form-control-sm" value="100" min="10" max="100000" required onchange="syncPickerFromInputs()">
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" name="is_active" value="1" id="addBranchActive" checked>
                                <label class="form-check-label small fw-bold" for="addBranchActive">เปิดใช้งานสาขา</label>
                            </div>
                        </div>

                        <div class="col-12 mt-2">
                            <div class="small text-muted mb-1"><i class="fa fa-hand-pointer"></i> คลิกหรือลากหมุดบนแผนที่เพื่อกำหนดจุดและดูวงรัศมี:</div>
                            <div id="branchPickerMap"></div>
                        </div>

                        <div class="col-12 mt-2">
                            <button type="submit" class="btn btn-sm btn-success w-100 fw-bold"><i class="fa fa-plus"></i> เพิ่มสาขา</button>
                        </div>
                        <div class="col-12">
                            <small id="addBranchGpsStatus" class="text-muted"></small>
                        </div>
                    </form>

                    <div class="list-group">
                        <?php foreach($branch_locs as $loc):
                            $bId  = (int)$loc['id'];
                            $bName = (string)($loc['branch_name'] ?? '');
                            $bLat = (float)($loc['latitude'] ?? 0);
                            $bLng = (float)($loc['longitude'] ?? 0);
                            $bRad = (int)($loc['radius_meters'] ?? 100);
                            $bUrl = (string)($loc['google_maps_url'] ?? '');
                            $bActive = isset($loc['is_active']) ? ((int)$loc['is_active'] === 1) : true;
                            $coordWarn = validateBranchCoordinates($bLat, $bLng);
                            $mapUrl = $bUrl !== '' ? $bUrl : ('https://www.google.com/maps?q=' . rawurlencode((string)$bLat . ',' . (string)$bLng));
                        ?>
                            <div class="list-group-item">
                                <div class="d-flex justify-content-between align-items-start gap-2">
                                    <div>
                                        <strong><?= htmlspecialchars($bName, ENT_QUOTES, 'UTF-8') ?></strong>
                                        <span class="badge bg-<?= $bActive ? 'success' : 'secondary' ?> ms-1"><?= $bActive ? 'เปิดใช้งาน' : 'ปิดใช้งาน' ?></span>
                                        <div class="text-muted small">
                                            พิกัด: <?= htmlspecialchars((string)($loc['latitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars((string)($loc['longitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                            (รัศมี <?= $bRad ?> ม.)
                                            · <a href="<?= htmlspecialchars($mapUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">ดูแผนที่</a>
                                        </div>
                                        <?php if ($coordWarn !== null): ?>
                                            <div class="badge bg-danger text-wrap text-start mt-1">
                                                <i class="fa fa-triangle-exclamation"></i> <?= htmlspecialchars($coordWarn, ENT_QUOTES, 'UTF-8') ?> — กรุณากดแก้ไขพิกัด
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="d-flex gap-1">
                                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#editBranchBox<?= $bId ?>" title="แก้ไขพิกัด" onclick="focusPickerOn(<?= $bLat ?>, <?= $bLng ?>, <?= $bRad ?>)">
                                            <i class="fa fa-pen"></i>
                                        </button>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('ยืนยันลบสาขานี้?');">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="delete_branch_id" value="<?= $bId ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="ลบสาขา"><i class="fa fa-trash"></i></button>
                                        </form>
                                    </div>
                                </div>

                                <div class="collapse mt-2 pt-2 border-top" id="editBranchBox<?= $bId ?>">
                                    <form method="POST" class="row g-2">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="update_branch_id" value="<?= $bId ?>">
                                        <div class="col-12">
                                            <input type="text" name="branch_name" class="form-control form-control-sm" value="<?= htmlspecialchars($bName, ENT_QUOTES, 'UTF-8') ?>" required>
                                        </div>
                                        <div class="col-12">
                                            <input type="text" name="google_maps_url" class="form-control form-control-sm" value="<?= htmlspecialchars($bUrl, ENT_QUOTES, 'UTF-8') ?>" placeholder="วางลิงก์ Google Maps หรือพิกัดเพื่อดึงค่า" oninput="parseMapsUrlToInputs(this.value, 'editLat<?= $bId ?>', 'editLng<?= $bId ?>', 'editGpsStatus<?= $bId ?>', false)">
                                        </div>
                                        <div class="col-md-6">
                                            <input type="text" name="latitude" id="editLat<?= $bId ?>" class="form-control form-control-sm" value="<?= htmlspecialchars((string)($loc['latitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="Latitude" required>
                                        </div>
                                        <div class="col-md-6">
                                            <input type="text" name="longitude" id="editLng<?= $bId ?>" class="form-control form-control-sm" value="<?= htmlspecialchars((string)($loc['longitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="Longitude" required>
                                        </div>
                                        <div class="col-md-4">
                                            <input type="number" name="radius_meters" class="form-control form-control-sm" value="<?= $bRad ?>" min="10" max="100000" required>
                                        </div>
                                        <div class="col-md-3 d-flex align-items-center">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" name="is_active" value="1" id="editActive<?= $bId ?>" <?= $bActive ? 'checked' : '' ?>>
                                                <label class="form-check-label small" for="editActive<?= $bId ?>">ใช้งาน</label>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <button type="button" class="btn btn-sm btn-outline-secondary w-100" onclick="detectCurrentGps('editLat<?= $bId ?>', 'editLng<?= $bId ?>', 'editGpsStatus<?= $bId ?>', false)">
                                                <i class="fa fa-location-crosshairs"></i> พิกัดปัจจุบัน
                                            </button>
                                        </div>
                                        <div class="col-md-2">
                                            <button type="submit" class="btn btn-sm btn-primary w-100 fw-bold">บันทึก</button>
                                        </div>
                                        <div class="col-12"><small id="editGpsStatus<?= $bId ?>" class="text-muted"></small></div>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- กะเวลาทำงาน -->
            <div class="col-lg-6">
                <div class="card p-3">
                    <h5 class="fw-bold mb-3"><i class="fa fa-clock text-primary"></i> กะเวลาทำงาน (Work Shifts)</h5>
                    <form method="POST" class="row g-2 mb-3 p-3 bg-light rounded border">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action_shift" value="add">
                        <div class="col-12"><input type="text" name="shift_name" class="form-control form-control-sm" placeholder="ชื่อกะ" required></div>
                        <div class="col-md-6"><label class="small text-muted">เวลาเข้างาน</label><input type="time" name="start_time" class="form-control form-control-sm" required></div>
                        <div class="col-md-6"><label class="small text-muted">เวลาเลิกงาน</label><input type="time" name="end_time" class="form-control form-control-sm" required></div>
                        <div class="col-12 text-end"><button type="submit" class="btn btn-sm btn-success px-3"><i class="fa fa-plus"></i> เพิ่มกะเวลา</button></div>
                    </form>
                    <ul class="list-group">
                        <?php foreach($shifts as $sf):
                            $sId = (int)$sf['id'];
                            $sName = (string)($sf['shift_name'] ?? '');
                            $sStart = substr((string)$sf['work_start_time'], 0, 5);
                            $sEnd = substr((string)$sf['work_end_time'], 0, 5);
                        ?>
                            <li class="list-group-item">
                                <div class="d-flex justify-content-between align-items-center gap-2">
                                    <div>
                                        <strong><?= htmlspecialchars($sName, ENT_QUOTES, 'UTF-8') ?></strong>
                                        <div class="text-muted small">เวลา: <?= htmlspecialchars($sStart, ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars($sEnd, ENT_QUOTES, 'UTF-8') ?> น.</div>
                                    </div>
                                    <div class="d-flex gap-1">
                                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#editShiftBox<?= $sId ?>" title="แก้ไขกะเวลา">
                                            <i class="fa fa-pen"></i> แก้ไข
                                        </button>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('ยืนยันลบ?');">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="delete_shift_id" value="<?= $sId ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fa fa-trash"></i></button>
                                        </form>
                                    </div>
                                </div>
                                <div class="collapse mt-2 pt-2 border-top" id="editShiftBox<?= $sId ?>">
                                    <form method="POST" class="row g-2 align-items-end">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="update_shift_id" value="<?= $sId ?>">
                                        <div class="col-md-5">
                                            <label class="small text-muted">ชื่อกะ</label>
                                            <input type="text" name="shift_name" class="form-control form-control-sm" value="<?= htmlspecialchars($sName, ENT_QUOTES, 'UTF-8') ?>" required>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="small text-muted">เข้างาน</label>
                                            <input type="time" name="start_time" class="form-control form-control-sm" value="<?= htmlspecialchars($sStart, ENT_QUOTES, 'UTF-8') ?>" required>
                                        </div>
                                        <div class="col-md-2">
                                            <label class="small text-muted">เลิกงาน</label>
                                            <input type="time" name="end_time" class="form-control form-control-sm" value="<?= htmlspecialchars($sEnd, ENT_QUOTES, 'UTF-8') ?>" required>
                                        </div>
                                        <div class="col-md-2">
                                            <button type="submit" class="btn btn-sm btn-primary w-100 fw-bold">บันทึก</button>
                                        </div>
                                    </form>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>
    </div>

    <!-- 8. ระบบรายงาน -->
    <div class="tab-pane fade <?= $activeTab === 'report-panel' ? 'show active' : '' ?>" id="report-panel">
        <div class="card p-4 shadow-sm border-0 mb-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <h5 class="fw-bold mb-1"><i class="fa fa-file-excel text-success me-2"></i>ระบบรายงานและส่งออกข้อมูล (Reports &amp; Google Drive Export)</h5>
                    <p class="text-muted small mb-0">เลือกประเภทรายงานและตัวกรองตามข้อมูลระบบ เพื่อแสดงผลบนหน้าจอ ดาวน์โหลด CSV หรือส่งเข้า Google Drive</p>
                </div>
                <div>
                    <span class="badge bg-<?= $hasGoogleDriveSa ? 'success' : 'secondary' ?> p-2">
                        <i class="fa-brands fa-google-drive me-1"></i>
                        <?= $hasGoogleDriveSa ? 'เชื่อมต่อ Google Drive API พร้อมใช้งาน' : 'ยังไม่ตั้งค่า Google Drive API' ?>
                    </span>
                </div>
            </div>

            <form action="index.php" method="GET" class="row g-3 mt-1 bg-light p-4 rounded border">
                <input type="hidden" name="tab" value="report-panel">
                <div class="col-md-4">
                    <label class="form-label fw-bold small text-dark">ประเภทรายงานที่ต้องการดึงข้อมูล</label>
                    <select name="type" class="form-select form-select-sm" required>
                        <option value="time_logs" <?= ($report_type === '' || $report_type === 'time_logs') ? 'selected' : '' ?>>1. รายงานประวัติการลงเวลา (Time Logs Detail)</option>
                        <option value="attendance_summary" <?= $report_type === 'attendance_summary' ? 'selected' : '' ?>>2. รายงานสรุปการเข้างาน / มาสาย / ออกก่อน</option>
                        <option value="leave_requests" <?= $report_type === 'leave_requests' ? 'selected' : '' ?>>3. รายงานการลารายละเอียด (Leave Requests)</option>
                        <option value="leave_balance" <?= $report_type === 'leave_balance' ? 'selected' : '' ?>>4. รายงานสรุปวันลาคงเหลือรายบุคคล (Leave Balance)</option>
                        <option value="employee_master" <?= $report_type === 'employee_master' ? 'selected' : '' ?>>5. รายงานทะเบียนข้อมูลพนักงาน (Employee Master)</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small text-secondary">ตั้งแต่วันที่</label>
                    <input type="date" name="start_date" class="form-control form-control-sm" value="<?= htmlspecialchars($start_date, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small text-secondary">ถึงวันที่</label>
                    <input type="date" name="end_date" class="form-control form-control-sm" value="<?= htmlspecialchars($end_date, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold small text-secondary">สาขา (Branch)</label>
                    <?php if (!empty($branchScope['all_branches'])): ?>
                        <select name="branch" class="form-select form-select-sm">
                            <option value="">-- ทุกสาขา --</option>
                            <?php foreach ($branch_locs as $bl):
                                $bName = (string)($bl['branch_name'] ?? '');
                            ?>
                                <option value="<?= htmlspecialchars($bName, ENT_QUOTES, 'UTF-8') ?>" <?= $filter_branch === $bName ? 'selected' : '' ?>><?= htmlspecialchars($bName, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input type="text" class="form-control form-control-sm" value="<?= htmlspecialchars((string)($branchScope['branch'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" readonly>
                    <?php endif; ?>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold small text-secondary">แผนก (Department)</label>
                    <select name="department" class="form-select form-select-sm">
                        <option value="">-- ทุกแผนก --</option>
                        <?php foreach ($departments as $d):
                            $dName = (string)($d['department_name'] ?? $d['name'] ?? '');
                        ?>
                            <option value="<?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?>" <?= $filter_dept === $dName ? 'selected' : '' ?>><?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold small text-secondary">สิทธิ์ใช้งาน (Role)</label>
                    <select name="role" class="form-select form-select-sm">
                        <option value="">-- ทุก Role --</option>
                        <option value="employee" <?= normalizeAdminRole($filter_role) === 'employee' && $filter_role !== '' ? 'selected' : '' ?>>Employee</option>
                        <option value="manager" <?= normalizeAdminRole($filter_role) === 'manager' && $filter_role !== '' ? 'selected' : '' ?>>Branch Manager / Supervisor</option>
                        <option value="hr" <?= normalizeAdminRole($filter_role) === 'hr' && $filter_role !== '' ? 'selected' : '' ?>>Company / HR Admin</option>
                        <option value="admin" <?= normalizeAdminRole($filter_role) === 'admin' && $filter_role !== '' ? 'selected' : '' ?>>Super Admin</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold small text-secondary">พนักงานรายบุคคล</label>
                    <select name="employee_id" class="form-select form-select-sm">
                        <option value="">-- พนักงานทุกคน --</option>
                        <?php foreach ($employees as $empOpt):
                            $uLine = (string)($empOpt['line_user_id'] ?? '');
                            if ($uLine === '') {
                                continue;
                            }
                        ?>
                            <option value="<?= htmlspecialchars($uLine, ENT_QUOTES, 'UTF-8') ?>" <?= $filter_user === $uLine ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string)$empOpt['full_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars((string)($empOpt['branch'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 d-flex flex-wrap justify-content-end gap-2 mt-4 border-top pt-3">
                    <button type="submit" class="btn btn-sm btn-primary px-4 fw-bold shadow-sm">
                        <i class="fa fa-search me-1"></i> ดึงข้อมูลรายงาน
                    </button>
                    <button type="submit" name="download" value="csv" class="btn btn-sm btn-success px-4 fw-bold shadow-sm">
                        <i class="fa fa-file-csv me-1"></i> ดาวน์โหลดไฟล์ CSV
                    </button>
                </div>
            </form>

            <form method="POST" class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-3 border-top">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="export_google_drive" value="1">
                <input type="hidden" name="report_type" value="<?= htmlspecialchars($report_type !== '' ? $report_type : 'time_logs', ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="start_date" value="<?= htmlspecialchars($start_date, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="end_date" value="<?= htmlspecialchars($end_date, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="branch" value="<?= htmlspecialchars($filter_branch, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="department" value="<?= htmlspecialchars($filter_dept, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="role" value="<?= htmlspecialchars($filter_role, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="employee_id" value="<?= htmlspecialchars($filter_user, ENT_QUOTES, 'UTF-8') ?>">
                <div class="small text-muted">
                    <?php if ($hasGoogleDriveSa): ?>
                        พร้อมอัปโหลดเข้า Google Drive โดยบัญชีบริการ: <code><?= htmlspecialchars($googleSaEmail, ENT_QUOTES, 'UTF-8') ?></code>
                    <?php else: ?>
                        ต้องการส่งเข้า Google Drive อัตโนมัติ? ตั้งค่า Service Account JSON ได้ที่ <a href="#sec-gdrive" onclick="document.getElementById('settings-tab').click();">แท็บตั้งค่าระบบกลาง</a>
                    <?php endif; ?>
                </div>
                <button type="submit" class="btn btn-sm btn-outline-primary fw-bold" <?= $hasGoogleDriveSa ? '' : 'disabled' ?>>
                    <i class="fa-brands fa-google-drive me-1"></i> ส่งออกไปยัง Google Drive ทันที
                </button>
            </form>
        </div>

        <?php if ($reportDataset !== null): ?>
        <div class="card border-0 shadow-sm mb-4" id="printableReportArea">
            <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
                <h5 class="mb-0 text-dark fw-bold">
                    <i class="fa fa-table text-success"></i>
                    <?= htmlspecialchars((string)($reportDataset['title'] ?? 'รายงาน'), ENT_QUOTES, 'UTF-8') ?>
                    <span class="text-muted small">(<?= count($reportDataset['rows'] ?? []) ?> รายการ)</span>
                </h5>
                <div class="no-print">
                    <button onclick="window.print()" class="btn btn-dark btn-sm fw-bold">
                        <i class="fa fa-print"></i> พิมพ์ / บันทึก PDF
                    </button>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-striped table-hover mb-0 align-middle text-center">
                        <thead class="table-dark">
                            <tr>
                                <?php foreach (($reportDataset['headers'] ?? []) as $th): ?>
                                    <th><?= htmlspecialchars((string)$th, ENT_QUOTES, 'UTF-8') ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($reportDataset['rows'])): ?>
                                <tr>
                                    <td colspan="<?= max(1, count($reportDataset['headers'] ?? [])) ?>" class="py-4 text-muted">ไม่พบข้อมูลตามเงื่อนไขที่เลือก</td>
                                </tr>
                            <?php else: foreach ($reportDataset['rows'] as $row): ?>
                                <tr>
                                    <?php foreach ($row as $cell): ?>
                                        <td><?= htmlspecialchars((string)$cell, ENT_QUOTES, 'UTF-8') ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- 9. ตั้งค่าระบบกลาง & กฎ GPS + Google Drive API -->
    <div class="tab-pane fade <?= $activeTab === 'settings-panel' ? 'show active' : '' ?>" id="settings-panel">
        <form method="POST" id="centralizedSettingsForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <div class="row g-4">
                <div class="col-lg-3">
                    <div class="card border-0 p-3 sticky-top" style="top: 1rem;">
                        <div class="fw-bold mb-2 text-dark"><i class="fa fa-sliders me-1"></i> หมวดหมู่การตั้งค่า</div>
                        <input type="text" id="settingsSearchInput" class="form-control form-control-sm mb-3" placeholder="ค้นหาหัวข้อการตั้งค่า...">
                        <div class="list-group list-group-flush settings-nav" id="settingsCategoryList">
                            <a href="#sec-org" class="list-group-item list-group-item-action active" data-sec="sec-org">1. องค์กรและเวลาทำงาน</a>
                            <a href="#sec-timeclock" class="list-group-item list-group-item-action" data-sec="sec-timeclock">2. ช่องทางการลงเวลา</a>
                            <a href="#sec-gps" class="list-group-item list-group-item-action" data-sec="sec-gps">3. GPS, รัศมี &amp; Anti Fake GPS</a>
                            <a href="#sec-line" class="list-group-item list-group-item-action" data-sec="sec-line">4. LINE Integration</a>
                            <a href="#sec-gdrive" class="list-group-item list-group-item-action" data-sec="sec-gdrive">5. Google Drive API Export</a>
                            <a href="#sec-audit" class="list-group-item list-group-item-action" data-sec="sec-audit">6. ประวัติการแก้ไขตั้งค่า</a>
                        </div>
                    </div>
                </div>

                <div class="col-lg-9">
                    <div class="card border-0 p-4 mb-4 setting-section" id="sec-org">
                        <h5 class="fw-bold mb-3"><i class="fa fa-building text-primary me-2"></i> 1. ตั้งค่าองค์กรและเวลาทำงานมาตรฐาน</h5>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-bold">ชื่อองค์กร / บริษัท</label>
                                <input type="text" name="settings[company_name]" class="form-control" value="<?= htmlspecialchars($settings_data['company_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-bold">เวลาเริ่มงานมาตรฐาน</label>
                                <input type="time" name="settings[work_start_time]" class="form-control" value="<?= htmlspecialchars(substr((string)($settings_data['work_start_time'] ?? ''), 0, 5), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-bold">เวลาเลิกงานมาตรฐาน</label>
                                <input type="time" name="settings[work_end_time]" class="form-control" value="<?= htmlspecialchars(substr((string)($settings_data['work_end_time'] ?? ''), 0, 5), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        </div>
                    </div>

                    <div class="card border-0 p-4 mb-4 setting-section" id="sec-timeclock">
                        <h5 class="fw-bold mb-2"><i class="fa fa-mobile-screen-button text-success me-2"></i> 2. นโยบายช่องทางการลงเวลา (Timeclock Channel Policy)</h5>
                        <div class="row g-3 mt-1">
                            <div class="col-md-6">
                                <div class="p-3 rounded border bg-light h-100">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="settings[require_line_app_timeclock]" value="1" id="requireLineAppSwitch" <?= $reqLineApp ? 'checked' : '' ?>>
                                        <label class="form-check-label fw-bold text-danger" for="requireLineAppSwitch">🔒 บังคับลงเวลาเฉพาะในแอป LINE / LIFF</label>
                                    </div>
                                    <div class="form-text mt-2">บล็อกการลงเวลาจากเบราว์เซอร์ทั่วไป และกำหนดให้เปิดผ่านแอป LINE / LIFF เท่านั้น</div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="p-3 rounded border bg-light h-100">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="settings[allow_browser_timeclock]" value="1" id="allowBrowserSwitch" <?= $allowBrowserTc ? 'checked' : '' ?> <?= $reqLineApp ? 'disabled' : '' ?>>
                                        <label class="form-check-label fw-bold" for="allowBrowserSwitch">🌐 อนุญาตให้ลงเวลาผ่านเบราว์เซอร์ทั่วไปได้</label>
                                    </div>
                                    <div class="form-text mt-2">
                                        จำกัดจำนวนครั้งบันทึกเวลาต่อวัน:
                                        <input type="number" name="settings[max_daily_timeclock_logs]" class="form-control form-control-sm d-inline-block w-auto ms-1" min="1" max="50" value="<?= htmlspecialchars($settings_data['max_daily_timeclock_logs'] ?? '8', ENT_QUOTES, 'UTF-8') ?>"> ครั้ง/วัน
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card border-0 p-4 mb-4 setting-section" id="sec-gps">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h5 class="fw-bold mb-0"><i class="fa fa-location-crosshairs text-danger me-2"></i> 3. การตั้งค่า GPS, รัศมี Geofence และ Anti Fake GPS</h5>
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="document.getElementById('location-tab').click();">
                                <i class="fa fa-map-marker-alt me-1"></i> จัดการพิกัดรายสาขา
                            </button>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="form-check form-switch mt-2">
                                    <input class="form-check-input" type="checkbox" name="settings[enforce_gps]" value="1" id="gpsSwitch" <?= (($settings_data['enforce_gps'] ?? '1') === '1') ? 'checked' : '' ?>>
                                    <label class="form-check-label fw-bold" for="gpsSwitch">บังคับตรวจสอบพิกัด GPS ก่อนลงเวลา</label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch mt-2">
                                    <input class="form-check-input" type="checkbox" name="settings[anti_fake_gps_enabled]" value="1" id="antiFakeGpsSwitch" <?= (($settings_data['anti_fake_gps_enabled'] ?? '1') === '1') ? 'checked' : '' ?>>
                                    <label class="form-check-label fw-bold text-primary" for="antiFakeGpsSwitch">เปิดระบบตรวจจับความผิดปกติของพิกัด (Anti Fake GPS)</label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-bold">รัศมีทำการ GPS มาตรฐาน (เมตร)</label>
                                <input type="number" name="settings[gps_radius_meters]" class="form-control" min="10" max="100000" value="<?= htmlspecialchars($settings_data['gps_radius_meters'] ?? '100', ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-bold">ค่าความคลาดเคลื่อน GPS สูงสุด (เมตร)</label>
                                <input type="number" name="settings[gps_max_accuracy_meters]" class="form-control" min="5" max="5000" value="<?= htmlspecialchars($settings_data['gps_max_accuracy_meters'] ?? '100', ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-bold">ความเร็วเดินทางสูงสุด (กม./ชม.)</label>
                                <input type="number" name="settings[max_travel_speed_kmh]" class="form-control" min="10" max="1000" value="<?= htmlspecialchars($settings_data['max_travel_speed_kmh'] ?? '140', ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">พิกัดสำรองกลาง — Latitude</label>
                                <input type="text" name="settings[gps_lat]" class="form-control" value="<?= htmlspecialchars($settings_data['gps_lat'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="เช่น 13.7563">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">พิกัดสำรองกลาง — Longitude</label>
                                <input type="text" name="settings[gps_lng]" class="form-control" value="<?= htmlspecialchars($settings_data['gps_lng'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="เช่น 100.5018">
                            </div>
                        </div>
                    </div>

                    <div class="card border-0 p-4 mb-4 setting-section" id="sec-line">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="fw-bold mb-0"><i class="fa-brands fa-line text-success me-2"></i> 4. การตั้งค่า LINE Integration (ปกปิดค่าลับ)</h5>
                            <span class="badge bg-<?= ($hasLineToken && $hasLineSecret) ? 'success' : 'warning text-dark' ?>">
                                <?= ($hasLineToken && $hasLineSecret) ? '● เชื่อมต่อ Credentials แล้ว' : '● ตรวจสอบ Credentials' ?>
                            </span>
                        </div>
                        <p class="text-muted small mb-3">หากต้องการคงค่าเดิมให้ <strong>เว้นว่างช่อง Token / Secret</strong> ไว้แล้วกดบันทึก</p>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-bold">LINE LIFF ID</label>
                                <input type="text" name="settings[line_liff_id]" class="form-control" value="<?= htmlspecialchars($settings_data['line_liff_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="ระบุ LIFF ID (ถ้ามี)">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">อายุโทเคนเข้าสู่ระบบ (นาที)</label>
                                <input type="number" name="settings[token_ttl_minutes]" class="form-control" min="1" max="1440" value="<?= htmlspecialchars($settings_data['token_ttl_minutes'] ?? '15', ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">LINE Channel Access Token</label>
                                <input type="password" name="settings[line_access_token]" class="form-control" value="" placeholder="เว้นว่างไว้หากต้องการใช้ค่าเดิม" autocomplete="new-password">
                                <div class="form-text">ค่าปัจจุบัน: <span class="badge bg-light text-dark border secret-badge"><?= htmlspecialchars(maskSecretValue($settings_data['line_access_token'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">LINE Channel Secret</label>
                                <input type="password" name="settings[line_channel_secret]" class="form-control" value="" placeholder="เว้นว่างไว้หากต้องการใช้ค่าเดิม" autocomplete="new-password">
                                <div class="form-text">ค่าปัจจุบัน: <span class="badge bg-light text-dark border secret-badge"><?= htmlspecialchars(maskSecretValue($settings_data['line_channel_secret'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></div>
                            </div>
                        </div>
                    </div>

                    <div class="card border-0 p-4 mb-4 setting-section" id="sec-gdrive">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="fw-bold mb-0"><i class="fa-brands fa-google-drive text-primary me-2"></i> 5. เชื่อมต่อ Google Drive API (ส่งออกรายงานอัตโนมัติ)</h5>
                            <span class="badge bg-<?= $hasGoogleDriveSa ? 'success' : 'secondary' ?>">
                                <?= $hasGoogleDriveSa ? '● เชื่อมต่อแล้ว' : '● ยังไม่ได้ตั้งค่า' ?>
                            </span>
                        </div>
                        <p class="text-muted small mb-3">วางเนื้อหาไฟล์ JSON ของ <strong>Google Cloud Service Account</strong> และแชร์โฟลเดอร์ปลายทางใน Google Drive ให้กับอีเมล Service Account (สิทธิ์ Editor)</p>
                        <div class="row g-3">
                            <div class="col-md-12">
                                <label class="form-label fw-bold">Google Drive Folder ID (รหัสโฟลเดอร์ปลายทาง)</label>
                                <input type="text" name="settings[google_drive_folder_id]" class="form-control" value="<?= htmlspecialchars($settings_data['google_drive_folder_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="เช่น 1A2B3C4D5E6F7G8H9I0J">
                            </div>
                            <div class="col-md-12">
                                <label class="form-label fw-bold">Google Service Account JSON (Key File)</label>
                                <textarea name="settings[google_drive_service_account_json]" class="form-control font-monospace small" rows="3" placeholder='{"type": "service_account", "project_id": "...", "private_key": "...", "client_email": "..."} (เว้นว่างไว้หากต้องการใช้ค่าเดิม)'></textarea>
                                <div class="form-text">
                                    <?php if ($hasGoogleDriveSa): ?>
                                        สถานะปัจจุบัน: <span class="badge bg-success-subtle text-success border">บันทึก Service Account ไว้แล้ว (<?= htmlspecialchars($googleSaEmail, ENT_QUOTES, 'UTF-8') ?>)</span>
                                    <?php else: ?>
                                        สถานะปัจจุบัน: <span class="badge bg-light text-dark border">ยังไม่ได้ตั้งค่า</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="text-end mb-4">
                        <button type="submit" name="save_settings" class="btn btn-success px-5 py-2 fw-bold shadow-sm">
                            <i class="fa fa-save me-1"></i> บันทึกการตั้งค่าระบบทั้งหมด
                        </button>
                    </div>

                    <div class="card border-0 p-4 setting-section" id="sec-audit">
                        <h5 class="fw-bold mb-3"><i class="fa fa-clock-rotate-left text-secondary me-2"></i> 6. ประวัติการแก้ไขการตั้งค่าล่าสุด (Settings Audit History)</h5>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr><th>วัน-เวลา</th><th>ผู้แก้ไข</th><th>หัวข้อตั้งค่า</th><th>ค่าเดิม</th><th>ค่าใหม่</th></tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($settings_audit_logs)): ?>
                                        <tr><td colspan="5" class="text-center py-3 text-muted">ยังไม่มีประวัติการแก้ไขการตั้งค่า</td></tr>
                                    <?php else: foreach ($settings_audit_logs as $log): ?>
                                        <tr>
                                            <td class="text-nowrap small"><?= htmlspecialchars((string)($log['changed_at'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                            <td class="small"><?= htmlspecialchars((string)($log['changed_by_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                            <td><code class="small"><?= htmlspecialchars((string)($log['setting_key'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></code></td>
                                            <td class="small text-muted"><?= htmlspecialchars((string)($log['old_value'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                            <td class="small fw-semibold text-primary"><?= htmlspecialchars((string)($log['new_value'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>
    <?php endif; ?>

</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin="anonymous"></script>
<script>
let pickerMap = null;
let pickerMarker = null;
let pickerCircle = null;

function initBranchPickerMap() {
    const mapContainer = document.getElementById('branchPickerMap');
    if (!mapContainer || typeof L === 'undefined') return;
    if (pickerMap !== null) {
        setTimeout(() => pickerMap.invalidateSize(), 150);
        return;
    }
    const latVal = parseFloat(document.getElementById('addBranchLat')?.value) || 13.7563;
    const lngVal = parseFloat(document.getElementById('addBranchLng')?.value) || 100.5018;
    const radVal = parseInt(document.getElementById('addBranchRadius')?.value, 10) || 100;

    pickerMap = L.map('branchPickerMap').setView([latVal, lngVal], 15);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; OpenStreetMap' }).addTo(pickerMap);
    pickerMarker = L.marker([latVal, lngVal], { draggable: true }).addTo(pickerMap);
    pickerCircle = L.circle([latVal, lngVal], { color: '#0d6efd', fillColor: '#0d6efd', fillOpacity: 0.18, radius: radVal }).addTo(pickerMap);

    pickerMap.on('click', function(e) {
        const latEl = document.getElementById('addBranchLat');
        const lngEl = document.getElementById('addBranchLng');
        if (latEl) latEl.value = e.latlng.lat.toFixed(7);
        if (lngEl) lngEl.value = e.latlng.lng.toFixed(7);
        focusPickerOn(e.latlng.lat, e.latlng.lng, radVal);
    });
    pickerMarker.on('dragend', function() {
        const pos = pickerMarker.getLatLng();
        const latEl = document.getElementById('addBranchLat');
        const lngEl = document.getElementById('addBranchLng');
        if (latEl) latEl.value = pos.lat.toFixed(7);
        if (lngEl) lngEl.value = pos.lng.toFixed(7);
        focusPickerOn(pos.lat, pos.lng, radVal);
    });
}

function focusPickerOn(lat, lng, radiusMeters = null) {
    initBranchPickerMap();
    if (!pickerMap || !pickerMarker || !pickerCircle) return;
    const fLat = parseFloat(lat);
    const fLng = parseFloat(lng);
    if (isNaN(fLat) || isNaN(fLng)) return;
    const rad = radiusMeters !== null ? parseInt(radiusMeters, 10) : (parseInt(document.getElementById('addBranchRadius')?.value, 10) || 100);
    pickerMarker.setLatLng([fLat, fLng]);
    pickerCircle.setLatLng([fLat, fLng]);
    pickerCircle.setRadius(Math.max(10, rad));
    pickerMap.setView([fLat, fLng], 16);
    setTimeout(() => pickerMap.invalidateSize(), 150);
}

function syncPickerFromInputs() {
    const lat = parseFloat(document.getElementById('addBranchLat')?.value);
    const lng = parseFloat(document.getElementById('addBranchLng')?.value);
    const rad = parseInt(document.getElementById('addBranchRadius')?.value, 10) || 100;
    if (!isNaN(lat) && !isNaN(lng)) focusPickerOn(lat, lng, rad);
}

function parseMapsUrlToInputs(rawText, latInputId, lngInputId, statusId, syncPicker = false) {
    const text = (rawText || '').trim();
    const statusEl = document.getElementById(statusId);
    if (!text) return;
    let lat = null, lng = null;
    const plainMatch = text.match(/^(-?\d+\.\d+)\s*,\s*(-?\d+\.\d+)$/);
    const pinMatch   = text.match(/!3d(-?\d+\.\d+)!4d(-?\d+\.\d+)/);
    const atMatch    = text.match(/@(-?\d+\.\d+),(-?\d+\.\d+)/);
    const queryMatch = text.match(/[?&](?:q|ll)=(-?\d+\.\d+),(-?\d+\.\d+)/);
    if (plainMatch) { lat = plainMatch[1]; lng = plainMatch[2]; }
    else if (pinMatch) { lat = pinMatch[1]; lng = pinMatch[2]; }
    else if (atMatch) { lat = atMatch[1]; lng = atMatch[2]; }
    else if (queryMatch) { lat = queryMatch[1]; lng = queryMatch[2]; }
    if (lat && lng) {
        const latEl = document.getElementById(latInputId);
        const lngEl = document.getElementById(lngInputId);
        if (latEl) latEl.value = parseFloat(lat).toFixed(7);
        if (lngEl) lngEl.value = parseFloat(lng).toFixed(7);
        if (statusEl) {
            statusEl.className = 'text-success fw-semibold';
            statusEl.textContent = `ดึงพิกัดจาก Google Maps สำเร็จ: ${parseFloat(lat).toFixed(6)}, ${parseFloat(lng).toFixed(6)}`;
        }
        if (syncPicker) focusPickerOn(parseFloat(lat), parseFloat(lng));
    } else if (text.includes('maps.app.goo.gl') || text.includes('goo.gl/maps')) {
        if (statusEl) {
            statusEl.className = 'text-warning fw-semibold';
            statusEl.textContent = 'เป็นลิงก์ย่อ กรุณาเปิดลิงก์ในเบราว์เซอร์แล้วคัดลอก URL เต็ม หรือคัดลอกตัวเลขพิกัด lat, lng มาวาง';
        }
    }
}

function detectCurrentGps(latInputId, lngInputId, statusId, syncPicker = false) {
    const latEl = document.getElementById(latInputId);
    const lngEl = document.getElementById(lngInputId);
    const statusEl = document.getElementById(statusId);
    if (!navigator.geolocation) {
        if (statusEl) statusEl.textContent = 'เบราว์เซอร์นี้ไม่รองรับการดึงพิกัด GPS';
        return;
    }
    if (statusEl) { statusEl.className = 'text-muted'; statusEl.textContent = 'กำลังค้นหาตำแหน่ง GPS ปัจจุบัน...'; }
    navigator.geolocation.getCurrentPosition(
        function(pos) {
            const fLat = pos.coords.latitude.toFixed(7);
            const fLng = pos.coords.longitude.toFixed(7);
            if (latEl) latEl.value = fLat;
            if (lngEl) lngEl.value = fLng;
            if (statusEl) {
                statusEl.className = 'text-success fw-semibold';
                statusEl.textContent = `ดึงพิกัดสำเร็จ (ความคลาดเคลื่อนประมาณ ${Math.round(pos.coords.accuracy)} เมตร)`;
            }
            if (syncPicker) focusPickerOn(parseFloat(fLat), parseFloat(fLng));
        },
        function(err) {
            if (statusEl) {
                statusEl.className = 'text-danger';
                statusEl.textContent = 'ไม่สามารถดึงพิกัดได้: ' + err.message + ' (กรุณาเปิด Location / GPS)';
            }
        },
        { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 }
    );
}

function addEmpCaseRule(empId) {
    const box = document.getElementById('caseRulesBox' + empId);
    if (!box) return;
    const idx = box.querySelectorAll('.case-rule-item').length + Math.floor(Math.random() * 1000);
    const row = document.createElement('div');
    row.className = 'row g-2 align-items-center mb-1 case-rule-item';
    row.innerHTML = `
        <div class="col-12 col-md-3">
            <select name="case_rules[${idx}][rule_code]" class="form-select form-select-sm">
                <option value="">-- เงื่อนไขรายเคส --</option>
                <option value="grace_minutes_override">อนุโลมสายพิเศษ (นาที)</option>
                <option value="dedup_minutes_override">กันสแกนซ้ำ (นาที)</option>
                <option value="gps_strict_scheduled_branch">ตรวจ GPS เฉพาะสาขาลงกะ (1/0)</option>
                <option value="attendance_source_priority">ลำดับเวลา (scanner_first/online_first)</option>
                <option value="custom_case_note">หมายเหตุพิเศษ</option>
            </select>
        </div>
        <div class="col-6 col-md-2"><input type="text" name="case_rules[${idx}][rule_value]" class="form-control form-control-sm" placeholder="ค่า"></div>
        <div class="col-6 col-md-2"><input type="date" name="case_rules[${idx}][effective_from]" class="form-control form-control-sm"></div>
        <div class="col-6 col-md-2"><input type="date" name="case_rules[${idx}][effective_to]" class="form-control form-control-sm"></div>
        <div class="col-6 col-md-2"><input type="text" name="case_rules[${idx}][remark]" class="form-control form-control-sm" placeholder="หมายเหตุ"></div>
        <div class="col-12 col-md-1 d-flex align-items-center justify-content-end gap-2">
            <input type="checkbox" class="form-check-input mt-0" name="case_rules[${idx}][is_active]" value="1" checked>
            <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="removeEmpCaseRule(this)">&times;</button>
        </div>
    `;
    box.appendChild(row);
}

function removeEmpCaseRule(btn) {
    const row = btn.closest('.case-rule-item');
    const box = row ? row.parentElement : null;
    if (!row || !box) return;
    if (box.querySelectorAll('.case-rule-item').length > 1) {
        row.remove();
    } else {
        row.querySelectorAll('input, select').forEach(el => {
            if (el.type === 'checkbox') el.checked = true;
            else el.value = '';
        });
    }
}

document.addEventListener('DOMContentLoaded', function() {
    initBranchPickerMap();
    const locTabBtn = document.getElementById('location-tab');
    if (locTabBtn) locTabBtn.addEventListener('shown.bs.tab', () => initBranchPickerMap());

    const searchInput = document.getElementById('searchEmpInput');
    const filterDept = document.getElementById('filterDeptSelect');
    const empItems = document.querySelectorAll('.emp-item');
    const empCountBadge = document.getElementById('empCountBadge');
    function filterEmployees() {
        if (!searchInput || !filterDept) return;
        const query = searchInput.value.toLowerCase().trim();
        const selectedDept = filterDept.value.toLowerCase().trim();
        let visibleCount = 0;
        empItems.forEach(item => {
            const matchesSearch = item.textContent.toLowerCase().includes(query);
            const matchesDept = selectedDept === '' || (item.getAttribute('data-dept') || '').toLowerCase() === selectedDept;
            if (matchesSearch && matchesDept) { item.style.display = ''; visibleCount++; }
            else { item.style.display = 'none'; }
        });
        if (empCountBadge) empCountBadge.textContent = `แสดง ${visibleCount} / ${empItems.length} คน`;
    }
    if (searchInput) searchInput.addEventListener('input', filterEmployees);
    if (filterDept) filterDept.addEventListener('change', filterEmployees);

    const reqLineSwitch = document.getElementById('requireLineAppSwitch');
    const allowBrowserSwitch = document.getElementById('allowBrowserSwitch');
    function syncChannelSwitches() {
        if (!reqLineSwitch || !allowBrowserSwitch) return;
        if (reqLineSwitch.checked) { allowBrowserSwitch.checked = false; allowBrowserSwitch.disabled = true; }
        else { allowBrowserSwitch.disabled = false; }
    }
    if (reqLineSwitch && allowBrowserSwitch) {
        syncChannelSwitches();
        reqLineSwitch.addEventListener('change', syncChannelSwitches);
    }

    const settingsSearch = document.getElementById('settingsSearchInput');
    const settingSections = document.querySelectorAll('.setting-section');
    if (settingsSearch) {
        settingsSearch.addEventListener('input', function() {
            const q = this.value.toLowerCase().trim();
            settingSections.forEach(sec => {
                sec.style.display = (q === '' || sec.textContent.toLowerCase().includes(q)) ? '' : 'none';
            });
        });
    }

    const catLinks = document.querySelectorAll('#settingsCategoryList .list-group-item');
    catLinks.forEach(link => {
        link.addEventListener('click', function() {
            catLinks.forEach(l => l.classList.remove('active'));
            this.classList.add('active');
        });
    });
});
</script>
</body>
</html>