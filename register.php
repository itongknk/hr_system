<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

date_default_timezone_set('Asia/Bangkok');

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');

$config_path = file_exists(__DIR__ . '/config/config.php')
    ? __DIR__ . '/config/config.php'
    : __DIR__ . '/includes/config.php';

if (file_exists($config_path)) {
    require_once $config_path;
} elseif (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        ini_set('session.cookie_secure', '1');
    }
    session_start();
}

if (!isset($pdo) && isset($conn) && $conn instanceof PDO) {
    $pdo = $conn;
}

if (!($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Database connection not initialized');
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

function resolveProfileRedirectUrl(array $userRow): string
{
    $role = strtolower(trim((string)($userRow['role'] ?? 'employee')));
    $target = (in_array($role, ['admin', 'super_admin', 'superadmin', 'hr', 'manager'], true))
        ? 'admin/index.php'
        : 'user/profile.php';

    if (file_exists(__DIR__ . '/' . $target)) {
        return $target;
    }
    if (file_exists(__DIR__ . '/user/profile.php')) {
        return 'user/profile.php';
    }
    if (file_exists(__DIR__ . '/index.php')) {
        return 'index.php';
    }
    return 'index.php';
}

$csrf = getCsrfToken();

// ยึด LINE User ID จาก Session เป็นหลัก ส่วน ?userid= จากลิงก์ LINE ใช้สำหรับผู้ที่ยังไม่เคยอนุมัติเท่านั้น
$sessionLineId = trim((string)($_SESSION['line_user_id'] ?? ''));
$queryLineId   = trim((string)($_GET['userid'] ?? ''));

if ($sessionLineId !== '' && !preg_match('/^[A-Za-z0-9_-]{4,64}$/', $sessionLineId)) {
    $sessionLineId = '';
}
if ($queryLineId !== '' && !preg_match('/^[A-Za-z0-9_-]{4,64}$/', $queryLineId)) {
    $queryLineId = '';
}

$line_user_id  = $sessionLineId !== '' ? $sessionLineId : $queryLineId;
$error_msg     = '';
$success_msg   = '';
$existing_user = null;

if ($line_user_id !== '') {
    try {
        $stmt_check = $pdo->prepare('SELECT * FROM employees WHERE line_user_id = :line_id LIMIT 1');
        $stmt_check->execute([':line_id' => $line_user_id]);
        $foundUser = $stmt_check->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($foundUser) {
            $foundStatus = strtolower(trim((string)($foundUser['status'] ?? '')));
            // ป้องกันการสวมรอยบัญชีที่ Approved แล้วผ่านพารามิเตอร์ ?userid= บน URL
            if ($sessionLineId === '' && ($foundStatus === 'approved' || $foundStatus === 'approve')) {
                $error_msg = 'บัญชีนี้ได้รับการอนุมัติแล้ว กรุณาเข้าสู่ระบบผ่าน LINE LIFF หรือหน้าหลักของระบบ';
                $line_user_id = '';
            } else {
                $existing_user = $foundUser;
                if ($foundStatus !== 'approved' && $foundStatus !== 'approve') {
                    $_SESSION['pending_line_user_id'] = (string)$foundUser['line_user_id'];
                } else {
                    $_SESSION['line_user_id'] = (string)$foundUser['line_user_id'];
                    if (!empty($foundUser['role'])) {
                        $_SESSION['role'] = (string)$foundUser['role'];
                    }
                    if (!empty($foundUser['employee_code'])) {
                        $_SESSION['employee_code'] = (string)$foundUser['employee_code'];
                    }
                    if (!empty($foundUser['full_name'])) {
                        $_SESSION['full_name'] = (string)$foundUser['full_name'];
                    }
                    if (isset($foundUser['branch_id']) && $foundUser['branch_id'] !== '') {
                        $_SESSION['branch_id'] = (string)$foundUser['branch_id'];
                    }
                }
            }
        } elseif ($queryLineId !== '') {
            $_SESSION['pending_line_user_id'] = $queryLineId;
        }
    } catch (Throwable $e) {
        error_log('register check error: ' . $e->getMessage());
        $error_msg = 'ไม่สามารถตรวจสอบข้อมูลผู้ใช้งานได้ในขณะนี้';
    }
}

// API สำหรับ AJAX เช็กสถานะแบบ Real-time
if (isset($_GET['action']) && $_GET['action'] === 'check_status') {
    header('Content-Type: application/json; charset=utf-8');
    $checkId = $sessionLineId !== ''
        ? $sessionLineId
        : trim((string)($_SESSION['pending_line_user_id'] ?? $queryLineId));

    if ($checkId !== '' && preg_match('/^[A-Za-z0-9_-]{4,64}$/', $checkId)) {
        try {
            $stmt_ajax = $pdo->prepare('SELECT status, role, employee_code, full_name, branch_id FROM employees WHERE line_user_id = :line_id LIMIT 1');
            $stmt_ajax->execute([':line_id' => $checkId]);
            $row = $stmt_ajax->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $st = trim((string)$row['status']);
                $isApprovedNow = (strcasecmp($st, 'Approved') === 0 || strcasecmp($st, 'approve') === 0);
                // ผูก Session ให้เฉพาะกรณีที่ผู้ใช้เปิดหน้านี้ค้างไว้ตั้งแต่สถานะ Pending แล้วเพิ่งได้รับอนุมัติ
                if (
                    $isApprovedNow &&
                    !empty($_SESSION['pending_line_user_id']) &&
                    hash_equals((string)$_SESSION['pending_line_user_id'], $checkId)
                ) {
                    session_regenerate_id(true);
                    $_SESSION['line_user_id'] = $checkId;
                    if (!empty($row['role'])) {
                        $_SESSION['role'] = (string)$row['role'];
                    }
                    if (!empty($row['employee_code'])) {
                        $_SESSION['employee_code'] = (string)$row['employee_code'];
                    }
                    if (!empty($row['full_name'])) {
                        $_SESSION['full_name'] = (string)$row['full_name'];
                    }
                    if (isset($row['branch_id']) && $row['branch_id'] !== '') {
                        $_SESSION['branch_id'] = (string)$row['branch_id'];
                    }
                    unset($_SESSION['pending_line_user_id']);
                }
                echo json_encode([
                    'status' => $st,
                    'redirect_url' => $isApprovedNow ? resolveProfileRedirectUrl($row) : ''
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
        } catch (Throwable $e) {
            error_log('register ajax status error: ' . $e->getMessage());
        }
    }
    echo json_encode(['status' => 'Not Found', 'redirect_url' => ''], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_type']) && $_POST['action_type'] === 'register') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error_msg = 'คำขอไม่ถูกต้อง (CSRF token ไม่ตรงกัน) กรุณารีเฟรชหน้าใหม่อีกครั้ง';
    } else {
        $trustedLineId = $sessionLineId !== ''
            ? $sessionLineId
            : trim((string)($_SESSION['pending_line_user_id'] ?? ''));
        $postedLineId  = trim((string)($_POST['line_user_id'] ?? ''));
        $form_line_id  = $trustedLineId !== '' ? $trustedLineId : $postedLineId;

        $employee_code = mb_substr(trim((string)($_POST['employee_code'] ?? '')), 0, 50);
        $full_name     = mb_substr(trim((string)($_POST['full_name'] ?? '')), 0, 150);
        $email         = mb_substr(trim((string)($_POST['email'] ?? '')), 0, 150);
        $phone         = preg_replace('/[^0-9]/', '', (string)($_POST['phone'] ?? ''));
        $phone         = mb_substr(trim((string)$phone), 0, 15);
        $department    = mb_substr(trim((string)($_POST['department'] ?? '')), 0, 100);
        $hire_date     = trim((string)($_POST['hire_date'] ?? ''));
        $bio           = mb_substr(trim((string)($_POST['bio'] ?? '')), 0, 1000);

        if ($form_line_id === '' || !preg_match('/^[A-Za-z0-9_-]{4,64}$/', $form_line_id)) {
            $error_msg = 'ไม่พบ LINE User ID ที่ถูกต้อง กรุณาเปิดใช้งานผ่านลิงก์ LINE (LIFF) ของระบบ';
        } elseif ($full_name === '') {
            $error_msg = 'กรุณากรอกชื่อ - นามสกุลจริง';
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error_msg = 'รูปแบบอีเมลไม่ถูกต้อง';
        } elseif ($hire_date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hire_date)) {
            $error_msg = 'รูปแบบวันเริ่มงานไม่ถูกต้อง';
        } else {
            try {
                $stmtCurrent = $pdo->prepare('SELECT status, role FROM employees WHERE line_user_id = :line_id LIMIT 1');
                $stmtCurrent->execute([':line_id' => $form_line_id]);
                $currentRow = $stmtCurrent->fetch(PDO::FETCH_ASSOC);

                $currentStatusLower = strtolower(trim((string)($currentRow['status'] ?? '')));
                $isCurrentlyApproved = ($currentStatusLower === 'approved' || $currentStatusLower === 'approve');

                if ($currentRow && $isCurrentlyApproved && $sessionLineId !== $form_line_id) {
                    $error_msg = 'บัญชีนี้ได้รับการอนุมัติแล้ว ไม่สามารถลงทะเบียนทับได้';
                } else {
                    $keepStatus = $isCurrentlyApproved ? 'Approved' : 'Pending';
                    $keepRole   = ($currentRow && trim((string)($currentRow['role'] ?? '')) !== '') ? (string)$currentRow['role'] : 'employee';

                    $stmt = $pdo->prepare(
                        'INSERT INTO employees
                         (line_user_id, employee_code, full_name, email, phone, department, hire_date, bio, status, role)
                         VALUES (:line_id, :code, :full_name, :email, :phone, :department, :hire_date, :bio, :status, :role)
                         ON DUPLICATE KEY UPDATE
                             employee_code = VALUES(employee_code),
                             full_name = VALUES(full_name),
                             email = VALUES(email),
                             phone = VALUES(phone),
                             department = VALUES(department),
                             hire_date = VALUES(hire_date),
                             bio = VALUES(bio),
                             status = VALUES(status),
                             role = VALUES(role)'
                    );
                    $stmt->execute([
                        ':line_id'    => $form_line_id,
                        ':code'       => $employee_code,
                        ':full_name'  => $full_name,
                        ':email'      => $email,
                        ':phone'      => $phone,
                        ':department' => $department,
                        ':hire_date'  => $hire_date !== '' ? $hire_date : null,
                        ':bio'        => $bio,
                        ':status'     => $keepStatus,
                        ':role'       => $keepRole,
                    ]);

                    session_regenerate_id(true);
                    if ($keepStatus === 'Approved') {
                        $_SESSION['line_user_id'] = $form_line_id;
                        $_SESSION['role'] = $keepRole;
                        if ($employee_code !== '') {
                            $_SESSION['employee_code'] = $employee_code;
                        }
                        $_SESSION['full_name'] = $full_name;
                    } else {
                        $_SESSION['pending_line_user_id'] = $form_line_id;
                    }

                    $line_user_id = $form_line_id;
                    $success_msg  = ($keepStatus === 'Approved')
                        ? 'อัปเดตข้อมูลเรียบร้อยแล้ว'
                        : 'ลงทะเบียนสำเร็จ! กรุณารอผู้ดูแลระบบอนุมัติสิทธิ์เข้าใช้งาน';

                    $stmt_check = $pdo->prepare('SELECT * FROM employees WHERE line_user_id = :line_id LIMIT 1');
                    $stmt_check->execute([':line_id' => $form_line_id]);
                    $existing_user = $stmt_check->fetch(PDO::FETCH_ASSOC) ?: null;
                }
            } catch (Throwable $e) {
                error_log('register insert error: ' . $e->getMessage());
                $error_msg = 'เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง';
            }
        }
    }
}

$departments = [];
try {
    $departments = $pdo->query('SELECT * FROM departments ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('register departments query error: ' . $e->getMessage());
}
if (isset($status) && strtolower((string)$status) === 'active') { header('Location: user/timeclock.php'); exit; }
if (isset($status) && strtolower((string)$status) === 'active') { header('Location: user/timeclock.php'); exit; }
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ลงทะเบียนพนักงานใหม่ - HR System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" crossorigin="anonymous">
    <style>
        body { font-family: 'Sarabun', sans-serif; background-color: #f8f9fa; }
        .card { border-radius: 12px; border: none; box-shadow: 0 4px 12px rgba(0,0,0,0.05); }
    </style>
</head>
<body class="bg-light py-5">

<div class="container" style="max-width: 500px;">
    <div class="card p-4">

        <?php if ($error_msg !== ''): ?>
            <div class="alert alert-danger shadow-sm small mb-3" role="alert">
                <i class="fa-solid fa-circle-exclamation me-1"></i> <?= htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php if ($existing_user): ?>
            <?php
                $db_status = trim((string)($existing_user['status'] ?? ''));
                $is_approved = (strcasecmp($db_status, 'Approved') === 0 || strcasecmp($db_status, 'approve') === 0);
                $profile_url = resolveProfileRedirectUrl($existing_user);
            ?>

            <?php if ($is_approved): ?>
                <div class="text-center py-4">
                    <div class="bg-success text-white rounded-circle d-inline-flex align-items-center justify-content-center mb-3 shadow-sm" style="width: 70px; height: 70px;">
                        <i class="fa-solid fa-check fa-2x"></i>
                    </div>
                    <h4 class="fw-bold mb-2">อนุมัติสิทธิ์เรียบร้อยแล้ว</h4>
                    <p class="text-muted small mb-4">บัญชีของคุณได้รับการอนุมัติจากผู้ดูแลระบบ สามารถเข้าใช้งานระบบได้ทันที</p>

                    <div class="bg-light p-3 rounded-3 text-start small mb-4 border">
                        <div class="mb-2"><strong>ชื่อ-นามสกุล:</strong> <?= htmlspecialchars((string)($existing_user['full_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="mb-2"><strong>รหัสพนักงาน:</strong> <?= htmlspecialchars((string)(($existing_user['employee_code'] ?? '') !== '' ? $existing_user['employee_code'] : '-'), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="mb-2"><strong>แผนก:</strong> <?= htmlspecialchars((string)(($existing_user['department'] ?? '') !== '' ? $existing_user['department'] : '-'), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="mb-2"><strong>วันเริ่มงาน:</strong> <?= !empty($existing_user['hire_date']) ? htmlspecialchars(date('d/m/Y', strtotime((string)$existing_user['hire_date'])), ENT_QUOTES, 'UTF-8') : '-' ?></div>
                        <div><strong>สถานะ:</strong> <span class="badge bg-success"><?= htmlspecialchars($db_status, ENT_QUOTES, 'UTF-8') ?> (อนุมัติแล้ว)</span></div>
                    </div>

                    <a href="<?= htmlspecialchars($profile_url, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-success w-100 fw-bold">
                        <i class="fa-solid fa-arrow-right-to-bracket me-1"></i> เข้าสู่หน้าโปรไฟล์
                    </a>
                </div>
            <?php else: ?>
                <div class="text-center py-4">
                    <div class="bg-warning text-white rounded-circle d-inline-flex align-items-center justify-content-center mb-3 shadow-sm" style="width: 70px; height: 70px;">
                        <i class="fa-solid fa-clock-rotate-left fa-2x"></i>
                    </div>
                    <h4 class="fw-bold mb-2"><?php echo (($existing['status'] ?? '') === 'active') ? 'บัญชีได้รับการอนุมัติแล้ว' : 'กำลังรอการอนุมัติสิทธิ์'; ?></h4>
                    <p class="text-muted small mb-4">
                        <?= htmlspecialchars($success_msg !== '' ? $success_msg : 'ข้อมูลของคุณถูกบันทึกเรียบร้อยแล้ว กรุณารอผู้ดูแลระบบตรวจสอบและอนุมัติเข้าใช้งานระบบ', ENT_QUOTES, 'UTF-8') ?>
                    </p>

                    <div class="bg-light p-3 rounded-3 text-start small mb-4 border">
                        <div class="mb-2"><strong>ชื่อ-นามสกุล:</strong> <?= htmlspecialchars((string)($existing_user['full_name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="mb-2"><strong>รหัสพนักงาน:</strong> <?= htmlspecialchars((string)(($existing_user['employee_code'] ?? '') !== '' ? $existing_user['employee_code'] : '-'), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="mb-2"><strong>แผนก:</strong> <?= htmlspecialchars((string)(($existing_user['department'] ?? '') !== '' ? $existing_user['department'] : '-'), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="mb-2"><strong>วันเริ่มงาน:</strong> <?= !empty($existing_user['hire_date']) ? htmlspecialchars(date('d/m/Y', strtotime((string)$existing_user['hire_date'])), ENT_QUOTES, 'UTF-8') : '-' ?></div>
                        <div class="mb-2"><strong>สถานะ:</strong> <span class="badge bg-warning text-dark"><?= htmlspecialchars($db_status, ENT_QUOTES, 'UTF-8') ?> (รออนุมัติ)</span></div>
                    </div>

                    <p class="text-muted small mb-0">คุณสามารถปิดหน้านี้ได้เลย เมื่อผู้ดูแลระบบอนุมัติแล้ว ระบบจะแจ้งเตือนผ่าน LINE ทันที</p>
                </div>

                <script>
                    setInterval(function() {
                        fetch('?action=check_status')
                            .then(response => response.json())
                            .then(data => {
                                if (data.status && (data.status.toLowerCase() === 'approved' || data.status.toLowerCase() === 'approve')) {
                                    location.reload();
                                }
                            })
                            .catch(error => console.error('Error:', error));
                    }, 5000);
                </script>
            <?php endif; ?>

        <?php else: ?>

            <div class="text-center mb-4">
                <div class="bg-primary text-white rounded-circle d-inline-flex align-items-center justify-content-center mb-2" style="width: 60px; height: 60px;">
                    <i class="fa-solid fa-user-plus fa-lg"></i>
                </div>
                <h4 class="fw-bold mb-1">ลงทะเบียนพนักงานใหม่</h4>
                <p class="text-muted small">กรอกข้อมูลส่วนตัวเพื่อรอการอนุมัติเข้าใช้งานระบบ</p>
            </div>

            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action_type" value="register">

                <div class="mb-3">
                    <label class="form-label fw-bold small text-muted">LINE User ID (ดึงอัตโนมัติ)</label>
                    <input type="text" name="line_user_id" class="form-control bg-light font-monospace text-secondary" value="<?= htmlspecialchars($line_user_id, ENT_QUOTES, 'UTF-8') ?>" readonly required>
                </div>

                <div class="mb-3">
                    <label class="form-label fw-bold small">รหัสพนักงาน (Employee Code)</label>
                    <input type="text" name="employee_code" class="form-control" placeholder="เช่น EMP001 (ถ้ามี)" value="">
                </div>

                <div class="mb-3">
                    <label class="form-label fw-bold small">ชื่อ - นามสกุล <span class="text-danger">*</span></label>
                    <input type="text" name="full_name" class="form-control" placeholder="กรอกชื่อและนามสกุลจริง" value="" required>
                </div>

                <div class="mb-3">
                    <label class="form-label fw-bold small">อีเมล <span class="text-muted fw-normal">(ไม่บังคับ / ข้ามได้)</span></label>
                    <input type="email" name="email" class="form-control" placeholder="example@email.com (ถ้ามี)" value="">
                </div>

                <div class="mb-3">
                    <label class="form-label fw-bold small">เบอร์โทรศัพท์</label>
                    <input type="tel" name="phone" class="form-control" placeholder="0812345678" maxlength="10" inputmode="numeric" oninput="this.value = this.value.replace(/[^0-9]/g, '');" value="">
                </div>

                <div class="mb-3">
                    <label class="form-label fw-bold small">แผนก</label>
                    <select name="department" class="form-select">
                        <option value="">-- เลือกแผนก --</option>
                        <?php foreach ($departments as $dept):
                            $dName = (string)($dept['department_name'] ?? $dept['name'] ?? '');
                        ?>
                            <option value="<?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label fw-bold small">วันเริ่มงาน (Hire Date)</label>
                    <input type="date" name="hire_date" class="form-control" value="">
                </div>

                <div class="mb-4">
                    <label class="form-label fw-bold small">ประวัติย่อ / แนะนำตัว (Bio)</label>
                    <textarea name="bio" class="form-control" rows="2" placeholder="แนะนำตัวสั้นๆ หรือข้อมูลเพิ่มเติม..."></textarea>
                </div>

                <div class="d-grid">
                    <button type="submit" class="btn btn-primary py-2 fw-bold">
                        <i class="fa-solid fa-paper-plane me-1"></i> ยืนยันการลงทะเบียน
                    </button>
                </div>
            </form>

        <?php endif; ?>

    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
</body>
</html>
