<?php
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$pdo = null;
foreach ([__DIR__ . '/../config/db.php', __DIR__ . '/../includes/db.php', __DIR__ . '/includes/db.php'] as $dbCandidate) {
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
    foreach ([__DIR__ . '/../../.env', '/var/www/html/.env'] as $ef) {
        if (is_file($ef)) {
            foreach (file($ef, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $ln) {
                $ln = trim($ln);
                if ($ln === '' || str_starts_with($ln, '#') || !str_contains($ln, '=')) {
                    continue;
                }
                [$ek, $ev] = explode('=', $ln, 2);
                $ek = trim($ek);
                $ev = trim($ev, " \t\n\r\0\x0B\"'");
                if (getenv($ek) === false || getenv($ek) === '') {
                    putenv("{$ek}={$ev}");
                    $_ENV[$ek] = $ev;
                    $_SERVER[$ek] = $ev;
                }
            }
        }
    }

    $pick = static function (array $ks, string $d = ''): string {
        foreach ($ks as $k) {
            foreach ([getenv($k), $_ENV[$k] ?? null, $_SERVER[$k] ?? null] as $cand) {
                if (is_string($cand) && $cand !== '') {
                    return $cand;
                }
            }
        }
        return $d;
    };

    $host = $pick(['DB_HOST', 'POSTGRES_HOST'], 'postgres');
    $port = $pick(['DB_PORT', 'POSTGRES_PORT'], '5432');
    $db   = $pick(['DB_NAME', 'POSTGRES_DB'], 'cmmsdb');
    $user = $pick(['DB_USER', 'POSTGRES_USER'], 'tong');
    $pass = $pick(['DB_PASS', 'DB_PASSWORD', 'POSTGRES_PASSWORD'], '');
    $dsn  = "pgsql:host={$host};port={$port};dbname={$db}";
    $pdo  = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

$scope = in_array(($_GET['scope'] ?? 'work_orders'), ['work_orders', 'calendar'], true) ? (string) $_GET['scope'] : 'work_orders';
$format = in_array(($_GET['format'] ?? 'csv'), ['csv', 'print'], true) ? (string) $_GET['format'] : 'csv';
$viewMode = trim((string) ($_GET['view_mode'] ?? ''));
$calView = in_array(($_GET['view'] ?? 'month'), ['day', 'week', 'month'], true) ? (string) $_GET['view'] : 'month';
$refDateRaw = (string) ($_GET['date'] ?? date('Y-m-d'));
$refTs = strtotime($refDateRaw) ?: time();
$refDate = date('Y-m-d', $refTs);
$branchFilter = trim((string) ($_GET['branch_id'] ?? ''));
$domainFilter = trim((string) ($_GET['domain'] ?? ($_GET['category'] ?? '')));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$priorityFilter = trim((string) ($_GET['priority'] ?? ''));
$searchQuery = trim((string) ($_GET['q'] ?? ''));

$rows = [];
$reportTitle = $scope === 'calendar' ? 'รายงานปฏิทินงานและกำหนดการ' : 'รายงานใบแจ้งซ่อม';

if ($scope === 'work_orders') {
    $stmt = $pdo->query("
        SELECT
            COALESCE(wo.wo_number, wo.id::text) AS ref_code,
            COALESCE(b.name, 'ไม่ระบุสาขา') AS branch_name,
            COALESCE(NULLIF(wo.service_domain::text, ''), NULLIF(wo.wo_type::text, ''), '-') AS category_name,
            COALESCE(wo.title, '-') AS title,
            COALESCE(wo.priority::text, 'normal') AS priority,
            COALESCE(wo.status::text, 'submitted') AS status,
            COALESCE(wo.due_at::text, '-') AS date_info,
            COALESCE(wo.created_at::text, '-') AS created_at
        FROM work_orders wo
        LEFT JOIN branches b ON b.id = wo.branch_id
        WHERE wo.deleted_at IS NULL
        ORDER BY wo.created_at DESC
    ");
    foreach ($stmt->fetchAll() as $r) {
        $st = strtolower((string) ($r['status'] ?? ''));
        if ($viewMode === 'pending' && in_array($st, ['completed', 'closed', 'cancelled'], true)) {
            continue;
        }
        if ($statusFilter !== '' && strcasecmp($st, $statusFilter) !== 0) {
            continue;
        }
        if ($priorityFilter !== '' && strcasecmp((string) ($r['priority'] ?? ''), $priorityFilter) !== 0) {
            continue;
        }
        if ($domainFilter !== '' && strcasecmp((string) ($r['category_name'] ?? ''), $domainFilter) !== 0) {
            continue;
        }
        if ($searchQuery !== '') {
            $hay = mb_strtolower((string) ($r['ref_code'] ?? '') . ' ' . (string) ($r['title'] ?? '') . ' ' . (string) ($r['branch_name'] ?? ''));
            if (mb_strpos($hay, mb_strtolower($searchQuery)) === false) {
                continue;
            }
        }
        $rows[] = $r;
    }
} else {
    if ($calView === 'day') {
        $rangeStart = $refDate . ' 00:00:00';
        $rangeEnd = $refDate . ' 23:59:59';
    } elseif ($calView === 'week') {
        $mondayTs = strtotime('monday this week', $refTs) ?: $refTs;
        $sundayTs = strtotime('+6 days', $mondayTs) ?: $refTs;
        $rangeStart = date('Y-m-d 00:00:00', $mondayTs);
        $rangeEnd = date('Y-m-d 23:59:59', $sundayTs);
    } else {
        $rangeStart = date('Y-m-01 00:00:00', $refTs);
        $rangeEnd = date('Y-m-t 23:59:59', $refTs);
    }
    $stmt = $pdo->prepare("
        SELECT
            wo.wo_number AS ref_code,
            COALESCE(b.name, 'ไม่ระบุสาขา') AS branch_name,
            COALESCE(NULLIF(wo.service_domain::text, ''), NULLIF(wo.wo_type::text, ''), 'work_order') AS category_name,
            wo.title,
            COALESCE(wo.priority::text, 'normal') AS priority,
            CASE WHEN wo.status::text NOT IN ('completed', 'closed', 'cancelled') AND wo.due_at IS NOT NULL AND wo.due_at < NOW() THEN 'overdue' ELSE COALESCE(wo.status::text, 'submitted') END AS status,
            COALESCE(wo.due_at, wo.started_at, wo.created_at)::text AS date_info,
            wo.created_at::text AS created_at,
            wo.branch_id::text AS branch_id
        FROM work_orders wo
        LEFT JOIN branches b ON b.id = wo.branch_id
        WHERE wo.deleted_at IS NULL AND COALESCE(wo.due_at, wo.started_at, wo.created_at) BETWEEN :s1 AND :e1
        UNION ALL
        SELECT
            UPPER(ce.event_type) AS ref_code,
            COALESCE(b.name, 'ส่วนกลาง / ทุกสาขา') AS branch_name,
            COALESCE(NULLIF(ce.department_code, ''), ce.event_type) AS category_name,
            ce.title,
            ce.priority,
            CASE WHEN ce.status NOT IN ('completed', 'cancelled') AND ce.ends_at IS NOT NULL AND ce.ends_at < NOW() THEN 'overdue' ELSE ce.status END AS status,
            ce.starts_at::text AS date_info,
            ce.created_at::text AS created_at,
            ce.branch_id::text AS branch_id
        FROM central_calendar_events ce
        LEFT JOIN branches b ON b.id = ce.branch_id
        WHERE ce.starts_at BETWEEN :s2 AND :e2
        ORDER BY date_info ASC
    ");
    $stmt->execute([':s1' => $rangeStart, ':e1' => $rangeEnd, ':s2' => $rangeStart, ':e2' => $rangeEnd]);
    foreach ($stmt->fetchAll() as $ev) {
        if ($branchFilter !== '' && (string) ($ev['branch_id'] ?? '') !== $branchFilter) {
            continue;
        }
        if ($domainFilter !== '' && strcasecmp((string) ($ev['category_name'] ?? ''), $domainFilter) !== 0) {
            continue;
        }
        if ($statusFilter !== '' && strcasecmp((string) ($ev['status'] ?? ''), $statusFilter) !== 0) {
            continue;
        }
        if ($searchQuery !== '') {
            $hay = mb_strtolower((string) ($ev['ref_code'] ?? '') . ' ' . (string) ($ev['title'] ?? '') . ' ' . (string) ($ev['branch_name'] ?? ''));
            if (mb_strpos($hay, mb_strtolower($searchQuery)) === false) {
                continue;
            }
        }
        $rows[] = $ev;
    }
}

if ($format === 'csv') {
    $filename = 'cmms_' . $scope . '_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['รหัส/เลขที่', 'สาขา', 'สายงาน/หมวดหมู่', 'หัวข้อ/รายการ', 'ความเร่งด่วน', 'สถานะ', 'กำหนดการ/ครบกำหนด', 'วันที่สร้าง']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['ref_code'] ?? '',
            $r['branch_name'] ?? '',
            $r['category_name'] ?? '',
            $r['title'] ?? '',
            $r['priority'] ?? '',
            $r['status'] ?? '',
            $r['date_info'] ?? '',
            $r['created_at'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

function eh(string $v): string {
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= eh($reportTitle) ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    @page { size: A4 landscape; margin: 10mm; }
    @media print { .no-print { display: none !important; } body { background: #fff !important; } }
  </style>
</head>
<body class="bg-light">
<div class="container-fluid py-4 px-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <h4 class="mb-0"><?= eh($reportTitle) ?></h4>
      <small class="text-muted">ออกรายงานเมื่อ <?= eh(date('Y-m-d H:i:s')) ?> | จำนวน <?= count($rows) ?> รายการ</small>
    </div>
    <div class="d-flex gap-2 no-print">
      <button type="button" onclick="window.print()" class="btn btn-primary btn-sm">พิมพ์ / บันทึก PDF</button>
      <a href="<?= eh('?' . http_build_query(array_merge($_GET, ['format' => 'csv']))) ?>" class="btn btn-success btn-sm">ดาวน์โหลด CSV</a>
      <a href="javascript:history.back()" class="btn btn-outline-secondary btn-sm">กลับ</a>
    </div>
  </div>
  <div class="card border-0 shadow-sm">
    <div class="table-responsive">
      <table class="table table-bordered table-hover table-sm mb-0 align-middle">
        <thead class="table-light">
          <tr>
            <th>#</th>
            <th>รหัส/เลขที่</th>
            <th>สาขา</th>
            <th>สายงาน/หมวดหมู่</th>
            <th>หัวข้อ/รายการ</th>
            <th>ความเร่งด่วน</th>
            <th>สถานะ</th>
            <th>กำหนดการ/ครบกำหนด</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($rows)): ?>
            <tr><td colspan="8" class="text-center text-muted py-4">ไม่พบข้อมูลตามตัวกรองที่เลือก</td></tr>
          <?php else: ?>
            <?php foreach ($rows as $idx => $r): ?>
              <tr>
                <td><?= $idx + 1 ?></td>
                <td class="fw-semibold"><?= eh((string) ($r['ref_code'] ?? '')) ?></td>
                <td><?= eh((string) ($r['branch_name'] ?? '')) ?></td>
                <td><?= eh((string) ($r['category_name'] ?? '')) ?></td>
                <td><?= eh((string) ($r['title'] ?? '')) ?></td>
                <td><?= eh((string) ($r['priority'] ?? '')) ?></td>
                <td><?= eh((string) ($r['status'] ?? '')) ?></td>
                <td><?= eh((string) ($r['date_info'] ?? '')) ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
</body>
</html>