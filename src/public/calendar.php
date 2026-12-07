<?php
declare(strict_types=1);

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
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


$calRoleCodes = [];
foreach (['role', 'user_role', 'role_code'] as $rk) {
    if (!empty($_SESSION[$rk]) && is_string($_SESSION[$rk])) {
        $calRoleCodes[] = strtolower(trim($_SESSION[$rk]));
    }
}
foreach (['roles', 'role_codes', 'user_roles'] as $rArrKey) {
    if (!empty($_SESSION[$rArrKey]) && is_array($_SESSION[$rArrKey])) {
        foreach ($_SESSION[$rArrKey] as $rv) {
            if (is_string($rv) && trim($rv) !== '') {
                $calRoleCodes[] = strtolower(trim($rv));
            }
        }
    }
}
if (!empty($_SESSION['cmms_user']) && is_array($_SESSION['cmms_user'])) {
    foreach (['role', 'user_role', 'role_code'] as $uk) {
        if (!empty($_SESSION['cmms_user'][$uk]) && is_string($_SESSION['cmms_user'][$uk])) {
            $calRoleCodes[] = strtolower(trim($_SESSION['cmms_user'][$uk]));
        }
    }
    if (!empty($_SESSION['cmms_user']['role_codes']) && is_array($_SESSION['cmms_user']['role_codes'])) {
        foreach ($_SESSION['cmms_user']['role_codes'] as $urv) {
            if (is_string($urv) && trim($urv) !== '') {
                $calRoleCodes[] = strtolower(trim($urv));
            }
        }
    }
}
$calRoleCodes = array_values(array_unique($calRoleCodes));
$calExecRoles = ['executive', 'exec', 'director', 'ceo', 'gm', 'general_manager', 'vp'];
$calManageRoles = ['system_admin', 'admin', 'super_admin', 'central_maint_mgr', 'regional_manager', 'branch_manager', 'department_head', 'it_technician', 'general_technician', 'technician'];
$isCalExec = (bool) array_intersect($calRoleCodes, $calExecRoles);
$canManageCalendar = (bool) array_intersect($calRoleCodes, $calManageRoles) || (function_exists('has_permission') && ((bool) has_permission('calendar.manage') || (bool) has_permission('work_orders.execute')));
$canViewExecCalendar = $isCalExec || $canManageCalendar;

$viewMode = in_array(($_GET['view'] ?? 'month') ?? 'month', ['day', 'week', 'month'], true) ? (string) ($_GET['view'] ?? 'month') : 'month';
$refDateRaw = (string) ($_GET['date'] ?? date('Y-m-d'));
$refTs = strtotime($refDateRaw) ?: time();
$refDate = date('Y-m-d', $refTs);

$branchFilter = trim((string) ($_GET['branch_id'] ?? ''));
$categoryFilter = trim((string) ($_GET['category'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$searchQuery = trim((string) ($_GET['q'] ?? ''));

$flashMessage = '';
$flashError = '';

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && ($_POST['action'] ?? '') === 'add_event') {
    if (!$canManageCalendar) {
        $flashError = 'ไม่มีสิทธิ์เพิ่มหรือแก้ไขรายการในปฏิทินงานส่วนกลาง';
    } else {
    $title = trim((string) ($_POST['title'] ?? ''));
    $eventType = trim((string) ($_POST['event_type'] ?? 'central_task'));
    $branchId = trim((string) ($_POST['branch_id'] ?? ''));
    $priority = trim((string) ($_POST['priority'] ?? 'normal'));
    $startsAt = trim((string) ($_POST['starts_at'] ?? ''));
    $endsAt = trim((string) ($_POST['ends_at'] ?? ''));
    $desc = trim((string) ($_POST['description'] ?? ''));

    if ($title === '' || $startsAt === '') {
        $flashError = 'กรุณาระบุหัวข้องานและวันเวลาเริ่มต้น';
    } else {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO central_calendar_events (branch_id, department_code, event_type, title, description, priority, status, starts_at, ends_at, created_by)
                 VALUES (:branch_id, :dept, :etype, :title, :descr, :prio, 'scheduled', :starts_at, :ends_at, :by_user)"
            );
            $stmt->execute([
                ':branch_id' => $branchId !== '' ? $branchId : null,
                ':dept' => $eventType,
                ':etype' => $eventType,
                ':title' => $title,
                ':descr' => $desc !== '' ? $desc : null,
                ':prio' => in_array($priority, ['low', 'normal', 'high', 'critical'], true) ? $priority : 'normal',
                ':starts_at' => str_replace('T', ' ', $startsAt),
                ':ends_at' => $endsAt !== '' ? str_replace('T', ' ', $endsAt) : null,
                ':by_user' => (string) ($_SESSION['user_name'] ?? $_SESSION['username'] ?? 'executive'),
            ]);
            $flashMessage = 'เพิ่มรายการลงปฏิทินงานส่วนกลางเรียบร้อยแล้ว';
        } catch (Throwable $e) {
            $flashError = 'บันทึกปฏิทินไม่สำเร็จ: ' . $e->getMessage();
        }
    }

    }}

