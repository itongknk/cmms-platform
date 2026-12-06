<?php
declare(strict_types=1);
$currentPage = basename($_SERVER['SCRIPT_NAME'] ?? '');
?>
<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4 shadow-sm">
  <div class="container-fluid px-4">
    <a class="navbar-brand fw-bold" href="/index.php">
      <i class="fa-solid fa-screwdriver-wrench text-info me-2"></i>Enterprise CMMS
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#cmmsNavbar">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="cmmsNavbar">
      <ul class="navbar-nav me-auto mb-2 mb-lg-0">
        <li class="nav-item">
          <a class="nav-link <?= $currentPage === 'index.php' ? 'active fw-semibold' : '' ?>" href="/index.php">
            <i class="fa-solid fa-gauge-high me-1"></i> ภาพรวม
          </a>
        </li>
        <?php if (can('org.manage') || can('identity.manage')): ?>
          <li class="nav-item">
            <a class="nav-link <?= $currentPage === 'org_users.php' ? 'active fw-semibold' : '' ?>" href="/org_users.php">
              <i class="fa-solid fa-building-user me-1"></i> สาขาและผู้ใช้งาน
            </a>
          </li>
<!-- NAV_ASSETS_LINK_START -->
<li class="nav-item">
  <a class="nav-link <?= ($currentPage ?? '') === 'assets.php' ? 'active fw-semibold' : '' ?>" href="/assets.php">ทะเบียนอุปกรณ์</a>
</li>
<!-- NAV_ASSETS_LINK_END -->
        <?php endif; ?>
        <?php if (can('audit.view') || can('org.manage')): ?>
          <li class="nav-item">
            <a class="nav-link <?= $currentPage === 'settings.php' ? 'active fw-semibold' : '' ?>" href="/settings.php">
              <i class="fa-solid fa-sliders me-1"></i> ตั้งค่าระบบและโทเคน
            </a>
          </li>
        <?php endif; ?>
      </ul>
      <div class="d-flex align-items-center gap-3 text-white">
        <div class="text-end small">
          <div class="fw-semibold"><?= h((string) (current_user()['full_name'] ?? 'User')) ?></div>
          <div class="text-white-50" style="font-size: 0.75rem;"><?= h((string) (current_user()['roles_label'] ?? '')) ?></div>
        </div>
        <a href="/logout.php" class="btn btn-outline-light btn-sm">
          <i class="fa-solid fa-right-from-bracket me-1"></i> ออกจากระบบ
        </a>
      </div>
    </div>
  </div>
</nav>