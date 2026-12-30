<?php
declare(strict_types=1);
if (!function_exists('hrEditHasCol')) {
    function hrEditHasCol(PDO $pdo, string $table, string $col): bool {
        static $cache = [];
        $key = $table . '.' . $col;
        if (array_key_exists($key, $cache)) return $cache[$key];
        $st = $pdo->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = :t AND column_name = :c LIMIT 1");
        $st->execute([':t' => $table, ':c' => $col]);
        return $cache[$key] = (bool)$st->fetchColumn();
    }
}

// admin/edit_employee.php
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth_check.php';

function normalizeEmpRole(string $role): string {
    $r = strtolower(trim($role));
    $map = [
        'admin'          => 'admin',
        'superadmin'     => 'admin',
        'super_admin'    => 'admin',
        'hr'             => 'hr',
        'hr_admin'       => 'hr',
        'manager'        => 'manager',
        'branch_manager' => 'manager',
        'supervisor'     => 'manager',
        'staff'          => 'manager',
        'employee'       => 'employee',
        'technician'     => 'technician',
        'tech'           => 'technician',
        'maintenance_tech' => 'technician',
    ];
    return $map[$r] ?? 'employee';
}

if (!function_exists('dbTableExists')) {
function dbTableExists(PDO $pdo, string $tableName): bool {
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = :t LIMIT 1");
        $stmt->execute([':t' => $tableName]);
        return (bool)$stmt->fetchColumn();
            } catch (Throwable $e) {
        return false;
    }
}
}


if (!function_exists('dbGetColumns')) {
function dbGetColumns(PDO $pdo, string $tableName): array {
    try {
        $stmt = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = :t");
        $stmt->execute([':t' => $tableName]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        return [];
    }
}
}


$actor = $currentAuthUser ?? (function_exists('getCurrentUser') ? getCurrentUser($pdo) : null);
$actorRole = normalizeEmpRole((string)($actor['role'] ?? $_SESSION['role'] ?? 'employee'));
if (!in_array($actorRole, ['admin', 'hr', 'manager', 'super_admin'], true)) {
    http_response_code(403);
    exit('คุณไม่มีสิทธิ์เข้าถึงหน้าแก้ไขข้อมูลพนักงาน');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf_token'];

$empId = trim((string)($_GET['id'] ?? $_POST['id'] ?? ''));
if ($empId === '' || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $empId)) {
    http_response_code(400);
    exit('ไม่พบรหัสพนักงาน');
}

$stmt = $pdo->prepare("SELECT * FROM employees WHERE id = :id AND organization_id = :oid LIMIT 1");
$stmt->execute([':id' => $empId, ':oid' => $orgId]);
$employee = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$employee) {
    http_response_code(404);
    exit('ไม่พบข้อมูลพนักงานในระบบ');
}

$isAdminOrHr = in_array($actorRole, ['admin', 'hr', 'super_admin'], true);
if (!$isAdminOrHr) {
    $actorBranch = trim((string)($actor['branch'] ?? $_SESSION['branch'] ?? ''));
    $empBranch   = trim((string)($employee['branch'] ?? ''));
    if ($actorBranch !== '' && $empBranch !== '' && $actorBranch !== $empBranch) {
        http_response_code(403);
        exit('คุณไม่มีสิทธิ์แก้ไขข้อมูลพนักงานต่างสาขา');
    }
}

$quotaTable = dbTableExists($pdo, 'employee_leave_quotas') ? 'employee_leave_quotas' : (dbTableExists($pdo, 'leave_quotas') ? 'leave_quotas' : '');
$quotaCols  = $quotaTable !== '' ? dbGetColumns($pdo, $quotaTable) : [];
$quotaCol   = in_array('quota_days', $quotaCols, true) ? 'quota_days' : (in_array('days', $quotaCols, true) ? 'days' : 'quota_days');

$hasCaseRulesTable = dbTableExists($pdo, 'employee_case_rules');
$ruleCols = $hasCaseRulesTable ? dbGetColumns($pdo, 'employee_case_rules') : [];

