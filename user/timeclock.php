<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/line_notifier.php';

$emp   = hrRequireLogin($pdo, '../register.php');
$empId = (string)$emp['id'];
$orgId = (string)($_SESSION['organization_id'] ?? $emp['organization_id']);

$stFull = $pdo->prepare(
    "SELECT e.*, b.name AS branch_name, b.latitude AS branch_lat, b.longitude AS branch_lng, b.radius_meters,
            s.name AS shift_name, s.start_time, s.end_time, s.grace_late_minutes, s.early_checkin_minutes, s.late_grace_minutes
     FROM employees e
     LEFT JOIN branches b ON b.id = e.default_branch_id
     LEFT JOIN shifts s ON s.id = e.default_shift_id
     WHERE e.id = :eid LIMIT 1"
);
$stFull->execute([':eid' => $empId]);
$emp = $stFull->fetch() ?: $emp;

$enforceGps      = (bool)($emp['enforce_gps'] ?? true);
$canOutsideCheck = (bool)($emp['allow_outside_gps'] ?? false);

$allowedBranches = [];
if (!empty($emp['default_branch_id'])) {
    $allowedBranches[$emp['default_branch_id']] = [
        'id' => (string)$emp['default_branch_id'], 'name' => (string)($emp['branch_name'] ?? ''),
        'lat' => $emp['branch_lat'] !== null ? (float)$emp['branch_lat'] : null,
        'lng' => $emp['branch_lng'] !== null ? (float)$emp['branch_lng'] : null,
        'radius' => (int)($emp['radius_meters'] ?? 100),
    ];
}
if (!empty($emp['allow_multi_branch'])) {
    $stMb = $pdo->prepare("SELECT b.id, b.name, b.latitude, b.longitude, b.radius_meters FROM employee_allowed_branches eab JOIN branches b ON b.id = eab.branch_id WHERE eab.employee_id = :eid AND b.is_active = true");
    $stMb->execute([':eid' => $empId]);
    foreach ($stMb->fetchAll() as $b) {
        $allowedBranches[$b['id']] = [
            'id' => (string)$b['id'], 'name' => (string)$b['name'],
            'lat' => $b['latitude'] !== null ? (float)$b['latitude'] : null,
            'lng' => $b['longitude'] !== null ? (float)$b['longitude'] : null,
            'radius' => (int)($b['radius_meters'] ?? 100),
        ];
    }
}

function calcDist(float $lat1, float $lon1, float $lat2, float $lon2): float {
    $dLat = deg2rad($lat2 - $lat1); $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return 6371000.0 * (2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a))));
}

$cooldownSec = 60;
$stLast = $pdo->prepare("SELECT log_type, logged_at FROM time_logs WHERE employee_id = :eid AND logged_at >= NOW() - INTERVAL '16 hours' ORDER BY logged_at DESC, created_at DESC LIMIT 1");
$stLast->execute([':eid' => $empId]);
$lastRow  = $stLast->fetch();
$lastType = $lastRow ? (string)$lastRow['log_type'] : '';
$lastTs   = ($lastRow && !empty($lastRow['logged_at'])) ? strtotime((string)$lastRow['logged_at']) : 0;
$cooldownRemaining = ($lastTs > 0) ? max(0, $cooldownSec - (time() - $lastTs)) : 0;

