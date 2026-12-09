<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

function hrNormalizeRole(string $role): string
{
    $key = strtolower(trim($role));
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
    ];
    return $map[$key] ?? 'employee';
}

function hrGetCurrentUser(PDO $pdo): ?array
{
    $lineId = trim((string)($_SESSION['line_user_id'] ?? $_SESSION['user_id'] ?? ''));
    $empId  = (int)($_SESSION['employee_id'] ?? 0);

    if ($lineId === '' && $empId <= 0) {
        return null;
    }

    if ($lineId !== '') {
        $stmt = $pdo->prepare('SELECT * FROM employees WHERE line_user_id = :uid LIMIT 1');
        $stmt->execute([':uid' => $lineId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $row['role'] = hrNormalizeRole((string)($row['role'] ?? 'employee'));
            return $row;
        }
    }

    if ($empId > 0) {
        $stmt = $pdo->prepare('SELECT * FROM employees WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $empId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $row['role'] = hrNormalizeRole((string)($row['role'] ?? 'employee'));
            return $row;
        }
    }

    return null;
}

function hrRequireLogin(PDO $pdo, string $redirectTo = '../register.php'): array
{
    $user = hrGetCurrentUser($pdo);
    if (!$user) {
        header('Location: ' . $redirectTo);
        exit;
    }
    return $user;
}

function hrRequireRole(PDO $pdo, array $allowedRoles, string $redirectTo = '../register.php'): array
{
    $user = hrRequireLogin($pdo, $redirectTo);
    $currentRole = hrNormalizeRole((string)($user['role'] ?? 'employee'));
    $allowed = array_map(static fn($r) => hrNormalizeRole((string)$r), $allowedRoles);

    if (!in_array($currentRole, $allowed, true)) {
        http_response_code(403);
        exit('ไม่มีสิทธิ์เข้าถึงหน้านี้');
    }

    $user['role'] = $currentRole;
    return $user;
}
