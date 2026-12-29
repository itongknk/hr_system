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

function hrJsonOut(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function hrIsUuid(string $value): bool
{
    return (bool)preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
        $value
    );
}

function hrResolveOrgId(array $actor): string
{
    return trim((string)($actor['organization_id'] ?? ($_SESSION['organization_id'] ?? '')));
}

$dbConn = null;
if (isset($pdo) && $pdo instanceof PDO) {
    $dbConn = $pdo;
} elseif (isset($db) && $db instanceof PDO) {
    $dbConn = $db;
} elseif (isset($conn) && $conn instanceof PDO) {
    $dbConn = $conn;
}

if (!($dbConn instanceof PDO)) {
    hrJsonOut(500, ['success' => false, 'message' => 'Database connection not initialized']);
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
        hrJsonOut(400, ['success' => false, 'message' => 'กรุณากรอกชื่อสาขา']);
    }

    $orgId = hrResolveOrgId($actor);
    if ($orgId === '' || !hrIsUuid($orgId)) {
        hrJsonOut(403, ['success' => false, 'message' => 'ไม่พบขอบเขตองค์กรของผู้ใช้งาน']);
    }

    try {
        $stmt = $dbConn->prepare(
            'INSERT INTO branches (organization_id, name) VALUES (:org_id, :name) RETURNING id'
        );
        $stmt->execute([':org_id' => $orgId, ':name' => $name]);
        $id = $stmt->fetchColumn();
        hrJsonOut(200, [
            'success' => true,
            'message' => 'บันทึกสาขาสำเร็จ',
            'id' => $id !== false ? (string)$id : null,
        ]);
    } catch (Throwable $e) {
        error_log('api create_branch error: ' . $e->getMessage());
        hrJsonOut(500, ['success' => false, 'message' => 'ไม่สามารถบันทึกสาขาได้']);
    }
}

if ($action === 'create_department') {
    $actor = function_exists('checkAccess')
        ? checkAccess(['admin'], $dbConn, true)
        : (function_exists('requireEmployeeAuth') ? requireEmployeeAuth($dbConn, true) : []);

    $name      = mb_substr(trim((string)($_POST['dept_name'] ?? ($jsonBody['dept_name'] ?? ''))), 0, 120);
    $branch_id = trim((string)($_POST['branch_id'] ?? ($jsonBody['branch_id'] ?? '')));

    if ($name === '' || $branch_id === '' || !hrIsUuid($branch_id)) {
        hrJsonOut(400, ['success' => false, 'message' => 'กรุณากรอกข้อมูลหรือรหัสสาขาให้ถูกต้อง']);
    }

    $orgId = hrResolveOrgId($actor);
    if ($orgId === '' || !hrIsUuid($orgId)) {
        hrJsonOut(403, ['success' => false, 'message' => 'ไม่พบขอบเขตองค์กรของผู้ใช้งาน']);
    }

    try {
        $chkBranch = $dbConn->prepare(
            'SELECT 1 FROM branches WHERE id = :bid AND organization_id = :oid LIMIT 1'
        );
        $chkBranch->execute([':bid' => $branch_id, ':oid' => $orgId]);
        if (!$chkBranch->fetchColumn()) {
            hrJsonOut(404, ['success' => false, 'message' => 'ไม่พบสาขาในองค์กรนี้']);
        }

        $stmt = $dbConn->prepare(
            'INSERT INTO departments (organization_id, branch_id, name) VALUES (:org_id, :branch_id, :name) RETURNING id'
        );
        $stmt->execute([':org_id' => $orgId, ':branch_id' => $branch_id, ':name' => $name]);
        $id = $stmt->fetchColumn();
        hrJsonOut(200, [
            'success' => true,
            'message' => 'บันทึกแผนกสำเร็จ',
            'id' => $id !== false ? (string)$id : null,
        ]);
    } catch (Throwable $e) {
        error_log('api create_department error: ' . $e->getMessage());
        hrJsonOut(500, ['success' => false, 'message' => 'ไม่สามารถบันทึกแผนกได้']);
    }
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
    $dept_raw  = trim((string)($_POST['department_id'] ?? ($jsonBody['department_id'] ?? '')));

    if ($full_name === '' || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        hrJsonOut(400, ['success' => false, 'message' => 'ข้อมูลพนักงานหรืออีเมลไม่ถูกต้อง']);
    }

    $dept_id = null;
    if ($dept_raw !== '') {
        if (!hrIsUuid($dept_raw)) {
            hrJsonOut(400, ['success' => false, 'message' => 'รหัสแผนกไม่ถูกต้อง']);
        }
        $dept_id = $dept_raw;
    }

    if (!in_array($role, ['employee', 'manager', 'hr', 'admin'], true)) {
        $role = 'employee';
    }
    if (strtolower((string)($actor['role'] ?? '')) !== 'admin' && $role === 'admin') {
        $role = 'hr';
    }

    $orgId = hrResolveOrgId($actor);
    if ($orgId === '' || !hrIsUuid($orgId)) {
        hrJsonOut(403, ['success' => false, 'message' => 'ไม่พบขอบเขตองค์กรของผู้ใช้งาน']);
    }

    $passwordHash = password_hash($rawPass !== '' ? $rawPass : bin2hex(random_bytes(8)), PASSWORD_BCRYPT);

    try {
        if ($dept_id !== null) {
            $chkDept = $dbConn->prepare(
                'SELECT 1 FROM departments WHERE id = :did AND organization_id = :oid LIMIT 1'
            );
            $chkDept->execute([':did' => $dept_id, ':oid' => $orgId]);
            if (!$chkDept->fetchColumn()) {
                hrJsonOut(404, ['success' => false, 'message' => 'ไม่พบแผนกในองค์กรนี้']);
            }
        }

        $stmt = $dbConn->prepare(
            'INSERT INTO employees (organization_id, employee_code, full_name, email, role_code, department_id)
             VALUES (:org_id, :emp_code, :full_name, :email, :role, :department_id)
             RETURNING id'
        );
        $stmt->execute([
            ':org_id'        => $orgId,
            ':emp_code'      => $emp_code !== '' ? $emp_code : null,
            ':full_name'     => $full_name,
            ':email'         => $email !== '' ? $email : null,
            ':role'          => $role,
            ':department_id' => $dept_id,
        ]);
        $id = $stmt->fetchColumn();
        hrJsonOut(200, [
            'success' => true,
            'message' => 'เพิ่มพนักงานเรียบร้อยแล้ว',
            'id' => $id !== false ? (string)$id : null,
        ]);
    } catch (Throwable $e) {
        error_log('api create_employee error: ' . $e->getMessage());
        hrJsonOut(500, ['success' => false, 'message' => 'เกิดข้อผิดพลาดในการเพิ่มพนักงาน']);
    }
}

