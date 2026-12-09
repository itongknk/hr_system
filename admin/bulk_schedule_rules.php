<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

$configPath = file_exists(__DIR__ . '/../config/config.php')
    ? __DIR__ . '/../config/config.php'
    : __DIR__ . '/../includes/config.php';
$authPath = file_exists(__DIR__ . '/../config/auth.php')
    ? __DIR__ . '/../config/auth.php'
    : __DIR__ . '/../includes/auth_check.php';

require_once $configPath;
require_once $authPath;

if (!isset($pdo) && isset($conn) && $conn instanceof PDO) {
    $pdo = $conn;
}

if (!($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Database connection not initialized');
}

$actor = function_exists('checkAccess')
    ? checkAccess(['admin', 'hr'], $pdo, false)
    : requireEmployeeAuth($pdo, false);
$csrf = function_exists('csrfToken') ? csrfToken() : '';

$successMsg = '';
$errorMsg   = '';

// โหลดรายการสาขาและกะ
$branches = [];
try {
    $branches = $pdo->query('SELECT id, branch_code, branch_name FROM branches WHERE is_active = 1 ORDER BY branch_name ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $branches = [];
}
$branchMap = [];
foreach ($branches as $b) {
    $branchMap[(int)$b['id']] = (string)$b['branch_name'];
}

$shifts = [];
try {
    $shifts = $pdo->query('SELECT id, shift_name, start_time, end_time, is_overnight FROM shifts WHERE is_active = 1 ORDER BY start_time ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $shifts = [];
}

// 1) บันทึกการอัปเดตเงื่อนไขแบบกลุ่ม (Bulk Employee Rules)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_bulk_rules'])) {
    if (function_exists('verifyCsrf')) {
        verifyCsrf($_POST['csrf_token'] ?? null, false);
    }

    $empIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['employee_ids'] ?? [])), static fn($v) => $v > 0)));
    if (empty($empIds)) {
        $errorMsg = 'กรุณาเลือกพนักงานอย่างน้อย 1 คน';
    } else {
        try {
            $pdo->beginTransaction();

            $setClauses = [];
            $baseParams = [];

            if (($_POST['set_default_branch'] ?? '') !== '') {
                $bId = (int)$_POST['set_default_branch'];
                $setClauses[] = 'default_branch_id = :def_bid';
                $setClauses[] = 'branch = :def_bname';
                $baseParams[':def_bid']   = $bId > 0 ? $bId : null;
                $baseParams[':def_bname'] = $branchMap[$bId] ?? null;
            }
            if (($_POST['set_default_shift'] ?? '') !== '') {
                $setClauses[] = 'shift_id = :def_sid';
                $baseParams[':def_sid'] = max(1, (int)$_POST['set_default_shift']);
            }
            if (($_POST['set_enforce_gps'] ?? '') !== '') {
                $setClauses[] = 'enforce_gps = :egps';
                $baseParams[':egps'] = (int)$_POST['set_enforce_gps'] === 1 ? 1 : 0;
            }
            if (($_POST['set_multi_branch'] ?? '') !== '') {
                $setClauses[] = 'allow_multi_branch = :amb';
                $baseParams[':amb'] = (int)$_POST['set_multi_branch'] === 1 ? 1 : 0;
            }
            if (($_POST['set_online_checkin'] ?? '') !== '') {
                $setClauses[] = 'allow_online_checkin = :aon';
                $baseParams[':aon'] = (int)$_POST['set_online_checkin'] === 1 ? 1 : 0;
            }
            if (($_POST['set_scanner_checkin'] ?? '') !== '') {
                $setClauses[] = 'allow_scanner_checkin = :asc';
                $baseParams[':asc'] = (int)$_POST['set_scanner_checkin'] === 1 ? 1 : 0;
            }

            if (!empty($setClauses)) {
                $placeholders = implode(',', array_fill(0, count($empIds), '?'));
                $sql = 'UPDATE employees SET ' . implode(', ', $setClauses) . " WHERE id IN ({$placeholders})";
                // แปลง named params เป็น positional เพื่อใช้กับ IN (...)
                $posValues = array_values($baseParams);
                $sqlPos = preg_replace('/:[a-zA-Z0-9_]+/', '?', $sql);
                $stmtUpd = $pdo->prepare($sqlPos);
                $stmtUpd->execute(array_merge($posValues, $empIds));
            }

            // เพิ่มสิทธิ์สาขาที่เข้าได้แบบกลุ่ม (ไม่ลบของเดิม ใช้ INSERT IGNORE)
            $addBranches = array_filter(array_map('intval', (array)($_POST['bulk_allowed_branches'] ?? [])), static fn($v) => $v > 0);
            if (!empty($addBranches)) {
                $insB = $pdo->prepare('INSERT IGNORE INTO employee_allowed_branches (employee_id, branch_id, is_primary) VALUES (:eid, :bid, 0)');
                foreach ($empIds as $eid) {
                    foreach ($addBranches as $bid) {
                        $insB->execute([':eid' => $eid, ':bid' => $bid]);
                    }
                }
            }

            // เพิ่มสิทธิ์กะที่เข้าได้แบบกลุ่ม (ไม่ลบของเดิม ใช้ INSERT IGNORE)
            $addShifts = array_filter(array_map('intval', (array)($_POST['bulk_allowed_shifts'] ?? [])), static fn($v) => $v > 0);
            if (!empty($addShifts)) {
                $insS = $pdo->prepare('INSERT IGNORE INTO employee_allowed_shifts (employee_id, shift_id, is_primary) VALUES (:eid, :sid, 0)');
                foreach ($empIds as $eid) {
                    foreach ($addShifts as $sid) {
                        $insS->execute([':eid' => $eid, ':sid' => $sid]);
                    }
                }
            }

            $pdo->commit();
            $successMsg = 'อัปเดตเงื่อนไขการลงเวลาแบบกลุ่มให้พนักงาน ' . count($empIds) . ' คนเรียบร้อยแล้ว';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMsg = 'เกิดข้อผิดพลาดในการบันทึกแบบกลุ่ม: ' . $e->getMessage();
        }
    }
}

