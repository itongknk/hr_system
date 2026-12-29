<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/line_notifier.php';

$user  = hrRequireRole($pdo, ['super_admin', 'executive', 'org_admin', 'hr', 'branch_manager', 'manager']);
$role  = (string)$user['role'];
$orgId = (string)($_SESSION['organization_id'] ?? $user['organization_id'] ?? '');

$switchOrg = trim((string)($_GET['switch_org'] ?? ''));
if ($role === 'super_admin' && $switchOrg !== '') {
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $switchOrg)) {
        $chkOrg = $pdo->prepare('SELECT id FROM organizations WHERE id = :id LIMIT 1');
        $chkOrg->execute([':id' => $switchOrg]);
        $foundOrg = $chkOrg->fetchColumn();
        if ($foundOrg) {
            $_SESSION['organization_id'] = (string)$foundOrg;
            $orgId = $_SESSION['organization_id'];
        }
    }
}

$msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['leave_id'], $_POST['decision'])) {
    require_csrf();
    $lid = trim((string)$_POST['leave_id']);
    $dec = (string)$_POST['decision']; // approved | rejected
    if (in_array($dec, ['approved', 'rejected'], true) && $lid !== '') {
        try {
            $stLv = $pdo->prepare("SELECT l.*, e.full_name, e.line_user_id FROM leave_requests l JOIN employees e ON e.id = l.employee_id WHERE l.id = :id AND l.organization_id = :oid LIMIT 1");
            $stLv->execute([':id' => $lid, ':oid' => $orgId]);
            $lv = $stLv->fetch();
                        if ($lv) {
                if ((string)$lv['employee_id'] === (string)$user['id'] && $role !== 'super_admin') {
                    throw new RuntimeException('ไม่สามารถพิจารณาอนุมัติใบลาของตนเองได้');
                }
                if ($role === 'executive') { throw new RuntimeException('ผู้บริหารมีสิทธิ์ดูรายงานเท่านั้น'); }
                $isHrLevel = in_array($role, ['super_admin', 'org_admin', 'hr'], true);
                if ($isHrLevel) {
                    $mgrSt = ($lv['manager_status'] === 'pending') ? $dec : $lv['manager_status'];
                    $pdo->prepare("UPDATE leave_requests SET manager_status=:ms, hr_status=:hs, hr_approved_by=:by, hr_approved_at=NOW(), is_locked=true, updated_at=NOW() WHERE id=:id AND organization_id=:oid")
                        ->execute([':ms' => $mgrSt, ':hs' => $dec, ':by' => $user['id'], ':id' => $lid, ':oid' => $orgId]);
                    if ($dec === 'approved' && $lv['hr_status'] !== 'approved') {
                        $yr = (int)date('Y', strtotime((string)$lv['start_date']));
                        $pdo->prepare("UPDATE employee_leave_quotas SET used_days = used_days + :d, updated_at = NOW() WHERE organization_id = :oid AND employee_id = :eid AND leave_type = :lt AND quota_year = :yr")
                            ->execute([':d' => (float)$lv['days_count'], ':oid' => $orgId, ':eid' => $lv['employee_id'], ':lt' => $lv['leave_type'], ':yr' => $yr]);
                    }
                } else {
                    $pdo->prepare("UPDATE leave_requests SET manager_status=:ms, manager_approved_by=:by, manager_approved_at=NOW(), updated_at=NOW() WHERE id=:id AND organization_id=:oid")
                        ->execute([':ms' => $dec, ':by' => $user['id'], ':id' => $lid, ':oid' => $orgId]);
                }

                if (!empty($lv['line_user_id']) && function_exists('hrSendLineFlex')) {
                    $title = $dec === 'approved' ? 'อนุมัติคำขอลาเรียบร้อยแล้ว' : 'คำขอลาไม่ผ่านการอนุมัติ';
                    $color = $dec === 'approved' ? '#198754' : '#DC3545';
                    hrSendLineFlex($pdo, $orgId, (string)$lv['line_user_id'], $title, $color, (string)$lv['full_name'], [
                        'ประเภทการลา' => (string)$lv['leave_type'],
                        'ช่วงวันที่'    => $lv['start_date'] . ' ถึง ' . $lv['end_date'],
                        'ผู้อนุมัติ'     => (string)$user['full_name'],
                    ]);
                }
                $msg = 'บันทึกผลการพิจารณาใบลาเรียบร้อยแล้ว';
            }
        } catch (Throwable $e) { $err = $e->getMessage(); }
    }
}

