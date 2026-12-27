<?php
declare(strict_types=1);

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
            if ($orgToken !== '') { $token = $orgToken; }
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

    $ch = curl_init('https://line.me');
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