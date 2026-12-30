<?php
// includes/user_common.php
declare(strict_types=1);

function hrUserEnsureSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
}

function hrUserNormalizeRole(string $role): string
{
    $r = strtolower(trim($role));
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
    return $map[$r] ?? 'employee';
}

function hrUserTableExists(PDO $pdo, string $tableName): bool
{
    try {
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name = :t");
            $stmt->execute([':t' => $tableName]);
            return (bool)$stmt->fetchColumn();
        }
        if ($driver === 'pgsql') {
            $stmt = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = :t LIMIT 1");
            $stmt->execute([':t' => $tableName]);
            return (bool)$stmt->fetchColumn();
        }
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = :t LIMIT 1');
        $stmt->execute([':t' => $tableName]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function hrUserGetColumns(PDO $pdo, string $tableName): array
{
    if (!hrUserTableExists($pdo, $tableName)) {
        return [];
    }
    try {
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $cols = [];
        if ($driver === 'sqlite') {
            $stmt = $pdo->query("PRAGMA table_info(" . $tableName . ")");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!empty($row['name'])) {
                    $cols[] = (string)$row['name'];
                }
            }
        } elseif ($driver === 'pgsql') {
            $stmt = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = :t ORDER BY ordinal_position");
            $stmt->execute([':t' => $tableName]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!empty($row['column_name'])) {
                    $cols[] = (string)$row['column_name'];
                }
            }
        } else {
            $safeTable = preg_replace('/[^A-Za-z0-9_]/', '', $tableName);
            $stmt = $pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :t ORDER BY ordinal_position');
            $stmt->execute([':t' => $safeTable]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $colName) {
                if ($colName !== '') {
                    $cols[] = (string)$colName;
                }
            }
            return $cols;
            foreach ([] as $row) {
                if (false) {
                    $cols[] = (string)$row['Field'];
                }
            }
        }
        return $cols;
    } catch (Throwable $e) {
        return [];
    }
}

function hrUserCsrfToken(): string
{
    hrUserEnsureSession();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf_token'];
}

function hrUserVerifyCsrf(?string $token): bool
{
    $expected = hrUserCsrfToken();
    return is_string($token) && $token !== '' && hash_equals($expected, $token);
}

/**
 * ดึงข้อมูลพนักงานปัจจุบันจาก $_SESSION['line_user_id'] / auth_check.php / employees
 */