$flashSuccess = '';
$flashError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $postedCsrf)) {
        $flashError = 'โทเคนความปลอดภัยไม่ถูกต้อง กรุณารีเฟรชหน้าแล้วลองใหม่';
    } else {
        $fullName        = trim((string)($_POST['full_name'] ?? ''));
        $employeeCode    = trim((string)($_POST['employee_code'] ?? ''));
        $jobTitle        = trim((string)($_POST['job_title'] ?? ''));
        $department      = trim((string)($_POST['department'] ?? ''));
        $defaultBranchId = trim((string)($_POST['default_branch_id'] ?? '')); $defaultBranchId = $defaultBranchId !== '' ? $defaultBranchId : null;
        $shiftId         = trim((string)($_POST['shift_id'] ?? '')); $shiftId = $shiftId !== '' ? $shiftId : null;
        $status          = trim((string)($_POST['status'] ?? 'Approved'));
        $enforceGps      = isset($_POST['enforce_gps']) ? 1 : 0;
        $allowMultiBr    = isset($_POST['allow_multi_branch']) ? 1 : 0;
        $newRole         = $isAdminOrHr
            ? normalizeEmpRole((string)($_POST['role'] ?? $employee['role'] ?? 'employee'))
            : normalizeEmpRole((string)($employee['role'] ?? 'employee'));

        $branchName = '';
        if ($defaultBranchId !== null && dbTableExists($pdo, 'branches')) {
            $bStmt = $pdo->prepare("SELECT branch_name FROM branches WHERE id = :bid LIMIT 1");
            $bStmt->execute([':bid' => $defaultBranchId]);
            $branchName = (string)($bStmt->fetchColumn() ?: '');
        }

        if ($fullName === '') {
            $flashError = 'กรุณาระบุชื่อ-นามสกุลพนักงาน';
        } else {
            try {
                $pdo->beginTransaction();

                $empCols = dbGetColumns($pdo, 'employees');
                $updateSets = ["full_name = :full_name", "status = :status"];
                $params = [
                    ':full_name' => $fullName,
                    ':status'    => $status,
                    ':id'        => $empId,
                ];

                if (in_array('employee_code', $empCols, true)) {
                    $updateSets[] = "employee_code = :employee_code";
                    $params[':employee_code'] = ($employeeCode !== '' ? $employeeCode : null);
                }
                if (in_array('job_title', $empCols, true)) {
                    $updateSets[] = "job_title = :job_title";
                    $params[':job_title'] = ($jobTitle !== '' ? $jobTitle : null);
                }
                if (in_array('department', $empCols, true)) {
                    $updateSets[] = "department = :department";
                    $params[':department'] = $department;
                }
                if (in_array('default_branch_id', $empCols, true)) {
                    $updateSets[] = "default_branch_id = :default_branch_id";
                    $params[':default_branch_id'] = $defaultBranchId;
                }
                if (in_array('branch', $empCols, true)) {
                    $updateSets[] = "branch = :branch";
                    $params[':branch'] = $branchName;
                }
                if (in_array('shift_id', $empCols, true)) {
                    $updateSets[] = "shift_id = :shift_id";
                    $params[':shift_id'] = $shiftId;
                }
                if (in_array('enforce_gps', $empCols, true)) {
                    $updateSets[] = "enforce_gps = :enforce_gps";
                    $params[':enforce_gps'] = $enforceGps;
                }
                if (in_array('allow_multi_branch', $empCols, true)) {
                    $updateSets[] = "allow_multi_branch = :allow_multi_branch";
                    $params[':allow_multi_branch'] = $allowMultiBr;
                }
                if (in_array('role', $empCols, true) && $isAdminOrHr) {
                    $updateSets[] = '"role" = :role';
                    $params[':role'] = $newRole;
                }

                $pdo->prepare("UPDATE employees SET " . implode(', ', $updateSets) . " WHERE id = :id AND organization_id = :oid")->execute($params);

                if (dbTableExists($pdo, 'employee_allowed_branches')) {
                    if (hrEditHasCol($pdo, 'employee_allowed_branches', 'organization_id') && (string)($orgId ?? ($organizationId ?? ($employee['organization_id'] ?? ($actor['organization_id'] ?? '')))) !== '') {
    $stDelAb = $pdo->prepare("DELETE FROM employee_allowed_branches WHERE employee_id = :eid AND organization_id = :oid");
    $stDelAb->execute([':eid' => $empId, ':oid' => (string)($orgId ?? ($organizationId ?? ($employee['organization_id'] ?? ($actor['organization_id'] ?? ''))))]);
} else {
    $pdo->prepare("DELETE FROM employee_allowed_branches WHERE employee_id = :eid")->execute([':eid' => $empId]);
}
                    if (!empty($_POST['allowed_branch_ids']) && is_array($_POST['allowed_branch_ids'])) {
                        $abOrgId      = trim((string)($orgId ?? ($organizationId ?? ($employee['organization_id'] ?? ($actor['organization_id'] ?? '')))));
                        $abHasOrg     = hrEditHasCol($pdo, 'employee_allowed_branches', 'organization_id') && $abOrgId !== '';
                        $abHasPrimary = hrEditHasCol($pdo, 'employee_allowed_branches', 'is_primary');
                        $abCols = ['employee_id', 'branch_id'];
                        $abVals = [':eid', ':bid'];
                        if ($abHasOrg)     { $abCols[] = 'organization_id'; $abVals[] = ':oid'; }
                        if ($abHasPrimary) { $abCols[] = 'is_primary';      $abVals[] = ':is_primary'; }
                        $insB = $pdo->prepare("INSERT INTO employee_allowed_branches (" . implode(', ', $abCols) . ") VALUES (" . implode(', ', $abVals) . ")");
                        $primaryBranchId = trim((string)($_POST['default_branch_id'] ?? ''));
                        $seenBids = [];
                        $firstFlag = true;
                        foreach ($_POST['allowed_branch_ids'] as $rawBid) {
                            $bid = trim((string)$rawBid);
                            if ($bid === '' || isset($seenBids[$bid])) { continue; }
                            $seenBids[$bid] = true;
                            $params = [':eid' => $empId, ':bid' => $bid];
                            if ($abHasOrg)     { $params[':oid'] = $abOrgId; }
                            if ($abHasPrimary) { $params[':is_primary'] = ($primaryBranchId !== '' ? ($bid === $primaryBranchId ? 1 : 0) : ($firstFlag ? 1 : 0)); }
                            $insB->execute($params);
                            $firstFlag = false;
                        }
                }

                if (dbTableExists($pdo, 'employee_allowed_shifts')) {
                    $pdo->prepare("DELETE FROM employee_allowed_shifts WHERE employee_id = :eid")->execute([':eid' => $empId]);
                    if (!empty($_POST['allowed_shift_ids']) && is_array($_POST['allowed_shift_ids'])) {
                        $insS = $pdo->prepare("INSERT INTO employee_allowed_shifts (employee_id, shift_id) VALUES (:eid, :sid)");
                        foreach (array_unique(array_map(static fn($v) => trim((string)$v), $_POST['allowed_shift_ids'])) as $sid) { if ($sid === '') { continue; }
                            if ($sid > 0) {
                                $insS->execute([':eid' => $empId, ':sid' => $sid]);
                            }
                        }
                    }
                }
                }

                if ($quotaTable !== '' && !empty($employee['line_user_id']) && isset($_POST['quotas']) && is_array($_POST['quotas'])) {
                    $uidCol = in_array('line_user_id', $quotaCols, true) ? 'line_user_id' : 'employee_id';
                    $uidVal = ($uidCol === 'employee_id') ? (string)$empId : (string)$employee['line_user_id'];
                    $ltCol  = in_array('leave_type', $quotaCols, true) ? 'leave_type' : 'type_name';

                    $pdo->prepare("DELETE FROM {$quotaTable} WHERE {$uidCol} = :uid")->execute([':uid' => $uidVal]);
                    $insQ = $pdo->prepare("INSERT INTO {$quotaTable} ({$uidCol}, {$ltCol}, {$quotaCol}) VALUES (:uid, :lt, :d)");
                    foreach ($_POST['quotas'] as $leaveType => $daysVal) {
                        $leaveType = trim((string)$leaveType);
                        if ($leaveType === '') {
                            continue;
                        }
                        $insQ->execute([
                            ':uid' => $uidVal,
                            ':lt'  => $leaveType,
                            ':d'   => max(0.0, (float)$daysVal),
                        ]);
                    }
                }

                if ($hasCaseRulesTable && in_array('employee_id', $ruleCols, true)) {
                    $pdo->prepare("DELETE FROM employee_case_rules WHERE employee_id = :eid")->execute([':eid' => $empId]);
                    $codes   = (array)($_POST['case_rules']['code'] ?? []);
                    $values  = (array)($_POST['case_rules']['value'] ?? []);
                    $remarks = (array)($_POST['case_rules']['remark'] ?? []);

                    $insCols = ['employee_id', 'rule_code', 'rule_value'];
                    $insVals = [':eid', ':code', ':val'];
                    $hasRm   = in_array('remark', $ruleCols, true);
                    $hasAct  = in_array('is_active', $ruleCols, true);
                    if ($hasRm)  { $insCols[] = 'remark';    $insVals[] = ':rem'; }
                    if ($hasAct) { $insCols[] = 'is_active'; $insVals[] = 'true'; }

                    $insRule = $pdo->prepare("INSERT INTO employee_case_rules (" . implode(', ', $insCols) . ") VALUES (" . implode(', ', $insVals) . ")");
                    foreach ($codes as $idx => $code) {
                        $code = trim((string)$code);
                        if ($code === '') {
                            continue;
                        }
                        $rParams = [
                            ':eid'  => $empId,
                            ':code' => $code,
                            ':val'  => trim((string)($values[$idx] ?? '1')),
                        ];
                        if ($hasRm) {
                            $rParams[':rem'] = trim((string)($remarks[$idx] ?? ''));
                        }
                        $insRule->execute($rParams);
                    }
                }

                $pdo->commit();

                // ซิงก์ Session ทันทีหากแก้ไขบัญชีของตัวเอง
                $sessionLineId = (string)($_SESSION['line_user_id'] ?? '');
                $sessionEmpId  = (int)($_SESSION['employee_id'] ?? $_SESSION['user_id'] ?? 0);
                if ($sessionEmpId === $empId || ($sessionLineId !== '' && $sessionLineId === (string)($employee['line_user_id'] ?? ''))) {
                    $_SESSION['role']      = $newRole;
                    $_SESSION['user_role'] = $newRole;
                    $_SESSION['branch']    = $branchName;
                }

                $flashSuccess = 'บันทึกข้อมูลพนักงานเรียบร้อยแล้ว';
                $stmt->execute([':id' => $empId, ':oid' => $orgId]);
                $employee = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $flashError = 'เกิดข้อผิดพลาดในการบันทึก: ' . $e->getMessage();
            }
        }
    }
}

