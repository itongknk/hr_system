<?php
// download_attachment.php
declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';

$user = requireLogin($pdo, 'login.php');
$role = normalizeRole($user['role'] ?? 'employee');

$leaveId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$mode    = ($_GET['mode'] ?? 'inline') === 'download' ? 'attachment' : 'inline';

if ($leaveId <= 0) {
    http_response_code(400);
    exit('รหัสใบลาไม่ถูกต้อง');
}

// ค้นหาคอลัมน์ไฟล์แนบที่ตรงมาตรฐาน (รองรับทั้ง attachment_path, file_path, attachment)
$fileCol = dbPickColumn($pdo, 'leave_requests', ['attachment_path', 'file_path', 'attachment']);
if (!$fileCol) {
    http_response_code(500);
    exit('ไม่พบคอลัมน์เก็บไฟล์แนบในตาราง leave_requests');
}

$sql = "
    SELECT l.id, l.line_user_id, l.{$fileCol} AS attachment_file,
           e.id AS emp_id, e.branch_id
    FROM leave_requests l
    LEFT JOIN employees e ON e.line_user_id = l.line_user_id
    WHERE l.id = :id
    LIMIT 1
";
$stmt = $pdo->prepare($sql);
$stmt->execute([':id' => $leaveId]);
$row = $stmt->fetch();

if (!$row || empty($row['attachment_file'])) {
    http_response_code(404);
    exit('ไม่พบไฟล์แนบของรายการนี้');
}

// ตรวจสอบสิทธิ์การเข้าถึงไฟล์: เจ้าของใบลา หรือ Admin/HR หรือ Manager ประจำสาขา
$isOwner = (!empty($user['line_user_id']) && $user['line_user_id'] === $row['line_user_id']);
$canView = $isOwner;

if (!$canView && in_array($role, ['admin', 'hr', 'manager'], true)) {
    $allowedBranches = getAllowedBranchIds($pdo, $user);
    if ($allowedBranches === null) {
        $canView = true;
    } else {
        $targetBranch = (int)($row['branch_id'] ?? 0);
        $canView = ($targetBranch > 0 && in_array($targetBranch, $allowedBranches, true));
    }
}

if (!$canView) {
    http_response_code(403);
    exit('คุณไม่มีสิทธิ์เข้าถึงไฟล์แนบนี้');
}

// ป้องกัน Path Traversal
$rawPath = ltrim((string)$row['attachment_file'], '/\\');
$baseDir = realpath(UPLOAD_BASE_DIR);
$candidatePath = realpath(__DIR__ . '/' . $rawPath);

if (!$candidatePath && $baseDir) {
    $candidatePath = realpath($baseDir . '/' . basename($rawPath));
}

if (!$candidatePath || !is_file($candidatePath)) {
    http_response_code(404);
    exit('ไม่พบไฟล์ต้นฉบับบนเซิร์ฟเวอร์');
}

// ตรวจสอบว่าไฟล์อยู่ภายใต้โฟลเดอร์ uploads หรือโฟลเดอร์โปรเจกต์อย่างปลอดภัย
$projectRoot = realpath(__DIR__);
if ($projectRoot && strpos($candidatePath, $projectRoot) !== 0) {
    http_response_code(403);
    exit('เส้นทางไฟล์ไม่ปลอดภัย');
}

$mimeType = mime_content_type($candidatePath) ?: 'application/octet-stream';
$allowedMimes = [
    'image/jpeg', 'image/png', 'image/gif', 'image/webp',
    'application/pdf'
];
if (!in_array($mimeType, $allowedMimes, true)) {
    $mode = 'attachment';
}

$filename = basename($candidatePath);
header('Content-Type: ' . $mimeType);
header('Content-Disposition: ' . $mode . '; filename="' . rawurlencode($filename) . '"');
header('Content-Length: ' . filesize($candidatePath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');

readfile($candidatePath);
exit;