$typeLabels = ['check_in' => 'เข้างาน', 'break_start' => 'พักเบรก', 'break_end' => 'กลับจากเบรก', 'check_out' => 'ออกงาน'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['log_type'])) {
    require_csrf();
    $logType      = (string)$_POST['log_type'];
    $lat          = is_numeric($_POST['latitude'] ?? '') ? (float)$_POST['latitude'] : null;
    $lng          = is_numeric($_POST['longitude'] ?? '') ? (float)$_POST['longitude'] : null;
    $acc          = is_numeric($_POST['accuracy'] ?? '') ? (float)$_POST['accuracy'] : null;
    $allowOutside = ($canOutsideCheck && !empty($_POST['outside_mode']));
    $note         = trim((string)($_POST['note'] ?? ''));

    try {
        if (!isset($typeLabels[$logType])) { throw new RuntimeException('ประเภทการลงเวลาไม่ถูกต้อง'); }
        if ($lastRow && $lastType === $logType && (time() - strtotime((string)$lastRow['logged_at'])) < 300) {
            throw new RuntimeException('คุณเพิ่งบันทึก "' . $typeLabels[$logType] . '" ไปเมื่อสักครู่ กรุณารอ 5 นาที');
        }
        if ($logType === 'check_in' && in_array($lastType, ['check_in', 'break_start', 'break_end'], true)) {
            throw new RuntimeException('คุณอยู่ในระหว่างปฏิบัติงานแล้ว กรุณากดออกงานก่อนเริ่มรอบใหม่');
        }
        if ($logType === 'break_start' && !in_array($lastType, ['check_in', 'break_end'], true)) {
            throw new RuntimeException('ต้องกด "เข้างาน" ก่อนจึงจะกด "พักเบรก" ได้');
        }
        if ($logType === 'break_end' && $lastType !== 'break_start') {
            throw new RuntimeException('ยังไม่ได้กด "พักเบรก" ไม่สามารถกด "กลับจากเบรก" ได้');
        }
        if ($logType === 'check_out') {
            if ($lastType === 'break_start') { throw new RuntimeException('คุณกำลังอยู่ในช่วง "พักเบรก" กรุณากด "กลับจากเบรก" ก่อนกด "ออกงาน"'); }
            if (!in_array($lastType, ['check_in', 'break_end'], true)) { throw new RuntimeException('ยังไม่มีรายการ "เข้างาน" ไม่สามารถกด "ออกงาน" ได้'); }
        }
        if ($logType === 'break_start') {
            $stBrk = $pdo->prepare("SELECT COUNT(*) FROM time_logs WHERE employee_id = :eid AND log_type = 'break_start' AND logged_at::date = CURRENT_DATE");
            $stBrk->execute([':eid' => $empId]);
            if ((int)$stBrk->fetchColumn() >= 3) { throw new RuntimeException('คุณใช้สิทธิ์พักเบรกครบ 3 รอบสำหรับวันนี้แล้ว'); }
        }

        $matchedBranchId = $emp['default_branch_id'] ?: null;
        $isOutside = false;

        if ($enforceGps) {
            if ($acc !== null && $acc > 500) {
                throw new RuntimeException(sprintf('สัญญาณ GPS คลาดเคลื่อนสูง (%.0f เมตร) กรุณากดรีเฟรชพิกัดใหม่', $acc));
            }
            $hasGps = false;
            foreach ($allowedBranches as $br) { if ($br['lat'] !== null && $br['lng'] !== null) { $hasGps = true; break; } }
            if ($enforceGps && ($lat === null || $lng === null)) { throw new RuntimeException('ระบบบังคับใช้พิกัด GPS กรุณาเปิด Location และกดรีเฟรชพิกัดก่อนลงเวลา'); }
            if ($hasGps) {
                if ($lat === null || $lng === null) { throw new RuntimeException('ระบบบังคับใช้พิกัด GPS กรุณาเปิด Location และกดรีเฟรชพิกัดก่อนลงเวลา'); }
                $gpsOk = false; $nearestDist = null;
                $driftBuffer = ($acc !== null && $acc <= 50) ? $acc : 20.0;
                foreach ($allowedBranches as $br) {
                    if ($br['lat'] !== null && $br['lng'] !== null) {
                        $dist = calcDist($lat, $lng, $br['lat'], $br['lng']);
                        if ($nearestDist === null || $dist < $nearestDist) { $nearestDist = $dist; }
                        if ($dist <= ($br['radius'] + $driftBuffer)) { $gpsOk = true; $matchedBranchId = $br['id']; break; }
                    }
                }
                if (!$gpsOk) {
                    if ($allowOutside) {
                        if ($note === '') { throw new RuntimeException('กรุณาระบุเหตุผลหรือสถานที่ปฏิบัติงานนอกพื้นที่'); }
                        $isOutside = true;
                    } else {
                        throw new RuntimeException(sprintf('อยู่นอกพื้นที่สาขาที่กำหนด (ห่าง %.0f เมตร)', (float)$nearestDist));
                    }
                }
            }
        }

        $isOutside = $isOutside || ($enforceGps && $matchedBranchId === null);
        $status = $isOutside ? 'outside_area' : 'valid';
        $earlyFlagNote = '';
        if ($logType === 'check_in' && !empty($emp['start_time'])) {
            $baseShiftStart = strtotime(date('Y-m-d') . ' ' . $emp['start_time']);
            $lateGraceMin   = (int)($emp['late_grace_minutes'] ?? ($emp['grace_late_minutes'] ?? 0));
            $earlyCheckMin  = (int)($emp['early_checkin_minutes'] ?? 30);
            if ($earlyCheckMin > 0 && time() < ($baseShiftStart - ($earlyCheckMin * 60))) {
                $earlyFlagNote = 'early_checkin:' . $earlyCheckMin . 'm';
            }
            $shiftStart = $baseShiftStart + (max(0, $lateGraceMin) * 60);
            if (time() > $shiftStart) { $status = $isOutside ? 'outside_late' : 'late'; }
        }

        $orgIdForLock = (string)$emp['organization_id'];
    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare("SELECT pg_advisory_xact_lock(hashtext(:k))");
        $lockStmt->execute([':k' => $orgIdForLock . ':' . $empId]);
        $pdo->prepare("INSERT INTO time_logs (organization_id, employee_id, branch_id, log_type, logged_at, latitude, longitude, source, status, note) VALUES (:oid, :eid, :bid, :type, NOW(), :lat, :lng, 'line_web', :st, :nt)")
            ->execute([':oid' => $orgIdForLock, ':eid' => $empId, ':bid' => $matchedBranchId, ':type' => $logType, ':lat' => $lat, ':lng' => $lng, ':st' => $status, ':nt' => trim(($note !== '' ? $note : '') . ($earlyFlagNote !== '' ? ($note !== '' ? ' | ' : '') . $earlyFlagNote : '')) ?: null]);
        $pdo->commit();
    } catch (PDOException $pe) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        $sqlState = (string)$pe->getCode();
        $msgPe    = $pe->getMessage();
        if ($sqlState === '23505' || strpos($msgPe, 'DUPLICATE_TIME_LOG_TYPE') !== false) {
            throw new RuntimeException('รายการนี้ถูกบันทึกเป็นลำดับล่าสุดในเวรแล้ว กรุณาตรวจสอบสถานะเวร');
        }
        if ($sqlState === 'P0001' || strpos($msgPe, 'TIME_LOG_COOLDOWN') !== false) {
            throw new RuntimeException('ระบบกำลังหน่วงเวลาป้องกันการกดซ้ำ กรุณารอสักครู่แล้วลองใหม่');
        }
        throw $pe;
    }
    $_SESSION['tc_flash_ok'] = 'บันทึก "' . $typeLabels[$logType] . '" สำเร็จ (' . date('H:i:s') . ')';
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    $_SESSION['tc_flash_err'] = $e->getMessage();
}
    header('Location: timeclock.php');
    exit;
}

