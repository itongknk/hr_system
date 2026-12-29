<?php
declare(strict_types=1);

require_once __DIR__ . '/google_drive_service_account.php';

class ReportAndDriveService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    private function getTimeLogSchema(): array
    {
        $cols = [];
        try {
            $driver = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $this->pdo->query("PRAGMA table_info(time_logs)");
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (!empty($row['name'])) {
                        $cols[] = (string)$row['name'];
                    }
                }
            } else {
                $stmt = $this->pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='time_logs'");
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (!empty($row['Field'])) {
                        $cols[] = (string)$row['Field'];
                    }
                }
            }
        } catch (Throwable $e) {
            $cols = [];
        }

        $hasCheckTime = in_array('check_time', $cols, true);
        $hasLogTime   = in_array('log_time', $cols, true);
        $hasLogDate   = in_array('log_date', $cols, true);
        $hasCreatedAt = in_array('created_at', $cols, true);

        if ($hasCheckTime) {
            $dateExpr = 'DATE(t.check_time)';
            $timeExpr = 't.check_time';
        } elseif ($hasLogDate && $hasLogTime) {
            $dateExpr = 't.log_date';
            $timeExpr = "CONCAT(t.log_date, ' ', t.log_time)";
        } elseif ($hasLogDate) {
            $dateExpr = 't.log_date';
            $timeExpr = 't.log_date';
        } elseif ($hasLogTime) {
            $dateExpr = 'DATE(t.log_time)';
            $timeExpr = 't.log_time';
        } elseif ($hasCreatedAt) {
            $dateExpr = 'DATE(t.created_at)';
            $timeExpr = 't.created_at';
        } else {
            $dateExpr = 'CURDATE()';
            $timeExpr = 'NOW()';
        }

        if (in_array('check_type', $cols, true) && in_array('log_type', $cols, true)) {
            $typeExpr = "COALESCE(NULLIF(t.check_type, ''), NULLIF(t.log_type, ''), '-')";
        } elseif (in_array('check_type', $cols, true)) {
            $typeExpr = "COALESCE(NULLIF(t.check_type, ''), '-')";
        } elseif (in_array('log_type', $cols, true)) {
            $typeExpr = "COALESCE(NULLIF(t.log_type, ''), '-')";
        } else {
            $typeExpr = "'-'";
        }

        $statusExpr = in_array('status', $cols, true) ? "COALESCE(NULLIF(t.status, ''), 'Normal')" : "'Normal'";

        return [
            'date_expr'   => $dateExpr,
            'time_expr'   => $timeExpr,
            'type_expr'   => $typeExpr,
            'status_expr' => $statusExpr,
        ];
    }

    public function fetchAttendanceReport(
        string $startDate,
        string $endDate,
        array $branchScope,
        string $department = '',
        string $role = ''
    ): array {
        $schema = $this->getTimeLogSchema();

        $sql = "SELECT
                    COALESCE(e.employee_code, '-') AS employee_code,
                    COALESCE(e.full_name, t.line_user_id) AS full_name,
                    COALESCE(e.department, '-') AS department,
                    COALESCE(e.branch, '-') AS branch,
                    COALESCE(e.role, 'employee') AS role,
                    {$schema['type_expr']} AS check_type,
                    {$schema['time_expr']} AS check_time,
                    {$schema['status_expr']} AS status
                FROM time_logs t
                LEFT JOIN employees e ON e.id = t.employee_id AND e.organization_id = t.organization_id
                WHERE {$schema['date_expr']} BETWEEN :start_date AND :end_date";
        $params = [
            ':start_date' => $startDate,
            ':end_date'   => $endDate,
        ];

        if (empty($branchScope['all_branches'])) {
            $sql .= " AND COALESCE(e.branch, '') = :scope_branch";
            $params[':scope_branch'] = (string)($branchScope['branch'] ?? '');
        }
        if ($department !== '') {
            $sql .= " AND e.department = :department";
            $params[':department'] = $department;
        }
        if ($role !== '') {
            $sql .= " AND LOWER(COALESCE(e.role, 'employee')) = :role";
            $params[':role'] = strtolower($role);
        }
        $sql .= " ORDER BY {$schema['time_expr']} DESC, t.id DESC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function recordExportLog(array $entry): void
    {
        try {
            $orgId = $entry['organization_id'] ?? ($_SESSION['organization_id'] ?? null);
            $orgId = ($orgId !== null && trim((string)$orgId) !== '') ? (string)$orgId : null;

            $reqById = $entry['requested_by_id'] ?? ($_SESSION['employee_id'] ?? null);
            $reqById = ($reqById !== null && $reqById !== '') ? (int)$reqById : null;

            $reportType = (string)($entry['report_type'] ?? $entry['report_code'] ?? 'RPT_ATT_LOG');

            $meta = is_array($entry['filter_params'] ?? null) ? $entry['filter_params'] : [];
            foreach (['requested_by_line_user_id', 'actor_role', 'branch_scope', 'file_format', 'row_count', 'delivery_target', 'google_drive_file_id', 'google_drive_web_link', 'status', 'error_message'] as $k) {
                if (array_key_exists($k, $entry) && $entry[$k] !== null && $entry[$k] !== '') {
                    $meta[$k] = $entry[$k];
                }
            }

            $stmt = $this->pdo->prepare(
                "INSERT INTO report_export_logs
                 (organization_id, requested_by_id, report_type, filters_json)
                 VALUES
                 (:organization_id, :requested_by_id, :report_type, :filters_json)"
            );
            $stmt->execute([
                ':organization_id' => $orgId,
                ':requested_by_id' => $reqById,
                ':report_type'     => $reportType,
                ':filters_json'    => json_encode($meta, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (Throwable $e) {
            error_log('recordExportLog error: ' . $e->getMessage());
        }
    }

    public function uploadCsvToGoogleDrive(
        string $accessToken,
        string $fileName,
        string $csvContent,
        ?string $parentFolderId = null
    ): array {
        if (trim($accessToken) === '') {
            return ['success' => false, 'message' => 'Missing Google OAuth access token'];
        }

        $safeFileName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($fileName)) ?: 'report.csv';

        $metadata = ['name' => $safeFileName, 'mimeType' => 'text/csv'];
        if ($parentFolderId !== null && trim($parentFolderId) !== '') {
            $metadata['parents'] = [trim($parentFolderId)];
        }

        $boundary = 'hr_boundary_' . bin2hex(random_bytes(12));
        $body = "--{$boundary}\r\n"
              . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
              . json_encode($metadata, JSON_UNESCAPED_UNICODE) . "\r\n"
              . "--{$boundary}\r\n"
              . "Content-Type: text/csv; charset=UTF-8\r\n\r\n"
              . $csvContent . "\r\n"
              . "--{$boundary}--";

        $ch = curl_init('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,name,webViewLink');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . trim($accessToken),
                'Content-Type: multipart/related; boundary=' . $boundary,
                'Content-Length: ' . strlen($body),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return ['success' => false, 'message' => 'cURL error: ' . $curlErr];
        }

        $decoded = json_decode((string)$response, true);
        if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded) || empty($decoded['id'])) {
            return ['success' => false, 'message' => 'Google Drive upload failed (HTTP ' . $httpCode . ')'];
        }

        return [
            'success'       => true,
            'file_id'       => (string)$decoded['id'],
            'web_view_link' => (string)($decoded['webViewLink'] ?? ''),
        ];
    }

    public function uploadCsvWithServiceAccount(
        string $serviceAccountJson,
        string $folderId,
        string $fileName,
        string $csvContent
    ): array {
        $uploaded = uploadContentToGoogleDrive($serviceAccountJson, $folderId, $fileName, $csvContent, 'text/csv; charset=UTF-8');
        return [
            'success'       => true,
            'file_id'       => (string)$uploaded['id'],
            'file_name'     => (string)$uploaded['name'],
            'web_view_link' => (string)$uploaded['webViewLink'],
        ];
    }
}