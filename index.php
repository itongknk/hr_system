<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';

$user = hrGetCurrentUser($pdo);
if ($user) {
    $role = (string)($user['role'] ?? 'employee');
    if (in_array($role, ['super_admin', 'executive', 'org_admin', 'hr', 'branch_manager', 'manager'], true)) {
        header('Location: /admin/dashboard.php');
        exit;
    }
    header('Location: /user/timeclock.php');
    exit;
}

header('Location: /register.php');
exit;