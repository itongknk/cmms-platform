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

$navItems = [
    [
        'href' => '/index.php',
        'page' => 'index.php',
        'icon' => 'fa-solid fa-gauge-high',
        'label' => 'ภาพรวม',
        'show' => true,
        'group' => 'หลัก',
    ],
    [
        'href' => '/work_orders.php',
        'page' => 'work_orders.php',
        'icon' => 'fa-solid fa-clipboard-list',
        'label' => 'ใบแจ้งซ่อม',
        'show' => true,
        'group' => 'หลัก',
    ],
    [
        'href' => '/org_users.php',
        'page' => 'org_users.php',
        'icon' => 'fa-solid fa-building-user',
        'label' => 'สาขาและผู้ใช้งาน',
        'show' => $canManageOrgOrUsers,
        'group' => 'องค์กรและทรัพยากร',
    ],
    [
        'href' => '/assets.php',
        'page' => 'assets.php',
        'icon' => 'fa-solid fa-boxes-stacked',
        'label' => 'ทะเบียนอุปกรณ์',
        'show' => $canViewAssets,
        'group' => 'องค์กรและทรัพยากร',
    ],
    [
        'href' => '/line_groups.php',
        'page' => 'line_groups.php',
        'icon' => 'fa-brands fa-line',
        'label' => 'กลุ่ม LINE',
        'show' => $canManageLineOrAudit,
        'group' => 'การแจ้งเตือนและตั้งค่า',
    ],
    [
        'href' => '/settings.php',
        'page' => 'settings.php',
        'icon' => 'fa-solid fa-sliders',
        'label' => 'ตั้งค่าระบบและโทเคน',
        'show' => $canManageLineOrAudit,
        'group' => 'การแจ้งเตือนและตั้งค่า',
    ],
    [
        'href' => '/issue_templates.php',
        'page' => 'issue_templates.php',
        'icon' => 'fa-solid fa-list-check',
        'label' => 'รายการปัญหา',
        'show' => $canManageLineOrAudit,
        'group' => 'การแจ้งเตือนและตั้งค่า',
    ],
    [
        'href' => '/daily_summary_settings.php',
        'page' => 'daily_summary_settings.php',
        'icon' => 'fa-solid fa-calendar-check',
        'label' => 'สรุปงานรายวัน',
        'show' => $canManageLineOrAudit,
        'group' => 'การแจ้งเตือนและตั้งค่า',
    ],
];
?>
<style>
  :root {
    --cmms-sidebar-w: 252px;
    --cmms-topbar-h: 54px;
  }
  body.cmms-has-sidebar {
    padding-left: var(--cmms-sidebar-w);
    padding-top: var(--cmms-topbar-h);
    transition: padding-left 0.2s ease;
  }
  body.cmms-has-sidebar.cmms-sidebar-collapsed {
    padding-left: 0;
  }
  .cmms-topbar {
    position: fixed;
    top: 0;
    right: 0;
    left: var(--cmms-sidebar-w);
    height: var(--cmms-topbar-h);
    z-index: 1030;
    transition: left 0.2s ease;
  }
  body.cmms-sidebar-collapsed .cmms-topbar {
    left: 0;
  }
  .cmms-sidebar {
    position: fixed;
    top: 0;
    left: 0;
    bottom: 0;
    width: var(--cmms-sidebar-w);
    z-index: 1040;
    overflow-y: auto;
    transition: transform 0.2s ease;
  }
  body.cmms-sidebar-collapsed .cmms-sidebar {
    transform: translateX(-100%);
  }
  .cmms-sidebar-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.45);
    z-index: 1035;
  }
  @media (max-width: 991.98px) {
    body.cmms-has-sidebar,
    body.cmms-has-sidebar.cmms-sidebar-collapsed {
      padding-left: 0;
      padding-top: var(--cmms-topbar-h);
    }
    .cmms-topbar,
    body.cmms-sidebar-collapsed .cmms-topbar {
      left: 0;
    }
    .cmms-sidebar {
      transform: translateX(-100%);
    }
    body.cmms-mobile-sidebar-open .cmms-sidebar {
      transform: translateX(0);
    }
    body.cmms-mobile-sidebar-open .cmms-sidebar-backdrop {
      display: block;
    }
  }
  .cmms-sidebar .cmms-nav-link {
    color: rgba(255, 255, 255, 0.86);
    border-radius: 0.5rem;
    padding: 0.52rem 0.75rem;
    display: flex;
    align-items: center;
    gap: 0.6rem;
    font-size: 0.92rem;
    text-decoration: none;
    white-space: nowrap;
  }
  .cmms-sidebar .cmms-nav-link:hover {
    color: #ffffff;
    background: rgba(255, 255, 255, 0.1);
  }
  .cmms-sidebar .cmms-nav-link.active {
    color: #ffffff;
    background: rgba(13, 202, 240, 0.2);
    font-weight: 600;
  }
  .cmms-sidebar .cmms-nav-label {
    display: inline-block;
    flex: 1 1 auto;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
  }
</style>

