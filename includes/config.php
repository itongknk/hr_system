<?php
declare(strict_types=1);

// โหลดค่าจากไฟล์ .env อัตโนมัติ
$dotEnvFile = dirname(__DIR__) . '/.env';
if (is_file($dotEnvFile)) {
    foreach (file($dotEnvFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) { continue; }
        list($k, $v) = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v, " \t\n\r\0\x0B\"'");
        if ($k !== '' && (getenv($k) === false || getenv($k) === '')) {
            putenv($k . '=' . $v);
            $_ENV[$k] = $v;
        }
    }
}

if (session_status() === PHP_SESSION_NONE) {
    $forwardedProto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    $isHttps = ($forwardedProto === 'https')
        || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

date_default_timezone_set((string)(getenv('TZ') ?: 'Asia/Bangkok'));

define('DB_DRIVER', strtolower((string)(getenv('DB_DRIVER') ?: 'pgsql')));
define('DB_HOST', (string)(getenv('DB_HOST') ?: 'hr_postgres'));
define('DB_PORT', (string)(getenv('DB_PORT') ?: (DB_DRIVER === 'pgsql' ? '5432' : '3306')));
define('DB_NAME', (string)(getenv('DB_NAME') ?: 'hr_system_db'));
define('DB_USER', (string)(getenv('DB_USER') ?: 'hr_user'));
define('DB_PASS', (string)(getenv('DB_PASS') ?: ''));
define('DB_CHARSET', 'utf8');

define('APP_NAME', 'ระบบจัดการงานบุคคลและลงเวลาทำงาน');
define('UPLOAD_BASE_DIR', dirname(__DIR__) . '/uploads');
define('EXPORT_TMP_DIR', is_dir('/tmp/hr_exports') ? '/tmp/hr_exports' : (dirname(__DIR__) . '/storage/exports_tmp'));

if (!defined('LINE_CHANNEL_ACCESS_TOKEN')) {
    define('LINE_CHANNEL_ACCESS_TOKEN', (string)(getenv('LINE_CHANNEL_ACCESS_TOKEN') ?: ''));
}

try {
    if (DB_DRIVER === 'pgsql') {
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', DB_HOST, DB_PORT, DB_NAME);
    } else {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
    }

    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    if (DB_DRIVER === 'pgsql') {
        $pdo->exec("SET TIME ZONE 'Asia/Bangkok'");
    }
    $conn = $pdo;
} catch (PDOException $e) {
    error_log('Database Connection Error: ' . $e->getMessage());
    http_response_code(500);
    exit('ไม่สามารถเชื่อมต่อฐานข้อมูลได้ กรุณาติดต่อผู้ดูแลระบบ');
}

require_once __DIR__ . '/audit.php';

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function verify_csrf(?string $token = null): bool
{
    $submitted = $token ?? ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (empty($_SESSION['csrf_token']) || !is_string($submitted) || $submitted === '') {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $submitted);
}

function require_csrf(): void
{
    if (!verify_csrf()) {
        http_response_code(403);
        exit('Invalid or expired CSRF token.');
    }
}

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function dbGetColumns(PDO $pdo, string $table): array {
    $st = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = :t");
    $st->execute([':t' => $table]);
    return $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
}
function dbPickColumn(PDO $pdo, string $table, array $candidates): ?string {
    $cols = dbGetColumns($pdo, $table);
    foreach ($candidates as $c) {
        if (in_array($c, $cols, true)) { return $c; }
    }
    return null;
}
function dbPickTable(PDO $pdo, array $candidates): ?string {
    foreach ($candidates as $t) {
        $st = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = :t LIMIT 1");
        $st->execute([':t' => $t]);
        if ($st->fetchColumn()) { return $t; }
    }
    return null;
}