<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/rbac_guard.php';
require_once __DIR__ . '/../includes/user_common.php';

header('Content-Type: application/json; charset=utf-8');

global $pdo;
if (!$pdo instanceof PDO) {
    if (function_exists('hrDb')) {
        $pdo = hrDb();
    } elseif (function_exists('getDB')) {
        $pdo = getDB();
    } elseif (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        $pdo = $GLOBALS['pdo'];
    }
}
if (!$pdo instanceof PDO) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ไม่สามารถเชื่อมต่อฐานข้อมูลได้'], JSON_UNESCAPED_UNICODE);
    exit;
}

$actor = hrUserResolveActor($pdo);
if (!is_array($actor)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'กรุณาเข้าสู่ระบบก่อนใช้งาน'], JSON_UNESCAPED_UNICODE);
    exit;
}

$role = (string)($actor['role_code'] ?? '');
if (!in_array($role, ['super_admin', 'executive', 'org_admin', 'hr', 'branch_manager', 'manager'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'ไม่มีสิทธิ์นำเข้าตารางเวร'], JSON_UNESCAPED_UNICODE);
    exit;
}

$requestedOrg = trim((string)($_POST['organization_id'] ?? ''));
$targetOrgId  = ($role === 'super_admin' && $requestedOrg !== '')
    ? $requestedOrg
    : (string)($actor['organization_id'] ?? '');

if ($targetOrgId === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'ไม่ระบุ organization_id'], JSON_UNESCAPED_UNICODE);
    exit;
}

$stOrg = $pdo->prepare('SELECT id, status, trial_ends_at, expires_at FROM organizations WHERE id = :oid LIMIT 1');
$stOrg->execute([':oid' => $targetOrgId]);
$org = $stOrg->fetch(PDO::FETCH_ASSOC);
if (!$org) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'ไม่พบองค์กร'], JSON_UNESCAPED_UNICODE);
    exit;
}

$orgStatus = (string)($org['status'] ?? '');
if ($role !== 'super_admin' && !in_array($orgStatus, ['active', 'trial'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'สถานะองค์กรไม่อนุญาตให้นำเข้าตารางเวร'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'กรุณาแนบไฟล์ CSV'], JSON_UNESCAPED_UNICODE);
    exit;
}

$dryRun = (string)($_POST['dry_run'] ?? '0') === '1';
$actorId = (string)($actor['id'] ?? '');

$fh = fopen($_FILES['file']['tmp_name'], 'rb');
if ($fh === false) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'ไม่สามารถอ่านไฟล์ CSV ได้'], JSON_UNESCAPED_UNICODE);
    exit;
}

