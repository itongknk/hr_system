<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/line_notifier.php';

$actor = hrRequireRole($pdo, ['super_admin', 'org_admin', 'hr']);
$orgId = (string)($actor['organization_id'] ?? $_SESSION['organization_id'] ?? '');
if ($orgId === '') { exit('Organization not found'); }

$msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'approve_emp') {
            $eid  = (string)($_POST['emp_id'] ?? '');
            $bid  = ($_POST['branch_id'] ?? '') !== '' ? (string)$_POST['branch_id'] : null;
            $did  = ($_POST['dept_id'] ?? '') !== '' ? (string)$_POST['dept_id'] : null;
            $sid  = ($_POST['shift_id'] ?? '') !== '' ? (string)$_POST['shift_id'] : null;
            $role = (string)($_POST['role_code'] ?? 'employee');
            $actorRole = (string)($actor['role'] ?? $actor['role_code'] ?? '');
$allowedRoles = match ($actorRole) {
    'super_admin' => ['employee', 'manager', 'branch_manager', 'technician', 'hr', 'executive', 'org_admin'],
    'org_admin'   => ['employee', 'manager', 'branch_manager', 'technician', 'hr', 'executive'],
    'hr'          => ['employee', 'manager', 'branch_manager', 'technician'],
    default       => [],
};
if (!in_array($role, $allowedRoles, true)) {
    throw new RuntimeException('ไม่มีสิทธิ์กำหนดบทบาทระดับผู้ดูแลองค์กร');
}
            $pdo->prepare("UPDATE employees SET status='active', default_branch_id=:b, department_id=:d, default_shift_id=:s, role_code=:r, updated_at=NOW() WHERE id=:id AND organization_id=:oid")
                ->execute([':b'=>$bid, ':d'=>$did, ':s'=>$sid, ':r'=>$role, ':id'=>$eid, ':oid'=>$orgId]);

            $stU = $pdo->prepare("SELECT full_name, line_user_id FROM employees WHERE id=:id AND organization_id=:oid");
            $stU->execute([':id'=>$eid, ':oid'=>$orgId]);
            if (($u = $stU->fetch()) && !empty($u['line_user_id']) && function_exists('hrSendLineFlex')) {
                hrSendLineFlex($pdo, $orgId, (string)$u['line_user_id'], 'อนุมัติเปิดใช้งานบัญชีสำเร็จ', '#198754', (string)$u['full_name'], ['ตำแหน่งสิทธิ์' => $role, 'วิธีเข้าใช้งาน' => 'พิมพ์คำว่า เมนู ในแชทนี้เพื่อเปิดปุ่มลงเวลาและยื่นใบลา']);
            }
            $msg = 'อนุมัติพนักงานและส่งแจ้งเตือนทาง LINE เรียบร้อยแล้ว';
        } elseif ($act === 'add_branch') {
            $pdo->prepare("INSERT INTO branches (organization_id, code, name, latitude, longitude, radius_meters, is_active) VALUES (:oid, :c, :n, :lat, :lng, :rad, true)")
                ->execute([':oid'=>$orgId, ':c'=>trim((string)$_POST['code']), ':n'=>trim((string)$_POST['name']), ':lat'=>is_numeric($_POST['lat'] ?? '')?$_POST['lat']:null, ':lng'=>is_numeric($_POST['lng'] ?? '')?$_POST['lng']:null, ':rad'=>max(10, (int)($_POST['radius'] ?? 100))]);
            $msg = 'เพิ่มสาขาและพิกัด GPS เรียบร้อยแล้ว';
        } elseif ($act === 'add_dept') {
            $pdo->prepare("INSERT INTO departments (organization_id, name, is_active) VALUES (:oid, :n, true)")->execute([':oid'=>$orgId, ':n'=>trim((string)$_POST['name'])]);
            $msg = 'เพิ่มแผนกเรียบร้อยแล้ว';
        } elseif ($act === 'add_shift') {
            $pdo->prepare("INSERT INTO shifts (organization_id, name, start_time, end_time, grace_late_minutes, late_grace_minutes, is_active) VALUES (:oid, :n, :st, :et, :gr, :gr, true)")
                ->execute([':oid'=>$orgId, ':n'=>trim((string)$_POST['name']), ':st'=>$_POST['start_time'], ':et'=>$_POST['end_time'], ':gr'=>(int)($_POST['grace'] ?? 15)]);
            $msg = 'เพิ่มกะเวลาทำงานเรียบร้อยแล้ว';
        } elseif ($act === 'add_holiday') {
            $pdo->prepare("INSERT INTO company_holidays (organization_id, holiday_date, name, is_active) VALUES (:oid, :dt, :n, true)")
                ->execute([':oid'=>$orgId, ':dt'=>$_POST['holiday_date'], ':n'=>trim((string)$_POST['name'])]);
            $msg = 'เพิ่มวันหยุดประจำปีเรียบร้อยแล้ว';

        } elseif ($act === 'save_org_settings') {
            $allowSwap = !empty($_POST['allow_shift_swap']) ? 't' : 'f';
            $reqMgr = !empty($_POST['shift_swap_requires_manager']) ? 't' : 'f';
            $minHours = max(0, (int)($_POST['shift_swap_min_hours'] ?? 12));
            $cooldown = max(0, (int)($_POST['timeclock_cooldown_seconds'] ?? 60));
            $pdo->prepare(
                'INSERT INTO public.organization_settings (
                    organization_id, allow_shift_swap, shift_swap_requires_manager, shift_swap_min_hours, timeclock_cooldown_seconds, updated_at
                 ) VALUES (:oid, :allow_swap, :req_mgr, :min_hours, :cooldown, NOW())
                 ON CONFLICT (organization_id)
                 DO UPDATE SET
                    allow_shift_swap = EXCLUDED.allow_shift_swap,
                    shift_swap_requires_manager = EXCLUDED.shift_swap_requires_manager,
                    shift_swap_min_hours = EXCLUDED.shift_swap_min_hours,
                    timeclock_cooldown_seconds = EXCLUDED.timeclock_cooldown_seconds,
                    updated_at = NOW()'
            )->execute([
                ':oid' => $orgId, ':allow_swap' => $allowSwap,
                ':req_mgr' => $reqMgr, ':min_hours' => $minHours, ':cooldown' => $cooldown,
            ]);
            $msg = 'บันทึกนโยบายการสลับกะและระยะห่างการลงเวลาเรียบร้อยแล้ว';
        }
    } catch (Throwable $e) { $err = $e->getMessage(); }
}

