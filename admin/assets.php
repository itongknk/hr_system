<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/rbac_guard.php';
require_once __DIR__ . '/../includes/functions.php';

hrRequireLogin();
hrRequireRole(['super_admin', 'org_admin', 'admin', 'hr', 'branch_manager', 'technician']);

$pdo = getDB();
$orgId = (string)($_SESSION['organization_id'] ?? '');
$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hrVerifyCsrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'create_category') {
            $catName = trim((string)($_POST['category_name'] ?? ''));
            if ($catName === '') { throw new RuntimeException('กรุณาระบุชื่อหมวดหมู่อุปกรณ์'); }
            $st = $pdo->prepare(
                'INSERT INTO public.asset_categories (organization_id, name)
                 VALUES (:oid, :name)
                 ON CONFLICT (organization_id, name) DO NOTHING'
            );
            $st->execute([':oid' => $orgId, ':name' => $catName]);
            $msg = 'บันทึกหมวดหมู่อุปกรณ์เรียบร้อยแล้ว';
        } elseif ($action === 'create_asset') {
            $branchId = trim((string)($_POST['branch_id'] ?? ''));
            $catId = trim((string)($_POST['category_id'] ?? ''));
            $code = strtoupper(trim((string)($_POST['asset_code'] ?? '')));
            $name = trim((string)($_POST['name'] ?? ''));
            $serial = trim((string)($_POST['serial_number'] ?? ''));
            $loc = trim((string)($_POST['location_text'] ?? ''));
            if ($branchId === '' || $code === '' || $name === '') {
                throw new RuntimeException('กรุณาระบุสาขา รหัสอุปกรณ์ และชื่ออุปกรณ์');
            }
            $stB = $pdo->prepare('SELECT 1 FROM public.branches WHERE id = :bid AND organization_id = :oid');
            $stB->execute([':bid' => $branchId, ':oid' => $orgId]);
            if (!$stB->fetchColumn()) { throw new RuntimeException('ไม่พบสาขาในองค์กรที่เลือก'); }

            if ($catId !== '') {
                $stC = $pdo->prepare('SELECT 1 FROM public.asset_categories WHERE id = :cid AND organization_id = :oid');
                $stC->execute([':cid' => $catId, ':oid' => $orgId]);
                if (!$stC->fetchColumn()) { throw new RuntimeException('หมวดหมู่อุปกรณ์ไม่อยู่ในองค์กรนี้'); }
            }

            $st = $pdo->prepare(
                'INSERT INTO public.assets
                    (organization_id, branch_id, category_id, asset_code, name, serial_number, location_text, status)
                 VALUES
                    (:oid, :bid, :cid, :code, :name, :serial, :loc, \'active\')'
            );
            $st->execute([
                ':oid'    => $orgId,
                ':bid'    => $branchId,
                ':cid'    => $catId !== '' ? $catId : null,
                ':code'   => $code,
                ':name'   => $name,
                ':serial' => $serial !== '' ? $serial : null,
                ':loc'    => $loc !== '' ? $loc : null,
            ]);
            $msg = 'ลงทะเบียนอุปกรณ์เรียบร้อยแล้ว';
        } elseif ($action === 'set_status') {
            $assetId = trim((string)($_POST['asset_id'] ?? ''));
            $status = (string)($_POST['status'] ?? 'active');
            if (!in_array($status, ['active', 'maintenance', 'retired'], true)) {
                throw new RuntimeException('สถานะอุปกรณ์ไม่ถูกต้อง');
            }
            $st = $pdo->prepare(
                'UPDATE public.assets SET status = :st, updated_at = NOW()
                 WHERE id = :id AND organization_id = :oid'
            );
            $st->execute([':st' => $status, ':id' => $assetId, ':oid' => $orgId]);
            $msg = 'อัปเดตสถานะอุปกรณ์เรียบร้อยแล้ว';
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

$stB = $pdo->prepare('SELECT id, name FROM public.branches WHERE organization_id = :oid ORDER BY name ASC');
$stB->execute([':oid' => $orgId]);
$branches = $stB->fetchAll(PDO::FETCH_ASSOC);

$stC = $pdo->prepare('SELECT id, name FROM public.asset_categories WHERE organization_id = :oid ORDER BY name ASC');
$stC->execute([':oid' => $orgId]);
$categories = $stC->fetchAll(PDO::FETCH_ASSOC);

$filterBranch = trim((string)($_GET['branch_id'] ?? ''));
$filterStatus = trim((string)($_GET['status'] ?? ''));
$sql = 'SELECT a.*, b.name AS branch_name, c.name AS category_name
        FROM public.assets a
        LEFT JOIN public.branches b ON b.id = a.branch_id
        LEFT JOIN public.asset_categories c ON c.id = a.category_id
        WHERE a.organization_id = :oid';
$params = [':oid' => $orgId];
if ($filterBranch !== '') { $sql .= ' AND a.branch_id = :bid'; $params[':bid'] = $filterBranch; }
if ($filterStatus !== '') { $sql .= ' AND a.status = :st'; $params[':st'] = $filterStatus; }
$sql .= ' ORDER BY a.created_at DESC';
$stA = $pdo->prepare($sql);
$stA->execute($params);
$assets = $stA->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'ทะเบียนอุปกรณ์และทรัพย์สิน';
include __DIR__ . '/includes/admin_header.php';
?>
<div class="container-fluid py-3">
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="mb-0">ทะเบียนอุปกรณ์และทรัพย์สิน</h4>
    <a href="maintenance.php" class="btn btn-outline-primary btn-sm">กลับหน้าแจ้งซ่อมบำรุง</a>
  </div>
  <?php if ($msg !== ''): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
  <?php if ($err !== ''): ?><div class="alert alert-danger"><?= htmlspecialchars($err) ?></div><?php endif; ?>

  <div class="row g-3 mb-4">
    <div class="col-md-8">
      <form method="post" class="card card-body">
        <?= hrCsrfField() ?>
        <input type="hidden" name="action" value="create_asset">
        <h6 class="mb-2">ลงทะเบียนอุปกรณ์ใหม่</h6>
        <div class="row g-2">
          <div class="col-md-4">
            <select name="branch_id" class="form-select form-select-sm" required>
              <option value="">-- เลือกสาขา --</option>
              <?php foreach ($branches as $b): ?>
                <option value="<?= htmlspecialchars((string)$b['id']) ?>"><?= htmlspecialchars((string)$b['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <select name="category_id" class="form-select form-select-sm">
              <option value="">-- หมวดหมู่ (ถ้ามี) --</option>
              <?php foreach ($categories as $c): ?>
                <option value="<?= htmlspecialchars((string)$c['id']) ?>"><?= htmlspecialchars((string)$c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <input type="text" name="asset_code" class="form-control form-control-sm" placeholder="รหัสอุปกรณ์ เช่น AC-01" required>
          </div>
          <div class="col-md-5">
            <input type="text" name="name" class="form-control form-control-sm" placeholder="ชื่ออุปกรณ์" required>
          </div>
          <div class="col-md-3">
            <input type="text" name="serial_number" class="form-control form-control-sm" placeholder="Serial No.">
          </div>
          <div class="col-md-4">
            <input type="text" name="location_text" class="form-control form-control-sm" placeholder="จุดติดตั้ง / ห้อง">
          </div>
        </div>
        <div class="mt-2"><button type="submit" class="btn btn-primary btn-sm">บันทึกอุปกรณ์</button></div>
      </form>
    </div>
    <div class="col-md-4">
      <form method="post" class="card card-body">
        <?= hrCsrfField() ?>
        <input type="hidden" name="action" value="create_category">
        <h6 class="mb-2">เพิ่มหมวดหมู่อุปกรณ์</h6>
        <div class="input-group input-group-sm">
          <input type="text" name="category_name" class="form-control" placeholder="เช่น เครื่องปรับอากาศ, ระบบไฟ" required>
          <button type="submit" class="btn btn-secondary">เพิ่ม</button>
        </div>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="table-responsive">
      <table class="table table-sm table-striped mb-0">
        <thead>
          <tr><th>รหัส</th><th>ชื่ออุปกรณ์</th><th>หมวดหมู่</th><th>สาขา</th><th>จุดติดตั้ง</th><th>สถานะ</th><th>เปลี่ยนสถานะ</th></tr>
        </thead>
        <tbody>
          <?php foreach ($assets as $a): ?>
          <tr>
            <td><?= htmlspecialchars((string)$a['asset_code']) ?></td>
            <td><?= htmlspecialchars((string)$a['name']) ?></td>
            <td><?= htmlspecialchars((string)($a['category_name'] ?? '-')) ?></td>
            <td><?= htmlspecialchars((string)($a['branch_name'] ?? '-')) ?></td>
            <td><?= htmlspecialchars((string)($a['location_text'] ?? '-')) ?></td>
            <td><?= htmlspecialchars((string)$a['status']) ?></td>
            <td>
              <form method="post" class="d-flex gap-1">
                <?= hrCsrfField() ?>
                <input type="hidden" name="action" value="set_status">
                <input type="hidden" name="asset_id" value="<?= htmlspecialchars((string)$a['id']) ?>">
                <select name="status" class="form-select form-select-sm" style="width:auto">
                  <?php foreach (['active','maintenance','retired'] as $stOpt): ?>
                    <option value="<?= $stOpt ?>" <?= $a['status'] === $stOpt ? 'selected' : '' ?>><?= $stOpt ?></option>
                  <?php endforeach; ?>
                </select>
                <button class="btn btn-outline-dark btn-sm">บันทึก</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/admin_footer.php'; ?>
