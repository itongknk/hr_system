<?php
// HR_BLOCK_TEST_ENDPOINT
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
require_once __DIR__ . '/config/config.php';

// ดึง Token จากตาราง settings
$stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'line_access_token' LIMIT 1");
$stmt->execute();
$access_token = $stmt->fetchColumn();

if (empty($access_token)) {
    die("❌ ยังไม่ได้กำหนดค่า LINE Access Token ในฐานข้อมูล");
}

// ทดสอบยิง API ไปยัง LINE Bot Info เพื่อเช็คว่า Token ถูกต้องหรือไม่
$ch = curl_init('https://api.line.me/v2/bot/info');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Authorization: Bearer ' . $access_token
]);

$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURL_HTTP_CODE);
curl_close($ch);

echo "<h3>ผลการทดสอบการเชื่อมต่อ LINE API:</h3>";
if ($http_code === 200) {
    echo "<p style='color:green; font-weight:bold;'>✅ เชื่อมต่อ LINE API สำเร็จ! (HTTP Status: 200)</p>";
    echo "<pre>" . htmlspecialchars($response) . "</pre>";
} else {
    echo "<p style='color:red; font-weight:bold;'>❌ การเชื่อมต่อล้มเหลว (HTTP Status: {$http_code})</p>";
    echo "<pre>" . htmlspecialchars($response) . "</pre>";
}