$stP = $pdo->prepare("SELECT * FROM employees WHERE organization_id=:oid AND status='pending' ORDER BY created_at ASC"); $stP->execute([':oid'=>$orgId]); $pendingEmps = $stP->fetchAll();
$stB = $pdo->prepare("SELECT * FROM branches WHERE organization_id=:oid ORDER BY name"); $stB->execute([':oid'=>$orgId]); $branches = $stB->fetchAll();
$stD = $pdo->prepare("SELECT * FROM departments WHERE organization_id=:oid ORDER BY name"); $stD->execute([':oid'=>$orgId]); $depts = $stD->fetchAll();
$stS = $pdo->prepare("SELECT * FROM shifts WHERE organization_id=:oid ORDER BY start_time"); $stS->execute([':oid'=>$orgId]); $shifts = $stS->fetchAll();
$stH = $pdo->prepare("SELECT * FROM company_holidays WHERE organization_id=:oid ORDER BY holiday_date DESC LIMIT 20"); $stH->execute([':oid'=>$orgId]); $holidays = $stH->fetchAll();
?>
<!DOCTYPE html>
<html lang="th"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>ตั้งค่าองค์กร (7 Roles)</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

</head>
<body class="bg-light py-3"><div class="container"><?php include __DIR__ . "/../includes/admin_nav.php"; ?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h4 class="fw-bold mb-0">ตั้งค่าโครงสร้างองค์กรและอนุมัติพนักงาน</h4>
    <div class="d-flex gap-2">
        <?php if (($actor['role'] ?? '') === 'super_admin'): ?><a href="manage_organizations.php" class="btn btn-dark btn-sm">จัดการองค์กร (Super Admin)</a><?php endif; ?>
        <a href="../user/timeclock.php" class="btn btn-outline-success btn-sm">ลงเวลาของฉัน</a>
        <a href="dashboard.php" class="btn btn-outline-secondary btn-sm">กลับ Dashboard</a>
    </div>
