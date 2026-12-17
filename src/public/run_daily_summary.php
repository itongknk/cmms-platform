<?php
declare(strict_types=1);

$candidates = [
    __DIR__ . '/includes/daily_summary.php',
    __DIR__ . '/../public/includes/daily_summary.php',
    '/var/www/html/public/includes/daily_summary.php',
];
$loaded = false;
foreach ($candidates as $path) {
    if (file_exists($path)) {
        require_once $path;
        $loaded = true;
        break;
    }
}
if (!$loaded) {
    fwrite(STDERR, "Cannot find daily_summary.php\n");
    exit(1);
}

if (PHP_SAPI !== 'cli') {
    $bootCand = __DIR__ . '/includes/bootstrap.php';
    if (is_file($bootCand)) {
        require_once $bootCand;
    }
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $webUser = function_exists('current_user') && is_array(current_user())
        ? current_user()
        : (is_array($_SESSION['cmms_user'] ?? null) ? $_SESSION['cmms_user'] : []);
    $isAdm = !empty($webUser['is_platform_admin'])
        || !empty($_SESSION['is_platform_admin'])
        || (function_exists('can') && can('org.manage'));
    if (!$isAdm) {
        http_response_code(403);
        exit("Forbidden: CLI or authorized administrator required\n");
    }
}

$dryRun       = false;
$checkDue     = false;
$scheduleCode = null;
$triggerType  = 'auto';
$overrideDate = null;
$appBaseUrl   = getenv('APP_BASE_URL') ?: '';

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif ($arg === '--check-due') {
        $checkDue = true;
    } elseif (str_starts_with($arg, '--schedule=')) {
        $scheduleCode = substr($arg, strlen('--schedule='));
    } elseif (str_starts_with($arg, '--trigger=')) {
        $triggerType = substr($arg, strlen('--trigger='));
    } elseif (str_starts_with($arg, '--date=')) {
        $overrideDate = substr($arg, strlen('--date='));
    } elseif (str_starts_with($arg, '--base-url=')) {
        $appBaseUrl = substr($arg, strlen('--base-url='));
    }
}

$pdo = dsGetPdo();

if ($scheduleCode !== null && $scheduleCode !== '') {
    $stmt = $pdo->prepare("SELECT * FROM public.daily_summary_schedules WHERE code = :code LIMIT 1");
    $stmt->execute([':code' => $scheduleCode]);
    $row = $stmt->fetch();
    if (!$row) {
        fwrite(STDERR, "Schedule not found: {$scheduleCode}\n");
        exit(1);
    }
    $res = dsRunSchedule($pdo, $row, $triggerType, $dryRun, $appBaseUrl, $overrideDate);
    echo json_encode(['code' => $scheduleCode, 'result' => $res], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    exit(0);
}

if ($checkDue) {
    $stmt = $pdo->query("SELECT * FROM public.daily_summary_schedules WHERE is_enabled = TRUE ORDER BY send_time ASC, id ASC");
    $rows = $stmt->fetchAll();
    $results = [];

    foreach ($rows as $row) {
        $tz       = (string)($row['timezone'] ?? 'Asia/Bangkok');
        $dtNow    = new DateTimeImmutable('now', new DateTimeZone($tz));
        $nowTime  = $dtNow->format('H:i:s');
        $sendTime = (string)($row['send_time'] ?? '00:00:00');
        if (strlen($sendTime) === 5) {
            $sendTime .= ':00';
        }
        $todayDate = $overrideDate ?: $dtNow->format('Y-m-d');

        if ($nowTime < $sendTime) {
            $results[] = [
                'code'   => $row['code'],
                'status' => 'not_due_yet',
                'now'    => $nowTime,
                'target' => $sendTime,
            ];
            continue;
        }

        $chk = $pdo->prepare("
            SELECT status FROM public.daily_summary_logs
            WHERE schedule_id = :sid AND summary_date = :sdate AND trigger_type = 'auto'
            LIMIT 1
        ");
        $chk->execute([':sid' => (int)$row['id'], ':sdate' => $todayDate]);
        $existingStatus = $chk->fetchColumn();
        if (in_array($existingStatus, ['sent', 'skipped', 'sending'], true)) {
            $results[] = [
                'code'   => $row['code'],
                'status' => 'already_logged_' . $existingStatus,
                'date'   => $todayDate,
            ];
            continue;
        }

        $res = dsRunSchedule($pdo, $row, 'auto', $dryRun, $appBaseUrl, $overrideDate);
        $results[] = ['code' => $row['code'], 'result' => $res];
    }

    echo json_encode(['checked_at' => date('c'), 'results' => $results], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    exit(0);
}

$stmt = $pdo->query("SELECT * FROM public.daily_summary_schedules WHERE is_enabled = TRUE ORDER BY send_time ASC, id ASC");
$results = [];
foreach ($stmt->fetchAll() as $row) {
    $results[] = [
        'code'   => $row['code'],
        'result' => dsRunSchedule($pdo, $row, $triggerType, $dryRun, $appBaseUrl, $overrideDate),
    ];
}
echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";