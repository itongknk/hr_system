<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';

$actor = hrRequireRole($pdo, ['super_admin', 'executive', 'org_admin', 'hr', 'manager']);
$orgId = (string)($_SESSION['organization_id'] ?? $actor['organization_id'] ?? '');
$roleCode = strtolower((string)($actor['role_code'] ?? $_SESSION['role_code'] ?? ''));

$isFullOrg = in_array($roleCode, ['super_admin', 'executive', 'org_admin', 'hr'], true);
$allowedBranchIds = [];
if (!$isFullOrg) {
    if (function_exists('hrGetAllowedBranchIds')) {
        $allowedBranchIds = array_values(array_filter(array_map('strval', (array)hrGetAllowedBranchIds($pdo, $actor))));
    }
    if (!$allowedBranchIds && !empty($actor['default_branch_id'])) {
        $allowedBranchIds = [(string)$actor['default_branch_id']];
    }
    if (!$allowedBranchIds && !empty($actor['id'])) {
        $stB = $pdo->prepare('SELECT branch_id FROM employee_allowed_branches WHERE employee_id = :eid');
        $stB->execute([':eid' => (string)$actor['id']]);
        $allowedBranchIds = array_values(array_filter(array_map('strval', $stB->fetchAll(PDO::FETCH_COLUMN) ?: [])));
    }
}

function hrRecordExportAudit(PDO $pdo, string $orgId, ?string $actorId, string $reportType, array $meta): void {
    try {
        if ($orgId === '' || $reportType === '') {
            return;
        }
        $chk = $pdo->prepare("SELECT to_regclass('public.report_export_logs')");
        $chk->execute();
        if (!$chk->fetchColumn()) {
            return;
        }
        $reqId = null;
        if ($actorId !== null && $actorId !== '') {
            $emp = $pdo->prepare("SELECT id FROM employees WHERE organization_id = :org AND id = :id LIMIT 1");
            $emp->execute([':org' => $orgId, ':id' => $actorId]);
            $found = $emp->fetchColumn();
            if ($found) {
                $reqId = (string)$found;
            }
        }
        $stmt = $pdo->prepare(
            "INSERT INTO report_export_logs (organization_id, requested_by_id, report_type, filters_json)
             VALUES (:org_id, :req_id, :report_type, :filters_json::jsonb)"
        );
        $stmt->execute([
            ':org_id'       => $orgId,
            ':req_id'       => $reqId,
            ':report_type'  => $reportType,
            ':filters_json' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
        ]);
    } catch (Throwable $e) {
        error_log('export_reports audit log skipped: ' . $e->getMessage());
    }
}

$csvSafe = static function ($v): string {
    $s = (string)($v ?? '');
    if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
        $s = "'" . $s;
    }
    return $s;
};

