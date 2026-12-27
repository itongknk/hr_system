<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/audit.php';

function hrDriveMasterKey(): string
{
    $raw = trim((string)(getenv('HR_DRIVE_ENC_KEY') ?: ''));
    if ($raw === '' || str_starts_with($raw, 'change_me_')) {
        throw new RuntimeException('HR_DRIVE_ENC_KEY is not configured securely.');
    }

    if (preg_match('/^[0-9a-fA-F]{64}$/', $raw)) {
        return hex2bin($raw) ?: '';
    }

    $decoded = base64_decode($raw, true);
    if ($decoded !== false && strlen($decoded) === 32) {
        return $decoded;
    }

    return hash('sha256', $raw, true);
}

function hrEncryptSecret(string $plainText): string
{
    $key = hrDriveMasterKey();
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plainText, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($cipher === false) {
        throw new RuntimeException('Failed to encrypt Drive credentials.');
    }
    return 'v1:' . base64_encode($iv . $tag . $cipher);
}

function hrDecryptSecret(string $payload): string
{
    if (!str_starts_with($payload, 'v1:')) {
        throw new RuntimeException('Unsupported encrypted payload version.');
    }
    $raw = base64_decode(substr($payload, 3), true);
    if ($raw === false || strlen($raw) < 29) {
        throw new RuntimeException('Corrupted encrypted Drive credentials.');
    }

    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);

    $plain = openssl_decrypt($cipher, 'aes-256-gcm', hrDriveMasterKey(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($plain === false) {
        throw new RuntimeException('Failed to decrypt Drive credentials.');
    }
    return $plain;
}

function hrResolveTargetOrgId(array $user, ?string $requestedOrgId = null): string
{
    $role = hrNormalizeRole((string)($user['role'] ?? 'employee'));
    $userOrgId = trim((string)($user['organization_id'] ?? ''));
    $targetOrgId = trim((string)($requestedOrgId ?: $userOrgId));

    if ($targetOrgId === '') {
        throw new InvalidArgumentException('Missing organization_id.');
    }

    if ($role !== 'super_admin' && $targetOrgId !== $userOrgId) {
        throw new RuntimeException('Cross-organization access denied.');
    }

    return $targetOrgId;
}

function hrGetDriveConnection(PDO $pdo, string $organizationId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT * FROM organization_drive_connections WHERE organization_id = :org_id LIMIT 1'
    );
    $stmt->execute([':org_id' => $organizationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function hrSaveDriveConnection(
    PDO $pdo,
    array $user,
    string $organizationId,
    string $authMode,
    string $rootFolderId,
    string $credentialsJson,
    ?string $accountEmail = null,
    array $folderMap = [],
    bool $isEnabled = true
): array {
    if (!hrCanManageDrive($user)) {
        throw new RuntimeException('Only org_admin or super_admin can configure Drive.');
    }

    if (!in_array($authMode, ['service_account', 'oauth_user'], true)) {
        throw new InvalidArgumentException('Invalid auth_mode.');
    }

    $rootFolderId = trim($rootFolderId);
    if (!preg_match('/^[A-Za-z0-9_-]{10,128}$/', $rootFolderId)) {
        throw new InvalidArgumentException('Invalid Google Drive root_folder_id.');
    }

    $decodedCreds = json_decode($credentialsJson, true);
    if (!is_array($decodedCreds)) {
        throw new InvalidArgumentException('Credentials must be valid JSON.');
    }

    $old = hrGetDriveConnection($pdo, $organizationId);
    $enc = hrEncryptSecret(json_encode($decodedCreds, JSON_UNESCAPED_UNICODE) ?: '{}');
    $folderJson = json_encode($folderMap, JSON_UNESCAPED_UNICODE) ?: '{}';

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO organization_drive_connections (
                organization_id, auth_mode, account_email, credentials_enc,
                root_folder_id, folder_map_json, is_enabled, updated_by_employee_id, updated_at
            ) VALUES (
                :org_id, :auth_mode, :email, :creds_enc,
                :root_folder, :folder_map::jsonb, :enabled, :actor_id, now()
            )
            ON CONFLICT (organization_id) DO UPDATE SET
                auth_mode = EXCLUDED.auth_mode,
                account_email = EXCLUDED.account_email,
                credentials_enc = EXCLUDED.credentials_enc,
                root_folder_id = EXCLUDED.root_folder_id,
                folder_map_json = EXCLUDED.folder_map_json,
                is_enabled = EXCLUDED.is_enabled,
                updated_by_employee_id = EXCLUDED.updated_by_employee_id,
                updated_at = now()
            RETURNING id, organization_id, auth_mode, account_email, root_folder_id, folder_map_json, is_enabled, updated_at'
        );
        $stmt->execute([
            ':org_id'      => $organizationId,
            ':auth_mode'   => $authMode,
            ':email'       => $accountEmail !== null ? trim($accountEmail) : null,
            ':creds_enc'   => $enc,
            ':root_folder' => $rootFolderId,
            ':folder_map'  => $folderJson,
            ':enabled'     => $isEnabled ? 't' : 'f',
            ':actor_id'    => (string)$user['id'],
        ]);
        $saved = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        hrLogAudit(
            $pdo,
            $organizationId,
            (string)$user['id'],
            $old ? 'drive_connection_updated' : 'drive_connection_created',
            'organization_drive_connections',
            (string)($saved['id'] ?? ''),
            $old ? ['auth_mode' => $old['auth_mode'], 'root_folder_id' => $old['root_folder_id'], 'is_enabled' => $old['is_enabled']] : null,
            ['auth_mode' => $authMode, 'root_folder_id' => $rootFolderId, 'is_enabled' => $isEnabled]
        );

        $pdo->commit();
        return $saved;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function hrEnqueueDriveExportJob(
    PDO $pdo,
    array $user,
    string $organizationId,
    string $reportType,
    string $fileName,
    string $mimeType,
    string $fileSha256,
    ?string $periodStart = null,
    ?string $periodEnd = null,
    array $filters = []
): array {
    if (!hrCanExportReports($user)) {
        throw new RuntimeException('Not authorized to export reports.');
    }

    $conn = hrGetDriveConnection($pdo, $organizationId);
    if (!$conn || empty($conn['is_enabled'])) {
        throw new RuntimeException('Google Drive connection is not enabled for this organization.');
    }

    // กันส่งออกซ้ำในช่วงเวลาเดียวกันด้วย sha256
    $dupStmt = $pdo->prepare(
        'SELECT id, status, drive_file_id, drive_web_view_link
         FROM drive_export_jobs
         WHERE organization_id = :org_id
           AND file_sha256 = :sha
           AND status IN (\'queued\', \'uploading\', \'uploaded\')
         ORDER BY created_at DESC
         LIMIT 1'
    );
    $dupStmt->execute([':org_id' => $organizationId, ':sha' => $fileSha256]);
    $existing = $dupStmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($existing)) {
        return $existing + ['deduplicated' => true];
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO drive_export_jobs (
                organization_id, requested_by_id, report_type, period_start, period_end,
                file_name, mime_type, file_sha256, status
            ) VALUES (
                :org_id, :actor_id, :report_type, :period_start, :period_end,
                :file_name, :mime_type, :sha, \'queued\'
            )
            RETURNING id, organization_id, report_type, file_name, status, created_at'
        );
        $stmt->execute([
            ':org_id'       => $organizationId,
            ':actor_id'     => (string)$user['id'],
            ':report_type'  => $reportType,
            ':period_start' => $periodStart,
            ':period_end'   => $periodEnd,
            ':file_name'    => basename($fileName),
            ':mime_type'    => $mimeType,
            ':sha'          => $fileSha256,
        ]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $logStmt = $pdo->prepare(
            'INSERT INTO report_export_logs (organization_id, requested_by_id, report_type, filters_json)
             VALUES (:org_id, :actor_id, :report_type, :filters::jsonb)'
        );
        $logStmt->execute([
            ':org_id'      => $organizationId,
            ':actor_id'    => (string)$user['id'],
            ':report_type' => $reportType,
            ':filters'     => json_encode($filters, JSON_UNESCAPED_UNICODE) ?: '{}',
        ]);

        hrLogAudit(
            $pdo,
            $organizationId,
            (string)$user['id'],
            'drive_export_queued',
            'drive_export_jobs',
            (string)($job['id'] ?? ''),
            null,
            ['report_type' => $reportType, 'file_name' => basename($fileName), 'file_sha256' => $fileSha256]
        );

        $pdo->commit();
        return $job + ['deduplicated' => false];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