$msg = (string)($_SESSION['tc_flash_ok'] ?? '');
$err = (string)($_SESSION['tc_flash_err'] ?? '');
unset($_SESSION['tc_flash_ok'], $_SESSION['tc_flash_err']);

$canCheckIn    = !in_array($lastType, ['check_in', 'break_start', 'break_end'], true);
$canBreakStart = in_array($lastType, ['check_in', 'break_end'], true);
$canBreakEnd   = ($lastType === 'break_start');
$canCheckOut   = in_array($lastType, ['check_in', 'break_end'], true);

$stLogs = $pdo->prepare("SELECT t.*, b.name AS branch_name FROM time_logs t LEFT JOIN branches b ON b.id = t.branch_id WHERE t.employee_id = :eid AND t.logged_at::date = CURRENT_DATE ORDER BY t.logged_at DESC");
$stLogs->execute([':eid' => $empId]);
$todayLogs = $stLogs->fetchAll();
$bsUrl = 'https://' . 'cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css';
?><!DOCTYPE html>
<html lang="th"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>ลงเวลาทำงาน</title>
<link href="<?= $bsUrl ?>" rel="stylesheet"></head>
<body class="bg-light py-4"><div class="container" style="max-width:520px">
<div class="card border-0 shadow-sm rounded-4 p-4 mb-3">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <div><h5 class="fw-bold mb-0"><?= e($emp['full_name']) ?></h5><small class="text-muted">สาขา: <?= e($emp['branch_name'] ?? '-') ?> | กะ: <?= e($emp['shift_name'] ?? 'ปกติ') ?></small></div>
        <div class="d-flex gap-1">
            <?php if (in_array(hrNormalizeRole((string)$emp['role_code']), ['super_admin','executive','org_admin','hr','branch_manager','manager'], true)): ?><a href="../admin/dashboard.php" class="btn btn-dark btn-sm">Admin</a><?php endif; ?>
            <a href="leave_request.php" class="btn btn-outline-primary btn-sm">ยื่นใบลา</a>
        </div>
    </div>
    <div class="mb-3 d-flex gap-2">
        <?= $enforceGps ? '<span class="badge bg-primary">บังคับ GPS</span>' : '<span class="badge bg-secondary">ไม่บังคับ GPS</span>' ?>
        <?php if ($lastType==='check_in'||$lastType==='break_end') echo '<span class="badge bg-success">สถานะ: กำลังทำงาน</span>'; elseif ($lastType==='break_start') echo '<span class="badge bg-warning text-dark">สถานะ: กำลังพักเบรก</span>'; elseif ($lastType==='check_out') echo '<span class="badge bg-secondary">สถานะ: ออกงานแล้ว</span>'; else echo '<span class="badge bg-light text-dark border">สถานะ: ยังไม่เข้างาน</span>'; ?>
    </div>
    <div class="text-center bg-dark text-white rounded-3 py-3 mb-3">
        <div class="small text-secondary"><?= date('d/m/Y') ?></div>
        <div id="clock" class="fs-1 fw-bold"><?= date('H:i:s') ?></div>
        <div id="gpsStatus" class="small text-warning mt-1">กำลังค้นหาพิกัด GPS...</div>
        <button type="button" class="btn btn-outline-light btn-sm mt-2 py-0 px-2" style="font-size:0.75rem" onclick="fetchGps()">รีเฟรชพิกัด GPS</button>
    </div>
    <?php if ($msg): ?><div class="alert alert-success py-2 small"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="alert alert-danger py-2 small"><?= e($err) ?></div><?php endif; ?>
    <form method="POST" id="timeclockForm" data-cooldown="<?= (int)($cooldownRemaining ?? 0) ?>"><?= csrf_field() ?>
          <input type="hidden" name="latitude" id="lat"><input type="hidden" name="longitude" id="lng"><input type="hidden" name="accuracy" id="acc">
          <?php if (($cooldownRemaining ?? 0) > 0): ?>
          <div id="cooldownBanner" class="alert alert-warning py-2 small mb-2">กำลังหน่วงเวลาป้องกันการกดซ้ำ เหลืออีก <strong id="cooldownSec"><?= (int)$cooldownRemaining ?></strong> วินาที</div>
          <?php endif; ?>
          <?php if ($canOutsideCheck): ?>
          <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="outside_mode" value="1" id="outChk" onchange="document.getElementById('noteBox').classList.toggle('d-none', !this.checked)"><label class="form-check-label small text-muted" for="outChk">ลงเวลานอกพื้นที่ / Work from Home</label></div>
          <div id="noteBox" class="mb-3 d-none"><input type="text" name="note" class="form-control form-control-sm" placeholder="ระบุสถานที่หรือเหตุผล *"></div>
          <?php endif; ?>
          <div class="row g-2">
              <div class="col-6"><button type="submit" name="log_type" value="check_in" class="btn btn-success w-100 py-3 fw-bold tc-btn" <?= (($canCheckIn ?? false) && (($cooldownRemaining ?? 0) === 0))?'':'disabled' ?>>เข้างาน</button></div>
              <div class="col-6"><button type="submit" name="log_type" value="check_out" class="btn btn-danger w-100 py-3 fw-bold tc-btn" <?= (($canCheckOut ?? false) && (($cooldownRemaining ?? 0) === 0))?'':'disabled' ?>>ออกงาน</button></div>
              <div class="col-6"><button type="submit" name="log_type" value="break_start" class="btn btn-warning w-100 py-2 fw-bold tc-btn" <?= (($canBreakStart ?? false) && (($cooldownRemaining ?? 0) === 0))?'':'disabled' ?>>พักเบรก</button></div>
              <div class="col-6"><button type="submit" name="log_type" value="break_end" class="btn btn-info text-white w-100 py-2 fw-bold tc-btn" <?= (($canBreakEnd ?? false) && (($cooldownRemaining ?? 0) === 0))?'':'disabled' ?>>กลับจากเบรก</button></div>
          </div>
          <div id="timeclockHint" class="form-text text-muted mt-2">
            <?php if (($cooldownRemaining ?? 0) > 0): ?>
              กำลังหน่วงเวลาป้องกันการกดซ้ำ กรุณารอจนครบเวลาก่อนทำรายการถัดไป
            <?php elseif (!($canCheckIn ?? false) && (($canBreakStart ?? false) || ($canCheckOut ?? false))): ?>
              เข้างานแล้ว สามารถเลือก พักเบรก หรือ ออกงาน ได้ตามลำดับ
            <?php elseif ($canBreakEnd ?? false): ?>
              กำลังพักเบรก กรุณากด กลับจากเบรก ก่อนกด ออกงาน
            <?php else: ?>
              กรุณากด เข้างาน เพื่อเริ่มรอบการทำงานของวันนี้
            <?php endif; ?>
          </div>
      </form>
      <script>
      (function () {
        const form = document.getElementById('timeclockForm');
        if (!form) return;
        const btns = Array.from(form.querySelectorAll('.tc-btn'));
        const origDisabled = new Map(btns.map(b => [b, b.disabled]));
        let left = parseInt(form.dataset.cooldown || '0', 10) || 0;
        const secEl = document.getElementById('cooldownSec');
        const banner = document.getElementById('cooldownBanner');
        let timer = null;

        function setCooldownLock(active) {
          btns.forEach(b => {
            b.disabled = active ? true : Boolean(origDisabled.get(b));
          });
        }
        if (left > 0) {
          setCooldownLock(true);
          timer = setInterval(() => {
            left -= 1;
            if (secEl) secEl.textContent = String(Math.max(0, left));
            if (left <= 0) {
              clearInterval(timer);
              if (banner) banner.classList.add('d-none');
              setCooldownLock(false);
            }
          }, 1000);
        }
        form.addEventListener('submit', function (e) {
          if (form.dataset.submitting === '1') { e.preventDefault(); return; }
          form.dataset.submitting = '1';
          const submitter = e.submitter;
          const latVal = (document.getElementById('lat')?.value || '').trim();
          const lngVal = (document.getElementById('lng')?.value || '').trim();
          if (<?= json_encode((bool)$enforceGps) ?> && (!latVal || !lngVal)) {
            e.preventDefault();
            const hint = document.getElementById('timeclockHint') || document.getElementById('gpsStatus');
            if (hint) {
              hint.textContent = 'ยังไม่ได้รับพิกัด GPS กรุณากด "รีเฟรชพิกัด GPS" และอนุญาต Location ก่อนลงเวลา';
              hint.className = 'small text-danger mt-2 fw-semibold';
            }
            return;
          }
          btns.forEach(b => { b.disabled = true; });
          if (submitter) {
            submitter.textContent = 'กำลังบันทึก...';
          }
        });
      })();
      </script>
