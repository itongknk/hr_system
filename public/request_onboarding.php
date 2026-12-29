<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$input = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;

$orgName   = trim((string)($input['org_name'] ?? ''));
$rawSlug   = strtolower(trim((string)($input['slug'] ?? '')));
$slug      = preg_replace('/[^a-z0-9-]+/', '-', $rawSlug) ?? '';
$slug      = trim($slug, '-');
$contact   = trim((string)($input['contact_name'] ?? ''));
$email     = trim((string)($input['contact_email'] ?? ''));
$phone     = trim((string)($input['contact_phone'] ?? ''));
$lineUid   = trim((string)($input['line_user_id'] ?? ''));
$estEmp    = max(1, min(5000, (int)($input['estimated_employees'] ?? 10)));
$planCode  = in_array($input['plan_code'] ?? '', ['starter', 'growth', 'enterprise'], true)
    ? (string)$input['plan_code']
    : 'starter';

if ($orgName === '' || strlen($slug) < 3 || $contact === '' || !preg_match('/^U[a-zA-Z0-9_-]{10,60}$/', $lineUid)) {
    http_response_code(422);
    echo json_encode(['error' => 'Invalid onboarding payload or LINE user ID']);
    exit;
}

// กันซ้ำกับองค์กรที่มีอยู่แล้ว (รวม DEFAULT)
$orgChk = $pdo->prepare('SELECT id FROM organizations WHERE lower(code) = :slug LIMIT 1');
$orgChk->execute([':slug' => $slug]);
if ($orgChk->fetchColumn()) {
    http_response_code(409);
    echo json_encode(['error' => 'Organization code already taken']);
    exit;
}

// กันคำขอซ้ำที่ยัง active
$reqChk = $pdo->prepare(
    "SELECT id, status FROM tenant_onboarding_requests
     WHERE lower(requested_slug) = :slug
       AND status IN ('pending_review', 'approved', 'provisioned')
     LIMIT 1"
);
$reqChk->execute([':slug' => $slug]);
if ($existing = $reqChk->fetch(PDO::FETCH_ASSOC)) {
    http_response_code(409);
    echo json_encode(['error' => 'Onboarding request already exists', 'status' => $existing['status']]);
    exit;
}

$stmt = $pdo->prepare(
    "INSERT INTO tenant_onboarding_requests
        (requested_org_name, requested_slug, contact_name, contact_email, contact_phone, applicant_line_user_id, estimated_employees, plan_code, status)
     VALUES
        (:org_name, :slug, :contact, :email, :phone, :line_uid, :est_emp, :plan, 'pending_review')
     RETURNING id, status, created_at"
);
$stmt->execute([
    ':org_name' => $orgName,
    ':slug'     => $slug,
    ':contact'  => $contact,
    ':email'    => $email !== '' ? $email : null,
    ':phone'    => $phone !== '' ? $phone : null,
    ':line_uid' => $lineUid,
    ':est_emp'  => $estEmp,
    ':plan'     => $planCode,
]);

http_response_code(201);
echo json_encode(['ok' => true, 'request' => $stmt->fetch(PDO::FETCH_ASSOC)]);