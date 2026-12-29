<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
$actor = hrRequireRole($pdo, ['super_admin', 'org_admin', 'hr', 'branch_manager', 'manager']);
$orgId = (string)($actor['organization_id'] ?? $_SESSION['organization_id'] ?? '');
if ($orgId === '') { http_response_code(403); exit('Forbidden'); }

ini_set('display_errors', 0);
error_reporting(0);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';

if (!isset($pdo) && isset($conn)) {
    $pdo = $conn;
}

// 1. ตรวจสอบและสร้างตาราง leave_types หากยังไม่มี
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS leave_types (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type_name VARCHAR(100) NOT NULL,
        default_days INT DEFAULT 30,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $checkTypes = $pdo->query("SELECT COUNT(*) FROM leave_types")->fetchColumn();
    if ($checkTypes == 0) {
        $pdo->exec("INSERT INTO leave_types (type_name, default_days) VALUES 
            ('ลาป่วย', 30),
            ('ลากิจ', 6),
            ('ลาพักร้อน', 6),
            ('คลอดบุตร', 90)
        ");
    }
} catch (PDOException $e) {}

// 2. ระบุตัวตนพนักงาน
$lineUserId = $_GET['userid'] ?? $_SESSION['line_user_id'] ?? '';

if (empty($lineUserId)) {
    try {
        $first = null; if ($orgId !== '') { $stFirst = $pdo->prepare("SELECT line_user_id FROM employees WHERE organization_id = :oid LIMIT 1"); $stFirst->execute([':oid' => $orgId]); $first = $stFirst->fetch(PDO::FETCH_ASSOC); }
        if ($first && !empty($first['line_user_id'])) {
            $lineUserId = $first['line_user_id'];
        }
    } catch (Exception $e) {}
}

$employee = null;
if (!empty($lineUserId)) {
    $stmt = $pdo->prepare($orgId !== '' ? "SELECT * FROM employees WHERE (line_user_id = ? OR id::text = ?) AND organization_id = ? LIMIT 1" : "SELECT * FROM employees WHERE line_user_id = ? OR id::text = ? LIMIT 1");
    $stmt->execute($orgId !== '' ? [$lineUserId, $lineUserId, $orgId] : [$lineUserId, $lineUserId]);
    $employee = $stmt->fetch(PDO::FETCH_ASSOC);
}

if (!$employee) {
    die("<h3 style='text-align:center; color:red; margin-top:50px;'>⛔ ไม่พบข้อมูลผู้ใช้งาน กรุณาเข้าสู่ระบบผ่าน LINE</h3>");
}

// 3. ดึงรายการประเภทการลาจากตาราง leave_types
$leaveTypesList = [];
try {
    $ltStmt = $pdo->query("SELECT * FROM leave_types ORDER BY id ASC");
    $leaveTypesList = $ltStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$successMsg = '';
$errorMsg = '';

// 4. บันทึกคำขอลาและอัปโหลดไฟล์ BLOB ด้วย PARAM_LOB ป้องกันไฟล์เสีย
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_leave'])) {
    $leaveType = $_POST['leave_type'] ?? '';
    $startDate = $_POST['start_date'] ?? '';
    $endDate   = $_POST['end_date'] ?? '';
    $reason    = trim($_POST['reason'] ?? '');

    if (!empty($leaveType) && !empty($startDate) && !empty($endDate)) {
        try {
            $pdo->beginTransaction();

            $ins = $pdo->prepare("INSERT INTO leave_requests 
                (line_user_id, leave_type, start_date, end_date, reason, status, manager_status, hr_status, is_locked, attachment) 
                VALUES (?, ?, ?, ?, ?, 'Pending', 'Pending', 'Pending', 0, ?)");
            
            $ins->bindValue(1, $employee['line_user_id']);
            $ins->bindValue(2, $leaveType);
            $ins->bindValue(3, $startDate);
            $ins->bindValue(4, $endDate);
            $ins->bindValue(5, $reason);

            // บันทึกไฟล์ Binary ผ่าน Stream ป้องกันไฟล์ Corrupt
            if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK && $_FILES['attachment']['size'] > 0) {
                $fp = fopen($_FILES['attachment']['tmp_name'], 'rb');
                $ins->bindValue(6, $fp, PDO::PARAM_LOB);
            } else {
                $ins->bindValue(6, null, PDO::PARAM_NULL);
            }

            $ins->execute();
            $pdo->commit();

            $successMsg = "✔ ส่งคำขอการลาเรียบร้อยแล้ว (รอการอนุมัติขั้นที่ 1: Manager)";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMsg = "❌ เกิดข้อผิดพลาดในการบันทึกข้อมูล: " . $e->getMessage();
        }
    } else {
        $errorMsg = "⚠️ กรุณากรอกข้อมูลการลาให้ครบถ้วน";
    }
}

// 5. ดึงประวัติการยื่นใบลา
$myLeaves = [];
try {
    $q = $pdo->prepare("SELECT id, leave_type, start_date, end_date, reason, status, manager_status, hr_status, is_locked, (attachment IS NOT NULL AND LENGTH(attachment) > 0) AS has_file FROM leave_requests WHERE line_user_id = ? AND organization_id = ? ORDER BY id DESC LIMIT 10");
    $q->execute([$employee['line_user_id'] ?? '', $orgId]);
    $myLeaves = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

function getStepBadge($mStatus, $hrStatus, $status, $isLocked) {
    if ($isLocked == 1 || $status === 'Approved') {
        return '<span style="color: green; font-weight: bold;">✅ อนุมัติแล้ว (Locked)</span>';
    }
    if ($mStatus === 'Rejected' || $hrStatus === 'Rejected' || $status === 'Rejected') {
        return '<span style="color: red; font-weight: bold;">❌ ไม่อนุมัติ</span>';
    }
    if ($mStatus === 'Pending') {
        return '<span style="color: #ff9900; font-weight: bold;">⏳ รอ Manager อนุมัติ</span>';
    }
    if ($mStatus === 'Approved' && $hrStatus === 'Pending') {
        return '<span style="color: #17a2b8; font-weight: bold;">⏳ รอ HR อนุมัติ</span>';
    }
    return htmlspecialchars($status ?? 'Pending');
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ยื่นใบลาหยุดงาน</title>
    <style>
        body { font-family: 'Sarabun', sans-serif; background-color: #f4f6f9; margin: 0; padding: 20px; }
        .container { max-width: 600px; margin: 0 auto; background: #ffffff; padding: 25px; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
        .form-group { margin-bottom: 15px; }
        label { display: block; font-weight: bold; font-size: 14px; margin-bottom: 5px; color: #333; }
        input[type="text"], input[type="date"], select, textarea, input[type="file"] { width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 6px; font-family: 'Sarabun'; font-size: 14px; box-sizing: border-box; }
        textarea { resize: vertical; height: 80px; }
        .btn { width: 100%; padding: 12px; border-radius: 8px; border: none; font-weight: bold; font-size: 16px; cursor: pointer; color: white; background: #17a2b8; transition: 0.2s; }
        .btn:hover { background: #138496; }
        .alert { padding: 12px; border-radius: 6px; margin-bottom: 15px; font-size: 14px; }
        .alert-success { background: #d4edda; color: #155724; }
        .alert-danger { background: #f8d7da; color: #721c24; }
        .leave-table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 12px; }
        .leave-table th, .leave-table td { border: 1px solid #dee2e6; padding: 8px; text-align: center; }
        .leave-table th { background-color: #f8f9fa; }
        .btn-link-view { color: #007bff; font-weight: bold; text-decoration: none; }
        .btn-link-dl { color: #28a745; font-weight: bold; text-decoration: none; }
    </style>
</head>
<body>
<div class="container">
    <h2>📝 ยื่นใบลาหยุดงาน</h2>
    <p style="font-size: 14px; color: #666;">ผู้ยื่นคำขอ: <b><?= htmlspecialchars($employee['full_name'] ?? '-') ?></b></p>

    <?php if (!empty($successMsg)): ?><div class="alert alert-success"><?= $successMsg ?></div><?php endif; ?>
    <?php if (!empty($errorMsg)): ?><div class="alert alert-danger"><?= $errorMsg ?></div><?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <div class="form-group">
            <label>ประเภทการลา:</label>
            <select name="leave_type" required>
                <option value="">-- เลือกประเภทการลา --</option>
                <?php foreach ($leaveTypesList as $lt): ?>
                    <option value="<?= htmlspecialchars($lt['type_name']) ?>">📋 <?= htmlspecialchars($lt['type_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div style="display: flex; gap: 10px;">
            <div class="form-group" style="flex: 1;">
                <label>วันที่เริ่มลา:</label>
                <input type="date" name="start_date" id="start_date" required onchange="calcDays()">
            </div>
            <div class="form-group" style="flex: 1;">
                <label>ถึงวันที่:</label>
                <input type="date" name="end_date" id="end_date" required onchange="calcDays()">
            </div>
        </div>

        <div class="form-group">
            <label>จำนวนวันลา (คำนวณให้อัตโนมัติ):</label>
            <input type="text" id="show_days" value="1 วัน" readonly style="background: #e9ecef; font-weight: bold;">
        </div>

        <div class="form-group">
            <label>เหตุผลการลา:</label>
            <textarea name="reason" placeholder="ระบุเหตุผลการลา..." required></textarea>
        </div>

        <div class="form-group">
            <label>📎 แนบไฟล์หลักฐาน (บันทึกลงฐานข้อมูล):</label>
            <input type="file" name="attachment" accept="image/*,.pdf">
            <small style="color: #666; display: block; margin-top: 4px;">รองรับไฟล์รูปภาพ (JPG, PNG) และไฟล์ PDF</small>
        </div>

        <button type="submit" name="submit_leave" class="btn">📩 ส่งใบลาหยุด</button>
    </form>

    <hr style="margin: 25px 0; border: none; border-top: 1px solid #ddd;">

    <h3>📋 ประวัติขั้นตอนการอนุมัติใบลา</h3>
    <?php if (!empty($myLeaves)): ?>
        <table class="leave-table">
            <thead>
                <tr>
                    <th>ประเภท</th>
                    <th>ช่วงวันที่</th>
                    <th>จำนวน</th>
                    <th>ไฟล์แนบ</th>
                    <th>สถานะการอนุมัติ</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($myLeaves as $l): ?>
                    <?php
                        $d1 = new DateTime($l['start_date']);
                        $d2 = new DateTime($l['end_date']);
                        $days = $d1->diff($d2)->days + 1;
                    ?>
                    <tr>
                        <td><b><?= htmlspecialchars($l['leave_type']) ?></b></td>
                        <td><?= date('d/m/Y', strtotime($l['start_date'])) ?><br>ถึง <?= date('d/m/Y', strtotime($l['end_date'])) ?></td>
                        <td><?= $days ?> วัน</td>
                        <td>
                            <?php if ($l['has_file']): ?>
                                <a href="download_attachment.php?id=<?= $l['id'] ?>" target="_blank" class="btn-link-view">📄 เปิดดู</a>
                                |
                                <a href="download_attachment.php?id=<?= $l['id'] ?>&dl=1" class="btn-link-dl">💾 โหลด</a>
                            <?php else: ?>
                                <span style="color:#aaa;">-</span>
                            <?php endif; ?>
                        </td>
                        <td><?= getStepBadge($l['manager_status'], $l['hr_status'], $l['status'], $l['is_locked']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p style="text-align: center; color: #888; font-size: 13px;">ยังไม่มีประวัติการยื่นใบลา</p>
    <?php endif; ?>

    <div style="margin-top: 20px; text-align: center;">
        <a href="profile.php?userid=<?= urlencode($employee['line_user_id'] ?? '') ?>" style="color: #007bff; text-decoration: none; font-size: 14px;">⬅️ กลับหน้าโปรไฟล์</a>
    </div>
</div>

<script>
function calcDays() {
    const start = document.getElementById('start_date').value;
    const end = document.getElementById('end_date').value;
    if (start && end) {
        const d1 = new Date(start);
        const d2 = new Date(end);
        const diffTime = d2 - d1;
        if (diffTime >= 0) {
            const diffDays = Math.ceil(diffTime / (1000 * 60 * 60 * 24)) + 1;
            document.getElementById('show_days').value = diffDays + " วัน";
        } else {
            document.getElementById('show_days').value = "วันที่ไม่ถูกต้อง";
        }
    }
}
</script>
</body>
</html>