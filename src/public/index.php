<?php

declare(strict_types=1);


require_once __DIR__ . '/includes/bootstrap.php';
if (!function_exists('cmms_idx_table_exists')) {
    function cmms_idx_table_exists(PDO $pdo, string $tableName): bool
    {
        $stmt = $pdo->prepare(
            "SELECT EXISTS (
                SELECT 1 FROM information_schema.tables
                WHERE table_schema = 'public' AND table_name = :t
            )"
        );
        $stmt->execute(['t' => $tableName]);
        return filter_var($stmt->fetchColumn(), FILTER_VALIDATE_BOOLEAN);
    }
}

if (!function_exists('cmms_idx_column_exists')) {
    function cmms_idx_column_exists(PDO $pdo, string $tableName, string $columnName): bool
    {
        $stmt = $pdo->prepare(
            "SELECT EXISTS (
                SELECT 1 FROM information_schema.columns
                WHERE table_schema = 'public' AND table_name = :t AND column_name = :c
            )"
        );
        $stmt->execute(['t' => $tableName, 'c' => $columnName]);
        return filter_var($stmt->fetchColumn(), FILTER_VALIDATE_BOOLEAN);
    }
}

require_login();

$user = current_user();
$execRoleCodes = ['executive', 'executive_auditor', 'exec', 'director', 'ceo', 'gm', 'general_manager', 'vp', 'central_maint_mgr', 'regional_manager', 'branch_manager', 'department_head'];
$userRoleTokens = [];
foreach (['role', 'role_code', 'role_slug', 'position_code', 'user_type'] as $rk) {
    if (!empty($user[$rk]) && is_scalar($user[$rk])) {
        $userRoleTokens[] = strtolower(trim((string) $user[$rk]));
    }
}
foreach (['roles', 'role_codes', 'user_roles'] as $rListKey) {
    if (!empty($user[$rListKey]) && is_array($user[$rListKey])) {
        foreach ($user[$rListKey] as $item) {
            if (is_scalar($item)) {
                $userRoleTokens[] = strtolower(trim((string) $item));
            } elseif (is_array($item)) {
                foreach (['code', 'slug', 'name', 'role_code'] as $subK) {
                    if (!empty($item[$subK]) && is_scalar($item[$subK])) {
                        $userRoleTokens[] = strtolower(trim((string) $item[$subK]));
                    }
                }
            }
        }
    }
}
if (empty($userRoleTokens) && isset($user['id']) && $user['id'] !== '') {
    try {
        $dbRole = function_exists('db') ? db() : ($pdo ?? null);
        if ($dbRole instanceof PDO) {
            $stRole = $dbRole->prepare("
                SELECT LOWER(TRIM(r.code))
                FROM user_roles ur
                JOIN roles r ON r.id = ur.role_id
                WHERE ur.user_id::text = :uid
            ");
            $stRole->execute(['uid' => (string) $user['id']]);
            foreach ($stRole->fetchAll(PDO::FETCH_COLUMN) ?: [] as $rc) {
                if (is_string($rc) && $rc !== '') {
                    $userRoleTokens[] = $rc;
                }
            }
        }
    } catch (Throwable $roleErr) {
        // คงค่าเดิมหากคิวรีบทบาทไม่สำเร็จ
    }
}
$hasExecRole = count(array_intersect($userRoleTokens, $execRoleCodes)) > 0;
$isExecutiveView = $hasExecRole && !(function_exists('can') && can('org.manage'));
$roleAudienceMode = $isExecutiveView ? 'executive' : 'it_admin';
$execSummary = [
    'total_wo'       => 0,
    'pending_wo'     => 0,
    'in_progress_wo' => 0,
    'done_wo'        => 0,
    'urgent_wo'      => 0,
    'by_domain'      => [],
    'by_branch'      => [],
];
$orgId = (string) ($user['organization_id'] ?? '');
$userId = (string) ($user['id'] ?? '');
$hasAllBranches = !empty($user['has_all_branches']);
$allowedBranchIds = array_values(array_filter(array_map('strval', (array) ($user['branch_ids'] ?? []))));

$statusLabels = [
    'submitted'   => 'รอดำเนินการ',
    'assigned'    => 'มอบหมายช่างแล้ว',
    'in_progress' => 'กำลังซ่อม',
    'on_hold'     => 'รออะไหล่/พักงาน',
    'completed'   => 'ซ่อมเสร็จแล้ว',
    'closed'      => 'ปิดงานแล้ว',
    'cancelled'   => 'ยกเลิก',
];

$redisTestResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'test_redis') {
    if (!function_exists('can') || (!can('org.manage') && !can('settings.manage') && !can('audit.view'))) {
        $redisTestResult = ['ok' => false, 'msg' => 'ไม่มีสิทธิ์ทดสอบระบบแคช'];
    } else {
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
}


$pdo = db();
if ($isExecutiveView && isset($pdo) && $pdo instanceof PDO) {
    try {
        $execOrgId = (string) ($orgId ?? ($user['organization_id'] ?? ''));
        if ($execOrgId !== '') {
            $sqlExec = "
                SELECT
                    COUNT(*) AS total_wo,
                    COUNT(*) FILTER (WHERE LOWER(COALESCE(status, '')) IN ('submitted', 'assigned', 'on_hold')) AS pending_wo,
                    COUNT(*) FILTER (WHERE LOWER(COALESCE(status, '')) = 'in_progress') AS in_progress_wo,
                    COUNT(*) FILTER (WHERE LOWER(COALESCE(status, '')) IN ('completed', 'closed')) AS done_wo,
                    COUNT(*) FILTER (WHERE LOWER(COALESCE(priority, '')) IN ('high', 'critical') AND LOWER(COALESCE(status, '')) NOT IN ('completed', 'closed', 'cancelled')) AS urgent_wo
                FROM work_orders
                WHERE organization_id::text = :org AND deleted_at IS NULL
            ";
            $stExec = $pdo->prepare($sqlExec);
            $stExec->execute(['org' => $execOrgId]);
            $agg = $stExec->fetch(PDO::FETCH_ASSOC);
            if (is_array($agg)) {
                $execSummary['total_wo']       = (int) ($agg['total_wo'] ?? 0);
                $execSummary['pending_wo']     = (int) ($agg['pending_wo'] ?? 0);
                $execSummary['in_progress_wo'] = (int) ($agg['in_progress_wo'] ?? 0);
                $execSummary['done_wo']        = (int) ($agg['done_wo'] ?? 0);
                $execSummary['urgent_wo']      = (int) ($agg['urgent_wo'] ?? 0);
            }

            $stDom = $pdo->prepare("
                SELECT COALESCE(NULLIF(LOWER(TRIM(service_domain)), ''), 'other') AS dom,
                       COUNT(*) FILTER (WHERE LOWER(COALESCE(status, '')) NOT IN ('completed', 'closed', 'cancelled')) AS open_cnt,
                       COUNT(*) AS all_cnt
                FROM work_orders
                WHERE organization_id::text = :org AND deleted_at IS NULL
                GROUP BY dom
                ORDER BY open_cnt DESC, all_cnt DESC
            ");
            $stDom->execute(['org' => $execOrgId]);
            $execSummary['by_domain'] = $stDom->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $stBr = $pdo->prepare("
                SELECT COALESCE(b.code || ' - ' || b.name, b.name, wo.branch_id::text, 'ไม่ระบุสาขา') AS branch_label,
                       COUNT(*) FILTER (WHERE LOWER(COALESCE(wo.status, '')) NOT IN ('completed', 'closed', 'cancelled')) AS open_cnt,
                       COUNT(*) AS all_cnt
                FROM work_orders wo
                LEFT JOIN branches b ON b.id = wo.branch_id
                WHERE wo.organization_id::text = :org AND wo.deleted_at IS NULL
                GROUP BY branch_label
                ORDER BY open_cnt DESC, all_cnt DESC
                LIMIT 6
            ");
            $stBr->execute(['org' => $execOrgId]);
            $execSummary['by_branch'] = $stBr->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
    } catch (Throwable $execErr) {
        // คงค่าเริ่มต้นหาก schema บางส่วนยังไม่พร้อม
    }
}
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

$messagingTokenSet = trim(get_setting($orgId, 'line_channel_access_token', env_val('LINE_CHANNEL_ACCESS_TOKEN', ''))) !== '';
$messagingSecretSet = trim(get_setting($orgId, 'line_channel_secret', env_val('LINE_CHANNEL_SECRET', ''))) !== '';
$lineLoginIdVal = trim(get_setting($orgId, 'line_login_channel_id', env_val('LINE_LOGIN_CHANNEL_ID', '')));
$lineLoginSecretSet = trim(get_setting($orgId, 'line_login_channel_secret', env_val('LINE_LOGIN_CHANNEL_SECRET', ''))) !== '';
$lineLoginReady = preg_match('/^\d+$/', $lineLoginIdVal) === 1 && $lineLoginSecretSet;


function cmms_owner_filter_sql(PDO $pdo, string $table, string $alias, string $userId, array &$params, string $prefix = 'u'): string {
    if ($userId === '') {
        return ' AND 1 = 0';
    }
    $colPrefix = $alias !== '' ? $alias . '.' : '';
    $conds = [];
    $idx = 0;
    foreach (['requester_user_id', 'requester_id', 'created_by_user_id', 'created_by', 'user_id'] as $col) {
        if (cmms_idx_column_exists($pdo, $table, $col)) {
            $paramKey = ':' . $prefix . '_' . $idx;
            $conds[] = $colPrefix . $col . '::text = ' . $paramKey;
            $params[$paramKey] = $userId;
            $idx++;
        }
    }
    return $conds ? (' AND (' . implode(' OR ', $conds) . ')') : ' AND 1 = 0';
}

/* IDX_DATE_FILTER_START */
$idxPeriodType = strtolower(trim((string) ($_GET['period_type'] ?? 'all')));
if (!in_array($idxPeriodType, ['all', 'month', 'day', 'range'], true)) {
    $idxPeriodType = 'all';
}
$idxMonthVal = trim((string) ($_GET['month'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-\d{2}$/', $idxMonthVal)) {
    $idxMonthVal = date('Y-m');
}
$idxDayVal = trim((string) ($_GET['day'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $idxDayVal)) {
    $idxDayVal = date('Y-m-d');
}
$idxDateFrom = trim((string) ($_GET['date_from'] ?? date('Y-m-01')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $idxDateFrom)) {
    $idxDateFrom = date('Y-m-01');
}
$idxDateTo = trim((string) ($_GET['date_to'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $idxDateTo)) {
    $idxDateTo = date('Y-m-d');
}
if ($idxDateFrom > $idxDateTo) {
    [$idxDateFrom, $idxDateTo] = [$idxDateTo, $idxDateFrom];
}
$idxRangeStart = null;
$idxRangeEndExcl = null;
$idxPeriodLabel = 'ทั้งหมด';
if ($idxPeriodType === 'month') {
    $dtM = DateTimeImmutable::createFromFormat('!Y-m', $idxMonthVal);
    if ($dtM !== false) {
        $idxRangeStart = $dtM->format('Y-m-01 00:00:00');
        $idxRangeEndExcl = $dtM->modify('+1 month')->format('Y-m-01 00:00:00');
        $idxPeriodLabel = 'เดือน ' . $idxMonthVal;
    }
} elseif ($idxPeriodType === 'day') {
    $dtD = DateTimeImmutable::createFromFormat('!Y-m-d', $idxDayVal);
    if ($dtD !== false) {
        $idxRangeStart = $dtD->format('Y-m-d 00:00:00');
        $idxRangeEndExcl = $dtD->modify('+1 day')->format('Y-m-d 00:00:00');
        $idxPeriodLabel = 'วันที่ ' . $idxDayVal;
    }
} elseif ($idxPeriodType === 'range') {
    $dtF = DateTimeImmutable::createFromFormat('!Y-m-d', $idxDateFrom);
    $dtT = DateTimeImmutable::createFromFormat('!Y-m-d', $idxDateTo);
    if ($dtF !== false && $dtT !== false) {
        $idxRangeStart = $dtF->format('Y-m-d 00:00:00');
        $idxRangeEndExcl = $dtT->modify('+1 day')->format('Y-m-d 00:00:00');
        $idxPeriodLabel = 'ช่วง ' . $idxDateFrom . ' ถึง ' . $idxDateTo;
    }
}
$idxBuildDateSql = static function (string $colExpr, array &$params, string $prefix) use ($idxRangeStart, $idxRangeEndExcl): string {
    if ($idxRangeStart === null || $idxRangeEndExcl === null) {
        return '';
    }
    $kStart = ':' . $prefix . '_d_start';
    $kEnd = ':' . $prefix . '_d_end';
    $params[$kStart] = $idxRangeStart;
    $params[$kEnd] = $idxRangeEndExcl;
    return " AND {$colExpr} >= {$kStart} AND {$colExpr} < {$kEnd}";
};
/* IDX_DATE_FILTER_END */

$counts = [
            'branches'    => 0,
            'users'       => 0,
            'roles'       => 0,
            'assets'      => 0,
            'vehicles'    => 0,
            'work_orders' => 0,
        ];
        try {
            $effOrgId = $orgId !== '' ? $orgId : (string) ($user['organization_id'] ?? '');
            $isAdminScope = $hasAllBranches
                || (function_exists('can') && (can('org.manage') || can('work_orders.view_all') || can('branches.view')));

            foreach (['branches', 'users', 'roles', 'assets', 'vehicles', 'work_orders'] as $tbl) {
                if (!cmms_idx_table_exists($pdo, $tbl)) {
                    $counts[$tbl] = 0;
                    continue;
                }
                $sql = "SELECT COUNT(*) FROM {$tbl} WHERE 1=1";
                $params = [];
                if ($effOrgId !== '' && cmms_idx_column_exists($pdo, $tbl, 'organization_id')) {
                    $sql .= " AND organization_id = :org";
                    $params[':org'] = $effOrgId;
                }
                if (cmms_idx_column_exists($pdo, $tbl, 'deleted_at')) {
                    $sql .= " AND deleted_at IS NULL";
                }
                if (!$isAdminScope && cmms_idx_column_exists($pdo, $tbl, 'branch_id')) {
                    if (!empty($allowedBranchIds)) {
                        $ph = [];
                        foreach ($allowedBranchIds as $idxBr => $bid) {
                            $kBr = ":br_{$tbl}_{$idxBr}";
                            $ph[] = $kBr;
                            $params[$kBr] = $bid;
                        }
                        if ($tbl === 'work_orders' && cmms_idx_column_exists($pdo, 'work_orders', 'requester_user_id')) {
                            $sql .= " AND (branch_id IN (" . implode(',', $ph) . ") OR requester_user_id = :uid_owner_{$tbl})";
                            $params[":uid_owner_{$tbl}"] = (string) ($userId ?? '');
                        } else {
                            $sql .= " AND branch_id IN (" . implode(',', $ph) . ")";
                        }
                    } elseif ($tbl === 'work_orders' && cmms_idx_column_exists($pdo, 'work_orders', 'requester_user_id')) {
                        $sql .= " AND requester_user_id = :uid_owner_{$tbl}";
                        $params[":uid_owner_{$tbl}"] = (string) ($userId ?? '');
                    } else {
                        $sql .= " AND 1=0";
                    }
                }
                if ($tbl === 'work_orders' && cmms_idx_column_exists($pdo, 'work_orders', 'created_at')) {
    $sql .= $idxBuildDateSql('created_at', $params, 'cnt_wo');
}
$st = $pdo->prepare($sql);
                $st->execute($params);
                $counts[$tbl] = (int) $st->fetchColumn();
            }
        } catch (Throwable $e) {
            // คงค่าเริ่มต้นหาก schema บางส่วนยังไม่พร้อม
        }
$domains = [
    'it' => ['label' => 'IT & POS', 'icon' => 'fa-laptop-code', 'color' => 'primary', 'count' => 0],
    'facility' => ['label' => 'Facility / อาคาร', 'icon' => 'fa-building-shield', 'color' => 'info', 'count' => 0],
    'machinery' => ['label' => 'Machinery / เครื่องจักร', 'icon' => 'fa-gears', 'color' => 'warning', 'count' => 0],
    'fleet' => ['label' => 'Fleet / ยานพาหนะ', 'icon' => 'fa-truck', 'color' => 'success', 'count' => 0],
];

$recentWorkOrders = [];
try {
    if (cmms_idx_table_exists($pdo, 'work_orders')) {
        $domainCol = cmms_idx_column_exists($pdo, 'work_orders', 'service_domain')
            ? "LOWER(COALESCE(service_domain::text, 'facility'))"
            : "'facility'";

        $sqlDomain = "SELECT {$domainCol} AS domain_key, COUNT(*) AS cnt FROM work_orders WHERE organization_id = :org";
        $paramsDomain = ['org' => $orgId];
        if (cmms_idx_column_exists($pdo, 'work_orders', 'deleted_at')) {
            $sqlDomain .= ' AND deleted_at IS NULL';
        }
        if (!$isAdminScope && cmms_idx_column_exists($pdo, 'work_orders', 'branch_id')) {
            if ($allowedBranchIds) {
                $ph = [];
                foreach ($allowedBranchIds as $i => $bid) {
                    $k = ':b' . $i;
                    $ph[] = $k;
                    $paramsDomain[$k] = $bid;
                }
                $sqlDomain .= ' AND branch_id IN (' . implode(',', $ph) . ')';
            } else {
                $sqlDomain .= cmms_owner_filter_sql($pdo, 'work_orders', '', (string) ($userId ?? ''), $paramsDomain, 'own_dom');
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

        $titleExpr = cmms_idx_column_exists($pdo, 'work_orders', 'title')
            ? "COALESCE(w.title, w.wo_number, 'ใบแจ้งซ่อม')"
            : (cmms_idx_column_exists($pdo, 'work_orders', 'wo_number') ? 'w.wo_number' : "'ใบแจ้งซ่อม'");
        $woNumExpr = cmms_idx_column_exists($pdo, 'work_orders', 'wo_number') ? "COALESCE(w.wo_number, '')" : "''";
        $statusExpr = cmms_idx_column_exists($pdo, 'work_orders', 'status') ? "COALESCE(w.status::text, 'submitted')" : "'submitted'";
        $domExpr = cmms_idx_column_exists($pdo, 'work_orders', 'service_domain') ? "LOWER(COALESCE(w.service_domain::text, 'facility'))" : "'facility'";
        $createdExpr = cmms_idx_column_exists($pdo, 'work_orders', 'created_at') ? 'w.created_at' : 'NOW()';

        $sqlRecent = "SELECT w.id, {$woNumExpr} AS wo_number, {$titleExpr} AS title, {$domExpr} AS service_domain, {$statusExpr} AS status, {$createdExpr} AS created_at
                      FROM work_orders w
                      WHERE w.organization_id = :org";
        $paramsRecent = ['org' => $orgId];
        if (cmms_idx_column_exists($pdo, 'work_orders', 'deleted_at')) {
            $sqlRecent .= ' AND w.deleted_at IS NULL';
        }
        if (!$isAdminScope && cmms_idx_column_exists($pdo, 'work_orders', 'branch_id')) {
            if ($allowedBranchIds) {
                $ph = [];
                foreach ($allowedBranchIds as $i => $bid) {
                    $k = ':b' . $i;
                    $ph[] = $k;
                    $paramsRecent[$k] = $bid;
                }
                $sqlRecent .= ' AND (w.branch_id IN (' . implode(',', $ph) . ') OR w.requester_user_id = :uid_owner)'; $paramsRecent[':uid_owner'] = (string) ($userId ?? '');
        // รวมใบแจ้งซ่อมที่ผู้ใช้ปัจจุบันเป็นผู้สร้างด้วย
            } else {
                $sqlRecent .= cmms_owner_filter_sql($pdo, 'work_orders', 'w', (string) ($userId ?? ''), $paramsRecent, 'own_rec');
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

$auditRows = [];
try {
    if (cmms_idx_table_exists($pdo, 'audit_logs')) {
        $stAudit = $pdo->prepare(
            "SELECT a.action, a.entity_type, a.created_at,
                    COALESCE(u.username, 'system') AS actor_name
             FROM audit_logs a
             LEFT JOIN users u ON u.id = a.actor_user_id
             WHERE a.organization_id = :org
             ORDER BY a.created_at DESC
             LIMIT 10"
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
  <style>
    body { overflow-x: hidden; }
    .card, .card-body { min-width: 0; }
  /* EXEC_VIEW_CSS_START */
    .exec-hero-card {
      background: linear-gradient(135deg, #0f172a 0%, #1e293b 60%, #1d4ed8 100%);
      color: #fff;
      border-radius: 14px;
    }
    .exec-kpi-card {
      border: 0;
      border-radius: 12px;
      box-shadow: 0 2px 10px rgba(15, 23, 42, 0.06);
    }
    body.exec-audience-mode .ops-only-section {
      display: none !important;
    }
/* EXEC_VIEW_CSS_END */
  </style>
</head>
<body class="bg-light <?= !empty($isExecutiveView) ? 'exec-audience-mode' : '' ?>">
  <?php require __DIR__ . '/includes/nav.php'; ?>
<main class="container-fluid px-3 px-md-4 pb-5">
<!-- EXEC_VIEW_UI_START -->
<?php if (!empty($isExecutiveView)): ?>
<?php
  $execTotal = max(1, (int) ($execSummary['total_wo'] ?? 0));
  $execCloseRate = (int) round((((int) ($execSummary['done_wo'] ?? 0)) / $execTotal) * 100);
  $execDomainLabels = [
      'it'        => 'IT (ไอที/POS/ระบบ)',
      'facility'  => 'Facility (อาคาร/แอร์/ไฟฟ้า)',
      'machinery' => 'Machinery (เครื่องจักร)',
      'fleet'     => 'Fleet (ยานพาหนะ)',
      'other'     => 'อื่นๆ',
  ];
?>
<div class="container-fluid px-3 px-md-4 pt-3 mb-3">
  <div class="exec-hero-card p-4 shadow-sm mb-3">
    <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3">
      <div>
        <span class="badge bg-warning text-dark mb-2"><i class="fa-solid fa-briefcase me-1"></i>มุมมองผู้บริหาร (Executive Overview)</span>
        <h4 class="fw-bold mb-1">ภาพรวมสถานะงานซ่อมบำรุงองค์กร</h4>
        <div class="small text-white-50">สรุปงานค้างซ่อม งานเร่งด่วน อัตราปิดงาน และภาระงานแยกตามสายงานและสาขา</div>
      </div>
      <div class="d-flex flex-wrap gap-2">
        <a href="/work_orders.php" class="btn btn-warning btn-sm fw-semibold text-dark">
          <i class="fa-solid fa-clipboard-list me-1"></i> ดูรายการใบแจ้งซ่อม
        </a>
        <?php if (file_exists(__DIR__ . '/calendar.php')): ?>
          <a href="/calendar.php" class="btn btn-outline-light btn-sm">
            <i class="fa-regular fa-calendar-days me-1"></i> ปฏิทินงาน
          </a>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="row g-3 mb-3">
    <div class="col-6 col-lg-3">
      <div class="card exec-kpi-card h-100 border-start border-4 border-warning">
        <div class="card-body">
          <div class="small text-muted">รอซ่อม / ค้างดำเนินการ</div>
          <div class="fs-3 fw-bold text-dark mt-1"><?= (int) ($execSummary['pending_wo'] ?? 0) ?></div>
          <div class="small text-muted">รวมรอรับเรื่อง/มอบหมาย/รออะไหล่</div>
        </div>
      </div>
    </div>
    <div class="col-6 col-lg-3">
      <div class="card exec-kpi-card h-100 border-start border-4 border-primary">
        <div class="card-body">
          <div class="small text-muted">กำลังดำเนินการซ่อม</div>
          <div class="fs-3 fw-bold text-primary mt-1"><?= (int) ($execSummary['in_progress_wo'] ?? 0) ?></div>
          <div class="small text-muted">ทีมช่างกำลังแก้ไขหน้างาน</div>
        </div>
      </div>
    </div>
    <div class="col-6 col-lg-3">
      <div class="card exec-kpi-card h-100 border-start border-4 border-danger">
        <div class="card-body">
          <div class="small text-muted">งานเร่งด่วนค้างอยู่ (High/Critical)</div>
          <div class="fs-3 fw-bold text-danger mt-1"><?= (int) ($execSummary['urgent_wo'] ?? 0) ?></div>
          <div class="small text-muted">ควรติดตามลำดับความสำคัญ</div>
        </div>
      </div>
    </div>
    <div class="col-6 col-lg-3">
      <div class="card exec-kpi-card h-100 border-start border-4 border-success">
        <div class="card-body">
          <div class="small text-muted">อัตราปิดงานสำเร็จ</div>
          <div class="fs-3 fw-bold text-success mt-1"><?= $execCloseRate ?>%</div>
          <div class="small text-muted">เสร็จ/ปิดแล้ว <?= (int) ($execSummary['done_wo'] ?? 0) ?> / <?= (int) ($execSummary['total_wo'] ?? 0) ?> งาน</div>
        </div>
      </div>
    </div>
  </div>

  <div class="row g-3">
    <div class="col-12 col-lg-6">
      <div class="card exec-kpi-card h-100">
        <div class="card-header bg-white fw-bold py-3">
          <i class="fa-solid fa-layer-group text-primary me-1"></i> ภาพรวมสายงานซ่อมบำรุง (ดูรายละเอียดที่ใบแจ้งซ่อม)
        </div>
        <div class="card-body">
          <?php if (empty($execSummary['by_domain'])): ?>
            <div class="text-muted small">ยังไม่มีข้อมูลสรุปตามสายงาน</div>
          <?php else: ?>
            <?php foreach ($execSummary['by_domain'] as $dRow): ?>
              <?php
                $dKey = (string) ($dRow['dom'] ?? 'other');
                $dLabel = $execDomainLabels[$dKey] ?? strtoupper($dKey);
                $dOpen = (int) ($dRow['open_cnt'] ?? 0);
                $dAll = max(1, (int) ($dRow['all_cnt'] ?? 0));
                $dPct = (int) round(($dOpen / $dAll) * 100);
              ?>
              <div class="mb-2">
                <div class="d-flex justify-content-between small mb-1">
                  <span class="fw-semibold"><?= h($dLabel) ?></span>
                  <span>ค้าง <strong><?= $dOpen ?></strong> / ทั้งหมด <?= (int) ($dRow['all_cnt'] ?? 0) ?></span>
                </div>
                <div class="progress" style="height: 6px;">
                  <div class="progress-bar bg-warning" style="width: <?= $dPct ?>%"></div>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="col-12 col-lg-6">
      <div class="card exec-kpi-card h-100">
        <div class="card-header bg-white fw-bold py-3">
          <i class="fa-solid fa-store text-success me-1"></i> สาขาที่มีงานค้างสูงสุด
        </div>
        <div class="card-body">
          <?php if (empty($execSummary['by_branch'])): ?>
            <div class="text-muted small">ยังไม่มีข้อมูลสรุปตามสาขา</div>
          <?php else: ?>
            <ul class="list-group list-group-flush">
              <?php foreach ($execSummary['by_branch'] as $bRow): ?>
                <li class="list-group-item px-0 d-flex justify-content-between align-items-center">
                  <span class="small fw-semibold text-break"><?= h((string) ($bRow['branch_label'] ?? '-')) ?></span>
                  <span class="badge bg-warning-subtle text-dark border">
                    ค้าง <?= (int) ($bRow['open_cnt'] ?? 0) ?> / <?= (int) ($bRow['all_cnt'] ?? 0) ?>
                  </span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>
<!-- INDEX_EXEC_DONUT_START -->
<?php if (!empty($isExecutiveView)): ?>
<?php
    $idxHasAll = isset($hasAllBranches) ? (bool) $hasAllBranches : !empty($user['has_all_branches']);
    $idxAllowedBranches = isset($allowedBranchIds) && is_array($allowedBranchIds)
        ? array_values(array_filter(array_map('strval', $allowedBranchIds), static fn($v) => $v !== ''))
        : array_values(array_filter(array_map('strval', (array) ($user['branch_ids'] ?? [])), static fn($v) => $v !== ''));

    $idxStatusCounts = [
        'submitted'   => 0,
        'assigned'    => 0,
        'in_progress' => 0,
        'on_hold'     => 0,
        'completed'   => 0,
        'closed'      => 0,
        'cancelled'   => 0,
    ];
    $idxWoTotal = 0;

    if (isset($pdo) && $pdo instanceof PDO) {
        try {
            $canQueryScope = $idxHasAll || count($idxAllowedBranches) > 0;
            $idxOrgId = (string) ($orgId ?? ($user['organization_id'] ?? ''));
            if ($canQueryScope) {
                $sql = "SELECT LOWER(TRIM(COALESCE(status, 'submitted'))) AS st, COUNT(*) AS cnt FROM work_orders WHERE deleted_at IS NULL";
                $params = [];
                if ($idxOrgId !== '') {
                    $sql .= " AND organization_id::text = ?";
                    $params[] = $idxOrgId;
                }
                if (!$idxHasAll) {
                    $placeholders = implode(',', array_fill(0, count($idxAllowedBranches), '?'));
                    $sql .= " AND COALESCE(branch_id::text, '') IN ($placeholders)";
                    foreach ($idxAllowedBranches as $bId) {
                        $params[] = $bId;
                    }
                }
                $sql .= " GROUP BY st";

                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $stRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($stRows as $r) {
                    $k = (string) ($r['st'] ?? '');
                    $c = (int) ($r['cnt'] ?? 0);
                    if (array_key_exists($k, $idxStatusCounts)) {
                        $idxStatusCounts[$k] += $c;
                    }
                    $idxWoTotal += $c;
                }
            }
        } catch (Throwable $e) {
            // คงค่าเริ่มต้นเป็น 0 อย่างปลอดภัยหากคิวรีไม่สำเร็จ
        }
    }

    $idxActiveCount = $idxStatusCounts['submitted'] + $idxStatusCounts['assigned'] + $idxStatusCounts['in_progress'] + $idxStatusCounts['on_hold'];
    $idxDoneCount = $idxStatusCounts['completed'] + $idxStatusCounts['closed'];
    $idxSegments = [
        ['key' => 'submitted',   'label' => 'รอรับเรื่อง',     'count' => $idxStatusCounts['submitted'],   'color' => '#f59e0b'],
        ['key' => 'assigned',    'label' => 'มอบหมายแล้ว',    'count' => $idxStatusCounts['assigned'],    'color' => '#3b82f6'],
        ['key' => 'in_progress', 'label' => 'กำลังดำเนินการ', 'count' => $idxStatusCounts['in_progress'], 'color' => '#0ea5e9'],
        ['key' => 'on_hold',     'label' => 'รออะไหล่/พักงาน', 'count' => $idxStatusCounts['on_hold'],     'color' => '#64748b'],
        ['key' => 'completed',   'label' => 'เสร็จสิ้น',      'count' => $idxStatusCounts['completed'],   'color' => '#10b981'],
        ['key' => 'closed',      'label' => 'ปิดงาน',         'count' => $idxStatusCounts['closed'],      'color' => '#059669'],
        ['key' => 'cancelled',   'label' => 'ยกเลิก',         'count' => $idxStatusCounts['cancelled'],   'color' => '#ef4444'],
    ];
    $idxSegSum = array_sum(array_column($idxSegments, 'count'));
    $idxDenom = $idxSegSum > 0 ? $idxSegSum : 1;
    $idxRadius = 40;
    $idxCirc = 2 * M_PI * $idxRadius;
    $idxOffset = 0.0;
?>
<div class="card border-0 shadow-sm rounded-3 mb-3" id="execIndexDonutCard">
    <div class="card-body p-3">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <div>
                <div class="fw-bold small text-dark"><i class="fa-solid fa-chart-pie me-1 text-primary"></i>สัดส่วนใบแจ้งซ่อม</div>
                <div class="text-muted" style="font-size:0.75rem;">
                    <?= $idxHasAll ? 'ขอบเขต: ทุกสาขาที่เข้าถึงได้' : 'ขอบเขต: ' . count($idxAllowedBranches) . ' สาขาที่ได้รับสิทธิ์' ?>
                </div>
            </div>
            <a href="/work_orders.php" class="btn btn-sm btn-outline-primary">เปิดใบแจ้งซ่อม</a>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-3">
            <div class="position-relative d-inline-flex align-items-center justify-content-center" style="width:96px;height:96px;flex:0 0 96px;">
                <svg width="96" height="96" viewBox="0 0 100 100" aria-label="กราฟโดนัทสัดส่วนใบแจ้งซ่อม">
                    <circle cx="50" cy="50" r="<?= $idxRadius ?>" fill="none" stroke="#e2e8f0" stroke-width="12"></circle>
                    <?php if ($idxSegSum > 0): ?>
                        <?php foreach ($idxSegments as $seg): ?>
                            <?php if ($seg['count'] <= 0) continue; ?>
                            <?php $segLen = ($seg['count'] / $idxDenom) * $idxCirc; ?>
                            <circle
                                cx="50"
                                cy="50"
                                r="<?= $idxRadius ?>"
                                fill="none"
                                stroke="<?= h($seg['color']) ?>"
                                stroke-width="12"
                                stroke-dasharray="<?= number_format($segLen, 2, '.', '') ?> <?= number_format($idxCirc, 2, '.', '') ?>"
                                stroke-dashoffset="<?= number_format(-$idxOffset, 2, '.', '') ?>"
                                transform="rotate(-90 50 50)"></circle>
                            <?php $idxOffset += $segLen; ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </svg>
                <div class="position-absolute text-center lh-1">
                    <div class="fw-bold small text-dark"><?= number_format($idxWoTotal) ?></div>
                    <div class="text-muted" style="font-size:0.65rem;">ใบงาน</div>
                </div>
            </div>

            <div class="flex-grow-1">
                <div class="d-flex flex-wrap gap-1 mb-2">
                    <?php foreach ($idxSegments as $seg): ?>
                        <?php if ($seg['count'] <= 0 && in_array($seg['key'], ['cancelled', 'on_hold'], true)) continue; ?>
                        <a href="/work_orders.php?status=<?= urlencode($seg['key']) ?>" class="badge rounded-pill text-decoration-none bg-light text-dark border d-inline-flex align-items-center gap-1">
                            <span style="width:7px;height:7px;border-radius:50%;background:<?= h($seg['color']) ?>;display:inline-block;"></span>
                            <span><?= h($seg['label']) ?></span>
                            <strong><?= (int) $seg['count'] ?></strong>
                        </a>
                    <?php endforeach; ?>
                </div>
                <div class="small text-muted">
                    ค้าง/กำลังทำ: <strong class="text-warning-emphasis"><?= number_format($idxActiveCount) ?></strong>
                    &middot; เสร็จ/ปิดงาน: <strong class="text-success"><?= number_format($idxDoneCount) ?></strong>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>
<!-- INDEX_EXEC_DONUT_END -->
<?php endif; ?>
<!-- EXEC_VIEW_UI_END -->

    <?php if ($redisTestResult): ?>
      <div class="alert alert-<?= $redisTestResult['ok'] ? 'success' : 'danger' ?> alert-dismissible fade show" role="alert">
        <div class="text-break"><?= h($redisTestResult['msg']) ?></div>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <?php if (function_exists('can') && (can('org.manage') || can('settings.manage') || can('audit.view'))): ?>
<div class="row g-3 mb-3 mb-md-4 ops-only-section">
      <div class="col-12 col-md-4">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body d-flex justify-content-between align-items-start gap-2">
            <div class="min-w-0">
              <div class="fw-bold text-dark mb-1">PostgreSQL 16 Database</div>
              <span class="badge bg-<?= $pgConnected ? 'success' : 'danger' ?> mb-2">
                <?= $pgConnected ? 'Connected' : 'Disconnected' ?>
              </span>
              <div class="small text-muted text-truncate" title="<?= h($pgVersion) ?>">
                <?= h($pgVersion) ?>
              </div>
            </div>
            <i class="fa-solid fa-database fa-2x text-primary opacity-75 flex-shrink-0"></i>
          </div>
        </div>
      </div>

      <div class="col-12 col-md-4">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body d-flex justify-content-between align-items-start gap-2">
            <div class="min-w-0">
              <div class="fw-bold text-dark mb-1">Redis 7 Cache / Queue</div>
              <span class="badge bg-<?= $redisReady ? 'success' : 'danger' ?> mb-1">
                <?= $redisReady ? 'Ready (' . h($redisPing) . ')' : 'Error' ?>
              </span>
              <div class="small text-muted mb-2 text-break"><?= h($redisPing) ?></div>
              <form method="post" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="test_redis">
                <button type="submit" class="btn btn-primary btn-sm">
                  <i class="fa-solid fa-bolt me-1"></i> ทดสอบ SET/GET บน Redis
                </button>
              </form>
            </div>
            <i class="fa-solid fa-layer-group fa-2x text-danger opacity-75 flex-shrink-0"></i>
          </div>
        </div>
<?php endif; ?>
      </div>

      <div class="col-12 col-md-4">
        <div class="card border-0 shadow-sm h-100">
          <?php if (function_exists('can') && (can('org.manage') || can('settings.manage') || can('audit.view'))): ?>
<div class="card-body d-flex justify-content-between align-items-start gap-2">
            <div class="min-w-0">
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
            <i class="fa-brands fa-line fa-2x text-success flex-shrink-0"></i>
          </div>
        </div>
<?php endif; ?>
      </div>
    </div>

    <div class="row g-2 g-md-3 mb-3 mb-md-4 ops-only-section">
<!-- IDX_FILTER_BAR_START -->
<div class="col-12 mb-2">
  <form method="get" class="card border-0 shadow-sm">
    <div class="card-body py-2 px-3 d-flex flex-wrap align-items-end gap-2">
      <div>
        <label class="form-label small text-muted mb-1">รูปแบบช่วงเวลา</label>
        <select name="period_type" id="idxPeriodType" class="form-select form-select-sm" onchange="idxTogglePeriodInputs()">
          <option value="all"<?= $idxPeriodType === 'all' ? ' selected' : '' ?>>ทั้งหมด</option>
          <option value="day"<?= $idxPeriodType === 'day' ? ' selected' : '' ?>>รายวัน</option>
          <option value="month"<?= $idxPeriodType === 'month' ? ' selected' : '' ?>>รายเดือน</option>
          <option value="range"<?= $idxPeriodType === 'range' ? ' selected' : '' ?>>ช่วงวันที่</option>
        </select>
      </div>
      <div id="idxWrapDay" style="display:<?= $idxPeriodType === 'day' ? '' : 'none' ?>">
        <label class="form-label small text-muted mb-1">เลือกวัน</label>
        <input type="date" name="day" class="form-control form-control-sm" value="<?= h($idxDayVal) ?>">
      </div>
      <div id="idxWrapMonth" style="display:<?= $idxPeriodType === 'month' ? '' : 'none' ?>">
        <label class="form-label small text-muted mb-1">เลือกเดือน</label>
        <input type="month" name="month" class="form-control form-control-sm" value="<?= h($idxMonthVal) ?>">
      </div>
      <div id="idxWrapRangeFrom" style="display:<?= $idxPeriodType === 'range' ? '' : 'none' ?>">
        <label class="form-label small text-muted mb-1">ตั้งแต่วันที่</label>
        <input type="date" name="date_from" class="form-control form-control-sm" value="<?= h($idxDateFrom) ?>">
      </div>
      <div id="idxWrapRangeTo" style="display:<?= $idxPeriodType === 'range' ? '' : 'none' ?>">
        <label class="form-label small text-muted mb-1">ถึงวันที่</label>
        <input type="date" name="date_to" class="form-control form-control-sm" value="<?= h($idxDateTo) ?>">
      </div>
      <div class="d-flex align-items-center gap-2">
        <button type="submit" class="btn btn-sm btn-primary"><i class="fa-solid fa-filter me-1"></i>กรองข้อมูล</button>
        <a href="index.php" class="btn btn-sm btn-outline-secondary">ล้างตัวกรอง</a>
        <span class="badge bg-light text-dark border">ช่วงที่เลือก: <?= h($idxPeriodLabel) ?></span>
      </div>
    </div>
  </form>
</div>
<script>
function idxTogglePeriodInputs() {
  var t = document.getElementById('idxPeriodType');
  var v = t ? t.value : 'all';
  var d = document.getElementById('idxWrapDay');
  var m = document.getElementById('idxWrapMonth');
  var rf = document.getElementById('idxWrapRangeFrom');
  var rt = document.getElementById('idxWrapRangeTo');
  if (d) d.style.display = (v === 'day') ? '' : 'none';
  if (m) m.style.display = (v === 'month') ? '' : 'none';
  if (rf) rf.style.display = (v === 'range') ? '' : 'none';
  if (rt) rt.style.display = (v === 'range') ? '' : 'none';
}
</script>
<!-- IDX_FILTER_BAR_END -->
      <?php if (function_exists('can') && (can('org.manage') || can('branches.view') || can('audit.view'))): ?>
<div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1 gap-1">
              <span class="text-truncate">สาขา (Branches)</span>
              <i class="fa-solid fa-store text-primary flex-shrink-0"></i>
            </div>
            <div class="fs-4 fw-bold"><?= (int) $counts['branches'] ?></div>
          </div>
        </div>
<?php endif; ?>
      </div>

      <?php if (function_exists('can') && (can('org.manage') || can('users.view') || can('audit.view'))): ?>
<div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1 gap-1">
              <span class="text-truncate">ผู้ใช้งาน (Users)</span>
              <i class="fa-solid fa-users text-info flex-shrink-0"></i>
            </div>
            <div class="fs-4 fw-bold"><?= (int) $counts['users'] ?></div>
          </div>
        </div>
<?php endif; ?>
      </div>

      <?php if (function_exists('can') && (can('org.manage') || can('users.view') || can('audit.view'))): ?>
<div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1 gap-1">
              <span class="text-truncate">บทบาท (Roles)</span>
              <i class="fa-solid fa-user-shield text-secondary flex-shrink-0"></i>
            </div>
            <div class="fs-4 fw-bold"><?= (int) $counts['roles'] ?></div>
          </div>
        </div>
<?php endif; ?>
      </div>

      <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1 gap-1">
              <span class="text-truncate">ทรัพย์สิน/เครื่อง</span>
              <i class="fa-solid fa-gear text-warning flex-shrink-0"></i>
            </div>
            <div class="fs-4 fw-bold"><?= (int) $counts['assets'] ?></div>
          </div>
        </div>
      </div>

      <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1 gap-1">
              <span class="text-truncate">ยานพาหนะ</span>
              <i class="fa-solid fa-truck text-success flex-shrink-0"></i>
            </div>
            <div class="fs-4 fw-bold"><?= (int) $counts['vehicles'] ?></div>
          </div>
        </div>
      </div>

      <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center small text-muted mb-1 gap-1">
              <span class="text-truncate">ใบแจ้งซ่อม</span>
              <i class="fa-solid fa-clipboard-list text-danger flex-shrink-0"></i>
            </div>
            <div class="fs-4 fw-bold"><?= (int) $counts['work_orders'] ?></div>
          </div>
        </div>
      </div>
    </div>

    <div class="row g-2 g-md-3 mb-3 mb-md-4 ops-only-section">
      <?php foreach ($domains as $dKey => $dInfo): ?>
        <div class="col-6 col-lg-3">
          <div class="card border-0 shadow-sm h-100">
            <div class="card-body p-3 d-flex justify-content-between align-items-center gap-2">
              <div class="min-w-0">
                <div class="small text-muted text-truncate"><?= h($dInfo['label']) ?></div>
                <div class="fs-5 fs-md-4 fw-bold"><?= (int) $dInfo['count'] ?> <span class="fs-6 fw-normal text-muted">งาน</span></div>
              </div>
              <span class="rounded-3 bg-<?= h($dInfo['color']) ?> bg-opacity-10 text-<?= h($dInfo['color']) ?> p-2 p-md-3 flex-shrink-0">
                <i class="fa-solid <?= h($dInfo['icon']) ?>"></i>
              </span>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="row g-3 g-md-4 ops-only-section">
      <div class="col-12 col-lg-5">
        <div class="card border-0 shadow-sm h-100">
          <div class="card-header bg-white fw-bold py-3 d-flex justify-content-between align-items-center gap-2">
            <span class="text-truncate"><i class="fa-solid fa-wrench me-1 text-primary"></i> ใบแจ้งซ่อมล่าสุด</span>
            <a href="/work_orders.php" class="btn btn-sm btn-outline-primary flex-shrink-0">ดูทั้งหมด</a>
          </div>
          <div class="list-group list-group-flush">
            <?php if (!$recentWorkOrders): ?>
              <div class="list-group-item text-center text-muted py-4 small"><?php if (function_exists('can') && (can('org.manage') || can('work_orders.view_all') || !empty($allowedBranchIds))): ?>ยังไม่มีรายการใบแจ้งซ่อมในขอบเขตสาขาของคุณ<?php else: ?>ยังไม่มีรายการใบแจ้งซ่อมของคุณ<?php endif; ?></div>
            <?php else: ?>
              <?php foreach ($recentWorkOrders as $wo): ?>
                <?php
                  $stCode = (string) ($wo['status'] ?? 'submitted');
                  $stText = $statusLabels[$stCode] ?? $stCode;
                  $dmCode = strtolower((string) ($wo['service_domain'] ?? 'facility'));
                  $dmText = $domains[$dmCode]['label'] ?? strtoupper($dmCode);
                ?>
                <div class="list-group-item py-3">
                  <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                    <div class="small fw-semibold text-break">
                      <?php if (!empty($wo['wo_number'])): ?>
                        <span class="font-monospace text-muted me-1"><?= h((string) $wo['wo_number']) ?></span>
                      <?php endif; ?>
                      <?= h((string) $wo['title']) ?>
                    </div>
                    <span class="badge bg-primary flex-shrink-0"><?= h($stText) ?></span>
                  </div>
                  <div class="small text-muted"><?= h($dmText) ?></div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="col-12 col-lg-7">
        <div class="card border-0 shadow-sm h-100">
          <?php if (function_exists('can') && (can('audit.view') || can('org.manage'))): ?>
<div class="card-header bg-white fw-bold py-3">
            <i class="fa-solid fa-clock-rotate-left me-1 text-secondary"></i> ประวัติการใช้งานล่าสุด (Audit Logs)
          </div>
          <div class="list-group list-group-flush">
            <?php if (!$auditRows): ?>
              <div class="list-group-item text-center text-muted py-4 small">ยังไม่มีบันทึก Audit Logs</div>
            <?php else: ?>
              <?php foreach ($auditRows as $log): ?>
                <div class="list-group-item py-2 px-3">
                  <div class="d-flex flex-wrap justify-content-between align-items-center gap-1">
                    <span class="text-danger fw-semibold small text-break"><?= h((string) $log['action']) ?></span>
                    <span class="small text-muted"><?= h((string) $log['created_at']) ?></span>
                  </div>
                  <div class="small text-muted">
                    Entity: <strong><?= h((string) $log['entity_type']) ?></strong> · Actor: <?= h((string) $log['actor_name']) ?>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
<?php endif; ?>
  </main>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>