</div>
<?php if ($msg): ?><div class="alert alert-success py-2"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endif; ?>
<div class="card border-0 shadow-sm mb-4">
<div class="card-header bg-white fw-bold">พนักงานใหม่รออนุมัติ (<?= count($pendingEmps) ?> คน)</div>
<div class="card-body table-responsive"><table class="table table-sm align-middle mb-0">
<thead><tr><th>ชื่อ-สกุล</th><th>รหัส</th><th>สาขา</th><th>แผนก</th><th>กะเวลา</th><th>ตำแหน่ง</th><th>จัดการ</th></tr></thead><tbody>
<?php if (!$pendingEmps): ?><tr><td colspan="7" class="text-center text-muted py-3">ไม่มีพนักงานรออนุมัติ</td></tr>
<?php else: foreach ($pendingEmps as $pe): ?>
<tr><form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="approve_emp"><input type="hidden" name="emp_id" value="<?= e($pe['id']) ?>">
<td class="fw-bold"><?= e($pe['full_name']) ?><br><small class="text-muted"><?= e($pe['phone'] ?? '') ?></small></td>
<td><?= e($pe['employee_code']) ?></td>
<td><select name="branch_id" class="form-select form-select-sm"><?php foreach ($branches as $b): ?><option value="<?= e($b['id']) ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select></td>
<td><select name="dept_id" class="form-select form-select-sm"><option value="">- ไม่ระบุ -</option><?php foreach ($depts as $d): ?><option value="<?= e($d['id']) ?>"><?= e($d['name']) ?></option><?php endforeach; ?></select></td>
<td><select name="shift_id" class="form-select form-select-sm"><option value="">- กะปกติ -</option><?php foreach ($shifts as $s): ?><option value="<?= e($s['id']) ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select></td>
<td><select name="role_code" class="form-select form-select-sm"><option value="employee">Employee</option><option value="technician">Technician</option><option value="manager">Manager</option><option value="branch_manager">Branch Mgr</option><option value="hr">HR</option><option value="executive">Executive</option><option value="org_admin">Org Admin</option></select></td>
<td><button class="btn btn-success btn-sm">อนุมัติ</button></td>
</form></tr>
<?php endforeach; endif; ?>
</tbody></table></div></div>

<div class="row g-3">
<div class="col-md-7"><div class="card border-0 shadow-sm p-3 h-100">
<div class="d-flex justify-content-between align-items-center mb-2">
    <h6 class="fw-bold mb-0">สาขาและพิกัด GPS (<?= count($branches) ?>)</h6>
    <button type="button" class="btn btn-outline-primary btn-sm" onclick="useMyLocation()">ดึงพิกัดปัจจุบัน</button>
</div>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<div id="branchMap" style="height:260px; border-radius:8px; margin-bottom:10px; border:1px solid #dee2e6;"></div>
<form method="POST" class="row g-2 mb-3"><?= csrf_field() ?><input type="hidden" name="action" value="add_branch">
<div class="col-4"><input type="text" name="code" class="form-control form-control-sm" placeholder="รหัสสาขา *" required></div>
<div class="col-8"><input type="text" name="name" class="form-control form-control-sm" placeholder="ชื่อสาขา *" required></div>
<div class="col-4"><input type="text" name="lat" id="latInput" class="form-control form-control-sm" placeholder="Latitude" onchange="syncMapFromInput()"></div>
<div class="col-4"><input type="text" name="lng" id="lngInput" class="form-control form-control-sm" placeholder="Longitude" onchange="syncMapFromInput()"></div>
<div class="col-4"><input type="number" name="radius" id="radInput" class="form-control form-control-sm" value="100" min="10" placeholder="รัศมี(ม.)" oninput="updateRadius()"></div>
<div class="col-12"><button class="btn btn-primary btn-sm w-100">บันทึกสาขาและพิกัด</button></div></form>
<ul class="list-group list-group-flush small"><?php foreach ($branches as $b): ?>
<li class="list-group-item px-0 d-flex justify-content-between">
    <span><strong><?= e($b['code']) ?></strong> - <?= e($b['name']) ?> (<?= (int)$b['radius_meters'] ?> ม.)</span>
    <?php if ($b['latitude'] && $b['longitude']): ?><a href="javascript:void(0)" onclick="focusPin(<?= (float)$b['latitude'] ?>, <?= (float)$b['longitude'] ?>, <?= (int)$b['radius_meters'] ?>)">ดูบนแผนที่</a><?php endif; ?>
