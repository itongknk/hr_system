<?php
declare(strict_types=1);
/* HR_OB_GUARD */
if (ob_get_level() === 0) { ob_start(); }
require_once __DIR__ . '/../includes/rbac_guard.php';
require_once __DIR__ . '/../includes/user_common.php';

if (ob_get_level() > 0) { ob_clean(); } header('Content-Type: application/json; charset=utf-8');

global $pdo;
if (!$pdo instanceof PDO) {
    if (function_exists('hrDb')) {
        $pdo = hrDb();
    } elseif (function_exists('getDB')) {
        $pdo = getDB();
    } elseif (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        $pdo = $GLOBALS['pdo'];
    } elseif (isset($GLOBALS['dbConn']) && $GLOBALS['dbConn'] instanceof PDO) {
        $pdo = $GLOBALS['dbConn'];
    }
}
if (!$pdo instanceof PDO) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ไม่สามารถนำเข้าข้อมูลพนักงานได้ กรุณาตรวจสอบรูปแบบไฟล์และลองใหม่'], JSON_UNESCAPED_UNICODE);
    exit;
} // ???????????????? DB ????????? includes/config.php ??????????
$actor = hrUserResolveActor($pdo);
if (!is_array($actor)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'กรุณาเข้าสู่ระบบก่อนใช้งาน'], JSON_UNESCAPED_UNICODE);
    exit;
}

$requestedOrg = trim((string)($_POST['organization_id'] ?? ''));
$targetOrgId  = ((string)($actor['role_code'] ?? '') === 'super_admin' && $requestedOrg !== '')
    ? $requestedOrg
    : trim((string)($actor['organization_id'] ?? ''));
/* ORG_QUOTA_GUARD_V1 */
if ($targetOrgId !== '') {
    $stOrgGuard = $pdo->prepare(
        'SELECT id, status, is_active, plan_code, max_employees, trial_ends_at, expires_at, subscription_expires_at
         FROM organizations WHERE id = :oid LIMIT 1'
    );
    $stOrgGuard->execute([':oid' => $targetOrgId]);
    $orgGuard = $stOrgGuard->fetch(PDO::FETCH_ASSOC);
    if (!$orgGuard) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'ไม่พบองค์กร'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $orgStatus = strtolower((string)($orgGuard['status'] ?? ''));
    $trialExpired = ($orgStatus === 'trial' && !empty($orgGuard['trial_ends_at']) && strtotime((string)$orgGuard['trial_ends_at']) < time());
    $actorRole = strtolower((string)($actor['role_code'] ?? ''));
    if ($actorRole !== 'super_admin') {
        if ($orgStatus === 'suspended' || !(bool)($orgGuard['is_active'] ?? true)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'องค์กรถูกระงับการใช้งาน'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($orgStatus === 'expired' || $trialExpired) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'ระยะเวลาทดลองใช้งานสิ้นสุดแล้ว (โหมดอ่านอย่างเดียว)'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    $maxEmployees = (int)($orgGuard['max_employees'] ?? 25);
    $stEmpCnt = $pdo->prepare('SELECT COUNT(*) FROM employees WHERE organization_id = :oid');
    $stEmpCnt->execute([':oid' => $targetOrgId]);
    $currentEmployees = (int)$stEmpCnt->fetchColumn();
    $remainingQuota = max(0, $maxEmployees - $currentEmployees);
}

hrRequireEmployeeImportAccess($pdo, $actor, $targetOrgId);

if (!isset($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการประมวลผล'], JSON_UNESCAPED_UNICODE);
    exit;
}

$dryRun = (string)($_POST['dry_run'] ?? '1') === '1';
$mode   = in_array(($_POST['mode'] ?? 'insert_skip'), ['insert_only', 'insert_skip', 'upsert_org'], true)
    ? (string)$_POST['mode']
    : 'insert_skip';

$fh = fopen((string)$_FILES['file']['tmp_name'], 'rb');
if ($fh === false) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ไม่สามารถเชื่อมต่อฐานข้อมูลได้'], JSON_UNESCAPED_UNICODE);
    exit;
}

$header = fgetcsv($fh);
if (!is_array($header) || $header === []) {
    fclose($fh);
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการประมวลผล'], JSON_UNESCAPED_UNICODE);
    exit;
}
$header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]) ?? (string)$header[0];
$cols = array_map(static fn($h) => strtolower(trim((string)$h)), $header);