if ($action === 'update_leave') {
    $actor = function_exists('checkAccess')
        ? checkAccess(['admin', 'hr', 'manager'], $dbConn, true)
        : (function_exists('requireEmployeeAuth') ? requireEmployeeAuth($dbConn, true) : []);

    $leave_id = trim((string)($jsonBody['id'] ?? ($_POST['id'] ?? '')));
    $status   = strtolower(trim((string)($jsonBody['status'] ?? ($_POST['status'] ?? ''))));

    if ($leave_id === '' || !hrIsUuid($leave_id) || !in_array($status, ['approved', 'rejected'], true)) {
        hrJsonOut(400, ['success' => false, 'message' => 'ข้อมูลไม่ถูกต้อง']);
    }

    $orgId = hrResolveOrgId($actor);
    if ($orgId === '' || !hrIsUuid($orgId)) {
        hrJsonOut(403, ['success' => false, 'message' => 'ไม่พบขอบเขตองค์กรของผู้ใช้งาน']);
    }

    $approvedBy = $actor['id'] ?? ($_SESSION['user']['id'] ?? null);

    try {
        $stmt = $dbConn->prepare(
            'UPDATE leave_requests
             SET status = :status, approved_by = :approved_by
             WHERE id = :id AND organization_id = :organization_id'
        );
        $stmt->execute([
            ':status'          => $status,
            ':approved_by'     => $approvedBy,
            ':id'              => $leave_id,
            ':organization_id' => $orgId,
        ]);
        if ($stmt->rowCount() === 0) {
            hrJsonOut(404, ['success' => false, 'message' => 'ไม่พบคำขอลาในองค์กรนี้']);
        }
        hrJsonOut(200, ['success' => true, 'message' => 'อัปเดตสถานะสำเร็จ']);
    } catch (Throwable $e) {
        error_log('api update_leave error: ' . $e->getMessage());
        hrJsonOut(500, ['success' => false, 'message' => 'ไม่สามารถอัปเดตสถานะได้']);
    }
}

hrJsonOut(400, ['success' => false, 'message' => 'Invalid Action']);