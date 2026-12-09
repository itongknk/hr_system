<?php
declare(strict_types=1);

/**
 * Google Drive Service Account Helper (Pure PHP + OpenSSL + cURL)
 * ใช้ JWT RS256 แลก OAuth2 Access Token และอัปโหลดไฟล์ CSV/รายงานเข้า Google Drive Folder
 */

if (!function_exists('base64UrlEncode')) {
    function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

function getGoogleDriveAccessToken(string $serviceAccountJson): string
{
    $sa = json_decode($serviceAccountJson, true);
    if (!is_array($sa) || empty($sa['client_email']) || empty($sa['private_key'])) {
        throw new RuntimeException('ข้อมูล Google Service Account JSON ไม่ถูกต้องหรือไม่ครบถ้วน (ต้องมี client_email และ private_key)');
    }

    $tokenUri = (string)($sa['token_uri'] ?? 'https://oauth2.googleapis.com/token');
    $now = time();

    $header = base64UrlEncode((string)json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claimSet = base64UrlEncode((string)json_encode([
        'iss'   => (string)$sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/drive.file',
        'aud'   => $tokenUri,
        'iat'   => $now,
        'exp'   => $now + 3600,
    ]));

    $unsignedJwt = $header . '.' . $claimSet;
    $signature = '';
    $privateKey = openssl_pkey_get_private((string)$sa['private_key']);
    if ($privateKey === false) {
        throw new RuntimeException('ไม่สามารถอ่าน Private Key ของ Google Service Account ได้');
    }

    $signed = openssl_sign($unsignedJwt, $signature, $privateKey, OPENSSL_ALGO_SHA256);
    if (!$signed) {
        throw new RuntimeException('สร้างลายเซ็น JWT สำหรับ Google Drive ไม่สำเร็จ');
    }

    $jwt = $unsignedJwt . '.' . base64UrlEncode($signature);

    $ch = curl_init($tokenUri);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]),
    ]);
    $rawResp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($rawResp === false || $httpCode >= 400) {
        throw new RuntimeException('ขอ Access Token จาก Google ไม่สำเร็จ (HTTP ' . $httpCode . '): ' . ($curlErr !== '' ? $curlErr : (string)$rawResp));
    }

    $tokenData = json_decode((string)$rawResp, true);
    if (!is_array($tokenData) || empty($tokenData['access_token'])) {
        throw new RuntimeException('Google ไม่ได้ส่ง access_token กลับมา');
    }

    return (string)$tokenData['access_token'];
}

function uploadContentToGoogleDrive(
    string $serviceAccountJson,
    string $folderId,
    string $fileName,
    string $content,
    string $mimeType = 'text/csv; charset=UTF-8'
): array {
    $accessToken = getGoogleDriveAccessToken($serviceAccountJson);

    $metadata = ['name' => $fileName];
    $cleanFolderId = trim($folderId);
    if ($cleanFolderId !== '') {
        $metadata['parents'] = [$cleanFolderId];
    }

    $boundary = 'hr_system_drive_' . bin2hex(random_bytes(12));
    $body = "--{$boundary}\r\n"
          . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
          . json_encode($metadata, JSON_UNESCAPED_UNICODE) . "\r\n"
          . "--{$boundary}\r\n"
          . "Content-Type: {$mimeType}\r\n\r\n"
          . $content . "\r\n"
          . "--{$boundary}--";

    $uploadUrl = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&supportsAllDrives=true&fields=id,name,webViewLink';
    $ch = curl_init($uploadUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: multipart/related; boundary=' . $boundary,
            'Content-Length: ' . strlen($body),
        ],
        CURLOPT_POSTFIELDS     => $body,
    ]);

    $rawResp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($rawResp === false || $httpCode >= 400) {
        throw new RuntimeException('อัปโหลดไฟล์เข้า Google Drive ไม่สำเร็จ (HTTP ' . $httpCode . '): ' . ($curlErr !== '' ? $curlErr : (string)$rawResp));
    }

    $result = json_decode((string)$rawResp, true);
    if (!is_array($result) || empty($result['id'])) {
        throw new RuntimeException('อัปโหลดสำเร็จบางส่วนแต่ไม่ได้รับข้อมูลไฟล์กลับจาก Google Drive');
    }

    $fileId = (string)$result['id'];
    return [
        'id'          => $fileId,
        'name'        => (string)($result['name'] ?? $fileName),
        'webViewLink' => (string)($result['webViewLink'] ?? ('https://drive.google.com/file/d/' . $fileId . '/view')),
    ];
}
