<?php
/* v1.2 standalone guard */
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $hasAuth = !empty($_SESSION['user_id'])
        || !empty($_SESSION['admin_id'])
        || !empty($_SESSION['employee_id'])
        || !empty($_SESSION['role'])
        || !empty($_SESSION['organization_id']);
    if (!$hasAuth && !isset($pdo)) {
        $cfg = __DIR__ . '/../includes/config.php';
        if (is_file($cfg)) {
            require_once $cfg;
        }
        $hasAuth = !empty($_SESSION['user_id'])
            || !empty($_SESSION['admin_id'])
            || !empty($_SESSION['employee_id'])
            || !empty($_SESSION['role']);
        if (!$hasAuth) {
            http_response_code(302);
            header('Location: /admin/login.php');
            exit;
        }
    }
}
?>
<!-- แท็บ 7. ระบบรายงาน (เพิ่มตัวกรอง Role) -->
<div class="tab-pane fade" id="report-panel">
    <div class="card p-4 shadow-sm border-0">
        <h5 class="fw-bold mb-3"><i class="fa fa-file-excel text-success me-2"></i>ระบบรายงานและส่งออกข้อมูล (Export Reports)</h5>
        <p class="text-muted small">เลือกเงื่อนไขเพื่อกรองข้อมูลพนักงานที่ต้องการส่งออกเป็นไฟล์ Excel/CSV</p>
        
        <form action="../admin/export_reports.php" method="GET" class="row g-3 mt-1">
            <input type="hidden" name="userid" value="<?= htmlspecialchars($line_user_id) ?>">
            
            <!-- ตัวกรองช่วงวันที่ -->
            <div class="col-md-3">
                <label class="form-label fw-bold small">ตั้งแต่วันที่</label>
                <input type="date" name="start_date" class="form-control form-control-sm" value="<?= date('Y-m-01') ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label fw-bold small">ถึงวันที่</label>
                <input type="date" name="end_date" class="form-control form-control-sm" value="<?= date('Y-m-t') ?>">
            </div>

            <!-- ตัวกรอง Role (เพิ่มใหม่) -->
            <div class="col-md-2">
                <label class="form-label fw-bold small">สิทธิ์ใช้งาน (Role)</label>
                <select name="role" class="form-select form-select-sm">
                    <option value="">-- ทุก Role --</option>
                    <option value="Employee">Employee (พนักงาน)</option>
                    <option value="Admin">Admin (ผู้ดูแล)</option>
                </select>
            </div>

            <!-- ตัวกรองแผนก -->
            <div class="col-md-2">
                <label class="form-label fw-bold small">แผนก</label>
                <select name="department" class="form-select form-select-sm">
                    <option value="">-- ทุกแผนก --</option>
                    <?php foreach ((is_array($departments ?? null) ? $departments : []) as $d): 
                        $dName = $d['department_name'] ?? $d['name'] ?? ''; ?>
                        <option value="<?= htmlspecialchars($dName) ?>"><?= htmlspecialchars($dName) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- ปุ่มดาวน์โหลด -->
            <div class="col-md-2 d-flex align-items-end gap-1">
                <button type="submit" name="type" value="time" class="btn btn-sm btn-outline-success w-100 fw-bold">
                    <i class="fa fa-clock"></i> รายงานลงเวลา
                </button>
            </div>
            <div class="col-12 text-end">
                <button type="submit" name="type" value="leave" class="btn btn-sm btn-outline-primary fw-bold">
                    <i class="fa fa-calendar-alt"></i> ส่งออกรายงานการลา
                </button>
            </div>
        </form>
    </div>
</div>
<?php
// v1.2 report_export_logs query
$hrExportLogs = [];
$hrExportOrgId = (string)($_SESSION['organization_id'] ?? $actor['organization_id'] ?? $orgId ?? '');
if ($hrExportOrgId !== '' && isset($pdo) && $pdo instanceof PDO) {
    try {
        $chkLogTbl = $pdo->prepare("SELECT to_regclass('public.report_export_logs')");
        $chkLogTbl->execute();
        if ($chkLogTbl->fetchColumn()) {
            $sqlLogs = "
                SELECT
                    l.id,
                    l.report_type,
                    l.filters_json,
                    l.created_at,
                    l.requested_by_id,
                    e.employee_code,
                    e.full_name
                FROM report_export_logs l
                LEFT JOIN employees e
                       ON e.organization_id = l.organization_id
                      AND e.id = l.requested_by_id
                WHERE l.organization_id = :org_id
                ORDER BY l.created_at DESC
                LIMIT 50
            ";
            $stLogs = $pdo->prepare($sqlLogs);
            $stLogs->execute([':org_id' => $hrExportOrgId]);
            $hrExportLogs = $stLogs->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
    } catch (Throwable $e) {
        error_log('admin/report.php export logs skipped: ' . $e->getMessage());
    }
}
?>

<!-- v1.2 report_export_logs table -->
<div class="card border-0 shadow-sm mt-4">
  <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
    <span class="fw-bold">ประวัติการส่งออกรายงาน (report_export_logs)</span>
    <span class="badge text-bg-secondary"><?= count($hrExportLogs) ?> รายการล่าสุด</span>
  </div>
  <div class="table-responsive">
    <table class="table table-sm table-hover align-middle mb-0">
      <thead class="table-light">
        <tr>
          <th>เวลา</th>
          <th>ประเภทรายงาน</th>
          <th>ผู้ส่งออก</th>
          <th>ขอบเขตสาขา</th>
          <th>ตัวกรอง (JSON)</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$hrExportLogs): ?>
          <tr><td colspan="5" class="text-center text-muted py-4">ยังไม่มีประวัติการส่งออก</td></tr>
        <?php else: ?>
          <?php foreach ($hrExportLogs as $row): ?>
            <?php
              $rawJson = $row['filters_json'] ?? '{}';
              $meta = is_array($rawJson) ? $rawJson : (json_decode((string)$rawJson, true) ?: []);
              $scoped = !empty($meta['branch_scoped']);
              $actorLabel = trim((string)($row['full_name'] ?? ''));
              if ($actorLabel !== '' && !empty($row['employee_code'])) {
                  $actorLabel .= ' (' . $row['employee_code'] . ')';
              } elseif ($actorLabel === '') {
                  $actorLabel = 'ระบบ / ไม่ระบุ';
              }
            ?>
            <tr>
              <td class="text-nowrap"><?= htmlspecialchars((string)($row['created_at'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
              <td><span class="badge text-bg-info"><?= htmlspecialchars((string)($row['report_type'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></span></td>
              <td><?= htmlspecialchars($actorLabel, ENT_QUOTES, 'UTF-8') ?></td>
              <td>
                <?php if ($scoped): ?>
                  <span class="badge text-bg-warning">จำกัดสาขา</span>
                <?php else: ?>
                  <span class="badge text-bg-success">ทั้งองค์กร</span>
                <?php endif; ?>
              </td>
              <td style="max-width:340px">
                <details>
                  <summary class="small text-primary" style="cursor:pointer">ดูรายละเอียด</summary>
                  <pre class="small bg-light p-2 rounded mt-1 mb-0" style="white-space:pre-wrap"><?= htmlspecialchars(json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}', ENT_QUOTES, 'UTF-8') ?></pre>
                </details>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