</div>
<div class="card border-0 shadow-sm rounded-4 p-3"><h6 class="fw-bold mb-2">ประวัติลงเวลาวันนี้</h6>
<table class="table table-sm small mb-0"><thead><tr><th>เวลา</th><th>รายการ</th><th>สาขา</th><th>สถานะ</th></tr></thead><tbody>
<?php if (!$todayLogs): ?><tr><td colspan="4" class="text-center text-muted py-2">ยังไม่มีรายการลงเวลาวันนี้</td></tr>
<?php else: foreach ($todayLogs as $l): ?>
<tr><td><?= date('H:i:s', strtotime((string)$l['logged_at'])) ?></td><td><?= e($typeLabels[$l['log_type']] ?? $l['log_type']) ?></td><td><?= e($l['branch_name']??'-') ?></td><td><?= e($l['status']) ?></td></tr>
<?php endforeach; endif; ?>
</tbody></table></div></div>
<script>
setInterval(()=>{document.getElementById('clock').textContent=new Date().toTimeString().split(' ')[0];},1000);
function fetchGps() {
    const el = document.getElementById('gpsStatus');
    el.textContent = 'กำลังค้นหาพิกัด GPS...'; el.className = 'small text-warning mt-1';
    if (!navigator.geolocation) { el.textContent = 'เบราว์เซอร์ไม่รองรับ GPS'; return; }
    navigator.geolocation.getCurrentPosition(
        p => { document.getElementById('lat').value = p.coords.latitude; document.getElementById('lng').value = p.coords.longitude; document.getElementById('acc').value = p.coords.accuracy; el.textContent = 'พร้อมลงเวลา (GPS ±' + Math.round(p.coords.accuracy) + ' ม.)'; el.className = 'small text-info mt-1'; },
        err => {
          const reason = err && err.code === 1
            ? 'ถูกบล็อกสิทธิ์ Location (กดไอคอนกุญแจ/ตั้งค่าเว็บเพื่ออนุญาต)'
            : (err && err.code === 3
              ? 'หมดเวลารอพิกัด GPS กดรีเฟรชพิกัด GPS อีกครั้ง'
              : 'ไม่สามารถอ่านพิกัด GPS ได้ กรุณาเปิด Location');
          el.textContent = reason;
          el.className = 'small text-danger mt-1';
        },
        { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
    );
}
fetchGps();
</script></body></html>