// 2) บันทึกตารางกะและสาขาแบบกลุ่มตามช่วงวันที่ (Bulk Roster)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_bulk_roster'])) {
    if (function_exists('verifyCsrf')) {
        verifyCsrf($_POST['csrf_token'] ?? null, false);
    }

    $empIds    = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['employee_ids'] ?? [])), static fn($v) => $v > 0)));
    $dateFrom  = trim((string)($_POST['date_from'] ?? ''));
    $dateTo    = trim((string)($_POST['date_to'] ?? ''));
    $weekdays  = array_map('intval', (array)($_POST['weekdays'] ?? [1, 2, 3, 4, 5, 6, 7])); // 1=Mon .. 7=Sun
    $branchId  = (int)($_POST['roster_branch_id'] ?? 0);
    $shiftId   = (int)($_POST['roster_shift_id'] ?? 0);
    $isDayOff  = isset($_POST['roster_day_off']) ? 1 : 0;
    $note      = mb_substr(trim((string)($_POST['roster_note'] ?? '')), 0, 255);
    $replaceDay = isset($_POST['replace_existing_day']) ? 1 : 0;

    if (empty($empIds)) {
        $errorMsg = 'กรุณาเลือกพนักงานอย่างน้อย 1 คน';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) || $dateFrom > $dateTo) {
        $errorMsg = 'กรุณาระบุช่วงวันที่เริ่มต้นและสิ้นสุดให้ถูกต้อง';
    } elseif ($isDayOff === 0 && $shiftId <= 0) {
        $errorMsg = 'กรุณาเลือกกะเวลาทำงาน (หรือติ๊กเป็นวันหยุด)';
    } else {
        try {
            $pdo->beginTransaction();

            $startDt = new DateTimeImmutable($dateFrom);
            $endDt   = new DateTimeImmutable($dateTo);
            $actorId = (int)($actor['id'] ?? 0);

            $delStmt = $pdo->prepare('DELETE FROM employee_schedules WHERE employee_id = :eid AND work_date = :wdate');
            $insStmt = $pdo->prepare(
                'INSERT INTO employee_schedules (employee_id, work_date, branch_id, shift_id, is_day_off, note, updated_by)
                 VALUES (:eid, :wdate, :bid, :sid, :off, :note, :uid)
                 ON DUPLICATE KEY UPDATE branch_id = VALUES(branch_id), is_day_off = VALUES(is_day_off), note = VALUES(note), updated_by = VALUES(updated_by)'
            );

            $totalRows = 0;
            for ($cur = $startDt; $cur <= $endDt; $cur = $cur->modify('+1 day')) {
                $dow = (int)$cur->format('N'); // 1..7
                if (!in_array($dow, $weekdays, true)) {
                    continue;
                }
                $wDate = $cur->format('Y-m-d');
                foreach ($empIds as $eid) {
                    if ($replaceDay === 1) {
                        $delStmt->execute([':eid' => $eid, ':wdate' => $wDate]);
                    }
                    $insStmt->execute([
                        ':eid'   => $eid,
                        ':wdate' => $wDate,
                        ':bid'   => $branchId > 0 ? $branchId : null,
                        ':sid'   => $isDayOff === 1 ? null : $shiftId,
                        ':off'   => $isDayOff,
                        ':note'  => $note !== '' ? $note : null,
                        ':uid'   => $actorId > 0 ? $actorId : null,
                    ]);
                    $totalRows++;
                }
            }

            $pdo->commit();
            $successMsg = "จัดตารางกะ/สาขาแบบกลุ่มเรียบร้อยแล้ว (บันทึกทั้งหมด {$totalRows} รายการ)";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMsg = 'เกิดข้อผิดพลาดในการจัดตารางกะ: ' . $e->getMessage();
        }
    }
}

