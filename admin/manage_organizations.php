<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/line_notifier.php';

$actor = hrRequireRole($pdo, ['super_admin']);
$msg = ''; $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'create_org') {
            $code = strtoupper(trim((string)($_POST['code'] ?? '')));
            $name = trim((string)($_POST['name'] ?? ''));
            $days = (int)($_POST['trial_days'] ?? 30);
            $exp  = $days > 0 ? date('Y-m-d H:i:s', strtotime("+{$days} days")) : null;
            if ($code === '' || $name === '') { throw new RuntimeException('กรุณากรอกรหัสและชื่อองค์กร'); }

            $pdo->beginTransaction();
            $st = $pdo->prepare("INSERT INTO organizations (code, name, is_active, subscription_expires_at) VALUES (:c, :n, true, :exp) RETURNING id");
            $st->execute([':c' => $code, ':n' => $name, ':exp' => $exp]);
            $newOrgId = (string)$st->fetchColumn();

            $pdo->prepare("INSERT INTO branches (organization_id, code, name, radius_meters, is_active) VALUES (:oid, 'HQ', 'สำนักงานใหญ่', 100, true)")->execute([':oid' => $newOrgId]);
            $pdo->prepare("INSERT INTO leave_types (organization_id, code, name, default_days, is_active) VALUES (:oid, 'SICK', 'ลาป่วย', 30, true), (:oid, 'PERSONAL', 'ลากิจ', 6, true), (:oid, 'ANNUAL', 'ลาพักร้อน', 6, true)")->execute([':oid' => $newOrgId]);

            $adminName = trim((string)($_POST['admin_name'] ?? ''));
            $adminUid  = trim((string)($_POST['admin_line_uid'] ?? ''));
            if ($adminName !== '' && $adminUid !== '') {
                $pdo->prepare("INSERT INTO employees (organization_id, employee_code, line_user_id, full_name, role_code, status) VALUES (:oid, 'ADMIN01', :lid, :fn, 'org_admin', 'active')")
                    ->execute([':oid' => $newOrgId, ':lid' => $adminUid, ':fn' => $adminName]);
            }
            $pdo->commit();
            $msg = "สร้างองค์กร {$name} ({$code}) เรียบร้อยแล้ว";
        } elseif ($act === 'toggle_org') {
            $oid = (string)($_POST['org_id'] ?? '');
            $pdo->prepare("UPDATE organizations SET is_active = NOT is_active, updated_at = NOW() WHERE id = :id")->execute([':id' => $oid]);
            $msg = 'อัปเดตสถานะเปิด/ปิดองค์กรเรียบร้อยแล้ว';
        } elseif ($act === 'extend_org') {
            $oid  = (string)($_POST['org_id'] ?? '');
            $addD = (int)($_POST['add_days'] ?? 30);
            $pdo->prepare("UPDATE organizations SET is_active = true, subscription_expires_at = GREATEST(COALESCE(subscription_expires_at, NOW()), NOW()) + (:d || ' days')::interval, updated_at = NOW() WHERE id = :id")
                ->execute([':d' => $addD, ':id' => $oid]);
            $msg = "ต่ออายุแพ็กเกจเพิ่ม {$addD} วันเรียบร้อยแล้ว";
        } elseif ($act === 'approve_req') {
            $rid = (string)($_POST['req_id'] ?? '');
            $stR = $pdo->prepare("SELECT * FROM organization_signup_requests WHERE id = :id AND status = 'pending' LIMIT 1");
            $stR->execute([':id' => $rid]);
            $req = $stR->fetch();
            if ($req) {
                $pdo->beginTransaction();
                $exp = date('Y-m-d H:i:s', strtotime('+30 days'));
                $stO = $pdo->prepare("INSERT INTO organizations (code, name, is_active, subscription_expires_at) VALUES (:c, :n, true, :exp) RETURNING id");
                $stO->execute([':c' => $req['org_code'], ':n' => $req['org_name'], ':exp' => $exp]);
                $oid = (string)$stO->fetchColumn();

                $pdo->prepare("INSERT INTO branches (organization_id, code, name, radius_meters, is_active) VALUES (:oid, 'HQ', 'สำนักงานใหญ่', 100, true)")->execute([':oid' => $oid]);
                $pdo->prepare("INSERT INTO leave_types (organization_id, code, name, default_days, is_active) VALUES (:oid, 'SICK', 'ลาป่วย', 30, true), (:oid, 'PERSONAL', 'ลากิจ', 6, true), (:oid, 'ANNUAL', 'ลาพักร้อน', 6, true)")->execute([':oid' => $oid]);
                $pdo->prepare("INSERT INTO employees (organization_id, employee_code, line_user_id, full_name, phone, email, role_code, status) VALUES (:oid, 'ADMIN01', :lid, :fn, :ph, :em, 'org_admin', 'active')")
                    ->execute([':oid' => $oid, ':lid' => $req['requester_line_user_id'], ':fn' => $req['requester_name'], ':ph' => $req['requester_phone'], ':em' => $req['requester_email']]);
                $pdo->prepare("UPDATE organization_signup_requests SET status = 'approved', reviewed_by = :by, reviewed_at = NOW(), created_organization_id = :oid WHERE id = :id")
                    ->execute([':by' => $actor['id'], ':oid' => $oid, ':id' => $rid]);
                $pdo->commit();

                if (!empty($req['requester_line_user_id']) && function_exists('hrSendLineFlex')) {
                    hrSendLineFlex($pdo, $oid, (string)$req['requester_line_user_id'], 'อนุมัติเปิดองค์กรใหม่สำเร็จ', '#198754', (string)$req['org_name'], ['รหัสองค์กร' => (string)$req['org_code'], 'สิทธิ์การใช้งาน' => 'Org Admin (ทดลองใช้ 30 วัน)', 'วิธีเข้าใช้งาน' => 'พิมพ์คำว่า เมนู ในแชทนี้เพื่อเริ่มตั้งค่าสาขา']);
                }
                $msg = "อนุมัติเปิดองค์กร {$req['org_name']} เรียบร้อยแล้ว";
            }

        } elseif ($act === 'toggle_module') {
            $oid = trim((string)($_POST['org_id'] ?? ''));
            $mod = trim((string)($_POST['module_code'] ?? ''));
            $allowedModules = ['maintenance', 'shift_swap'];
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $oid)) {
                throw new RuntimeException('รหัสองค์กรไม่ถูกต้อง');
            }
            if (!in_array($mod, $allowedModules, true)) {
                throw new RuntimeException('รหัสโมดูลไม่อยู่ในรายการที่อนุญาต');
            }
            $pdo->beginTransaction();
            $stOrg = $pdo->prepare('SELECT id, name FROM public.organizations WHERE id = :id LIMIT 1');
            $stOrg->execute([':id' => $oid]);
            $orgRow = $stOrg->fetch(PDO::FETCH_ASSOC);
            if (!$orgRow) { throw new RuntimeException('ไม่พบองค์กรเป้าหมาย'); }

            $stOld = $pdo->prepare('SELECT is_enabled FROM public.organization_modules WHERE organization_id = :oid AND module_code = :mod LIMIT 1');
            $stOld->execute([':oid' => $oid, ':mod' => $mod]);
            $oldVal = $stOld->fetchColumn();
            $oldEnabled = ($oldVal === true || $oldVal === 't' || $oldVal === 1 || $oldVal === '1');
            $newEnabled = !$oldEnabled;

            $actorId = (string)($actor['id'] ?? '');
            $actorUuid = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $actorId) ? $actorId : null;
            $enabledBy = null;
            if ($actorUuid !== null) {
                $stEmp = $pdo->prepare('SELECT id FROM public.employees WHERE id = :eid LIMIT 1');
                $stEmp->execute([':eid' => $actorUuid]);
                if ($stEmp->fetchColumn()) { $enabledBy = $actorUuid; }
            }

            $pdo->prepare(
                'INSERT INTO public.organization_modules (organization_id, module_code, is_enabled, enabled_by, enabled_at, updated_at)
                 VALUES (:oid, :mod, :en, :by, CASE WHEN :en THEN NOW() ELSE NULL END, NOW())
                 ON CONFLICT (organization_id, module_code)
                 DO UPDATE SET
                   is_enabled = EXCLUDED.is_enabled,
                   enabled_by = EXCLUDED.enabled_by,
                   enabled_at = CASE WHEN EXCLUDED.is_enabled THEN COALESCE(public.organization_modules.enabled_at, NOW()) ELSE NULL END,
                   updated_at = NOW()'
            )->execute([
                ':oid' => $oid, ':mod' => $mod,
                ':en'  => $newEnabled ? 't' : 'f', ':by' => $enabledBy,
            ]);

            $ipRaw = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            $ipValid = filter_var($ipRaw, FILTER_VALIDATE_IP) ? $ipRaw : null;
            $pdo->prepare(
                'INSERT INTO public.audit_logs (organization_id, actor_employee_id, action, entity_type, entity_id, old_values, new_values, ip_address)
                 VALUES (:oid, :actor, :act, :etype, :eid, CAST(:oldv AS jsonb), CAST(:newv AS jsonb), CAST(:ip AS inet))'
            )->execute([
                ':oid' => $oid, ':actor' => $enabledBy, ':act' => 'toggle_module',
                ':etype' => 'organization_modules', ':eid' => $oid,
                ':oldv' => json_encode(['module_code' => $mod, 'is_enabled' => $oldEnabled], JSON_UNESCAPED_UNICODE),
                ':newv' => json_encode(['module_code' => $mod, 'is_enabled' => $newEnabled], JSON_UNESCAPED_UNICODE),
                ':ip' => $ipValid,
            ]);
            $pdo->commit();
            $msg = "อัปเดตโมดูล {$mod} ของ {$orgRow['name']} เป็น " . ($newEnabled ? 'เปิดใช้งาน' : 'ปิดใช้งาน') . ' แล้ว';
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        $err = $e->getMessage();
    }
}

