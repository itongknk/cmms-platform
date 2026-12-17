<?php
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$pdo = null;
foreach ([
    __DIR__ . '/includes/db.php',
    __DIR__ . '/../includes/db.php',
    __DIR__ . '/../../includes/db.php',
    __DIR__ . '/../../config/db.php',
] as $dbCandidate) {
    if (is_file($dbCandidate)) {
        require_once $dbCandidate;
        if (isset($pdo) && $pdo instanceof PDO) {
            break;
        }
        if (function_exists('getPdo')) {
            $pdo = getPdo();
            break;
        }
    }
}

if (!($pdo instanceof PDO)) {
    $host = getenv('DB_HOST') ?: (getenv('POSTGRES_HOST') ?: 'postgres');
    $port = getenv('DB_PORT') ?: (getenv('POSTGRES_PORT') ?: '5432');
    $db   = getenv('DB_DATABASE') ?: (getenv('DB_NAME') ?: (getenv('POSTGRES_DB') ?: 'cmmsdb'));
    $user = getenv('DB_USERNAME') ?: (getenv('DB_USER') ?: (getenv('POSTGRES_USER') ?: 'tong'));
    $pass = getenv('DB_PASSWORD') ?: (getenv('DB_PASS') ?: (getenv('POSTGRES_PASSWORD') ?: ''));
    try {
        $pdo = new PDO(
            "pgsql:host={$host};port={$port};dbname={$db}",
            $user,
            $pass,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    } catch (Throwable $e) {
        $pdo = null;
    }
}

function hExp($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function fmtShortDt($val): string {
    $s = trim((string)($val ?? ''));
    if ($s === '') {
        return '';
    }
    $clean = preg_replace('/(\.\d+)?([+-]\d{2}(:\d{2})?|Z)$/i', '', $s);
    $ts = strtotime((string)$clean);
    return $ts !== false ? date('Y-m-d H:i', $ts) : $s;
}

$allowedScopes = ['calendar', 'work_orders', 'assets_cost'];
$scopeRaw = strtolower(trim((string)($_GET['scope'] ?? 'calendar')));
$scope    = in_array($scopeRaw, $allowedScopes, true) ? $scopeRaw : 'calendar';
$format   = in_array((string)($_GET['format'] ?? 'print'), ['print', 'csv'], true) ? (string)$_GET['format'] : 'print';
$view     = (string)($_GET['view'] ?? 'month');
$dateRef  = (string)($_GET['date'] ?? date('Y-m-d'));
$branchId = trim((string)($_GET['branch_id'] ?? ''));
$category = trim((string)($_GET['category'] ?? ''));
$status   = trim((string)($_GET['status'] ?? ''));
$q        = trim((string)($_GET['q'] ?? ''));
$bootstrapCandidates = [
    __DIR__ . '/includes/bootstrap.php',
    __DIR__ . '/../includes/bootstrap.php',
    __DIR__ . '/../../includes/bootstrap.php',
];
foreach ($bootstrapCandidates as $bootCandidate) {
    if (is_file($bootCandidate)) {
        require_once $bootCandidate;
        break;
    }
}
if (function_exists('require_login')) {
    require_login();
}
$authUser = function_exists('current_user') ? current_user() : null;
if (!is_array($authUser) && empty($_SESSION['user_id']) && empty($_SESSION['cmms_user']['id'])) {
    http_response_code(401);
    exit('Unauthorized');
}
$isPlatformAdmin = !empty($authUser['is_platform_admin']) || !empty($_SESSION['is_platform_admin']);
$sessionOrgId = trim((string)(
    $authUser['organization_id']
    ?? $_SESSION['organization_id']
    ?? $_SESSION['org_id']
    ?? $_SESSION['cmms_user']['organization_id']
    ?? ''
));
$requestedOrgId = trim((string)($_GET['organization_id'] ?? ''));
if ($isPlatformAdmin && $requestedOrgId !== '') {
    $orgFilter = $requestedOrgId;
} else {
    $orgFilter = $sessionOrgId;
}
if (!$isPlatformAdmin && $orgFilter === '') {
    http_response_code(403);
    exit('Organization scope required');
}

$rows = [];
$totalCostAmount = 0.0;
$dbError = '';

if ($pdo instanceof PDO) {
    try {
        $hasWoOrgCol = false;
        $hasAssetOrgCol = false;
        $hasAssetBranchCol = false;
        try {
            $colStmt = $pdo->prepare("SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name IN ('work_orders', 'assets')");
            $colStmt->execute();
            foreach ($colStmt->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
                $tName = (string)($cRow['table_name'] ?? '');
                $cName = (string)($cRow['column_name'] ?? '');
                if ($tName === 'work_orders' && $cName === 'organization_id') { $hasWoOrgCol = true; }
                if ($tName === 'assets' && $cName === 'organization_id') { $hasAssetOrgCol = true; }
                if ($tName === 'assets' && $cName === 'branch_id') { $hasAssetBranchCol = true; }
            }
        } catch (Throwable $colErr) {}

        if ($scope === 'work_orders') {
            $woSql = "SELECT
                        COALESCE(NULLIF(TRIM(wo.wo_number), ''), 'WO-' || wo.id::text) AS code,
                        COALESCE(b.name, '') AS branch_name,
                        COALESCE(NULLIF(TRIM(wo.service_domain), ''), NULLIF(TRIM(wo.wo_type), ''), 'งานซ่อม') AS category,
                        COALESCE(NULLIF(TRIM(wo.title), ''), COALESCE(NULLIF(TRIM(wo.description), ''), '')) AS title,
                        COALESCE(NULLIF(TRIM(wo.priority), ''), 'normal') AS priority,
                        COALESCE(NULLIF(TRIM(wo.status), ''), '') AS status,
                        COALESCE(wo.actual_cost, wo.estimated_cost, 0) AS cost_amount,
                        COALESCE(wo.due_at, wo.started_at, wo.created_at) AS due_at,
                        wo.branch_id AS branch_id,
                        wo.id::text AS wo_id_key
                    FROM work_orders wo
                    LEFT JOIN branches b ON b.id = wo.branch_id
                    WHERE wo.deleted_at IS NULL";
            $woParams = [];
            if ($orgFilter !== '' && $hasWoOrgCol) {
                $woSql .= " AND wo.organization_id::text = :org_id";
                $woParams[':org_id'] = $orgFilter;
            }
            if ($branchId !== '' && strtolower($branchId) !== 'all' && ctype_digit($branchId)) {
                $woSql .= " AND wo.branch_id = :branch_id";
                $woParams[':branch_id'] = (int)$branchId;
            }
            if ($category !== '' && strtolower($category) !== 'all') {
                $woSql .= " AND (LOWER(COALESCE(wo.service_domain, '')) = LOWER(:category) OR LOWER(COALESCE(wo.wo_type, '')) = LOWER(:category2))";
                $woParams[':category'] = $category;
                $woParams[':category2'] = $category;
            }
            if ($status !== '' && strtolower($status) !== 'all') {
                $woSql .= " AND LOWER(COALESCE(wo.status, '')) = LOWER(:status)";
                $woParams[':status'] = $status;
            }
            if ($q !== '') {
                $woSql .= " AND (COALESCE(wo.wo_number, '') ILIKE :q OR COALESCE(wo.title, '') ILIKE :q OR COALESCE(wo.description, '') ILIKE :q OR COALESCE(b.name, '') ILIKE :q)";
                $woParams[':q'] = '%' . $q . '%';
            }
            $woSql .= " ORDER BY due_at DESC NULLS LAST LIMIT 300";
            $stWo = $pdo->prepare($woSql);
            $stWo->execute($woParams);
            $rows = $stWo->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } elseif ($scope === 'assets_cost') {
            $brJoinSql = $hasAssetBranchCol ? "LEFT JOIN branches b ON b.id = a.branch_id" : "";
            $brSelectSql = $hasAssetBranchCol ? "COALESCE(b.name, '')" : "''";
            $woOrgWhere = ($orgFilter !== '' && $hasWoOrgCol) ? " AND w.organization_id::text = :org_id_sub" : "";
            $astSql = "SELECT
                        COALESCE(NULLIF(TRIM(a.asset_code), ''), 'AST-' || a.id::text) AS code,
                        {$brSelectSql} AS branch_name,
                        COALESCE(NULLIF(TRIM(a.category_name), ''), NULLIF(TRIM(a.category_code), ''), 'อุปกรณ์') AS category,
                        COALESCE(NULLIF(TRIM(a.name), ''), '') || CASE WHEN COALESCE(a.serial_number, '') <> '' THEN ' (S/N: ' || a.serial_number || ')' ELSE '' END AS title,
                        COALESCE(NULLIF(TRIM(a.status), ''), 'active') AS priority,
                        'ใบซ่อม ' || COALESCE(agg.wo_cnt, 0)::text || ' รายการ' AS status,
                        COALESCE(agg.total_repair_cost, 0) AS cost_amount,
                        agg.last_wo_at AS due_at
                    FROM assets a
                    {$brJoinSql}
                    LEFT JOIN LATERAL (
                        SELECT
                            COUNT(*) AS wo_cnt,
                            COALESCE(SUM(COALESCE(w.actual_cost, w.estimated_cost, 0)), 0) AS total_repair_cost,
                            MAX(COALESCE(w.due_at, w.created_at)) AS last_wo_at
                        FROM work_orders w
                        WHERE w.deleted_at IS NULL
                          AND w.asset_id = a.id
                          {$woOrgWhere}
                    ) agg ON TRUE
                    WHERE 1=1";
            $astParams = [];
            if ($orgFilter !== '' && $hasWoOrgCol) {
                $astParams[':org_id_sub'] = $orgFilter;
            }
            if ($orgFilter !== '' && $hasAssetOrgCol) {
                $astSql .= " AND a.organization_id::text = :org_id";
                $astParams[':org_id'] = $orgFilter;
            }
            if ($branchId !== '' && strtolower($branchId) !== 'all' && ctype_digit($branchId) && $hasAssetBranchCol) {
                $astSql .= " AND a.branch_id = :branch_id";
                $astParams[':branch_id'] = (int)$branchId;
            }
            if ($status !== '' && strtolower($status) !== 'all') {
                $astSql .= " AND LOWER(COALESCE(a.status, '')) = LOWER(:status)";
                $astParams[':status'] = $status;
            }
            if ($q !== '') {
                $astSql .= " AND (COALESCE(a.asset_code, '') ILIKE :q OR COALESCE(a.name, '') ILIKE :q OR COALESCE(a.serial_number, '') ILIKE :q)";
                $astParams[':q'] = '%' . $q . '%';
            }
            $astSql .= " ORDER BY cost_amount DESC NULLS LAST, code ASC LIMIT 300";
            $stAst = $pdo->prepare($astSql);
            $stAst->execute($astParams);
            $rows = $stAst->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } else {
            $woSql = "SELECT
                        COALESCE(NULLIF(TRIM(wo.wo_number), ''), 'WO-' || wo.id::text) AS code,
                        COALESCE(b.name, '') AS branch_name,
                        COALESCE(NULLIF(TRIM(wo.service_domain), ''), NULLIF(TRIM(wo.wo_type), ''), 'งานซ่อม') AS category,
                        COALESCE(NULLIF(TRIM(wo.title), ''), COALESCE(NULLIF(TRIM(wo.description), ''), '')) AS title,
                        COALESCE(NULLIF(TRIM(wo.priority), ''), 'normal') AS priority,
                        COALESCE(NULLIF(TRIM(wo.status), ''), '') AS status,
                        COALESCE(wo.actual_cost, wo.estimated_cost, 0) AS cost_amount,
                        COALESCE(wo.due_at, wo.started_at, wo.created_at) AS due_at,
                        wo.branch_id AS branch_id
                    FROM work_orders wo
                    LEFT JOIN branches b ON b.id = wo.branch_id
                    WHERE wo.deleted_at IS NULL";
            $woParams = [];

            if ($orgFilter !== '' && $hasWoOrgCol) {
                $woSql .= " AND wo.organization_id::text = :org_id";
                $woParams[':org_id'] = $orgFilter;
            }
            if ($branchId !== '' && strtolower($branchId) !== 'all' && ctype_digit($branchId)) {
                $woSql .= " AND wo.branch_id = :branch_id";
                $woParams[':branch_id'] = (int)$branchId;
            }
            if ($category !== '' && strtolower($category) !== 'all') {
                $woSql .= " AND (LOWER(COALESCE(wo.service_domain, '')) = LOWER(:category) OR LOWER(COALESCE(wo.wo_type, '')) = LOWER(:category2))";
                $woParams[':category'] = $category;
                $woParams[':category2'] = $category;
            }
            if ($status !== '' && strtolower($status) !== 'all') {
                $woSql .= " AND LOWER(COALESCE(wo.status, '')) = LOWER(:status)";
                $woParams[':status'] = $status;
            }
            if ($q !== '') {
                $woSql .= " AND (COALESCE(wo.wo_number, '') ILIKE :q OR COALESCE(wo.title, '') ILIKE :q OR COALESCE(wo.description, '') ILIKE :q OR COALESCE(b.name, '') ILIKE :q)";
                $woParams[':q'] = '%' . $q . '%';
            }
            $woSql .= " ORDER BY due_at DESC NULLS LAST LIMIT 200";
            $stWo = $pdo->prepare($woSql);
            $stWo->execute($woParams);
            $woRows = $stWo->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $evSql = "SELECT
                        COALESCE(NULLIF(TRIM(ev.assigned_label), ''), 'CAL-' || ev.id::text) AS code,
                        COALESCE(b.name, '') AS branch_name,
                        COALESCE(NULLIF(TRIM(ev.event_type), ''), 'ปฏิทินส่วนกลาง') AS category,
                        COALESCE(NULLIF(TRIM(ev.title), ''), COALESCE(NULLIF(TRIM(ev.description), ''), '')) AS title,
                        COALESCE(NULLIF(TRIM(ev.priority), ''), 'normal') AS priority,
                        COALESCE(NULLIF(TRIM(ev.status), ''), '') AS status,
                        0 AS cost_amount,
                        COALESCE(ev.starts_at, ev.ends_at, ev.created_at) AS due_at,
                        ev.branch_id AS branch_id
                    FROM central_calendar_events ev
                    LEFT JOIN branches b ON b.id = ev.branch_id
                    WHERE 1=1";
            $evParams = [];

            if ($branchId !== '' && strtolower($branchId) !== 'all' && ctype_digit($branchId)) {
                $evSql .= " AND ev.branch_id = :branch_id";
                $evParams[':branch_id'] = (int)$branchId;
            }
            if ($category !== '' && strtolower($category) !== 'all') {
                $evSql .= " AND LOWER(COALESCE(ev.event_type, '')) = LOWER(:category)";
                $evParams[':category'] = $category;
            }
            if ($status !== '' && strtolower($status) !== 'all') {
                $evSql .= " AND LOWER(COALESCE(ev.status, '')) = LOWER(:status)";
                $evParams[':status'] = $status;
            }
            if ($q !== '') {
                $evSql .= " AND (COALESCE(ev.title, '') ILIKE :q OR COALESCE(ev.description, '') ILIKE :q OR COALESCE(ev.location_detail, '') ILIKE :q OR COALESCE(b.name, '') ILIKE :q)";
                $evParams[':q'] = '%' . $q . '%';
            }
            $evSql .= " ORDER BY due_at DESC NULLS LAST LIMIT 200";
            $stEv = $pdo->prepare($evSql);
            $stEv->execute($evParams);
            $evRows = $stEv->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $rows = array_merge($woRows, $evRows);
            usort($rows, static function (array $a, array $b): int {
                $ta = strtotime((string)($a['due_at'] ?? '')) ?: 0;
                $tb = strtotime((string)($b['due_at'] ?? '')) ?: 0;
                return $tb <=> $ta;
            });
            if (count($rows) > 300) {
                $rows = array_slice($rows, 0, 300);
            }
        }
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
        $rows = [];
$totalCostAmount = 0.0;
    }
}

if ($format === 'csv') {
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    $filename = 'report_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $scope) . '_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['#', 'รหัส/เลขที่', 'สาขา', 'สายงาน/หมวดหมู่', 'หัวข้อ/รายการ', 'ความเร่งด่วน', 'สถานะ', 'ค่าใช้จ่าย (บาท)', 'กำหนดการ/ครบกำหนด']);
    $csvTotalCost = 0.0;
    foreach ($rows as $idx => $r) {
        $rowCostVal = (float)($r['cost_amount'] ?? 0);
        $csvTotalCost += $rowCostVal;
        fputcsv($out, [
            $idx + 1,
            (string)($r['code'] ?? ''),
            (string)($r['branch_name'] ?? ''),
            (string)($r['category'] ?? ''),
            (string)($r['title'] ?? ''),
            (string)($r['priority'] ?? ''),
            (string)($r['status'] ?? ''),
            number_format($rowCostVal, 2, '.', ''),
            fmtShortDt($r['due_at'] ?? ''),
        ]);
    }
    fputcsv($out, ['', '', '', '', '', '', 'รวมค่าใช้จ่ายทั้งหมด', number_format($csvTotalCost, 2, '.', ''), '']);
    fclose($out);
    exit;
}

$csvUrl = 'export_report.php?' . http_build_query(array_merge($_GET, ['format' => 'csv']));
$backHref = 'calendar.php?' . http_build_query(array_filter([
    'view' => $view,
    'date' => $dateRef,
    'branch_id' => $branchId,
    'category' => $category,
    'status' => $status,
    'q' => $q,
], static fn($v) => $v !== ''));
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>รายงานปฏิทินงานและกำหนดการ</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    @page { size: A4 landscape; margin: 8mm; }
    body { background: #f8f9fa; color: #212529; }
    .report-table th, .report-table td { padding: 6px 8px; vertical-align: top; font-size: 13px; }
    @media print {
      .no-print { display: none !important; }
      body { background: #fff !important; color: #000 !important; font-size: 10.5px !important; margin: 0 !important; padding: 0 !important; }
      .container-fluid, .py-3 { padding: 2px 4px !important; margin: 0 !important; max-width: 100% !important; width: 100% !important; }
      .card, .shadow-sm, .border { border: none !important; box-shadow: none !important; }
      h4, .h4 { font-size: 14px !important; margin: 0 0 2px 0 !important; }
      .mb-3 { margin-bottom: 6px !important; }
      table { width: 100% !important; border-collapse: collapse !important; page-break-inside: auto; }
      thead { display: table-header-group; }
      tr { break-inside: avoid; page-break-inside: avoid; }
      .report-table th, .report-table td { padding: 2px 5px !important; line-height: 1.2 !important; font-size: 10px !important; }
    }
  </style>
</head>
<body>
  <div class="container-fluid py-3">
    <div class="card shadow-sm border">
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
          <div>
            <?php
$scopeLabels = [
    'calendar'    => 'รายงานปฏิทินงานและกำหนดการ',
    'work_orders' => 'รายงานใบแจ้งซ่อมและค่าใช้จ่าย',
    'assets_cost' => 'รายงานต้นทุนและการซ่อมรายอุปกรณ์',
];
?>
<h4 class="h4 mb-1"><?= hExp($scopeLabels[$scope] ?? 'รายงานปฏิทินงานและกำหนดการ') ?></h4>
<div class="d-flex flex-wrap gap-1 mb-2 no-print">
  <?php foreach ($scopeLabels as $scKey => $scLabel): ?>
    <?php $scUrl = 'export_report.php?' . http_build_query(array_merge($_GET, ['scope' => $scKey])); ?>
    <a href="<?= hExp($scUrl) ?>" class="btn btn-xs btn-sm <?= $scope === $scKey ? 'btn-dark' : 'btn-outline-secondary' ?>"><?= hExp($scLabel) ?></a>
  <?php endforeach; ?>
</div>
            <?php
$totalCostAmount = 0.0;
foreach ($rows as $__rCost) {
    $totalCostAmount += (float)($__rCost['cost_amount'] ?? 0);
}
?>
<div class="text-muted small">ออกรายงานเมื่อ <?= hExp(date('Y-m-d H:i:s')) ?> | จำนวน <?= count($rows) ?> รายการ | ยอดรวมค่าใช้จ่าย <?= number_format($totalCostAmount, 2) ?> บาท</div>
          </div>
          <div class="d-flex gap-2 no-print">
            <button type="button" onclick="window.print()" class="btn btn-primary btn-sm">พิมพ์ / บันทึก PDF</button>
            <a href="<?= hExp($csvUrl) ?>" class="btn btn-success btn-sm">ดาวน์โหลด CSV</a>
            <a id="btnBackReport" href="<?= hExp($backHref) ?>" onclick="event.preventDefault(); var targetUrl = this.getAttribute('href'); if (window.opener && !window.opener.closed) { try { window.opener.location.href = targetUrl; window.opener.focus(); } catch (e) {} try { window.close(); } catch (e) {} setTimeout(function () { if (!window.closed) { window.location.assign(targetUrl); } }, 120); return false; } window.location.assign(targetUrl); return false;" class="btn btn-outline-secondary btn-sm">กลับ</a>
          </div>
        </div>

        <?php if ($dbError !== ''): ?>
          <div class="alert alert-warning py-2 small no-print">แจ้งเตือนการดึงข้อมูล: <?= hExp($dbError) ?></div>
        <?php endif; ?>

        <div class="table-responsive">
          <table class="table table-bordered table-hover report-table mb-0">
            <thead class="table-light">
              <tr>
                <th style="width: 45px;">#</th>
                <th>รหัส/เลขที่</th>
                <th>สาขา</th>
                <th>สายงาน/หมวดหมู่</th>
                <th>หัวข้อ/รายการ</th>
                <th>ความเร่งด่วน</th>
                <th>สถานะ</th>
                <th class="text-end">ค่าใช้จ่าย</th>
                <th>กำหนดการ/ครบกำหนด</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($rows)): ?>
                <tr>
                  <td colspan="9" class="text-center text-muted py-3">ไม่พบรายการตามเงื่อนไขที่เลือก</td>
                </tr>
              <?php else: ?>
                <?php foreach ($rows as $i => $r): ?>
                  <tr>
                    <td><?= $i + 1 ?></td>
                    <td><?= hExp($r['code'] ?? '') ?></td>
                    <td><?= hExp($r['branch_name'] ?? '') ?></td>
                    <td><?= hExp($r['category'] ?? '') ?></td>
                    <td><?= hExp($r['title'] ?? '') ?></td>
                    <td><?= hExp($r['priority'] ?? '') ?></td>
                    <td><?= hExp($r['status'] ?? '') ?></td>
                    <td class="text-end"><?= number_format((float)($r['cost_amount'] ?? 0), 2) ?></td>
                    <td><?= hExp(fmtShortDt($r['due_at'] ?? '')) ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</body>
</html>