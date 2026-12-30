<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
/* APPROVE_FLOW_V2 */
$actor = hrRequireRole($pdo, ['super_admin', 'org_admin', 'hr', 'manager']);
$orgId = (string)($actor['organization_id'] ?? $_SESSION['organization_id'] ?? '');
if ($orgId === '') { exit('Organization not found'); }
$actorRole = strtolower(trim((string)($actor['role'] ?? $actor['role_code'] ?? '')));
$actorName = trim((string)($actor['full_name'] ?? $actor['name'] ?? $actor['email'] ?? 'System User'));
$isFullOrgApprover = in_array($actorRole, ['super_admin', 'org_admin', 'hr'], true);
$allowedBranchIds = [];
if (!$isFullOrgApprover) {
    if (function_exists('hrGetAllowedBranchIds')) {
        $allowedBranchIds = array_values(array_filter(array_map('strval', (array)hrGetAllowedBranchIds($pdo, $actor))));
    }
    if (!$allowedBranchIds && !empty($actor['default_branch_id'])) {
        $allowedBranchIds = [(string)$actor['default_branch_id']];
    }
    if (!$allowedBranchIds) {
        $empId = (string)($actor['employee_id'] ?? $actor['id'] ?? '');
        if ($empId !== '') {
            $stB = $pdo->prepare('SELECT branch_id FROM employee_allowed_branches WHERE employee_id = :eid');
            $stB->execute([':eid' => $empId]);
            $allowedBranchIds = array_values(array_filter(array_map('strval', $stB->fetchAll(PDO::FETCH_COLUMN) ?: [])));
        }
    }
}

if (!isset($pdo) && isset($conn)) {
    $pdo = $conn;
}

$msg = '';

// ==========================================
// ฟังก์ชันสำหรับส่ง LINE Messaging API (ป้องกัน Network Timeout)
// ==========================================
function sendLinePushNotification($toLineUserId, $messageText) {
    $channelAccessToken = 'YOUR_LINE_CHANNEL_ACCESS_TOKEN'; // 💡 ใส่ Channel Access Token ของคุณ

    if (empty($toLineUserId) || empty($channelAccessToken) || $channelAccessToken === 'YOUR_LINE_CHANNEL_ACCESS_TOKEN') {
        return false; 
    }

    $url = 'https://api.line.me/v2/bot/message/push';
    $data = [
        'to' => $toLineUserId,
        'messages' => [
            [
                'type' => 'text',
                'text' => $messageText
            ]
        ]
    ];

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $channelAccessToken
    ]);
    
    // 🛡️ ป้องกันระบบค้าง (Timeout 3 วินาที)
    curl_setopt($ch, CURLOPT_TIMEOUT, 3);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);

    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ($httpCode === 200);
}