$reqs = $pdo->query("SELECT * FROM organization_signup_requests WHERE status = 'pending' ORDER BY created_at ASC")->fetchAll();
$orgs = $pdo->query("SELECT o.*, (SELECT COUNT(*) FROM employees e WHERE e.organization_id = o.id AND e.status = 'active') AS emp_count FROM organizations o ORDER BY o.created_at DESC")->fetchAll();
?><!DOCTYPE html>
<html lang="th"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>จัดการองค์กร (Super Admin)</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"></head>
<body class="bg-light py-3"><div class="container"><?php include __DIR__ . "/../includes/admin_nav.php"; ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="fw-bold mb-0">จัดการองค์กรและแพ็กเกจ (Super Admin)</h4>
    <div class="d-flex gap-2">
        <a href="org_settings.php" class="btn btn-outline-primary btn-sm">ตั้งค่าองค์กรปัจจุบัน</a>
        <a href="dashboard.php" class="btn btn-outline-secondary btn-sm">กลับ Dashboard</a>
    </div>
</div>
<?php if ($msg): ?><div class="alert alert-success py-2"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endif; ?>

<div class="card border-0 shadow-sm p-3 mb-4">
<h6 class="fw-bold mb-2">สร้างองค์กรใหม่ด้วยตนเอง (Manual Create)</h6>
<form method="POST" class="row g-2"><?= csrf_field() ?><input type="hidden" name="action" value="create_org">
<div class="col-md-2"><input type="text" name="code" class="form-control form-control-sm" placeholder="รหัส (เช่น BKK01) *" required></div>
<div class="col-md-3"><input type="text" name="name" class="form-control form-control-sm" placeholder="ชื่อบริษัท / องค์กร *" required></div>
<div class="col-md-2"><select name="trial_days" class="form-select form-select-sm"><option value="30">แพ็กเกจ 30 วัน</option><option value="365">แพ็กเกจ 1 ปี (365 วัน)</option><option value="0">ไม่จำกัดวันหมดอายุ</option></select></div>
<div class="col-md-2"><input type="text" name="admin_name" class="form-control form-control-sm" placeholder="ชื่อ Admin บริษัท"></div>
<div class="col-md-2"><input type="text" name="admin_line_uid" class="form-control form-control-sm" placeholder="LINE User ID (U...)"></div>
<div class="col-md-1"><button class="btn btn-primary btn-sm w-100">สร้าง</button></div>
</form></div>

