<?php
declare(strict_types=1);


function hrEncryptLineChannelToken(string $plainToken): string
{
    $plainToken = trim($plainToken);
    if ($plainToken === '') {
        return '';
    }
    if (str_starts_with($plainToken, 'enc:v1:')) {
        return $plainToken;
    }
    $keySrc = defined('LINE_TOKEN_ENC_KEY') ? (string)LINE_TOKEN_ENC_KEY : (string)(getenv('LINE_TOKEN_ENC_KEY') ?: getenv('APP_KEY') ?: '');
    if ($keySrc === '' || !function_exists('openssl_encrypt')) {
        throw new RuntimeException('hrEncryptLineChannelToken: missing key or openssl');
    }
    $iv  = random_bytes(12);
    $tag = '';
    $key = hash('sha256', $keySrc, true);
    $ct  = openssl_encrypt($plainToken, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if (!is_string($ct) || $ct === '' || strlen($tag) !== 16) {
        throw new RuntimeException('hrEncryptLineChannelToken: encrypt failed');
    }
    return 'enc:v1:' . base64_encode($iv . $tag . $ct);
}

function hrDecryptLineChannelToken(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (!str_starts_with($raw, 'enc:v1:')) {
        return $raw;
    }
    $keySrc = defined('LINE_TOKEN_ENC_KEY') ? (string)LINE_TOKEN_ENC_KEY : (string)(getenv('LINE_TOKEN_ENC_KEY') ?: getenv('APP_KEY') ?: '');
    if ($keySrc === '' || !function_exists('openssl_decrypt')) {
        error_log('hrDecryptLineChannelToken: missing key or openssl');
        return '';
    }
    $blob = base64_decode(substr($raw, 7), true);
    if ($blob === false || strlen($blob) < 29) {
        return '';
    }
    $iv  = substr($blob, 0, 12);
    $tag = substr($blob, 12, 16);
    $ct  = substr($blob, 28);
    $key = hash('sha256', $keySrc, true);
    $pt  = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return is_string($pt) ? trim($pt) : '';
}

function hrResolveLineToken(PDO $pdo, ?string $orgId): string
{
    $token = defined('LINE_CHANNEL_ACCESS_TOKEN') ? trim((string)LINE_CHANNEL_ACCESS_TOKEN) : '';
    if ($token === '') {
        foreach (@file(dirname(__DIR__) . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, 'LINE_CHANNEL_ACCESS_TOKEN=')) {
                $token = trim(substr($line, 26), " \t\n\r\0\x0B\"'");
                break;
            }
        }
    }
    if ($orgId !== null && $orgId !== '') {
        try {
            $st = $pdo->prepare(
                "SELECT channel_token_enc FROM organization_line_channels
                 WHERE organization_id = :oid AND is_active = true
                 ORDER BY is_primary DESC, created_at ASC LIMIT 1"
            );
            $st->execute([':oid' => $orgId]);
            $orgToken = trim((string)$st->fetchColumn());
            $decToken = hrDecryptLineChannelToken($orgToken); if ($decToken !== '') { $token = $decToken; }
        } catch (Throwable $e) {
            error_log('hrResolveLineToken error: ' . $e->getMessage());
        }
    }
    return $token;
}

function hrSendLineMessages(PDO $pdo, ?string $orgId, string $toLineUserId, array $messages): bool
{
    $toLineUserId = trim($toLineUserId);
    if ($toLineUserId === '' || empty($messages)) { return false; }

    $token = hrResolveLineToken($pdo, $orgId);
    if ($token === '') { return false; }

    $payload = json_encode(['to' => $toLineUserId, 'messages' => $messages], JSON_UNESCAPED_UNICODE);
    if ($payload === false) { return false; }

    $ch = curl_init('https://api.line.me/v2/bot/message/push');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=utf-8', 'Authorization: Bearer ' . $token],
    ]);
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($res !== false && $code >= 200 && $code < 300);
}

function hrSendLinePush(PDO $pdo, ?string $orgId, string $toLineUserId, string $messageText): bool
{
    $messageText = trim($messageText);
    if ($messageText === '') { return false; }
    return hrSendLineMessages($pdo, $orgId, $toLineUserId, [['type' => 'text', 'text' => $messageText]]);
}

