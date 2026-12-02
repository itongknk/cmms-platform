Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$calFile = Join-Path $PSScriptRoot "src\public\calendar.php"
$calDir = Split-Path -Parent $calFile
if (-not (Test-Path $calDir)) { New-Item -ItemType Directory -Path $calDir -Force | Out-Null }

$phpCode = @'
<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$pdo = null;
foreach ([__DIR__ . "/../config/db.php", __DIR__ . "/../includes/db.php", __DIR__ . "/includes/db.php"] as $dbCandidate) {
    if (is_file($dbCandidate)) {
        require_once $dbCandidate;
        if (isset($pdo) && $pdo instanceof PDO) {
            break;
        }
        if (function_exists("getPdo")) {
            $pdo = getPdo();
            break;
        }
    }
}

if (!($pdo instanceof PDO)) {
    $host = getenv("DB_HOST") ?: "postgres";
    $port = getenv("DB_PORT") ?: "5432";
    $db   = getenv("DB_NAME") ?: "cmmsdb";
    $user = getenv("DB_USER") ?: "tong";
    $pass = getenv("DB_PASS") ?: "";
    $dsn  = "pgsql:host={$host};port={$port};dbname={$db}";
    $pdo  = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

$viewMode = in_array($_GET["view"] ?? "month", ["day", "week", "month"], true) ? (string) $_GET["view"] : "month";
$refDateRaw = (string) ($_GET["date"] ?? date("Y-m-d"));
$refTs = strtotime($refDateRaw) ?: time();
$refDate = date("Y-m-d", $refTs);

$branchFilter = trim((string) ($_GET["branch_id"] ?? ""));
$categoryFilter = trim((string) ($_GET["category"] ?? ""));
$statusFilter = trim((string) ($_GET["status"] ?? ""));
$searchQuery = trim((string) ($_GET["q"] ?? ""));

$flashMessage = "";
$flashError = "";

if (strtoupper((string) ($_SERVER["REQUEST_METHOD"] ?? "GET")) === "POST" && ($_POST["action"] ?? "") === "add_event") {
    $title = trim((string) ($_POST["title"] ?? ""));
    $eventType = trim((string) ($_POST["event_type"] ?? "central_task"));
    $branchId = trim((string) ($_POST["branch_id"] ?? ""));
    $priority = trim((string) ($_POST["priority"] ?? "normal"));
    $startsAt = trim((string) ($_POST["starts_at"] ?? ""));
    $endsAt = trim((string) ($_POST["ends_at"] ?? ""));
    $desc = trim((string) ($_POST["description"] ?? ""));

    if ($title === "" || $startsAt === "") {
        $flashError = "????????????????????????????????????";
    } else {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS central_calendar_events (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                organization_id UUID,
                branch_id UUID,
                department_code VARCHAR(64),
                event_type VARCHAR(32) NOT NULL DEFAULT 'central_task',
                title VARCHAR(255) NOT NULL,
                description TEXT,
                location_detail VARCHAR(255),
                priority VARCHAR(24) NOT NULL DEFAULT 'normal',
                status VARCHAR(32) NOT NULL DEFAULT 'scheduled',
                starts_at TIMESTAMPTZ NOT NULL,
                ends_at TIMESTAMPTZ,
                assigned_label VARCHAR(120),
                created_by VARCHAR(120),
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )");

            $stmt = $pdo->prepare("INSERT INTO central_calendar_events
                (branch_id, department_code, event_type, title, description, priority, status, starts_at, ends_at, created_by)
                VALUES (:branch_id, :dept, :etype, :title, :descr, :prio, 'scheduled', :starts_at, :ends_at, :by_user)");
            $stmt->execute([
                ":branch_id" => $branchId !== "" ? $branchId : null,
                ":dept" => $eventType,
                ":etype" => $eventType,
                ":title" => $title,
                ":descr" => $desc !== "" ? $desc : null,
                ":prio" => in_array($priority, ["low", "normal", "high", "urgent"], true) ? $priority : "normal",
                ":starts_at" => str_replace("T", " ", $startsAt),
                ":ends_at" => $endsAt !== "" ? str_replace("T", " ", $endsAt) : null,
                ":by_user" => (string) ($_SESSION["user_name"] ?? $_SESSION["username"] ?? "executive"),
            ]);
            $flashMessage = "???????????????????????????????????????????";
        } catch (Throwable $e) {
            $flashError = "?????????????????????: " . $e->getMessage();
        }
    }
}

if ($viewMode === "day") {
    $rangeStart = $refDate . " 00:00:00";
    $rangeEnd = $refDate . " 23:59:59";
} elseif ($viewMode === "week") {
    $mondayTs = strtotime("monday this week", $refTs) ?: $refTs;
    $sundayTs = strtotime("+6 days", $mondayTs) ?: $refTs;
    $rangeStart = date("Y-m-d 00:00:00", $mondayTs);
    $rangeEnd = date("Y-m-d 23:59:59", $sundayTs);
} else {
    $firstDay = date("Y-m-01", $refTs);
    $lastDay = date("Y-m-t", $refTs);
    $rangeStart = $firstDay . " 00:00:00";
    $rangeEnd = $lastDay . " 23:59:59";
}

$branches = [];
try {
    $branches = $pdo->query("SELECT id, code, name FROM branches WHERE deleted_at IS NULL ORDER BY name ASC")->fetchAll();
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
            COALESCE(b.name, '???????????') AS branch_name,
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
            COALESCE(b.name, '???????? / ???????') AS branch_name,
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
        ":range_start" => $rangeStart,
        ":range_end" => $rangeEnd,
        ":range_start2" => $rangeStart,
        ":range_end2" => $rangeEnd,
    ]);
    $rawEvents = $stmt->fetchAll();

    foreach ($rawEvents as $ev) {
        if ($branchFilter !== "" && (string) ($ev["branch_id"] ?? "") !== $branchFilter) {
            continue;
        }
        if ($categoryFilter !== "" && strcasecmp((string) ($ev["category_code"] ?? ""), $categoryFilter) !== 0) {
            continue;
        }
        if ($statusFilter !== "" && strcasecmp((string) ($ev["status"] ?? ""), $statusFilter) !== 0) {
            continue;
        }
        if ($searchQuery !== "") {
            $hay = mb_strtolower((string) ($ev["title"] ?? "") . " " . (string) ($ev["ref_code"] ?? "") . " " . (string) ($ev["branch_name"] ?? "") . " " . (string) ($ev["description"] ?? ""));
            if (mb_strpos($hay, mb_strtolower($searchQuery)) === false) {
                continue;
            }
        }
        $events[] = $ev;
    }
} catch (Throwable $e) {
    $flashError = "?????????????????????????: " . $e->getMessage();
}

