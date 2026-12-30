<?php
declare(strict_types=1);
?>
</main>

<footer class="footer mt-auto py-3 bg-white border-top text-center text-muted">
    <div class="container">
        <small>&copy; <?= (int)date('Y') ?> HR System. All rights reserved.</small>
    </div>
</footer>

<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" crossorigin="anonymous"></script>
<script src="<?= htmlspecialchars(getUrl('assets/js/main.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

</body>
</html>

<script>
(function () {
  if (window.hrSidebarFallbackBound) return;
  window.hrSidebarFallbackBound = true;
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-bs-toggle="offcanvas"][data-bs-target="#hrSidebar"], [data-bs-dismiss="offcanvas"][data-bs-target="#hrSidebar"]');
    var el = document.getElementById('hrSidebar');
    if (!el) return;
    if (window.bootstrap && window.bootstrap.Offcanvas) return;
    if (!btn) return;
    ev.preventDefault();
    var isOpen = el.classList.contains('show');
    el.classList.toggle('show', !isOpen);
    el.style.visibility = !isOpen ? 'visible' : 'hidden';
  });
})();
</script>
