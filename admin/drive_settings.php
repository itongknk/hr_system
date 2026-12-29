<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/drive_service.php';

$actor = hrRequireRole($pdo, ['super_admin', 'org_admin']);
$orgId = hrResolveTargetOrgId($actor, $_GET['organization_id'] ?? $_POST['organization_id'] ?? null);

$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        $authMode   = trim((string)($_POST['auth_mode'] ?? 'service_account'));
        $email      = trim((string)($_POST['account_email'] ?? ''));
        $rootFolder = trim((string)($_POST['root_folder_id'] ?? ''));
        $isEnabled  = isset($_POST['is_enabled']);
        $credsRaw   = trim((string)($_POST['credentials_json'] ?? ''));

        $existing = hrGetDriveConnection($pdo, $orgId);
        $credsEnc = $existing['credentials_enc'] ?? '';
        if ($credsRaw !== '') {
            $credsEnc = hrEncryptDriveCredentials($credsRaw);
        }

        hrSaveOrgDriveConnection($pdo, $orgId, [
            'auth_mode'        => $authMode,
            'account_email'    => $email,
            'root_folder_id'   => $rootFolder,
            'credentials_enc'  => $credsEnc,
            'folder_map_json'  => $existing['folder_map_json'] ?? '{}',
            'is_enabled'       => $isEnabled,
        ], (string)$actor['id']);
        $msg = 'บันทึกการเชื่อมต่อ Google Drive เรียบร้อยแล้ว';
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

$conn = hrGetDriveConnection($pdo, $orgId);
$jobsStmt = $pdo->prepare(
    'SELECT id, report_type, file_name, status, drive_file_id, file_sha256, completed_at
     FROM drive_export_jobs WHERE organization_id = :org_id ORDER BY created_at DESC LIMIT 15'
);
$jobsStmt->execute([':org_id' => $orgId]);
$jobs = $jobsStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <title>ตั้งค่า Google Drive</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light py-4">
<div class="container" style="max-width: 960px;">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h4 class="mb-0">ตั้งค่า Google Drive (<?= htmlspecialchars($orgId, ENT_QUOTES, 'UTF-8') ?>)</h4>
        <a href="dashboard.php" class="btn btn-outline-secondary btn-sm">กลับ Dashboard</a>
    </div>
    <?php if ($msg !== ''): ?><div class="alert alert-success"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($err !== ''): ?><div class="alert alert-danger"><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

    <form method="POST" class="card p-4 mb-4">
        <?= csrf_field() ?>
        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label">Auth Mode</label>
                <input type="text" name="auth_mode" class="form-control" value="<?= htmlspecialchars((string)($conn['auth_mode'] ?? 'service_account'), ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label">Account Email</label>
                <input type="email" name="account_email" class="form-control" value="<?= htmlspecialchars((string)($conn['account_email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label">Root Folder ID</label>
                <input type="text" name="root_folder_id" class="form-control" value="<?= htmlspecialchars((string)($conn['root_folder_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="col-12">
                <label class="form-label">Credentials JSON (เว้นว่างหากคงค่าเดิม)</label>
                <textarea name="credentials_json" rows="3" class="form-control" placeholder="ไม่แสดงค่า credentials เดิมบนหน้าจอ"></textarea>
            </div>
            <div class="col-12 form-check ms-2">
                <input type="checkbox" class="form-check-input" id="is_enabled" name="is_enabled" <?= !empty($conn['is_enabled']) ? 'checked' : '' ?>>
                <label class="form-check-label" for="is_enabled">เปิดใช้งานการเชื่อมต่อ Drive</label>
            </div>
        </div>
        <div class="mt-3"><button class="btn btn-primary">บันทึกการตั้งค่า</button></div>
    </form>

    <div class="card p-3">
        <h6>ประวัติคิวส่งออก (แยก Staged ออกจาก Drive จริง)</h6>
        <table class="table table-sm mb-0">
            <thead><tr><th>ไฟล์</th><th>สถานะ</th><th>Drive ID</th><th>SHA-256</th></tr></thead>
            <tbody>
            <?php foreach ($jobs as $j):
                $fid = (string)($j['drive_file_id'] ?? '');
                $isStaged = str_starts_with($fid, 'local_staged_');
            ?>
                <tr>
                    <td><?= htmlspecialchars((string)$j['file_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><span class="badge <?= $isStaged ? 'bg-warning text-dark' : 'bg-success' ?>"><?= $isStaged ? 'Staged (ยังไม่ขึ้น Drive)' : htmlspecialchars((string)$j['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td><code><?= htmlspecialchars($fid, ENT_QUOTES, 'UTF-8') ?></code></td>
                    <td><small><?= htmlspecialchars(substr((string)$j['file_sha256'], 0, 16), ENT_QUOTES, 'UTF-8') ?>...</small></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
</body>
</html>