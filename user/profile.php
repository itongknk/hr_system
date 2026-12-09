<?php
// user/profile.php
declare(strict_types=1);

date_default_timezone_set('Asia/Bangkok');
ini_set('display_errors', '0');
error_reporting(E_ALL);

$configPath = file_exists(__DIR__ . '/../config/config.php') ? __DIR__ . '/../config/config.php' : __DIR__ . '/config.php';
$commonPath = file_exists(__DIR__ . '/../includes/user_common.php') ? __DIR__ . '/../includes/user_common.php' : __DIR__ . '/user_common.php';

require_once $configPath;
if (file_exists($commonPath)) {
    require_once $commonPath;
}

if (function_exists('hrUserEnsureSession')) {
    hrUserEnsureSession();
} elseif (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

if (!isset($pdo) && isset($conn)) {
    $pdo = $conn;
}
if (!($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Database connection not initialized');
}

function hrProfNormRole(string $role): string
{
    $r = strtolower(trim($role));
    return match ($r) {
        'admin', 'superadmin', 'super_admin' => 'admin',
        'hr', 'hr_admin' => 'hr',
        'manager', 'branch_manager', 'supervisor', 'staff' => 'manager',
        default => 'employee',
    };
}

function hrProfIsApproved(string $status): bool
{
    $s = strtolower(trim($status));
    return $s === '' || in_array($s, ['approved', 'approve', 'active', '1', 'true'], true);
}

function hrProfThaiDate(string $strDate): string
{
    $strDate = trim($strDate);
    if ($strDate === '' || str_starts_with($strDate, '0000-00-00')) {
        return '-';
    }
    $ts = strtotime($strDate);
    if ($ts === false) {
        return '-';
    }
    $months = [
        '01' => 'มกราคม', '02' => 'กุมภาพันธ์', '03' => 'มีนาคม', '04' => 'เมษายน',
        '05' => 'พฤษภาคม', '06' => 'มิถุนายน', '07' => 'กรกฎาคม', '08' => 'สิงหาคม',
        '09' => 'กันยายน', '10' => 'ตุลาคม', '11' => 'พฤศจิกายน', '12' => 'ธันวาคม',
    ];
    return date('j', $ts) . ' ' . $months[date('m', $ts)] . ' ' . ((int)date('Y', $ts) + 543);
}

function hrProfCalcDays(string $startStr, string $endStr): ?float
{
    $s = DateTimeImmutable::createFromFormat('Y-m-d', substr(trim($startStr), 0, 10));
    $e = DateTimeImmutable::createFromFormat('Y-m-d', substr(trim($endStr), 0, 10));
    if (!$s || !$e || $e < $s) {
        return null;
    }
    return (float)((int)$s->diff($e)->days + 1);
}

function hrProfIsLeaveApproved(array $row): bool
{
    $st = strtolower(trim((string)($row['status'] ?? '')));
    $hr = strtolower(trim((string)($row['hr_status'] ?? '')));
    $mg = strtolower(trim((string)($row['manager_status'] ?? '')));
    if (in_array($st, ['rejected', 'ไม่อนุมัติ'], true) || in_array($hr, ['rejected', 'ไม่อนุมัติ'], true) || in_array($mg, ['rejected', 'ไม่อนุมัติ'], true)) {
        return false;
    }
    return ((int)($row['is_locked'] ?? 0) === 1)
        || in_array($st, ['approved', 'อนุมัติ'], true)
        || in_array($hr, ['approved', 'อนุมัติ'], true);
}

function hrProfIsLeaveRejected(array $row): bool
{
    $st = strtolower(trim((string)($row['status'] ?? '')));
    $hr = strtolower(trim((string)($row['hr_status'] ?? '')));
    $mg = strtolower(trim((string)($row['manager_status'] ?? '')));
    return in_array($st, ['rejected', 'ไม่อนุมัติ'], true)
        || in_array($hr, ['rejected', 'ไม่อนุมัติ'], true)
        || in_array($mg, ['rejected', 'ไม่อนุมัติ'], true);
}

function hrProfSanitizeAvatar(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (preg_match('#^(?:\./)?uploads/[a-zA-Z0-9._-]+$#', $raw)) {
        return ltrim($raw, './');
    }
    if (filter_var($raw, FILTER_VALIDATE_URL)) {
        $scheme = strtolower((string)parse_url($raw, PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https'], true)) {
            return $raw;
        }
    }
    return '';
}

$actor = function_exists('hrUserResolveActor') ? hrUserResolveActor($pdo, null) : null;
if (!is_array($actor) || empty($actor)) {
    $sessLine = trim((string)($_SESSION['line_user_id'] ?? ''));
    if ($sessLine !== '') {
        $st = $pdo->prepare('SELECT * FROM `employees` WHERE TRIM(`line_user_id`) = :lid LIMIT 1');
        $st->execute([':lid' => $sessLine]);
        $actor = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
if (!is_array($actor) || empty($actor)) {
    $fallback = file_exists(__DIR__ . '/../register_2.php') ? '../register_2.php' : '../index.php';
    header('Location: ' . $fallback);
    exit;
}
if (isset($actor['status']) && trim((string)$actor['status']) !== '' && !hrProfIsApproved((string)$actor['status'])) {
    http_response_code(403);
    exit('บัญชีผู้ใช้งานยังไม่ได้รับการอนุมัติ (Approved)');
}

$sessionLineId   = trim((string)($actor['line_user_id'] ?? $_SESSION['line_user_id'] ?? ''));
$currentUserRole = hrProfNormRole((string)($actor['role'] ?? $_SESSION['role'] ?? 'employee'));
if ($sessionLineId !== '') {
    $_SESSION['line_user_id'] = $sessionLineId;
}

$targetLineId    = $sessionLineId;
$requestedUserId = trim((string)($_GET['userid'] ?? ''));
if ($requestedUserId !== '' && in_array($currentUserRole, ['admin', 'hr'], true)) {
    $targetLineId = $requestedUserId;
}

$stmtEmp = $pdo->prepare('SELECT * FROM `employees` WHERE TRIM(`line_user_id`) = :lid LIMIT 1');
$stmtEmp->execute([':lid' => $targetLineId]);
$employee = $stmtEmp->fetch(PDO::FETCH_ASSOC);
if (!is_array($employee) || empty($employee)) {
    http_response_code(404);
    exit('ไม่พบข้อมูลผู้ใช้งาน');
}

$empLineId = trim((string)($employee['line_user_id'] ?? ''));

// 1) ดึงประวัติใบลาจาก leave_requests โดยตรง (ใช้ line_user_id)
$leaveHistory = [];
try {
    $stmtLr = $pdo->prepare(
        'SELECT `id`, `line_user_id`, `leave_type`, `start_date`, `end_date`, `reason`,
                `attachment_path`, `file_path`, `status`, `manager_status`, `hr_status`, `is_locked`,
                (`attachment` IS NOT NULL AND OCTET_LENGTH(`attachment`) > 0) AS `has_blob`
         FROM `leave_requests`
         WHERE TRIM(`line_user_id`) = :lid
         ORDER BY `id` DESC'
    );
    $stmtLr->execute([':lid' => $empLineId]);
    $leaveHistory = $stmtLr->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('leave_requests query error: ' . $e->getMessage());
    $leaveHistory = [];
}

// คำนวณวันลาที่ใช้ไปจากใบลาที่อนุมัติแล้ว
$approvedDaysByType = [];
foreach ($leaveHistory as $lv) {
    if (!hrProfIsLeaveApproved($lv)) {
        continue;
    }
    $lvType = trim((string)($lv['leave_type'] ?? ''));
    $days   = hrProfCalcDays((string)($lv['start_date'] ?? ''), (string)($lv['end_date'] ?? ''));
    if ($lvType !== '' && $days !== null && $days > 0) {
        $approvedDaysByType[$lvType] = ($approvedDaysByType[$lvType] ?? 0.0) + $days;
    }
}

// 2) ดึงโควตาจาก employee_leave_quotas และ/หรือ leave_types โดยตรง
$quotaList = [];
try {
    $quotaRows = [];
    $stmtQ = $pdo->prepare(
        'SELECT TRIM(`leave_type`) AS `leave_type`, COALESCE(`total_days`, 0) AS `total_days`, COALESCE(`used_days`, 0) AS `used_days`
         FROM `employee_leave_quotas`
         WHERE TRIM(`line_user_id`) = :lid
         ORDER BY `id` ASC'
    );
    $stmtQ->execute([':lid' => $empLineId]);
    $quotaRows = $stmtQ->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($quotaRows)) {
        foreach ($quotaRows as $qr) {
            $tName    = trim((string)($qr['leave_type'] ?? ''));
            if ($tName === '') {
                continue;
            }
            $total    = (float)($qr['total_days'] ?? 0);
            $used     = max((float)($qr['used_days'] ?? 0), (float)($approvedDaysByType[$tName] ?? 0.0));
            $quotaList[] = [
                'title'     => $tName,
                'remaining' => max(0.0, $total - $used),
                'total'     => $total,
                'used'      => $used,
            ];
        }
    } else {
        $stmtLt = $pdo->query('SELECT TRIM(`type_name`) AS `type_name`, COALESCE(`default_days`, 0) AS `default_days` FROM `leave_types` ORDER BY `id` ASC');
        foreach ($stmtLt->fetchAll(PDO::FETCH_ASSOC) as $lt) {
            $tName = trim((string)($lt['type_name'] ?? ''));
            if ($tName === '') {
                continue;
            }
            $total = (float)($lt['default_days'] ?? 0);
            $used  = (float)($approvedDaysByType[$tName] ?? 0.0);
            $quotaList[] = [
                'title'     => $tName,
                'remaining' => max(0.0, $total - $used),
                'total'     => $total,
                'used'      => $used,
            ];
        }
    }
} catch (Throwable $e) {
    error_log('quota query error: ' . $e->getMessage());
    $quotaList = [];
}

$safeAvatar = hrProfSanitizeAvatar((string)($employee['avatar'] ?? ''));
$isStrictGps = ((int)($employee['enforce_gps'] ?? 0) === 1);
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>โปรไฟล์พนักงาน</title>
    <style>
        body { font-family: 'Sarabun', sans-serif; background: #f4f6f9; margin: 0; padding: 14px; color: #212529; }
        .card { max-width: 720px; margin: 0 auto; background: #fff; padding: 20px; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
        .profile-header { text-align: center; margin-bottom: 15px; }
        .avatar-img { width: 90px; height: 90px; border-radius: 50%; object-fit: cover; margin-bottom: 10px; border: 3px solid #007bff; }
        .avatar-placeholder { font-size: 50px; margin-bottom: 5px; }
        .action-top { text-align: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 1px solid #eee; }
        .btn-nav { display: inline-block; padding: 9px 16px; background: #007bff; color: #fff; text-decoration: none; border-radius: 6px; font-size: 13px; margin: 4px; font-weight: bold; }
        .info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 10px; background: #f8f9fa; padding: 15px; border-radius: 8px; font-size: 14px; margin-bottom: 20px; }
        .quota-box { display: flex; justify-content: space-between; margin-bottom: 20px; gap: 10px; flex-wrap: wrap; }
        .quota-card { flex: 1; min-width: 130px; background: #e9ecef; padding: 10px; border-radius: 8px; text-align: center; }
        .quota-card span { font-size: 18px; font-weight: bold; color: #007bff; }
        .table-leave { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 12px; }
        .table-leave th, .table-leave td { border: 1px solid #dee2e6; padding: 7px 5px; text-align: center; vertical-align: middle; }
        .table-leave th { background: #f8f9fa; }
        .status-badge { display: inline-block; white-space: nowrap; font-weight: bold; }
    </style>
</head>
<body>
<div class="card">
    <div class="profile-header">
        <?php if ($safeAvatar !== ''): ?>
            <img src="<?= $h($safeAvatar) ?>" alt="Avatar" class="avatar-img">
        <?php else: ?>
            <div class="avatar-placeholder">👤</div>
        <?php endif; ?>
        <h2><?= $h($employee['full_name'] ?? 'ไม่ระบุชื่อ') ?></h2>
        <div style="color: #666; font-size: 14px;"><?= $h($employee['role'] ?? 'employee') ?></div>
        <?php if (!empty($employee['bio'])): ?>
            <p style="font-size: 13px; color: #555; margin-top: 8px; font-style: italic;">"<?= $h($employee['bio']) ?>"</p>
        <?php endif; ?>
    </div>

    <div class="action-top">
        <a href="profile.php" class="btn-nav">👤 โปรไฟล์</a>
        <a href="timeclock.php" class="btn-nav" style="background: #0d6efd;">⏰ ลงเวลาทำงาน</a>
        <a href="leave_request.php" class="btn-nav" style="background: #17a2b8;">📝 ยื่นใบลา</a>
        <?php if (in_array($currentUserRole, ['admin', 'hr', 'manager'], true)): ?>
            <a href="../admin/index.php" class="btn-nav" style="background: #343a40;">🛡️ แผงควบคุมแอดมิน</a>
        <?php endif; ?>
    </div>

    <div class="info-grid">
        <div>🆔 รหัส: <b><?= $h($employee['employee_code'] ?? $employee['id'] ?? '-') ?></b></div>
        <div>🏢 แผนก: <b><?= $h($employee['department'] ?? '-') ?></b></div>
        <div>📍 สาขา: <b><?= $h($employee['branch'] ?? '-') ?></b></div>
        <div>📞 เบอร์โทร: <b><?= $h($employee['phone'] ?? '-') ?></b></div>
        <div>📅 วันเริ่มงาน: <b><?= $h(hrProfThaiDate((string)($employee['hire_date'] ?? ''))) ?></b></div>
        <div>🛡️ สถานะ GPS: <b><span style="color:<?= $isStrictGps ? 'red' : 'inherit' ?>;"><?= $h($isStrictGps ? 'บังคับเข้มงวด' : 'บังคับปกติ') ?></span></b></div>
    </div>

    <h3>📊 โควตาวันลาคงเหลือ</h3>
    <div class="quota-box">
        <?php if (empty($quotaList)): ?>
            <div class="quota-card">ยังไม่มีข้อมูลโควตาวันลา</div>
        <?php else: foreach ($quotaList as $q): ?>
            <div class="quota-card">
                <?= $h($q['title']) ?><br>
                <span><?= rtrim(rtrim(number_format((float)$q['remaining'], 1), '0'), '.') ?></span> วัน
                <div style="font-size: 11px; color: #666; margin-top: 2px;">
                    (ใช้ไป <?= rtrim(rtrim(number_format((float)$q['used'], 1), '0'), '.') ?> / <?= rtrim(rtrim(number_format((float)$q['total'], 1), '0'), '.') ?>)
                </div>
            </div>
        <?php endforeach; endif; ?>
    </div>

    <h3>📋 ประวัติการยื่นใบลาทั้งหมด</h3>
    <?php if (!empty($leaveHistory)): ?>
        <table class="table-leave">
            <thead>
                <tr>
                    <th>ประเภท</th>
                    <th>ช่วงเวลา</th>
                    <th>จำนวนวัน</th>
                    <th>ไฟล์แนบ</th>
                    <th>สถานะ</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($leaveHistory as $leave): ?>
                    <?php
                        $days = hrProfCalcDays((string)($leave['start_date'] ?? ''), (string)($leave['end_date'] ?? ''));
                        $isApproved = hrProfIsLeaveApproved($leave);
                        $isRejected = hrProfIsLeaveRejected($leave);
                        $hasFile = !empty($leave['has_blob']) || !empty($leave['attachment_path']) || !empty($leave['file_path']);
                    ?>
                    <tr>
                        <td><b><?= $h($leave['leave_type'] ?? '') ?></b></td>
                        <td style="font-size: 11px;">
                            <?= $h(hrProfThaiDate((string)($leave['start_date'] ?? ''))) ?><br>ถึง <?= $h(hrProfThaiDate((string)($leave['end_date'] ?? ''))) ?>
                            <?php if ($days === null): ?>
                                <div style="color:#dc3545;font-size:10px;margin-top:2px;">ช่วงวันที่ไม่ถูกต้อง</div>
                            <?php endif; ?>
                        </td>
                        <td><?= $days !== null ? ($h((string)$days) . ' วัน') : '-' ?></td>
                        <td>
                            <?php if ($hasFile): ?>
                                <a href="download_attachment.php?id=<?= (int)$leave['id'] ?>&action=view" target="_blank" rel="noopener">ดูไฟล์</a>
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php
                                if ($isApproved) {
                                    echo '<span class="status-badge" style="color:green;">✅ อนุมัติ</span>';
                                } elseif ($isRejected) {
                                    echo '<span class="status-badge" style="color:red;">❌ ไม่อนุมัติ</span>';
                                } else {
                                    echo '<span class="status-badge" style="color:#d97706;">⏳ รออนุมัติ</span>';
                                }
                            ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p style="text-align: center; color: #888; font-size: 13px;">ยังไม่มีประวัติการยื่นใบลา</p>
    <?php endif; ?>
</div>
</body>
</html>