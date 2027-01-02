<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

$actor = hrRequireRole($pdo, ['super_admin']);
if (!function_exists('hrRequirePostAndCsrf')) {
    function hrRequirePostAndCsrf(): void {
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'message' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $raw = (string)file_get_contents('php://input');
        $json = json_decode($raw, true);
        $token = (string)(
            $_POST['csrf_token']
            ?? $_SERVER['HTTP_X_CSRF_TOKEN']
            ?? (is_array($json) ? ($json['csrf_token'] ?? '') : '')
        );
        $ok = function_exists('verify_csrf') ? verify_csrf($token !== '' ? $token : null) : false;
        if (!$ok) {
            $expected = (string)($_SESSION['csrf_token'] ?? '');
            $ok = ($expected !== '' && $token !== '' && hash_equals($expected, $token));
        }
        if (!$ok) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'message' => 'Invalid or expired CSRF token'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}
hrRequirePostAndCsrf();

$input = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
$requestId = trim((string)($input['request_id'] ?? ''));
$decision  = strtolower(trim((string)($input['decision'] ?? 'approve')));
$note      = trim((string)($input['note'] ?? ''));

$planQuotas = [
    'starter'    => ['branches' => 3,  'employees' => 25,  'drive_daily' => 5],
    'growth'     => ['branches' => 10, 'employees' => 100, 'drive_daily' => 20],
    'enterprise' => ['branches' => 50, 'employees' => 500, 'drive_daily' => 100],
];
$planCode = in_array($input['plan_code'] ?? '', array_keys($planQuotas), true)
    ? (string)$input['plan_code']
    : 'starter';
$quota = $planQuotas[$planCode];

if ($requestId === '' || !in_array($decision, ['approve', 'reject'], true)) {
    http_response_code(422);
    echo json_encode(['error' => 'Invalid request_id or decision']);
    exit;
}

$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare('SELECT * FROM tenant_onboarding_requests WHERE id = :id FOR UPDATE');
    $stmt->execute([':id' => $requestId]);
    $req = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$req) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['error' => 'Onboarding request not found']);
        exit;
    }

    if ($req['status'] === 'provisioned' && !empty($req['provisioned_org_id'])) {
        $pdo->commit();
        echo json_encode([
            'ok' => true,
            'idempotent' => true,
            'organization_id' => $req['provisioned_org_id'],
        ]);
        exit;
    }

    if ($decision === 'reject') {
        $pdo->prepare(
            "UPDATE tenant_onboarding_requests
             SET status = 'rejected', review_note = :note, reviewed_by_actor_ref = :actor, reviewed_at = NOW()
             WHERE id = :id AND status = 'pending'"
        )->execute([
            ':note'  => $note !== '' ? $note : null,
            ':actor' => (string)$actor['id'],
            ':id'    => $requestId,
        ]);
        $pdo->commit();
        echo json_encode(['ok' => true, 'status' => 'rejected']);
        exit;
    }

    $slug = strtolower((string)preg_replace('/[^a-z0-9-]+/', '-', (string)$req['requested_slug']));
    $chk = $pdo->prepare('SELECT id FROM organizations WHERE lower(code) = :slug LIMIT 1');
    $chk->execute([':slug' => $slug]);
    if ($chk->fetchColumn()) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['error' => 'Organization slug already exists']);
        exit;
    }

    $orgInsert = $pdo->prepare(
        "INSERT INTO organizations
            (code, name, status, plan_code, max_branches, max_employees, drive_export_daily_limit)
         VALUES
            (:code, :name, 'active', :plan, :max_br, :max_emp, :drive_lim)
         RETURNING id"
    );
    $orgInsert->execute([
        ':code'      => $slug,
        ':name'      => $req['requested_org_name'],
        ':plan'      => $planCode,
        ':max_br'    => $quota['branches'],
        ':max_emp'   => $quota['employees'],
        ':drive_lim' => $quota['drive_daily'],
    ]);
    $newOrgId = (string)$orgInsert->fetchColumn();

    $pdo->prepare(
        "INSERT INTO branches (organization_id, code, name, radius_meters, is_active)
         VALUES (:org_id, 'BR_MAIN', 'สำนักงานหลัก', 100, false)"
    )->execute([':org_id' => $newOrgId]);

    $adminStmt = $pdo->prepare(
        "INSERT INTO employees
            (organization_id, employee_code, line_user_id, full_name, role_code, status)
         VALUES
            (:org_id, 'ADM001', :line_uid, :name, 'org_admin', 'active')
         RETURNING id"
    );
    $adminStmt->execute([
        ':org_id'   => $newOrgId,
        ':line_uid' => $req['applicant_line_user_id'],
        ':name'     => $req['contact_name'],
    ]);
    $adminId = (string)$adminStmt->fetchColumn();

    $pdo->prepare(
        "UPDATE tenant_onboarding_requests
         SET status = 'provisioned',
             plan_code = :plan,
             review_note = :note,
             reviewed_by_actor_ref = :actor,
             reviewed_at = NOW(),
             provisioned_org_id = :org_id
         WHERE id = :id AND status = 'pending'"
    )->execute([
        ':plan'   => $planCode,
        ':note'   => $note !== '' ? $note : null,
        ':actor'  => (string)$actor['id'],
        ':org_id' => $newOrgId,
        ':id'     => $requestId,
    ]);

    hrLogAudit(
        $pdo,
        $newOrgId,
        $adminId,
        'tenant_provisioned',
        'organizations',
        $newOrgId,
        null,
        [
            'onboarding_request_id' => $requestId,
            'plan_code'             => $planCode,
            'quotas'                => $quota,
            'approved_by_super_ref' => (string)$actor['id'],
        ]
    );

    $pdo->commit();
    echo json_encode([
        'ok' => true,
        'status' => 'provisioned',
        'organization_id' => $newOrgId,
        'org_admin_id' => $adminId,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['error' => 'Provisioning failed']);
}