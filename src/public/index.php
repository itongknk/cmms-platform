<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

require_login();

$user = current_user();
$orgId = (string) ($user['organization_id'] ?? '');
$userId = (string) ($user['id'] ?? '');
$hasAllBranches = !empty($user['has_all_branches']);
$allowedBranchIds = array_values(array_filter(array_map('strval', (array) ($user['branch_ids'] ?? []))));

$redisTestResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'test_redis') {
    verify_csrf();
    try {
        $testKey = 'cmms:health:' . $userId;
        $testVal = 'ok-' . date('His');
        $setRes = redis_command(['SETEX', $testKey, '60', $testVal]);
        if (empty($setRes['ok'])) {
            throw new RuntimeException((string) ($setRes['message'] ?? 'SETEX failed'));
        }
        $getRes = redis_command(['GET', $testKey]);
        $got = $getRes['message'] ?? $getRes['data'] ?? $getRes['result'] ?? $getRes['value'] ?? $getRes['response'] ?? null;
        if (empty($getRes['ok']) && ($got === null || $got === '')) {
            throw new RuntimeException((string) ($getRes['message'] ?? 'GET failed'));
        }
        $redisTestResult = ($got === $testVal)
            ? ['ok' => true, 'msg' => "SET/GET สำเร็จ ({$testKey} = {$got})"]
            : ['ok' => false, 'msg' => 'ค่าที่อ่านกลับมาจาก Redis ไม่ตรงกัน (' . json_encode($getRes) . ')'];
    } catch (Throwable $e) {
        $redisTestResult = ['ok' => false, 'msg' => 'Redis Error: ' . $e->getMessage()];
    }
}
/**
 * ตรวจสอบว่ามีตารางอยู่ใน schema public หรือไม่ เพื่อป้องกัน SQL error กรณีตารางยังไม่ถูกสร้าง
 */
function table_exists(PDO $pdo, string $tableName): bool
{
    $stmt = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1 FROM information_schema.tables
            WHERE table_schema = 'public' AND table_name = :t
        )"
    );
    $stmt->execute(['t' => $tableName]);
    return (bool) $stmt->fetchColumn();
}

/**
 * ตรวจสอบว่ามีคอลัมน์อยู่ในตารางหรือไม่
 */
function column_exists(PDO $pdo, string $tableName, string $columnName): bool
{
    $stmt = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1 FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name = :t AND column_name = :c
        )"
    );
    $stmt->execute(['t' => $tableName, 'c' => $columnName]);
    return (bool) $stmt->fetchColumn();
}

$pdo = db();
$pgVersion = 'PostgreSQL 16';
$pgConnected = false;

try {
    $pgVersion = (string) ($pdo->query('SELECT version()')->fetchColumn() ?: 'PostgreSQL 16');
    $pgConnected = true;
} catch (Throwable $e) {
    $pgConnected = false;
}

$redisReady = false;
$redisPing = 'Unavailable';
try {
    $pingRes = redis_command(['PING']);
    $redisReady = !empty($pingRes['ok']);
    $val = $pingRes['message'] ?? $pingRes['data'] ?? $pingRes['result'] ?? $pingRes['value'] ?? $pingRes['response'] ?? null;
    if (is_scalar($val) && (string) $val !== '') {
        $redisPing = (string) $val;
    } elseif ($redisReady) {
        $redisPing = 'PONG';
    } else {
        $redisPing = (string) ($pingRes['message'] ?? 'Connection failed');
    }
} catch (Throwable $e) {
    $redisPing = $e->getMessage();
}