$branches = dbTableExists($pdo, 'branches')
    ? (static function (PDO $pdo, string $oid): array { $st = $pdo->prepare('SELECT id, name FROM branches WHERE organization_id = :oid ORDER BY name ASC'); $st->execute([':oid' => $oid]); return $st->fetchAll(PDO::FETCH_ASSOC); })($pdo, (string)($orgId ?? ''))
    : [];

$shiftTable = dbTableExists($pdo, 'work_shifts') ? 'work_shifts' : (dbTableExists($pdo, 'shifts') ? 'shifts' : '');
$shifts = $shiftTable !== ''
    ? $pdo->query("SELECT id, COALESCE(name, shift_name) AS shift_name, COALESCE(start_time, work_start_time) AS work_start_time, COALESCE(end_time, work_end_time) AS work_end_time FROM {$shiftTable} ORDER BY 2 ASC")->fetchAll(PDO::FETCH_ASSOC)
    : [];

$allowedBranchIds = [];
if (dbTableExists($pdo, 'employee_allowed_branches')) {
    if (hrEditHasCol($pdo, 'employee_allowed_branches', 'organization_id') && (string)($orgId ?? ($organizationId ?? ($employee['organization_id'] ?? ($actor['organization_id'] ?? '')))) !== '') {
    $abStmt = $pdo->prepare("SELECT branch_id FROM employee_allowed_branches WHERE employee_id = :eid AND organization_id = :oid");
    $abStmt->execute([':eid' => $empId, ':oid' => (string)($orgId ?? ($organizationId ?? ($employee['organization_id'] ?? ($actor['organization_id'] ?? ''))))]);
} else {
    $abStmt = $pdo->prepare("SELECT branch_id FROM employee_allowed_branches WHERE employee_id = :eid");
    $abStmt->execute([':eid' => $empId]);
}
    $abStmt->execute([':eid' => $empId]);
    $allowedBranchIds = array_map('strval', $abStmt->fetchAll(PDO::FETCH_COLUMN));
}

