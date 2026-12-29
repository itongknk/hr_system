<?php
declare(strict_types=1);

require_once '/var/www/html/includes/config.php';
require_once '/var/www/html/includes/auth.php';

$once = in_array('--once', $argv, true);
$stagingDir = '/var/www/html/storage/exports';
if (!is_dir($stagingDir)) {
    @mkdir($stagingDir, 0770, true);
}

function claimNextExportJob(PDO $pdo): ?array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->query(
            "SELECT j.*, o.status AS org_status
             FROM drive_export_jobs j
             JOIN organizations o ON o.id = j.organization_id
             WHERE (
                 (j.status = 'queued' AND j.next_run_at <= NOW())
                 OR (j.status = 'failed' AND j.attempts < j.max_attempts AND j.next_run_at <= NOW())
             )
             ORDER BY j.created_at ASC
             FOR UPDATE OF j SKIP LOCKED
             LIMIT 1"
        );
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) {
            $pdo->commit();
            return null;
        }

        if ($job['org_status'] !== 'active') {
            $pdo->prepare(
                "UPDATE drive_export_jobs
                 SET status = 'failed', error_message = 'Organization is not active', completed_at = NOW()
                 WHERE id = :id"
            )->execute([':id' => $job['id']]);
            $pdo->commit();
            return null;
        }

        $pdo->prepare(
            "UPDATE drive_export_jobs
             SET status = 'uploading',
                 attempts = attempts + 1,
                 retry_count = retry_count + 1,
                 locked_at = NOW(),
                 error_message = NULL
             WHERE id = :id"
        )->execute([':id' => $job['id']]);

        $pdo->commit();
        $job['attempts'] = (int)$job['attempts'] + 1;
        return $job;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function hrIsLostDbConnection(Throwable $e): bool {
    $msg = $e->getMessage();
    return str_contains($msg, 'terminating connection')
        || str_contains($msg, 'server closed the connection')
        || str_contains($msg, 'SQLSTATE[08')
        || str_contains($msg, 'HY000')
        || str_contains($msg, 'no connection to the server');
}
function hrReconnectPdo(PDO $current): PDO {
    require '/var/www/html/includes/config.php';
    return (isset($pdo) && $pdo instanceof PDO) ? $pdo : $current;
}

$dbRetries = 0;
do {
    try {
        $job = claimNextExportJob($pdo);
        $dbRetries = 0;
    } catch (Throwable $claimErr) {
        if (hrIsLostDbConnection($claimErr) && ++$dbRetries <= 6) {
            error_log("worker_drive_export db reconnect #{$dbRetries}: " . $claimErr->getMessage());
            sleep(min(10, $dbRetries * 2));
            $pdo = hrReconnectPdo($pdo);
            if ($once) { throw $claimErr; }
            continue;
        }
        throw $claimErr;
    }
    if (!$job) {
        if ($once) break;
        sleep(5);
        continue;
    }

    $jobId = (string)$job['id'];
    $orgId = (string)$job['organization_id'];
    $actorId = $job['requested_by_id'] ? (string)$job['requested_by_id'] : null;
    $dateFrom = (string)($job['period_start'] ?? $job['date_from'] ?? date('Y-m-01'));
    $dateTo   = (string)($job['period_end'] ?? $job['date_to'] ?? date('Y-m-d'));
    $scope    = (string)($job['export_scope'] ?: $job['report_type'] ?: 'time_logs');

    try {
        $rowsStmt = $pdo->prepare(
            "SELECT id, employee_id, log_type, logged_at, latitude, longitude, source, status
             FROM time_logs
             WHERE organization_id = :org_id
               AND logged_at::date BETWEEN :from_d AND :to_d
             ORDER BY logged_at ASC"
        );
        $rowsStmt->execute([
            ':org_id' => $orgId,
            ':from_d' => $dateFrom,
            ':to_d'   => $dateTo,
        ]);
        $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);

        $fileName = (string)($job['file_name'] ?: sprintf('export_%s_%s_%s.json', $orgId, $dateFrom, $dateTo));
        $filePath = $stagingDir . '/' . basename($fileName);
        $payload = json_encode(['organization_id' => $orgId, 'scope' => $scope, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
        file_put_contents($filePath, (string)$payload);
        $checksum = hash_file('sha256', $filePath) ?: '';

        $driveFileId = 'local_staged_' . substr($checksum, 0, 16);

        $pdo->prepare(
            "UPDATE drive_export_jobs
             SET status = 'uploaded',
                 file_name = :fname,
                 drive_file_id = :fid,
                 file_sha256 = :sha_varchar,
                 checksum_sha256 = CAST(:sha_char AS char(64)),
                 completed_at = NOW()
             WHERE id = :id"
        )->execute([
            ':fname' => basename($fileName),
            ':fid'   => $driveFileId,
            ':sha_varchar' => $checksum,
            ':sha_char'    => $checksum,
            ':id'    => $jobId,
        ]);

        hrLogAudit($pdo, $orgId, $actorId, 'drive_export_uploaded', 'drive_export_jobs', $jobId, null, [
            'drive_file_id' => $driveFileId,
            'file_sha256'   => $checksum,
            'row_count'     => count($rows),
        ]);
    } catch (Throwable $e) {
        $attempts = (int)$job['attempts'];
        $backoffSec = min(3600, (int)(30 * (2 ** min(6, $attempts))));

        $pdo->prepare(
            "UPDATE drive_export_jobs
             SET status = 'failed',
                 error_message = :err,
                 next_run_at = NOW() + (:sec || ' seconds')::interval
             WHERE id = :id"
        )->execute([
            ':err' => substr($e->getMessage(), 0, 500),
            ':sec' => $backoffSec,
            ':id'  => $jobId,
        ]);

        hrLogAudit($pdo, $orgId, $actorId, 'drive_export_failed', 'drive_export_jobs', $jobId, null, [
            'attempt' => $attempts,
            'error'   => substr($e->getMessage(), 0, 240),
        ]);
    }

    if ($once) break;
} while (true);