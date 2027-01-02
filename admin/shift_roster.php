<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';

$actor = hrRequireRole($pdo, ['super_admin', 'executive', 'org_admin', 'hr', 'branch_manager', 'manager']);
$orgId = (string)($_SESSION['organization_id'] ?? '');
$actorId = (string)($actor['id'] ?? $_SESSION['employee_id'] ?? '');

if (isset($_GET['download_template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="shift_roster_template.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['employee_code', 'work_date', 'shift_name', 'is_day_off', 'note']);
    fputcsv($out, ['EMP001', date('Y-m-d'), 'กะเช้า', '0', '']);
    fputcsv($out, ['EMP002', date('Y-m-d'), '', '1', 'วันหยุดประจำสัปดาห์']);
    fclose($out);
    exit;
}

$month = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['month'] ?? '')) ? (string)$_GET['month'] : date('Y-m');
[$year, $mon] = array_map('intval', explode('-', $month));
$daysInMonth = cal_days_in_month(CAL_GREGORIAN, $mon, $year);

$summary = ['inserted' => 0, 'errors' => [], 'msg' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('require_csrf')) {
        require_csrf();
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'upload_roster') {
        if (empty($_FILES['roster_file']['tmp_name']) || (int)$_FILES['roster_file']['error'] !== UPLOAD_ERR_OK) {
            $summary['errors'][] = 'กรุณาเลือกไฟล์ CSV ที่ต้องการอัปโหลด';
        } else {
            $ext = strtolower(pathinfo((string)$_FILES['roster_file']['name'], PATHINFO_EXTENSION));
            if ($ext !== 'csv') {
                $summary['errors'][] = 'รองรับไฟล์ .csv (บันทึกจาก Excel เป็น CSV UTF-8)';
            } else {
                $empMap = [];
                $stEmp = $pdo->prepare("SELECT id, employee_code, branch_id FROM employees WHERE organization_id = :oid");
                $stEmp->execute([':oid' => $orgId]);
                foreach ($stEmp->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $empMap[strtoupper(trim((string)$r['employee_code']))] = [
                        'id' => (string)$r['id'],
                        'branch_id' => $r['branch_id'] ? (string)$r['branch_id'] : null,
                    ];
                }

                $shiftMap = [];
                $stShift = $pdo->prepare("SELECT id, name FROM shifts WHERE organization_id = :oid AND COALESCE(is_active, true) = true");
                $stShift->execute([':oid' => $orgId]);
                foreach ($stShift->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $shiftMap[mb_strtolower(trim((string)$r['name']), 'UTF-8')] = (string)$r['id'];
                }

                $fh = fopen((string)$_FILES['roster_file']['tmp_name'], 'rb');
                $pdo->beginTransaction();
                try {
                    $lineNo = 0;
                    $sql = "
                        INSERT INTO employee_schedules
                            (organization_id, employee_id, work_date, branch_id, shift_id, is_day_off, note, updated_by)
                        VALUES
                            (:oid, :eid, :wdate, :bid, :sid, :off, :note, :uid)
                        ON CONFLICT (organization_id, employee_id, work_date)
                        DO UPDATE SET
                            branch_id = COALESCE(EXCLUDED.branch_id, employee_schedules.branch_id),
                            shift_id = EXCLUDED.shift_id,
                            is_day_off = EXCLUDED.is_day_off,
                            note = EXCLUDED.note,
                            updated_by = EXCLUDED.updated_by
                    ";
                    $stmt = $pdo->prepare($sql);

                    while (($row = fgetcsv($fh)) !== false) {
                        $lineNo++;
                        if ($lineNo === 1 && isset($row[0])) {
                            $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$row[0]);
                            if (strtolower(trim((string)$row[0])) === 'employee_code') {
                                continue;
                            }
                        }
                        if (count(array_filter($row, static fn($v) => trim((string)$v) !== '')) === 0) {
                            continue;
                        }

                        $code = strtoupper(trim((string)($row[0] ?? '')));
                        $wdate = trim((string)($row[1] ?? ''));
                        $shiftRaw = trim((string)($row[2] ?? ''));
                        $offRaw = strtolower(trim((string)($row[3] ?? '0')));
                        $note = trim((string)($row[4] ?? ''));

                        if (!isset($empMap[$code])) {
                            $summary['errors'][] = "แถว {$lineNo}: ไม่พบรหัสพนักงาน {$code}";
                            continue;
                        }
                        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $wdate)) {
                            $summary['errors'][] = "แถว {$lineNo}: รูปแบบวันที่ไม่ถูกต้อง ({$wdate})";
                            continue;
                        }

                        $shiftKey = mb_strtolower($shiftRaw, 'UTF-8');
                        $isDayOff = in_array($offRaw, ['1', 'true', 'yes', 'y', 'off'], true)
                            || in_array($shiftKey, ['off', 'หยุด', 'วันหยุด'], true);

                        $shiftId = null;
                        if (!$isDayOff && $shiftKey !== '') {
                            if (!isset($shiftMap[$shiftKey])) {
                                $summary['errors'][] = "แถว {$lineNo}: ไม่พบชื่อกะ \"{$shiftRaw}\"";
                                continue;
                            }
                            $shiftId = $shiftMap[$shiftKey];
                        }

                        $stmt->execute([
                            ':oid'   => $orgId,
                            ':eid'   => $empMap[$code]['id'],
                            ':wdate' => $wdate,
                            ':bid'   => $empMap[$code]['branch_id'],
                            ':sid'   => $shiftId,
                            ':off'   => $isDayOff ? 't' : 'f',
                            ':note'  => $note !== '' ? $note : null,
                            ':uid'   => $actorId !== '' ? $actorId : null,
                        ]);
                        $summary['inserted']++;
                    }
                    fclose($fh);
                    $pdo->commit();
                    $summary['msg'] = "อัปโหลดสำเร็จ {$summary['inserted']} รายการ";
                } catch (Throwable $e) {
                    if (is_resource($fh)) { fclose($fh); }
                    $pdo->rollBack();
                    $summary['errors'][] = 'อัปโหลดล้มเหลว: ' . $e->getMessage();
                }
            }
        }
    } elseif ($action === 'quick_set') {
        $empId = trim((string)($_POST['employee_id'] ?? ''));
        $wdate = trim((string)($_POST['work_date'] ?? ''));
        $shiftId = trim((string)($_POST['shift_id'] ?? ''));
        $isDayOff = !empty($_POST['is_day_off']);
        if ($empId !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $wdate)) {
            $stmt = $pdo->prepare("
                INSERT INTO employee_schedules
                    (organization_id, employee_id, work_date, shift_id, is_day_off, updated_by)
                VALUES
                    (:oid, :eid, :wdate, :sid, :off, :uid)
                ON CONFLICT (organization_id, employee_id, work_date)
                DO UPDATE SET shift_id = EXCLUDED.shift_id, is_day_off = EXCLUDED.is_day_off, updated_by = EXCLUDED.updated_by
            ");
            $stmt->execute([
                ':oid'   => $orgId,
                ':eid'   => $empId,
                ':wdate' => $wdate,
                ':sid'   => (!$isDayOff && $shiftId !== '') ? $shiftId : null,
                ':off'   => $isDayOff ? 't' : 'f',
                ':uid'   => $actorId !== '' ? $actorId : null,
            ]);
            $summary['msg'] = 'บันทึกตารางเวรเรียบร้อย';
        }
    }
}

