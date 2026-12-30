<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/rbac_guard.php';
require_once __DIR__ . '/../includes/user_common.php';

header('Content-Type: application/json; charset=utf-8');

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'อนุญาตเฉพาะ POST'], JSON_UNESCAPED_UNICODE);
    exit;
}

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
    echo json_encode(['success' => false, 'message' => 'ไม่สามารถเชื่อมต่อฐานข้อมูลได้'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
$payload = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
if (!is_array($payload)) {
    $payload = $_POST;
}

$orgCode      = strtoupper(trim((string)($payload['org_code'] ?? '')));
$employeeCode = strtoupper(trim((string)($payload['employee_code'] ?? '')));
$inviteCode   = trim((string)($payload['invite_code'] ?? ''));
$lineUserId   = trim((string)($payload['line_user_id'] ?? ''));
$emailInput   = strtolower(trim((string)($payload['email'] ?? '')));

if ($orgCode === '' || $employeeCode === '' || $lineUserId === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'ต้องระบุ org_code, employee_code และ line_user_id',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!preg_match('/^U[0-9a-fA-F]{32}$/', $lineUserId)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'รูปแบบ line_user_id ไม่ถูกต้อง'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo->beginTransaction();
try {
    // 1) ตรวจสถานะองค์กร
    $stOrg = $pdo->prepare(
        'SELECT id, code, name, status, is_active, trial_ends_at, expires_at
         FROM organizations
         WHERE UPPER(TRIM(code)) = :code
         LIMIT 1'
    );
    $stOrg->execute([':code' => $orgCode]);
    $org = $stOrg->fetch(PDO::FETCH_ASSOC);
    if (!$org) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'ไม่พบองค์กร'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $orgId = (string)$org['id'];
    $orgStatus = strtolower((string)($org['status'] ?? ''));
    $trialExpired = (
        $orgStatus === 'trial'
        && !empty($org['trial_ends_at'])
        && strtotime((string)$org['trial_ends_at']) < time()
    );
    if (!(bool)($org['is_active'] ?? true) || $orgStatus === 'suspended' || $orgStatus === 'expired' || $trialExpired) {
        $pdo->rollBack();
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'องค์กรไม่พร้อมใช้งานหรือหมดอายุทดลอง'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 2) ล็อกแถวพนักงานเป้าหมายตาม organization_id + employee_code
    $stEmp = $pdo->prepare(
        'SELECT id, organization_id, employee_code, full_name, role_code, status, line_user_id, email
         FROM employees
         WHERE organization_id = :oid AND UPPER(TRIM(employee_code)) = :code
         FOR UPDATE'
    );
    $stEmp->execute([':oid' => $orgId, ':code' => $employeeCode]);
    $emp = $stEmp->fetch(PDO::FETCH_ASSOC);
    if (!$emp) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'ไม่พบรหัสพนักงานในองค์กรนี้'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $existingLine = trim((string)($emp['line_user_id'] ?? ''));
    if ($existingLine !== '' && $existingLine !== $lineUserId) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'รหัสพนักงานนี้ถูกผูกกับบัญชี LINE อื่นแล้ว'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 3) กัน line_user_id นี้ผูกกับพนักงานคนอื่นในองค์กรเดียวกัน
    $stDupLine = $pdo->prepare(
        'SELECT id FROM employees
         WHERE organization_id = :oid AND line_user_id = :lid AND id <> :eid
         LIMIT 1'
    );
    $stDupLine->execute([':oid' => $orgId, ':lid' => $lineUserId, ':eid' => $emp['id']]);
    if ($stDupLine->fetchColumn()) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'บัญชี LINE นี้ถูกใช้งานกับพนักงานอื่นในองค์กรแล้ว'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 4) ยืนยันสิทธิ์ด้วยรหัสเชิญ (ถ้ามี) หรืออีเมลที่ตรงกับข้อมูลพนักงาน
    $inviteId = null;
    if ($inviteCode !== '') {
        $tokenHash = hash('sha256', $inviteCode);
        $stInv = $pdo->prepare(
            'SELECT id, max_uses, used_count, expires_at, revoked_at, is_active
             FROM org_invites
             WHERE organization_id = :oid AND token_hash = :hash
             FOR UPDATE'
        );
        $stInv->execute([':oid' => $orgId, ':hash' => $tokenHash]);
        $inv = $stInv->fetch(PDO::FETCH_ASSOC);
        if (
            !$inv
            || !(bool)$inv['is_active']
            || !empty($inv['revoked_at'])
            || (!empty($inv['opens_at']) && strtotime((string)$inv['opens_at']) > time())
            || (!empty($inv['expires_at']) && strtotime((string)$inv['expires_at']) < time())
            || ((int)$inv['used_count'] >= (int)$inv['max_uses'])
        ) {
            $pdo->rollBack();
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'รหัสเชิญไม่ถูกต้องหรือหมดอายุ'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $inviteId = (string)$inv['id'];
    } else {
        $empEmail = strtolower(trim((string)($emp['email'] ?? '')));
        if ($emailInput === '' || $empEmail === '' || !hash_equals($empEmail, $emailInput)) {
            $pdo->rollBack();
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'ต้องระบุ invite_code หรือ email ที่ตรงกับบัญชีพนักงาน'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    // 5) อัปเดต line_user_id และสถานะ (คง status เดิมถ้าเป็น active/approved)
    $nextStatus = in_array(strtolower((string)$emp['status']), ['active', 'approved'], true)
        ? (string)$emp['status']
        : 'pending';

    $stUpd = $pdo->prepare(
        'UPDATE employees
         SET line_user_id = :lid,
             status = :status,
             updated_at = NOW()
         WHERE id = :eid AND organization_id = :oid'
    );
    $stUpd->execute([
        ':lid'    => $lineUserId,
        ':status' => $nextStatus,
        ':eid'    => $emp['id'],
        ':oid'    => $orgId,
    ]);

    if ($inviteId !== null) {
        $stInvUpd = $pdo->prepare('UPDATE org_invites SET used_count = used_count + 1 WHERE id = :id');
        $stInvUpd->execute([':id' => $inviteId]);
    }

    $pdo->commit();

    echo json_encode([
        'success'         => true,
        'message'         => 'ผูกบัญชี LINE สำเร็จ',
        'organization_id' => $orgId,
        'employee_id'     => (string)$emp['id'],
        'employee_code'   => (string)$emp['employee_code'],
        'status'          => $nextStatus,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดระหว่างผูกบัญชี'], JSON_UNESCAPED_UNICODE);
}