<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/line_notifier.php';
require_once __DIR__ . '/../includes/config.php';

function getLineEnv(string $key): string {
    $v = getenv($key);
    if ($v !== false && $v !== '') { return trim($v); }
    foreach (@file(dirname(__DIR__) . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if (str_starts_with($line, $key . '=')) {
            return trim(substr($line, strlen($key) + 1), " \t\n\r\0\x0B\"'");
        }
    }
    return '';
}

$proto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http')));
$host  = (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost:8082');
$baseUrl = $proto . '://' . $host;

if (isset($_GET['line_login_token']) && is_string($_GET['line_login_token'])) {
    $rawToken = trim($_GET['line_login_token']);
    if (preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
        $tokenHash = hash('sha256', $rawToken);
        $st = $pdo->prepare("SELECT t.expires_at, t.used_at, e.*, o.is_active AS org_active, o.status AS org_status, o.trial_ends_at AS org_trial_ends_at FROM line_login_tokens t JOIN employees e ON e.line_user_id = t.line_user_id AND e.organization_id = t.organization_id JOIN organizations o ON o.id = e.organization_id WHERE t.token_hash = :th LIMIT 1");
        $st->execute([':th' => $tokenHash]);
        $row = $st->fetch();
        /* ORG_TRIAL_WEBHOOK_GUARD_V1 */
        $orgStatusTok = strtolower((string)($row['org_status'] ?? ''));
        $trialExpTok = ($orgStatusTok === 'trial' && !empty($row['org_trial_ends_at']) && strtotime((string)$row['org_trial_ends_at']) < time());
        if ($row && $row['org_active'] && $orgStatusTok !== 'suspended' && $orgStatusTok !== 'expired' && !$trialExpTok && $row['status'] === 'active' && strtotime((string)$row['expires_at']) >= time()) {
            if (empty($row['used_at'])) {
                $pdo->prepare("UPDATE line_login_tokens SET used_at = NOW() WHERE token_hash = :th")->execute([':th' => $tokenHash]);
            }
            session_regenerate_id(true);
            $_SESSION['employee_id'] = (string)$row['id'];
            $_SESSION['organization_id'] = (string)$row['organization_id'];
            $_SESSION['line_user_id'] = (string)$row['line_user_id'];
            $_SESSION['role_code'] = (string)$row['role_code'];
            $_SESSION['full_name'] = (string)$row['full_name'];
            $redirect = trim((string)($_GET['redirect'] ?? ''));
            if ($redirect === '' || str_contains($redirect, '://')) {
                $isAdmin = in_array((string)$row['role_code'], ['super_admin', 'executive', 'org_admin', 'hr', 'branch_manager', 'manager'], true);
                $redirect = $isAdmin ? '/admin/dashboard.php' : '/user/timeclock.php';
            }
            header('Location: ' . $redirect);
            exit;
        }
    }
    http_response_code(403);
    exit('Link expired or invalid.');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(200); echo 'OK'; exit;
}

$rawBody = (string)file_get_contents('php://input');
$secret  = getLineEnv('LINE_CHANNEL_SECRET');
if ($secret !== '') {
    $sig  = (string)($_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '');
    $calc = base64_encode(hash_hmac('sha256', $rawBody, $secret, true));
    if ($sig === '' || !hash_equals($calc, $sig)) {
        http_response_code(401); exit;
    }
}

$data = json_decode($rawBody, true);
foreach (($data['events'] ?? []) as $event) {
    $replyToken = (string)($event['replyToken'] ?? '');
    $lineUid    = (string)($event['source']['userId'] ?? '');
    if ($lineUid === '' || $replyToken === '') { continue; }

    $messages = [];
    $resolvedOrgId = null;
    try {
        $stEmp = $pdo->prepare("SELECT e.*, o.name AS org_name, o.status AS org_status, o.trial_ends_at AS org_trial_ends_at FROM employees e JOIN organizations o ON o.id = e.organization_id WHERE e.line_user_id = :lid AND COALESCE(o.is_active, true) = true ORDER BY CASE WHEN e.status = 'active' THEN 0 ELSE 1 END, e.created_at DESC LIMIT 1");
        $stEmp->execute([':lid' => $lineUid]);
        $emp = $stEmp->fetch();
        if (is_array($emp) && !empty($emp['organization_id'])) { $resolvedOrgId = (string)$emp['organization_id']; }

        if (!$emp) {
            $messages[] = [
                'type' => 'flex',
                'altText' => 'ลงทะเบียนใช้งานระบบ HR & ลงเวลา',
                'contents' => [
                    'type' => 'bubble',
                    'header' => ['type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#0D6EFD', 'contents' => [
                        ['type' => 'text', 'text' => 'HR & TIME ATTENDANCE', 'color' => '#FFFFFF', 'weight' => 'bold', 'size' => 'sm']
                    ]],
                    'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [
                        ['type' => 'text', 'text' => 'ยินดีต้อนรับสู่ระบบ HR', 'weight' => 'bold', 'size' => 'lg'],
                        ['type' => 'text', 'text' => 'กรุณาเลือกช่องทางการลงทะเบียนด้านล่างครับ', 'size' => 'xs', 'color' => '#666666', 'wrap' => true]
                    ]],
                    'footer' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [
                        ['type' => 'button', 'style' => 'primary', 'color' => '#198754', 'action' => ['type' => 'uri', 'label' => 'ลงทะเบียนพนักงานใหม่', 'uri' => "{$baseUrl}/register.php?userid={$lineUid}"]],
                        ['type' => 'button', 'style' => 'secondary', 'action' => ['type' => 'uri', 'label' => 'สมัครเปิดองค์กรใหม่', 'uri' => "{$baseUrl}/public/apply_organization.php?userid={$lineUid}"]]
                    ]]
                ]
            ];
        } elseif (in_array(strtolower((string)($emp['org_status'] ?? '')), ['suspended', 'expired'], true) || (strtolower((string)($emp['org_status'] ?? '')) === 'trial' && !empty($emp['org_trial_ends_at']) && strtotime((string)$emp['org_trial_ends_at']) < time())) {
            $messages[] = ['type' => 'text', 'text' => "องค์กร {$emp['org_name']} หมดอายุการใช้งานหรือถูกระงับชั่วคราว กรุณาติดต่อผู้ดูแลระบบครับ"];
        } elseif ($emp['status'] !== 'active') {
            $messages[] = ['type' => 'text', 'text' => "บัญชีของคุณ ({$emp['full_name']}) อยู่ระหว่างรอฝ่ายบุคคล (HR) อนุมัติสิทธิ์ครับ"];
        } else {
            $rawToken  = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);
            $expiresAt = date('Y-m-d H:i:s', time() + 900);
            if (strtolower((string)($emp['status'] ?? '')) !== 'active') { continue; }
            $pdo->prepare("INSERT INTO line_login_tokens (organization_id, line_user_id, token_hash, expires_at) VALUES (:oid, :lid, :th, :exp)")
                ->execute([':oid' => $emp['organization_id'], ':lid' => $lineUid, ':th' => $tokenHash, ':exp' => $expiresAt]);

            $role = (string)$emp['role_code'];
            $isAdmin = in_array($role, ['super_admin', 'executive', 'org_admin', 'hr', 'branch_manager', 'manager'], true);
            $baseLogin = "{$baseUrl}/api/line-webhook.php?line_login_token={$rawToken}&redirect=";

            $buttons = [
                ['type' => 'button', 'style' => 'primary', 'color' => '#198754', 'action' => ['type' => 'uri', 'label' => 'ลงเวลาเข้า-ออกงาน', 'uri' => $baseLogin . urlencode('/user/timeclock.php')]],
                ['type' => 'button', 'style' => 'primary', 'color' => '#0D6EFD', 'action' => ['type' => 'uri', 'label' => 'ยื่นใบลาออนไลน์', 'uri' => $baseLogin . urlencode('/user/leave_request.php')]],
            ];
            if ($isAdmin) {
                $buttons[] = ['type' => 'button', 'style' => 'primary', 'color' => '#FD7E14', 'action' => ['type' => 'uri', 'label' => 'แดชบอร์ด Admin / HR', 'uri' => $baseLogin . urlencode('/admin/dashboard.php')]];
                if (in_array($role, ['super_admin', 'org_admin', 'hr'], true)) {
                    $buttons[] = ['type' => 'button', 'style' => 'secondary', 'action' => ['type' => 'uri', 'label' => 'ตั้งค่าองค์กร / อนุมัติพนักงาน', 'uri' => $baseLogin . urlencode('/admin/org_settings.php')]];
                }
            }
            if ($role === 'super_admin') {
                $buttons[] = ['type' => 'button', 'style' => 'secondary', 'action' => ['type' => 'uri', 'label' => 'จัดการองค์กร / คำขอเปิดองค์กร', 'uri' => $baseLogin . urlencode('/admin/manage_organizations.php')]];
            }
            $buttons[] = ['type' => 'button', 'style' => 'secondary', 'action' => ['type' => 'uri', 'label' => 'สมัครเปิดองค์กรใหม่', 'uri' => "{$baseUrl}/public/apply_organization.php?userid={$lineUid}"]];
            if (false) {
            }

            $messages[] = [
                'type' => 'flex',
                'altText' => 'เมนูหลักระบบ HR & ลงเวลา',
                'contents' => [
                    'type' => 'bubble',
                    'header' => ['type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#1E293B', 'contents' => [
                        ['type' => 'text', 'text' => (string)$emp['org_name'], 'color' => '#94A3B8', 'size' => 'xs'],
                        ['type' => 'text', 'text' => (string)$emp['full_name'], 'color' => '#FFFFFF', 'weight' => 'bold', 'size' => 'md']
                    ]],
                    'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [
                        ['type' => 'text', 'text' => 'เลือกเมนูที่ต้องการใช้งาน (ลิงก์มีอายุ 15 นาที)', 'size' => 'xs', 'color' => '#64748B', 'wrap' => true]
                    ]],
                    'footer' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => $buttons]
                ]
            ];
        }
    } catch (Throwable $e) {
        $messages[] = function_exists('hrBuildFlexMessage') ? hrBuildFlexMessage('เกิดข้อผิดพลาดในระบบ', 'SYSTEM ERROR', [['label' => 'รายละเอียด', 'value' => $e->getMessage()]], '#DC2626') : ['type' => 'text', 'text' => 'System error: ' . $e->getMessage()];
    }

    $orgToken = (!empty($resolvedOrgId) && function_exists('hrResolveLineToken')) ? hrResolveLineToken($pdo, (string)$resolvedOrgId) : '';
    $token = $orgToken !== '' ? $orgToken : getLineEnv('LINE_CHANNEL_ACCESS_TOKEN');
    if (!empty($messages) && $token !== '') {
        $payload = json_encode(['replyToken' => $replyToken, 'messages' => $messages], JSON_UNESCAPED_UNICODE);
        $ch = curl_init('https://' . 'api.line.me/v2/bot/message/reply');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
        ]);
        curl_exec($ch);
        curl_close($ch);
    }
}
http_response_code(200);
echo 'OK';