// ดึงสถิติพนักงานและลงเวลาวันนี้ตามขอบเขตสิทธิ์ (7 Roles)
$scopeSql = " AND e.organization_id = :oid ";
$scopeParams = [':oid' => $orgId];
if ($role === 'branch_manager' && !empty($user['default_branch_id'])) {
    $scopeSql .= " AND e.default_branch_id = :bid ";
    $scopeParams[':bid'] = $user['default_branch_id'];
} elseif ($role === 'manager') {
    if (!empty($user['default_branch_id'])) { $scopeSql .= " AND e.default_branch_id = :bid "; $scopeParams[':bid'] = $user['default_branch_id']; }
    if (!empty($user['department_id'])) { $scopeSql .= " AND e.department_id = :did "; $scopeParams[':did'] = $user['department_id']; }
}

$stTot = $pdo->prepare("SELECT COUNT(*) FROM employees e WHERE e.status = 'active' $scopeSql");
$stTot->execute($scopeParams);
$totalActive = (int)$stTot->fetchColumn();

$stIn = $pdo->prepare("SELECT COUNT(DISTINCT t.employee_id) FROM time_logs t JOIN employees e ON e.id = t.employee_id WHERE t.logged_at::date = CURRENT_DATE AND t.log_type = 'check_in' $scopeSql");
$stIn->execute($scopeParams);
$todayCheckIn = (int)$stIn->fetchColumn();

$stLate = $pdo->prepare("SELECT COUNT(DISTINCT t.employee_id) FROM time_logs t JOIN employees e ON e.id = t.employee_id WHERE t.logged_at::date = CURRENT_DATE AND t.log_type = 'check_in' AND t.status = 'late' $scopeSql");
$stLate->execute($scopeParams);
$todayLate = (int)$stLate->fetchColumn();

$stLeaves = $pdo->prepare(
    "SELECT l.*, e.full_name, e.employee_code, b.name AS branch_name, d.name AS dept_name
     FROM leave_requests l
     JOIN employees e ON e.id = l.employee_id
     LEFT JOIN branches b ON b.id = e.default_branch_id
     LEFT JOIN departments d ON d.id = e.department_id
     WHERE (l.manager_status = 'pending' OR l.hr_status = 'pending') $scopeSql
     ORDER BY l.created_at DESC LIMIT 30"
);
$stLeaves->execute($scopeParams);
$pendingLeaves = $stLeaves->fetchAll();

$stRecentLogs = $pdo->prepare(
    "SELECT t.*, e.full_name, b.name AS branch_name
     FROM time_logs t
     JOIN employees e ON e.id = t.employee_id
     LEFT JOIN branches b ON b.id = t.branch_id
     WHERE t.logged_at::date = CURRENT_DATE $scopeSql
     ORDER BY t.logged_at DESC LIMIT 20"
);
$stRecentLogs->execute($scopeParams);
$recentLogs = $stRecentLogs->fetchAll();