if (isset($_GET['download'])) {
    $type = (string)$_GET['download'];
    if (!in_array($type, ['attendance', 'leaves'], true)) {
        http_response_code(400);
        exit('Invalid report type');
    }

    $sd = trim((string)($_GET['start_date'] ?? date('Y-m-01')));
    $ed = trim((string)($_GET['end_date'] ?? date('Y-m-d')));
    $d1 = DateTimeImmutable::createFromFormat('Y-m-d', $sd);
    $d2 = DateTimeImmutable::createFromFormat('Y-m-d', $ed);
    if (!$d1 || $d1->format('Y-m-d') !== $sd || !$d2 || $d2->format('Y-m-d') !== $ed) {
        http_response_code(400);
        exit('Invalid date range');
    }
    if ($sd > $ed) {
        [$sd, $ed] = [$ed, $sd];
    }

    $safeName = preg_replace('/[^A-Za-z0-9_-]/', '', $type . '_' . $sd . '_to_' . $ed) ?: 'report';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $safeName . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    $branchSql = '';
    $branchParams = [];
    if (!$isFullOrg) {
        if (!$allowedBranchIds) {
            hrRecordExportAudit($pdo, $orgId, isset($actor['id']) ? (string)$actor['id'] : null, 'attendance', [
                'start_date' => $sd,
                'end_date' => $ed,
                'role_code' => $roleCode,
                'branch_scoped' => !$isFullOrg,
                'allowed_branch_count' => count($allowedBranchIds),
            ]);
            fclose($out);
            exit;
        }
        $ph = [];
        foreach ($allowedBranchIds as $idx => $bid) {
            $k = ':b' . $idx;
            $ph[] = $k;
            $branchParams[$k] = $bid;
        }
        $branchSql = ' AND COALESCE(t.branch_id, e.default_branch_id) IN (' . implode(',', $ph) . ')';
    }

    if ($type === 'attendance') {
        fputcsv($out, ['วันที่-เวลา', 'รหัสพนักงาน', 'ชื่อ-สกุล', 'สาขา', 'แผนก', 'รายการ', 'สถานะ', 'หมายเหตุ']);
        $sql = "SELECT t.logged_at, e.employee_code, e.full_name, b.name AS bname, d.name AS dname, t.log_type, t.status, t.note
                FROM time_logs t
                JOIN employees e ON e.id = t.employee_id
                LEFT JOIN branches b ON b.id = COALESCE(t.branch_id, e.default_branch_id)
                LEFT JOIN departments d ON d.id = e.department_id
                WHERE t.organization_id = :oid
                  AND t.logged_at::date BETWEEN :sd AND :ed" . $branchSql . "
                ORDER BY t.logged_at ASC";
        $st = $pdo->prepare($sql);
        $st->execute([':oid' => $orgId, ':sd' => $sd, ':ed' => $ed] + $branchParams);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            fputcsv($out, [
                $csvSafe($r['logged_at']),
                $csvSafe($r['employee_code']),
                $csvSafe($r['full_name']),
                $csvSafe($r['bname'] ?? '-'),
                $csvSafe($r['dname'] ?? '-'),
                $csvSafe($r['log_type']),
                $csvSafe($r['status']),
                $csvSafe($r['note'] ?? ''),
            ]);
        }
    } elseif ($type === 'leaves') {
        fputcsv($out, ['รหัสพนักงาน', 'ชื่อ-สกุล', 'ประเภทการลา', 'วันเริ่ม', 'วันสิ้นสุด', 'จำนวนวัน', 'เหตุผล', 'สถานะหัวหน้า', 'สถานะ HR']);
        $leaveBranchSql = str_replace('COALESCE(t.branch_id, e.default_branch_id)', 'e.default_branch_id', $branchSql);
        $sql = "SELECT e.employee_code, e.full_name, l.leave_type, l.start_date, l.end_date, l.days_count, l.reason, l.manager_status, l.hr_status
                FROM leave_requests l
                JOIN employees e ON e.id = l.employee_id
                WHERE l.organization_id = :oid
                  AND l.start_date BETWEEN :sd AND :ed" . $leaveBranchSql . "
                ORDER BY l.start_date ASC";
        $st = $pdo->prepare($sql);
        $st->execute([':oid' => $orgId, ':sd' => $sd, ':ed' => $ed] + $branchParams);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            fputcsv($out, [
                $csvSafe($r['employee_code']),
                $csvSafe($r['full_name']),
                $csvSafe($r['leave_type']),
                $csvSafe($r['start_date']),
                $csvSafe($r['end_date']),
                $csvSafe($r['days_count']),
                $csvSafe($r['reason']),
                $csvSafe($r['manager_status']),
                $csvSafe($r['hr_status']),
            ]);
        }
    }
    hrRecordExportAudit($pdo, $orgId, isset($actor['id']) ? (string)$actor['id'] : null, $reportType, [
        'start_date' => $sd,
        'end_date' => $ed,
        'role_code' => $roleCode,
        'branch_scoped' => !$isFullOrg,
        'allowed_branch_count' => count($allowedBranchIds),
    ]);
    fclose($out);
    exit;
}
$bsUrl = 'https://' . 'cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css';
?>
<!DOCTYPE html>
<html lang="th"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>ส่งออกรายงาน Excel</title>
<link href="<?= $bsUrl ?>" rel="stylesheet"></head>
<body class="bg-light py-3"><div class="container">
<?php include __DIR__ . '/../includes/admin_nav.php'; ?>
<h4 class="fw-bold mb-3">ส่งออกรายงานข้อมูล (Excel / CSV)</h4>
<div class="card border-0 shadow-sm p-4" style="max-width:600px">
<form method="GET" class="row g-3">
    <div class="col-md-6"><label class="form-label small fw-bold">ตั้งแต่วันที่</label><input type="date" name="start_date" class="form-control" value="<?= date('Y-m-01') ?>" required></div>
    <div class="col-md-6"><label class="form-label small fw-bold">ถึงวันที่</label><input type="date" name="end_date" class="form-control" value="<?= date('Y-m-d') ?>" required></div>
    <div class="col-md-6"><button name="download" value="attendance" class="btn btn-success w-100 fw-bold">📥 ดาวน์โหลดประวัติลงเวลา (.CSV)</button></div>
    <div class="col-md-6"><button name="download" value="leaves" class="btn btn-primary w-100 fw-bold">📥 ดาวน์โหลดประวัติการลา (.CSV)</button></div>
</form></div></div></body></html>