function hrSendLineFlex(
    PDO $pdo,
    ?string $orgId,
    string $toLineUserId,
    string $headerTitle,
    string $headerColor,
    string $mainTitle,
    array $rows,
    ?string $btnLabel = null,
    ?string $btnUrl = null
): bool {
    $bodyContents = [
        ['type' => 'text', 'text' => $mainTitle, 'weight' => 'bold', 'size' => 'md', 'wrap' => true],
        ['type' => 'separator', 'margin' => 'md'],
    ];

    $infoBox = ['type' => 'box', 'layout' => 'vertical', 'margin' => 'md', 'spacing' => 'sm', 'contents' => []];
    foreach ($rows as $label => $val) {
        $infoBox['contents'][] = [
            'type' => 'box', 'layout' => 'baseline', 'spacing' => 'sm',
            'contents' => [
                ['type' => 'text', 'text' => (string)$label, 'color' => '#64748B', 'size' => 'xs', 'flex' => 3],
                ['type' => 'text', 'text' => (string)$val, 'color' => '#1E293B', 'size' => 'xs', 'weight' => 'bold', 'flex' => 5, 'wrap' => true],
            ]
        ];
    }
    $bodyContents[] = $infoBox;

    $bubble = [
        'type' => 'bubble',
        'header' => [
            'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => $headerColor,
            'contents' => [['type' => 'text', 'text' => $headerTitle, 'color' => '#FFFFFF', 'weight' => 'bold', 'size' => 'sm']]
        ],
        'body' => ['type' => 'box', 'layout' => 'vertical', 'contents' => $bodyContents],
    ];

    if ($btnLabel !== null && $btnUrl !== null && $btnUrl !== '') {
        $bubble['footer'] = [
            'type' => 'box', 'layout' => 'vertical',
            'contents' => [[
                'type' => 'button', 'style' => 'primary', 'color' => $headerColor, 'height' => 'sm',
                'action' => ['type' => 'uri', 'label' => $btnLabel, 'uri' => $btnUrl]
            ]]
        ];
    }

    return hrSendLineMessages($pdo, $orgId, $toLineUserId, [[
        'type'     => 'flex',
        'altText'  => $headerTitle . ': ' . $mainTitle,
        'contents' => $bubble,
    ]]);
}

function hrBuildFlexMessage(string $title, string $statusText, array $rows, string $accentColor = '#1E3A8A', ?string $altText = null): array
{
    $bodyContents = [];
    foreach ($rows as $row) {
        $label = (string)($row['label'] ?? '');
        $value = (string)($row['value'] ?? '');
        if ($label === '' && $value === '') {
            continue;
        }
        $bodyContents[] = [
            'type' => 'box',
            'layout' => 'baseline',
            'spacing' => 'sm',
            'contents' => [
                [
                    'type' => 'text',
                    'text' => $label,
                    'color' => '#64748B',
                    'size' => 'sm',
                    'flex' => 4,
                    'wrap' => true,
                ],
                [
                    'type' => 'text',
                    'text' => $value,
                    'color' => '#0F172A',
                    'size' => 'sm',
                    'flex' => 6,
                    'wrap' => true,
                ],
            ],
        ];
    }

    $safeAlt = $altText !== null && trim($altText) !== ''
        ? mb_substr(trim($altText), 0, 380)
        : mb_substr(trim($title . ' - ' . $statusText), 0, 380);

    return [
        'type' => 'flex',
        'altText' => $safeAlt,
        'contents' => [
            'type' => 'bubble',
            'size' => 'mega',
            'header' => [
                'type' => 'box',
                'layout' => 'vertical',
                'backgroundColor' => $accentColor,
                'paddingAll' => '16px',
                'contents' => [
                    [
                        'type' => 'text',
                        'text' => $statusText,
                        'color' => '#E2E8F0',
                        'size' => 'xs',
                        'weight' => 'bold',
                    ],
                    [
                        'type' => 'text',
                        'text' => $title,
                        'color' => '#FFFFFF',
                        'size' => 'lg',
                        'weight' => 'bold',
                        'wrap' => true,
                        'margin' => 'xs',
                    ],
                ],
            ],
            'body' => [
                'type' => 'box',
                'layout' => 'vertical',
                'spacing' => 'md',
                'paddingAll' => '16px',
                'contents' => $bodyContents,
            ],
            'footer' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '12px',
                'contents' => [
                    [
                        'type' => 'text',
                        'text' => 'HR System Notification',
                        'color' => '#94A3B8',
                        'size' => 'xs',
                        'align' => 'center',
                    ],
                ],
            ],
        ],
    ];
}
