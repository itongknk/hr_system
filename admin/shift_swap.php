<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/rbac_guard.php';

$actor = hrRequireRole($pdo, ['super_admin', 'org_admin', 'hr', 'executive', 'manager', 'branch_manager', 'employee']);
$orgId = (string)($actor['organization_id'] ?? $_SESSION['organization_id'] ?? '');
if ($orgId === '') { exit('Organization not found'); }

hrRequireOrgModule($pdo, $orgId, 'shift_swap');

$actorId   = (string)($actor['id'] ?? '');
$actorRole = (string)($actor['role'] ?? $actor['role_code'] ?? 'employee');
$isExecutiveSwap = ($actorRole === 'executive');
$canApproveSwap  = in_array($actorRole, ['super_admin', 'org_admin', 'hr', 'manager', 'branch_manager'], true);
$isManager       = $canApproveSwap || $isExecutiveSwap;

$msg = '';
$err = '';

$stSet = $pdo->prepare('SELECT allow_shift_swap, shift_swap_requires_manager, shift_swap_min_hours FROM public.organization_settings WHERE organization_id = :oid LIMIT 1');
$stSet->execute([':oid' => $orgId]);
$orgSet = $stSet->fetch(PDO::FETCH_ASSOC) ?: [
    'allow_shift_swap' => true,
    'shift_swap_requires_manager' => true,
    'shift_swap_min_hours' => 12,
];
$allowSwap = in_array($orgSet['allow_shift_swap'], [true, 't', 1, '1'], true);
$reqMgr    = in_array($orgSet['shift_swap_requires_manager'], [true, 't', 1, '1'], true);
$minHours  = max(0, (int)($orgSet['shift_swap_min_hours'] ?? 12));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $act = (string)($_POST['action'] ?? '');
    $reqId = trim((string)($_POST['request_id'] ?? ''));
    try {
        if ($act === 'create_swap') {
            if (!$allowSwap) { throw new RuntimeException('องค์กรปิดการสลับกะชั่วคราว'); }
            $reqSchedId = trim((string)($_POST['requester_schedule_id'] ?? ''));
            $tgtEmpId   = trim((string)($_POST['target_employee_id'] ?? ''));
            $tgtSchedId = trim((string)($_POST['target_schedule_id'] ?? ''));
            $reason     = trim((string)($_POST['reason'] ?? ''));

            if ($reqSchedId === '' || $tgtEmpId === '' || $actorId === '') {
                throw new RuntimeException('กรุณาเลือกตารางกะและพนักงานคู่สลับ');
            }
            if ($tgtEmpId === $actorId) {
                throw new RuntimeException('ไม่สามารถสลับกะกับตนเองได้');
            }

            $stSch = $pdo->prepare('SELECT id, employee_id, shift_id, work_date FROM public.employee_schedules WHERE id = :id AND organization_id = :oid LIMIT 1');
            $stSch->execute([':id' => $reqSchedId, ':oid' => $orgId]);
            $mySch = $stSch->fetch(PDO::FETCH_ASSOC);
            if (!$mySch || (string)$mySch['employee_id'] !== $actorId) {
                throw new RuntimeException('ไม่พบตารางกะของผู้ขอ');
            }

            $hoursLeft = (strtotime((string)$mySch['work_date'] . ' 00:00:00') - time()) / 3600;
            if ($minHours > 0 && $hoursLeft < $minHours) {
                throw new RuntimeException("ต้องแจ้งสลับกะล่วงหน้าอย่างน้อย {$minHours} ชั่วโมง");
            }

            $pdo->prepare(
                'INSERT INTO public.shift_swap_requests (
                    organization_id, requester_schedule_id, requester_employee_id,
                    target_employee_id, target_schedule_id, status, reason
                 ) VALUES (:oid, :rsid, :reid, :teid, :tsid, :st, :reason)'
            )->execute([
                ':oid'    => $orgId,
                ':rsid'   => $reqSchedId,
                ':reid'   => $actorId,
                ':teid'   => $tgtEmpId,
                ':tsid'   => $tgtSchedId !== '' ? $tgtSchedId : null,
                ':st'     => 'pending_peer',
                ':reason' => $reason !== '' ? $reason : null,
            ]);
            $msg = 'ส่งคำขอสลับกะเรียบร้อยแล้ว รอคู่สลับยืนยัน';
        } elseif (in_array($act, ['peer_accept', 'peer_reject', 'manager_approve', 'manager_reject', 'cancel_swap'], true)) {
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $reqId)) {
                throw new RuntimeException('รหัสคำขอไม่ถูกต้อง');
            }
            $pdo->beginTransaction();
            $stR = $pdo->prepare('SELECT * FROM public.shift_swap_requests WHERE id = :id AND organization_id = :oid FOR UPDATE');
            $stR->execute([':id' => $reqId, ':oid' => $orgId]);
            $row = $stR->fetch(PDO::FETCH_ASSOC);
            if (!$row) { throw new RuntimeException('ไม่พบคำขอสลับกะ'); }

            if ($act === 'cancel_swap') {
                if ((string)$row['requester_employee_id'] !== $actorId && !$isManager) {
                    throw new RuntimeException('ไม่มีสิทธิ์ยกเลิกคำขอนี้');
                }
                if (!in_array((string)$row['status'], ['pending_peer', 'pending_manager'], true)) {
                    throw new RuntimeException('สถานะปัจจุบันไม่สามารถยกเลิกได้');
                }
                $pdo->prepare("UPDATE public.shift_swap_requests SET status='cancelled' WHERE id=:id")
                    ->execute([':id' => $reqId]);
                $msg = 'ยกเลิกคำขอสลับกะแล้ว';
            } elseif ($act === 'peer_accept' || $act === 'peer_reject') {
                if ((string)$row['target_employee_id'] !== $actorId && !$isManager) {
                    throw new RuntimeException('เฉพาะคู่สลับเท่านั้นที่ตอบรับคำขอนี้ได้');
                }
                if ((string)$row['status'] !== 'pending_peer') {
                    throw new RuntimeException('คำขอไม่อยู่ในขั้นรอคู่สลับ');
                }
                if ($act === 'peer_reject') {
                    $pdo->prepare("UPDATE public.shift_swap_requests SET status='rejected', peer_responded_at=NOW() WHERE id=:id")
                        ->execute([':id' => $reqId]);
                    $msg = 'ปฏิเสธคำขอสลับกะเรียบร้อยแล้ว';
                } else {
                    $nextStatus = $reqMgr ? 'pending_manager' : 'approved';
                    if ($nextStatus === 'approved') {
                        hrApplyShiftSwap($pdo, $orgId, $row, $actorId);
                    }
                    $pdo->prepare("UPDATE public.shift_swap_requests SET status=:st, peer_responded_at=NOW() WHERE id=:id")
                        ->execute([':st' => $nextStatus, ':id' => $reqId]);
                    $msg = $nextStatus === 'approved' ? 'ยืนยันและสลับกะเรียบร้อยแล้ว' : 'คู่สลับตอบรับแล้ว ส่งต่อหัวหน้าอนุมัติ';
                }
            } elseif ($act === 'manager_approve' || $act === 'manager_reject') {
                if (!$canApproveSwap) { throw new RuntimeException('ไม่มีสิทธิ์อนุมัติระดับหัวหน้า'); }
                if ((string)$row['status'] !== 'pending_manager') {
                    throw new RuntimeException('คำขอไม่อยู่ในขั้นรอหัวหน้าอนุมัติ');
                }
                if ($act === 'manager_reject') {
                    $pdo->prepare("UPDATE public.shift_swap_requests SET status='rejected', manager_approved_by=:by, manager_responded_at=NOW() WHERE id=:id")
                        ->execute([':by' => $actorId !== '' ? $actorId : null, ':id' => $reqId]);
                    $msg = 'หัวหน้าปฏิเสธคำขอสลับกะแล้ว';
                } else {
                    hrApplyShiftSwap($pdo, $orgId, $row, $actorId);
                    $pdo->prepare("UPDATE public.shift_swap_requests SET status='approved', manager_approved_by=:by, manager_responded_at=NOW() WHERE id=:id")
                        ->execute([':by' => $actorId !== '' ? $actorId : null, ':id' => $reqId]);
                    $msg = 'อนุมัติและสลับตารางกะเรียบร้อยแล้ว';
                }
            }
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        $err = $e->getMessage();
    }
}

