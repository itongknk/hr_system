<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/drive_service.php';

header('Content-Type: application/json; charset=utf-8');

$user = hrGetCurrentUser($pdo);
if (!$user) {
    hrLogSecurityEvent($pdo, 'drive_api_unauthenticated', 'warning', $_SESSION['organization_id'] ?? null);
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string)($_GET['action'] ?? $_POST['action'] ?? 'status');

try {
    $orgId = hrResolveTargetOrgId($user, $_GET['organization_id'] ?? $_POST['organization_id'] ?? null);

    if ($method === 'GET' && $action === 'status') {
        if (!hrCanExportReports($user)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Forbidden']);
            exit;
        }
        $conn = hrGetDriveConnection($pdo, $orgId);
        $jobsStmt = $pdo->prepare(
            'SELECT id, report_type, period_start, period_end, file_name, status,
                    drive_file_id, drive_web_view_link, retry_count, error_message, created_at, completed_at
             FROM drive_export_jobs
             WHERE organization_id = :org_id
             ORDER BY created_at DESC
             LIMIT 20'
        );
        $jobsStmt->execute([':org_id' => $orgId]);

        echo json_encode([
            'ok' => true,
            'organization_id' => $orgId,
            'connection' => $conn ? [
                'auth_mode'        => $conn['auth_mode'],
                'account_email'    => $conn['account_email'],
                'root_folder_id'   => $conn['root_folder_id'],
                'is_enabled'       => (bool)$conn['is_enabled'],
                'last_verified_at' => $conn['last_verified_at'],
            ] : null,
            'jobs' => $jobsStmt->fetchAll(PDO::FETCH_ASSOC),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
        exit;
    }

    require_csrf();

    if ($action === 'save_connection') {
        $rawBody = json_decode((string)file_get_contents('php://input'), true);
        $in = is_array($rawBody) ? $rawBody : $_POST;

        $saved = hrSaveDriveConnection(
            $pdo,
            $user,
            $orgId,
            (string)($in['auth_mode'] ?? 'service_account'),
            (string)($in['root_folder_id'] ?? ''),
            (string)($in['credentials_json'] ?? '{}'),
            isset($in['account_email']) ? (string)$in['account_email'] : null,
            is_array($in['folder_map'] ?? null) ? $in['folder_map'] : [],
            (bool)($in['is_enabled'] ?? true)
        );
        echo json_encode(['ok' => true, 'connection' => $saved], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'queue_export') {
        $rawBody = json_decode((string)file_get_contents('php://input'), true);
        $in = is_array($rawBody) ? $rawBody : $_POST;

        $reportType = trim((string)($in['report_type'] ?? 'attendance'));
        $fileName   = trim((string)($in['file_name'] ?? 'report.csv'));
        $mimeType   = trim((string)($in['mime_type'] ?? 'text/csv'));
        $sha256     = strtolower(trim((string)($in['file_sha256'] ?? '')));

        if (!preg_match('/^[0-9a-f]{64}$/', $sha256)) {
            throw new InvalidArgumentException('Valid file_sha256 (64 hex chars) is required.');
        }

        $job = hrEnqueueDriveExportJob(
            $pdo,
            $user,
            $orgId,
            $reportType,
            $fileName,
            $mimeType,
            $sha256,
            isset($in['period_start']) ? (string)$in['period_start'] : null,
            isset($in['period_end']) ? (string)$in['period_end'] : null,
            is_array($in['filters'] ?? null) ? $in['filters'] : []
        );
        echo json_encode(['ok' => true, 'job' => $job], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unsupported action']);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    hrLogSecurityEvent($pdo, 'drive_api_error', 'warning', $_SESSION['organization_id'] ?? null, (string)($user['id'] ?? ''), ['message' => $e->getMessage()]);
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
