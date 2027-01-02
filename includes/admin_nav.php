<?php
declare(strict_types=1);
$navRole = hrNormalizeRole((string)($user['role'] ?? $actor['role'] ?? $_SESSION['role_code'] ?? 'employee'));
$curPage = basename((string)($_SERVER['PHP_SELF'] ?? ''));
?>


<div class="d-none d-lg-flex align-items-center justify-content-between gap-2 px-3 py-2 bg-dark text-white border-bottom border-secondary" id="hrTopToggleBar"><button type="button" class="btn btn-outline-light btn-sm text-nowrap" id="hrSidebarToggleBtn" onclick="hrToggleSidebar()">☰ ซ่อน/แสดงเมนู</button><span class="small text-secondary text-truncate">HR &amp; Time System</span></div>
<style>
@media (min-width: 992px) {
    body { padding-left: 250px !important; }
    @media (min-width: 992px) {
  #hrSidebar { position: fixed; top: 0; left: 0; bottom: 0; width: 250px; z-index: 1030; overflow-y: auto; }
  body.hr-sidebar-collapsed #hrSidebar { display: none !important; }
  body.hr-sidebar-collapsed main, body.hr-sidebar-collapsed .content-area { margin-left: 0 !important; }
}
}
#hrSidebar .nav-link { color: #cbd5e1; border-radius: 8px; padding: 9px 14px; margin-bottom: 4px; font-size: 0.9rem; }
#hrSidebar .nav-link:hover { background: rgba(255,255,255,0.08); color: #fff; }
#hrSidebar .nav-link.active { background: #0d6efd; color: #fff; font-weight: 600; }
</style>

<div class="d-lg-none bg-dark text-white px-3 py-2 mb-3 d-flex justify-content-between align-items-center rounded-3 shadow-sm">
    <span class="fw-bold">HR & Time System</span>
    <button class="btn btn-outline-light btn-sm" type="button" data-bs-toggle="offcanvas" data-bs-target="#hrSidebar">☰ เมนูระบบ</button>
</div>

<div class="offcanvas-lg offcanvas-start bg-dark text-white p-3 shadow" tabindex="-1" id="hrSidebar">
    <div class="offcanvas-header border-bottom border-secondary pb-2 mb-3 d-lg-none">
        <h5 class="offcanvas-title fw-bold">HR & Time System</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" data-bs-target="#hrSidebar"></button>
    </div>
    <div class="d-none d-lg-block border-bottom border-secondary pb-3 mb-3">
        <div class="fw-bold fs-6 text-white">HR & Time System</div>
        <small class="text-secondary">สิทธิ์: <?= e($navRole) ?></small>
    </div>

    <?php
$navShowShiftSwap = false;
$navShowMaintenance = false;
$navOrgId = (string)($orgId ?? ($_SESSION['organization_id'] ?? ''));
if (($pdo ?? null) instanceof PDO && $navOrgId !== '' && function_exists('hrIsOrgModuleEnabled')) {
    $navShowShiftSwap = hrIsOrgModuleEnabled($pdo, $navOrgId, 'shift_swap');
    $navShowMaintenance = hrIsOrgModuleEnabled($pdo, $navOrgId, 'maintenance');
}
?>
    <ul class="nav flex-column mb-auto">
        <li class="nav-item"><a class="nav-link <?= $curPage==='dashboard.php'?'active':'' ?>" href="dashboard.php">📊 แดชบอร์ด & อนุมัติลา</a></li>
        <?php if (in_array($navRole, ['super_admin', 'executive', 'org_admin', 'hr'], true)): ?>
            <li class="nav-item"><a class="nav-link <?= $curPage==='org_settings.php'?'active':'' ?>" href="org_settings.php">📍 สาขา GPS / แผนก / กะ</a></li>
            <li class="nav-item"><a class="nav-link <?= $curPage==='edit_employee.php'?'active':'' ?>" href="/admin/?tab=emp-manage-panel">👥 จัดการพนักงาน & โควต้า</a></li>
            <li class="nav-item"><a class="nav-link <?= $curPage==='invites.php'?'active':'' ?>" href="invites.php">🔗 ลิงก์เชิญพนักงาน</a></li>
            <li class="nav-item"><a class="nav-link <?= $curPage==='bulk_schedule_rules.php'?'active':'' ?>" href="bulk_schedule_rules.php">🗓️ ตารางกะแบบกลุ่ม</a></li>
            <li class="nav-item"><a class="nav-link <?= $curPage==='shift_roster.php'?'active':'' ?>" href="shift_roster.php">📋 ตารางเวร / อัปโหลด CSV</a></li>
        <?php endif; ?>
        <li class="nav-item"><a class="nav-link <?= $curPage==='report.php'?'active':'' ?>" href="report.php">📋 รายงานลงเวลา</a></li>
        <?php if (in_array($navRole, ['super_admin', 'executive', 'org_admin', 'hr'], true)): ?>
            <li class="nav-item"><a class="nav-link <?= $curPage==='export_reports.php'?'active':'' ?>" href="export_reports.php">📥 ส่งออก Excel / Drive</a></li>
        <?php endif; ?>
        <?php if ($navRole === 'super_admin'): ?>
            <li class="nav-item mt-2 pt-2 border-top border-secondary">
                <a class="nav-link text-warning <?= $curPage==='manage_organizations.php'?'active':'' ?>" href="manage_organizations.php">🏢 จัดการองค์กร (Super Admin)</a>
                <a class="nav-link" href="/admin/">จัดการแบบแท็บ (Admin)</a>
            </li>
            <li class="nav-item"><a class="nav-link <?= $curPage==='approve_onboarding.php'?'active':'' ?>" href="manage_organizations.php">📝 อนุมัติเปิดองค์กรใหม่</a></li>
        <?php endif; ?>
        <?php if ($navShowShiftSwap): ?>
            <li class="nav-item"><a class="nav-link <?= $curPage==='shift_swap.php'?'active':'' ?>" href="shift_swap.php">🔄 คำขอสลับกะ</a></li>
        <?php endif; ?>
        <?php if ($navShowMaintenance): ?>
            <li class="nav-item"><a class="nav-link <?= $curPage==='maintenance.php'?'active':'' ?>" href="maintenance.php">🛠️ แจ้งซ่อม</a></li>
            <li class="nav-item"><a class="nav-link <?= $curPage==='assets.php'?'active':'' ?>" href="assets.php">📦 ทะเบียนทรัพย์สิน</a></li>
        <?php endif; ?>
        
    </ul>

    <div class="mt-4 pt-3 border-top border-secondary d-grid gap-2">
        <a href="../user/timeclock.php" class="btn btn-success btn-sm fw-bold">🕒 ลงเวลาของฉัน</a>
        <a href="../user/leave_request.php" class="btn btn-outline-light btn-sm">📝 ยื่นใบลาออนไลน์</a>
    </div>
