<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once dirname(__DIR__) . '/includes/auth_check.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawJson = json_decode(file_get_contents('php://input') ?: '', true);
$payload = is_array($rawJson) ? $rawJson : $_POST;
$action = trim((string)($_GET['action'] ?? ($payload['action'] ?? '')));
$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($payload['csrf_token'] ?? null);

verifyCsrf(is_string($csrf) ? $csrf : null, true);

if ($action === 'create_branch') {
    checkAccess(['admin'], $pdo, true);
    $name = trim((string)($payload['branch_name'] ?? ''));

    if ($name === '') {
        echo json_encode(['success' => false, 'message' => 'กรุณากรอกชื่อสาขา'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $stmt = $pdo->prepare('INSERT INTO branch_locations (branch_name) VALUES (:branch_name)');
        $stmt->execute([':branch_name' => $name]);
        echo json_encode(['success' => true, 'message' => 'บันทึกสาขาสำเร็จ'], JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        error_log('create_branch error: ' . $e->getMessage());
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ไม่สามารถบันทึกสาขาได้'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($action === 'create_department') {
    checkAccess(['admin'], $pdo, true);
    $name = trim((string)($payload['dept_name'] ?? ($payload['department_name'] ?? '')));

    if ($name === '') {
        echo json_encode(['success' => false, 'message' => 'กรุณากรอกข้อมูลให้ครบถ้วน'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $stmt = $pdo->prepare('INSERT INTO departments (department_name) VALUES (:department_name)');
        $stmt->execute([':department_name' => $name]);
        echo json_encode(['success' => true, 'message' => 'บันทึกแผนกสำเร็จ'], JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        error_log('create_department error: ' . $e->getMessage());
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ไม่สามารถบันทึกแผนกได้'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($action === 'create_employee') {
    $actor = checkAccess(['admin', 'hr'], $pdo, true);

    $empCode = trim((string)($payload['employee_code'] ?? ($payload['emp_code'] ?? '')));
    $lineUserId = trim((string)($payload['line_user_id'] ?? ''));
    $fullName = trim((string)($payload['full_name'] ?? ''));
    $email = trim((string)($payload['email'] ?? ''));
    $department = trim((string)($payload['department'] ?? ''));
    $branch = trim((string)($payload['branch'] ?? ''));
    $role = strtolower(trim((string)($payload['role'] ?? 'employee')));

    if (!in_array($role, ['employee', 'manager', 'hr', 'admin'], true)) {
        $role = 'employee';
    }
    if ($actor['role'] !== 'admin' && $role === 'admin') {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'เฉพาะ Admin เท่านั้นที่กำหนดสิทธิ์ Admin ได้'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($fullName === '' || $lineUserId === '') {
        echo json_encode(['success' => false, 'message' => 'กรุณาระบุชื่อพนักงานและ LINE User ID'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $empCols = dbGetColumns($pdo, 'employees');
        $codeCol = in_array('employee_code', $empCols, true) ? 'employee_code' : (in_array('emp_code', $empCols, true) ? 'emp_code' : 'employee_code');

        $stmt = $pdo->prepare(
            "INSERT INTO employees ({$codeCol}, line_user_id, full_name, email, department, branch, role, status)
             VALUES (:employee_code, :line_user_id, :full_name, :email, :department, :branch, :role, :status)"
        );
        $stmt->execute([
            ':employee_code' => $empCode !== '' ? $empCode : null,
            ':line_user_id'  => $lineUserId,
            ':full_name'     => $fullName,
            ':email'         => $email !== '' ? $email : null,
            ':department'    => $department !== '' ? $department : null,
            ':branch'        => $branch !== '' ? $branch : null,
            ':role'          => $role,
            ':status'        => 'Approved',
        ]);
        echo json_encode(['success' => true, 'message' => 'เพิ่มพนักงานเรียบร้อยแล้ว'], JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        error_log('create_employee error: ' . $e->getMessage());
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ไม่สามารถเพิ่มพนักงานได้ (ข้อมูลซ้ำหรือไม่ถูกต้อง)'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($action === 'update_leave') {
    $actor = checkAccess(['admin', 'hr', 'manager'], $pdo, true);

    $leaveId = (int)($payload['id'] ?? 0);
    $rawStatus = strtolower(trim((string)($payload['status'] ?? '')));

    if ($leaveId <= 0 || !in_array($rawStatus, ['approved', 'rejected'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ข้อมูลไม่ถูกต้อง'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $stmtFetch = $pdo->prepare(
        'SELECT lr.id, lr.organization_id, lr.line_user_id, lr.leave_type, lr.start_date, lr.end_date, e.branch AS emp_branch
         FROM leave_requests lr
         LEFT JOIN employees e ON e.line_user_id = lr.line_user_id AND e.organization_id = lr.organization_id
         WHERE lr.id = :id
         LIMIT 1'
    );
    $stmtFetch->execute([':id' => $leaveId]);
    $leaveInfo = $stmtFetch->fetch(PDO::FETCH_ASSOC);

    if (!$leaveInfo) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'ไม่พบคำขอลา'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($actor['role'] === 'manager') {
        $scope = getBranchScope($actor);
        if (trim((string)($leaveInfo['emp_branch'] ?? '')) !== $scope['branch']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'ไม่มีสิทธิ์จัดการใบลาข้ามสาขา'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    $dbStatus = ($rawStatus === 'approved') ? 'Approved' : 'Rejected';
    $now = date('Y-m-d H:i:s');
    $actorId = (string)($actor['line_user_id'] ?? $actor['id']);

    $sql = $actor['role'] === 'manager'
        ? <<<'SQL'
UPDATE leave_requests
           SET status = :status, manager_status = :step_status, manager_approved_by = :actor_id, manager_approved_at = :ts
           WHERE id = :id AND (:org_id = '' OR organization_id::text = :org_id)
SQL
        : <<<'SQL'
UPDATE leave_requests
           SET status = :status, hr_status = :step_status, admin_approved_by = :actor_id, admin_approved_at = :ts
           WHERE id = :id AND (:org_id = '' OR organization_id::text = :org_id)
SQL;
$stmtUpd = $pdo->prepare($sql);
    $stmtUpd->execute([
        ':status'      => $dbStatus,
        ':step_status' => $dbStatus,
        ':actor_id'    => $actorId,
        ':ts'          => $now,
        ':id'          => $leaveId,
        ':org_id'      => (string)($leaveInfo['organization_id'] ?? ''),
    ]);

    if (!empty($leaveInfo['line_user_id'])) {
        $statusText = ($dbStatus === 'Approved') ? '✅ ได้รับการอนุมัติแล้ว' : '❌ ถูกปฏิเสธคำขอ';
        $replyText = "📢 แจ้งผลการขอลาหยุดของคุณ:\nประเภท: {$leaveInfo['leave_type']}\nช่วงวันที่: {$leaveInfo['start_date']} ถึง {$leaveInfo['end_date']}\nสถานะ: {$statusText}";
        if (function_exists('hrSendLineFlex') && isset($pdo) && $pdo instanceof PDO) { hrSendLineFlex($pdo, (string)($leaveInfo['organization_id'] ?? ''), (string)$leaveInfo['line_user_id'], '?????????????????', '#0F766E', $replyText, []); } else { sendLinePushNotification($leaveInfo['line_user_id'], $replyText); }
    }

    echo json_encode(['success' => true, 'message' => 'อัปเดตสถานะและส่งแจ้งเตือนสำเร็จ'], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Invalid Action'], JSON_UNESCAPED_UNICODE);