function hrUserResolveActor(PDO $pdo, ?array $currentAuthUser = null): ?array
{
    hrUserEnsureSession();
    if (!hrUserTableExists($pdo, 'employees')) {
        return null;
    }

    $empCols = hrUserGetColumns($pdo, 'employees');
    $hasLineId = in_array('line_user_id', $empCols, true);
    $hasStatus = in_array('status', $empCols, true);

    $candidates = [];
    if (is_array($currentAuthUser) && !empty($currentAuthUser)) {
        $candidates[] = $currentAuthUser;
    }
    if (function_exists('getCurrentUser')) {
        try {
            $gcu = getCurrentUser($pdo);
            if (is_array($gcu) && !empty($gcu)) {
                $candidates[] = $gcu;
            }
        } catch (Throwable $e) {
        }
    }

    foreach ($candidates as $cand) {
        $cLine = $hasLineId ? trim((string)($cand['line_user_id'] ?? '')) : '';
        $cId = trim((string)($cand['id'] ?? ''));
        $cCode = trim((string)($cand['employee_code'] ?? ''));

        if ($cLine !== '') {
            if ($ucOrg !== '') {
                $stmt = $pdo->prepare("SELECT * FROM employees WHERE TRIM(line_user_id) = :lid AND organization_id = :oid LIMIT 1");
                $stmt->execute([':lid' => $cLine, ':oid' => $ucOrg]);
            } else {
                $stmt = $pdo->prepare("SELECT * FROM employees WHERE TRIM(line_user_id) = :lid ORDER BY CASE WHEN LOWER(COALESCE(status,'')) = 'active' THEN 0 ELSE 1 END, created_at DESC LIMIT 1");
                $stmt->execute([':lid' => $cLine]);
            }
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $_SESSION['line_user_id'] = trim((string)$row['line_user_id']);
                $_SESSION['employee_id'] = (string)$row['id'];
                return $row;
            }
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $cId)) {
            if ($ucOrg !== '') { $stmt = $pdo->prepare('SELECT * FROM employees WHERE id = :id AND organization_id = :oid LIMIT 1'); $stmt->execute([':id' => $cId, ':oid' => $ucOrg]); } else { $stmt = $pdo->prepare('SELECT * FROM employees WHERE id = :id LIMIT 1'); $stmt->execute([':id' => $cId]); }
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                if ($hasLineId && !empty($row['line_user_id'])) {
                    $_SESSION['line_user_id'] = trim((string)$row['line_user_id']);
                }
                $_SESSION['employee_id'] = (string)$row['id'];
                return $row;
            }
        }
        if ($cCode !== '' && in_array('employee_code', $empCols, true)) {
            $stmt = $pdo->prepare('SELECT * FROM employees WHERE TRIM(employee_code) = :code LIMIT 1');
            $stmt->execute([':code' => $cCode]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                if ($hasLineId && !empty($row['line_user_id'])) {
                    $_SESSION['line_user_id'] = trim((string)$row['line_user_id']);
                }
                $_SESSION['employee_id'] = (string)$row['id'];
                return $row;
            }
        }
    }

    // ค้นหาจาก Session หลักของระบบ (register.php / auth_check.php ใช้ $_SESSION['line_user_id'])
    $sessLine  = $hasLineId ? trim((string)($_SESSION['line_user_id'] ?? $_SESSION['pending_line_user_id'] ?? '')) : '';
    $sessEmpId = trim((string)($_SESSION['employee_id'] ?? $_SESSION['user_id'] ?? ''));
    $sessCode  = trim((string)($_SESSION['employee_code'] ?? ''));
    $ucOrg = isset($ucOrg) ? trim((string)$ucOrg) : trim((string)($_SESSION['organization_id'] ?? ''));

    if ($sessLine !== '') {
            if ($ucOrg !== '') {
                $stmt = $pdo->prepare("SELECT * FROM employees WHERE TRIM(line_user_id) = :lid AND organization_id = :oid LIMIT 1");
                $stmt->execute([':lid' => $sessLine, ':oid' => $ucOrg]);
            } else {
                $stmt = $pdo->prepare("SELECT * FROM employees WHERE TRIM(line_user_id) = :lid ORDER BY CASE WHEN LOWER(COALESCE(status,'')) = 'active' THEN 0 ELSE 1 END, created_at DESC LIMIT 1");
                $stmt->execute([':lid' => $sessLine]);
            }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $_SESSION['line_user_id'] = trim((string)$row['line_user_id']);
            $_SESSION['employee_id'] = (string)$row['id'];
            return $row;
        }
    }
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $sessEmpId)) {
        if ($ucOrg !== '') { $stmt = $pdo->prepare('SELECT * FROM employees WHERE id = :id AND organization_id = :oid LIMIT 1'); $stmt->execute([':id' => $sessEmpId, ':oid' => $ucOrg]); } else { $stmt = $pdo->prepare('SELECT * FROM employees WHERE id = :id LIMIT 1'); $stmt->execute([':id' => $sessEmpId]); }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            if ($hasLineId && !empty($row['line_user_id'])) {
                $_SESSION['line_user_id'] = trim((string)$row['line_user_id']);
            }
            $_SESSION['employee_id'] = (string)$row['id'];
            return $row;
        }
    }
    if ($sessCode !== '' && in_array('employee_code', $empCols, true)) {
        $stmt = $pdo->prepare('SELECT * FROM employees WHERE TRIM(employee_code) = :code LIMIT 1');
        $stmt->execute([':code' => $sessCode]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            if ($hasLineId && !empty($row['line_user_id'])) {
                $_SESSION['line_user_id'] = trim((string)$row['line_user_id']);
            }
            $_SESSION['employee_id'] = (string)$row['id'];
            return $row;
        }
    }

    // กรณีล็อกอินฝั่งแอดมินแล้ว (role = admin/hr/manager ใน Session) แต่ยังไม่มี line_user_id ใน Session
    $sessRoleNorm = hrUserNormalizeRole((string)($_SESSION['role'] ?? $_SESSION['user_role'] ?? ''));
    if (in_array($sessRoleNorm, ['admin', 'hr', 'manager'], true)) {
        $roleCol = in_array('role', $empCols, true) ? 'role' : (in_array('role_code', $empCols, true) ? 'role_code' : '');
        $orderCol = $roleCol !== ''
            ? "CASE WHEN {$roleCol} = '{$sessRoleNorm}' THEN 0 WHEN {$roleCol} = 'admin' THEN 1 ELSE 2 END, id ASC"
            : "id ASC";
        $sqlFallback = "SELECT * FROM employees" . ($hasStatus ? " WHERE (status = 'Approved' OR status IS NULL OR status = '')" : "") . " ORDER BY {$orderCol} LIMIT 1";
        $row = $pdo->query($sqlFallback)->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            if ($hasLineId && !empty($row['line_user_id'])) {
                $_SESSION['line_user_id'] = trim((string)$row['line_user_id']);
            }
            $_SESSION['employee_id'] = (string)$row['id'];
            return $row;
        }
    }

    return null;
}