// ตรวจสอบสถานะการตั้งค่า LINE
$messagingTokenSet = trim(get_setting($orgId, 'line_channel_access_token', env_val('LINE_CHANNEL_ACCESS_TOKEN', ''))) !== '';
$messagingSecretSet = trim(get_setting($orgId, 'line_channel_secret', env_val('LINE_CHANNEL_SECRET', ''))) !== '';
$lineLoginIdVal = trim(get_setting($orgId, 'line_login_channel_id', env_val('LINE_LOGIN_CHANNEL_ID', '')));
$lineLoginSecretSet = trim(get_setting($orgId, 'line_login_channel_secret', env_val('LINE_LOGIN_CHANNEL_SECRET', ''))) !== '';
$lineLoginReady = preg_match('/^\d+$/', $lineLoginIdVal) === 1 && $lineLoginSecretSet;

// นับจำนวนข้อมูลหลักตามขอบเขตสาขา
$counts = [
    'branches' => 0,
    'users' => 0,
    'roles' => 0,
    'assets' => 0,
    'vehicles' => 0,
    'work_orders' => 0,
];

try {
    if (table_exists($pdo, 'branches')) {
        if ($hasAllBranches) {
            $s = $pdo->prepare('SELECT COUNT(*) FROM branches WHERE organization_id = :org AND deleted_at IS NULL');
            $s->execute(['org' => $orgId]);
            $counts['branches'] = (int) $s->fetchColumn();
        } elseif ($allowedBranchIds) {
            $ph = [];
            $params = ['org' => $orgId];
            foreach ($allowedBranchIds as $i => $bid) {
                $k = ':b' . $i;
                $ph[] = $k;
                $params[$k] = $bid;
            }
            $s = $pdo->prepare(
                'SELECT COUNT(*) FROM branches WHERE organization_id = :org AND deleted_at IS NULL AND id IN (' . implode(',', $ph) . ')'
            );
            $s->execute($params);
            $counts['branches'] = (int) $s->fetchColumn();
        }
    }

    if (table_exists($pdo, 'users')) {
        $s = $pdo->prepare('SELECT COUNT(*) FROM users WHERE organization_id = :org AND deleted_at IS NULL');
        $s->execute(['org' => $orgId]);
        $counts['users'] = (int) $s->fetchColumn();
    }

    if (table_exists($pdo, 'roles')) {
        $s = $pdo->prepare('SELECT COUNT(*) FROM roles WHERE organization_id = :org');
        $s->execute(['org' => $orgId]);
        $counts['roles'] = (int) $s->fetchColumn();
    }

    foreach (['assets', 'vehicles', 'work_orders'] as $tbl) {
        if (table_exists($pdo, $tbl)) {
            $sql = "SELECT COUNT(*) FROM {$tbl} WHERE organization_id = :org";
            $params = ['org' => $orgId];
            if (column_exists($pdo, $tbl, 'deleted_at')) {
                $sql .= ' AND deleted_at IS NULL';
            }
            if (!$hasAllBranches && column_exists($pdo, $tbl, 'branch_id')) {
                if ($allowedBranchIds) {
                    $ph = [];
                    foreach ($allowedBranchIds as $i => $bid) {
                        $k = ':b' . $i;
                        $ph[] = $k;
                        $params[$k] = $bid;
                    }
                    $sql .= ' AND branch_id IN (' . implode(',', $ph) . ')';
                } else {
                    $sql .= ' AND 1 = 0';
                }
            }
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $counts[$tbl] = (int) $st->fetchColumn();
        }
    }
} catch (Throwable $e) {
    // คงค่าเริ่มต้นหาก schema บางส่วนยังไม่พร้อม
}

// สรุปตามสายงานช่าง (IT, Facility, Machinery, Fleet) หากมีตาราง work_orders
$domains = [
    'it' => ['label' => 'IT & POS', 'icon' => 'fa-laptop-code', 'color' => 'primary', 'count' => 0],
    'facility' => ['label' => 'Facility / อาคาร', 'icon' => 'fa-building-shield', 'color' => 'info', 'count' => 0],
    'machinery' => ['label' => 'Machinery / เครื่องจักร', 'icon' => 'fa-gears', 'color' => 'warning', 'count' => 0],
    'fleet' => ['label' => 'Fleet / ยานพาหนะ', 'icon' => 'fa-truck', 'color' => 'success', 'count' => 0],
];

