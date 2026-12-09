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
                    <?php foreach ($departments as $d): 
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