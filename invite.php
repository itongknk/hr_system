<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$token = trim((string)($_POST['token'] ?? $_GET['token'] ?? ''));
if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
    http_response_code(400);
    exit('Invalid invite token');
}

$tokenHash = hash('sha256', $token);
$message   = null;
$error     = null;
$approvedLineUrl = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lineUserId = trim((string)($_POST['line_user_id'] ?? ''));
    if ($lineUserId === '') {
        $error = 'กรุณาระบุ LINE User ID';
    } else {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                SELECT id, organization_id, branch_id, department_id, line_group_invite_url,
                       opens_at, expires_at, max_uses, used_count, is_active, revoked_at
                FROM org_invites
                WHERE token_hash = :th
                FOR UPDATE
            ");
            $stmt->execute([':th' => $tokenHash]);
            $invite = $stmt->fetch(PDO::FETCH_ASSOC);

            $now = time();
            if (
                !$invite
                || !(bool)$invite['is_active']
                || $invite['revoked_at'] !== null
                || strtotime((string)$invite['opens_at']) > $now
                || strtotime((string)$invite['expires_at']) < $now
                || (int)$invite['used_count'] >= (int)$invite['max_uses']
            ) {
                $pdo->rollBack();
                http_response_code(410);
                exit('Invite expired, inactive, revoked, or quota reached');
            }

            $dupStmt = $pdo->prepare("
                SELECT id, status FROM employees
                WHERE organization_id = :oid AND line_user_id = :line_id
                LIMIT 1
            ");
            $dupStmt->execute([
                ':oid'     => $invite['organization_id'],
                ':line_id' => $lineUserId,
            ]);
            $existingEmp = $dupStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($existingEmp)) {
                $pdo->rollBack();
                $message = '????? LINE ?????????/??????????????????????? (?????: ' . (string)($existingEmp['status'] ?? 'Pending') . ')';
                goto render_invite_page;
            }

            $ins = $pdo->prepare("
                INSERT INTO employees (organization_id, department_id, line_user_id, role_code, status)
                VALUES (:oid, :did, :line_id, 'employee', 'Pending')
                RETURNING id, status
            ");
            $ins->execute([
                ':oid'     => $invite['organization_id'],
                ':did'     => $invite['department_id'],
                ':line_id' => $lineUserId,
            ]);
            $empRow   = $ins->fetch(PDO::FETCH_ASSOC);
            $newEmpId = (string)($empRow['id'] ?? '');

            if ($newEmpId !== '' && !empty($invite['branch_id'])) {
                $map = $pdo->prepare("
                    INSERT INTO employee_allowed_branches (organization_id, employee_id, branch_id, is_primary)
                    VALUES (:oid, :eid, :bid, TRUE)
                    ON CONFLICT DO NOTHING
                ");
                $map->execute([
                    ':oid' => $invite['organization_id'],
                    ':eid' => $newEmpId,
                    ':bid' => $invite['branch_id'],
                ]);
            }

            $upd = $pdo->prepare("UPDATE org_invites SET used_count = used_count + 1 WHERE id = :id");
            $upd->execute([':id' => $invite['id']]);

            $pdo->commit();
            $message = 'ส่งคำขอเข้าองค์กรเรียบร้อยแล้ว (สถานะ: Pending รอแอดมินอนุมัติ)';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            exit('Unable to process invite');
        }
    }
}

render_invite_page:
$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="th">
<head><meta charset="utf-8"><title>ยืนยันคำขอเข้าองค์กร</title></head>
<body>
  <h2>ยืนยันคำขอเข้าองค์กรผ่านลิงก์เชิญ</h2>
  <?php if ($error !== null): ?><p style="color:#b91c1c;"><?= $h($error) ?></p><?php endif; ?>
  <?php if ($message !== null): ?>
    <p style="color:#15803d;"><?= $h($message) ?></p>
  <?php else: ?>
    <form method="post">
      <input type="hidden" name="token" value="<?= $h($token) ?>">
      <label>LINE User ID: <input type="text" name="line_user_id" required></label>
      <button type="submit">ส่งคำขอเข้าองค์กร</button>
    </form>
  <?php endif; ?>
</body>
</html>
