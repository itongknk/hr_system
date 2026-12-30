<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/rbac_guard.php';
if (is_file(__DIR__ . '/../includes/line_notifier.php')) {
    require_once __DIR__ . '/../includes/line_notifier.php';
require_once __DIR__ . '/../includes/maintenance_guard.php';
}

$actor = hrRequireRole($pdo, ['super_admin', 'org_admin', 'hr', 'executive', 'manager', 'branch_manager', 'technician', 'employee']);
$orgId = (string)($actor['organization_id'] ?? $_SESSION['organization_id'] ?? '');
if ($orgId === '') { exit('Organization not found'); }

hrRequireOrgModule($pdo, $orgId, 'maintenance');

$actorId   = (string)($actor['id'] ?? '');
$actorRole = hrNormalizeRole((string)($actor["role"] ?? $actor["role_code"] ?? "employee"));
$isExecutive = ($actorRole === 'executive');
$canUpdateTicket = in_array($actorRole, ['super_admin', 'org_admin', 'hr', 'manager', 'branch_manager', 'technician'], true);
$isStaff = $canUpdateTicket || $isExecutive;

$msg = '';
$err = '';


function hrDedupeLineTargets(array $targets): array {
    $out = [];
    foreach ($targets as $t) {
        $v = trim((string)$t);
        if ($v === '') { continue; }
        if (!in_array($v, $out, true)) { $out[] = $v; }
    }
    return $out;
}
function hrNotifyMaintenanceEvent(PDO $pdo, string $orgId, string $event, array $payload): void {
    try {
        $text = sprintf(
            "[แจ้งซ่อม %s] %s\nหัวข้อ: %s\nความเร่งด่วน: %s\nสถานะ: %s",
            (string)($payload['ticket_code'] ?? '-'),
            $event,
            (string)($payload['title'] ?? '-'),
            (string)($payload['priority'] ?? 'normal'),
            (string)($payload['status'] ?? '-')
        );
        if (!empty($payload['resolution_note'])) {
            $text .= "\nหมายเหตุ: " . (string)$payload['resolution_note'];
        }
        $targetLineId = trim((string)($payload['target_line_id'] ?? ''));
        if ($targetLineId === '') {
            $envTarget = getenv('LINE_MAINTENANCE_TARGET_ID');
            if (is_string($envTarget)) {
                $targetLineId = trim($envTarget);
            }
        }
        if ($targetLineId === '' && $orgId !== '') {
            try {
                $stOwner = $pdo->prepare('SELECT COALESCE(NULLIF(BTRIM(maintenance_line_group_id), \'\'), NULLIF(BTRIM(owner_line_user_id), \'\')) FROM public.organizations WHERE id = :oid LIMIT 1');
                $stOwner->execute([':oid' => $orgId]);
                $targetLineId = trim((string)$stOwner->fetchColumn());
            } catch (Throwable $eOrg) {
                error_log('[maintenance][notify][org] ' . $eOrg->getMessage());
            }
        }
        if ($targetLineId !== '') {
            hrSendMaintenanceCard($pdo, $orgId, $targetLineId, $event, $payload, $text);
        } elseif (function_exists('hrSendOrgLineNotification')) {
            hrSendOrgLineNotification($pdo, $orgId, $text, 'maintenance');
        } elseif (function_exists('sendLineNotify')) {
            sendLineNotify($text);
        }
    } catch (Throwable $e) {
        $requesterLineId = trim((string)($payload['requester_line_user_id'] ?? ''));
        if ($requesterLineId !== '' && $requesterLineId !== $targetLineId) {
            try {
                hrSendMaintenanceCard($pdo, $orgId, $requesterLineId, '?????????????????????', $payload, $text);
            } catch (Throwable $eReq) {
                error_log('[maintenance][notify][requester] ' . $eReq->getMessage());
            }
        }
        error_log('[maintenance][notify] ' . $e->getMessage());
    }
}

