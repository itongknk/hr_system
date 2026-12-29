<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$actorRole  = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['user_role'] ?? '')));
$orgId      = trim((string)($_SESSION['organization_id'] ?? ''));
$actorEmpId = trim((string)($_SESSION['employee_id'] ?? $_SESSION['user_id'] ?? ''));

if (!in_array($actorRole, ['super_admin', 'org_admin', 'hr', 'admin'], true) || $orgId === '') {
    http_response_code(403);
    exit('Forbidden');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
$csrf = (string)$_SESSION['csrf_token'];

$createdLink = null;
$flashError  = null;
$flashOk     = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $postedCsrf)) {
        http_response_code(403);
        exit('Invalid CSRF token');
    }

    $action = (string)($_POST['action'] ?? 'create');

    if ($action === 'create') {
        $branchId = trim((string)($_POST['branch_id'] ?? ''));
        $deptId   = trim((string)($_POST['department_id'] ?? ''));
        $branchId = $branchId !== '' ? $branchId : null;
        $deptId   = $deptId !== '' ? $deptId : null;

        if ($branchId !== null) {
            $chk = $pdo->prepare("SELECT 1 FROM branches WHERE id = :id AND organization_id = :oid");
            $chk->execute([':id' => $branchId, ':oid' => $orgId]);
            if (!$chk->fetchColumn()) {
                http_response_code(403);
                exit('Invalid branch scope');
            }
        }
        if ($deptId !== null) {
            $chk = $pdo->prepare("SELECT 1 FROM departments WHERE id = :id AND organization_id = :oid");
            $chk->execute([':id' => $deptId, ':oid' => $orgId]);
            if (!$chk->fetchColumn()) {
                http_response_code(403);
                exit('Invalid department scope');
            }
        }

        $lineGroupUrl = trim((string)($_POST['line_group_invite_url'] ?? ''));
        if ($lineGroupUrl !== '' && !preg_match('#^https://line\.me/[A-Za-z0-9._/-]+$#', $lineGroupUrl)) {
            $flashError = 'ลิงก์กลุ่ม LINE ต้องขึ้นต้นด้วย https://line.me/';
        } else {
            $opensAt   = trim((string)($_POST['opens_at'] ?? ''));
            $expiresAt = trim((string)($_POST['expires_at'] ?? ''));
            $maxUses   = max(1, min(1000, (int)($_POST['max_uses'] ?? 50)));

            $tsOpen = $opensAt !== '' ? strtotime($opensAt) : time();
            $tsExp  = $expiresAt !== '' ? strtotime($expiresAt) : (time() + 86400 * 7);

            if ($tsOpen === false || $tsExp === false || $tsExp <= $tsOpen) {
                $flashError = 'ช่วงเวลาเปิด-ปิดลิงก์ไม่ถูกต้อง (เวลาปิดต้องมากกว่าเวลาเปิด)';
            } else {
                $rawToken  = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);

                $stmt = $pdo->prepare("
                    INSERT INTO org_invites (
                        organization_id, branch_id, department_id, default_role,
                        token_hash, line_group_invite_url, opens_at, expires_at,
                        max_uses, is_active, created_by_employee_id
                    ) VALUES (
                        :oid, :bid, :did, 'employee',
                        :th, :line_url, :opens_at, :expires_at,
                        :max_uses, TRUE, :actor_id
                    )
                    RETURNING id
                ");
                $stmt->execute([
                    ':oid'        => $orgId,
                    ':bid'        => $branchId,
                    ':did'        => $deptId,
                    ':th'         => $tokenHash,
                    ':line_url'   => ($lineGroupUrl !== '' ? $lineGroupUrl : null),
                    ':opens_at'   => gmdate('c', $tsOpen),
                    ':expires_at' => gmdate('c', $tsExp),
                    ':max_uses'   => $maxUses,
                    ':actor_id'   => ($actorEmpId !== '' ? $actorEmpId : null),
                ]);

                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $host   = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
                $baseDir = rtrim(str_replace('\\', '/', dirname(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '')))), '/');
                $createdLink = $scheme . '://' . $host . ($baseDir !== '' ? $baseDir : '') . '/invite.php?token=' . $rawToken;
                $flashOk = 'สร้างลิงก์เชิญสำเร็จ (แสดง raw token ครั้งนี้เท่านั้น)';
            }
        }
    } elseif ($action === 'revoke' || $action === 'toggle') {
        $inviteId = trim((string)($_POST['invite_id'] ?? ''));
        if ($inviteId !== '') {
            if ($action === 'revoke') {
                $stmt = $pdo->prepare("
                    UPDATE org_invites
                    SET is_active = FALSE, revoked_at = NOW()
                    WHERE id = :id AND organization_id = :oid
                ");
                $stmt->execute([':id' => $inviteId, ':oid' => $orgId]);
                $flashOk = 'เพิกถอนลิงก์เรียบร้อยแล้ว';
            } else {
                $stmt = $pdo->prepare("
                    UPDATE org_invites
                    SET is_active = NOT is_active
                    WHERE id = :id AND organization_id = :oid AND revoked_at IS NULL
                ");
                $stmt->execute([':id' => $inviteId, ':oid' => $orgId]);
                $flashOk = 'สลับสถานะเปิด-ปิดลิงก์แล้ว';
            }
        }
    }
}

$branchesStmt = $pdo->prepare("SELECT id, name FROM branches WHERE organization_id = :oid AND is_active = TRUE ORDER BY name ASC");
$branchesStmt->execute([':oid' => $orgId]);
$branches = $branchesStmt->fetchAll(PDO::FETCH_ASSOC);

$deptsStmt = $pdo->prepare("SELECT id, name FROM departments WHERE organization_id = :oid AND is_active = TRUE ORDER BY name ASC");
$deptsStmt->execute([':oid' => $orgId]);
$departments = $deptsStmt->fetchAll(PDO::FETCH_ASSOC);

$invitesStmt = $pdo->prepare("
    SELECT i.id, i.branch_id, i.department_id, i.opens_at, i.expires_at,
           i.max_uses, i.used_count, i.is_active, i.revoked_at, i.created_at,
           b.name AS branch_name, d.name AS department_name
    FROM org_invites i
    LEFT JOIN branches b ON b.id = i.branch_id AND b.organization_id = i.organization_id
    LEFT JOIN departments d ON d.id = i.department_id AND d.organization_id = i.organization_id
    WHERE i.organization_id = :oid
    ORDER BY i.created_at DESC
    LIMIT 50
");
$invitesStmt->execute([':oid' => $orgId]);
$invites = $invitesStmt->fetchAll(PDO::FETCH_ASSOC);

$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <title>จัดการลิงก์เชิญเข้าองค์กร</title>
</head>
<body>
  <h2>สร้างลิงก์เชิญเข้าองค์กร / สาขา / แผนก</h2>
  <?php if ($flashError !== null): ?><p style="color:#b91c1c;"><?= $h($flashError) ?></p><?php endif; ?>
  <?php if ($flashOk !== null): ?><p style="color:#15803d;"><?= $h($flashOk) ?></p><?php endif; ?>
  <?php if ($createdLink !== null): ?>
    <p><strong>ลิงก์เชิญ (เก็บไว้ทันที):</strong> <code><?= $h($createdLink) ?></code></p>
  <?php endif; ?>

  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
    <input type="hidden" name="action" value="create">
    <label>สาขา:
      <select name="branch_id">
        <option value="">-- ทุกสาขาในองค์กร --</option>
        <?php foreach ($branches as $b): ?>
          <option value="<?= $h((string)$b['id']) ?>"><?= $h((string)$b['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>แผนก:
      <select name="department_id">
        <option value="">-- ไม่ระบุแผนก --</option>
        <?php foreach ($departments as $d): ?>
          <option value="<?= $h((string)$d['id']) ?>"><?= $h((string)$d['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>เปิดใช้งานตั้งแต่: <input type="datetime-local" name="opens_at"></label>
    <label>หมดอายุ: <input type="datetime-local" name="expires_at" required></label>
    <label>โควตาสูงสุด: <input type="number" name="max_uses" value="50" min="1" max="1000"></label>
    <label>ลิงก์กลุ่ม LINE (หลังอนุมัติ): <input type="url" name="line_group_invite_url" placeholder="https://line.me/R/ti/g/..."></label>
    <button type="submit">สร้างลิงก์</button>
  </form>

  <h3>รายการลิงก์ขององค์กร</h3>
  <table border="1" cellpadding="6">
    <tr>
      <th>สาขา</th><th>แผนก</th><th>ช่วงเวลา</th><th>ใช้ไป</th><th>สถานะ</th><th>จัดการ</th>
    </tr>
    <?php foreach ($invites as $inv): ?>
      <tr>
        <td><?= $h((string)($inv['branch_name'] ?? '-')) ?></td>
        <td><?= $h((string)($inv['department_name'] ?? '-')) ?></td>
        <td><?= $h((string)$inv['opens_at']) ?> → <?= $h((string)$inv['expires_at']) ?></td>
        <td><?= (int)$inv['used_count'] ?> / <?= (int)$inv['max_uses'] ?></td>
        <td><?= $inv['revoked_at'] !== null ? 'REVOKED' : ($inv['is_active'] ? 'ACTIVE' : 'PAUSED') ?></td>
        <td>
          <?php if ($inv['revoked_at'] === null): ?>
            <form method="post" style="display:inline;">
              <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="invite_id" value="<?= $h((string)$inv['id']) ?>">
              <button type="submit"><?= $inv['is_active'] ? 'ปิดชั่วคราว' : 'เปิดใช้' ?></button>
            </form>
            <form method="post" style="display:inline;">
              <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
              <input type="hidden" name="action" value="revoke">
              <input type="hidden" name="invite_id" value="<?= $h((string)$inv['id']) ?>">
              <button type="submit">เพิกถอน</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>
</body>
</html>
