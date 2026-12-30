<?php
function hrResolveMaintenanceCategory(PDO $pdo, string $rawCategory, string $rawTemplateId = ''): string {
    $cat = trim($rawCategory);
    if ($rawTemplateId !== '' && ctype_digit($rawTemplateId)) {
        try {
            $st = $pdo->prepare('SELECT category FROM public.maintenance_templates WHERE id = :id LIMIT 1');
            $st->execute([':id' => (int)$rawTemplateId]);
            $tplCat = trim((string)$st->fetchColumn());
            if ($tplCat !== '') {
                return $tplCat;
            }
        } catch (Throwable $e) {
            error_log('[maintenance][guard][template] ' . $e->getMessage());
        }
    }
    return $cat !== '' ? $cat : 'general';
}

function hrValidateMaintenanceAsset(PDO $pdo, string $orgId, ?string $branchId, ?string $assetId): ?string {
    $aid = trim((string)$assetId);
    if ($aid === '') { return null; }
    $st = $pdo->prepare('SELECT branch_id, status FROM public.assets WHERE id = :id AND organization_id = :oid LIMIT 1');
    $st->execute([':id' => $aid, ':oid' => $orgId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('ไม่พบอุปกรณ์ที่เลือกในองค์กรนี้');
    }
    if (($row['status'] ?? '') === 'retired') {
        throw new RuntimeException('อุปกรณ์นี้ถูกปลดระวางแล้ว ไม่สามารถเปิดใบแจ้งซ่อมได้');
    }
    $bid = trim((string)$branchId);
    if ($bid !== '' && (string)$row['branch_id'] !== $bid) {
        throw new RuntimeException('สาขาของอุปกรณ์ไม่ตรงกับสาขาของใบแจ้งซ่อม');
    }
    return $aid;
}

function hrValidateMaintenanceAssignee(PDO $pdo, string $orgId, ?string $employeeId): ?string {
    $eid = trim((string)$employeeId);
    if ($eid === '') { return null; }
    $st = $pdo->prepare('SELECT status FROM public.employees WHERE id = :id AND organization_id = :oid LIMIT 1');
    $st->execute([':id' => $eid, ':oid' => $orgId]);
    $status = $st->fetchColumn();
    if ($status === false) {
        throw new RuntimeException('ไม่พบช่างรับผิดชอบในองค์กรนี้');
    }
    if (strtolower((string)$status) !== 'active') {
        throw new RuntimeException('ช่างรับผิดชอบไม่ได้อยู่ในสถานะพร้อมใช้งาน');
    }
    return $eid;
}