// ประมวลผลการอนุมัติ 2 ขั้นตอน
/* v1.2 uuid & status helper */
$hrIsUuid = static fn(string $v): bool => (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $v);
$hrApproverUuid = null; foreach ([$actor['id'] ?? '', $actor['employee_id'] ?? '', $_SESSION['employee_id'] ?? ''] as $__c) { if ($hrIsUuid((string)$__c)) { $hrApproverUuid = (string)$__c; break; } }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_approve'])) {
    require_csrf();
    $leaveId = trim((string)($_POST['leave_id'] ?? ''));
    $role    = $_POST['approver_role']; // 'manager' หรือ 'hr'
    $approverName = $_POST['approver_name'] ?? 'Admin System';

    // ดึงข้อมูลคำขอลาปัจจุบัน
    $stmt = $pdo->prepare("SELECT * FROM leave_requests WHERE id = ? AND organization_id = ?");
    $stmt->execute([$leaveId, $orgId]);
    $leave = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($leave && empty($leave['is_locked'])) { // ต้องยังไม่ถูกล็อก
        $employeeLineId = $leave['line_user_id'] ?? '';
        $employeeId = $leave['employee_id'] ?? null;
        $leaveType = $leave['leave_type'];
        $startDate = $leave['start_date'];
        $endDate = $leave['end_date'];

        if ($role === 'manager') {
            // อนุมัติขั้นที่ 1
            $upd = $pdo->prepare("UPDATE leave_requests SET manager_status = 'Approved', manager_approved_by = ?, manager_approved_at = NOW() WHERE id = ? AND organization_id = ? AND COALESCE(is_locked, FALSE) = FALSE AND LOWER(COALESCE(manager_status, '')) = 'pending'");
            $upd->execute([$hrApproverUuid ?? $approverName, $leaveId, $orgId]);
                if ($upd->rowCount() !== 1) { throw new RuntimeException('leave_not_eligible_or_locked'); }
                $quotaYear = (int)(new DateTime($leave['start_date']))->format('Y');

            $msg = "✔ Manager อนุมัติขั้นที่ 1 เรียบร้อยแล้ว (รอ HR อนุมัติ)";

            // 📢 ส่ง LINE แจ้งเตือนหาพนักงาน (ผ่านกระบวนการ try-catch ป้องกัน Database Error)
            try {
                $lineMessage = "📢 อัปเดตสถานะการลา\n"
                             . "📋 ประเภท: {$leaveType}\n"
                             . "📅 ช่วงเวลา: {$startDate} ถึง {$endDate}\n"
                             . "✅ ขั้นที่ 1: Manager ({$approverName}) อนุมัติแล้ว\n"
                             . "⏳ สถานะ: รอ HR อนุมัติขั้นสุดท้าย";
                sendLinePushNotification($employeeLineId, $lineMessage);
            } catch (Exception $ex) {}

        } elseif ($role === 'hr') {
            // ตรวจสอบว่า Manager อนุมัติหรือยังก่อนให้ HR อนุมัติ
            if (strtolower((string)($leave['manager_status'] ?? '')) === 'approved') {
                // คำนวณจำนวนวันลา
                $d1 = new DateTime($leave['start_date']);
                $d2 = new DateTime($leave['end_date']);
                $days = $d1->diff($d2)->days + 1;

                // อนุมัติขั้นที่ 2 + ล็อกรายการ (is_locked = 1)
                $upd = $pdo->prepare("UPDATE leave_requests SET hr_status = 'Approved', is_locked = TRUE, hr_approved_by = ?, hr_approved_at = NOW() WHERE id = ? AND organization_id = ? AND COALESCE(is_locked, FALSE) = FALSE AND LOWER(COALESCE(manager_status, '')) = 'approved' AND LOWER(COALESCE(hr_status, '')) = 'pending'");
                $upd->execute([$hrApproverUuid, $leaveId, $orgId]);

                $__hrTx = !$pdo->inTransaction(); if ($__hrTx) { $pdo->beginTransaction(); } try {
                /* HR_QUOTA_SYNC_V2 */
                $quotaYear = (int)(new DateTime((string)$leave['start_date']))->format('Y');
                if ($upd->rowCount() === 1 && !empty($employeeId)) {
                    $pdo->prepare(
                        "UPDATE employee_leave_quotas
                         SET used_days = COALESCE(used_days, 0) + :days
                         WHERE organization_id = :org_id AND employee_id = :emp_id AND leave_type = :type AND quota_year = :year"
                    )->execute([
                        ':days' => $days,
                        ':org_id' => $orgId,
                        ':emp_id' => $employeeId,
                        ':type' => $leaveType,
                        ':year' => $quotaYear,
                    ]);
                }

                // ตัดโควต้าอัตโนมัติในตาราง employees
                if (strpos($leaveType, 'ป่วย') !== false) {
                    $pdo->prepare("UPDATE employees SET sick_leave_quota = GREATEST(0, sick_leave_quota - ?) WHERE line_user_id = ? AND organization_id = ?")->execute([$days, $employeeLineId, $orgId]);
                } elseif (strpos($leaveType, 'กิจ') !== false) {
                    $pdo->prepare("UPDATE employees SET personal_leave_quota = GREATEST(0, personal_leave_quota - ?) WHERE line_user_id = ? AND organization_id = ?")->execute([$days, $employeeLineId, $orgId]);
                } elseif (strpos($leaveType, 'พักร้อน') !== false) {
                    $pdo->prepare("UPDATE employees SET annual_leave_quota = GREATEST(0, annual_leave_quota - ?) WHERE line_user_id = ? AND organization_id = ?")->execute([$days, $employeeLineId, $orgId]);
                }

                if ($__hrTx && $pdo->inTransaction()) { $pdo->commit(); } } catch (Throwable $__hrTxErr) { if ($__hrTx && $pdo->inTransaction()) { $pdo->rollBack(); } throw $__hrTxErr; }
                $msg = "🎉 HR อนุมัติขั้นที่ 2 สำเร็จ! ระบบได้หักโควต้าวันลาและล็อกรายการ (Locked) เรียบร้อยแล้ว";

                // 📢 ส่ง LINE แจ้งเตือนผลสำเร็จขั้นสุดท้ายให้พนักงาน
                try {
                    $lineMessage = "🎉 ผลการพิจารณาใบลา\n"
                                 . "📋 ประเภท: {$leaveType}\n"
                                 . "📅 ช่วงเวลา: {$startDate} ถึง {$endDate}\n"
                                 . "✅ สถานะ: อนุมัติเรียบร้อยแล้ว (HR ดำเนินการล็อกรายการและตัดโควต้าเรียบร้อย)";
                    sendLinePushNotification($employeeLineId, $lineMessage);
                } catch (Exception $ex) {}

            } else {
                $msg = "⚠️ ไม่สามารถอนุมัติได้: ต้องรอให้ Manager อนุมัติขั้นที่ 1 ก่อน";
            }
        }
    } else {
        $msg = "🔒 รายการนี้ถูกล็อกแล้ว ไม่สามารถแก้ไขได้";
    }
}

