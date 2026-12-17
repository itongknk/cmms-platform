<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

foreach ([__DIR__ . '/includes/bootstrap.php', __DIR__ . '/../../includes/bootstrap.php', '/var/www/html/public/includes/bootstrap.php', '/var/www/html/src/public/includes/bootstrap.php'] as $boot) {
    if (is_file($boot)) {
        require_once $boot;
        break;
    }
}

$pdo = null;
if (function_exists('db')) {
    try {
        $pdo = db();
    } catch (Throwable $e) {
        error_log('calendar.php db() error: ' . $e->getMessage());
    }
}
if (!($pdo instanceof PDO)) {
    foreach ([__DIR__ . '/../config/db.php', __DIR__ . '/../../includes/db.php', __DIR__ . '/includes/db.php'] as $dbCand) {
        if (is_file($dbCand)) {
            require_once $dbCand;
            if (isset($pdo) && $pdo instanceof PDO) {
                break;
            }
            if (function_exists('getPdo')) {
                $pdo = getPdo();
                break;
            }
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
    $pass = $pick(['DB_PASS', 'POSTGRES_PASSWORD'], '');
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
            if (is_string($_rv) && trim($rv) !== '') {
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

$currentUserId = '';
foreach ([
    $_SESSION['cmms_user']['id'] ?? null,
    $_SESSION['user_id'] ?? null,
    $_SESSION['id'] ?? null,
] as $uidCand) {
    if (is_string($uidCand) && trim($uidCand) !== '') {
        $currentUserId = trim($uidCand);
        break;
    }
}

$hasAllBranches = in_array('system_admin', $calRoleCodes, true)
    || (function_exists('can') && (can('org.manage') || can('work_orders.view_all')));

$calExecRoles = ['executive', 'executive_auditor', 'exec', 'director', 'ceo', 'gm', 'general_manager', 'vp'];
$calManagerRoles = ['system_admin', 'admin', 'super_admin', 'central_maint_mgr', 'regional_manager', 'branch_manager', 'department_head', 'it_technician', 'general_technician', 'fleet_technician', 'technician'];

$isCalExec = (bool) array_intersect($calRoleCodes, $calExecRoles);
$canManageCalendar = !$isCalExec && (
    (bool) array_intersect($calRoleCodes, $calManagerRoles)
    || (function_exists('can') && (can('calendar.manage') || can('work_orders.manage')))
    || (function_exists('has_permission') && ((bool) has_permission('calendar.manage') || (bool) has_permission('work_orders.execute')))
);
$canViewExecCalendar = $isCalExec || (function_exists('can') && can('audit.view'));

// Collect allowed branch IDs for current user
$allowedBranchIds = [];
$branchesAll = [];
try {
    $branchesAll = $pdo->query("SELECT id, code, name FROM branches WHERE deleted_at IS NULL ORDER BY name ASC")->fetchAll();
} catch (Throwable $e) {
    error_log('calendar.php load branches error: ' . $e->getMessage());
}

if ($hasAllBranches) {
    foreach ($branchesAll as $bRow) {
        if (!empty($bRow['id'])) {
            $allowedBranchIds[] = (string) $bRow['id'];
        }
    }
} else {
    foreach ($branchesAll as $bRow) {
        $bid = (string) ($bRow['id'] ?? '');
        if ($bid !== '' && function_exists('can_access_branch') && can_access_branch($bid)) {
            $allowedBranchIds[] = $bid;
        }
    }
    if (empty($allowedBranchIds)) {
        foreach ([
            $_SESSION['cmms_user']['branch_id'] ?? null,
            $_SESSION['branch_id'] ?? null,
        ] as $sb) {
            if (is_string($sb) && trim($sb) !== '') {
                $allowedBranchIds[] = trim($sb);
            }
        }
    }
}
$allowedBranchIds = array_values(array_unique(array_filter($allowedBranchIds, static fn($v) => $v !== '')));

// Filter branches dropdown to allowed branches unless full scope
$branches = $hasAllBranches
    ? $branchesAll
    : array_values(array_filter($branchesAll, static fn($b) => in_array((string) ($b['id'] ?? ''), $allowedBranchIds, true)));

$allowedBranchLookup = array_flip($allowedBranchIds);

$viewMode = in_array(($_GET['view'] ?? 'month'), ['day', 'week', 'month'], true) ? (string) ($_GET['view'] ?? 'month') : 'month';
$refDateRaw = (string) ($_GET['date'] ?? date('Y-m-d'));
$refTs = strtotime($refDateRaw) ?: time();
$refDate = date('Y-m-d', $refTs);

$branchFilter = trim((string) ($_GET['branch_id'] ?? ''));
if ($branchFilter !== '' && !$hasAllBranches && !isset($allowedBranchLookup[$branchFilter])) {
    $branchFilter = '';
}
$sourceFilter = in_array(($_GET['source'] ?? 'all'), ['all', 'work_order', 'central_event'], true) ? (string) ($_GET['source'] ?? 'all') : 'all';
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
        if (!in_array($eventType, ['central_task', 'pm', 'milestone'], true)) {
            $eventType = 'central_task';
        }
        $branchId = trim((string) ($_POST['branch_id'] ?? ''));
        $priority = trim((string) ($_POST['priority'] ?? 'normal'));
        if (!in_array($priority, ['low', 'normal', 'high', 'critical'], true)) {
            $priority = 'normal';
        }
        $startsAtRaw = trim((string) ($_POST['starts_at'] ?? ''));
        $endsAtRaw = trim((string) ($_POST['ends_at'] ?? ''));
        $desc = trim((string) ($_POST['description'] ?? ''));

        $startTs = $startsAtRaw !== '' ? strtotime(str_replace('T', ' ', $startsAtRaw)) : false;
        $endTs = $endsAtRaw !== '' ? strtotime(str_replace('T', ' ', $endsAtRaw)) : false;

        if ($title === '' || $startTs === false) {
            $flashError = 'กรุณาระบุหัวข้องานและวันเวลาเริ่มต้นให้ถูกต้อง';
        } elseif ($endsAtRaw !== '' && $endTs === false) {
            $flashError = 'รูปแบบวันเวลาสิ้นสุดไม่ถูกต้อง';
        } elseif ($endTs !== false && $endTs < $startTs) {
            $flashError = 'วันเวลาสิ้นสุดต้องไม่น้อยกว่าวันเวลาเริ่มต้น';
        } elseif ($branchId !== '' && !$hasAllBranches && !isset($allowedBranchLookup[$branchId])) {
            $flashError = 'ไม่สามารถเพิ่มรายการในสาขาที่อยู่นอกขอบเขตสิทธิ์ได้';
        } else {
            try {
                $startsAtSql = date('Y-m-d H:i:s', $startTs);
                $endsAtSql = $endTs !== false ? date('Y-m-d H:i:s', $endTs) : null;
                $byUser = (string) ($_SESSION['cmms_user']['name'] ?? $_SESSION['user_name'] ?? $_SESSION['username'] ?? 'user');

                $stmt = $pdo->prepare("
                    INSERT INTO central_calendar_events (branch_id, department_code, event_type, title, description, priority, status, starts_at, ends_at, created_by)
                    VALUES (:branch_id, :dept, :etype, :title, :descr, :prio, 'scheduled', :starts_at, :ends_at, :by_user)
                ");
                $stmt->execute([
                    ':branch_id' => $branchId !== '' ? $branchId : null,
                    ':dept'      => $eventType,
                    ':etype'     => $eventType,
                    ':title'     => $title,
                    ':descr'     => $desc !== '' ? $desc : null,
                    ':prio'      => $priority,
                    ':starts_at' => $startsAtSql,
                    ':ends_at'   => $endsAtSql,
                    ':by_user'   => $byUser,
                ]);
                $flashMessage = 'เพิ่มรายการลงปฏิทินเรียบร้อยแล้ว';
            } catch (Throwable $e) {
                error_log('calendar.php add_event error: ' . $e->getMessage());
                $flashError = 'บันทึกปฏิทินไม่สำเร็จ กรุณาลองใหม่อีกครั้ง';
            }
        }
    }
}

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

/**
 * Helper: Build branch scope SQL fragment for work_orders (alias wo) or central_calendar_events (alias ce).
 */
function buildCalendarScopeCondition(string $alias, bool $hasAllBranches, array $allowedBranchIds, string $currentUserId, array &$params, string $prefix, bool $includeOwnerForWo = false): string {
    if ($hasAllBranches) {
        return '';
    }
    $parts = [];
    if (!empty($allowedBranchIds)) {
        $placeholders = [];
        foreach (array_values($allowedBranchIds) as $idx => $bid) {
            $ph = ":{$prefix}_b_{$idx}";
            $placeholders[] = $ph;
            $params[$ph] = $bid;
        }
        $parts[] = "{$alias}.branch_id::text IN (" . implode(', ', $placeholders) . ")";
    }
    if ($includeOwnerForWo && $currentUserId !== '') {
        $phUid = ":{$prefix}_uid";
        $params[$phUid] = $currentUserId;
        $parts[] = "{$alias}.requester_user_id::text = {$phUid}";
    }
    if (empty($parts)) {
        return ' AND 1 = 0';
    }
    return ' AND (' . implode(' OR ', $parts) . ')';
}

function mapWorkOrderToCalendarEvent(array $row): array {
    $woNumber = trim((string) ($row['wo_number'] ?? ''));
    $schedStatus = strtolower(trim((string) ($row['schedule_status'] ?? '')));
    $costStatus = strtolower(trim((string) ($row['cost_approval_status'] ?? '')));
    $techName = trim((string) ($row['assignee_name'] ?? ''));

    $badges = ['ใบแจ้งซ่อม'];
    if ($schedStatus !== '') {
        $badges[] = 'คิว:' . $schedStatus;
    }
    if (in_array($costStatus, ['pending', 'pending_approval', 'requested'], true)) {
        $badges[] = 'รออนุมัติงบ';
    } elseif (in_array($costStatus, ['revision_requested', 'review_requested', 'rejected', 'not_approved'], true)) {
        $badges[] = 'ทบทวน/ไม่อนุมัติงบ';
    } elseif (in_array($costStatus, ['approved'], true)) {
        $badges[] = 'อนุมัติงบแล้ว';
    }
    if ($techName !== '') {
        $badges[] = 'ช่าง:' . $techName;
    }

    $row['source_label'] = implode(' · ', $badges);
    $row['target_url'] = $woNumber !== ''
        ? 'work_orders.php?q=' . urlencode($woNumber)
        : 'work_orders.php';
    return $row;
}

function mapCentralEventToCalendarEvent(array $row): array {
    $row['source_label'] = 'งานส่วนกลาง';
    $row['target_url'] = '';
    return $row;
}

$events = [];
try {
    $params = [
        ':range_start'  => $rangeStart,
        ':range_end'    => $rangeEnd,
        ':range_start2' => $rangeStart,
        ':range_end2'   => $rangeEnd,
    ];

    $calSessionUser = is_array($_SESSION['cmms_user'] ?? null) ? $_SESSION['cmms_user'] : [];
$calActorOrgId = trim((string) (
    $calSessionUser['organization_id']
    ?? $_SESSION['organization_id']
    ?? $_SESSION['org_id']
    ?? ''
));
$calIsPlatformAdmin = !empty($calSessionUser['is_platform_admin']) || !empty($_SESSION['is_platform_admin']);
$calReqOrgId = trim((string) ($_GET['organization_id'] ?? $_GET['org_id'] ?? ''));
$calEffectiveOrgId = $calIsPlatformAdmin && $calReqOrgId !== '' ? $calReqOrgId : $calActorOrgId;

$woOrgSql = '';
$ceOrgSql = '';
if ($calEffectiveOrgId !== '') {
    $params[':cal_org_wo'] = $calEffectiveOrgId;
    $params[':cal_org_ce'] = $calEffectiveOrgId;
    $woOrgSql = " AND EXISTS (SELECT 1 FROM public.branches b_org_wo WHERE b_org_wo.id = wo.branch_id AND b_org_wo.organization_id::text = :cal_org_wo AND b_org_wo.deleted_at IS NULL)";
    $ceOrgSql = " AND EXISTS (SELECT 1 FROM public.branches b_org_ce WHERE b_org_ce.id = ce.branch_id AND b_org_ce.organization_id::text = :cal_org_ce AND b_org_ce.deleted_at IS NULL)";
}

$woScopeSql = buildCalendarScopeCondition('wo', $hasAllBranches, $allowedBranchIds, $currentUserId, $params, 'wo', true);
    $ceScopeSql = buildCalendarScopeCondition('ce', $hasAllBranches, $allowedBranchIds, $currentUserId, $params, 'ce', false);

    $woBranchFilterSql = '';
    $ceBranchFilterSql = '';
    if ($branchFilter !== '') {
        $params[':f_branch_wo'] = $branchFilter;
        $params[':f_branch_ce'] = $branchFilter;
        $woBranchFilterSql = ' AND wo.branch_id::text = :f_branch_wo';
        $ceBranchFilterSql = ' AND ce.branch_id::text = :f_branch_ce';
    }

    $woCategorySql = '';
    $ceCategorySql = '';
    if ($categoryFilter !== '') {
        $params[':f_cat_wo'] = strtolower($categoryFilter);
        $params[':f_cat_ce'] = strtolower($categoryFilter);
        $woCategorySql = " AND LOWER(COALESCE(NULLIF(wo.service_domain::text, ''), NULLIF(wo.wo_type::text, ''), 'work_order')) = :f_cat_wo";
        $ceCategorySql = " AND LOWER(COALESCE(NULLIF(ce.department_code::text, ''), ce.event_type::text, '')) = :f_cat_ce";
    }

    $sqlParts = [];
    if ($sourceFilter === 'all' || $sourceFilter === 'work_order') {
        $sqlParts[] = "
            SELECT
                'wo:' || wo.id::text AS event_uid,
                'work_order'::text AS source_type,
                wo.wo_number AS ref_code,
                wo.wo_number AS wo_number,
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
                COALESCE(ws.scheduled_start, wo.due_at, wo.started_at, wo.created_at) AS event_at,
                ws.scheduled_start,
                ws.scheduled_end,
                COALESCE(ws.schedule_status::text, '') AS schedule_status,
                ''::text AS cost_approval_status,
                COALESCE(u.username, '') AS assignee_name
            FROM work_orders wo
            LEFT JOIN branches b ON b.id = wo.branch_id
            WHERE 1=1 
            LEFT JOIN LATERAL (
                SELECT s.assigned_user_id, s.scheduled_start, s.scheduled_end, s.schedule_status
                FROM public.work_order_schedules s
                WHERE s.work_order_id = wo.id
                  AND COALESCE(s.schedule_status::text, '') <> 'cancelled'
                ORDER BY s.scheduled_start DESC NULLS LAST, s.id DESC
                LIMIT 1
            ) ws_pick ON TRUE
            LEFT JOIN users u ON u.id = COALESCE(ws_pick.assigned_user_id, wo.assigned_user_id)
            LEFT JOIN public.work_order_schedules ws ON ws.work_order_id = wo.id AND ws.scheduled_start = ws_pick.scheduled_start
            WHERE wo.deleted_at IS NULL
              AND COALESCE(ws_pick.scheduled_start, wo.due_at, wo.started_at, wo.created_at) BETWEEN :range_start AND :range_end
              {$woScopeSql}
              {$woBranchFilterSql}
              {$woCategorySql}
        ";
    }

    if ($sourceFilter === 'all' || $sourceFilter === 'central_event') {
        $sqlParts[] = "
            SELECT
                'cal:' || ce.id::text AS event_uid,
                'central_event'::text AS source_type,
                UPPER(ce.event_type) AS ref_code,
                ''::text AS wo_number,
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
                ce.starts_at AS event_at,
                NULL::timestamptz AS scheduled_start,
                ce.ends_at AS scheduled_end,
                ''::text AS schedule_status,
                ''::text AS cost_approval_status,
                COALESCE(ce.assigned_label, '')::text AS assignee_name
            FROM central_calendar_events ce
            LEFT JOIN branches b ON b.id = ce.branch_id
            WHERE ce.starts_at BETWEEN :range_start2 AND :range_end2
              
              
              {$ceBranchFilterSql}
              {$ceCategorySql}
        ";
    }

    $rawRows = [];
    if (!empty($sqlParts)) {
        $sql = implode("\nUNION ALL\n", $sqlParts) . "\nORDER BY event_at ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rawRows = $stmt->fetchAll();
    }

    $qLower = $searchQuery !== '' ? mb_strtolower($searchQuery) : '';
    foreach ($rawRows as $ev) {
        if ($statusFilter !== '' && strcasecmp((string) ($ev['status'] ?? ''), $statusFilter) !== 0) {
            continue;
        }
        if ($qLower !== '') {
            $hay = mb_strtolower(
                (string) ($ev['title'] ?? '') . ' ' .
                (string) ($ev['ref_code'] ?? '') . ' ' .
                (string) ($ev['branch_name'] ?? '') . ' ' .
                (string) ($ev['description'] ?? '')
            );
            if (mb_strpos($hay, $qLower) === false) {
                continue;
            }
        }
        $mapped = (($ev['source_type'] ?? '') === 'work_order')
            ? mapWorkOrderToCalendarEvent($ev)
            : mapCentralEventToCalendarEvent($ev);
        $events[] = $mapped;
    }
} catch (Throwable $e) {
    error_log('calendar.php query error: ' . $e->getMessage());
    $flashError = 'โหลดข้อมูลปฏิทินไม่สำเร็จ กรุณาลองใหม่อีกครั้ง';
}

$totalCount = count($events);
$woEventCount = 0;
$centralEventCount = 0;
$overdueCount = 0;
$urgentCount = 0;
$activeCount = 0;
$doneCount = 0;
$eventsByDay = [];

foreach ($events as $ev) {
    $srcType = (string) ($ev['source_type'] ?? '');
    if ($srcType === 'work_order') {
        $woEventCount++;
    } elseif ($srcType === 'central_event') {
        $centralEventCount++;
    }

    $st = strtolower((string) ($ev['status'] ?? ''));
    $prio = strtolower((string) ($ev['priority'] ?? ''));
    $isClosedOrCancelled = in_array($st, ['completed', 'closed', 'cancelled'], true);

    if (!$isClosedOrCancelled && $st === 'overdue') {
        $overdueCount++;
    }
    if (!$isClosedOrCancelled && in_array($prio, ['high', 'critical'], true)) {
        $urgentCount++;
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

$buildCalUrl = static function (array $extra = []) use ($viewMode, $refDate, $branchFilter, $sourceFilter, $categoryFilter, $statusFilter, $searchQuery): string {
    $base = array_filter([
        'view'      => $viewMode,
        'date'      => $refDate,
        'branch_id' => $branchFilter,
        'source'    => $sourceFilter !== 'all' ? $sourceFilter : '',
        'category'  => $categoryFilter,
        'status'    => $statusFilter,
        'q'         => $searchQuery,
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
  <title>ปฏิทินงานซ่อมและงานส่วนกลาง</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container-fluid py-4 px-4">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
      <h4 class="mb-0"><?= $canViewExecCalendar ? 'ปฏิทินงานซ่อมและงานส่วนกลาง สำหรับผู้บริหาร' : 'ปฏิทินงานซ่อมและงานส่วนกลาง' ?></h4>
      <small class="text-muted">ช่วง <?= htmlspecialchars(substr($rangeStart, 0, 10)) ?> ถึง <?= htmlspecialchars(substr($rangeEnd, 0, 10)) ?></small>
    </div>
    <?php
    $calExportQs = http_build_query(array_filter([
        'view'      => $viewMode,
        'date'      => $refDate,
        'branch_id' => $branchFilter,
        'source'    => $sourceFilter !== 'all' ? $sourceFilter : '',
        'category'  => $categoryFilter,
        'status'    => $statusFilter,
        'q'         => $searchQuery,
    ], static fn($v): bool => $v !== ''));
    $calPrintUrl = 'export_report.php?scope=calendar&format=print' . ($calExportQs !== '' ? '&' . $calExportQs : '');
    $calCsvUrl = 'export_report.php?scope=calendar&format=csv' . ($calExportQs !== '' ? '&' . $calExportQs : '');
    ?>
    <div class="d-flex flex-wrap gap-2">
      <?php if ($canViewExecCalendar): ?>
        <a href="<?= htmlspecialchars($calPrintUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="btn btn-outline-dark btn-sm">พิมพ์รายงาน</a>
        <a href="<?= htmlspecialchars($calCsvUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline-success btn-sm">ออก CSV</a>
      <?php endif; ?>
      <a href="work_orders.php" class="btn btn-outline-primary btn-sm">ไปหน้าใบแจ้งซ่อม</a>
    </div>
  </div>

  <?php if ($canViewExecCalendar): ?>
  <!-- CAL_EXEC_SHORTCUTS_START -->
  <div class="card border-0 shadow-sm mb-3 bg-white">
    <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <span class="small fw-bold text-muted">เมนูลัดผู้บริหาร:</span>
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
    <div class="col-6 col-md">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">รายการทั้งหมด</div>
        <div class="fs-4 fw-bold"><?= $totalCount ?></div>
        <div class="small text-muted">ใบแจ้งซ่อม <?= $woEventCount ?> · งานส่วนกลาง <?= $centralEventCount ?></div>
      </div></div>
    </div>
    <div class="col-6 col-md">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">เกินกำหนด</div>
        <div class="fs-4 fw-bold text-danger"><?= $overdueCount ?></div>
      </div></div>
    </div>
    <div class="col-6 col-md">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">เร่งด่วน (High/Critical)</div>
        <div class="fs-4 fw-bold text-warning"><?= $urgentCount ?></div>
      </div></div>
    </div>
    <div class="col-6 col-md">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">กำลังดำเนินการ</div>
        <div class="fs-4 fw-bold text-primary"><?= $activeCount ?></div>
      </div></div>
    </div>
    <div class="col-6 col-md">
      <div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="small text-muted">เสร็จสิ้น</div>
        <div class="fs-4 fw-bold text-success"><?= $doneCount ?></div>
      </div></div>
    </div>
  </div>

  <form method="get" class="card border-0 shadow-sm mb-3">
    <div class="card-body row g-2 align-items-end">
      <div class="col-md-1">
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
        <label class="form-label small mb-1">แหล่งข้อมูล</label>
        <select name="source" class="form-select form-select-sm">
          <option value="all" <?= $sourceFilter === 'all' ? 'selected' : '' ?>>ทั้งหมด</option>
          <option value="work_order" <?= $sourceFilter === 'work_order' ? 'selected' : '' ?>>ใบแจ้งซ่อม</option>
          <option value="central_event" <?= $sourceFilter === 'central_event' ? 'selected' : '' ?>>งานส่วนกลาง</option>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">สาขา</label>
        <select name="branch_id" class="form-select form-select-sm">
          <option value=""><?= $hasAllBranches ? 'ทุกสาขา' : 'สาขาในขอบเขต' ?></option>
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
      <div class="col-md-1">
        <label class="form-label small mb-1">สถานะ</label>
        <select name="status" class="form-select form-select-sm">
          <option value="">ทั้งหมด</option>
          <option value="overdue" <?= $statusFilter === 'overdue' ? 'selected' : '' ?>>เกินกำหนด</option>
          <option value="submitted" <?= $statusFilter === 'submitted' ? 'selected' : '' ?>>รอรับเรื่อง</option>
          <option value="in_progress" <?= $statusFilter === 'in_progress' ? 'selected' : '' ?>>กำลังดำเนินการ</option>
          <option value="scheduled" <?= $statusFilter === 'scheduled' ? 'selected' : '' ?>>ตามกำหนดการ</option>
          <option value="completed" <?= $statusFilter === 'completed' ? 'selected' : '' ?>>เสร็จสิ้น</option>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-1">ค้นหา</label>
        <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" class="form-control form-control-sm" placeholder="เลขที่งาน/หัวข้อ/สาขา">
      </div>
      <div class="col-md-12 d-flex justify-content-end gap-2 mt-2">
        <button type="submit" class="btn btn-primary btn-sm">กรอง</button>
        <a href="calendar.php" class="btn btn-outline-secondary btn-sm">ล้าง</a>
      </div>
    </div>
  </form>

  <div class="row g-3">
    <div class="<?= $canManageCalendar ? 'col-lg-8' : 'col-12' ?>">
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
                  <?php
                    $isWo = (($ev['source_type'] ?? '') === 'work_order');
                    $srcBadgeClass = $isWo ? 'bg-info-subtle text-dark border border-info' : 'bg-light text-secondary border';
                    $targetUrl = (string) ($ev['target_url'] ?? '');
                  ?>
                  <div class="py-1 border-bottom border-light">
                    <span class="badge <?= badgeClassByStatus((string) ($ev['status'] ?? '')) ?> me-1"><?= htmlspecialchars((string) ($ev['status'] ?? '')) ?></span>
                    <span class="badge <?= $srcBadgeClass ?> me-1"><?= htmlspecialchars((string) ($ev['source_label'] ?? '')) ?></span>
                    <?php if (!empty($ev['ref_code'])): ?>
                      <span class="badge bg-light text-dark border me-1"><?= htmlspecialchars((string) ($ev['ref_code'] ?? '')) ?></span>
                    <?php endif; ?>
                    <?php if ($targetUrl !== ''): ?>
                      <a href="<?= htmlspecialchars($targetUrl, ENT_QUOTES, 'UTF-8') ?>" class="fw-semibold text-decoration-none">
                        <?= htmlspecialchars((string) ($ev['title'] ?? '')) ?>
                      </a>
                    <?php else: ?>
                      <strong><?= htmlspecialchars((string) ($ev['title'] ?? '')) ?></strong>
                    <?php endif; ?>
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
                <?php if ($hasAllBranches): ?>
                  <option value="">ส่วนกลาง / ทุกสาขา</option>
                <?php endif; ?>
                <?php foreach ($branches as $br): ?>
                  <option value="<?= htmlspecialchars((string) $br['id']) ?>">
                    <?= htmlspecialchars((string) ($br['name'] ?? $br['code'] ?? '')) ?>
                  </option>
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
