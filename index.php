<?php
declare(strict_types=1);

$configPath = file_exists(__DIR__ . '/config/config.php')
    ? __DIR__ . '/config/config.php'
    : __DIR__ . '/includes/config.php';
if (file_exists($configPath)) {
    require_once $configPath;
} elseif (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        ini_set('session.cookie_secure', '1');
    }
    session_start();
}

if (!isset($pdo) && isset($conn) && $conn instanceof PDO) {
    $pdo = $conn;
}

$target = 'register.php';

if ($pdo instanceof PDO && !empty($_SESSION['line_user_id'])) {
    try {
        $stmt = $pdo->prepare(
            'SELECT id, employee_code, line_user_id, full_name, department, branch, shift_id, role, status
             FROM employees
             WHERE line_user_id = :line_id
             LIMIT 1'
        );
        $stmt->execute([':line_id' => trim((string)$_SESSION['line_user_id'])]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $status = strtolower(trim((string)($row['status'] ?? '')));
            $role   = strtolower(trim((string)($row['role'] ?? 'employee')));

            if ($status !== 'approved') {
                $target = 'register.php';
            } else {
                $row['role'] = $role;
                $_SESSION['user'] = $row;
                $_SESSION['role'] = $role;
                $_SESSION['line_user_id'] = (string)$row['line_user_id'];

                if (in_array($role, ['admin', 'hr', 'manager'], true)) {
                    $target = 'admin/index.php';
                } else {
                    $target = 'user/profile.php';
                }
            }
        }
    } catch (Throwable $e) {
        error_log('index redirect check error: ' . $e->getMessage());
    }
}

header('Location: ' . $target);
exit;