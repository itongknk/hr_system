<?php
declare(strict_types=1);

define('SKIP_AUTH_REDIRECT', true);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';

if (!isset($pdo) && isset($conn)) {
    $pdo = $conn;
}

$expectedKey = getenv('HR_SETUP_SECRET_KEY') ?: 'TongAdminKey2026!';
$csrf = csrfToken();

$message = '';
$messageType = 'danger';
$redirectTarget = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf($_POST['csrf_token'] ?? null, false);

    $inputKey = trim((string)($_POST['secret_key'] ?? ''));
    $targetIdentifier = trim((string)($_POST['target_identifier'] ?? ''));

    if (!hash_equals($expectedKey, $inputKey)) {
        $message = 'Secret Key ไม่ถูกต้อง ไม่อนุญาตให้ดำเนินการ';
    } elseif ($targetIdentifier === '') {
        $message = 'กรุณากรอก LINE User ID หรือชื่อพนักงาน';
    } else {
        try {
            $stmt = $pdo->prepare(
                'SELECT id, line_user_id, full_name, role, status
                 FROM employees
                 WHERE line_user_id = :exact_id OR full_name LIKE :like_name
                 LIMIT 1'
            );
            $stmt->execute([
                ':exact_id'  => $targetIdentifier,
                ':like_name' => '%' . $targetIdentifier . '%',
            ]);
            $emp = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($emp) {
                $update = $pdo->prepare(
                    "UPDATE employees SET role = 'admin', status = 'Approved' WHERE id = :id"
                );
                $update->execute([':id' => (int)$emp['id']]);

                session_regenerate_id(true);
                $_SESSION['line_user_id'] = (string)$emp['line_user_id'];
                $_SESSION['role'] = 'admin';

                $redirectTarget = 'admin/index.php';
                $message = 'อัปเดตสิทธิ์ให้ ' . htmlspecialchars((string)$emp['full_name'], ENT_QUOTES, 'UTF-8') . ' เป็น admin และผูก Session สำเร็จ';
                $messageType = 'success';
            } else {
                $message = 'ไม่พบข้อมูลพนักงานจากค่าที่ระบุ';
            }
        } catch (PDOException $e) {
            error_log('setup_admin error: ' . $e->getMessage());
            $message = 'เกิดข้อผิดพลาดในการอัปเดตข้อมูล';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <title>Secure Setup Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light d-flex justify-content-center align-items-center vh-100">
    <div class="card shadow-sm p-4" style="max-width: 500px; width: 100%;">
        <h4 class="fw-bold mb-3 text-center text-primary">Secure Setup Admin</h4>

        <?php if ($message !== ''): ?>
            <div class="alert alert-<?= htmlspecialchars($messageType, ENT_QUOTES, 'UTF-8') ?> py-2">
                <?= $message ?>
            </div>
        <?php endif; ?>

        <?php if ($redirectTarget !== ''): ?>
            <div class="mb-3">
                <a href="<?= htmlspecialchars($redirectTarget, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-success w-100 fw-bold">เข้าสู่ระบบแอดมิน</a>
            </div>
            <hr>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <div class="mb-3">
                <label class="form-label fw-bold">Secret Key</label>
                <input type="password" name="secret_key" class="form-control" placeholder="กรอก Secret Key ในระบบ..." required>
            </div>
            <div class="mb-3">
                <label class="form-label fw-bold">LINE User ID หรือ ชื่อ-นามสกุล</label>
                <input type="text" name="target_identifier" class="form-control" placeholder="เช่น U04e63808... หรือชื่อพนักงาน" required>
            </div>
            <button type="submit" class="btn btn-primary w-100 fw-bold">ยืนยันและตั้งค่าสิทธิ์แอดมิน</button>
        </form>
    </div>
</body>
</html>
