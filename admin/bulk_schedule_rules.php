<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';

$actor = hrRequireRole($pdo, ['super_admin', 'org_admin', 'hr']);
$orgId = trim((string)($_SESSION['organization_id'] ?? $actor['organization_id'] ?? ''));
if ($orgId === '') { http_response_code(403); exit('Forbidden: missing organization scope'); }
$actorRole = strtolower(trim((string)($_SESSION['role_code'] ?? $actor['role_code'] ?? $actor['role'] ?? '')));
$actorId   = trim((string)($_SESSION['employee_id'] ?? $actor['id'] ?? ''));
$allowedBranchIds = [];
if ($actorRole === 'hr' && $actorId !== '' && dbTableExists($pdo, 'employee_allowed_branches')) {
    $sqlBr = 'SELECT branch_id FROM employee_allowed_branches WHERE employee_id::text = :eid';
    $paramsBr = [':eid' => $actorId];
    if (dbColumnExists($pdo, 'employee_allowed_branches', 'organization_id')) {
        $sqlBr .= ' AND organization_id = :oid';
        $paramsBr[':oid'] = $orgId;
    }
    $stBr = $pdo->prepare($sqlBr);
    $stBr->execute($paramsBr);
    $allowedBranchIds = array_values(array_filter(array_map('strval', $stBr->fetchAll(PDO::FETCH_COLUMN))));
}

$msg = ''; $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_bulk'])) {
    require_csrf();
    $targetBranch = trim((string)($_POST['branch_id'] ?? ''));
    $targetDept   = trim((string)($_POST['dept_id'] ?? ''));
    $setShift     = trim((string)($_POST['shift_id'] ?? ''));
    $setEnforce   = (string)($_POST['enforce_gps'] ?? 'keep');
    $setOutside   = (string)($_POST['allow_outside'] ?? 'keep');

    try {
        $sets = ["updated_at = NOW()"];
        $params = [':oid' => $orgId];

        if ($setShift !== '') { $sets[] = "default_shift_id = :sid"; $params[':sid'] = $setShift; }
        if ($setEnforce !== 'keep') { $sets[] = "enforce_gps = :eg"; $params[':eg'] = ($setEnforce === '1' ? 'true' : 'false'); }
        if ($setOutside !== 'keep') { $sets[] = "allow_outside_gps = :ao"; $params[':ao'] = ($setOutside === '1' ? 'true' : 'false'); }

        $where = "WHERE organization_id = :oid AND status = 'active'";
        if ($actorRole === 'hr' && !empty($allowedBranchIds)) {
            $inPh = [];
            foreach ($allowedBranchIds as $idx => $bidVal) {
                $k = ':abr_' . $idx;
                $inPh[] = $k;
                $params[$k] = $bidVal;
            }
            $where .= ' AND default_branch_id::text IN (' . implode(',', $inPh) . ')';
        } elseif ($actorRole === 'hr') {
            $where .= ' AND 1 = 0';
        }
        if ($targetBranch !== '') { $where .= " AND default_branch_id = :bid"; $params[':bid'] = $targetBranch; }
        if ($targetDept !== '')   { $where .= " AND department_id = :did"; $params[':did'] = $targetDept; }

        $st = $pdo->prepare("UPDATE employees SET " . implode(', ', $sets) . " " . $where);
        $st->execute($params);
        $msg = "อัปเดตกฎการทำงานให้พนักงานจำนวน " . $st->rowCount() . " คนเรียบร้อยแล้ว";
    } catch (Throwable $e) { $err = $e->getMessage(); }
}

$stB = $pdo->prepare("SELECT id, name FROM branches WHERE organization_id=:oid ORDER BY name"); $stB->execute([':oid'=>$orgId]); $branches = $stB->fetchAll();
$stD = $pdo->prepare("SELECT id, name FROM departments WHERE organization_id=:oid ORDER BY name"); $stD->execute([':oid'=>$orgId]); $depts = $stD->fetchAll();
$stS = $pdo->prepare("SELECT id, name, start_time, end_time FROM shifts WHERE organization_id=:oid ORDER BY start_time"); $stS->execute([':oid'=>$orgId]); $shifts = $stS->fetchAll();
$bsUrl = 'https://' . 'cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css';
?>
<!DOCTYPE html>
<html lang="th"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>ตั้งค่าตารางกะ & กฎ GPS แบบกลุ่ม</title>
<link href="<?= $bsUrl ?>" rel="stylesheet"></head>
<body class="bg-light py-3"><div class="container">
<?php include __DIR__ . '/../includes/admin_nav.php'; ?>
<h4 class="fw-bold mb-3">ตั้งค่าตารางกะเวลาและกฎ GPS แบบกลุ่ม (Bulk Rules)</h4>
<?php if ($msg): ?><div class="alert alert-success py-2"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endif; ?>
<div class="card border-0 shadow-sm p-4" style="max-width:700px">
<form method="POST" class="row g-3"><?= csrf_field() ?><input type="hidden" name="apply_bulk" value="1">
    <div class="col-md-6"><label class="form-label small fw-bold">1. เลือกกลุ่มเป้าหมาย (สาขา)</label><select name="branch_id" class="form-select"><option value="">-- ทุกสาขาในองค์กร --</option><?php foreach ($branches as $b): ?><option value="<?= e($b['id']) ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-6"><label class="form-label small fw-bold">2. เลือกกลุ่มเป้าหมาย (แผนก)</label><select name="dept_id" class="form-select"><option value="">-- ทุกแผนก --</option><?php foreach ($depts as $d): ?><option value="<?= e($d['id']) ?>"><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-12"><hr class="my-1"></div>
    <div class="col-md-4"><label class="form-label small fw-bold">กำหนดกะเวลาทำงาน</label><select name="shift_id" class="form-select"><option value="">-- ไม่เปลี่ยนแปลง --</option><?php foreach ($shifts as $s): ?><option value="<?= e($s['id']) ?>"><?= e($s['name']) ?> (<?= substr($s['start_time'],0,5) ?>-<?= substr($s['end_time'],0,5) ?>)</option><?php endforeach; ?></select></div>
    <div class="col-md-4"><label class="form-label small fw-bold">กฎบังคับ GPS สาขา</label><select name="enforce_gps" class="form-select"><option value="keep">-- ไม่เปลี่ยนแปลง --</option><option value="1">บังคับตรวจ GPS</option><option value="0">ไม่บังคับ GPS</option></select></div>
    <div class="col-md-4"><label class="form-label small fw-bold">ลงเวลานอกพื้นที่</label><select name="allow_outside" class="form-select"><option value="keep">-- ไม่เปลี่ยนแปลง --</option><option value="1">อนุญาต (ระบุเหตุผล)</option><option value="0">ไม่อนุญาต</option></select></div>
    <div class="col-12 mt-3"><button class="btn btn-primary px-4 fw-bold">บันทึกการตั้งค่าแบบกลุ่ม</button></div>
</form></div></div></body></html>