function hrFetchEmployeeLineUserId(PDO $pdo, string $orgId, ?string $employeeId): string {
    $empId = trim((string)$employeeId);
    if ($orgId === '' || $empId === '') { return ''; }
    try {
        $st = $pdo->prepare('SELECT line_user_id FROM public.employees WHERE id = :eid AND organization_id = :oid LIMIT 1');
        $st->execute([':eid' => $empId, ':oid' => $orgId]);
        return trim((string)$st->fetchColumn());
    } catch (Throwable $e) {
        error_log('[maintenance][notify][assignee_lookup] ' . $e->getMessage());
        return '';
    }
}
function hrFetchReporterLineUserId(PDO $pdo, string $orgId, ?string $reporterEmployeeId): string {
    $empId = trim((string)$reporterEmployeeId);
    if ($orgId === '' || $empId === '') { return ''; }
    try {
        $st = $pdo->prepare(
            'SELECT line_user_id FROM public.employees WHERE id = :eid AND organization_id = :oid LIMIT 1'
        );
        $st->execute([':eid' => $empId, ':oid' => $orgId]);
        return trim((string)$st->fetchColumn());
    } catch (Throwable $e) {
        error_log('[maintenance][notify][requester_lookup] ' . $e->getMessage());
        return '';
    }
}