$allowedRoles = ['employee', 'manager', 'branch_manager', 'hr', 'executive', 'org_admin'];
$seenFileCode = [];
$seenFileLine = [];
$report = [
    'ready_insert'       => [],
    'ready_update'       => [],
    'duplicate_in_file'  => [],
    'conflict_cross_org' => [],
    'invalid_row'        => [],
];

$rowNum = 1;
while (($raw = fgetcsv($fh)) !== false) {
    $rowNum++;
    if (count(array_filter($raw, static fn($v) => trim((string)$v) !== '')) === 0) {
        continue;
    }
    $row = [];
    foreach ($cols as $i => $col) {
        $row[$col] = trim((string)($raw[$i] ?? ''));
    }

    $code  = strtolower($row['employee_code'] ?? '');
    $name  = $row['full_name'] ?? '';
    $email = strtolower($row['email'] ?? '');
    $role  = strtolower($row['role_code'] ?? 'employee');
    $line  = $row['line_user_id'] ?? '';
    $stat  = strtolower($row['status'] ?? 'active');

    if ($code === '' || $name === '' || !in_array($role, $allowedRoles, true) || !in_array($stat, ['active', 'inactive'], true)) {
        $report['invalid_row'][] = ['row' => $rowNum, 'employee_code' => $code, 'reason' => 'ข้อมูลไม่ครบหรือ role_code/status ไม่ถูกต้อง'];
        continue;
    }
    if ($role === 'org_admin' && (string)($actor['role_code'] ?? '') !== 'super_admin') {
        $report['invalid_row'][] = ['row' => $rowNum, 'employee_code' => $code, 'reason' => 'ไม่มีสิทธิ์กำหนด role_code เป็น org_admin'];
        continue;
    }

    if (isset($seenFileCode[$code]) || ($line !== '' && isset($seenFileLine[$line]))) {
        $report['duplicate_in_file'][] = ['row' => $rowNum, 'employee_code' => $code, 'line_user_id' => $line];
        continue;
    }
    $seenFileCode[$code] = $rowNum;
    if ($line !== '') {
        $seenFileLine[$line] = $rowNum;
    }

    if ($line !== '') {
        $stCross = $pdo->prepare('SELECT organization_id FROM employees WHERE TRIM(line_user_id) = :lid AND organization_id <> :oid LIMIT 1');
        $stCross->execute([':lid' => $line, ':oid' => $targetOrgId]);
        if ($stCross->fetchColumn() !== false) {
            $report['conflict_cross_org'][] = ['row' => $rowNum, 'employee_code' => $code, 'line_user_id' => $line];
            continue;
        }
    }

    $stOrg = $pdo->prepare('SELECT id FROM employees WHERE organization_id = :oid AND LOWER(TRIM(employee_code)) = :code LIMIT 1');
    $stOrg->execute([':oid' => $targetOrgId, ':code' => $code]);
    $existingId = $stOrg->fetchColumn();

    if ($existingId !== false) {
        if ($mode === 'upsert_org') {
            $report['ready_update'][] = ['row' => $rowNum, 'id' => (string)$existingId, 'employee_code' => $code, 'data' => $row];
        } else {
            $report['duplicate_in_file'][] = ['row' => $rowNum, 'employee_code' => $code, 'reason' => 'exists_in_org'];
        }
        continue;
    }

    $report['ready_insert'][] = ['row' => $rowNum, 'employee_code' => $code, 'data' => $row];
}
fclose($fh);