$allOrgs = [];
if ($role === 'super_admin') {
    $allOrgs = $pdo->query("SELECT id, code, name FROM organizations ORDER BY name")->fetchAll();
}
?><!DOCTYPE html>
<html lang="th"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Dashboard - HR & Time Attendance</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"></head>
<body class="bg-light py-3"><div class="container"><?php include __DIR__ . "/../includes/admin_nav.php"; ?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0">แดชบอร์ดภาพรวม (<?= e($user['full_name']) ?>)</h4>
        <span class="badge bg-dark"><?= e($role) ?></span>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($role === 'super_admin'): ?>
            <form method="GET" class="d-flex gap-1">
                <select name="switch_org" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ($allOrgs as $o): ?>
                        <option value="<?= e($o['id']) ?>" <?= $o['id'] === $orgId ? 'selected' : '' ?>><?= e($o['code']) ?> - <?= e($o['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <a href="manage_organizations.php" class="btn btn-dark btn-sm">จัดการองค์กร (Super Admin)</a>
            <a href="manage_organizations.php?tab=onboarding" class="btn btn-outline-dark btn-sm">คำขอเปิดองค์กร</a>
        <?php endif; ?>
        <?php if (in_array($role, ['super_admin', 'org_admin', 'hr'], true)): ?>
            <a href="org_settings.php" class="btn btn-primary btn-sm">ตั้งค่าองค์กร / อนุมัติพนักงาน</a>
        <?php if (in_array($role, ['super_admin', 'org_admin'], true)): ?><a href="drive_settings.php" class="btn btn-outline-primary btn-sm">ตั้งค่า Google Drive</a><?php endif; ?>
        <?php endif; ?>
        <a href="../user/timeclock.php" class="btn btn-success btn-sm">ลงเวลาของฉัน</a>
        <a href="../user/leave_request.php" class="btn btn-outline-primary btn-sm">ยื่นใบลา</a>
    </div>
</div>

<?php if ($msg): ?><div class="alert alert-success py-2"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endif; ?>

<div class="row g-3 mb-4">
    <div class="col-md-4"><div class="card border-0 shadow-sm p-3 border-start border-primary border-4"><small class="text-muted">พนักงานทั้งหมด (ในสิทธิ์)</small><h3 class="fw-bold mb-0"><?= $totalActive ?> คน</h3></div></div>
    <div class="col-md-4"><div class="card border-0 shadow-sm p-3 border-start border-success border-4"><small class="text-muted">เข้างานวันนี้</small><h3 class="fw-bold text-success mb-0"><?= $todayCheckIn ?> คน</h3></div></div>
    <div class="col-md-4"><div class="card border-0 shadow-sm p-3 border-start border-warning border-4"><small class="text-muted">มาสายวันนี้</small><h3 class="fw-bold text-warning mb-0"><?= $todayLate ?> คน</h3></div></div>
</div>

<div class="card border-0 shadow-sm mb-4">
<div class="card-header bg-white fw-bold">รายการใบลารออนุมัติ (<?= count($pendingLeaves) ?> รายการ)</div>
<div class="card-body table-responsive"><table class="table table-sm align-middle mb-0">
<thead><tr><th>พนักงาน</th><th>สาขา / แผนก</th><th>ประเภท</th><th>วันที่ลา</th><th>วัน</th><th>เหตุผล</th><th>สถานะ (หัวหน้า/HR)</th><th>พิจารณา</th></tr></thead><tbody>
<?php if (!$pendingLeaves): ?><tr><td colspan="8" class="text-center text-muted py-3">ไม่มีใบลารออนุมัติ</td></tr>
<?php else: foreach ($pendingLeaves as $lv): ?>
<tr>
    <td class="fw-bold"><?= e($lv['full_name']) ?><br><small class="text-muted"><?= e($lv['employee_code']) ?></small></td>
    <td><?= e($lv['branch_name'] ?? '-') ?><br><small class="text-muted"><?= e($lv['dept_name'] ?? '-') ?></small></td>
    <td><span class="badge bg-info text-dark"><?= e($lv['leave_type']) ?></span></td>
    <td><?= e($lv['start_date']) ?> - <?= e($lv['end_date']) ?></td>
    <td><?= (float)$lv['days_count'] ?></td>
    <td><?= e($lv['reason']) ?></td>
    <td><small>หัวหน้า: <?= e($lv['manager_status']) ?><br>HR: <?= e($lv['hr_status']) ?></small></td>
    <td>
        <form method="POST" class="d-flex gap-1"><?= csrf_field() ?><input type="hidden" name="leave_id" value="<?= e($lv['id']) ?>">
            <button name="decision" value="approved" class="btn btn-success btn-sm">อนุมัติ</button>
            <button name="decision" value="rejected" class="btn btn-outline-danger btn-sm">ไม่อนุมัติ</button>
        </form>
    </td>
</tr>
<?php endforeach; endif; ?>
</tbody></table></div></div>

<div class="card border-0 shadow-sm">
<div class="card-header bg-white fw-bold">ประวัติลงเวลาเข้า-ออกงานล่าสุดวันนี้</div>
<div class="card-body table-responsive"><table class="table table-sm mb-0">
<thead><tr><th>เวลา</th><th>พนักงาน</th><th>สาขา</th><th>รายการ</th><th>พิกัด GPS</th><th>สถานะ</th></tr></thead><tbody>
<?php if (!$recentLogs): ?><tr><td colspan="6" class="text-center text-muted py-2">ยังไม่มีรายการลงเวลาวันนี้</td></tr>
<?php else: foreach ($recentLogs as $lg): ?>
<tr>
    <td><?= date('H:i:s', strtotime((string)$lg['logged_at'])) ?></td>
    <td><?= e($lg['full_name']) ?></td>
    <td><?= e($lg['branch_name'] ?? '-') ?></td>
    <td><?= $lg['log_type'] === 'check_in' ? '<span class="text-success fw-bold">เข้างาน</span>' : '<span class="text-danger fw-bold">ออกงาน</span>' ?></td>
    <td><small class="text-muted"><?= ($lg['latitude'] && $lg['longitude']) ? number_format((float)$lg['latitude'], 5) . ', ' . number_format((float)$lg['longitude'], 5) : '-' ?></small></td>
    <td><?= $lg['status'] === 'late' ? '<span class="badge bg-warning text-dark">สาย</span>' : '<span class="badge bg-success">ปกติ</span>' ?></td>
</tr>
<?php endforeach; endif; ?>
</tbody></table></div></div>
</div></body></html>