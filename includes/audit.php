<?php
declare(strict_types=1);

function hrMaskSensitive(array $data): array
{
    $sensitiveKeys = [
        'password', 'secret', 'token', 'credentials_enc',
        'channel_secret_enc', 'channel_token_enc', 'refresh_token',
        'authorization', 'api_key',
    ];

    $masked = [];
    foreach ($data as $key => $value) {
        $lower = strtolower((string)$key);
        $isSecret = false;
        foreach ($sensitiveKeys as $needle) {
            if (str_contains($lower, $needle)) {
                $isSecret = true;
                break;
            }
        }
        if ($isSecret) {
            $masked[$key] = '***REDACTED***';
        } elseif (is_array($value)) {
            $masked[$key] = hrMaskSensitive($value);
        } else {
            $masked[$key] = $value;
        }
    }
    return $masked;
}

function hrClientIp(): ?string
{
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? null,
        $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
        $_SERVER['REMOTE_ADDR'] ?? null,
    ];
    foreach ($candidates as $raw) {
        if (!is_string($raw) || trim($raw) === '') {
            continue;
        }
        $first = trim(explode(',', $raw)[0]);
        if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
            return $first;
        }
    }
    return null;
}

function hrLogAudit(
    PDO $pdo,
    ?string $organizationId,
    ?string $actorEmployeeId,
    string $action,
    string $entityType,
    ?string $entityId = null,
    ?array $oldValues = null,
    ?array $newValues = null
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (
            organization_id, actor_employee_id, action, entity_type, entity_id,
            old_values, new_values, ip_address
        ) VALUES (
            :org_id, :actor_id, :action, :entity_type, :entity_id,
            :old_values, :new_values, :ip_address
        )'
    );
    $stmt->execute([
        ':org_id'      => $organizationId,
        ':actor_id'    => $actorEmployeeId,
        ':action'      => $action,
        ':entity_type' => $entityType,
        ':entity_id'   => $entityId,
        ':old_values'  => $oldValues !== null ? json_encode(hrMaskSensitive($oldValues), JSON_UNESCAPED_UNICODE) : null,
        ':new_values'  => $newValues !== null ? json_encode(hrMaskSensitive($newValues), JSON_UNESCAPED_UNICODE) : null,
        ':ip_address'  => hrClientIp(),
    ]);
}

function hrLogSecurityEvent(
    PDO $pdo,
    string $eventType,
    string $severity = 'info',
    ?string $organizationId = null,
    ?string $actorEmployeeId = null,
    array $metadata = []
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO security_events (
            organization_id, actor_employee_id, event_type, severity,
            request_path, ip_address, metadata_json
        ) VALUES (
            :org_id, :actor_id, :event_type, :severity,
            :request_path, :ip_address, :metadata_json
        )'
    );
    $stmt->execute([
        ':org_id'        => $organizationId,
        ':actor_id'      => $actorEmployeeId,
        ':event_type'    => $eventType,
        ':severity'      => in_array($severity, ['info', 'warning', 'critical'], true) ? $severity : 'info',
        ':request_path'  => $_SERVER['REQUEST_URI'] ?? null,
        ':ip_address'    => hrClientIp(),
        ':metadata_json' => json_encode(hrMaskSensitive($metadata), JSON_UNESCAPED_UNICODE) ?: '{}',
    ]);
}