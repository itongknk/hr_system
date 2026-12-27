<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';

$actor = hrRequireRole($pdo, ['super_admin', 'executive', 'org_admin', 'hr']);
$orgId = (string)($_SESSION['organization_id'] ?? $actor['organization_id'] ?? '');

if (isset($_GET['download'])) {
    $type = (string)$_GET['download'];
    $sd   = trim((string)($_GET['start_date'] ?? date('Y-m-01')));
    $ed   = trim((string)($_GET['end_date'] ?? date('Y-m-d')));

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $type . '_' . $sd . '_to_' . $ed . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM สำหรับเปิดใน Excel ภาษาไทยไม่เพี้ยน

    if ($type === 'attendance') {
        fputcsv($out, ['วันที่-เวลา', 'รหัสพนักงาน', 'ชื่อ-สกุล', 'สาขา', 'แผนก', 'รายการ', 'สถานะ', 'หมายเหตุ']);
        $st = $pdo->prepare("SELECT t.logged_at, e.employee_code, e.full_name, b.name AS bname, d.name AS dname, t.log_type, t.status, t.note FROM time_logs t JOIN employees e ON e.id=t.employee_id LEFT JOIN branches b ON b.id=t.branch_id LEFT JOIN departments d ON d.id=e.department_id WHERE t.organization_id=:oid AND t.logged_at::date BETWEEN :sd AND :ed ORDER BY t.logged_at ASC");
        $st->execute([':oid'=>$orgId, ':sd'=>$sd, ':ed'=>$ed]);
        foreach ($st->fetchAll() as $r) { fputcsv($out, [$r['logged_at'], $r['employee_code'], $r['full_name'], $r['bname']??'-', $r['dname']??'-', $r['log_type'], $r['status'], $r['note']??'']); }
    } elseif ($type === 'leaves') {
        fputcsv($out, ['รหัสพนักงาน', 'ชื่อ-สกุล', 'ประเภทการลา', 'วันเริ่ม', 'วันสิ้นสุด', 'จำนวนวัน', 'เหตุผล', 'สถานะหัวหน้า', 'สถานะ HR']);
        $st = $pdo->prepare("SELECT e.employee_code, e.full_name, l.leave_type, l.start_date, l.end_date, l.days_count, l.reason, l.manager_status, l.hr_status FROM leave_requests l JOIN employees e ON e.id=l.employee_id WHERE l.organization_id=:oid AND l.start_date BETWEEN :sd AND :ed ORDER BY l.start_date ASC");
        $st->execute([':oid'=>$orgId, ':sd'=>$sd, ':ed'=>$ed]);
        foreach ($st->fetchAll() as $r) { fputcsv($out, [$r['employee_code'], $r['full_name'], $r['leave_type'], $r['start_date'], $r['end_date'], $r['days_count'], $r['reason'], $r['manager_status'], $r['hr_status']]); }
    }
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