</div>

<style id="hrDesktopNavFix">
@media (min-width: 992px) {
  #hrTopToggleBar {
    position: fixed;
    top: 0;
    left: 250px;
    right: 0;
    height: 48px;
    z-index: 1035;
  }
  #hrSidebar {
    position: fixed !important;
    top: 0;
    left: 0;
    bottom: 0;
    width: 250px !important;
    z-index: 1030;
    overflow-y: auto;
  }
  body {
    padding-top: 48px;
  }
  body > .container,
  body > .container-fluid,
  body > main,
  body .main-content,
  body .content-wrapper {
    margin-left: 250px;
  }
  body.hr-sidebar-collapsed #hrSidebar {
    display: none !important;
  }
  body.hr-sidebar-collapsed #hrTopToggleBar {
    left: 0;
  }
  body.hr-sidebar-collapsed > .container,
  body.hr-sidebar-collapsed > .container-fluid,
  body.hr-sidebar-collapsed > main,
  body.hr-sidebar-collapsed .main-content,
  body.hr-sidebar-collapsed .content-wrapper {
    margin-left: 0 !important;
  }
}
</style>

<script>
(function () {
  function getDrawer() {
    return document.getElementById('hrSidebar');
  }

  function toggleFallback(drawer) {
    const isOpen = drawer.classList.contains('show');
    drawer.classList.toggle('show', !isOpen);
    drawer.style.visibility = !isOpen ? 'visible' : '';
    drawer.style.transform = !isOpen ? 'none' : '';
    let backdrop = document.getElementById('hrNavBackdrop');
    if (!isOpen) {
      if (!backdrop) {
        backdrop = document.createElement('div');
        backdrop.id = 'hrNavBackdrop';
        backdrop.className = 'offcanvas-backdrop fade show';
        backdrop.style.zIndex = '1040';
        backdrop.addEventListener('click', function () { toggleFallback(drawer); });
        document.body.appendChild(backdrop);
      }
      drawer.style.zIndex = '1045';
    } else if (backdrop) {
      backdrop.remove();
      drawer.style.zIndex = '';
    }
  }

  window.hrToggleSidebar = function () {
    const drawer = getDrawer();
    if (!drawer) return;
    if (window.innerWidth >= 992) {
      const collapsed = localStorage.getItem('hr_sidebar_collapsed') === '1' ? '0' : '1';
      localStorage.setItem('hr_sidebar_collapsed', collapsed);
      document.body.classList.toggle('hr-sidebar-collapsed', collapsed === '1');
      return;
    }
    if (window.bootstrap && window.bootstrap.Offcanvas) {
      window.bootstrap.Offcanvas.getOrCreateInstance(drawer).toggle();
    } else {
      toggleFallback(drawer);
    }
  };

  document.addEventListener('DOMContentLoaded', function () {
    if (window.innerWidth >= 992 && localStorage.getItem('hr_sidebar_collapsed') === '1') {
      document.body.classList.add('hr-sidebar-collapsed');
    }
    const btn = document.querySelector('[data-bs-toggle="offcanvas"][data-bs-target="#hrSidebar"]');
    const drawer = getDrawer();
    if (!btn || !drawer) return;
    btn.addEventListener('click', function (e) {
      if (window.bootstrap && window.bootstrap.Offcanvas) return;
      e.preventDefault();
      toggleFallback(drawer);
    });
  });
})();
</script>