</li>
<?php endforeach; ?></ul>
</div></div>
<div class="col-md-5"><div class="card border-0 shadow-sm p-3 h-100"><h6 class="fw-bold">แผนก & กะเวลา & วันหยุด</h6>
<form method="POST" class="d-flex gap-2 mb-2"><?= csrf_field() ?><input type="hidden" name="action" value="add_dept"><input type="text" name="name" class="form-control form-control-sm" placeholder="ชื่อแผนกใหม่ *" required><button class="btn btn-primary btn-sm text-nowrap">เพิ่มแผนก</button></form>
<form method="POST" class="row g-1 mb-2"><?= csrf_field() ?><input type="hidden" name="action" value="add_shift">
<div class="col-4"><input type="text" name="name" class="form-control form-control-sm" placeholder="ชื่อกะ *" required></div>
<div class="col-3"><input type="time" name="start_time" class="form-control form-control-sm" value="08:30" required></div>
<div class="col-3"><input type="time" name="end_time" class="form-control form-control-sm" value="17:30" required></div>
<div class="col-2"><input type="number" name="grace" class="form-control form-control-sm" value="15"></div>
<div class="col-12"><button class="btn btn-outline-primary btn-sm w-100">เพิ่มกะเวลา</button></div></form>
<div class="small text-muted mb-2">แผนก: <?php foreach ($depts as $d) echo e($d['name']) . ', '; ?> | กะ: <?php foreach ($shifts as $s) echo e($s['name']) . ', '; ?></div>
<form method="POST" class="row g-1 mb-2"><?= csrf_field() ?><input type="hidden" name="action" value="add_holiday">
<div class="col-5"><input type="date" name="holiday_date" class="form-control form-control-sm" required></div>
<div class="col-4"><input type="text" name="name" class="form-control form-control-sm" placeholder="ชื่อวันหยุด *" required></div>
<div class="col-3"><button class="btn btn-outline-danger btn-sm w-100">เพิ่ม</button></div></form>
<div class="small text-muted"><?php foreach ($holidays as $h): ?><span class="badge bg-light text-dark border me-1 mb-1"><?= e($h['holiday_date']) ?> <?= e($h['name']) ?></span><?php endforeach; ?></div>
</div></div></div></div>

<script>
const initLat = 15.7926, initLng = 104.1453;
const map = L.map('branchMap').setView([initLat, initLng], 15);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(map);
let marker = L.marker([initLat, initLng], { draggable: true }).addTo(map);
let circle = L.circle([initLat, initLng], { radius: 100, color: '#0d6efd', fillOpacity: 0.15 }).addTo(map);
function setPin(lat, lng, rad = null) {
    marker.setLatLng([lat, lng]); circle.setLatLng([lat, lng]);
    if (rad !== null) { circle.setRadius(rad); document.getElementById('radInput').value = rad; }
    document.getElementById('latInput').value = lat.toFixed(6); document.getElementById('lngInput').value = lng.toFixed(6);
}
map.on('click', (e) => setPin(e.latlng.lat, e.latlng.lng));
marker.on('dragend', () => { const p = marker.getLatLng(); setPin(p.lat, p.lng); });
function updateRadius() { circle.setRadius(parseInt(document.getElementById('radInput').value) || 100); }
function syncMapFromInput() {
    const la = parseFloat(document.getElementById('latInput').value), ln = parseFloat(document.getElementById('lngInput').value);
    if (!isNaN(la) && !isNaN(ln)) { setPin(la, ln); map.setView([la, ln], 17); }
}
function focusPin(la, ln, rad) { setPin(la, ln, rad); map.setView([la, ln], 17); }
function useMyLocation() {
    if (!navigator.geolocation) return alert('เบราว์เซอร์ไม่รองรับ GPS');
    navigator.geolocation.getCurrentPosition((p) => { setPin(p.coords.latitude, p.coords.longitude); map.setView([p.coords.latitude, p.coords.longitude], 17); }, () => alert('ไม่สามารถดึงพิกัดได้ กรุณาเปิด GPS'));
}
</script></body></html>