<?php if ($reqs): ?>
<div class="card border-0 shadow-sm mb-4 border-warning"><div class="card-header bg-warning bg-opacity-25 fw-bold">คำขอเปิดองค์กรใหม่รออนุมัติ (<?= count($reqs) ?>)</div>
<div class="card-body table-responsive"><table class="table table-sm align-middle mb-0">
<thead><tr><th>รหัส</th><th>ชื่อองค์กร</th><th>ผู้ขอเปิด</th><th>LINE ID</th><th>จัดการ</th></tr></thead><tbody>
<?php foreach ($reqs as $r): ?>
<tr><td><?= e($r['org_code']) ?></td><td class="fw-bold"><?= e($r['org_name']) ?></td><td><?= e($r['requester_name']) ?> (<?= e($r['requester_phone']) ?>)</td><td><small><?= e($r['requester_line_user_id']) ?></small></td>
<td><form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="approve_req"><input type="hidden" name="req_id" value="<?= e($r['id']) ?>"><button class="btn btn-success btn-sm">อนุมัติเปิดใช้งาน</button></form></td></tr>
<?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>

<div class="card border-0 shadow-sm"><?php
$orgModules = [];
$stMod = $pdo->query("SELECT organization_id, module_code, is_enabled FROM public.organization_modules WHERE module_code IN ('maintenance', 'shift_swap')");
foreach ($stMod->fetchAll(PDO::FETCH_ASSOC) as $mRow) {
    $v = $mRow['is_enabled'];
    $orgModules[(string)$mRow['organization_id']][(string)$mRow['module_code']] = ($v === true || $v === 't' || $v === 1 || $v === '1');
}
?>
<div class="card-header bg-white fw-bold">รายการองค์กรทั้งหมดในระบบ (<?= count($orgs) ?> แห่ง)</div>
<div class="card-body table-responsive"><table class="table table-sm align-middle mb-0">
<thead><tr><th>รหัส</th><th>ชื่อองค์กร</th><th>พนักงาน</th><th>วันหมดอายุแพ็กเกจ</th><th>สถานะ</th><th>ต่ออายุ / ควบคุม</th></tr></thead><tbody>
<?php foreach ($orgs as $o):
    $expStr = $o['subscription_expires_at'] ? date('d/m/Y H:i', strtotime((string)$o['subscription_expires_at'])) : 'ตลอดชีพ (ไม่หมดอายุ)';
    $isExpired = $o['subscription_expires_at'] && strtotime((string)$o['subscription_expires_at']) < time();
