<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

$configPath = file_exists(__DIR__ . '/../config/config.php')
    ? __DIR__ . '/../config/config.php'
    : __DIR__ . '/db.php';
$authPath = file_exists(__DIR__ . '/../config/auth.php')
    ? __DIR__ . '/../config/auth.php'
    : __DIR__ . '/auth.php';

require_once $configPath;
require_once $authPath;

header('Content-Type: application/json; charset=UTF-8');

$dbConn = null;
if (isset($pdo) && $pdo instanceof PDO) {
    $dbConn = $pdo;
} elseif (isset($db) && $db instanceof PDO) {
    $dbConn = $db;
} elseif (isset($conn) && $conn instanceof PDO) {
    $dbConn = $conn;
}

if (!($dbConn instanceof PDO)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection not initialized']);
    exit;
}

$action = trim((string)($_GET['action'] ?? ''));

$rawInput = file_get_contents('php://input');
$jsonBody = is_string($rawInput) && $rawInput !== '' ? json_decode($rawInput, true) : null;
if (!is_array($jsonBody)) {
    $jsonBody = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && function_exists('verifyCsrf')) {
    $csrfToken = $_POST['csrf_token']
        ?? ($jsonBody['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null));
    verifyCsrf($csrfToken, true);
}

if ($action === 'create_branch') {
    $actor = function_exists('checkAccess')
        ? checkAccess(['admin'], $dbConn, true)
        : (function_exists('requireEmployeeAuth') ? requireEmployeeAuth($dbConn, true) : []);

    $name = mb_substr(trim((string)($_POST['branch_name'] ?? ($jsonBody['branch_name'] ?? ''))), 0, 120);
    if ($name === '') {
        echo json_encode(['success' => false, 'message' => 'กรุณากรอกชื่อสาขา']);
        exit;
    }

    $orgId = trim((string)($actor['organization_id'] ?? $_SESSION['organization_id'] ?? ''));
    if ($orgId === '') {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'ไม่พบขอบเขตองค์กรของผู้ใช้งาน'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $stmt = $dbConn->prepare('INSERT INTO branches (organization_id, name) VALUES (:org_id, :name)');
        $stmt->execute([':org_id' => $orgId, ':name' => $name]);
        echo json_encode(['success' => true, 'message' => 'บันทึกสาขาสำเร็จ', 'id' => (int)$dbConn->lastInsertId()]);
    } catch (Throwable $e) {
        error_log('api create_branch error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'ไม่สามารถบันทึกสาขาได้']);
    }
    exit;
}

if ($action === 'create_department') {
    $actor = function_exists('checkAccess')
        ? checkAccess(['admin'], $dbConn, true)
        : (function_exists('requireEmployeeAuth') ? requireEmployeeAuth($dbConn, true) : []);

    $name      = mb_substr(trim((string)($_POST['dept_name'] ?? ($jsonBody['dept_name'] ?? ''))), 0, 120);
    $branch_id = trim((string)($_POST['branch_id'] ?? ($jsonBody['branch_id'] ?? '')));

    if ($name === '' || $branch_id === '') {
        echo json_encode(['success' => false, 'message' => 'กรุณากรอกข้อมูลให้ครบถ้วน']);
        exit;
    }

    $orgId = trim((string)($actor['organization_id'] ?? $_SESSION['organization_id'] ?? ''));
    if ($orgId === '') {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'ไม่พบขอบเขตองค์กรของผู้ใช้งาน'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $chkBranch = $dbConn->prepare('SELECT 1 FROM branches WHERE id = :bid AND organization_id = :oid LIMIT 1');
        $chkBranch->execute([':bid' => $branch_id, ':oid' => $orgId]);
        if (!$chkBranch->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'ไม่พบสาขาในองค์กรนี้'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $stmt = $dbConn->prepare('INSERT INTO departments (organization_id, branch_id, name) VALUES (:org_id, :branch_id, :name)');
        $stmt->execute([':org_id' => $orgId, ':branch_id' => $branch_id, ':name' => $name]);
        echo json_encode(['success' => true, 'message' => 'บันทึกแผนกสำเร็จ', 'id' => (int)$dbConn->lastInsertId()]);
    } catch (Throwable $e) {
        error_log('api create_department error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'ไม่สามารถบันทึกแผนกได้']);
    }
    exit;
}

if ($action === 'create_employee') {
    $actor = function_exists('checkAccess')
        ? checkAccess(['admin', 'hr'], $dbConn, true)
        : (function_exists('requireEmployeeAuth') ? requireEmployeeAuth($dbConn, true) : []);

    $emp_code  = mb_substr(trim((string)($_POST['emp_code'] ?? ($jsonBody['emp_code'] ?? ''))), 0, 50);
    $full_name = mb_substr(trim((string)($_POST['full_name'] ?? ($jsonBody['full_name'] ?? ''))), 0, 150);
    $email     = mb_substr(trim((string)($_POST['email'] ?? ($jsonBody['email'] ?? ''))), 0, 150);
    $rawPass   = (string)($_POST['password'] ?? ($jsonBody['password'] ?? ''));
    $role      = strtolower(trim((string)($_POST['role'] ?? ($jsonBody['role'] ?? 'employee'))));
    $dept_raw  = $_POST['department_id'] ?? ($jsonBody['department_id'] ?? null);
    $dept_id   = ($dept_raw !== null && $dept_raw !== '' && is_numeric($dept_raw)) ? (int)$dept_raw : null;

    if ($full_name === '' || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        echo json_encode(['success' => false, 'message' => 'ข้อมูลพนักงานหรืออีเมลไม่ถูกต้อง']);
        exit;
    }

    if (!in_array($role, ['employee', 'manager', 'hr', 'admin'], true)) {
        $role = 'employee';
    }
    if (strtolower((string)($actor['role'] ?? '')) !== 'admin' && $role === 'admin') {
        $role = 'hr';
    }

    $passwordHash = password_hash($rawPass !== '' ? $rawPass : bin2hex(random_bytes(8)), PASSWORD_BCRYPT);

    try {
        $stmt = $dbConn->prepare(
            'INSERT INTO employees (organization_id, employee_code, full_name, email, role_code, department_id)
             VALUES (:org_id, :emp_code, :full_name, :email, :role, :department_id)'
        );
        $orgId = trim((string)($actor['organization_id'] ?? $_SESSION['organization_id'] ?? ''));
        if ($orgId === '') {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'ไม่พบขอบเขตองค์กรของผู้ใช้งาน'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $stmt->execute([
            ':org_id'        => $orgId,
            ':emp_code'      => $emp_code !== '' ? $emp_code : null,
            ':full_name'     => $full_name,
            ':email'         => $email !== '' ? $email : null,
            ':role'          => $role,
            ':department_id' => $dept_id,
        ]);
        echo json_encode(['success' => true, 'message' => 'เพิ่มพนักงานเรียบร้อยแล้ว', 'id' => (int)$dbConn->lastInsertId()]);
    } catch (Throwable $e) {
        error_log('api create_employee error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการเพิ่มพนักงาน']);
    }
    exit;
}

if ($action === 'update_leave') {
    $actor = function_exists('checkAccess')
        ? checkAccess(['admin', 'hr', 'manager'], $dbConn, true)
        : (function_exists('requireEmployeeAuth') ? requireEmployeeAuth($dbConn, true) : []);

    $leave_id = max(0, (int)($jsonBody['id'] ?? ($_POST['id'] ?? 0)));
    $status   = strtolower(trim((string)($jsonBody['status'] ?? ($_POST['status'] ?? ''))));

    if ($leave_id <= 0 || !in_array($status, ['approved', 'rejected'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ข้อมูลไม่ถูกต้อง']);
        exit;
    }

    $approvedBy = $actor['id'] ?? ($_SESSION['user']['id'] ?? null);

    try {
        $stmt = $dbConn->prepare('UPDATE leave_requests SET status = :status, approved_by = :approved_by WHERE id = :id AND organization_id = :organization_id');
        $orgId = (string)($actor['organization_id'] ?? $_SESSION['organization_id'] ?? '');
        if ($orgId === '') { http_response_code(403); echo json_encode(['success' => false, 'message' => 'Forbidden']); exit; }
        $stmt->execute([
            ':status'          => $status,
            ':approved_by'     => $approvedBy,
            ':id'              => $leave_id,
            ':organization_id' => $orgId,
        ]);
        if ($stmt->rowCount() === 0) { http_response_code(404); echo json_encode(['success' => false, 'message' => 'ไม่พบคำขอลาในองค์กรนี้'], JSON_UNESCAPED_UNICODE); exit; }
        echo json_encode(['success' => true, 'message' => 'อัปเดตสถานะสำเร็จ'], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('api update_leave error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'ไม่สามารถอัปเดตสถานะได้']);
    }
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Invalid Action']);