$recentWorkOrders = [];
try {
    if (table_exists($pdo, 'work_orders')) {
        $domainCol = column_exists($pdo, 'work_orders', 'service_domain')
            ? 'LOWER(COALESCE(service_domain, \'facility\'))'
            : '\'facility\'';

        $sqlDomain = "SELECT {$domainCol} AS domain_key, COUNT(*) AS cnt FROM work_orders WHERE organization_id = :org";
        $paramsDomain = ['org' => $orgId];
        if (column_exists($pdo, 'work_orders', 'deleted_at')) {
            $sqlDomain .= ' AND deleted_at IS NULL';
        }
        if (!$hasAllBranches && column_exists($pdo, 'work_orders', 'branch_id')) {
            if ($allowedBranchIds) {
                $ph = [];
                foreach ($allowedBranchIds as $i => $bid) {
                    $k = ':b' . $i;
                    $ph[] = $k;
                    $paramsDomain[$k] = $bid;
                }
                $sqlDomain .= ' AND branch_id IN (' . implode(',', $ph) . ')';
            } else {
                $sqlDomain .= ' AND 1 = 0';
            }
        }
        $sqlDomain .= " GROUP BY {$domainCol}";
        $stDomain = $pdo->prepare($sqlDomain);
        $stDomain->execute($paramsDomain);
        foreach ($stDomain->fetchAll() as $row) {
            $dk = (string) ($row['domain_key'] ?? '');
            if (isset($domains[$dk])) {
                $domains[$dk]['count'] = (int) $row['cnt'];
            }
        }

        $titleExpr = column_exists($pdo, 'work_orders', 'title')
            ? 'COALESCE(w.title, w.code, \'ใบแจ้งซ่อม\')'
            : (column_exists($pdo, 'work_orders', 'code') ? 'w.code' : '\'ใบแจ้งซ่อม\'');
        $statusExpr = column_exists($pdo, 'work_orders', 'status') ? 'COALESCE(w.status, \'open\')' : '\'open\'';
        $domExpr = column_exists($pdo, 'work_orders', 'service_domain') ? 'COALESCE(w.service_domain, \'-\')' : '\'-\'';
        $createdExpr = column_exists($pdo, 'work_orders', 'created_at') ? 'w.created_at' : 'NOW()';

        $sqlRecent = "SELECT w.id, {$titleExpr} AS title, {$domExpr} AS service_domain, {$statusExpr} AS status, {$createdExpr} AS created_at
                      FROM work_orders w
                      WHERE w.organization_id = :org";
        $paramsRecent = ['org' => $orgId];
        if (column_exists($pdo, 'work_orders', 'deleted_at')) {
            $sqlRecent .= ' AND w.deleted_at IS NULL';
        }
        if (!$hasAllBranches && column_exists($pdo, 'work_orders', 'branch_id')) {
            if ($allowedBranchIds) {
                $ph = [];
                foreach ($allowedBranchIds as $i => $bid) {
                    $k = ':b' . $i;
                    $ph[] = $k;
                    $paramsRecent[$k] = $bid;
                }
                $sqlRecent .= ' AND w.branch_id IN (' . implode(',', $ph) . ')';
            } else {
                $sqlRecent .= ' AND 1 = 0';
            }
        }
        $sqlRecent .= " ORDER BY {$createdExpr} DESC LIMIT 6";
        $stRecent = $pdo->prepare($sqlRecent);
        $stRecent->execute($paramsRecent);
        $recentWorkOrders = $stRecent->fetchAll();
    }
} catch (Throwable $e) {
    $recentWorkOrders = [];
}

