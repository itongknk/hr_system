<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
if (is_file(__DIR__ . '/audit.php')) {
    require_once __DIR__ . '/audit.php';
}

function hrGuardPostAndCsrf(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Method not allowed']);
        exit;
    }

    if (function_exists('hrRequirePostAndCsrf')) {
        hrRequirePostAndCsrf();
        return;
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
    $headerToken  = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $input = json_decode((string)file_get_contents('php://input'), true);
    $bodyToken = (string)($_POST['csrf_token'] ?? (is_array($input) ? ($input['csrf_token'] ?? '') : ''));
    $given = $headerToken !== '' ? $headerToken : $bodyToken;

    if ($sessionToken === '' || $given === '' || !hash_equals($sessionToken, $given)) {
        http_response_code(419);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Invalid CSRF token']);
        exit;
    }
}

function hrGuardAudit(
    PDO $pdo,
    string $orgId,
    ?string $actorId,
    string $action,
    string $entity,
    string $entityId,
    ?array $oldValues,
    ?array $newValues
): void {
    if (function_exists('hrLogAudit')) {
        hrLogAudit($pdo, $orgId, $actorId, $action, $entity, $entityId, $oldValues, $newValues);
        return;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (organization_id, actor_employee_id, action, entity_type, entity_id, old_values, new_values)
         VALUES (:org_id, :actor_id, :action, :entity, :entity_id, :old_v::jsonb, :new_v::jsonb)'
    );
    $stmt->execute([
        ':org_id'    => $orgId,
        ':actor_id'  => $actorId,
        ':action'    => $action,
        ':entity'    => $entity,
        ':entity_id' => $entityId,
        ':old_v'     => $oldValues !== null ? json_encode($oldValues, JSON_UNESCAPED_UNICODE) : null,
        ':new_v'     => $newValues !== null ? json_encode($newValues, JSON_UNESCAPED_UNICODE) : null,
    ]);
}

function hrCanAccessEmployeeSubdata(PDO $pdo, array $actor, string $targetEmployeeId): bool
{
    $role    = (string)($actor['role_code'] ?? '');
    $orgId   = (string)($actor['organization_id'] ?? '');
    $actorId = (string)($actor['id'] ?? '');

    if ($targetEmployeeId === '') {
        return false;
    }
    if ($role === 'super_admin') {
        return true;
    }
    if ($orgId === '') {
        return false;
    }
    // ระดับองค์กร: เจ้าของบริษัท (executive), แอดมินบริษัท (org_admin), ฝ่ายบุคคล (hr) เห็นทุกคนในองค์กรตนเอง
    if (in_array($role, ['executive', 'org_admin', 'hr'], true)) {
        $chk = $pdo->prepare('SELECT 1 FROM employees WHERE id = :tid AND organization_id = :oid LIMIT 1');
        $chk->execute([':tid' => $targetEmployeeId, ':oid' => $orgId]);
        return (bool)$chk->fetchColumn();
    }
    if ($role === 'employee') {
        return hash_equals($actorId, $targetEmployeeId);
    }
    // ผู้จัดการสาขา (branch_manager): เห็นทุกแผนกในสาขาที่รับผิดชอบ
    if ($role === 'branch_manager') {
        if (hash_equals($actorId, $targetEmployeeId)) {
            return true;
        }
        $stmt = $pdo->prepare(
            'SELECT 1
             FROM employees target_emp
             JOIN employees mgr_emp
               ON mgr_emp.id = :mgr_id
              AND mgr_emp.organization_id = target_emp.organization_id
             WHERE target_emp.id = :target_id
               AND target_emp.organization_id = :org_id
               AND (
                   (target_emp.default_branch_id IS NOT NULL AND target_emp.default_branch_id = mgr_emp.default_branch_id)
                   OR EXISTS (
                       SELECT 1 FROM employee_allowed_branches eab
                       WHERE eab.organization_id = :org_id
                         AND eab.employee_id = :mgr_id
                         AND eab.branch_id = target_emp.default_branch_id
                   )
               )
             LIMIT 1'
        );
        $stmt->execute([':mgr_id' => $actorId, ':target_id' => $targetEmployeeId, ':org_id' => $orgId]);
        return (bool)$stmt->fetchColumn();
    }
    // หัวหน้าแผนก (manager): เห็นเฉพาะพนักงานในสาขาเดียวกัน AND แผนกเดียวกัน
    if ($role === 'manager') {
        if (hash_equals($actorId, $targetEmployeeId)) {
            return true;
        }
        $stmt = $pdo->prepare(
            'SELECT 1
             FROM employees target_emp
             JOIN employees mgr_emp
               ON mgr_emp.id = :mgr_id
              AND mgr_emp.organization_id = target_emp.organization_id
             WHERE target_emp.id = :target_id
               AND target_emp.organization_id = :org_id
               AND target_emp.department_id IS NOT NULL
               AND target_emp.department_id = mgr_emp.department_id
               AND (
                   (target_emp.default_branch_id IS NOT NULL AND target_emp.default_branch_id = mgr_emp.default_branch_id)
                   OR EXISTS (
                       SELECT 1 FROM employee_allowed_branches eab
                       WHERE eab.organization_id = :org_id
                         AND eab.employee_id = :mgr_id
                         AND eab.branch_id = target_emp.default_branch_id
                   )
               )
             LIMIT 1'
        );
        $stmt->execute([':mgr_id' => $actorId, ':target_id' => $targetEmployeeId, ':org_id' => $orgId]);
        return (bool)$stmt->fetchColumn();
    }
    return false;
}

