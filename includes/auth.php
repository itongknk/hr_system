<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

function hrNormalizeRole(string $role): string
{
    $key = strtolower(trim($role));
    $map = [
        'super_admin'    => 'super_admin',
        'superadmin'     => 'super_admin',
        'platform_admin' => 'super_admin',
        'executive'      => 'executive',
        'org_admin'      => 'org_admin',
        'admin'          => 'org_admin',
        'tenant_admin'   => 'org_admin',
        'hr'             => 'hr',
        'hr_admin'       => 'hr',
        'manager'        => 'manager',
        'branch_manager' => 'branch_manager',
        'supervisor'     => 'manager',
        'employee'       => 'employee',
        'staff'          => 'employee',
    ];
    return $map[$key] ?? 'employee';
}

function hrRoleRank(string $role): int
{
    return match (hrNormalizeRole($role)) {
        'super_admin' => 6,
        'executive'   => 5,
        'org_admin'   => 4,
        'hr'          => 3,
        'branch_manager' => 2,
        'manager'     => 2,
        default       => 1,
    };
}

function hrGetCurrentUser(PDO $pdo): ?array
{
    $empId = trim((string)($_SESSION['employee_id'] ?? ''));
    $orgId = trim((string)($_SESSION['organization_id'] ?? ''));
    $lineId = trim((string)($_SESSION['line_user_id'] ?? ''));

    if ($empId !== '') {
        $sql = 'SELECT * FROM employees WHERE id = :id LIMIT 1';
        $params = [':id' => $empId];
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $row['role'] = hrNormalizeRole((string)($row['role_code'] ?? $row['role'] ?? 'employee'));
            return $row;
        }
    }

    if ($lineId !== '' && $orgId !== '') {
        $stmt = $pdo->prepare(
            'SELECT * FROM employees WHERE organization_id = :org_id AND line_user_id = :uid LIMIT 1'
        );
        $stmt->execute([':org_id' => $orgId, ':uid' => $lineId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $row['role'] = hrNormalizeRole((string)($row['role_code'] ?? $row['role'] ?? 'employee'));
            return $row;
        }
    }

    return null;
}

function hrRequireLogin(PDO $pdo, string $redirectTo = '/register.php'): array
{
    $user = hrGetCurrentUser($pdo);
    if (!$user) {
        hrLogSecurityEvent($pdo, 'unauthorized_access', 'warning', $_SESSION['organization_id'] ?? null, null);
        header('Location: ' . $redirectTo);
        exit;
    }
    return $user;
}

function hrRequireRole(PDO $pdo, array $allowedRoles, string $redirectTo = '/index.php'): array
{
    $user = hrRequireLogin($pdo);
    $normalized = array_map('hrNormalizeRole', $allowedRoles);
    if (!in_array($user['role'], $normalized, true)) {
        hrLogSecurityEvent(
            $pdo,
            'forbidden_role_access',
            'warning',
            (string)$user['organization_id'],
            (string)$user['id'],
            ['role' => $user['role'], 'allowed' => $normalized]
        );
        http_response_code(403);
        exit('คุณไม่มีสิทธิ์เข้าถึงส่วนนี้');
    }
    return $user;
}

function hrCanManageDrive(array $user): bool
{
    return in_array(hrNormalizeRole((string)($user['role'] ?? '')), ['super_admin', 'org_admin'], true);
}

function hrCanExportReports(array $user): bool
{
    return in_array(hrNormalizeRole((string)($user['role'] ?? '')), ['super_admin', 'executive', 'org_admin', 'hr'], true);
}

if (!function_exists('requireLogin')) {
    function requireLogin($pdoOrRedirect = null, string $redirect = '../register.php'): array {
        global $pdo;
        $db = ($pdoOrRedirect instanceof PDO) ? $pdoOrRedirect : $pdo;
        return hrRequireLogin($db, is_string($pdoOrRedirect) ? $pdoOrRedirect : $redirect);
    }
}
if (!function_exists('requireRole')) {
    function requireRole($pdoOrRoles, array $roles = [], string $redirect = '../register.php'): array {
        global $pdo;
        if ($pdoOrRoles instanceof PDO) {
            return hrRequireRole($pdoOrRoles, $roles, $redirect);
        }
        return hrRequireRole($pdo, is_array($pdoOrRoles) ? $pdoOrRoles : [], $redirect);
    }
}
if (!function_exists('normalizeRole')) {
    function normalizeRole(string $role): string {
        return hrNormalizeRole($role);
    }
}
if (!function_exists('getAllowedBranchIds')) {
    function getAllowedBranchIds(PDO $pdo, array $user): array {
        $role = hrNormalizeRole((string)($user['role'] ?? $user['role_code'] ?? 'employee'));
        $orgId = (string)($user['organization_id'] ?? '');
        if (in_array($role, ['super_admin', 'executive', 'org_admin', 'hr'], true)) {
            $st = $pdo->prepare('SELECT id FROM branches WHERE organization_id = :oid');
            $st->execute([':oid' => $orgId]);
            return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        $ids = [];
        if (!empty($user['default_branch_id'])) {
            $ids[] = (string)$user['default_branch_id'];
        }
        $st = $pdo->prepare('SELECT branch_id FROM employee_allowed_branches WHERE employee_id = :eid');
        $st->execute([':eid' => (string)$user['id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $bid) {
            $ids[] = (string)$bid;
        }
        return array_values(array_unique($ids));
    }
}