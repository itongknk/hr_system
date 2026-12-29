<?php
declare(strict_types=1);
ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Bangkok');

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');

$config_path = file_exists(__DIR__ . '/config/config.php')
    ? __DIR__ . '/config/config.php'
    : __DIR__ . '/includes/config.php';

require_once $config_path;
if (file_exists(__DIR__ . '/includes/auth.php')) {
    require_once __DIR__ . '/includes/auth.php';
}

if (!isset($pdo) && isset($conn) && $conn instanceof PDO) {
    $pdo = $conn;
}

function getCsrfToken(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(?string $token): bool
{
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    return is_string($sessionToken) && $sessionToken !== '' && is_string($token) && hash_equals($sessionToken, $token);
}

function isEmployeeActive(string $status): bool
{
    return in_array(strtolower(trim($status)), ['active', 'approved', 'approve'], true);
}

function resolveProfileRedirectUrl(array $userRow): string
{
    $rawRole = (string)($userRow['role_code'] ?? $userRow['role'] ?? 'employee');
    $role = function_exists('hrNormalizeRole') ? hrNormalizeRole($rawRole) : strtolower(trim($rawRole));
    $adminRoles = ['super_admin', 'executive', 'org_admin', 'hr', 'branch_manager', 'manager'];
    return in_array($role, $adminRoles, true) ? 'admin/index.php' : 'user/timeclock.php';
}

function bindEmployeeSession(array $row): void
{
    session_regenerate_id(true);
    $_SESSION['employee_id']     = (string)$row['id'];
    $_SESSION['organization_id'] = (string)$row['organization_id'];
    $_SESSION['line_user_id']    = (string)($row['line_user_id'] ?? '');
    $_SESSION['role_code']       = (string)($row['role_code'] ?? 'employee');
    $_SESSION['role']            = function_exists('hrNormalizeRole') ? hrNormalizeRole($_SESSION['role_code']) : $_SESSION['role_code'];
    $_SESSION['employee_code']   = (string)($row['employee_code'] ?? '');
    $_SESSION['full_name']       = (string)($row['full_name'] ?? '');
    if (!empty($row['default_branch_id'])) {
        $_SESSION['branch_id'] = (string)$row['default_branch_id'];
    }
    unset($_SESSION['pending_line_user_id']);
}

$csrf = getCsrfToken();

if (isset($_GET['action']) && $_GET['action'] === 'get_departments') {
    header('Content-Type: application/json; charset=utf-8');
    $orgCode = strtolower(trim((string)($_GET['org_code'] ?? '')));
    if ($orgCode === '') {
        echo json_encode(['ok' => false, 'departments' => []]);
        exit;
    }
    $stOrg = $pdo->prepare("SELECT id, name, status FROM organizations WHERE lower(code) = :code LIMIT 1");
    $stOrg->execute([':code' => $orgCode]);
    $org = $stOrg->fetch(PDO::FETCH_ASSOC);

    if (!$org || !in_array(strtolower((string)$org['status']), ['active', 'approved'], true)) {
        echo json_encode(['ok' => false, 'error' => 'ไม่พบรหัสองค์กรนี้ หรือองค์กรยังไม่ได้รับการอนุมัติ', 'departments' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $stDept = $pdo->prepare("SELECT id, name FROM departments WHERE organization_id = :oid ORDER BY name ASC");
    $stDept->execute([':oid' => $org['id']]);
    echo json_encode(['ok' => true, 'org_name' => $org['name'], 'departments' => $stDept->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE);
    exit;
}

$sessionLineId = trim((string)($_SESSION['line_user_id'] ?? ''));
$pendingLineId = trim((string)($_SESSION['pending_line_user_id'] ?? ''));
$queryLineId   = trim((string)($_GET['userid'] ?? ''));

foreach (['sessionLineId', 'pendingLineId', 'queryLineId'] as $varName) {
    if ($$varName !== '' && !preg_match('/^[A-Za-z0-9_-]{4,64}$/', $$varName)) {
        $$varName = '';
    }
}

$line_user_id  = $sessionLineId !== '' ? $sessionLineId : ($pendingLineId !== '' ? $pendingLineId : $queryLineId);
$error_msg     = '';
$success_msg   = '';
$existing_user = null;

if ($line_user_id !== '') {
    $stmt_check = $pdo->prepare(
        "SELECT e.*, o.name AS org_name, o.code AS org_code, d.name AS department_name
         FROM employees e
         JOIN organizations o ON o.id = e.organization_id
         LEFT JOIN departments d ON d.id = e.department_id
         WHERE e.line_user_id = :line_id ORDER BY e.created_at DESC LIMIT 1"
    );
    $stmt_check->execute([':line_id' => $line_user_id]);
    $foundUser = $stmt_check->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($foundUser) {
        $activeNow = isEmployeeActive((string)($foundUser['status'] ?? ''));
        if ($sessionLineId === '' && $activeNow) {
            $error_msg = 'บัญชีนี้ได้รับการอนุมัติแล้ว กรุณาเข้าสู่ระบบผ่านเมนูหลักของ LINE';
            $line_user_id = '';
        } else {
            $existing_user = $foundUser;
            if (!$activeNow) {
                $_SESSION['pending_line_user_id'] = (string)$foundUser['line_user_id'];
            } else {
                bindEmployeeSession($foundUser);
            }
        }
    } elseif ($queryLineId !== '') {
        $_SESSION['pending_line_user_id'] = $queryLineId;
    }
}

if (isset($_GET['action']) && $_GET['action'] === 'check_status') {
    header('Content-Type: application/json; charset=utf-8');
    $checkId = $sessionLineId !== '' ? $sessionLineId : ($pendingLineId !== '' ? $pendingLineId : $queryLineId);
    if ($checkId !== '') {
        $stmt_ajax = $pdo->prepare('SELECT * FROM employees WHERE line_user_id = :line_id ORDER BY created_at DESC LIMIT 1');
        $stmt_ajax->execute([':line_id' => $checkId]);
        $row = $stmt_ajax->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $isApprovedNow = isEmployeeActive((string)($row['status'] ?? ''));
            if ($isApprovedNow && $pendingLineId !== '' && hash_equals($pendingLineId, $checkId)) {
                bindEmployeeSession($row);
            }
            echo json_encode(['status' => $row['status'], 'active' => $isApprovedNow, 'redirect_url' => $isApprovedNow ? resolveProfileRedirectUrl($row) : ''], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    echo json_encode(['status' => 'Not Found', 'active' => false, 'redirect_url' => '']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action_type'] ?? '') === 'register') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error_msg = 'คำขอไม่ถูกต้อง (CSRF token ไม่ตรงกัน) กรุณารีเฟรชหน้าใหม่';
    } else {
        $trustedLineId = $sessionLineId !== '' ? $sessionLineId : $pendingLineId;
        $postedLineId  = trim((string)($_POST['line_user_id'] ?? ''));
        $form_line_id  = $trustedLineId !== '' ? $trustedLineId : $postedLineId;

        $org_code      = strtolower(trim((string)($_POST['org_code'] ?? '')));
        $employee_code = mb_substr(trim((string)($_POST['employee_code'] ?? '')), 0, 64);
        $full_name     = mb_substr(trim((string)($_POST['full_name'] ?? '')), 0, 255);
        $email         = mb_substr(trim((string)($_POST['email'] ?? '')), 0, 150);
        $phone         = mb_substr(preg_replace('/[^0-9]/', '', (string)($_POST['phone'] ?? '')) ?? '', 0, 32);
        $department_id = trim((string)($_POST['department_id'] ?? ''));
        $hire_date     = trim((string)($_POST['hire_date'] ?? ''));

        if ($form_line_id === '' || !preg_match('/^[A-Za-z0-9_-]{4,64}$/', $form_line_id)) {
            $error_msg = 'ไม่พบ LINE User ID กรุณาเปิดหน้านี้ผ่านเมนูใน LINE';
        } elseif ($org_code === '') {
            $error_msg = 'กรุณากรอกรหัสองค์กร (Organization Code)';
        } elseif ($employee_code === '') {
            $error_msg = 'กรุณากรอกรหัสพนักงาน';
        } elseif ($full_name === '') {
            $error_msg = 'กรุณากรอกชื่อ - นามสกุลจริง';
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error_msg = 'รูปแบบอีเมลไม่ถูกต้อง';
        } elseif ($hire_date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hire_date)) {
            $error_msg = 'รูปแบบวันที่เริ่มงานไม่ถูกต้อง';
        } else {
            try {
                $stOrg = $pdo->prepare('SELECT id, name, status FROM organizations WHERE lower(code) = :code LIMIT 1');
                $stOrg->execute([':code' => $org_code]);
                $orgRow = $stOrg->fetch(PDO::FETCH_ASSOC);

                if (!$orgRow) {
                    throw new RuntimeException('ไม่พบรหัสองค์กร "' . $org_code . '" ในระบบ กรุณาตรวจสอบกับฝ่ายบุคคล');
                }
                if (!in_array(strtolower((string)$orgRow['status']), ['active', 'approved'], true)) {
                    throw new RuntimeException('องค์กร "' . $orgRow['name'] . '" ยังไม่ได้รับการอนุมัติเปิดใช้งาน');
                }
                $orgId = (string)$orgRow['id'];

                $validDeptId = null;
                if ($department_id !== '') {
                    $stDept = $pdo->prepare('SELECT id FROM departments WHERE id = :did AND organization_id = :oid LIMIT 1');
                    $stDept->execute([':did' => $department_id, ':oid' => $orgId]);
                    if (!$stDept->fetchColumn()) {
                        throw new RuntimeException('แผนกที่เลือกไม่ถูกต้องสำหรับองค์กรนี้');
                    }
                    $validDeptId = $department_id;
                }

                $stDup = $pdo->prepare(
                    'SELECT id, line_user_id, status, role_code FROM employees
                     WHERE organization_id = :oid AND (line_user_id = :lid OR lower(employee_code) = lower(:ecode)) LIMIT 1'
                );
                $stDup->execute([':oid' => $orgId, ':lid' => $form_line_id, ':ecode' => $employee_code]);
                $dupRow = $stDup->fetch(PDO::FETCH_ASSOC);

                if ($dupRow) {
                    if ((string)$dupRow['line_user_id'] !== $form_line_id && (string)$dupRow['line_user_id'] !== '') {
                        throw new RuntimeException('รหัสพนักงานนี้ถูกผูกกับบัญชี LINE อื่นไปแล้ว');
                    }
                    if (isEmployeeActive((string)$dupRow['status']) && $sessionLineId !== $form_line_id) {
                        throw new RuntimeException('บัญชีนี้ได้รับการอนุมัติแล้ว ไม่สามารถลงทะเบียนซ้ำได้');
                    }
                }

                $keepStatus = ($dupRow && isEmployeeActive((string)$dupRow['status'])) ? (string)$dupRow['status'] : 'pending';
                $keepRole   = ($dupRow && !empty($dupRow['role_code'])) ? (string)$dupRow['role_code'] : 'employee';

                if ($dupRow) {
                    $stmt = $pdo->prepare(
                        'UPDATE employees SET employee_code = :code, full_name = :full_name, email = :email, phone = :phone,
                         department_id = :dept_id, hire_date = :hire_date, line_user_id = :line_id,
                         status = :status, role_code = :role_code, updated_at = now()
                         WHERE id = :id AND organization_id = :oid RETURNING *'
                    );
                    $stmt->execute([
                        ':code' => $employee_code, ':full_name' => $full_name, ':email' => $email !== '' ? $email : null,
                        ':phone' => $phone !== '' ? $phone : null, ':dept_id' => $validDeptId,
                        ':hire_date' => $hire_date !== '' ? $hire_date : null, ':line_id' => $form_line_id,
                        ':status' => $keepStatus, ':role_code' => $keepRole, ':id' => $dupRow['id'], ':oid' => $orgId,
                    ]);
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO employees (organization_id, line_user_id, employee_code, full_name, email, phone, department_id, hire_date, status, role_code)
                         VALUES (:oid, :line_id, :code, :full_name, :email, :phone, :dept_id, :hire_date, :status, :role_code) RETURNING *'
                    );
                    $stmt->execute([
                        ':oid' => $orgId, ':line_id' => $form_line_id, ':code' => $employee_code, ':full_name' => $full_name,
                        ':email' => $email !== '' ? $email : null, ':phone' => $phone !== '' ? $phone : null,
                        ':dept_id' => $validDeptId, ':hire_date' => $hire_date !== '' ? $hire_date : null,
                        ':status' => $keepStatus, ':role_code' => $keepRole,
                    ]);
                }

                $savedRow = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($savedRow && isEmployeeActive($keepStatus)) {
                    bindEmployeeSession($savedRow);
                    $success_msg = 'อัปเดตข้อมูลเรียบร้อยแล้ว';
                } else {
                    $_SESSION['pending_line_user_id'] = $form_line_id;
                    $success_msg = 'ลงทะเบียนสำเร็จ! กรุณารอฝ่ายบุคคล (HR) ขององค์กรอนุมัติสิทธิ์เข้าใช้งาน';
                }

                $stmt_check = $pdo->prepare(
                    "SELECT e.*, o.name AS org_name, o.code AS org_code, d.name AS department_name
                     FROM employees e JOIN organizations o ON o.id = e.organization_id
                     LEFT JOIN departments d ON d.id = e.department_id
                     WHERE e.line_user_id = :line_id ORDER BY e.created_at DESC LIMIT 1"
                );
                $stmt_check->execute([':line_id' => $form_line_id]);
                $existing_user = $stmt_check->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Throwable $e) {
                error_log('register error: ' . $e->getMessage());
                $error_msg = $e instanceof RuntimeException ? $e->getMessage() : 'เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ลงทะเบียนพนักงานใหม่ - HR System</title>
    <link href="https://jsdelivr.net" rel="stylesheet">
    <link rel="stylesheet" href="https://cloudflare.com">
    <style>body { font-family: 'Sarabun', sans-serif; background-color: #f8f9fa; } .card { border-radius: 14px; border: none; box-shadow: 0 4px 16px rgba(0,0,0,0.06); }</style>
</head>
<body class="py-4">
<div class="container" style="max-width: 500px;">
    <div class="card p-4">
        <?php if ($error_msg !== ''): ?>
            <div class="alert alert-danger small mb-3"><i class="fa-solid fa-circle-exclamation me-1"></i> <?= htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <?php if ($existing_user): ?>
            <?php $is_approved = isEmployeeActive((string)($existing_user['status'] ?? '')); ?>
            <?php if ($is_approved): ?>
                <div class="text-center py-3">
                    <div class="bg-success text-white rounded-circle d-inline-flex align-items-center justify-content-center mb-3" style="width:64px;height:64px;"><i class="fa-solid fa-check fa-2x"></i></div>
                    <h4 class="fw-bold">อนุมัติสิทธิ์เรียบร้อยแล้ว</h4>
                    <p class="text-muted small mb-3">องค์กร: <strong><?= htmlspecialchars((string)($existing_user['org_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></strong></p>
                    <a href="<?= htmlspecialchars(resolveProfileRedirectUrl($existing_user), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-success w-100 fw-bold">เข้าสู่ระบบทันที</a>
                </div>
            <?php else: ?>
                <div class="text-center py-3">
                    <div class="bg-warning text-white rounded-circle d-inline-flex align-items-center justify-content-center mb-3" style="width:64px;height:64px;"><i class="fa-solid fa-clock fa-2x"></i></div>
                    <h4 class="fw-bold">อยู่ระหว่างรอ HR อนุมัติ</h4>
                    <p class="text-muted small mb-3"><?= htmlspecialchars($success_msg ?: 'ข้อมูลถูกส่งไปยังฝ่ายบุคคลขององค์กรเรียบร้อยแล้ว', ENT_QUOTES, 'UTF-8') ?></p>
                    <div class="bg-light p-3 rounded text-start small border mb-3">
                        <div><strong>องค์กร:</strong> <?= htmlspecialchars((string)($existing_user['org_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></div>
                        <div><strong>ชื่อ-สกุล:</strong> <?= htmlspecialchars((string)($existing_user['full_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></div>
                        <div><strong>รหัสพนักงาน:</strong> <?= htmlspecialchars((string)($existing_user['employee_code'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></div>
                        <div><strong>แผนก:</strong> <?= htmlspecialchars((string)($existing_user['department_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <p class="text-muted small mb-0">เมื่อ HR อนุมัติแล้ว ระบบจะพาเข้าสู่หน้าใช้งานอัตโนมัติ</p>
                </div>
                <script>setInterval(() => fetch('?action=check_status').then(r => r.json()).then(d => { if (d.active) location.href = d.redirect_url || 'user/timeclock.php'; }), 5000);</script>
            <?php endif; ?>
        <?php else: ?>
            <div class="text-center mb-3">
                <h4 class="fw-bold mb-1">ลงทะเบียนพนักงานใหม่</h4>
                <p class="text-muted small">กรอกรหัสองค์กรและข้อมูลส่วนตัวเพื่อขออนุมัติเข้าใช้งาน</p>
            </div>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action_type" value="register">
                <div class="mb-3">
                    <label class="form-label fw-bold small">LINE User ID</label>
                    <input type="text" name="line_user_id" class="form-control bg-light font-monospace" value="<?= htmlspecialchars($line_user_id, ENT_QUOTES, 'UTF-8') ?>" readonly required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold small">รหัสองค์กร (Organization Code) *</label>
                    <input type="text" id="orgCodeInput" name="org_code" class="form-control" placeholder="เช่น bigcat (สอบถามจากฝ่ายบุคคล)" value="<?= htmlspecialchars((string)($_POST['org_code'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                    <div id="orgNameHint" class="form-text text-primary fw-bold"></div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold small">รหัสพนักงาน (Employee Code) *</label>
                    <input type="text" name="employee_code" class="form-control" placeholder="เช่น EMP001" value="<?= htmlspecialchars((string)($_POST['employee_code'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold small">ชื่อ - นามสกุลจริง *</label>
                    <input type="text" name="full_name" class="form-control" value="<?= htmlspecialchars((string)($_POST['full_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold small">แผนก (Department)</label>
                    <select id="deptSelect" name="department_id" class="form-select"><option value="">-- กรอกรหัสองค์กรด้านบนเพื่อโหลดแผนก --</option></select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label fw-bold small">เบอร์โทรศัพท์</label>
                        <input type="text" name="phone" class="form-control" value="<?= htmlspecialchars((string)($_POST['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-bold small">วันที่เริ่มงาน</label>
                        <input type="date" name="hire_date" class="form-control" value="<?= htmlspecialchars((string)($_POST['hire_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="mb-4">
                    <label class="form-label fw-bold small">อีเมล</label>
                    <input type="email" name="email" class="form-control" value="<?= htmlspecialchars((string)($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <button type="submit" class="btn btn-primary w-100 fw-bold py-2">ส่งคำขอลงทะเบียน</button>
            </form>
            <hr class="my-3">
            <div class="text-center small">
                ต้องการเปิดใช้งานระบบสำหรับบริษัท/องค์กรใหม่? <a href="public/apply_organization.php" class="fw-bold">สมัครเปิดใช้งานองค์กรที่นี่</a>
            </div>
            <script>
                const orgInput = document.getElementById('orgCodeInput');
                const hint = document.getElementById('orgNameHint');
                const deptSel = document.getElementById('deptSelect');
                let timer;
                orgInput.addEventListener('input', () => {
                    clearTimeout(timer);
                    timer = setTimeout(() => {
                        const code = orgInput.value.trim();
                        if (!code) { hint.textContent = ''; return; }
                        fetch('?action=get_departments&org_code=' + encodeURIComponent(code))
                            .then(r => r.json()).then(d => {
                                if (d.ok) {
                                    hint.className = 'form-text text-success fw-bold';
                                    hint.textContent = '✓ องค์กร: ' + d.org_name;
                                    deptSel.innerHTML = '<option value="">-- เลือกแผนก (ถ้ามี) --</option>' +
                                        d.departments.map(x => `<option value="${x.id}">${x.name}</option>`).join('');
                                } else {
                                    hint.className = 'form-text text-danger';
                                    hint.textContent = d.error || 'ไม่พบรหัสองค์กรนี้';
                                    deptSel.innerHTML = '<option value="">-- กรอกรหัสองค์กรให้ถูกต้อง --</option>';
                                }
                            });
                    }, 400);
                });
            </script>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
