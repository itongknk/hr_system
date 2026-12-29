<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/rbac_guard.php';

header('Content-Type: application/json; charset=utf-8');

$user = hrRequireRole($pdo, ['org_admin', 'hr']);
hrGuardPostAndCsrf();

$payload = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
$leaveId = trim((string)($payload['leave_id'] ?? ''));
$reason  = trim((string)($payload['reason'] ?? ''));
if ($leaveId === '') {
    http_response_code(422);
    echo json_encode(['error' => 'leave_id required']);
    exit;
}

$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare(
        'SELECT id, organization_id, employee_id, leave_type, start_date, days_count, manager_status, hr_status, is_locked
         FROM leave_requests
         WHERE id = :id AND organization_id = :org_id
         FOR UPDATE'
    );
    $stmt->execute([':id' => $leaveId, ':org_id' => $user['organization_id']]);
    $leave = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$leave) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['error' => 'Leave request not found']);
        exit;
    }
    $curStatus = strtolower((string)($leave['hr_status'] ?: $leave['manager_status'] ?: ''));
    if ($curStatus === 'cancelled') {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['error' => 'Already cancelled']);
        exit;
    }

    $pdo->prepare(
        "UPDATE leave_requests
         SET hr_status = 'Cancelled', is_locked = TRUE, reject_reason = COALESCE(:reason, reject_reason)
         WHERE id = :id AND organization_id = :org_id"
    )->execute([
        ':actor'  => $user['id'],
        ':reason' => $reason !== '' ? $reason : null,
        ':id'     => $leaveId,
        ':org_id' => $user['organization_id'],
    ]);

    if (strtolower((string)($leave['hr_status'] ?? '')) === 'approved') {
        $pdo->prepare(
            'UPDATE employee_leave_quotas
             SET used_days = GREATEST(0, used_days - :days)
             WHERE organization_id = :org_id AND employee_id = :emp_id AND leave_type = :type AND quota_year = :year'
        )->execute([
            ':days'   => $leave['days_count'],
            ':org_id' => $user['organization_id'],
            ':emp_id' => $leave['employee_id'],
            ':type'   => $leave['leave_type'],
            ':year'   => (int)date('Y', strtotime((string)($leave['start_date'] ?? 'now'))),
        ]);
    }

    hrGuardAudit(
        $pdo,
        (string)$user['organization_id'],
        (string)$user['id'],
        'leave_cancelled',
        'leave_requests',
        $leaveId,
        ['hr_status' => $leave['hr_status'], 'manager_status' => $leave['manager_status']],
        ['hr_status' => 'Cancelled', 'reason' => $reason]
    );

    $pdo->commit();
    echo json_encode(['ok' => true, 'leave_id' => $leaveId, 'hr_status' => 'Cancelled']);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['error' => 'Failed to cancel leave']);
}