function hrApplyShiftSwap(PDO $pdo, string $orgId, array $row, string $actorId): void {
    $rSchId = (string)$row['requester_schedule_id'];
    $tSchId = (string)($row['target_schedule_id'] ?? '');
    $rEmpId = (string)$row['requester_employee_id'];
    $tEmpId = (string)$row['target_employee_id'];

    $st1 = $pdo->prepare('SELECT id, shift_id FROM public.employee_schedules WHERE id = :id AND organization_id = :oid FOR UPDATE');
    $st1->execute([':id' => $rSchId, ':oid' => $orgId]);
    $rSch = $st1->fetch(PDO::FETCH_ASSOC);
    if (!$rSch) { throw new RuntimeException('ไม่พบตารางกะผู้ขอ'); }

    if ($tSchId !== '') {
        $st2 = $pdo->prepare('SELECT id, shift_id FROM public.employee_schedules WHERE id = :id AND organization_id = :oid FOR UPDATE');
        $st2->execute([':id' => $tSchId, ':oid' => $orgId]);
        $tSch = $st2->fetch(PDO::FETCH_ASSOC);
        if (!$tSch) { throw new RuntimeException('ไม่พบตารางกะคู่สลับ'); }

        $pdo->prepare('UPDATE public.employee_schedules SET shift_id = :sid WHERE id = :id AND organization_id = :oid')
            ->execute([':sid' => $tSch['shift_id'], ':id' => $rSchId, ':oid' => $orgId]);
        $pdo->prepare('UPDATE public.employee_schedules SET shift_id = :sid WHERE id = :id AND organization_id = :oid')
            ->execute([':sid' => $rSch['shift_id'], ':id' => $tSchId, ':oid' => $orgId]);
    } else {
        $pdo->prepare('UPDATE public.employee_schedules SET employee_id = :eid WHERE id = :id AND organization_id = :oid')
            ->execute([':eid' => $tEmpId, ':id' => $rSchId, ':oid' => $orgId]);
    }
}

