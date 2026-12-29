<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$configPath = file_exists(__DIR__ . '/../config/config.php')
    ? __DIR__ . '/../config/config.php'
    : __DIR__ . '/config.php';

if (file_exists($configPath)) {
    require_once $configPath;
}

if (!isset($pdo) && isset($conn) && $conn instanceof PDO) {
    $pdo = $conn;
}

if (!($pdo instanceof PDO)) {
    $host     = defined('DB_HOST') ? (string)DB_HOST : '127.0.0.1';
    $dbname   = defined('DB_NAME') ? (string)DB_NAME : 'company_db';
    $username = defined('DB_USER') ? (string)DB_USER : 'root';
    $password = defined('DB_PASS') ? (string)DB_PASS : '';
    $charset  = defined('DB_CHARSET') ? (string)DB_CHARSET : 'utf8mb4';

    try {
        $dsn = "mysql:host={$host};dbname={$dbname};charset={$charset}";
        $pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (Throwable $e) {
        error_log('Database connection error in auth_check.php: ' . $e->getMessage());
        http_response_code(500);
        exit('เกิดข้อผิดพลาดในการเชื่อมต่อฐานข้อมูล');
    }
}

function getBasePath(): string
{
    if (defined('BASE_URL') && trim((string)BASE_URL) !== '') {
        return rtrim((string)BASE_URL, '/');
    }

    $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    foreach (['/admin/', '/user/', '/api/', '/includes/', '/config/'] as $segment) {
        $pos = strpos($scriptName, $segment);
        if ($pos !== false) {
            return substr($scriptName, 0, $pos);
        }
    }

    $dir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/.');
    return $dir === '/' ? '' : $dir;
}

function getUrl(string $path = ''): string
{
    $base = getBasePath();
    $cleanPath = ltrim($path, '/');
    if ($cleanPath === '') {
        return ($base === '' ? '' : $base) . '/';
    }
    return ($base === '' ? '' : $base) . '/' . $cleanPath;
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrf(?string $token, bool $jsonMode = false): void
{
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '' || !is_string($token) || !hash_equals($sessionToken, $token)) {
        if ($jsonMode) {
            http_response_code(419);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => 'CSRF token ไม่ถูกต้องหรือหมดอายุ'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        http_response_code(419);
        exit('คำขอไม่ถูกต้อง (CSRF token ไม่ตรงกัน)');
    }
}

function getCurrentUser(?PDO $pdo = null): ?array
{
    global $pdo;
    if (!($pdo instanceof PDO)) {
        return null;
    }

    $lineUserId = trim((string)($_SESSION['line_user_id'] ?? ''));
    if ($lineUserId === '') {
        return null;
    }

    static $cachedUser = null;
    static $cachedForId = '';
    if ($cachedUser !== null && $cachedForId === $lineUserId) {
        return $cachedUser;
    }

    try {
        $sessOrg = trim((string)($_SESSION['organization_id'] ?? ''));
        if ($sessOrg !== '') {
            $stmt = $pdo->prepare('SELECT * FROM employees WHERE line_user_id = :line_id AND organization_id = :oid LIMIT 1');
            $stmt->execute([':line_id' => $lineUserId, ':oid' => $sessOrg]);
        } else {
            $stmt = $pdo->prepare("SELECT * FROM employees WHERE line_user_id = :line_id ORDER BY CASE WHEN LOWER(COALESCE(status,'')) = 'active' THEN 0 ELSE 1 END, created_at DESC LIMIT 1");
            $stmt->execute([':line_id' => $lineUserId]);
        }
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            return null;
        }

        $rawRole = (string)($user['role_code'] ?? $user['role'] ?? 'employee');
        $user['role'] = function_exists('hrNormalizeRole') ? hrNormalizeRole($rawRole) : strtolower(trim($rawRole));
        $user['role_code'] = (string)($user['role_code'] ?? $user['role']);
        $user['status'] = trim((string)($user['status'] ?? 'Pending'));

        $_SESSION['line_user_id']    = (string)$user['line_user_id'];
        $_SESSION['employee_id']     = $user['id'] ?? null;
        $_SESSION['role']            = $user['role'];
        $_SESSION['user_role']       = $user['role'];
        $_SESSION['employee_status'] = $user['status'];

        $cachedUser = $user;
        $cachedForId = $lineUserId;
        return $user;
    } catch (Throwable $e) {
        error_log('getCurrentUser error: ' . $e->getMessage());
        return null;
    }
}

function requireEmployeeAuth(?PDO $pdo = null, bool $jsonMode = false): array
{
    $user = getCurrentUser($pdo);
    if (!$user) {
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['line_user_id'])) {
            $_SESSION = [];
        }
        if ($jsonMode) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => 'กรุณาเข้าสู่ระบบก่อนใช้งาน'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Location: ' . getUrl('register.php?error=not_registered'));
        exit;
    }
    return $user;
}

function hasRole(array $allowedRoles, ?array $user = null): bool
{
    $role = '';
    if ($user !== null && isset($user['role'])) {
        $role = strtolower(trim((string)$user['role']));
    } else {
        $role = strtolower(trim((string)($_SESSION['role'] ?? $_SESSION['user_role'] ?? '')));
    }

    $normalized = array_map(static fn(string $r): string => strtolower(trim($r)), $allowedRoles);
    return $role !== '' && in_array($role, $normalized, true);
}

function checkAccess(array $allowedRoles, ?PDO $pdo = null, bool $jsonMode = false): array
{
    $user = requireEmployeeAuth($pdo, $jsonMode);
    if (!hasRole($allowedRoles, $user)) {
        if ($jsonMode) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'ok' => false, 'message' => 'ไม่มีสิทธิ์ดำเนินการ'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        http_response_code(403);
        exit('คุณไม่มีสิทธิ์เข้าถึงหน้านี้');
    }
    return $user;
}

function getBranchScope(array $user): array
{
    $role = strtolower(trim((string)($user['role'] ?? 'employee')));
    $branch = trim((string)($user['branch'] ?? ''));

    if (in_array($role, ['admin', 'hr', 'super_admin'], true)) {
        return [
            'all_branches' => true,
            'branch'       => $branch,
        ];
    }

    return [
        'all_branches' => false,
        'branch'       => $branch,
    ];
}

// บังคับตรวจสอบ Session เฉพาะเมื่อไม่ได้ประกาศ SKIP_AUTH_REDIRECT
if (!defined('SKIP_AUTH_REDIRECT') || !SKIP_AUTH_REDIRECT) {
    $currentAuthUser = requireEmployeeAuth($pdo, false);
    $currentStatus = strtolower(trim((string)($currentAuthUser['status'] ?? 'pending')));
    $currentScript = basename((string)($_SERVER['PHP_SELF'] ?? ''));
    if (!in_array($currentStatus, ['approved', 'active'], true) && !in_array($currentScript, ['register.php', 'register2.php', 'check_status.php'], true)) {
        header('Location: ' . getUrl('check_status.php'));
        exit;
    }
}
