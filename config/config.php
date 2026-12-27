<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/config.php';

function sendLinePushNotification(string $toUserId, string $message, ?string $bearerToken = null): bool
{
    $token = trim((string)($bearerToken ?: getenv('LINE_CHANNEL_ACCESS_TOKEN') ?: LINE_CHANNEL_ACCESS_TOKEN));
    if ($token === '' || trim($toUserId) === '' || trim($message) === '') {
        return false;
    }

    $payload = json_encode([
        'to' => trim($toUserId),
        'messages' => [
            ['type' => 'text', 'text' => $message],
        ],
    ], JSON_UNESCAPED_UNICODE);

    if ($payload === false) {
        return false;
    }

    $ch = curl_init('https://api.line.me/v2/bot/message/push');
    if ($ch === false) {
        return false;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
        ],
    ]);

    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $httpCode < 200 || $httpCode >= 300) {
        error_log("LINE push failed (HTTP {$httpCode}): " . (string)$resp);
        return false;
    }

    return true;
}