<aside class="cmms-sidebar bg-dark text-white d-flex flex-column shadow" id="cmmsSidebar" aria-label="เมนูนำทางหลัก">
  <div class="d-flex align-items-center justify-content-between px-3 border-bottom border-secondary border-opacity-25" style="min-height: var(--cmms-topbar-h);">
    <a class="fw-bold text-white text-decoration-none fs-6 m-0 text-truncate" href="/index.php">
      <i class="fa-solid fa-screwdriver-wrench text-info me-2"></i>Enterprise CMMS
    </a>
    <button type="button" class="btn btn-sm btn-outline-secondary text-white border-0" id="cmmsSidebarCloseBtn" title="ซ่อนเมนูด้านข้าง" aria-label="ซ่อนเมนูด้านข้าง">
      <i class="fa-solid fa-xmark"></i>
    </button>
  </div>

  <div class="p-2 flex-grow-1">
    <?php
    $groupedNav = [];
    foreach (($navItems ?? []) as $item) {
        if (empty($item['show'])) {
            continue;
        }
        $groupedNav[$item['group']][] = $item;
    }
    foreach ($groupedNav as $groupTitle => $items):
    ?>
      <div class="px-2 pt-2 pb-1 text-uppercase fw-semibold" style="font-size: 0.72rem; letter-spacing: 0.04em; color: rgba(255, 255, 255, 0.62);">
        <?= htmlspecialchars($groupTitle, ENT_QUOTES, 'UTF-8') ?>
      </div>
      <ul class="nav flex-column gap-1 mb-2">
        <?php foreach ($items as $item): ?>
          <?php $isActive = ($currentPage === $item['page']); ?>
          <li class="nav-item">
            <a class="cmms-nav-link <?= $isActive ? 'active' : '' ?>" href="<?= htmlspecialchars($item['href'], ENT_QUOTES, 'UTF-8') ?>">
              <i class="<?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?> fa-fw"></i>
              <span class="cmms-nav-label"><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endforeach; ?>
  </div>
</aside>

<div class="cmms-sidebar-backdrop" id="cmmsSidebarBackdrop"></div>

<header class="cmms-topbar navbar navbar-dark bg-dark border-bottom border-secondary border-opacity-25 px-3 shadow-sm">
  <div class="d-flex align-items-center gap-2">
    <button type="button" class="btn btn-outline-light btn-sm" id="cmmsSidebarToggleBtn" title="พับ/กางเมนูด้านข้าง" aria-label="พับหรือกางเมนูด้านข้าง">
      <i class="fa-solid fa-bars"></i>
    </button>
    <span class="small d-none d-md-inline" style="color: rgba(255, 255, 255, 0.72);">เมนูด้านข้างพับซ่อนได้</span>
  </div>

  <div class="d-flex align-items-center gap-2 gap-sm-3 text-white ms-auto">
    <div class="text-end small lh-sm d-none d-sm-block">
      <div class="fw-semibold"><?= h($fullNameNav) ?></div>
      <?php if ($rolesLabelNav !== ''): ?>
        <div style="font-size: 0.75rem; color: rgba(255, 255, 255, 0.7);"><?= h($rolesLabelNav) ?></div>
      <?php endif; ?>
    </div>
    <a href="/logout.php" class="btn btn-outline-light btn-sm text-nowrap">
      <i class="fa-solid fa-right-from-bracket me-1"></i><span>ออกจากระบบ</span>
    </a>
  </div>
</header>

<script>
(function () {
  var STORAGE_KEY = 'cmms_sidebar_collapsed_v1';
  var body = document.body;
  if (!body) return;
  body.classList.add('cmms-has-sidebar');

  function isDesktop() {
    return window.innerWidth >= 992;
  }

  function applySavedState() {
    var saved = false;
    try {
      saved = window.localStorage.getItem(STORAGE_KEY) === '1';
    } catch (e) {}
    if (isDesktop()) {
      body.classList.toggle('cmms-sidebar-collapsed', saved);
      body.classList.remove('cmms-mobile-sidebar-open');
    } else {
      body.classList.remove('cmms-sidebar-collapsed');
    }
  }

  function toggleSidebar() {
    if (isDesktop()) {
      var nextCollapsed = !body.classList.contains('cmms-sidebar-collapsed');
      body.classList.toggle('cmms-sidebar-collapsed', nextCollapsed);
      try {
        window.localStorage.setItem(STORAGE_KEY, nextCollapsed ? '1' : '0');
      } catch (e) {}
    } else {
      body.classList.toggle('cmms-mobile-sidebar-open');
    }
  }

  applySavedState();

  var toggleBtn = document.getElementById('cmmsSidebarToggleBtn');
  var closeBtn = document.getElementById('cmmsSidebarCloseBtn');
  var backdrop = document.getElementById('cmmsSidebarBackdrop');

  if (toggleBtn) toggleBtn.addEventListener('click', toggleSidebar);
  if (closeBtn) closeBtn.addEventListener('click', function () {
    if (isDesktop()) {
      body.classList.add('cmms-sidebar-collapsed');
      try { window.localStorage.setItem(STORAGE_KEY, '1'); } catch (e) {}
    } else {
      body.classList.remove('cmms-mobile-sidebar-open');
    }
  });
  if (backdrop) backdrop.addEventListener('click', function () {
    body.classList.remove('cmms-mobile-sidebar-open');
  });

  window.addEventListener('resize', applySavedState);
})();
</script>