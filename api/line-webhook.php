<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../config/config.php';

if (!isset($pdo) && isset($conn) && $conn instanceof PDO) {
    $pdo = $conn;
}

if (!($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Database connection not initialized');
}

function ensureLineLoginTokensTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS line_login_tokens (
            token VARCHAR(64) NOT NULL PRIMARY KEY,
            line_user_id VARCHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_line_user (line_user_id),
            INDEX idx_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

// รองรับการแลกโทเคนเข้าสู่ระบบเมื่อเปิดลิงก์จากแชต LINE
if (isset($_GET['line_login_token']) && is_string($_GET['line_login_token'])) {
    $token = trim($_GET['line_login_token']);
    if (preg_match('/^[a-f0-9]{64}$/', $token)) {
        try {
            ensureLineLoginTokensTable($pdo);

            $nowStr = date('Y-m-d H:i:s');
            $stmtTok = $pdo->prepare(
                'SELECT t.token, t.line_user_id, t.expires_at, t.used_at,
                        e.id, e.employee_code, e.full_name, e.department, e.branch, e.shift_id, e.role, e.status
                 FROM line_login_tokens t
                 INNER JOIN employees e ON e.line_user_id = t.line_user_id
                 WHERE t.token = :token
                 LIMIT 1'
            );
            $stmtTok->execute([':token' => $token]);
            $loginRow = $stmtTok->fetch(PDO::FETCH_ASSOC);

            if (
                $loginRow
                && strcasecmp(trim((string)($loginRow['status'] ?? '')), 'Approved') === 0
                && (string)($loginRow['expires_at'] ?? '') >= $nowStr
            ) {
                if (empty($loginRow['used_at'])) {
                    $stmtMark = $pdo->prepare(
                        'UPDATE line_login_tokens
                         SET used_at = :now
                         WHERE token = :token AND used_at IS NULL'
                    );
                    $stmtMark->execute([
                        ':now'   => $nowStr,
                        ':token' => $token,
                    ]);
                }

                if (session_status() === PHP_SESSION_NONE) {
                    session_start();
                }

                $role = strtolower(trim((string)($loginRow['role'] ?? 'employee')));
                $loginRow['role'] = $role;

                $_SESSION['line_user_id'] = (string)$loginRow['line_user_id'];
                $_SESSION['user']         = $loginRow;
                $_SESSION['role']         = $role;

                session_write_close();

                $redirectTo = in_array($role, ['admin', 'hr', 'manager'], true)
                    ? '../admin/index.php'
                    : '../user/profile.php';

                header('Location: ' . $redirectTo);
                exit;
            }
        } catch (Throwable $e) {
            error_log('line-webhook token login error: ' . $e->getMessage());
        }
    }

    header('Location: ../user/profile.php');
    exit;
}

$access_token   = '';
$channel_secret = '';

try {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('line_access_token', 'line_channel_secret')");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if ($row['setting_key'] === 'line_access_token') {
            $access_token = trim((string)$row['setting_value']);
        } elseif ($row['setting_key'] === 'line_channel_secret') {
            $channel_secret = trim((string)$row['setting_value']);
        }
    }
} catch (Throwable $e) {
    error_log('line-webhook settings fetch error: ' . $e->getMessage());
}

if ($access_token === '' && defined('LINE_ACCESS_TOKEN')) {
    $access_token = trim((string)LINE_ACCESS_TOKEN);
}
if ($channel_secret === '' && defined('LINE_CHANNEL_SECRET')) {
    $channel_secret = trim((string)LINE_CHANNEL_SECRET);
}

$rawBody = file_get_contents('php://input');
if ($rawBody === false || $rawBody === '') {
    http_response_code(400);
    exit('Empty body');
}

// ตรวจสอบลายเซ็นจาก LINE Messaging API หากมีการตั้งค่า Channel Secret
$signature = (string)($_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '');
if ($channel_secret !== '') {
    $expectedSig = base64_encode(hash_hmac('sha256', $rawBody, $channel_secret, true));
    if ($signature === '' || !hash_equals($expectedSig, $signature)) {
        http_response_code(401);
        exit('Invalid signature');
    }
}

$events = json_decode($rawBody, true);
if (!is_array($events) || empty($events['events']) || !is_array($events['events'])) {
    http_response_code(200);
    echo 'OK';
    exit;
}

ensureLineLoginTokensTable($pdo);