if ($viewMode === 'day') {
    $rangeStart = $refDate . ' 00:00:00';
    $rangeEnd = $refDate . ' 23:59:59';
} elseif ($viewMode === 'week') {
    $mondayTs = strtotime('monday this week', $refTs) ?: $refTs;
    $sundayTs = strtotime('+6 days', $mondayTs) ?: $refTs;
    $rangeStart = date('Y-m-d 00:00:00', $mondayTs);
    $rangeEnd = date('Y-m-d 23:59:59', $sundayTs);
} else {
    $rangeStart = date('Y-m-01 00:00:00', $refTs);
    $rangeEnd = date('Y-m-t 23:59:59', $refTs);
}

$branches = [];
try {
    $branches = $pdo->query('SELECT id, code, name FROM branches WHERE deleted_at IS NULL ORDER BY name ASC')->fetchAll();
} catch (Throwable $e) {
    $branches = [];
}

$events = [];
try {
    $sql = "
        SELECT
            'wo:' || wo.id::text AS event_uid,
            'work_order'::text AS source_type,
            wo.wo_number AS ref_code,
            wo.branch_id::text AS branch_id,
            COALESCE(b.name, 'ไม่ระบุสาขา') AS branch_name,
            COALESCE(NULLIF(wo.service_domain::text, ''), NULLIF(wo.wo_type::text, ''), 'work_order') AS category_code,
            wo.title,
            wo.description,
            COALESCE(wo.priority::text, 'normal') AS priority,
            CASE
                WHEN wo.status::text NOT IN ('completed', 'closed', 'cancelled')
                     AND wo.due_at IS NOT NULL AND wo.due_at < NOW()
                THEN 'overdue'
                ELSE COALESCE(wo.status::text, 'submitted')
            END AS status,
            COALESCE(wo.due_at, wo.started_at, wo.created_at) AS event_at
        FROM work_orders wo
        LEFT JOIN branches b ON b.id = wo.branch_id
        WHERE wo.deleted_at IS NULL
          AND COALESCE(wo.due_at, wo.started_at, wo.created_at) BETWEEN :range_start AND :range_end

        UNION ALL

        SELECT
            'cal:' || ce.id::text AS event_uid,
            'central_event'::text AS source_type,
            UPPER(ce.event_type) AS ref_code,
            ce.branch_id::text AS branch_id,
            COALESCE(b.name, 'ส่วนกลาง / ทุกสาขา') AS branch_name,
            COALESCE(NULLIF(ce.department_code, ''), ce.event_type) AS category_code,
            ce.title,
            ce.description,
            ce.priority,
            CASE
                WHEN ce.status NOT IN ('completed', 'cancelled')
                     AND ce.ends_at IS NOT NULL AND ce.ends_at < NOW()
                THEN 'overdue'
                ELSE ce.status
            END AS status,
            ce.starts_at AS event_at
        FROM central_calendar_events ce
        LEFT JOIN branches b ON b.id = ce.branch_id
        WHERE ce.starts_at BETWEEN :range_start2 AND :range_end2
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':range_start' => $rangeStart,
        ':range_end' => $rangeEnd,
        ':range_start2' => $rangeStart,
        ':range_end2' => $rangeEnd,
    ]);
    foreach ($stmt->fetchAll() as $ev) {
        if ($branchFilter !== '' && (string) ($ev['branch_id'] ?? '') !== $branchFilter) {
            continue;
        }
        if ($categoryFilter !== '' && strcasecmp((string) ($ev['category_code'] ?? ''), $categoryFilter) !== 0) {
            continue;
        }
        if ($statusFilter !== '' && strcasecmp((string) ($ev['status'] ?? ''), $statusFilter) !== 0) {
            continue;
        }
        if ($searchQuery !== '') {
            $hay = mb_strtolower((string) ($ev['title'] ?? '') . ' ' . (string) ($ev['ref_code'] ?? '') . ' ' . (string) ($ev['branch_name'] ?? '') . ' ' . (string) ($ev['description'] ?? ''));
            if (mb_strpos($hay, mb_strtolower($searchQuery)) === false) {
                continue;
            }
        }
        $events[] = $ev;
    }
} catch (Throwable $e) {
    $flashError = 'โหลดข้อมูลปฏิทินไม่สำเร็จ: ' . $e->getMessage();
}

