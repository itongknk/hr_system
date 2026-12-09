<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Bangkok');

$configPath = file_exists(__DIR__ . '/../config/config.php')
    ? __DIR__ . '/../config/config.php'
    : __DIR__ . '/config.php';
$authPath = file_exists(__DIR__ . '/../config/auth.php')
    ? __DIR__ . '/../config/auth.php'
    : (__DIR__ . '/../includes/auth_check.php');
$commonPath = file_exists(__DIR__ . '/../includes/user_common.php')
    ? __DIR__ . '/../includes/user_common.php'
    : __DIR__ . '/user_common.php';

require_once $configPath;
if (file_exists($authPath)) {
    require_once $authPath;
}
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

function hrLeaveIsApproved(string $status): bool
{
    $s = strtolower(trim($status));
    return $s === '' || in_array($s, ['approved', 'approve', 'active', '1', 'true'], true);
}

function hrLeaveResolveFallbackUrl(): string
{
    if (file_exists(__DIR__ . '/../register_2.php')) {
        return '../register_2.php';
    }
    if (file_exists(__DIR__ . '/../index.php')) {
        return '../index.php';
    }
    return '../register_2.php';
}

function hrLeaveResolveActor(PDO $pdo, $currentAuthUser = null): ?array
{
    if (function_exists('hrUserResolveActor')) {
        $resolved = hrUserResolveActor($pdo, is_array($currentAuthUser) ? $currentAuthUser : null);
        if (is_array($resolved) && !empty($resolved)) {
            return $resolved;
        }
    }

    if (is_array($currentAuthUser) && !empty($currentAuthUser)) {
        return $currentAuthUser;
    }

    if (function_exists('getCurrentUser')) {
        try {
            $gcu = getCurrentUser($pdo);
            if (is_array($gcu) && !empty($gcu)) {
                return $gcu;
            }
        } catch (Throwable $e) {
            error_log('leave_request getCurrentUser error: ' . $e->getMessage());
        }
    }

    $empCols = [];
    try {
        $stmtCols = $pdo->query('SHOW COLUMNS FROM `employees`');
        foreach ($stmtCols->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
            if (!empty($cRow['Field'])) {
                $empCols[] = (string)$cRow['Field'];
            }
        }
    } catch (Throwable $e) {
        return null;
    }

    $hasLineId = in_array('line_user_id', $empCols, true);
    $hasStatus = in_array('status', $empCols, true);
    $hasRole   = in_array('role', $empCols, true);

    $sessLine  = $hasLineId ? trim((string)($_SESSION['line_user_id'] ?? $_SESSION['pending_line_user_id'] ?? '')) : '';
    $sessEmpId = (int)($_SESSION['employee_id'] ?? $_SESSION['user_id'] ?? $_SESSION['emp_id'] ?? 0);
    $sessCode  = trim((string)($_SESSION['employee_code'] ?? ''));

    try {
        if ($sessLine !== '') {
            $stmt = $pdo->prepare('SELECT * FROM `employees` WHERE TRIM(`line_user_id`) = :lid LIMIT 1');
            $stmt->execute([':lid' => $sessLine]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
        }
        if ($sessEmpId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM `employees` WHERE `id` = :id LIMIT 1');
            $stmt->execute([':id' => $sessEmpId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
        }
        if ($sessCode !== '' && in_array('employee_code', $empCols, true)) {
            $stmt = $pdo->prepare('SELECT * FROM `employees` WHERE TRIM(`employee_code`) = :code LIMIT 1');
            $stmt->execute([':code' => $sessCode]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
        }

        $sessRole = trim((string)($_SESSION['role'] ?? $_SESSION['user_role'] ?? ''));
        if ($sessRole !== '' && $hasRole) {
            $normRole = function_exists('hrUserNormalizeRole') ? hrUserNormalizeRole($sessRole) : strtolower($sessRole);
            $sql = 'SELECT * FROM `employees` WHERE LOWER(TRIM(`role`)) = :r_raw OR LOWER(TRIM(`role`)) = :r_norm';
            $params = [
                ':r_raw'  => strtolower($sessRole),
                ':r_norm' => strtolower($normRole),
            ];
            if ($hasStatus) {
                $sql .= " AND LOWER(TRIM(`status`)) IN ('approved', 'approve', 'active', '1', 'true')";
            }
            $sql .= ' ORDER BY `id` ASC LIMIT 1';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
        }
    } catch (Throwable $e) {
        error_log('leave_request actor fallback error: ' . $e->getMessage());
    }

    return null;
}

if (function_exists('requireEmployeeAuth')) {
    $employee = requireEmployeeAuth($pdo, false);
} else {
    $employee = hrLeaveResolveActor($pdo, $currentAuthUser ?? null);
}

if (!is_array($employee) || empty($employee)) {
    header('Location: ' . hrLeaveResolveFallbackUrl());
    exit;
}

if (isset($employee['status']) && trim((string)$employee['status']) !== '' && !hrLeaveIsApproved((string)$employee['status'])) {
    http_response_code(403);
    exit('บัญชีผู้ใช้งานยังไม่ได้รับการอนุมัติ (Approved)');
}

$empId      = (int)($employee['id'] ?? 0);
$lineUserId = trim((string)($employee['line_user_id'] ?? $_SESSION['line_user_id'] ?? ''));
if ($lineUserId !== '') {
    $_SESSION['line_user_id'] = $lineUserId;
}
if ($empId > 0) {
    $_SESSION['employee_id'] = $empId;
}
if (!empty($employee['role'])) {
    $_SESSION['role'] = (string)$employee['role'];
}

if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
$csrf = function_exists('csrfToken')
    ? (string)csrfToken()
    : (function_exists('hrUserCsrfToken') ? hrUserCsrfToken() : (string)$_SESSION['csrf_token']);

$leaveTypesList = [];
try {
    $leaveTypesList = $pdo->query('SELECT id, type_name, default_days FROM leave_types ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $leaveTypesList = [];
}

$lrCols = [];
try {
    $stmtCols = $pdo->query('SHOW COLUMNS FROM `leave_requests`');
    foreach ($stmtCols->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
        if (!empty($cRow['Field'])) {
            $lrCols[] = (string)$cRow['Field'];
        }
    }
} catch (Throwable $e) {
    $lrCols = [];
}

$hasAttachmentCol = in_array('attachment', $lrCols, true);
$hasFileNameCol   = in_array('attachment_name', $lrCols, true);
$hasMimeTypeCol   = in_array('attachment_mime', $lrCols, true);
$hasFilePathCol   = in_array('attachment_path', $lrCols, true);
$hasEmpIdCol      = in_array('employee_id', $lrCols, true);
$hasEmpCodeCol    = in_array('employee_code', $lrCols, true);

$successMsg = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_leave'])) {
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    if ($postedCsrf === '' || !hash_equals($csrf, $postedCsrf)) {
        $errorMsg = 'โทเคนความปลอดภัยไม่ถูกต้อง กรุณารีเฟรชหน้าแล้วลองใหม่';
    } else {
        if (function_exists('verifyCsrf')) {
            verifyCsrf($postedCsrf, false);
        } elseif (function_exists('hrUserVerifyCsrf')) {
            hrUserVerifyCsrf($postedCsrf);
        }

        $leaveType = trim((string)($_POST['leave_type'] ?? ''));
        $startDate = trim((string)($_POST['start_date'] ?? ''));
        $endDate   = trim((string)($_POST['end_date'] ?? ''));
        $reason    = trim((string)($_POST['reason'] ?? ''));

        $uploadedFile = $_FILES['attachment'] ?? null;
        $hasUploadFile = is_array($uploadedFile) && ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && (int)($uploadedFile['size'] ?? 0) > 0;
        $uploadErrCode = is_array($uploadedFile) ? (int)($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;

        if ($leaveType === '' || $startDate === '' || $endDate === '' || $reason === '') {
            $errorMsg = 'กรุณากรอกข้อมูลการลาให้ครบถ้วน';
        } elseif ($startDate > $endDate) {
            $errorMsg = 'วันที่เริ่มลาต้องไม่เกินวันที่สิ้นสุดการลา';
        } elseif ($uploadErrCode !== UPLOAD_ERR_NO_FILE && $uploadErrCode !== UPLOAD_ERR_OK) {
            $errorMsg = 'เกิดข้อผิดพลาดในการอัปโหลดไฟล์แนบ (รหัส ' . $uploadErrCode . ')';
        } else {
            try {
                $pdo->beginTransaction();

                $savedRelPath = null;
                $origFileName = null;
                $detectedMime = null;

                if ($hasUploadFile) {
                    $origFileName = basename((string)($uploadedFile['name'] ?? 'attachment'));
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $detectedMime = (string)($finfo->file((string)$uploadedFile['tmp_name']) ?: ($uploadedFile['type'] ?? 'application/octet-stream'));
                    $allowedMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'];
                    if (!in_array(strtolower($detectedMime), $allowedMimes, true)) {
                        throw new RuntimeException('อนุญาตเฉพาะไฟล์ PDF หรือรูปภาพ (JPG, PNG, WEBP, GIF)');
                    }
                    if ((int)$uploadedFile['size'] > 10 * 1024 * 1024) {
                        throw new RuntimeException('ขนาดไฟล์แนบต้องไม่เกิน 10 MB');
                    }

                    if ($hasFilePathCol) {
                        $uploadDir = dirname(__DIR__) . '/uploads/leave_attachments';
                        if (!is_dir($uploadDir)) {
                            @mkdir($uploadDir, 0777, true);
                        }
                        $ext = pathinfo($origFileName, PATHINFO_EXTENSION);
                        $safeStoredName = 'leave_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . ($ext !== '' ? '.' . preg_replace('/[^A-Za-z0-9]/', '', $ext) : '');
                        if (!move_uploaded_file((string)$uploadedFile['tmp_name'], $uploadDir . '/' . $safeStoredName)) {
                            throw new RuntimeException('ไม่สามารถบันทึกไฟล์แนบลงโฟลเดอร์ได้');
                        }
                        $savedRelPath = 'uploads/leave_attachments/' . $safeStoredName;
                    }
                }

                $cols = [];
                $vals = [];
                $params = [];

                if (in_array('line_user_id', $lrCols, true)) {
                    $cols[] = '`line_user_id`';
                    $vals[] = ':line_user_id';
                    $params[':line_user_id'] = $lineUserId !== '' ? $lineUserId : ('emp_' . $empId);
                }
                if ($hasEmpIdCol && $empId > 0) {
                    $cols[] = '`employee_id`';
                    $vals[] = ':employee_id';
                    $params[':employee_id'] = $empId;
                }
                if ($hasEmpCodeCol && !empty($employee['employee_code'])) {
                    $cols[] = '`employee_code`';
                    $vals[] = ':employee_code';
                    $params[':employee_code'] = (string)$employee['employee_code'];
                }

                foreach ([
                    ['leave_type', ':leave_type', $leaveType],
                    ['start_date', ':start_date', $startDate],
                    ['end_date', ':end_date', $endDate],
                    ['reason', ':reason', $reason],
                ] as [$cName, $pName, $pVal]) {
                    if (in_array($cName, $lrCols, true)) {
                        $cols[] = "`{$cName}`";
                        $vals[] = $pName;
                        $params[$pName] = $pVal;
                    }
                }

                foreach (['status', 'manager_status', 'hr_status'] as $stCol) {
                    if (in_array($stCol, $lrCols, true)) {
                        $cols[] = "`{$stCol}`";
                        $vals[] = "'Pending'";
                    }
                }
                if (in_array('is_locked', $lrCols, true)) {
                    $cols[] = '`is_locked`';
                    $vals[] = '0';
                }

                if ($hasAttachmentCol) {
                    $cols[] = '`attachment`';
                    $vals[] = ':attachment';
                }
                if ($hasFileNameCol) {
                    $cols[] = '`attachment_name`';
                    $vals[] = ':attachment_name';
                    $params[':attachment_name'] = $origFileName;
                }
                if ($hasMimeTypeCol) {
                    $cols[] = '`attachment_mime`';
                    $vals[] = ':attachment_mime';
                    $params[':attachment_mime'] = $detectedMime;
                }
                if ($hasFilePathCol) {
                    $cols[] = '`attachment_path`';
                    $vals[] = ':attachment_path';
                    $params[':attachment_path'] = $savedRelPath;
                }

                $insLeave = $pdo->prepare(
                    'INSERT INTO `leave_requests` (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')'
                );
                foreach ($params as $k => $v) {
                    $insLeave->bindValue($k, $v);
                }

                $lobStream = null;
                if ($hasAttachmentCol) {
                    if ($hasUploadFile && is_file((string)$uploadedFile['tmp_name'])) {
                        $lobStream = fopen((string)$uploadedFile['tmp_name'], 'rb');
                        $insLeave->bindValue(':attachment', $lobStream, PDO::PARAM_LOB);
                    } elseif ($savedRelPath !== null && is_file(dirname(__DIR__) . '/' . $savedRelPath)) {
                        $lobStream = fopen(dirname(__DIR__) . '/' . $savedRelPath, 'rb');
                        $insLeave->bindValue(':attachment', $lobStream, PDO::PARAM_LOB);
                    } else {
                        $insLeave->bindValue(':attachment', null, PDO::PARAM_NULL);
                    }
                }

                $insLeave->execute();
                if (is_resource($lobStream)) {
                    fclose($lobStream);
                }

                $pdo->commit();
                $successMsg = 'ส่งคำขอการลาเรียบร้อยแล้ว';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('leave_request error: ' . $e->getMessage());
                $errorMsg = $e instanceof RuntimeException ? $e->getMessage() : 'เกิดข้อผิดพลาดในการบันทึกข้อมูล';
            }
        }
    }
}

$myLeaves = [];
try {
    $selectCols = ['id', 'leave_type', 'start_date', 'end_date', 'status'];
    $selectCols[] = in_array('reason', $lrCols, true) ? 'reason' : "'' AS reason";
    $selectCols[] = in_array('manager_status', $lrCols, true) ? 'manager_status' : "'Pending' AS manager_status";
    $selectCols[] = in_array('hr_status', $lrCols, true) ? 'hr_status' : "'Pending' AS hr_status";
    $selectCols[] = in_array('is_locked', $lrCols, true) ? 'is_locked' : '0 AS is_locked';

    if ($hasAttachmentCol) {
        $selectCols[] = '(attachment IS NOT NULL AND OCTET_LENGTH(attachment) > 0) AS has_blob_file';
    }
    if ($hasFilePathCol) {
        $selectCols[] = 'attachment_path';
    }

    $whereParts = [];
    $whereParams = [];
    if ($lineUserId !== '' && in_array('line_user_id', $lrCols, true)) {
        $whereParts[] = 'TRIM(line_user_id) = :line_user_id';
        $whereParams[':line_user_id'] = $lineUserId;
    }
    if ($empId > 0 && $hasEmpIdCol) {
        $whereParts[] = 'employee_id = :employee_id';
        $whereParams[':employee_id'] = $empId;
    }
    if (!empty($employee['employee_code']) && $hasEmpCodeCol) {
        $whereParts[] = 'TRIM(employee_code) = :employee_code';
        $whereParams[':employee_code'] = trim((string)$employee['employee_code']);
    }

    if (!empty($whereParts)) {
        $q = $pdo->prepare(
            'SELECT ' . implode(', ', $selectCols) . '
             FROM leave_requests
             WHERE (' . implode(' OR ', $whereParts) . ')
             ORDER BY id DESC
             LIMIT 15'
        );
        $q->execute($whereParams);
        $myLeaves = $q->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $myLeaves = [];
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ยื่นใบลาหยุดงาน</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light py-4">
<div class="container" style="max-width: 720px;">
    <div class="card shadow-sm border-0 p-4">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h4 class="fw-bold mb-0">ยื่นใบลาหยุดงาน</h4>
            <div class="d-flex gap-2">
                <a href="timeclock.php" class="btn btn-outline-primary btn-sm">ลงเวลาทำงาน</a>
                <a href="profile.php" class="btn btn-outline-secondary btn-sm">กลับหน้าโปรไฟล์</a>
            </div>
        </div>
        <p class="text-muted small mb-4">
            ผู้ยื่นคำขอ: <strong><?= htmlspecialchars((string)($employee['full_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong> |
            สาขา: <?= htmlspecialchars((string)($employee['branch'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>
        </p>

        <?php if ($successMsg !== ''): ?>
            <div class="alert alert-success"><?= htmlspecialchars($successMsg, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php if ($errorMsg !== ''): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

            <div class="mb-3">
                <label class="form-label fw-bold">ประเภทการลา</label>
                <select name="leave_type" class="form-select" required>
                    <option value="">-- เลือกประเภทการลา --</option>
                    <?php foreach ($leaveTypesList as $lt): ?>
                        <?php $tName = (string)($lt['type_name'] ?? ''); ?>
                        <?php if ($tName !== ''): ?>
                            <option value="<?= htmlspecialchars($tName, ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($tName, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-bold">วันที่เริ่มลา</label>
                    <input type="date" name="start_date" id="leave_start_date" class="form-control" required onchange="calcLeaveDays()">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold">ถึงวันที่</label>
                    <input type="date" name="end_date" id="leave_end_date" class="form-control" required onchange="calcLeaveDays()">
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label fw-bold">จำนวนวันลา (คำนวณอัตโนมัติ)</label>
                <input type="text" id="leave_days_preview" class="form-control bg-light fw-bold" value="1 วัน" readonly>
            </div>

            <div class="mb-3">
                <label class="form-label fw-bold">เหตุผลการลา</label>
                <textarea name="reason" class="form-control" rows="3" required></textarea>
            </div>

            <div class="mb-3">
                <label class="form-label fw-bold">แนบไฟล์หลักฐาน (ถ้ามี)</label>
                <input type="file" name="attachment" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif,application/pdf">
                <div class="form-text">รองรับไฟล์รูปภาพหรือ PDF ขนาดไม่เกิน 10 MB</div>
            </div>

            <button type="submit" name="submit_leave" class="btn btn-primary w-100 fw-bold">ส่งใบลาหยุด</button>
        </form>

        <hr class="my-4">
        <h6 class="fw-bold mb-3">ประวัติการยื่นใบลา</h6>
        <div class="table-responsive">
            <table class="table table-bordered table-sm align-middle text-center small">
                <thead class="table-light">
                    <tr>
                        <th>ประเภท</th>
                        <th>ช่วงวันที่</th>
                        <th>จำนวนวัน</th>
                        <th>ไฟล์แนบ</th>
                        <th>Manager</th>
                        <th>HR</th>
                        <th>สถานะ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($myLeaves)): ?>
                        <tr><td colspan="7" class="text-muted py-3">ยังไม่มีประวัติการยื่นใบลา</td></tr>
                    <?php else: foreach ($myLeaves as $l):
                        $tsStart = strtotime((string)$l['start_date']);
                        $tsEnd   = strtotime((string)$l['end_date']);
                        $calcDays = ($tsStart !== false && $tsEnd !== false && $tsEnd >= $tsStart)
                            ? (int)(($tsEnd - $tsStart) / 86400) + 1
                            : 1;
                        $hasFile = !empty($l['has_blob_file']) || !empty($l['attachment_path']);
                    ?>
                        <tr>
                            <td><?= htmlspecialchars((string)$l['leave_type'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)$l['start_date'], ENT_QUOTES, 'UTF-8') ?> ถึง <?= htmlspecialchars((string)$l['end_date'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= $calcDays ?> วัน</td>
                            <td>
                                <?php if ($hasFile): ?>
                                    <a href="download_attachment.php?id=<?= (int)$l['id'] ?>&action=view" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary py-0 px-2">ดูไฟล์</a>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars((string)($l['manager_status'] ?? 'Pending'), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)($l['hr_status'] ?? 'Pending'), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><span class="badge bg-secondary"><?= htmlspecialchars((string)($l['status'] ?? 'Pending'), ENT_QUOTES, 'UTF-8') ?></span></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<script>
function calcLeaveDays() {
    const s = document.getElementById('leave_start_date')?.value;
    const e = document.getElementById('leave_end_date')?.value;
    const out = document.getElementById('leave_days_preview');
    if (!s || !e || !out) return;
    const d1 = new Date(s + 'T00:00:00');
    const d2 = new Date(e + 'T00:00:00');
    if (isNaN(d1.getTime()) || isNaN(d2.getTime())) {
        out.value = '-';
        return;
    }
    const diffDays = Math.floor((d2 - d1) / 86400000) + 1;
    out.value = diffDays > 0 ? diffDays + ' วัน' : 'วันที่ไม่ถูกต้อง';
}
</script>
</body>
</html>
