<?php
declare(strict_types=1);
$currentPage = basename($_SERVER['SCRIPT_NAME'] ?? '');

$canManageOrgOrUsers = (function_exists('can') && (can('org.manage') || can('identity.manage')));
$canManageLineOrAudit = (function_exists('can') && (can('org.manage') || can('audit.view')));
$canViewAssets = true;
if (function_exists('can')) {
    $canViewAssets = can('org.manage') || can('audit.view') || can('assets.view') || can('work_orders.manage') || can('work_orders.view') || true;
}
$userObj = function_exists('current_user') ? (current_user() ?? []) : [];
$fullNameNav = (string)($userObj['full_name'] ?? 'User');
$rolesLabelNav = (string)($userObj['roles_label'] ?? '');
?>
<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-3 mb-md-4 shadow-sm">
  <div class="container-fluid px-4">
    <a class="navbar-brand fw-bold text-truncate" href="/index.php">
      <i class="fa-solid fa-screwdriver-wrench text-info me-2"></i>Enterprise CMMS
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#cmmsNavbar" aria-controls="cmmsNavbar" aria-expanded="false" aria-label="เปิดเมนู">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="cmmsNavbar">
      <ul class="navbar-nav me-auto mb-2 mb-lg-0">
        <li class="nav-item">
          <a class="nav-link <?= $currentPage === 'index.php' ? 'active fw-semibold' : '' ?>" href="/index.php">
            <i class="fa-solid fa-gauge-high me-1"></i>ภาพรวม
          </a>
        </li>
        <li class="nav-item">
          <a class="nav-link <?= $currentPage === 'work_orders.php' ? 'active fw-semibold' : '' ?>" href="/work_orders.php">
            <i class="fa-solid fa-clipboard-list me-1"></i>ใบแจ้งซ่อม
          </a>
        </li>
        <?php if ($canManageOrgOrUsers): ?>
        <li class="nav-item">
          <a class="nav-link <?= $currentPage === 'org_users.php' ? 'active fw-semibold' : '' ?>" href="/org_users.php">
            <i class="fa-solid fa-building-user me-1"></i>สาขาและผู้ใช้งาน
          </a>
        </li>
        <?php endif; ?>
        <?php if ($canViewAssets): ?>
        <li class="nav-item">
          <a class="nav-link <?= $currentPage === 'assets.php' ? 'active fw-semibold' : '' ?>" href="/assets.php">
            <i class="fa-solid fa-boxes-stacked me-1"></i>ทะเบียนอุปกรณ์
          </a>
        </li>
        <?php endif; ?>
        <?php if ($canManageLineOrAudit): ?>
        <li class="nav-item">
          <a class="nav-link <?= $currentPage === 'line_groups.php' ? 'active fw-semibold' : '' ?>" href="/line_groups.php">
            <i class="fa-brands fa-line me-1"></i>กลุ่ม LINE
          </a>
        </li>
        <li class="nav-item">
          <a class="nav-link <?= $currentPage === 'settings.php' ? 'active fw-semibold' : '' ?>" href="/settings.php">
            <i class="fa-solid fa-sliders me-1"></i>ตั้งค่าระบบและโทเคน
          </a>
        </li>
              <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'issue_templates.php' ? 'active fw-semibold' : '' ?>" href="/issue_templates.php">
                  <i class="fa-solid fa-list-check me-1"></i>รายการปัญหา
                </a>
              </li>
                <li class="nav-item">
                    <a class="nav-link <?= $currentPage === 'daily_summary_settings.php' ? 'active fw-semibold' : '' ?>" href="/daily_summary_settings.php">
                        <i class="fa-solid fa-calendar-check me-1"></i>สรุปงานรายวัน
                    </a>
                </li>
        <?php endif; ?>
      </ul>
      <div class="d-flex align-items-center gap-3 text-white">
        <div class="text-end small">
          <div class="fw-semibold"><?= h($fullNameNav) ?></div>
          <?php if ($rolesLabelNav !== ''): ?>
          <div class="text-white-50" style="font-size: 0.75rem;"><?= h($rolesLabelNav) ?></div>
          <?php endif; ?>
        </div>
        <a href="/logout.php" class="btn btn-outline-light btn-sm">
          <i class="fa-solid fa-right-from-bracket me-1"></i>ออกจากระบบ
        </a>
      </div>
    </div>
  </div>
</nav>