$totalCount = count($events);
$overdueCount = 0;
$activeCount = 0;
$doneCount = 0;
$eventsByDay = [];

foreach ($events as $ev) {
    $st = strtolower((string) ($ev["status"] ?? ""));
    if ($st === "overdue" || strtolower((string) ($ev["priority"] ?? "")) === "urgent") {
        $overdueCount++;
    }
    if (in_array($st, ["completed", "closed"], true)) {
        $doneCount++;
    } elseif ($st !== "cancelled") {
        $activeCount++;
    }
    $dayKey = date("Y-m-d", strtotime((string) ($ev["event_at"] ?? $refDate)) ?: $refTs);
    $eventsByDay[$dayKey][] = $ev;
}

function badgeClassByStatus(string $st): string {
    return match (strtolower($st)) {
        "overdue" => "bg-danger text-white",
        "completed", "closed" => "bg-success text-white",
        "in_progress", "assigned", "scheduled" => "bg-warning text-dark",
        default => "bg-secondary text-white",
    };
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>????????????????? (Executive Calendar)</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container-fluid py-4 px-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <h4 class="mb-0">????????????????????????????????</h4>
      <small class="text-muted">??????????????????? ???????????????? ??????????/??????????????</small>
    </div>
    <div class="d-flex gap-2">
      <a href="work_orders.php" class="btn btn-outline-primary btn-sm">????????????????</a>
    </div>
  </div>

  <?php if ($flashMessage !== ""): ?>
    <div class="alert alert-success py-2"><?= htmlspecialchars($flashMessage) ?></div>
  <?php endif; ?>
  <?php if ($flashError !== ""): ?>
    <div class="alert alert-danger py-2"><?= htmlspecialchars($flashError) ?></div>
  <?php endif; ?>

  <div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">???????????????????</div>
        <div class="fs-4 fw-bold"><?= $totalCount ?></div>
      </div></div>
    </div>
    <div class="col-6 col-md-3">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">????????? / ????????</div>
        <div class="fs-4 fw-bold text-danger"><?= $overdueCount ?></div>
      </div></div>
    </div>
    <div class="col-6 col-md-3">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">?????????????? / ?????</div>
        <div class="fs-4 fw-bold text-warning"><?= $activeCount ?></div>
      </div></div>
    </div>
    <div class="col-6 col-md-3">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">?????????????</div>
        <div class="fs-4 fw-bold text-success"><?= $doneCount ?></div>
      </div></div>
    </div>
  </div>

  <form method="get" class="card border-0 shadow-sm mb-3">
    <div class="card-body row g-2 align-items-end">
      <div class="col-md-2">
        <label class="form-label small mb-1">??????</label>
        <select name="view" class="form-select form-select-sm">
          <option value="month" <?= $viewMode === "month" ? "selected" : "" ?>>????????</option>
          <option value="week" <?= $viewMode === "week" ? "selected" : "" ?>>??????????</option>
          <option value="day" <?= $viewMode === "day" ? "selected" : "" ?>>??????</option>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">?????????????</label>
        <input type="date" name="date" value="<?= htmlspecialchars($refDate) ?>" class="form-control form-control-sm">
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">????</label>
        <select name="branch_id" class="form-select form-select-sm">
          <option value="">-- ??????? --</option>
          <?php foreach ($branches as $br): ?>
            <option value="<?= htmlspecialchars((string) $br["id"]) ?>" <?= $branchFilter === (string) $br["id"] ? "selected" : "" ?>>
              <?= htmlspecialchars((string) ($br["name"] ?? $br["code"] ?? "")) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">?????</label>
        <select name="status" class="form-select form-select-sm">
          <option value="">-- ???????? --</option>
          <option value="overdue" <?= $statusFilter === "overdue" ? "selected" : "" ?>>????????? (Overdue)</option>
          <option value="submitted" <?= $statusFilter === "submitted" ? "selected" : "" ?>>???????????</option>
          <option value="in_progress" <?= $statusFilter === "in_progress" ? "selected" : "" ?>>??????????????</option>
          <option value="scheduled" <?= $statusFilter === "scheduled" ? "selected" : "" ?>>???????????</option>
          <option value="completed" <?= $statusFilter === "completed" ? "selected" : "" ?>>?????????</option>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">?????</label>
        <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="?????? / ?????? / ????" class="form-control form-control-sm">
      </div>
      <div class="col-md-2 d-flex gap-1">
        <button type="submit" class="btn btn-primary btn-sm w-100">??????????</button>
        <a href="calendar.php" class="btn btn-outline-secondary btn-sm">????</a>
      </div>
    </div>
  </form>

  <div class="row g-3">
    <div class="col-lg-8">
      <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-semibold">
          ????????????????? (<?= htmlspecialchars(substr($rangeStart, 0, 10)) ?> ??? <?= htmlspecialchars(substr($rangeEnd, 0, 10)) ?>)
        </div>
        <div class="card-body">
          <?php if (empty($eventsByDay)): ?>
            <div class="text-center text-muted py-4">??????????????????????????????????????????</div>
          <?php else: ?>
            <?php foreach ($eventsByDay as $day => $dayList): ?>
              <div class="mb-3 pb-2 border-bottom">
                <div class="fw-bold text-primary mb-2"><?= htmlspecialchars($day) ?> (<?= count($dayList) ?> ??????)</div>
                <div class="list-group list-group-flush">
                  <?php foreach ($dayList as $ev): ?>
                    <div class="list-group-item px-0 py-2">
                      <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                          <span class="badge <?= badgeClassByStatus((string) ($ev["status"] ?? "")) ?> me-1"><?= htmlspecialchars((string) ($ev["status"] ?? "")) ?></span>
                          <span class="badge bg-light text-dark border me-1"><?= htmlspecialchars((string) ($ev["ref_code"] ?? "")) ?></span>
                          <strong><?= htmlspecialchars((string) ($ev["title"] ?? "")) ?></strong>
                          <div class="small text-muted">
                            ????: <?= htmlspecialchars((string) ($ev["branch_name"] ?? "")) ?> |
                            ????: <?= htmlspecialchars((string) ($ev["category_code"] ?? "")) ?> |
                            ????: <?= htmlspecialchars((string) ($ev["event_at"] ?? "")) ?>
                          </div>
                        </div>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="col-lg-4">
      <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-semibold">+ ???????????????? / ???????????????</div>
        <div class="card-body">
          <form method="post" class="row g-2">
            <input type="hidden" name="action" value="add_event">
            <div class="col-12">
              <label class="form-label small mb-1">????????? *</label>
              <input type="text" name="title" required class="form-control form-control-sm" placeholder="???? ????????????????? / ??? PM ????????">
            </div>
            <div class="col-6">
              <label class="form-label small mb-1">??????</label>
              <select name="event_type" class="form-select form-select-sm">
                <option value="central_task">???????????</option>
                <option value="pm">?????????????? (PM)</option>
                <option value="milestone">????????/???????</option>
              </select>
            </div>
            <div class="col-6">
              <label class="form-label small mb-1">????????????</label>
              <select name="priority" class="form-select form-select-sm">
                <option value="normal">Normal</option>
                <option value="high">High</option>
                <option value="urgent">Urgent</option>
                <option value="low">Low</option>
              </select>
            </div>
            <div class="col-12">
              <label class="form-label small mb-1">????</label>
              <select name="branch_id" class="form-select form-select-sm">
                <option value="">-- ???????? / ??????? --</option>
                <?php foreach ($branches as $br): ?>
                  <option value="<?= htmlspecialchars((string) $br["id"]) ?>"><?= htmlspecialchars((string) ($br["name"] ?? $br["code"] ?? "")) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-6">
              <label class="form-label small mb-1">????? *</label>
              <input type="datetime-local" name="starts_at" required class="form-control form-control-sm">
            </div>
            <div class="col-6">
              <label class="form-label small mb-1">???????/??????????</label>
              <input type="datetime-local" name="ends_at" class="form-control form-control-sm">
            </div>
            <div class="col-12">
              <label class="form-label small mb-1">??????????</label>
              <textarea name="description" rows="2" class="form-control form-control-sm"></textarea>
            </div>
            <div class="col-12">
              <button type="submit" class="btn btn-success btn-sm w-100">??????????????????????</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </div>
</div>
</body>
</html>
'@

[System.IO.File]::WriteAllText($calFile, $phpCode, [System.Text.UTF8Encoding]::new($false))
Write-Host "Created calendar page: $calFile" -ForegroundColor Green