function hrUserThaiDate(string $strDate): string
{
    $strDate = trim($strDate);
    if ($strDate === '' || $strDate === '0000-00-00' || str_starts_with($strDate, '0000-00-00')) {
        return '-';
    }
    $time = strtotime($strDate);
    if ($time === false) {
        return '-';
    }
    $months = [
        '01' => 'มกราคม', '02' => 'กุมภาพันธ์', '03' => 'มีนาคม', '04' => 'เมษายน',
        '05' => 'พฤษภาคม', '06' => 'มิถุนายน', '07' => 'กรกฎาคม', '08' => 'สิงหาคม',
        '09' => 'กันยายน', '10' => 'ตุลาคม', '11' => 'พฤศจิกายน', '12' => 'ธันวาคม',
    ];
    $d = date('j', $time);
    $m = date('m', $time);
    $y = (int)date('Y', $time) + 543;
    return "{$d} {$months[$m]} {$y}";
}

function hrUserCalculateLeaveDays(string $startDateStr, string $endDateStr): ?float
{
    $startDateStr = trim($startDateStr);
    $endDateStr   = trim($endDateStr);
    if ($startDateStr === '' || $endDateStr === '' || $startDateStr === '0000-00-00' || $endDateStr === '0000-00-00') {
        return null;
    }
    $s = DateTimeImmutable::createFromFormat('Y-m-d', substr($startDateStr, 0, 10));
    $e = DateTimeImmutable::createFromFormat('Y-m-d', substr($endDateStr, 0, 10));
    if (!$s || !$e) {
        $tsStart = strtotime($startDateStr);
        $tsEnd   = strtotime($endDateStr);
        if ($tsStart === false || $tsEnd === false) {
            return null;
        }
        $s = (new DateTimeImmutable('@' . $tsStart))->setTimezone(new DateTimeZone('Asia/Bangkok'))->setTime(0, 0, 0);
        $e = (new DateTimeImmutable('@' . $tsEnd))->setTimezone(new DateTimeZone('Asia/Bangkok'))->setTime(0, 0, 0);
    }
    if ($e < $s) {
        return null;
    }
    return (float)((int)$s->diff($e)->days + 1);
}

function hrUserIsLeaveApproved(array $row): bool
{
    $st = strtolower(trim((string)($row['status'] ?? '')));
    $hr = strtolower(trim((string)($row['hr_status'] ?? '')));
    $mg = strtolower(trim((string)($row['manager_status'] ?? '')));
    if ($st === 'rejected' || $hr === 'rejected' || $mg === 'rejected') {
        return false;
    }
    return ((int)($row['is_locked'] ?? 0) === 1) || ($st === 'approved') || ($hr === 'approved');
}

function hrUserIsLeaveRejected(array $row): bool
{
    $st = strtolower(trim((string)($row['status'] ?? '')));
    $hr = strtolower(trim((string)($row['hr_status'] ?? '')));
    $mg = strtolower(trim((string)($row['manager_status'] ?? '')));
    return ($st === 'rejected' || $hr === 'rejected' || $mg === 'rejected');
}