$stEmps = $pdo->prepare("SELECT id, employee_code, full_name FROM employees WHERE organization_id = :oid AND status = 'active' ORDER BY employee_code, full_name");
$stEmps->execute([':oid' => $orgId]);
$employees = $stEmps->fetchAll(PDO::FETCH_ASSOC);

$stShifts = $pdo->prepare("SELECT id, name FROM shifts WHERE organization_id = :oid AND COALESCE(is_active, true) = true ORDER BY start_time");
$stShifts->execute([':oid' => $orgId]);
$shifts = $stShifts->fetchAll(PDO::FETCH_ASSOC);
$shiftNameMap = array_column($shifts, 'name', 'id');

$startDate = sprintf('%04d-%02d-01', $year, $mon);
$endDate   = sprintf('%04d-%02d-%02d', $year, $mon, $daysInMonth);
$stSched = $pdo->prepare("
    SELECT employee_id, work_date, shift_id, is_day_off
    FROM employee_schedules
    WHERE organization_id = :oid AND work_date BETWEEN :d1 AND :d2
");
$stSched->execute([':oid' => $orgId, ':d1' => $startDate, ':d2' => $endDate]);
$grid = [];
foreach ($stSched->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $grid[(string)$r['employee_id']][(string)$r['work_date']] = $r;
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <title>จัดตารางเวร & อัปโหลด</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="d-flex">
  <?php if (is_file(__DIR__ . '/../includes/admin_nav.php')) { require __DIR__ . '/../includes/admin_nav.php'; } ?>
  <main class="flex-grow-1 p-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
      <h4 class="fw-bold mb-0">📅 จัดตารางเวรรายเดือน & อัปโหลด CSV/Excel</h4>
      <div class="d-flex gap-2">
        <a href="?download_template=1" class="btn btn-outline-success btn-sm">⬇ ดาวน์โหลดเทมเพลต CSV</a>
        <a href="bulk_schedule_rules.php" class="btn btn-outline-secondary btn-sm">กฎจัดตารางแบบกลุ่ม</a>
      </div>
    </div>

    <?php if ($summary['msg'] !== ''): ?>
      <div class="alert alert-success"><?= htmlspecialchars($summary['msg'], ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php foreach ($summary['errors'] as $err): ?>
      <div class="alert alert-warning py-1 small"><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endforeach; ?>

    <div class="card p-3 mb-4">
      <form method="POST" enctype="multipart/form-data" class="row g-2 align-items-end">
        <?php if (function_exists('csrf_field')) { echo csrf_field(); } ?>
        <input type="hidden" name="action" value="upload_roster">
        <div class="col-md-6">
          <label class="form-label small fw-bold">อัปโหลดไฟล์ตารางเวร (.csv UTF-8 จาก Excel)</label>
          <input type="file" name="roster_file" accept=".csv,text/csv" class="form-control form-control-sm" required>
        </div>
        <div class="col-md-3">
          <button type="submit" class="btn btn-primary btn-sm w-100">อัปโหลดและอัปเดตตาราง</button>
        </div>
      </form>
    </div>

    <form method="GET" class="row g-2 mb-3 align-items-end">
      <div class="col-auto">
        <label class="form-label small mb-1">เดือน</label>
        <input type="month" name="month" value="<?= htmlspecialchars($month, ENT_QUOTES, 'UTF-8') ?>" class="form-control form-control-sm">
      </div>
      <div class="col-auto">
        <button class="btn btn-dark btn-sm">ดูตาราง</button>
      </div>
    </form>

    <div class="table-responsive bg-white border rounded">
      <table class="table table-bordered table-sm align-middle mb-0 text-center">
        <thead class="table-light">
          <tr>
            <th class="text-start" style="min-width:180px;">พนักงาน</th>
            <?php for ($d = 1; $d <= $daysInMonth; $d++): ?>
              <th style="min-width:68px;"><?= $d ?></th>
            <?php endfor; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($employees as $emp): $eid = (string)$emp['id']; ?>
            <tr>
              <td class="text-start small">
                <strong><?= htmlspecialchars((string)$emp['full_name'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                <span class="text-muted"><?= htmlspecialchars((string)$emp['employee_code'], ENT_QUOTES, 'UTF-8') ?></span>
              </td>
              <?php for ($d = 1; $d <= $daysInMonth; $d++):
                $dateStr = sprintf('%04d-%02d-%02d', $year, $mon, $d);
                $cell = $grid[$eid][$dateStr] ?? null;
                $isOff = $cell && !empty($cell['is_day_off']);
                $sName = ($cell && !empty($cell['shift_id'])) ? ($shiftNameMap[(string)$cell['shift_id']] ?? 'กะ') : '-';
              ?>
                <td class="small <?= $isOff ? 'table-secondary' : '' ?>"><?= $isOff ? 'หยุด' : htmlspecialchars($sName, ENT_QUOTES, 'UTF-8') ?></td>
              <?php endfor; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </main>
</div>
</body>
</html>