// โหลดรายชื่อพนักงานทั้งหมด (พร้อมตัวกรองแผนก/สาขา)
$filterDept   = trim((string)($_GET['dept'] ?? ''));
$filterBranch = trim((string)($_GET['branch'] ?? ''));

$where  = ["status = 'Approved'"];
$params = [];
if ($filterDept !== '') {
    $where[] = 'department = :dept';
    $params[':dept'] = $filterDept;
}
if ($filterBranch !== '') {
    $where[] = 'branch = :branch';
    $params[':branch'] = $filterBranch;
}

$sqlEmp = 'SELECT e.id, e.employee_code, e.full_name, e.department, e.branch, e.shift_id, e.enforce_gps, e.allow_multi_branch
           FROM employees e
           WHERE ' . implode(' AND ', $where) . '
           ORDER BY e.department ASC, e.full_name ASC';
$stmtEmp = $pdo->prepare($sqlEmp);
$stmtEmp->execute($params);
$employees = $stmtEmp->fetchAll(PDO::FETCH_ASSOC);

$departments = $pdo->query("SELECT DISTINCT department FROM employees WHERE department IS NOT NULL AND department != '' ORDER BY department ASC")->fetchAll(PDO::FETCH_COLUMN);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>กำหนดเงื่อนไขและตารางกะแบบกลุ่ม - HR System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
</head>
<body class="bg-light py-4">
<div class="container" style="max-width: 1140px;">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h4 class="fw-bold mb-0">จัดการเงื่อนไขลงเวลา &amp; ตารางกะแบบกลุ่ม (Bulk Assignment)</h4>
            <small class="text-muted">เลือกพนักงานหลายคนเพื่อตั้งค่า GPS ข้ามสาขา หลายกะ หรือจัดตารางกะล่วงหน้าพร้อมกัน</small>
        </div>
        <a href="index.php" class="btn btn-secondary btn-sm">กลับหน้าหลัก</a>
    </div>

    <?php if ($successMsg !== ''): ?>
        <div class="alert alert-success"><?= htmlspecialchars($successMsg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($errorMsg !== ''): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <!-- ตัวกรองรายชื่อพนักงาน -->
    <form method="GET" class="card card-body border-0 shadow-sm mb-3">
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small fw-bold">กรองตามแผนก</label>
                <select name="dept" class="form-select form-select-sm">
                    <option value="">-- ทุกแผนก --</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?= htmlspecialchars((string)$d, ENT_QUOTES, 'UTF-8') ?>" <?= $filterDept === (string)$d ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string)$d, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-bold">กรองตามสาขาหลัก</label>
                <select name="branch" class="form-select form-select-sm">
                    <option value="">-- ทุกสาขา --</option>
                    <?php foreach ($branches as $b): ?>
                        <option value="<?= htmlspecialchars((string)$b['branch_name'], ENT_QUOTES, 'UTF-8') ?>" <?= $filterBranch === (string)$b['branch_name'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string)$b['branch_name'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-dark btn-sm">กรองรายชื่อ</button>
                <a href="bulk_schedule_rules.php" class="btn btn-outline-secondary btn-sm">ล้างตัวกรอง</a>
            </div>
        </div>
    </form>

    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

        <div class="row g-3">
            <!-- คอลัมน์ซ้าย: เลือกพนักงาน -->
            <div class="col-lg-5">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-white d-flex justify-content-between align-items-center">
                        <span class="fw-bold">1. เลือกพนักงาน (<?= count($employees) ?> คน)</span>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="selectAllEmp" onclick="document.querySelectorAll('.emp-chk').forEach(c => c.checked = this.checked)">
                            <label class="form-check-label small" for="selectAllEmp">เลือกทั้งหมด</label>
                        </div>
                    </div>
                    <div class="card-body p-0" style="max-height: 540px; overflow-y: auto;">
                        <table class="table table-hover table-sm mb-0 align-middle">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th style="width: 36px;"></th>
                                    <th>ชื่อ-นามสกุล</th>
                                    <th>สาขา / แผนก</th>
                                    <th>สิทธิ์</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($employees as $emp): ?>
                                    <?php $eid = (int)$emp['id']; ?>
                                    <tr>
                                        <td class="ps-3">
                                            <input class="form-check-input emp-chk" type="checkbox" name="employee_ids[]" value="<?= $eid ?>" id="emp_<?= $eid ?>">
                                        </td>
                                        <td>
                                            <label for="emp_<?= $eid ?>" class="fw-semibold d-block mb-0" style="cursor:pointer;">
                                                <?= htmlspecialchars((string)$emp['full_name'], ENT_QUOTES, 'UTF-8') ?>
                                            </label>
                                            <small class="text-muted"><?= htmlspecialchars((string)($emp['employee_code'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></small>
                                        </td>
                                        <td class="small">
                                            <div><?= htmlspecialchars((string)($emp['branch'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></div>
                                            <div class="text-muted"><?= htmlspecialchars((string)($emp['department'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></div>
                                        </td>
                                        <td class="small">
                                            <?php if ((int)($emp['enforce_gps'] ?? 1) === 1): ?>
                                                <span class="badge bg-info text-dark">GPS</span>
                                            <?php endif; ?>
                                            <?php if ((int)($emp['allow_multi_branch'] ?? 0) === 1): ?>
                                                <span class="badge bg-success">หลายสาขา</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- คอลัมน์ขวา: เลือกรูปแบบการกำหนดค่า -->
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white">
                        <ul class="nav nav-tabs card-header-tabs" role="tablist">
                            <li class="nav-item">
                                <button class="nav-link active fw-bold" data-bs-toggle="tab" data-bs-target="#tab-rules" type="button">2A. ตั้งค่าเงื่อนไขลงเวลาแบบกลุ่ม</button>
                            </li>
                            <li class="nav-item">
                                <button class="nav-link fw-bold" data-bs-toggle="tab" data-bs-target="#tab-roster" type="button">2B. จัดตารางกะและสาขารายวัน</button>
                            </li>
                        </ul>
                    </div>
                    <div class="card-body tab-content">
                        <!-- TAB 2A: ตั้งค่าเงื่อนไขแบบกลุ่ม -->
                        <div class="tab-pane fade show active" id="tab-rules">
                            <p class="small text-muted">เลือกเฉพาะหัวข้อที่ต้องการเปลี่ยน (ช่องที่เลือก "-- ไม่เปลี่ยนแปลง --" จะคงค่าเดิมของแต่ละคนไว้)</p>

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-bold small">กำหนดสาขาหลักใหม่</label>
                                    <select name="set_default_branch" class="form-select form-select-sm">
                                        <option value="">-- ไม่เปลี่ยนแปลง --</option>
                                        <?php foreach ($branches as $b): ?>
                                            <option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars((string)$b['branch_name'], ENT_QUOTES, 'UTF-8') ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold small">กำหนดกะเริ่มต้นใหม่</label>
                                    <select name="set_default_shift" class="form-select form-select-sm">
                                        <option value="">-- ไม่เปลี่ยนแปลง --</option>
                                        <?php foreach ($shifts as $s): ?>
                                            <option value="<?= (int)$s['id'] ?>"><?= htmlspecialchars((string)$s['shift_name'], ENT_QUOTES, 'UTF-8') ?> (<?= substr((string)$s['start_time'], 0, 5) ?>-<?= substr((string)$s['end_time'], 0, 5) ?>)</option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold small">บังคับตรวจสอบ GPS</label>
                                    <select name="set_enforce_gps" class="form-select form-select-sm">
                                        <option value="">-- ไม่เปลี่ยนแปลง --</option>
                                        <option value="1">เปิด (บังคับตรวจ GPS)</option>
                                        <option value="0">ปิด (ไม่ต้องตรวจ GPS)</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold small">อนุญาตลงเวลาข้ามสาขา</label>
                                    <select name="set_multi_branch" class="form-select form-select-sm">
                                        <option value="">-- ไม่เปลี่ยนแปลง --</option>
                                        <option value="1">เปิด (ลงเวลาต่างสาขาได้)</option>
                                        <option value="0">ปิด (เฉพาะสาขาที่กำหนด)</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold small">ช่องทางออนไลน์ (LINE / เว็บ)</label>
                                    <select name="set_online_checkin" class="form-select form-select-sm">
                                        <option value="">-- ไม่เปลี่ยนแปลง --</option>
                                        <option value="1">อนุญาต</option>
                                        <option value="0">ไม่อนุญาต</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold small">ช่องทางเครื่องสแกนประจำสาขา</label>
                                    <select name="set_scanner_checkin" class="form-select form-select-sm">
                                        <option value="">-- ไม่เปลี่ยนแปลง --</option>
                                        <option value="1">อนุญาต</option>
                                        <option value="0">ไม่อนุญาต</option>
                                    </select>
                                </div>
                            </div>

                            <?php if (!empty($branches)): ?>
                            <div class="mb-3">
                                <label class="form-label fw-bold small">เพิ่มสิทธิ์สาขาที่เข้าลงเวลาได้ (เลือกได้หลายสาขา)</label>
                                <div class="border rounded p-2 bg-light">
                                    <div class="row g-1">
                                        <?php foreach ($branches as $b): ?>
                                            <div class="col-md-4 col-6">
                                                <div class="form-check">
                                                    <input class="form-check-input" type="checkbox" name="bulk_allowed_branches[]" value="<?= (int)$b['id'] ?>" id="bab_<?= (int)$b['id'] ?>">
                                                    <label class="form-check-label small" for="bab_<?= (int)$b['id'] ?>"><?= htmlspecialchars((string)$b['branch_name'], ENT_QUOTES, 'UTF-8') ?></label>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>

                            <?php if (!empty($shifts)): ?>
                            <div class="mb-3">
                                <label class="form-label fw-bold small">เพิ่มสิทธิ์กะเวลาที่เข้าได้ (เลือกได้หลายกะ)</label>
                                <div class="border rounded p-2 bg-light">
                                    <div class="row g-1">
                                        <?php foreach ($shifts as $s): ?>
                                            <div class="col-md-6">
                                                <div class="form-check">
                                                    <input class="form-check-input" type="checkbox" name="bulk_allowed_shifts[]" value="<?= (int)$s['id'] ?>" id="bas_<?= (int)$s['id'] ?>">
                                                    <label class="form-check-label small" for="bas_<?= (int)$s['id'] ?>"><?= htmlspecialchars((string)$s['shift_name'], ENT_QUOTES, 'UTF-8') ?></label>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>

                            <button type="submit" name="apply_bulk_rules" class="btn btn-primary w-100 fw-bold">บันทึกเงื่อนไขให้พนักงานที่เลือก</button>
                        </div>

                        <!-- TAB 2B: จัดตารางกะและสาขารายวัน -->
                        <div class="tab-pane fade" id="tab-roster">
                            <p class="small text-muted">ใช้สำหรับจัดกะล่วงหน้า หรือส่งทีมไปช่วยงานสาขาอื่นในช่วงวันที่กำหนด (1 คนมีได้หลายกะในวันเดียวหากไม่ติ๊กล้างของเดิม)</p>

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-bold small">ตั้งแต่วันที่</label>
                                    <input type="date" name="date_from" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold small">ถึงวันที่</label>
                                    <input type="date" name="date_to" class="form-control form-control-sm" value="<?= date('Y-m-d', strtotime('+6 days')) ?>">
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-bold small d-block">เฉพาะวันในสัปดาห์</label>
                                <?php
                                    $dayNames = [1 => 'จ.', 2 => 'อ.', 3 => 'พ.', 4 => 'พฤ.', 5 => 'ศ.', 6 => 'ส.', 7 => 'อา.'];
                                    foreach ($dayNames as $dNum => $dLabel):
                                ?>
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="checkbox" name="weekdays[]" value="<?= $dNum ?>" id="wd_<?= $dNum ?>" checked>
                                        <label class="form-check-label small" for="wd_<?= $dNum ?>"><?= $dLabel ?></label>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-bold small">สาขาที่เข้าปฏิบัติงาน</label>
                                    <select name="roster_branch_id" class="form-select form-select-sm">
                                        <option value="0">-- ใช้สาขาหลักของแต่ละคน --</option>
                                        <?php foreach ($branches as $b): ?>
                                            <option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars((string)$b['branch_name'], ENT_QUOTES, 'UTF-8') ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold small">กะเวลาทำงาน</label>
                                    <select name="roster_shift_id" class="form-select form-select-sm">
                                        <option value="0">-- เลือกกะเวลา --</option>
                                        <?php foreach ($shifts as $s): ?>
                                            <option value="<?= (int)$s['id'] ?>"><?= htmlspecialchars((string)$s['shift_name'], ENT_QUOTES, 'UTF-8') ?> (<?= substr((string)$s['start_time'], 0, 5) ?>-<?= substr((string)$s['end_time'], 0, 5) ?>)</option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-bold small">หมายเหตุ (เช่น ไปช่วยเปิดสาขาใหม่ / กะพิเศษ)</label>
                                <input type="text" name="roster_note" class="form-control form-control-sm" placeholder="ระบุหมายเหตุ (ถ้ามี)">
                            </div>

                            <div class="d-flex flex-column gap-2 mb-3 bg-light p-2 rounded border">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="roster_day_off" value="1" id="roster_day_off">
                                    <label class="form-check-label small fw-semibold" for="roster_day_off">กำหนดช่วงนี้เป็น "วันหยุดประจำสัปดาห์ (Day Off)"</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="replace_existing_day" value="1" id="replace_existing_day" checked>
                                    <label class="form-check-label small" for="replace_existing_day">เขียนทับกะเดิมของวันนั้น (เอาออกหากต้องการเพิ่มกะที่ 2 ในวันเดียวกัน)</label>
                                </div>
                            </div>

                            <button type="submit" name="apply_bulk_roster" class="btn btn-success w-100 fw-bold">บันทึกตารางกะ/สาขาให้พนักงานที่เลือก</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
</body>
</html>