// ดึง Audit Logs ล่าสุด
$auditRows = [];
try {
    if (table_exists($pdo, 'audit_logs')) {
        $stAudit = $pdo->prepare(
            'SELECT a.action, a.entity_type, a.created_at,
                    COALESCE(u.username, \'system\') AS actor_name
             FROM audit_logs a
             LEFT JOIN users u ON u.id = a.actor_user_id
             WHERE a.organization_id = :org OR a.organization_id IS NULL
             ORDER BY a.created_at DESC
             LIMIT 10'
        );
        $stAudit->execute(['org' => $orgId]);
        $auditRows = $stAudit->fetchAll();
    }
} catch (Throwable $e) {
    $auditRows = [];
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ภาพรวมระบบ | Enterprise CMMS</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-light">
  <nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4 shadow-sm">
    <div class="container-fluid px-4">
      <a class="navbar-brand fw-bold" href="/index.php">
        <i class="fa-solid fa-screwdriver-wrench text-info me-2"></i>Enterprise CMMS
      </a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div class="collapse navbar-collapse" id="mainNav">
        <ul class="navbar-nav me-auto mb-2 mb-lg-0">
          <li class="nav-item">
            <a class="nav-link active fw-semibold" href="/index.php"><i class="fa-solid fa-gauge-high me-1"></i> ภาพรวม</a>
          </li>
          <?php if (can('org.manage') || can('identity.manage')): ?>
            <li class="nav-item">
              <a class="nav-link" href="/org_users.php"><i class="fa-solid fa-building-user me-1"></i> สาขาและผู้ใช้งาน</a>
            </li>
          <?php endif; ?>
          <?php if (can('audit.view') || can('org.manage')): ?>
            <li class="nav-item">
              <a class="nav-link" href="/settings.php"><i class="fa-solid fa-sliders me-1"></i> ตั้งค่าระบบและโทเคน</a>
            </li>
          <?php endif; ?>
        </ul>
        <div class="d-flex align-items-center gap-3 text-white">
          <div class="text-end small">
            <div class="fw-semibold"><?= h((string) ($user['full_name'] ?? $user['username'] ?? 'User')) ?></div>
            <div class="text-white-50" style="font-size: 0.75rem;">
              <?= h((string) ($user['roles_label'] ?? '')) ?> · <?= h((string) ($user['organization_name'] ?? '')) ?>
            </div>
          </div>
          <a href="/logout.php" class="btn btn-outline-light btn-sm">
            <i class="fa-solid fa-right-from-bracket me-1"></i> ออกจากระบบ
          </a>
        </div>
      </div>
    </div>
  </nav>

  <main class="container-fluid px-4 pb-5">
    <?php if ($redisTestResult): ?>
      <div class="alert alert-<?= $redisTestResult['ok'] ? 'success' : 'danger' ?> alert-dismissible fade show" role="alert">
        <?= h($redisTestResult['msg']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <!-- แถวที่ 1: สถานะฐานข้อมูล, Cache/Queue และ LINE Integration -->
    <div class="row g-3 mb-4">
      <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body d-flex justify-content-between align-items-start">
            <div>
              <div class="fw-bold text-dark mb-1">PostgreSQL 16 Database</div>
              <span class="badge bg-<?= $pgConnected ? 'success' : 'danger' ?> mb-2">
                <?= $pgConnected ? 'Connected' : 'Disconnected' ?>
              </span>
              <div class="small text-muted text-truncate" style="max-width: 280px;" title="<?= h($pgVersion) ?>">
                <?= h($pgVersion) ?>
              </div>
            </div>
            <i class="fa-solid fa-database fa-2x text-primary opacity-75"></i>
          </div>
        </div>
      </div>

      <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body d-flex justify-content-between align-items-start">
            <div>
              <div class="fw-bold text-dark mb-1">Redis 7 Cache / Queue</div>
              <span class="badge bg-<?= $redisReady ? 'success' : 'danger' ?> mb-1">
                <?= $redisReady ? 'Ready (' . h($redisPing) . ')' : 'Error' ?>
              </span>
              <div class="small text-muted mb-2"><?= h($redisPing) ?></div>
              <form method="post" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="test_redis">
                <button type="submit" class="btn btn-primary btn-sm">
                  <i class="fa-solid fa-bolt me-1"></i> ทดสอบ SET/GET บน Redis
                </button>
              </form>
            </div>
            <i class="fa-solid fa-layer-group fa-2x text-danger opacity-75"></i>
          </div>
        </div>
      </div>

      <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body d-flex justify-content-between align-items-start">
            <div>
              <div class="fw-bold text-dark mb-1">LINE Integration Status</div>
              <div class="small mb-1">
                Messaging API:
                <?php if ($messagingTokenSet && $messagingSecretSet): ?>
                  <span class="badge bg-success">พร้อมส่งแจ้งเตือน</span>
                <?php elseif ($messagingTokenSet): ?>
                  <span class="badge bg-warning text-dark">มี Token (เช็ก Secret เพิ่ม)</span>
                <?php else: ?>
                  <span class="badge bg-secondary">ยังไม่ได้ตั้งค่า</span>
                <?php endif; ?>
              </div>
              <div class="small mb-2">
                LINE Login:
                <?php if ($lineLoginReady): ?>
                  <span class="badge bg-success">พร้อมใช้งาน</span>
                <?php else: ?>
                  <span class="badge bg-light text-muted border">ยังไม่ครบค่า ID/Secret</span>
                <?php endif; ?>
              </div>
              <?php if (can('audit.view') || can('org.manage')): ?>
                <a href="/settings.php" class="btn btn-outline-dark btn-sm">
                  <i class="fa-solid fa-gear me-1"></i> ไปหน้าตั้งค่าโทเคน
                </a>
              <?php endif; ?>
            </div>
            <i class="fa-brands fa-line fa-2x text-success"></i>
          </div>
        </div>
      </div>
    </div>

    <!-- แถวที่ 2: การ์ดสรุปข้อมูลหลัก 6 รายการ -->
    <div class="row g-3 mb-4">
      <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1">
              <span>สาขา (Branches)</span>
              <i class="fa-solid fa-store text-primary"></i>
            </div>
            <div class="fs-3 fw-bold"><?= (int) $counts['branches'] ?></div>
          </div>
        </div>
      </div>

      <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1">
              <span>ผู้ใช้งาน (Users)</span>
              <i class="fa-solid fa-users text-info"></i>
            </div>
            <div class="fs-3 fw-bold"><?= (int) $counts['users'] ?></div>
          </div>
        </div>
      </div>

      <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1">
              <span>บทบาท (Roles)</span>
              <i class="fa-solid fa-user-shield text-secondary"></i>
            </div>
            <div class="fs-3 fw-bold"><?= (int) $counts['roles'] ?></div>
          </div>
        </div>
      </div>

      <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1">
              <span>ทรัพย์สิน/เครื่องจักร</span>
              <i class="fa-solid fa-gear text-warning"></i>
            </div>
            <div class="fs-3 fw-bold"><?= (int) $counts['assets'] ?></div>
          </div>
        </div>
      </div>

      <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1">
              <span>ยานพาหนะ (Vehicles)</span>
              <i class="fa-solid fa-truck text-success"></i>
            </div>
            <div class="fs-3 fw-bold"><?= (int) $counts['vehicles'] ?></div>
          </div>
        </div>
      </div>

      <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1">
              <span>ใบแจ้งซ่อม (Work Orders)</span>
              <i class="fa-solid fa-clipboard-list text-danger"></i>
            </div>
            <div class="fs-3 fw-bold"><?= (int) $counts['work_orders'] ?></div>
          </div>
        </div>
      </div>
    </div>

    <!-- แถวที่ 3: สัดส่วนงานตาม 4 สายงานช่าง -->
    <div class="row g-3 mb-4">
      <?php foreach ($domains as $dKey => $dInfo): ?>
        <div class="col-6 col-lg-3">
          <div class="card border-0 shadow-sm h-100">
            <div class="card-body d-flex justify-content-between align-items-center">
              <div>
                <div class="small text-muted"><?= h($dInfo['label']) ?></div>
                <div class="fs-4 fw-bold"><?= (int) $dInfo['count'] ?> <span class="fs-6 fw-normal text-muted">งาน</span></div>
              </div>
              <span class="rounded-3 bg-<?= h($dInfo['color']) ?> bg-opacity-10 text-<?= h($dInfo['color']) ?> p-3">
                <i class="fa-solid <?= h($dInfo['icon']) ?> fa-lg"></i>
              </span>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <!-- แถวที่ 4: ใบแจ้งซ่อมล่าสุด และ ประวัติการใช้งานล่าสุด (Audit Logs) -->
    <div class="row g-4">
      <div class="col-lg-5">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-header bg-white fw-bold py-3">
            <i class="fa-solid fa-wrench me-1 text-primary"></i> ใบแจ้งซ่อมล่าสุด (Recent Work Orders)
          </div>
          <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th>รายการ</th>
                  <th>สายงาน</th>
                  <th>สถานะ</th>
                </tr>
              </thead>
              <tbody>
                <?php
// --- RECENT_WO_FIX_START ---
if (empty($recentWorkOrders) && isset($pdo) && ($pdo instanceof PDO)) {
    try {
        $sqlRecentFixed = 'SELECT id, wo_number, title, COALESCE(service_domain::text, ''general'') AS service_domain, COALESCE(status::text, ''submitted'') AS status, created_at FROM work_orders WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 6';
        $stRecentFixed = $pdo->query($sqlRecentFixed);
        if ($stRecentFixed) {
            $recentWorkOrders = $stRecentFixed->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
    }
}
// --- RECENT_WO_FIX_END ---
?>
<?php if (!$recentWorkOrders): ?>
                  <tr>
                    <td colspan="3" class="text-center text-muted py-4 small">ยังไม่มีรายการใบแจ้งซ่อมในระบบ</td>
                  </tr>
                <?php else: ?>
                  <?php // --- RECENT_WO_FALLBACK_START ---
if (empty($recentWorkOrders) && isset($pdo) && ($pdo instanceof PDO)) {
    try {
        $stRecent = $pdo->query("SELECT id, wo_number, title, COALESCE(service_domain::text, 'general') AS service_domain, COALESCE(status::text, 'submitted') AS status, created_at FROM work_orders WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 5");
        if ($stRecent) { $recentWorkOrders = $stRecent->fetchAll(PDO::FETCH_ASSOC); }
    } catch (Throwable $e) { /* keep empty */ }
}
// --- RECENT_WO_FALLBACK_END ---
foreach ($recentWorkOrders as $wo): ?>
                    <tr>
                      <td class="small fw-semibold"><?= h((string) $wo['title']) ?></td>
                      <td><span class="badge bg-secondary-subtle text-dark"><?= h(strtoupper((string) $wo['service_domain'])) ?></span></td>
                      <td><span class="badge bg-primary"><?= h((string) $wo['status']) ?></span></td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <div class="col-lg-7">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-header bg-white fw-bold py-3">
            <i class="fa-solid fa-clock-rotate-left me-1 text-secondary"></i> ประวัติการใช้งานล่าสุด (Audit Logs)
          </div>
          <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th>Action</th>
                  <th>Entity</th>
                  <th>Actor</th>
                  <th>Timestamp</th>
                </tr>
              </thead>
              <tbody>
                <?php if (!$auditRows): ?>
                  <tr>
                    <td colspan="4" class="text-center text-muted py-4 small">ยังไม่มีบันทึก Audit Logs</td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($auditRows as $log): ?>
                    <tr>
                      <td class="text-danger fw-semibold small"><?= h((string) $log['action']) ?></td>
                      <td class="small"><?= h((string) $log['entity_type']) ?></td>
                      <td class="small"><?= h((string) $log['actor_name']) ?></td>
                      <td class="small text-muted"><?= h((string) $log['created_at']) ?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </main>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>