function hrUserSanitizeAvatar(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (preg_match('#^(?:\./)?uploads/[a-zA-Z0-9._-]+$#', $raw)) {
        return ltrim($raw, './');
    }
    if (filter_var($raw, FILTER_VALIDATE_URL)) {
        $scheme = strtolower((string)parse_url($raw, PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https'], true)) {
            return $raw;
        }
    }
    return '';
}

function hrUserRenderNav(string $activePage, string $role): void
{
    $roleNorm = hrUserNormalizeRole($role);
    $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $items = [
        ['key' => 'profile', 'href' => 'profile.php', 'label' => '👤 โปรไฟล์'],
        ['key' => 'timeclock', 'href' => 'timeclock.php', 'label' => '⏰ ลงเวลาทำงาน'],
        ['key' => 'leave', 'href' => 'leave_request.php', 'label' => '📝 ยื่นใบลา'],
    ];
    echo '<div class="action-top">';
    foreach ($items as $it) {
        $isActive = ($it['key'] === $activePage);
        $style = $isActive ? 'box-shadow: 0 0 0 3px rgba(0,123,255,0.25); opacity: 1;' : 'opacity: 0.92;';
        $bg = '';
        if ($it['key'] === 'leave') {
            $bg = 'background: #17a2b8;';
        } elseif ($it['key'] === 'timeclock' && $activePage !== 'timeclock') {
            $bg = 'background: #0d6efd;';
        }
        echo '<a href="' . $h($it['href']) . '" class="btn-nav" style="' . $h($bg . $style) . '">' . $h($it['label']) . '</a>';
    }
    if (in_array($roleNorm, ['admin', 'hr', 'manager'], true)) {
        echo '<a href="../admin/index.php" class="btn-nav" style="background: #343a40;">🛡️ แผงควบคุมแอดมิน</a>';
    }
    echo '</div>';
}

function hrUserBaseStyles(): string
{
    return <<<'CSS'
body { font-family: 'Sarabun', sans-serif; background: #f4f6f9; margin: 0; padding: 14px; color: #212529; }
.card { max-width: 720px; margin: 0 auto; background: #ffffff; padding: 20px; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
.profile-header { text-align: center; margin-bottom: 15px; }
.avatar-img { width: 90px; height: 90px; border-radius: 50%; object-fit: cover; margin-bottom: 10px; border: 3px solid #007bff; }
.avatar-placeholder { font-size: 50px; margin-bottom: 5px; }
.profile-header h2 { margin: 5px 0; color: #333; }
.action-top { text-align: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 1px solid #eee; }
.info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 10px; background: #f8f9fa; padding: 15px; border-radius: 8px; font-size: 14px; margin-bottom: 20px; }
.quota-box { display: flex; justify-content: space-between; margin-bottom: 20px; gap: 10px; flex-wrap: wrap; }
.quota-card { flex: 1; min-width: 120px; background: #e9ecef; padding: 10px; border-radius: 8px; text-align: center; }
.quota-card span { font-size: 18px; font-weight: bold; color: #007bff; }
.table-leave { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 12px; }
.table-leave th, .table-leave td { border: 1px solid #dee2e6; padding: 7px 5px; text-align: center; vertical-align: middle; }
.table-leave th { background: #f8f9fa; }
.status-badge { display: inline-block; white-space: nowrap; font-weight: bold; }
.btn-nav { display: inline-block; padding: 9px 16px; background: #007bff; color: #fff; text-decoration: none; border-radius: 6px; font-size: 13px; margin: 4px; font-weight: bold; }
.btn-edit { background: #ffc107; color: #333; border: none; padding: 8px 15px; border-radius: 6px; cursor: pointer; font-weight: bold; font-size: 13px; margin-top: 10px; }
.btn-primary-action { background: #198754; color: #fff; border: none; padding: 10px 18px; border-radius: 6px; cursor: pointer; font-weight: bold; font-size: 14px; }
.btn-secondary-action { background: #0d6efd; color: #fff; border: none; padding: 10px 18px; border-radius: 6px; cursor: pointer; font-weight: bold; font-size: 14px; }
.modal { display: none; position: fixed; z-index: 99; left: 0; top: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); }
.modal-content { background: #fff; margin: 3% auto; padding: 20px; width: 90%; max-width: 450px; border-radius: 8px; max-height: 90vh; overflow-y: auto; }
.form-group { margin-bottom: 12px; }
.form-group label { display: block; font-size: 13px; font-weight: bold; margin-bottom: 4px; }
.form-group input, .form-group textarea, .form-group select { width: 100%; padding: 8px; box-sizing: border-box; border: 1px solid #ccc; border-radius: 4px; font-family: 'Sarabun', sans-serif; }
.alert { padding: 10px; border-radius: 6px; margin-bottom: 15px; font-size: 13px; text-align: center; }
.alert-success { background: #d4edda; color: #155724; }
.alert-danger { background: #f8d7da; color: #721c24; }
.alert-warning { background: #fff3cd; color: #664d03; }
CSS;
}
