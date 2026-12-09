<?php
require_once 'config.php'; 

$requestId = isset($_GET['id']) ? intval($_GET['id']) : 0;
$lineUserId = isset($_GET['line_user_id']) ? trim($_GET['line_user_id']) : '';

if ($requestId > 0 && !empty($lineUserId)) {
    $stmt = $pdo->prepare("SELECT * FROM leave_requests WHERE id = ? AND line_user_id = ?");
    $stmt->execute([$requestId, $lineUserId]);
    $leave = $stmt->fetch(PDO::FETCH_ASSOC);

    // อนุญาตให้ยกเลิกได้เฉพาะตอนที่ยังอยู่ในสถานะ Pending ทั้งคู่ และยังไม่ถูกล็อก
    if ($leave && $leave['manager_status'] === 'Pending' && $leave['hr_status'] === 'Pending' && $leave['is_locked'] == 0) {
        $delStmt = $pdo->prepare("DELETE FROM leave_requests WHERE id = ?");
        $delStmt->execute([$requestId]);
    }
}

header("Location: dashboard.php?line_user_id=" . urlencode($lineUserId));
exit;