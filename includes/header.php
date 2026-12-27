<?php
declare(strict_types=1);

require_once __DIR__ . '/auth_check.php';

$currentUser = getCurrentUser($pdo);
$displayName = (string)($currentUser['full_name'] ?? $currentUser['name'] ?? $currentUser['username'] ?? 'User');
$displayRole = strtoupper((string)($currentUser['role'] ?? 'EMPLOYEE'));
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
    <title>ระบบบริหารจัดการทรัพยากรบุคคล (HR System)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet" crossorigin="anonymous">
    <link href="<?= htmlspecialchars(getUrl('assets/css/style.css'), ENT_QUOTES, 'UTF-8') ?>" rel="stylesheet">
</head>
<body class="bg-light d-flex flex-column min-vh-100">

<?php if ($currentUser): ?>
<nav class="navbar navbar-expand-lg navbar-dark bg-primary shadow-sm mb-4">
    <div class="container">
        <a class="navbar-brand fw-bold" href="<?= htmlspecialchars(getUrl(), ENT_QUOTES, 'UTF-8') ?>">
            <i class="fa-solid fa-users-gear me-2"></i>HR System
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-controls="navbarNav" aria-expanded="false" aria-label="สลับเมนู">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="navbarNav">
            <ul class="navbar-nav me-auto">
                <li class="nav-item">
                    <a class="nav-link" href="<?= htmlspecialchars(getUrl('user/profile.php'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-user me-1"></i> ข้อมูลส่วนตัว
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= htmlspecialchars(getUrl('user/leave_request.php'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-calendar-plus me-1"></i> ยื่นใบลา
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= htmlspecialchars(getUrl('user/timeclock.php'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-clock me-1"></i> ลงเวลาทำงาน
                    </a>
                </li>

                <?php if (hasRole(['admin', 'hr', 'manager'], $currentUser)): ?>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="adminDropdown" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="fa-solid fa-user-shield me-1"></i> ส่วนผู้ดูแล
                        </a>
                        <ul class="dropdown-menu" aria-labelledby="adminDropdown">
                            <li><a class="dropdown-item" href="<?= htmlspecialchars(getUrl('admin/index.php'), ENT_QUOTES, 'UTF-8') ?>">แผงควบคุมผู้ดูแล</a></li>
                            <li><a class="dropdown-item" href="<?= htmlspecialchars(getUrl('admin/approve_leave.php'), ENT_QUOTES, 'UTF-8') ?>">อนุมัติใบลา</a></li>
                            <?php if (hasRole(['admin', 'hr'], $currentUser)): ?>
                                <li><a class="dropdown-item" href="<?= htmlspecialchars(getUrl('admin/edit_employee.php'), ENT_QUOTES, 'UTF-8') ?>">จัดการข้อมูลพนักงาน</a></li>
                                <li><a class="dropdown-item" href="<?= htmlspecialchars(getUrl('admin/report.php'), ENT_QUOTES, 'UTF-8') ?>">ออกรายงาน</a></li>
                            <?php endif; ?>
                        </ul>
                    </li>
                <?php endif; ?>
            </ul>

            <div class="d-flex align-items-center text-white">
                <span class="me-3">
                    <i class="fa-solid fa-circle-user me-1"></i>
                    <?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') ?>
                    <span class="badge bg-light text-dark ms-1"><?= htmlspecialchars($displayRole, ENT_QUOTES, 'UTF-8') ?></span>
                </span>
                <a href="<?= htmlspecialchars(getUrl('logout.php'), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline-light btn-sm">
                    <i class="fa-solid fa-right-from-bracket"></i> ออกจากระบบ
                </a>
            </div>
        </div>
    </div>
</nav>
<?php endif; ?>

<main class="container my-4 flex-grow-1">