function hrSendMaintenanceCard(PDO $pdo, string $orgId, string $targetLineId, string $event, array $payload, string $fallbackText): void {
    if ($targetLineId === '') { return; }
    $sent = false;
    if (function_exists('hrSendLineFlex')) {
        $prioVal = strtolower((string)($payload['priority'] ?? 'normal'));
        $statusVal = strtolower((string)($payload['status'] ?? 'open'));
        $accent = '#1E3A8A';
        if (in_array($prioVal, ['urgent', 'critical', 'high'], true)) {
            $accent = '#DC2626';
        } elseif (in_array($statusVal, ['done', 'completed', 'resolved', 'closed'], true)) {
            $accent = '#198754';
        } elseif (in_array($statusVal, ['in_progress', 'processing'], true)) {
            $accent = '#D97706';
        }
        $rows = [
            '????????????' => (string)($payload['ticket_code'] ?? '-'),
            '?????' => (string)($payload['title'] ?? '-'),
            '????????????' => (string)($payload['priority'] ?? 'normal'),
            '?????' => (string)($payload['status'] ?? '-'),
        ];
        if (!empty($payload['resolution_note'])) {
            $rows['????????????????'] = (string)$payload['resolution_note'];
        }
        $sent = (bool)hrSendLineFlex($pdo, $orgId, $targetLineId, '????????????????', $accent, $event, $rows, null, null);
    }
    if (!$sent && function_exists('hrSendLinePush')) {
        hrSendLinePush($pdo, $orgId, $targetLineId, $fallbackText);
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'create_ticket') {
            $title = trim((string)($_POST['title'] ?? ''));
            $cat   = trim((string)($_POST['category'] ?? 'general'));
            $prio  = (string)($_POST['priority'] ?? 'normal');
            $desc  = trim((string)($_POST['description'] ?? ''));
            $bid   = trim((string)($_POST['branch_id'] ?? ''));

            if ($title === '') { throw new RuntimeException('กรุณาระบุหัวข้อแจ้งซ่อม'); }
            if (!in_array($prio, ['low', 'normal', 'high', 'urgent'], true)) { $prio = 'normal'; }

            $ticketCode = 'MT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
            $rid = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $actorId) ? $actorId : null;
            $branchUuid = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $bid) ? $bid : null;

            $assetId = hrValidateMaintenanceAsset($pdo, $orgId, $branchId ?? null, $_POST['asset_id'] ?? null);
            $assigneeId = hrValidateMaintenanceAssignee($pdo, $orgId, $_POST['assigned_employee_id'] ?? null);
            $category = hrResolveMaintenanceCategory($pdo, (string)($_POST['category'] ?? ''), (string)($_POST['template_id'] ?? ''));
            $pdo->prepare(
                'INSERT INTO public.maintenance_requests (
                    organization_id, branch_id, reporter_employee_id, ticket_code, title, category, priority, status, description
                 ) VALUES (:oid, :bid, :rid, :code, :title, :cat, :prio, :st, :descr)'
            )->execute([
                ':oid'   => $orgId,
                ':bid'   => $branchUuid,
                ':rid'   => $rid,
                ':code'  => $ticketCode,
                ':title' => $title,
                ':cat'   => $cat !== '' ? $cat : 'general',
                ':prio'  => $prio,
                ':st'    => 'open',
                ':descr' => $desc !== '' ? $desc : null,
            ]);

            hrNotifyMaintenanceEvent($pdo, $orgId, 'เปิดใบแจ้งซ่อมใหม่', [
                'ticket_code' => $ticketCode,
                'title'       => $title,
                'priority'    => $prio,
                'status'      => 'open',
            ]);
            $msg = "บันทึกใบแจ้งซ่อม {$ticketCode} เรียบร้อยแล้ว";
        } elseif ($act === 'update_status') {
            if (!$isStaff) { throw new RuntimeException('ไม่มีสิทธิ์อัปเดตสถานะใบแจ้งซ่อม'); }
            $tid    = trim((string)($_POST['ticket_id'] ?? ''));
            $status = (string)($_POST['status'] ?? '');
            $note   = trim((string)($_POST['resolution_note'] ?? ''));

            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $tid)) {
                throw new RuntimeException('รหัสใบแจ้งซ่อมไม่ถูกต้อง');
            }
            if (!in_array($status, ['open', 'in_progress', 'resolved', 'closed'], true)) {
                throw new RuntimeException('สถานะไม่ถูกต้อง');
            }

            $aid = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $actorId) ? $actorId : null;
            $stFetch = $pdo->prepare('SELECT ticket_code, title, priority, reporter_employee_id FROM public.maintenance_requests WHERE id = :id AND organization_id = :oid LIMIT 1');
            $stFetch->execute([':id' => $tid, ':oid' => $orgId]);
            $curTicket = $stFetch->fetch(PDO::FETCH_ASSOC);
            if (!$curTicket) { throw new RuntimeException('ไม่พบใบแจ้งซ่อม'); }

            $pdo->prepare(
                'UPDATE public.maintenance_requests
                 SET status = :st,
                     assigned_employee_id = COALESCE(assigned_employee_id, :aid),
                     resolution_note = CASE WHEN :note <> \'\' THEN :note ELSE resolution_note END,
                     resolved_at = CASE WHEN :st IN (\'resolved\', \'closed\') THEN COALESCE(resolved_at, NOW()) ELSE NULL END,
                     updated_at = NOW()
                 WHERE id = :id AND organization_id = :oid'
            )->execute([
                ':st'   => $status,
                ':aid'  => $aid,
                ':note' => $note,
                ':id'   => $tid,
                ':oid'  => $orgId,
            ]);

            $reporterLineId = hrFetchReporterLineUserId($pdo, $orgId, $curTicket['reporter_employee_id'] ?? null);
            hrNotifyMaintenanceEvent($pdo, $orgId, 'อัปเดตสถานะใบแจ้งซ่อม', [
                'ticket_code'     => (string)($curTicket['ticket_code'] ?? '-'),
                'title'           => (string)($curTicket['title'] ?? '-'),
                'priority'        => (string)($curTicket['priority'] ?? 'normal'),
                'status'          => $status,
                'resolution_note' => $note,
                'requester_line_user_id' => $reporterLineId,
            ]);
            $msg = 'อัปเดตสถานะใบแจ้งซ่อมเรียบร้อยแล้ว';
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

$stB = $pdo->prepare('SELECT id, name FROM public.branches WHERE organization_id = :oid ORDER BY name ASC');
$stB->execute([':oid' => $orgId]);
$branches = $stB->fetchAll(PDO::FETCH_ASSOC);

$stT = $pdo->prepare(
    'SELECT m.*, b.name AS branch_name, e.full_name AS reporter_name
     FROM public.maintenance_requests m
     LEFT JOIN public.branches b ON b.id = m.branch_id
     LEFT JOIN public.employees e ON e.id = m.reporter_employee_id
     WHERE m.organization_id = :oid
     ORDER BY m.created_at DESC
     LIMIT 100'
);
$stT->execute([':oid' => $orgId]);
$maintTemplates = [];
$maintAssets = [];
try { $stAst = $pdo->prepare("SELECT id, asset_code, name, branch_id FROM public.assets WHERE organization_id = :oid AND status <> 'retired' ORDER BY asset_code ASC"); $stAst->execute([':oid' => $orgId]); $maintAssets = $stAst->fetchAll(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $e) { $maintAssets = []; }
$maintAssignees = [];
try { $stEmp = $pdo->prepare("SELECT id, full_name FROM public.employees WHERE organization_id = :oid AND status = 'active' ORDER BY full_name ASC"); $stEmp->execute([':oid' => $orgId]); $maintAssignees = $stEmp->fetchAll(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $e) { $maintAssignees = []; }
try { $stTpl = $pdo->prepare("SELECT id, name, category, default_priority, description_template, checklist_json FROM public.maintenance_templates WHERE organization_id = :oid AND is_active = TRUE ORDER BY id ASC"); $stTpl->execute([":oid" => $orgId]); $maintTemplates = $stTpl->fetchAll(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $e) { $maintTemplates = []; }
$tickets = $stT->fetchAll(PDO::FETCH_ASSOC);
?><!DOCTYPE html>
<html lang="th"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>แจ้งซ่อมบำรุง</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"></head>
<body class="bg-light py-3"><div class="container"><?php include __DIR__ . '/../includes/admin_nav.php'; ?>
<h4 class="fw-bold mb-3">แจ้งซ่อมบำรุง (Maintenance)</h4>
<?php if ($msg !== ''): ?><div class="alert alert-success py-2"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endif; ?>

<div class="card border-0 shadow-sm p-3 mb-4">
  <h6 class="fw-bold mb-2">เปิดใบแจ้งซ่อมใหม่</h6>
  <form method="POST" class="row g-2"><?= csrf_field() ?><input type="hidden" name="action" value="create_ticket">
<div class="col-12"><div class="d-flex flex-wrap align-items-center gap-2"><label for="maintenanceTemplateSelect" class="form-label form-label-sm mb-0 text-muted">เน€เธ—เธกเน€เธเธฅเธ•เธเธฑเธเธซเธฒ:</label><select id="maintenanceTemplateSelect" class="form-select form-select-sm" style="max-width:340px"><option value="">-- เน€เธฅเธทเธญเธเธเธธเธ”เน€เธ—เธกเน€เธเธฅเธ•เธเธฑเธเธซเธฒ (เนเธกเนเธเธฑเธเธเธฑเธ) --</option><?php foreach ($maintTemplates as $tpl): ?><option value="<?= (int)$tpl["id"] ?>"><?= e((string)$tpl["name"]) ?> (<?= e((string)$tpl["default_priority"]) ?>)</option><?php endforeach; ?></select><small id="maintenanceTemplateChecklist" class="text-muted"></small></div></div>
<div class="col-md-6"><select name="asset_id" class="form-select form-select-sm"><option value="">-- ?????????????????? (?????????) --</option><?php foreach ($maintAssets as $ast): ?><option value="<?= e((string)$ast['id']) ?>"><?= e((string)$ast['asset_code']) ?> - <?= e((string)$ast['name']) ?></option><?php endforeach; ?></select></div>
<div class="col-md-6"><select name="assigned_employee_id" class="form-select form-select-sm"><option value="">-- ?????????????????? (?????????) --</option><?php foreach ($maintAssignees as $emp): ?><option value="<?= e((string)$emp['id']) ?>"><?= e((string)$emp['full_name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-3"><input type="text" name="title" class="form-control form-control-sm" placeholder="หัวข้อแจ้งซ่อม *" required></div>
    <div class="col-md-2"><select name="branch_id" class="form-select form-select-sm"><option value="">-- สาขา --</option><?php foreach ($branches as $b): ?><option value="<?= e((string)$b['id']) ?>"><?= e((string)$b['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><input type="text" name="category" class="form-control form-control-sm" placeholder="หมวด เช่น แอร์/ไฟฟ้า"></div>
    <div class="col-md-2"><select name="priority" class="form-select form-select-sm"><option value="low">ต่ำ</option><option value="normal" selected>ปกติ</option><option value="high">สูง</option><option value="urgent">เร่งด่วน</option></select></div>
    <div class="col-md-2"><input type="text" name="description" class="form-control form-control-sm" placeholder="รายละเอียด"></div>
    <div class="col-md-1"><button class="btn btn-primary btn-sm w-100">ส่ง</button></div>
  </form>
</div>

<?php
$cntTotal  = count($tickets);
$cntUrgent = 0;
$cntOpen   = 0;
$cntDone   = 0;
foreach ($tickets as $rowKpi) {
    $p = strtolower((string)($rowKpi['priority'] ?? 'normal'));
    $s = strtolower((string)($rowKpi['status'] ?? 'open'));
    if (in_array($p, ['urgent', 'high', 'critical'], true)) { $cntUrgent++; }
    if (in_array($s, ['resolved', 'closed'], true)) { $cntDone++; } else { $cntOpen++; }
}
?>
<div class="row g-2 mb-3">
  <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="small text-muted">ทั้งหมด</div><div class="fs-5 fw-bold"><?= $cntTotal ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="small text-muted">เร่งด่วน / สูง</div><div class="fs-5 fw-bold text-danger"><?= $cntUrgent ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="small text-muted">รอดำเนินการ</div><div class="fs-5 fw-bold text-warning"><?= $cntOpen ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="small text-muted">เสร็จสิ้น</div><div class="fs-5 fw-bold text-success"><?= $cntDone ?></div></div></div></div>
</div>
<?php if ($isExecutive): ?>
<div class="alert alert-light border small py-2 mb-3">มุมมองผู้บริหาร (<strong>executive</strong>): ตรวจสอบภาพรวม งานเร่งด่วน และหมายเหตุปิดงาน (โหมดอ่าน/ติดตาม)</div>
<?php endif; ?>
<div class="card border-0 shadow-sm"><div class="card-header bg-white fw-bold">รายการแจ้งซ่อม (<?= count($tickets) ?>)</div>
<div class="card-body table-responsive"><table class="table table-sm align-middle mb-0">
<thead><tr><th>เลขที่</th><th>หัวข้อ</th><th>สาขา</th><th>หมวด</th><th>ความเร่งด่วน</th><th>ผู้แจ้ง</th><th>สถานะ</th><?php if ($canUpdateTicket): ?><th>อัปเดต</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($tickets as $t):
  $st = (string)$t['status'];
  $badge = match ($st) {
    'resolved', 'closed' => 'success',
    'in_progress' => 'info',
    default => 'warning',
  };
?>
<tr>
  <td class="text-nowrap small fw-semibold"><?= e((string)($t['ticket_code'] ?? '-')) ?></td>
  <td class="fw-bold"><?= e((string)$t['title']) ?><br><small class="text-muted"><?= e((string)($t['description'] ?? '')) ?></small><?php if (!empty($t['resolution_note'])): ?><br><small class="text-success">หมายเหตุ: <?= e((string)$t['resolution_note']) ?></small><?php endif; ?></td>
  <td><?= e((string)($t['branch_name'] ?? '-')) ?></td>
  <td><?= e((string)$t['category']) ?></td>
  <td><?php
  $pr = strtolower((string)($t['priority'] ?? 'normal'));
  $pBadge = match ($pr) {
    'urgent', 'critical' => 'danger',
    'high' => 'warning text-dark',
    'low' => 'secondary',
    default => 'light text-dark border',
  };
?><span class="badge bg-<?= $pBadge ?>"><?= e((string)$t['priority']) ?></span></td>
  <td><?= e((string)($t['reporter_name'] ?? '-')) ?></td>
  <td><span class="badge bg-<?= $badge ?>"><?= e($st) ?></span></td>
  <?php if ($canUpdateTicket): ?>
  <td><form method="POST" class="d-flex gap-1 flex-wrap"><?= csrf_field() ?><input type="hidden" name="action" value="update_status"><input type="hidden" name="ticket_id" value="<?= e((string)$t['id']) ?>">
    <select name="status" class="form-select form-select-sm" style="width:125px">
      <?php foreach (['open', 'in_progress', 'resolved', 'closed'] as $opt): ?>
        <option value="<?= $opt ?>" <?= $st === $opt ? 'selected' : '' ?>><?= $opt ?></option>
      <?php endforeach; ?>
    </select>
    <input type="text" name="resolution_note" class="form-control form-control-sm" style="width:160px" placeholder="หมายเหตุปิดงาน">
    <button class="btn btn-sm btn-outline-primary">บันทึก</button></form></td>
  <?php endif; ?>
</tr>
<?php endforeach; ?></tbody></table></div></div>
</div><script>(()=>{const tpls=<?= json_encode($maintTemplates, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;const s=document.getElementById("maintenanceTemplateSelect"),c=document.getElementById("maintenanceTemplateChecklist"),f=s?s.closest("form"):null;if(!s||!f)return;s.addEventListener("change",()=>{const x=tpls.find(i=>String(i.id)===s.value);if(!x){if(c)c.textContent="";return;}const ti=f.querySelector("[name=title]"),ca=f.querySelector("[name=category]"),pr=f.querySelector("[name=priority]"),de=f.querySelector("[name=description]");if(ti)ti.value=x.name||"";if(ca)ca.value=x.category||"";if(pr&&x.default_priority)pr.value=x.default_priority;if(de)de.value=x.description_template||"";let k=[];try{k=Array.isArray(x.checklist_json)?x.checklist_json:JSON.parse(x.checklist_json||"[]");}catch(_){k=[];}if(c)c.textContent=k.length?"เน€เธเนเธเธฅเธดเธชเธ•เน: "+k.join(" โ€ข "):"";});})();</script>
</body></html>
