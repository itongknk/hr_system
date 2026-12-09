<?php
// includes/auth.php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function currentUser(PDO $pdo): ?array
{
    $userId = $_SESSION['user_id'] ?? null;
    $lineId = $_SESSION['line_user_id'] ?? null;

    if (!$userId && !$lineId) {
        return null;
    }

    if ($userId) {
        $stmt = $pdo->prepare("SELECT * FROM employees WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM employees WHERE line_user_id = :lid LIMIT 1");
        $stmt->execute([':lid' => $lineId]);
    }

    $user = $stmt->fetch();
    if (!$user) {
        return null;
    }

    $_SESSION['user_id']      = $user['id'];
    $_SESSION['line_user_id'] = $user['line_user_id'] ?? '';
    $_SESSION['role']         = normalizeRole($user['role'] ?? 'employee');
    $_SESSION['branch_id']    = $user['branch_id'] ?? null;

    return $user;
}

function normalizeRole(?string $role): string
{
    $r = strtolower(trim((string)$role));
    return match ($r) {
        'superadmin', 'super_admin', 'admin' => 'admin',
        'hr', 'hr_admin'                     => 'hr',
        'manager', 'supervisor', 'branch_mgr'=> 'manager',
        default                              => 'employee',
    };
}

function requireLogin(PDO $pdo, string $redirect = '../login.php'): array
{
    $user = currentUser($pdo);
    if (!$user) {
        header('Location: ' . $redirect);
        exit;
    }
    if (isset($user['status']) && in_array(strtolower((string)$user['status']), ['inactive', 'suspended', 'rejected'], true)) {
        session_destroy();
        http_response_code(403);
        exit('บัญชีของคุณถูกระงับการใช้งาน หรือยังไม่ได้รับการอนุมัติ');
    }
    return $user;
}

function requireRole(PDO $pdo, array $allowedRoles, string $redirect = '../index.php'): array
{
    $user = requireLogin($pdo, $redirect);
    $role = normalizeRole($user['role'] ?? 'employee');
    $normalizedAllowed = array_map('normalizeRole', $allowedRoles);

    if (!in_array($role, $normalizedAllowed, true)) {
        http_response_code(403);
        exit('คุณไม่มีสิทธิ์เข้าถึงหน้านี้');
    }
    return $user;
}

function getAllowedBranchIds(PDO $pdo, array $user): ?array
{
    $role = normalizeRole($user['role'] ?? 'employee');
    if (in_array($role, ['admin', 'hr'], true)) {
        return null;
    }

    $branchIds = [];
    if (!empty($user['branch_id'])) {
        $branchIds[] = (int)$user['branch_id'];
    }

    $branchTable = dbPickTable($pdo, ['employee_allowed_branches', 'employee_branches']);
    if ($branchTable) {
        $empCol  = dbPickColumn($pdo, $branchTable, ['employee_id', 'user_id']);
        $lineCol = dbPickColumn($pdo, $branchTable, ['line_user_id']);
        $bCol    = dbPickColumn($pdo, $branchTable, ['branch_id']);

        if ($bCol) {
            if ($empCol && !empty($user['id'])) {
                $stmt = $pdo->prepare("SELECT DISTINCT {$bCol} FROM {$branchTable} WHERE {$empCol} = :eid");
                $stmt->execute([':eid' => $user['id']]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $bid) {
                    $branchIds[] = (int)$bid;
                }
            } elseif ($lineCol && !empty($user['line_user_id'])) {
                $stmt = $pdo->prepare("SELECT DISTINCT {$bCol} FROM {$branchTable} WHERE {$lineCol} = :lid");
                $stmt->execute([':lid' => $user['line_user_id']]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $bid) {
                    $branchIds[] = (int)$bid;
                }
            }
        }
    }

    $branchIds = array_values(array_unique(array_filter($branchIds, fn($v) => $v > 0)));
    return $branchIds;
}

function canAccessEmployee(PDO $pdo, array $actor, array $targetEmployee): bool
{
    $allowedBranches = getAllowedBranchIds($pdo, $actor);
    if ($allowedBranches === null) {
        return true;
    }
    $targetBranch = (int)($targetEmployee['branch_id'] ?? 0);
    return $targetBranch > 0 && in_array($targetBranch, $allowedBranches, true);
}