$hasCrossConflict = count($report['conflict_cross_org']) > 0;
if ($dryRun || $hasCrossConflict || $mode === 'insert_only' && count($report['duplicate_in_file']) > 0) {
    echo json_encode([
        'success' => !$hasCrossConflict,
        'dry_run' => true,
        'blocked_cross_org' => $hasCrossConflict,
        'counts' => array_map('count', $report),
        'report' => $report,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}


/* QUOTA_ENFORCE_INSERT_V1 */
if ($targetOrgId !== '' && isset($remainingQuota) && $mode !== 'upsert_org') {
    $plannedInserts = is_array($report['ready_insert'] ?? null) ? count($report['ready_insert']) : 0;
    if (($actorRole ?? strtolower((string)($actor['role_code'] ?? ''))) !== 'super_admin' && $plannedInserts > $remainingQuota) {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'message' => 'จำนวนพนักงานที่จะเพิ่มเกินโควตาขององค์กร',
            'max_employees' => $maxEmployees ?? 0,
            'current_employees' => $currentEmployees ?? 0,
            'remaining_quota' => $remainingQuota,
            'planned_inserts' => $plannedInserts,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
$pdo->beginTransaction();
try {
    $ins = $pdo->prepare(
        'INSERT INTO employees (organization_id, employee_code, full_name, email, phone, role_code, hire_date, status, line_user_id)
         VALUES (:oid, :code, :name, :email, :phone, :role, :hire_date, :status, :line_id)'
    );
    $upd = $pdo->prepare(
        'UPDATE employees
         SET full_name = :name, email = :email, phone = :phone, role_code = :role, status = :status, line_user_id = COALESCE(:line_id, line_user_id), updated_at = NOW()
         WHERE id = :id AND organization_id = :oid'
    );

    $inserted = 0;
    foreach ($report['ready_insert'] as $item) {
        $d = $item['data'];
        $ins->execute([
            ':oid'       => $targetOrgId,
            ':code'      => $d['employee_code'],
            ':name'      => $d['full_name'],
            ':email'     => $d['email'] !== '' ? $d['email'] : null,
            ':phone'     => $d['phone'] !== '' ? $d['phone'] : null,
            ':role'      => strtolower($d['role_code']),
            ':hire_date' => ($d['hire_date'] ?? '') !== '' ? $d['hire_date'] : null,
            ':status'    => strtolower($d['status'] ?? 'active'),
            ':line_id'   => ($d['line_user_id'] ?? '') !== '' ? $d['line_user_id'] : null,
        ]);
        $inserted++;
    }

    $updated = 0;
    foreach ($report['ready_update'] as $item) {
        $d = $item['data'];
        $upd->execute([
            ':id'      => $item['id'],
            ':oid'     => $targetOrgId,
            ':name'    => $d['full_name'],
            ':email'   => $d['email'] !== '' ? $d['email'] : null,
            ':phone'   => $d['phone'] !== '' ? $d['phone'] : null,
            ':role'    => strtolower($d['role_code']),
            ':status'  => strtolower($d['status'] ?? 'active'),
            ':line_id' => ($d['line_user_id'] ?? '') !== '' ? $d['line_user_id'] : null,
        ]);
        $updated++;
    }

    $pdo->commit();
    hrGuardAudit($pdo, $targetOrgId, (string)($actor['id'] ?? '') ?: null, 'import_employees', 'employees', $targetOrgId, null, [
        'inserted' => $inserted,
        'updated'  => $updated,
        'mode'     => $mode,
    ]);

    echo json_encode([
        'success'  => true,
        'dry_run'  => false,
        'inserted' => $inserted,
        'updated'  => $updated,
        'counts'   => array_map('count', $report),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('import_employees error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ไม่สามารถเชื่อมต่อฐานข้อมูลได้'], JSON_UNESCAPED_UNICODE);
}