$stList = $pdo->prepare(
    'SELECT q.*,
            re.full_name AS requester_name,
            te.full_name AS target_name,
            rs.work_date AS req_date,
            rsh.name AS req_shift_name,
            ts.work_date AS tgt_date,
            tsh.name AS tgt_shift_name
     FROM public.shift_swap_requests q
     JOIN public.employees re ON re.id = q.requester_employee_id
     JOIN public.employees te ON te.id = q.target_employee_id
     LEFT JOIN public.employee_schedules rs ON rs.id = q.requester_schedule_id
     LEFT JOIN public.shifts rsh ON rsh.id = rs.shift_id
     LEFT JOIN public.employee_schedules ts ON ts.id = q.target_schedule_id
     LEFT JOIN public.shifts tsh ON tsh.id = ts.shift_id
     WHERE q.organization_id = :oid
     ORDER BY q.created_at DESC
     LIMIT 100'
);
$stList->execute([':oid' => $orgId]);
$requests = $stList->fetchAll(PDO::FETCH_ASSOC);

$stMySch = $pdo->prepare('SELECT s.id, s.work_date, sh.name AS shift_name FROM public.employee_schedules s LEFT JOIN public.shifts sh ON sh.id = s.shift_id WHERE s.organization_id = :oid AND s.employee_id = :eid AND s.work_date >= CURRENT_DATE ORDER BY s.work_date ASC LIMIT 50');
$stMySch->execute([':oid' => $orgId, ':eid' => $actorId]);
$mySchedules = $stMySch->fetchAll(PDO::FETCH_ASSOC);

$stPeers = $pdo->prepare("SELECT id, full_name, employee_code FROM public.employees WHERE organization_id = :oid AND status = 'active' AND id <> :eid ORDER BY full_name ASC");
$stPeers->execute([':oid' => $orgId, ':eid' => $actorId]);
$peers = $stPeers->fetchAll(PDO::FETCH_ASSOC);
?><!DOCTYPE html>
<html lang="th"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>คำขอสลับกะ</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"></head>
<body class="bg-light py-3"><div class="container"><?php include __DIR__ . '/../includes/admin_nav.php'; ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="fw-bold mb-0">จัดการคำขอสลับกะ (Shift Swap)</h4>
  <span class="badge bg-secondary">แจ้งล่วงหน้า >= <?= (int)$minHours ?> ชม.</span>
</div>
<?php if ($msg !== ''): ?><div class="alert alert-success py-2"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endif; ?>

<div class="card border-0 shadow-sm p-3 mb-4">
  <h6 class="fw-bold mb-2">สร้างคำขอสลับกะใหม่</h6>
  <form method="POST" class="row g-2"><?= csrf_field() ?><input type="hidden" name="action" value="create_swap">
    <div class="col-md-3"><select name="requester_schedule_id" class="form-select form-select-sm" required>
      <option value="">-- เลือกตารางกะของฉัน --</option>
      <?php foreach ($mySchedules as $s): ?><option value="<?= e((string)$s['id']) ?>"><?= e((string)$s['work_date']) ?> (<?= e((string)($s['shift_name'] ?? '-')) ?>)</option><?php endforeach; ?>
    </select></div>
    <div class="col-md-3"><select name="target_employee_id" class="form-select form-select-sm" required>
      <option value="">-- เลือกพนักงานคู่สลับ --</option>
      <?php foreach ($peers as $p): ?><option value="<?= e((string)$p['id']) ?>"><?= e((string)$p['full_name']) ?> (<?= e((string)$p['employee_code']) ?>)</option><?php endforeach; ?>
    </select></div>
    <div class="col-md-4"><input type="text" name="reason" class="form-control form-control-sm" placeholder="เหตุผลในการสลับกะ"></div>
    <div class="col-md-2"><button class="btn btn-primary btn-sm w-100" <?= $allowSwap ? '' : 'disabled' ?>>ส่งคำขอ</button></div>
  </form>
</div>