$allowedShiftIds = [];
if (dbTableExists($pdo, 'employee_allowed_shifts')) {
    $asStmt = $pdo->prepare("SELECT shift_id FROM employee_allowed_shifts WHERE employee_id = :eid");
    $asStmt->execute([':eid' => $empId]);
    $allowedShiftIds = array_map('strval', $asStmt->fetchAll(PDO::FETCH_COLUMN));
}

$leaveTypes = dbTableExists($pdo, 'leave_types')
    ? $pdo->query("SELECT type_name, default_days FROM leave_types ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC)
    : [];
$quotasMap = [];
foreach ($leaveTypes as $lt) {
    $quotasMap[(string)$lt['type_name']] = (float)($lt['default_days'] ?? 0);
}
if ($quotaTable !== '' && !empty($employee['line_user_id'])) {
    $uidCol = in_array('line_user_id', $quotaCols, true) ? 'line_user_id' : 'employee_id';
    $uidVal = ($uidCol === 'employee_id') ? (string)$empId : (string)$employee['line_user_id'];
    $ltCol  = in_array('leave_type', $quotaCols, true) ? 'leave_type' : 'type_name';
    $qStmt  = $pdo->prepare("SELECT {$ltCol} AS lt_name, {$quotaCol} AS q_days FROM {$quotaTable} WHERE {$uidCol} = :uid");
    $qStmt->execute([':uid' => $uidVal]);
    foreach ($qStmt->fetchAll(PDO::FETCH_ASSOC) as $qr) {
        $quotasMap[(string)$qr['lt_name']] = (float)$qr['q_days'];
    }
}

$caseRules = [];
if ($hasCaseRulesTable && in_array('employee_id', $ruleCols, true)) {
    $rStmt = $pdo->prepare("SELECT * FROM employee_case_rules WHERE employee_id = :eid ORDER BY id ASC");
    $rStmt->execute([':eid' => $empId]);
    $caseRules = $rStmt->fetchAll(PDO::FETCH_ASSOC);
}

$sharedStyleRelPath = file_exists(__DIR__ . '/../assets/style.css') ? '../assets/style.css' : '../assets/style .css';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>แก้ไขข้อมูลพนักงาน</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="<?= $h($sharedStyleRelPath) ?>" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="fw-bold mb-0"><i class="fa-solid fa-user-pen me-2 text-primary"></i>แก้ไขข้อมูลพนักงาน</h5>
        <a href="index.php?tab=emp-manage-panel" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-arrow-left me-1"></i>กลับหน้ารายชื่อ</a>
    </div>

    <?php if ($flashSuccess !== ''): ?>
        <div class="alert alert-success"><?= $h($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
        <div class="alert alert-danger"><?= $h($flashError) ?></div>
    <?php endif; ?>

    <form method="post" class="card border-0 shadow-sm">
        <div class="card-body">
            <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
            <input type="hidden" name="id" value="<?= $h((string)$employee['id']) ?>">

            <h6 class="fw-bold text-primary border-bottom pb-2 mb-3">ข้อมูลทั่วไปและสังกัด</h6>
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <label class="form-label">รหัสพนักงาน</label>
                    <input type="text" name="employee_code" class="form-control" value="<?= $h($employee['employee_code'] ?? '') ?>">
                </div>
                <div class="col-md-8">
                    <label class="form-label">ชื่อ-นามสกุล <span class="text-danger">*</span></label>
                    <input type="text" name="full_name" class="form-control" required value="<?= $h($employee['full_name'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">ตำแหน่ง (Job Title)</label>
                    <input type="text" name="job_title" class="form-control" value="<?= $h($employee['job_title'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">แผนก</label>
                    <input type="text" name="department" class="form-control" value="<?= $h($employee['department'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">สถานะการทำงาน</label>
                    <select name="status" class="form-select">
                        <?php foreach (['Approved' => 'อนุมัติแล้ว (Approved)', 'Pending' => 'รออนุมัติ (Pending)', 'Inactive' => 'พ้นสภาพ/ระงับ (Inactive)'] as $k => $lbl): ?>
                            <option value="<?= $h($k) ?>" <?= (($employee['status'] ?? '') === $k) ? 'selected' : '' ?>><?= $h($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">สาขาหลัก (Default Branch)</label>
                    <select name="default_branch_id" class="form-select">
                        <option value="">-- ไม่ระบุสาขา --</option>
                        <?php foreach ($branches as $b): ?>
                            <option value="<?= $h((string)$b['id']) ?>" <?= ((string)($employee['default_branch_id'] ?? '') === (string)$b['id']) ? 'selected' : '' ?>>
                                <?= $h($b['name'] ?? $b['branch_name'] ?? '') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">กะการทำงานหลัก (Default Shift)</label>
                    <select name="shift_id" class="form-select">
                        <option value="">-- ใช้กะมาตรฐานสาขา --</option>
                        <?php foreach ($shifts as $s): ?>
                            <option value="<?= $h((string)$s['id']) ?>" <?= ((string)($employee['shift_id'] ?? '') === (string)$s['id']) ? 'selected' : '' ?>>
                                <?= $h($s['shift_name'] . ' (' . substr((string)$s['work_start_time'], 0, 5) . '-' . substr((string)$s['work_end_time'], 0, 5) . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($isAdminOrHr): ?>
                <div class="col-md-4">
                    <label class="form-label">สิทธิ์การใช้งานระบบ (Role)</label>
                    <select name="role" class="form-select">
                        <?php foreach (['employee' => 'Employee',
        'technician'     => 'technician',
        'tech'           => 'technician',
        'maintenance_tech' => 'technician', 'manager' => 'Branch Manager / Supervisor', 'hr' => 'Company / HR Admin', 'admin' => 'Super Admin'] as $rk => $rl): ?>
                            <option value="<?= $h($rk) ?>" <?= (normalizeEmpRole((string)($employee['role'] ?? 'employee')) === $rk) ? 'selected' : '' ?>><?= $h($rl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <div class="col-12">
                    <div class="d-flex flex-wrap gap-4 mt-1">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enforce_gps" value="1" id="egSwitch" <?= (int)($employee['enforce_gps'] ?? 1) === 1 ? 'checked' : '' ?>>
                            <label class="form-check-label fw-bold text-danger" for="egSwitch">บังคับตรวจสอบ GPS</label>
                        </div>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="allow_multi_branch" value="1" id="ambSwitch" <?= (int)($employee['allow_multi_branch'] ?? 0) === 1 ? 'checked' : '' ?>>
                            <label class="form-check-label fw-bold text-primary" for="ambSwitch">อนุญาตลงเวลาข้ามสาขา</label>
                        </div>
                    </div>
                </div>

                <div class="col-md-6">
                    <label class="form-label fw-bold small">สาขาที่ลงเวลาได้เพิ่มเติม</label>
                    <div class="border rounded p-2 bg-white" style="max-height: 150px; overflow-y: auto;">
                        <?php foreach ($branches as $b): $bid = trim((string)($b['id'] ?? '')); ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="allowed_branch_ids[]" value="<?= $bid ?>" id="ab_<?= $bid ?>" <?= in_array($bid, $allowedBranchIds, true) ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="ab_<?= $bid ?>"><?= $h($b['name'] ?? $b['branch_name'] ?? '') ?></label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="col-md-6">
                    <label class="form-label fw-bold small">กะเวลาทำงานที่เข้าได้หลายกะ</label>
                    <div class="border rounded p-2 bg-white" style="max-height: 150px; overflow-y: auto;">
                        <?php foreach ($shifts as $s): $sid = (string)$s['id']; ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="allowed_shift_ids[]" value="<?= $sid ?>" id="as_<?= $sid ?>" <?= in_array($sid, $allowedShiftIds, true) ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="as_<?= $sid ?>">
                                    <?= $h($s['shift_name'] . ' (' . substr((string)$s['work_start_time'], 0, 5) . '-' . substr((string)$s['work_end_time'], 0, 5) . ')') ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <?php if (!empty($quotasMap)): ?>
            <h6 class="fw-bold text-primary border-bottom pb-2 mb-3">โควตาวันลาประจำปี (วัน)</h6>
            <div class="row g-3 mb-4">
                <?php foreach ($quotasMap as $lt => $qDays): ?>
                    <div class="col-6 col-md-3">
                        <label class="form-label"><?= $h($lt) ?></label>
                        <input type="number" step="0.5" min="0" name="quotas[<?= $h($lt) ?>]" class="form-control" value="<?= $h((string)$qDays) ?>">
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if ($hasCaseRulesTable): ?>
            <h6 class="fw-bold text-primary border-bottom pb-2 mb-3 d-flex justify-content-between align-items-center">
                <span>เงื่อนไขเฉพาะบุคคล (Case Rules)</span>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="addRuleRow()"><i class="fa-solid fa-plus me-1"></i>เพิ่มเงื่อนไข</button>
            </h6>
            <div id="caseRulesContainer" class="mb-4">
                <?php if (empty($caseRules)): ?>
                    <div class="row g-2 mb-2 rule-row">
                        <div class="col-md-4"><input type="text" name="case_rules[code][]" class="form-control form-control-sm" placeholder="รหัสเงื่อนไข เช่น grace_minutes_override"></div>
                        <div class="col-md-3"><input type="text" name="case_rules[value][]" class="form-control form-control-sm" placeholder="ค่าเงื่อนไข เช่น 15"></div>
                        <div class="col-md-4"><input type="text" name="case_rules[remark][]" class="form-control form-control-sm" placeholder="หมายเหตุ"></div>
                        <div class="col-md-1"><button type="button" class="btn btn-sm btn-outline-danger w-100" onclick="this.closest('.rule-row').remove()"><i class="fa-solid fa-trash"></i></button></div>
                    </div>
                <?php else: ?>
                    <?php foreach ($caseRules as $cr): ?>
                        <div class="row g-2 mb-2 rule-row">
                            <div class="col-md-4"><input type="text" name="case_rules[code][]" class="form-control form-control-sm" value="<?= $h($cr['rule_code'] ?? '') ?>"></div>
                            <div class="col-md-3"><input type="text" name="case_rules[value][]" class="form-control form-control-sm" value="<?= $h($cr['rule_value'] ?? '') ?>"></div>
                            <div class="col-md-4"><input type="text" name="case_rules[remark][]" class="form-control form-control-sm" value="<?= $h($cr['remark'] ?? '') ?>"></div>
                            <div class="col-md-1"><button type="button" class="btn btn-sm btn-outline-danger w-100" onclick="this.closest('.rule-row').remove()"><i class="fa-solid fa-trash"></i></button></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <div class="text-end">
                <button type="submit" class="btn btn-primary px-4"><i class="fa-solid fa-floppy-disk me-1"></i>บันทึกการเปลี่ยนแปลง</button>
            </div>
        </div>
    </form>
</div>
<script>
function addRuleRow() {
    const container = document.getElementById('caseRulesContainer');
    const row = document.createElement('div');
    row.className = 'row g-2 mb-2 rule-row';
    row.innerHTML = 
        <div class="col-md-4"><input type="text" name="case_rules[code][]" class="form-control form-control-sm" placeholder="รหัสเงื่อนไข"></div>
        <div class="col-md-3"><input type="text" name="case_rules[value][]" class="form-control form-control-sm" placeholder="ค่าเงื่อนไข"></div>
        <div class="col-md-4"><input type="text" name="case_rules[remark][]" class="form-control form-control-sm" placeholder="หมายเหตุ"></div>
        <div class="col-md-1"><button type="button" class="btn btn-sm btn-outline-danger w-100" onclick="this.closest('.rule-row').remove()"><i class="fa-solid fa-trash"></i></button></div>
    ;
    container.appendChild(row);
}
</script>
</body>
</html>