$isHttps = (
    (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || (isset($_SERVER['SERVER_PORT']) && (string)$_SERVER['SERVER_PORT'] === '443')
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
    || (isset($_SERVER['HTTP_CF_VISITOR']) && strpos((string)$_SERVER['HTTP_CF_VISITOR'], '"scheme":"https"') !== false)
);
$scheme   = $isHttps ? 'https' : 'http';
$host     = preg_replace('/[^A-Za-z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
$base_url = $scheme . '://' . $host . '/hr_system/';

foreach ($events['events'] as $event) {
    if (!is_array($event)) {
        continue;
    }

    $eventType   = (string)($event['type'] ?? '');
    $messageType = (string)($event['message']['type'] ?? '');
    $isTextMsg   = ($eventType === 'message' && $messageType === 'text');
    $isFollow    = ($eventType === 'follow');

    if (!$isTextMsg && !$isFollow) {
        continue;
    }

    $userId     = trim((string)($event['source']['userId'] ?? ''));
    $replyToken = trim((string)($event['replyToken'] ?? ''));

    if ($userId === '' || $replyToken === '') {
        continue;
    }

    try {
        $stmt = $pdo->prepare('SELECT id, full_name, status, role FROM employees WHERE line_user_id = :uid LIMIT 1');
        $stmt->execute([':uid' => $userId]);
        $emp = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$emp) {
            $register_link = $base_url . 'register.php?userid=' . urlencode($userId);
            $replyText = "📝 ยินดีต้อนรับสู่ระบบ HR ครับ\n"
                . "ดูเหมือนว่าคุณยังไม่ได้ลงทะเบียนในระบบ\n\n"
                . "🔗 กรุณากดลิงก์ด้านล่างเพื่อลงทะเบียนข้อมูลพนักงานใหม่:\n"
                . $register_link;
        } elseif (strcasecmp(trim((string)($emp['status'] ?? '')), 'Approved') !== 0) {
            $empName = (string)($emp['full_name'] ?? 'พนักงาน');
            $replyText = "⏳ สวัสดีครับคุณ {$empName}\n"
                . "บัญชีของคุณอยู่ระหว่างรอผู้ดูแลระบบอนุมัติสิทธิ์ กรุณารอสักครู่ครับ";
        } else {
            $empName = (string)($emp['full_name'] ?? 'พนักงาน');
            $nowStr  = date('Y-m-d H:i:s');

            // 1. ค้นหาโทเคนเดิมของ line_user_id นี้ที่ยังไม่ถูกใช้และยังไม่หมดอายุ
            $stmtFind = $pdo->prepare(
                'SELECT token FROM line_login_tokens
                 WHERE line_user_id = :uid
                   AND used_at IS NULL
                   AND expires_at > :now
                 ORDER BY created_at DESC
                 LIMIT 1'
            );
            $stmtFind->execute([
                ':uid' => $userId,
                ':now' => $nowStr,
            ]);
            $existingToken = $stmtFind->fetchColumn();

            if (is_string($existingToken) && $existingToken !== '') {
                $loginToken = $existingToken;
            } else {
                // 2. ล้างเฉพาะโทเคนที่หมดอายุแล้วของคนนี้ แล้วออกโทเคนใหม่ 1 รายการ
                $stmtDel = $pdo->prepare(
                    'DELETE FROM line_login_tokens
                     WHERE line_user_id = :uid
                       AND expires_at <= :now'
                );
                $stmtDel->execute([
                    ':uid' => $userId,
                    ':now' => $nowStr,
                ]);

                $loginToken = bin2hex(random_bytes(32));
                $expiresStr = date('Y-m-d H:i:s', time() + 900);

                $stmtIns = $pdo->prepare(
                    'INSERT INTO line_login_tokens (token, line_user_id, expires_at, created_at)
                     VALUES (:token, :uid, :expires_at, :created_at)'
                );
                $stmtIns->execute([
                    ':token'      => $loginToken,
                    ':uid'        => $userId,
                    ':expires_at' => $expiresStr,
                    ':created_at' => $nowStr,
                ]);
            }

            $dashboard_link = $base_url . 'api/line-webhook.php?line_login_token=' . urlencode($loginToken);
            $replyText = "👋 สวัสดีครับคุณ {$empName}!\n\n"
                . "🔗 คลิกเข้าสู่ระบบและหน้าโปรไฟล์พนักงาน:\n"
                . $dashboard_link;
        }
    } catch (Throwable $e) {
        error_log('line-webhook employee lookup error: ' . $e->getMessage());
        $replyText = '❌ เกิดข้อผิดพลาดในการตรวจสอบข้อมูล กรุณาลองใหม่อีกครั้งครับ';
    }

    sendLineReply($replyToken, $replyText, $access_token);
}

function sendLineReply(string $replyToken, string $messageText, string $access_token): void
{
    if ($access_token === '' || $replyToken === '' || $messageText === '') {
        return;
    }

    $payload = json_encode([
        'replyToken' => $replyToken,
        'messages'   => [
            [
                'type' => 'text',
                'text' => $messageText,
            ],
        ],
    ], JSON_UNESCAPED_UNICODE);

    if ($payload === false) {
        return;
    }

    $ch = curl_init('https://api.line.me/v2/bot/message/reply');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $access_token,
        ],
    ]);

    $res = curl_exec($ch);
    if ($res === false) {
        error_log('line-webhook curl error: ' . curl_error($ch));
    }
    curl_close($ch);
}

http_response_code(200);
echo 'OK';