<div class="card border-0 shadow-sm"><div class="card-header bg-white fw-bold">รายการคำขอสลับกะ (<?= count($requests) ?>)</div>
<?php
$cntSwapAll     = count($requests ?? []);
$cntSwapPeer    = 0;
$cntSwapMgr     = 0;
$cntSwapDone    = 0;
foreach (($requests ?? []) as $rowSwap) {
    $stSwap = (string)($rowSwap['status'] ?? '');
    if ($stSwap === 'pending_peer') { $cntSwapPeer++; }
    elseif ($stSwap === 'pending_manager') { $cntSwapMgr++; }
    elseif ($stSwap === 'approved') { $cntSwapDone++; }
}
?>
<div class="row g-2 mb-3">
  <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="small text-muted">คำขอทั้งหมด</div><div class="fs-5 fw-bold"><?= $cntSwapAll ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="small text-muted">รอคู่สลับ</div><div class="fs-5 fw-bold text-warning"><?= $cntSwapPeer ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="small text-muted">รอหัวหน้าอนุมัติ</div><div class="fs-5 fw-bold text-primary"><?= $cntSwapMgr ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="small text-muted">อนุมัติแล้ว</div><div class="fs-5 fw-bold text-success"><?= $cntSwapDone ?></div></div></div></div>
</div>
<?php if ($isExecutiveSwap): ?>
<div class="alert alert-light border small py-2 mb-3">มุมมองผู้บริหาร (<strong>executive</strong>): ตรวจสอบภาพรวมการสลับกะและสถานะการอนุมัติ (โหมดอ่าน/ติดตาม)</div>
<?php endif; ?>
<div class="card-body table-responsive"><table class="table table-sm align-middle mb-0">
<thead><tr><th>ผู้ขอ</th><th>กะผู้ขอ</th><th>คู่สลับ</th><th>กะคู่สลับ</th><th>สถานะ</th><th>เหตุผล</th><th>ดำเนินการ</th></tr></thead><tbody>
<?php foreach ($requests as $q):
  $st = (string)$q['status'];
  $badge = match ($st) {
    'approved' => 'success',
    'rejected', 'cancelled' => 'danger',
    'pending_manager' => 'info',
    default => 'warning',
  };
?>
<tr>
  <td class="fw-bold"><?= e((string)$q['requester_name']) ?></td>
  <td><?= e((string)($q['req_date'] ?? '-')) ?> <small class="text-muted"><?= e((string)($q['req_shift_name'] ?? '')) ?></small></td>
  <td><?= e((string)$q['target_name']) ?></td>
  <td><?= e((string)($q['tgt_date'] ?? '-')) ?> <small class="text-muted"><?= e((string)($q['tgt_shift_name'] ?? '')) ?></small></td>
  <td><span class="badge bg-<?= $badge ?>"><?= e($st) ?></span></td>
  <td><?= e((string)($q['reason'] ?? '-')) ?></td>
  <td class="d-flex gap-1 flex-wrap">
    <?php if ($st === 'pending_peer' && ((string)$q['target_employee_id'] === $actorId || $canApproveSwap)): ?>
      <form method="POST" class="d-inline"><?= csrf_field() ?><input type="hidden" name="request_id" value="<?= e((string)$q['id']) ?>"><button name="action" value="peer_accept" class="btn btn-success btn-sm">รับสลับ</button></form>
      <form method="POST" class="d-inline"><?= csrf_field() ?><input type="hidden" name="request_id" value="<?= e((string)$q['id']) ?>"><button name="action" value="peer_reject" class="btn btn-outline-danger btn-sm">ปฏิเสธ</button></form>
    <?php endif; ?>
    <?php if ($st === 'pending_manager' && $canApproveSwap): ?>
      <form method="POST" class="d-inline"><?= csrf_field() ?><input type="hidden" name="request_id" value="<?= e((string)$q['id']) ?>"><button name="action" value="manager_approve" class="btn btn-primary btn-sm">อนุมัติ</button></form>
      <form method="POST" class="d-inline"><?= csrf_field() ?><input type="hidden" name="request_id" value="<?= e((string)$q['id']) ?>"><button name="action" value="manager_reject" class="btn btn-outline-danger btn-sm">ไม่อนุมัติ</button></form>
    <?php endif; ?>
    <?php if (in_array($st, ['pending_peer', 'pending_manager'], true) && ((string)$q['requester_employee_id'] === $actorId || $canApproveSwap)): ?>
      <form method="POST" class="d-inline"><?= csrf_field() ?><input type="hidden" name="request_id" value="<?= e((string)$q['id']) ?>"><button name="action" value="cancel_swap" class="btn btn-outline-secondary btn-sm">ยกเลิก</button></form>
    <?php endif; ?>
  </td>
</tr>
<?php endforeach; ?></tbody></table></div></div>
</div></body></html>