$header = fgetcsv($fh);
if (!is_array($header) || count($header) === 0) {
    fclose($fh);
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'ไฟล์ CSV ไม่มีหัวตาราง'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ลบ UTF-8 BOM ถ้ามี
$header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
$colMap = [];
foreach ($header as $idx => $col) {
    $key = strtolower(trim((string)$col));
    if ($key !== '') {
        $colMap[$key] = $idx;
    }
}

foreach (['employee_code', 'work_date'] as $reqCol) {
    if (!array_key_exists($reqCol, $colMap)) {
        fclose($fh);
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => "ขาดคอลัมน์บังคับ: {$reqCol}"], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// โหลด lookup เฉพาะองค์กรเป้าหมาย
$empMap = [];
$stEmp = $pdo->prepare('SELECT id, LOWER(TRIM(employee_code)) AS code_key FROM employees WHERE organization_id = :oid');
$stEmp->execute([':oid' => $targetOrgId]);
foreach ($stEmp->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $empMap[(string)$r['code_key']] = (string)$r['id'];
}

$shiftByName = [];
$shiftById   = [];
$stShift = $pdo->prepare('SELECT id, LOWER(TRIM(name)) AS name_key FROM shifts WHERE organization_id = :oid AND is_active = true');
$stShift->execute([':oid' => $targetOrgId]);
foreach ($stShift->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $shiftByName[(string)$r['name_key']] = (string)$r['id'];
    $shiftById[strtolower((string)$r['id'])] = (string)$r['id'];
}

$branchByCode = [];
$stBranch = $pdo->prepare('SELECT id, LOWER(TRIM(code)) AS code_key FROM branches WHERE organization_id = :oid AND is_active = true');
$stBranch->execute([':oid' => $targetOrgId]);
foreach ($stBranch->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $branchByCode[(string)$r['code_key']] = (string)$r['id'];
}

$rows = [];
$errors = [];
$rowNum = 1;

while (($data = fgetcsv($fh)) !== false) {
    $rowNum++;
    if (count(array_filter($data, static fn($v) => trim((string)$v) !== '')) === 0) {
        continue;
    }

    $get = static function (string $name) use ($data, $colMap): string {
        return isset($colMap[$name], $data[$colMap[$name]]) ? trim((string)$data[$colMap[$name]]) : '';
    };

    $empCode    = strtolower($get('employee_code'));
    $workDate   = $get('work_date');
    $shiftName  = strtolower($get('shift_name'));
    $shiftIdRaw = strtolower($get('shift_id'));
    $branchCode = strtolower($get('branch_code'));
    $dayOffRaw  = strtolower($get('is_day_off'));
    $note       = $get('note');

    if (!isset($empMap[$empCode])) {
        $errors[] = ['row' => $rowNum, 'reason' => "ไม่พบ employee_code: {$empCode}"];
        continue;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $workDate);
    if (!$dt || $dt->format('Y-m-d') !== $workDate) {
        $errors[] = ['row' => $rowNum, 'reason' => "รูปแบบ work_date ไม่ถูกต้อง (ต้องเป็น YYYY-MM-DD): {$workDate}"];
        continue;
    }

    $isDayOff = in_array($dayOffRaw, ['1', 'true', 'yes', 'y', 'off'], true);

    $shiftId = null;
    if (!$isDayOff) {
        if ($shiftIdRaw !== '' && isset($shiftById[$shiftIdRaw])) {
            $shiftId = $shiftById[$shiftIdRaw];
        } elseif ($shiftName !== '' && isset($shiftByName[$shiftName])) {
            $shiftId = $shiftByName[$shiftName];
        } else {
            $errors[] = ['row' => $rowNum, 'reason' => 'ไม่พบกะ (ระบุ shift_name หรือ shift_id ที่ active ในองค์กร)'];
            continue;
        }
    }

    $branchId = null;
    if ($branchCode !== '') {
        if (!isset($branchByCode[$branchCode])) {
            $errors[] = ['row' => $rowNum, 'reason' => "ไม่พบ branch_code: {$branchCode}"];
            continue;
        }
        $branchId = $branchByCode[$branchCode];
    }

    $rows[] = [
        'row'         => $rowNum,
        'employee_id' => $empMap[$empCode],
        'work_date'   => $workDate,
        'branch_id'   => $branchId,
        'shift_id'    => $shiftId,
        'is_day_off'  => $isDayOff,
        'note'        => $note !== '' ? $note : null,
    ];
}
fclose($fh);

if ($dryRun) {
    echo json_encode([
        'success'        => true,
        'dry_run'        => true,
        'organization_id'=> $targetOrgId,
        'valid_rows'     => count($rows),
        'error_rows'     => count($errors),
        'errors'         => array_slice($errors, 0, 50),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$sqlUpsert = <<<'SQL'
INSERT INTO employee_schedules (
    organization_id, employee_id, work_date, branch_id, shift_id, is_day_off, note, updated_by
) VALUES (
    :organization_id, :employee_id, :work_date, :branch_id, :shift_id, :is_day_off, :note, :updated_by
)
ON CONFLICT (organization_id, employee_id, work_date)
DO UPDATE SET
    branch_id  = EXCLUDED.branch_id,
    shift_id   = EXCLUDED.shift_id,
    is_day_off = EXCLUDED.is_day_off,
    note       = EXCLUDED.note,
    updated_by = EXCLUDED.updated_by
SQL;

$pdo->beginTransaction();
try {
    $st = $pdo->prepare($sqlUpsert);
    foreach ($rows as $r) {
        $st->execute([
            ':organization_id' => $targetOrgId,
            ':employee_id'     => $r['employee_id'],
            ':work_date'       => $r['work_date'],
            ':branch_id'       => $r['branch_id'],
            ':shift_id'        => $r['shift_id'],
            ':is_day_off'      => $r['is_day_off'] ? 't' : 'f',
            ':note'            => $r['note'],
            ':updated_by'      => $actorId !== '' ? $actorId : null,
        ]);
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'บันทึกตารางเวรไม่สำเร็จ'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'success'        => true,
    'dry_run'        => false,
    'organization_id'=> $targetOrgId,
    'upserted_rows'  => count($rows),
    'error_rows'     => count($errors),
    'errors'         => array_slice($errors, 0, 50),
], JSON_UNESCAPED_UNICODE);