function hrCanApproveLeaveFor(PDO $pdo, array $actor, array $targetEmployee): bool
{
    $role     = (string)($actor['role_code'] ?? '');
    $actorId  = (string)($actor['id'] ?? '');
    $targetId = (string)($targetEmployee['id'] ?? '');
    $tRole    = (string)($targetEmployee['role_code'] ?? 'employee');

    // ห้ามอนุมัติใบลาของตัวเอง (ยกเว้น super_admin / executive)
    if ($actorId !== '' && hash_equals($actorId, $targetId) && !in_array($role, ['super_admin', 'executive'], true)) {
        return false;
    }
    if (in_array($role, ['super_admin', 'executive', 'org_admin', 'hr'], true)) {
        return hrCanAccessEmployeeSubdata($pdo, $actor, $targetId);
    }
    // ผู้จัดการสาขา อนุมัติได้ทั้ง manager และ employee ในสาขาตนเอง
    if ($role === 'branch_manager' && in_array($tRole, ['manager', 'employee', 'technician'], true)) {
        return hrCanAccessEmployeeSubdata($pdo, $actor, $targetId);
    }
    // หัวหน้าแผนก อนุมัติได้เฉพาะ employee ในสาขาและแผนกตนเอง
    if ($role === 'manager' && $tRole === 'employee') {
        return hrCanAccessEmployeeSubdata($pdo, $actor, $targetId);
    }
    return false;
}

function hrCanImportEmployees(array $actor): bool
{
    $role  = (string)($actor['role_code'] ?? '');
    $orgId = trim((string)($actor['organization_id'] ?? ''));

    if ($role === 'super_admin') {
        return true;
    }
    if ($orgId === '') {
        return false;
    }
    return in_array($role, ['executive', 'org_admin', 'hr'], true);
}

function hrRequireEmployeeImportAccess(PDO $pdo, array $actor, string $targetOrgId): void
{
    hrGuardPostAndCsrf();

    $role     = (string)($actor['role_code'] ?? '');
    $actorOrg = trim((string)($actor['organization_id'] ?? ''));
    $actorId  = (string)($actor['id'] ?? '');

    if (!hrCanImportEmployees($actor) || $targetOrgId === '') {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'ไม่มีสิทธิ์นำเข้าพนักงานข้ามองค์กร'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($role !== 'super_admin' && !hash_equals($actorOrg, $targetOrgId)) {
        hrGuardAudit(
            $pdo,
            $actorOrg,
            $actorId !== '' ? $actorId : null,
            'import_denied_cross_org',
            'employees',
            $targetOrgId,
            null,
            ['requested_org_id' => $targetOrgId]
        );
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'ไม่มีสิทธิ์นำเข้าพนักงานข้ามองค์กร'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
function hrIsOrgModuleEnabled(PDO $pdo, string $organizationId, string $moduleCode): bool
{
    $stmt = $pdo->prepare(
        'SELECT is_enabled
         FROM public.organization_modules
         WHERE organization_id = :org_id
           AND module_code = :module_code
         LIMIT 1'
    );
    $stmt->execute([
        ':org_id' => $organizationId,
        ':module_code' => $moduleCode,
    ]);
    $val = $stmt->fetchColumn();

    return $val === true || $val === 't' || $val === 1 || $val === '1';
}

function hrRequireOrgModule(PDO $pdo, string $organizationId, string $moduleCode): void
{
    if (hrIsOrgModuleEnabled($pdo, $organizationId, $moduleCode)) {
        return;
    }

    http_response_code(403);
    exit('Module is not enabled for this organization.');
}