$totalCount = count($events);
$overdueCount = 0;
$activeCount = 0;
$doneCount = 0;
$eventsByDay = [];

foreach ($events as $ev) {
    $st = strtolower((string) ($ev['status'] ?? ''));
    $prio = strtolower((string) ($ev['priority'] ?? ''));
    if (!in_array($st, ['completed', 'closed', 'cancelled'], true) && ($st === 'overdue' || in_array($prio, ['high', 'critical'], true))) {
        $overdueCount++;
    }
    if (in_array($st, ['completed', 'closed'], true)) {
        $doneCount++;
    } elseif ($st !== 'cancelled') {
        $activeCount++;
    }
    $dayKey = date('Y-m-d', strtotime((string) ($ev['event_at'] ?? $refDate)) ?: $refTs);
    $eventsByDay[$dayKey][] = $ev;
}

// CAL_EXEC_SHORTCUTS_START
$execWoBaseParams = array_filter([
    'branch_id' => $branchFilter,
    'domain'    => $categoryFilter,
    'q'         => $searchQuery,
], static fn($v): bool => $v !== '');

$buildWoUrl = static function (array $extra = []) use ($execWoBaseParams): string {
    $merged = array_merge($execWoBaseParams, $extra);
    $qs = http_build_query($merged);
    return 'work_orders.php' . ($qs !== '' ? '?' . $qs : '');
};

$buildCalUrl = static function (array $extra = []) use ($viewMode, $refDate, $branchFilter, $categoryFilter, $statusFilter, $searchQuery): string {
    $base = array_filter([
        'view'       => $viewMode,
        'date'       => $refDate,
        'branch_id'  => $branchFilter,
        'category'   => $categoryFilter,
        'status'     => $statusFilter,
        'q'          => $searchQuery,
    ], static fn($v): bool => $v !== '');
    $qs = http_build_query(array_merge($base, $extra));
    return 'calendar.php' . ($qs !== '' ? '?' . $qs : '');
};

