<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/rbac_guard.php';

$user = hrRequireLogin($pdo);
$attachmentId = trim((string)($_GET['id'] ?? ''));
if ($attachmentId === '') {
    http_response_code(400);
    exit('Missing attachment id');
}

$stmt = $pdo->prepare(
    'SELECT id, organization_id, employee_id, storage_path, original_name, mime_type
     FROM leave_attachments
     WHERE id = :id AND organization_id = :org_id
     LIMIT 1'
);
$stmt->execute([':id' => $attachmentId, ':org_id' => $user['organization_id']]);
$file = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$file) {
    http_response_code(404);
    exit('Attachment not found');
}

if (!hrCanAccessEmployeeSubdata($pdo, $user, (string)$file['employee_id'])) {
    http_response_code(403);
    exit('Forbidden');
}

$baseDir = realpath('/var/www/html/storage/attachments');
$realFile = realpath((string)$file['storage_path']);
if ($baseDir === false || $realFile === false || !str_starts_with($realFile, $baseDir . DIRECTORY_SEPARATOR) || !is_file($realFile)) {
    http_response_code(404);
    exit('File missing');
}

hrGuardAudit($pdo, (string)$user['organization_id'], (string)$user['id'], 'attachment_downloaded', 'leave_attachments', (string)$file['id'], null, [
    'filename' => basename((string)$file['original_name']),
]);

header('Content-Type: ' . ($file['mime_type'] ?: 'application/octet-stream'));
header('Content-Disposition: attachment; filename="' . rawurlencode(basename((string)$file['original_name'])) . '"');
header('X-Content-Type-Options: nosniff');
readfile($realFile);