?>
<tr>
    <td class="fw-bold"><?= e($o['code']) ?></td>
    <td><?= e($o['name']) ?></td>
    <td><?= (int)$o['emp_count'] ?> คน</td>
    <td><?= $isExpired ? '<span class="text-danger fw-bold">' . $expStr . ' (หมดอายุ)</span>' : $expStr ?></td>
    <td><?= $o['is_active'] ? '<span class="badge bg-success">เปิดใช้งาน</span>' : '<span class="badge bg-danger">ระงับชั่วคราว</span>' ?></td>
    <td class="d-flex gap-1">
        <form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="extend_org"><input type="hidden" name="org_id" value="<?= e($o['id']) ?>"><input type="hidden" name="add_days" value="30"><button class="btn btn-outline-primary btn-sm">+30 วัน</button></form>
        <form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="extend_org"><input type="hidden" name="org_id" value="<?= e($o['id']) ?>"><input type="hidden" name="add_days" value="365"><button class="btn btn-outline-success btn-sm">+1 ปี</button></form>
        <form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_org"><input type="hidden" name="org_id" value="<?= e($o['id']) ?>"><button class="btn btn-outline-dark btn-sm"><?= $o['is_active'] ? 'ระงับ' : 'เปิดใช้' ?></button></form>
        <a href="dashboard.php?switch_org=<?= e($o['id']) ?>" class="btn btn-secondary btn-sm"></a>
        <?php foreach (['shift_swap' => 'สลับกะ', 'maintenance' => 'แจ้งซ่อม'] as $mCode => $mLabel): $mOn = !empty($orgModules[(string)$o['id']][$mCode]); ?>
            <form method="POST" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_module"><input type="hidden" name="org_id" value="<?= e($o['id']) ?>"><input type="hidden" name="module_code" value="<?= $mCode ?>"><button class="btn btn-sm <?= $mOn ? 'btn-success' : 'btn-outline-secondary' ?>"><?= $mLabel ?>: <?= $mOn ? 'ON' : 'OFF' ?></button></form>
        <?php endforeach; ?>
    </td>
</tr>
<?php endforeach; ?></tbody></table></div></div>
</div></body></html>