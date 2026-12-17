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

function ewo(string $v): string {
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

$idParam = trim((string) ($_GET['id'] ?? ''));
$sessionUser = is_array($_SESSION['cmms_user'] ?? null) ? $_SESSION['cmms_user'] : [];
$actorOrgId = trim((string) (
    $sessionUser['organization_id']
    ?? $_SESSION['organization_id']
    ?? $_SESSION['org_id']
    ?? ''
));
$isPlatformAdmin = !empty($sessionUser['is_platform_admin']) || !empty($_SESSION['is_platform_admin']);
$requestedOrgId = trim((string) ($_GET['organization_id'] ?? $_GET['org_id'] ?? ''));

if ($actorOrgId === '' && !$isPlatformAdmin) {
    http_response_code(401);
    echo '<!doctype html><html lang="th"><head><meta charset="utf-8"><title>???????????????</title></head><body style="font-family:sans-serif;padding:2rem;"><h3>??????????????????????????????????????</h3><a href="login.php">?????????????????</a></body></html>';
    exit;
}

$effectiveOrgId = $isPlatformAdmin && $requestedOrgId !== '' ? $requestedOrgId : $actorOrgId;
$codeParam = trim((string) ($_GET['wo'] ?? ($_GET['wo_number'] ?? '')));

$wo = null;
if ($idParam !== '') {
    $stmt = $pdo->prepare("
        SELECT wo.*, COALESCE(b.name, 'ไม่ระบุสาขา') AS branch_name
        FROM work_orders wo
        LEFT JOIN branches b ON b.id = wo.branch_id
        WHERE wo.deleted_at IS NULL AND wo.id::text = :id AND (:org = '' OR wo.organization_id::text = :org)
        LIMIT 1
    ");
    $stmt->execute([':id' => $idParam, ':org' => $effectiveOrgId]);
    $wo = $stmt->fetch() ?: null;
} elseif ($codeParam !== '') {
    $stmt = $pdo->prepare("
        SELECT wo.*, COALESCE(b.name, 'ไม่ระบุสาขา') AS branch_name
        FROM work_orders wo
        LEFT JOIN branches b ON b.id = wo.branch_id
        WHERE wo.deleted_at IS NULL AND wo.wo_number = :code AND (:org = '' OR wo.organization_id::text = :org)
        LIMIT 1
    ");
    $stmt->execute([':code' => $codeParam, ':org' => $effectiveOrgId]);
    $wo = $stmt->fetch() ?: null;
} else {
    $stmt = $pdo->query("
        SELECT wo.*, COALESCE(b.name, 'ไม่ระบุสาขา') AS branch_name
        FROM work_orders wo
        LEFT JOIN branches b ON b.id = wo.branch_id
        WHERE wo.deleted_at IS NULL
        ORDER BY wo.created_at DESC
        LIMIT 1
    ");
    $wo = $stmt->fetch() ?: null;
}

if (file_exists(__DIR__ . '/includes/google_drive_sync.php')) {
    require_once __DIR__ . '/includes/google_drive_sync.php';
}
$printUser = function_exists('current_user') ? (array) current_user() : [
    'id' => (string) ($_SESSION['user_id'] ?? ''),
    'organization_id' => (string) ($_SESSION['organization_id'] ?? ''),
    'is_platform_admin' => !empty($_SESSION['is_platform_admin']),
];
$printRoles = (array) ($_SESSION['user_roles'] ?? []);
if (function_exists('cmms_drive_authorize')) {
    $printAuth = cmms_drive_authorize(
        $pdo,
        $printUser,
        'view_file',
        (string) ($wo['organization_id'] ?? ''),
        isset($wo['branch_id']) && $wo['branch_id'] !== '' ? (string) $wo['branch_id'] : null,
        $printRoles
    );
    if (empty($printAuth['allowed'])) {
        http_response_code(403);
        echo '<!doctype html><html lang="th"><head><meta charset="utf-8"><title>ไม่มีสิทธิ์เข้าถึง</title></head><body style="font-family:sans-serif;padding:2rem;"><h3>ไม่มีสิทธิ์เข้าถึงใบแจ้งซ่อมนี้</h3><a href="work_orders.php">กลับหน้าใบแจ้งซ่อม</a></body></html>';
        exit;
    }
}
$printAttachments = function_exists('cmms_drive_fetch_print_attachments')
    ? cmms_drive_fetch_print_attachments($pdo, (string) ($wo['id'] ?? ''))
    : [];

if (!$wo) {
    http_response_code(404);
    echo '<!doctype html><html lang="th"><head><meta charset="utf-8"><title>ไม่พบใบแจ้งซ่อม</title></head><body style="font-family:sans-serif;padding:2rem;"><h3>ไม่พบข้อมูลใบแจ้งซ่อม</h3><a href="work_orders.php">กลับไปหน้าใบแจ้งซ่อม</a></body></html>';
    exit;
}

$woNumber = (string) ($wo['wo_number'] ?? $wo['id'] ?? '-');
$branchName = (string) ($wo['branch_name'] ?? 'ไม่ระบุสาขา');
$domainName = (string) ($wo['service_domain'] ?? $wo['wo_type'] ?? '-');
$priorityVal = (string) ($wo['priority'] ?? 'normal');
$statusVal = (string) ($wo['status'] ?? 'submitted');
$titleVal = (string) ($wo['title'] ?? '-');
$descVal = (string) ($wo['description'] ?? $wo['detail'] ?? $wo['problem_detail'] ?? '-');
$assetVal = (string) ($wo['asset_code'] ?? $wo['asset_name'] ?? $wo['serial_no'] ?? '-');
$locationVal = (string) ($wo['location_detail'] ?? $wo['location'] ?? '-');
$createdAt = (string) ($wo['created_at'] ?? '-');
$dueAt = (string) ($wo['due_at'] ?? '-');

$costApprovalLabel = 'ยังไม่ส่งขออนุมัติงบ';
$costApprovalNote = '';
$latestScheduleText = '-';

try {
    $stLog = $pdo->prepare("
        SELECT comment
        FROM work_order_status_logs
        WHERE work_order_id::text = :wid
          AND (comment LIKE '[cost_approved]%' OR comment LIKE '[cost_revision_requested]%' OR comment LIKE '[cost_rejected]%' OR comment LIKE '[cost_approval_requested]%')
        ORDER BY created_at DESC, id DESC
        LIMIT 1
    ");
    $stLog->execute([':wid' => (string)($wo['id'] ?? '')]);
    $lgComment = (string)($stLog->fetchColumn() ?: '');
    if ($lgComment !== '') {
        if (str_starts_with($lgComment, '[cost_approved]')) {
            $costApprovalLabel = 'อนุมัติค่าใช้จ่ายแล้ว';
        } elseif (str_starts_with($lgComment, '[cost_rejected]')) {
            $costApprovalLabel = 'ไม่อนุมัติงบประมาณ';
        } elseif (str_starts_with($lgComment, '[cost_revision_requested]')) {
            $costApprovalLabel = 'ขอทบทวนค่าใช้จ่าย';
        } elseif (str_starts_with($lgComment, '[cost_approval_requested]')) {
            $costApprovalLabel = 'รออนุมัติค่าใช้จ่าย';
        }
        if (preg_match('/^\[[^\]]+\]\s*[^\r\n]+?\s+—\s*(.+)$/u', $lgComment, $mNote)) {
            $costApprovalNote = trim((string)$mNote[1]);
        }
    }
} catch (Throwable $e) {}

try {
    $stSch = $pdo->prepare("
        SELECT s.scheduled_start, s.scheduled_end, COALESCE(s.schedule_status::text, '') AS schedule_status,
               COALESCE(u.full_name, u.username, '') AS tech_name
        FROM public.work_order_schedules s
        LEFT JOIN users u ON u.id = s.assigned_user_id
        WHERE s.work_order_id = :wid
          AND COALESCE(s.schedule_status::text, '') <> 'cancelled'
        ORDER BY s.scheduled_start DESC NULLS LAST, s.id DESC
        LIMIT 1
    ");
    $stSch->execute([':wid' => (string)($wo['id'] ?? '')]);
    $schRow = $stSch->fetch(PDO::FETCH_ASSOC);
    if ($schRow) {
        $startStr = trim((string)($schRow['scheduled_start'] ?? ''));
        $techStr = trim((string)($schRow['tech_name'] ?? ''));
        $stStr = trim((string)($schRow['schedule_status'] ?? ''));
        $parts = array_filter([
            $startStr !== '' ? 'นัด ' . $startStr : '',
            $techStr !== '' ? 'ช่าง: ' . $techStr : '',
            $stStr !== '' ? '(' . $stStr . ')' : '',
        ]);
        if ($parts) {
            $latestScheduleText = implode(' · ', $parts);
        }
    }
} catch (Throwable $e) {}

$estCost = 0.0;
foreach (['estimated_cost', 'actual_cost', 'total_cost', 'cost'] as $ck) {
    if (isset($wo[$ck]) && is_numeric((string) $wo[$ck]) && (float) $wo[$ck] > 0) {
        $estCost = (float) $wo[$ck];
        break;
    }
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ใบแจ้งซ่อมและเบิกค่าใช้จ่าย - <?= ewo($woNumber) ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    @page { size: A4 portrait; margin: 12mm; }
    body { background: #f3f4f6; color: #111827; font-size: 13.5px; }
    .doc-sheet {
      max-width: 820px;
      margin: 16px auto;
      background: #fff;
      padding: 24px 28px;
      border-radius: 10px;
      box-shadow: 0 4px 18px rgba(0, 0, 0, 0.06);
    }
    .sig-line {
      border-bottom: 1px dotted #6b7280;
      height: 36px;
      margin-bottom: 6px;
    }
    @media print {
      body { background: #fff !important; }
      .doc-sheet {
        max-width: none;
        margin: 0;
        padding: 0;
        border-radius: 0;
        box-shadow: none;
      }
      .no-print { display: none !important; }
    }
  </style>
</head>
<body>
<div class="doc-sheet">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 no-print">
    <a href="work_orders.php" class="btn btn-outline-secondary btn-sm">กลับหน้าใบแจ้งซ่อม</a>
    <button type="button" onclick="window.print()" class="btn btn-primary btn-sm">พิมพ์เอกสาร / บันทึก PDF</button>
  </div>

  <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-3">
    <div>
      <h4 class="fw-bold mb-1">ใบแจ้งซ่อมและเอกสารประกอบค่าใช้จ่าย</h4>
      <div class="text-muted small">Enterprise CMMS — Work Order &amp; Expense Voucher Reference</div>
    </div>
    <div class="text-end">
      <div class="fw-bold fs-6">เลขที่ใบงาน: <?= ewo($woNumber) ?></div>
      <div class="small text-muted">วันที่แจ้ง: <?= ewo($createdAt) ?></div>
      <div class="small text-muted">กำหนดเสร็จ: <?= ewo($dueAt) ?></div>
    </div>
  </div>

  <table class="table table-bordered table-sm mb-3">
    <tbody>
      <tr>
        <th class="table-light" style="width: 18%;">สาขา</th>
        <td style="width: 32%;"><?= ewo($branchName) ?></td>
        <th class="table-light" style="width: 18%;">สายงาน / หมวด</th>
        <td style="width: 32%;"><?= ewo($domainName) ?></td>
      </tr>
      <tr>
        <th class="table-light">ความเร่งด่วน</th>
        <td><?= ewo($priorityVal) ?></td>
        <th class="table-light">สถานะปัจจุบัน</th>
        <td><?= ewo($statusVal) ?></td>
      </tr>
      <tr>
        <th class="table-light">ทรัพย์สิน / เครื่อง</th>
        <td><?= ewo($assetVal) ?></td>
        <th class="table-light">จุดติดตั้ง</th>
        <td><?= ewo($locationVal) ?></td>
      </tr>
      <tr>
        <th class="table-light">สถานะอนุมัติงบ</th>
        <td><?= ewo($costApprovalLabel . ($costApprovalNote !== '' ? ' (' . $costApprovalNote . ')' : '')) ?></td>
        <th class="table-light">คิวนัดหมายล่าสุด</th>
        <td><?= ewo($latestScheduleText) ?></td>
      </tr>
      <tr>
        <th class="table-light">หัวข้อปัญหา</th>
        <td colspan="3" class="fw-semibold"><?= ewo($titleVal) ?></td>
      </tr>
      <tr>
        <th class="table-light">รายละเอียด</th>
        <td colspan="3" style="white-space: pre-line;"><?= ewo($descVal) ?></td>
      </tr>
    </tbody>
  </table>

  <div class="fw-semibold mb-2">รายการค่าใช้จ่าย / อะไหล่ / ค่าแรง (แนบใบเสร็จ/บิลเงินสดประกอบ)</div>
  <table class="table table-bordered table-sm mb-4">
    <thead class="table-light">
      <tr>
        <th style="width: 7%;" class="text-center">#</th>
        <th>รายการค่าใช้จ่าย / อะไหล่ / ค่าบริการ</th>
        <th style="width: 12%;" class="text-end">จำนวน</th>
        <th style="width: 16%;" class="text-end">หน่วยละ (บาท)</th>
        <th style="width: 18%;" class="text-end">รวมเงิน (บาท)</th>
      </tr>
    </thead>
    <tbody>
      <?php for ($i = 1; $i <= 5; $i++): ?>
        <tr>
          <td class="text-center text-muted"><?= $i ?></td>
          <td><?= ($i === 1 && $estCost > 0) ? 'ค่าใช้จ่ายตามใบแจ้งซ่อม' : '&nbsp;' ?></td>
          <td class="text-end"><?= ($i === 1 && $estCost > 0) ? '1' : '' ?></td>
          <td class="text-end"><?= ($i === 1 && $estCost > 0) ? number_format($estCost, 2) : '' ?></td>
          <td class="text-end"><?= ($i === 1 && $estCost > 0) ? number_format($estCost, 2) : '' ?></td>
        </tr>
      <?php endfor; ?>
      <tr class="table-light fw-bold">
        <td colspan="4" class="text-end">รวมค่าใช้จ่ายทั้งสิ้น (บาท)</td>
        <td class="text-end"><?= $estCost > 0 ? number_format($estCost, 2) : '0.00' ?></td>
      </tr>
    </tbody>
  </table>

  <div class="fw-semibold mb-2">สถานะไฟล์แนบประกอบใบแจ้งซ่อม (อ่านอย่างเดียว)</div>
  <table class="table table-bordered table-sm mb-3">
    <thead class="table-light">
      <tr>
        <th style="width: 7%;" class="text-center">#</th>
        <th>ชื่อไฟล์</th>
        <th style="width: 24%;">สถานะการซิงก์ Drive</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($printAttachments)): ?>
        <tr><td colspan="3" class="text-muted text-center">ไม่มีไฟล์แนบ</td></tr>
      <?php else: ?>
        <?php foreach ($printAttachments as $idx => $pa): ?>
          <?php
            $stRaw = (string) ($pa['drive_sync_status'] ?? 'pending');
            $stLabel = match ($stRaw) {
                'synced' => 'ซิงก์ Drive แล้ว',
                'failed' => 'ซิงก์ไม่สำเร็จ (มีไฟล์ในระบบ)',
                'skipped' => 'ไม่ส่ง Drive',
                default => 'รอซิงก์ Drive',
            };
          ?>
          <tr>
            <td class="text-center text-muted"><?= (int) ($idx + 1) ?></td>
            <td><?= ewo((string) ($pa['original_name'] ?? $pa['file_name'] ?? 'attachment')) ?></td>
            <td><?= ewo($stLabel) ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>

  <div class="row g-3 pt-2 text-center small">
    <div class="col-6 col-md-3">
      <div class="sig-line"></div>
      <div class="fw-semibold">ผู้แจ้งซ่อม / ผู้ขอเบิก</div>
      <div class="text-muted">วันที่ ____/____/____</div>
    </div>
    <div class="col-6 col-md-3">
      <div class="sig-line"></div>
      <div class="fw-semibold">ช่างผู้ปฏิบัติงาน</div>
      <div class="text-muted">วันที่ ____/____/____</div>
    </div>
    <div class="col-6 col-md-3">
      <div class="sig-line"></div>
      <div class="fw-semibold">ผู้ตรวจสอบ / หัวหน้างาน</div>
      <div class="text-muted">วันที่ ____/____/____</div>
    </div>
    <div class="col-6 col-md-3">
      <div class="sig-line"></div>
      <div class="fw-semibold">ผู้อนุมัติค่าใช้จ่าย / บัญชี</div>
      <div class="text-muted">วันที่ ____/____/____</div>
    </div>
  </div>
</div>
</body>
</html>