$execShortcutMenu = [
    [
        'label' => 'ภาพรวมผู้บริหาร',
        'url'   => 'index.php',
        'class' => 'btn-dark',
        'icon'  => '📊',
    ],
    [
        'label' => 'ใบงานรอซ่อม/ค้างงาน',
        'url'   => $buildWoUrl(['view_mode' => 'pending']),
        'class' => 'btn-warning text-dark',
        'icon'  => '⏳',
    ],
    [
        'label' => 'ใบงานด่วน (High)',
        'url'   => $buildWoUrl(['view_mode' => 'pending', 'priority' => 'high']),
        'class' => 'btn-outline-danger',
        'icon'  => '🚨',
    ],
    [
        'label' => 'ปฏิทินรายสัปดาห์',
        'url'   => $buildCalUrl(['view' => 'week']),
        'class' => $viewMode === 'week' ? 'btn-primary' : 'btn-outline-primary',
        'icon'  => '📅',
    ],
    [
        'label' => 'ปฏิทินรายเดือน',
        'url'   => $buildCalUrl(['view' => 'month']),
        'class' => $viewMode === 'month' ? 'btn-primary' : 'btn-outline-primary',
        'icon'  => '🗓️',
    ],
];
// CAL_EXEC_SHORTCUTS_END

function badgeClassByStatus(string $st): string {
    return match (strtolower($st)) {
        'overdue' => 'bg-danger text-white',
        'completed', 'closed' => 'bg-success text-white',
        'in_progress', 'assigned', 'scheduled' => 'bg-warning text-dark',
        default => 'bg-secondary text-white',
    };
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ปฏิทินงานส่วนกลาง</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container-fluid py-4 px-4">
  <div class="d-flex justify-content-between align-items-center mb-3">
    <div>
      <h4 class="mb-0">ปฏิทินงานส่วนกลางสำหรับผู้บริหาร</h4>
      <small class="text-muted">ช่วง <?= htmlspecialchars(substr($rangeStart, 0, 10)) ?> ถึง <?= htmlspecialchars(substr($rangeEnd, 0, 10)) ?></small>
    </div>
    <?php
$calExportQs = http_build_query(array_filter([
    'view'      => $viewMode,
    'date'      => $refDate,
    'branch_id' => $branchFilter,
    'category'  => $categoryFilter,
    'status'    => $statusFilter,
    'q'         => $searchQuery,
], static fn($v): bool => $v !== ''));
$calPrintUrl = 'export_report.php?scope=calendar&format=print' . ($calExportQs !== '' ? '&' . $calExportQs : '');
$calCsvUrl   = 'export_report.php?scope=calendar&format=csv' . ($calExportQs !== '' ? '&' . $calExportQs : '');
?>
      <?php if ($canViewExecCalendar): ?>
<a href="<?= htmlspecialchars($calPrintUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="btn btn-outline-dark btn-sm">พิมพ์รายงาน</a>
      <a href="<?= htmlspecialchars($calCsvUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline-success btn-sm">ออก CSV</a>
<?php endif; ?>
      <a href="work_orders.php" class="btn btn-outline-primary btn-sm">ไปหน้าใบแจ้งซ่อม</a>
  </div>

<?php if ($canViewExecCalendar): ?>
<!-- CAL_EXEC_SHORTCUTS_START -->
  <div class="card border-0 shadow-sm mb-3 bg-white">
    <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <span class="small fw-semibold text-muted">เมนูลัดผู้บริหาร:</span>
        <?php foreach ($execShortcutMenu as $shortcut): ?>
          <a href="<?= htmlspecialchars((string) $shortcut['url']) ?>" class="btn btn-sm <?= htmlspecialchars((string) $shortcut['class']) ?>">
            <span class="me-1"><?= (string) $shortcut['icon'] ?></span><?= htmlspecialchars((string) $shortcut['label']) ?>
          </a>
        <?php endforeach; ?>
      </div>
      <div class="small text-muted">
        เชื่อมโยงใบงานซ่อมตามตัวกรองปัจจุบัน
      </div>
    </div>
  </div>
<!-- CAL_EXEC_SHORTCUTS_END -->
<?php endif; ?>

  <?php if ($flashMessage !== ''): ?>
    <div class="alert alert-success py-2"><?= htmlspecialchars($flashMessage) ?></div>
  <?php endif; ?>
  <?php if ($flashError !== ''): ?>
    <div class="alert alert-danger py-2"><?= htmlspecialchars($flashError) ?></div>
  <?php endif; ?>

  <div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">รายการทั้งหมด</div>
        <div class="fs-4 fw-bold"><?= $totalCount ?></div>
      </div></div>
    </div>
    <div class="col-6 col-md-3">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">เกินกำหนด/เร่งด่วน</div>
        <div class="fs-4 fw-bold text-danger"><?= $overdueCount ?></div>
      </div></div>
    </div>
    <div class="col-6 col-md-3">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">กำลังดำเนินการ</div>
        <div class="fs-4 fw-bold text-warning"><?= $activeCount ?></div>
      </div></div>
    </div>
    <div class="col-6 col-md-3">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">เสร็จสิ้น</div>
        <div class="fs-4 fw-bold text-success"><?= $doneCount ?></div>
      </div></div>
    </div>
  </div>

  <form method="get" class="card border-0 shadow-sm mb-3">
    <div class="card-body row g-2 align-items-end">
      <div class="col-md-2">
        <label class="form-label small mb-1">มุมมอง</label>
        <select name="view" class="form-select form-select-sm">
          <option value="month" <?= $viewMode === 'month' ? 'selected' : '' ?>>รายเดือน</option>
          <option value="week" <?= $viewMode === 'week' ? 'selected' : '' ?>>รายสัปดาห์</option>
          <option value="day" <?= $viewMode === 'day' ? 'selected' : '' ?>>รายวัน</option>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">วันที่</label>
        <input type="date" name="date" value="<?= htmlspecialchars($refDate) ?>" class="form-control form-control-sm">
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">สาขา</label>
        <select name="branch_id" class="form-select form-select-sm">
          <option value="">ทุกสาขา</option>
          <?php foreach ($branches as $br): ?>
            <option value="<?= htmlspecialchars((string) $br['id']) ?>" <?= $branchFilter === (string) $br['id'] ? 'selected' : '' ?>>
              <?= htmlspecialchars((string) ($br['name'] ?? $br['code'] ?? '')) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <!-- CAL_CATEGORY_FILTER_START -->
      <div class="col-md-2">
        <label class="form-label small mb-1">สายงาน/หมวดหมู่</label>
        <select name="category" class="form-select form-select-sm">
          <option value="">ทุกสายงาน</option>
          <option value="it" <?= strcasecmp($categoryFilter, 'it') === 0 ? 'selected' : '' ?>>IT</option>
          <option value="facility" <?= strcasecmp($categoryFilter, 'facility') === 0 ? 'selected' : '' ?>>Facility</option>
          <option value="machinery" <?= strcasecmp($categoryFilter, 'machinery') === 0 ? 'selected' : '' ?>>Machinery</option>
          <option value="fleet" <?= strcasecmp($categoryFilter, 'fleet') === 0 ? 'selected' : '' ?>>Fleet</option>
          <option value="central_task" <?= strcasecmp($categoryFilter, 'central_task') === 0 ? 'selected' : '' ?>>งานส่วนกลาง</option>
          <option value="pm" <?= strcasecmp($categoryFilter, 'pm') === 0 ? 'selected' : '' ?>>PM</option>
        </select>
      </div>
<!-- CAL_CATEGORY_FILTER_END -->
      <div class="col-md-2">
        <label class="form-label small mb-1">สถานะ</label>
        <select name="status" class="form-select form-select-sm">
          <option value="">ทุกสถานะ</option>
          <option value="overdue" <?= $statusFilter === 'overdue' ? 'selected' : '' ?>>เกินกำหนด</option>
          <option value="submitted" <?= $statusFilter === 'submitted' ? 'selected' : '' ?>>รอรับเรื่อง</option>
          <option value="in_progress" <?= $statusFilter === 'in_progress' ? 'selected' : '' ?>>กำลังดำเนินการ</option>
          <option value="scheduled" <?= $statusFilter === 'scheduled' ? 'selected' : '' ?>>ตามกำหนดการ</option>
          <option value="completed" <?= $statusFilter === 'completed' ? 'selected' : '' ?>>เสร็จสิ้น</option>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label small mb-1">ค้นหา</label>
        <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" class="form-control form-control-sm">
      </div>
      <div class="col-md-3 d-flex gap-1">
        <button type="submit" class="btn btn-primary btn-sm w-100">กรอง</button>
        <a href="calendar.php" class="btn btn-outline-secondary btn-sm">ล้าง</a>
      </div>
    </div>
  </form>

  <div class="row g-3">
    <div class="col-lg-8">
      <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-semibold">รายการงานตามวัน</div>
        <div class="card-body">
          <?php if (empty($eventsByDay)): ?>
            <div class="text-muted text-center py-4">ไม่พบรายการในช่วงเวลาที่เลือก</div>
          <?php else: ?>
            <?php foreach ($eventsByDay as $day => $dayList): ?>
              <div class="mb-3 pb-2 border-bottom">
                <div class="fw-bold text-primary mb-2"><?= htmlspecialchars($day) ?> (<?= count($dayList) ?>)</div>
                <?php foreach ($dayList as $ev): ?>
                  <div class="py-1">
                    <span class="badge <?= badgeClassByStatus((string) ($ev['status'] ?? '')) ?> me-1"><?= htmlspecialchars((string) ($ev['status'] ?? '')) ?></span>
                    <span class="badge bg-light text-dark border me-1"><?= htmlspecialchars((string) ($ev['ref_code'] ?? '')) ?></span>
                    <strong><?= htmlspecialchars((string) ($ev['title'] ?? '')) ?></strong>
                    <div class="small text-muted">
                      <?= htmlspecialchars((string) ($ev['branch_name'] ?? '')) ?> | <?= htmlspecialchars((string) ($ev['event_at'] ?? '')) ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <?php if ($canManageCalendar): ?>
<div class="col-lg-4">
      <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-semibold">+ เพิ่มงานส่วนกลาง</div>
        <div class="card-body">
          <form method="post" class="row g-2">
            <input type="hidden" name="action" value="add_event">
            <div class="col-12">
              <label class="form-label small mb-1">หัวข้องาน *</label>
              <input type="text" name="title" required class="form-control form-control-sm">
            </div>
            <div class="col-6">
              <label class="form-label small mb-1">ประเภท</label>
              <select name="event_type" class="form-select form-select-sm">
                <option value="central_task">งานส่วนกลาง</option>
                <option value="pm">PM</option>
                <option value="milestone">งานสำคัญ</option>
              </select>
            </div>
            <div class="col-6">
              <label class="form-label small mb-1">ความเร่งด่วน</label>
              <select name="priority" class="form-select form-select-sm">
                <option value="normal">Normal</option>
                <option value="high">High</option>
                <option value="urgent">Urgent</option>
                <option value="low">Low</option>
              </select>
            </div>
            <div class="col-12">
              <label class="form-label small mb-1">สาขา</label>
              <select name="branch_id" class="form-select form-select-sm">
                <option value="">ส่วนกลาง / ทุกสาขา</option>
                <?php foreach ($branches as $br): ?>
                  <option value="<?= htmlspecialchars((string) $br['id']) ?>"><?= htmlspecialchars((string) ($br['name'] ?? $br['code'] ?? '')) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-6">
              <label class="form-label small mb-1">เริ่ม *</label>
              <input type="datetime-local" name="starts_at" required class="form-control form-control-sm">
            </div>
            <div class="col-6">
              <label class="form-label small mb-1">สิ้นสุด</label>
              <input type="datetime-local" name="ends_at" class="form-control form-control-sm">
            </div>
            <div class="col-12">
              <label class="form-label small mb-1">รายละเอียด</label>
              <textarea name="description" rows="2" class="form-control form-control-sm"></textarea>
            </div>
            <div class="col-12">
              <button type="submit" class="btn btn-success btn-sm w-100">บันทึก</button>
            </div>
          </form>
        </div>
      </div>
    </div>
<?php endif; ?>
  </div>
</div>
</body>
</html>