// ดึงคำขอลาทั้งหมด
$stReq = $pdo->prepare("SELECT * FROM leave_requests WHERE organization_id = ? ORDER BY created_at DESC NULLS LAST, id DESC"); $stReq->execute([$orgId]); $requests = $stReq->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <title>ระบบอนุมัติใบลา 2 ขั้นตอน</title>
    <style>
        body { font-family: 'Sarabun', sans-serif; background: #f4f6f9; padding: 20px; }
        .card { max-width: 900px; margin: 0 auto; background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        table { width: 100%; border-collapse: collapse; margin-top: 15px; font-size: 13px; }
        th, td { border: 1px solid #ddd; padding: 10px; text-align: center; }
        th { background: #f8f9fa; }
        .btn-m { background: #ff9900; color: white; border: none; padding: 6px 10px; border-radius: 4px; cursor: pointer; }
        .btn-hr { background: #28a745; color: white; border: none; padding: 6px 10px; border-radius: 4px; cursor: pointer; }
        .badge-locked { background: #6c757d; color: white; padding: 4px 8px; border-radius: 4px; font-weight: bold; }
    </style>
</head>
<body>
<div class="card">
    <h2>🛡️ แผงควบคุมการอนุมัติใบลา 2 ขั้นตอน (Manager ➔ HR)</h2>
    <?php if ($msg): ?><p style="color: blue; font-weight: bold;"><?= $msg ?></p><?php endif; ?>

    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>พนักงาน</th>
                <th>ประเภท</th>
                <th>วันที่ลา</th>
                <th>ขั้นที่ 1 (Manager)</th>
                <th>ขั้นที่ 2 (HR)</th>
                <th>สถานะการล็อก</th>
                <th>จัดการอนุมัติ</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($requests as $r): ?>
                <tr>
                    <td><?= htmlspecialchars((string)$r['id'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars((string)($r['line_user_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                    <td><b><?= htmlspecialchars((string)($r['leave_type'] ?? ''), ENT_QUOTES, 'UTF-8') ?></b></td>
                    <td><?= $r['start_date'] ?> ถึง <?= $r['end_date'] ?></td>
                    <td><?= strtolower((string)($r['manager_status'] ?? '')) === 'approved' ? '✅ ผ่าน' : '⏳ รอ' ?></td>
                    <td><?= strtolower((string)($r['hr_status'] ?? '')) === 'approved' ? '✅ ผ่าน' : '⏳ รอ' ?></td>
                    <td>
                        <?php if ($r['is_locked'] == 1): ?>
                            <span class="badge-locked">🔒 Locked</span>
                        <?php else: ?>
                            <span style="color: green;">🔓 Active</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($r['is_locked'] == 0): ?>
                            <?php if (strtolower((string)($r['manager_status'] ?? '')) === 'pending'): ?>
                                <form method="POST" style="display:inline;" onsubmit="const b=this.querySelector('button[type=submit]');if(b){b.disabled=true;b.dataset.orig=b.textContent;b.textContent='กำลังบันทึก...';}"><?= csrf_field() ?>
                                    <input type="hidden" name="leave_id" value="<?= $r['id'] ?>">
                                    <input type="hidden" name="approver_role" value="manager">
                                    <input type="hidden" name="approver_name" value="<?= htmlspecialchars($actorName, ENT_QUOTES) ?>">
                                    <button type="submit" name="action_approve" class="btn-m">1️⃣ Manager อนุมัติ</button>
                                </form>
                            <?php elseif ($isFullOrgApprover && strtolower((string)($r['manager_status'] ?? '')) === 'approved' && strtolower((string)($r['hr_status'] ?? '')) === 'pending'): ?>
                                <form method="POST" style="display:inline;" onsubmit="const b=this.querySelector('button[type=submit]');if(b){b.disabled=true;b.dataset.orig=b.textContent;b.textContent='กำลังบันทึก...';}"><?= csrf_field() ?>
                                    <input type="hidden" name="leave_id" value="<?= $r['id'] ?>">
                                    <input type="hidden" name="approver_role" value="hr">
                                    <input type="hidden" name="approver_name" value="<?= htmlspecialchars($actorName, ENT_QUOTES) ?>">
                                    <button type="submit" name="action_approve" class="btn-hr">2️⃣ HR อนุมัติ & ล็อก</button>
                                </form>
                            <?php endif; ?>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
</body>
</html>