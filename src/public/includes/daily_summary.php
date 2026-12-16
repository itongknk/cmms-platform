<?php
declare(strict_types=1);

function dsGetPdo(): PDO
{
    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        return $GLOBALS['pdo'];
    }

    $bootFile = '/var/www/html/public/includes/bootstrap.php';
    if (file_exists($bootFile) && !function_exists('db')) {
        try {
            require_once $bootFile;
        } catch (Throwable $e) {
            // ข้ามหาก bootstrap มีโค้ดส่วนหน้าเว็บที่ไม่จำเป็นสำหรับ CLI แล้วใช้ฟังก์ชัน/env ที่มี
        }
    }

    if (function_exists('db')) {
        $pdo = db();
        if ($pdo instanceof PDO) {
            $GLOBALS['pdo'] = $pdo;
            return $pdo;
        }
    }

    $readVal = static function (string $key, string $default = ''): string {
        if (function_exists('env_val')) {
            $v = env_val($key, $default);
            if ($v !== null && $v !== '') {
                return (string)$v;
            }
        }
        $env = getenv($key);
        if ($env !== false && $env !== '') {
            return (string)$env;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string)$_ENV[$key];
        }
        return $default;
    };

    $host = $readVal('DB_HOST', 'postgres');
    $port = $readVal('DB_PORT', '5432');
    $db   = $readVal('DB_DATABASE', 'cmmsdb');
    $user = $readVal('DB_USERNAME', 'tong');
    $pass = $readVal('DB_PASSWORD', '');

    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $db);
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $GLOBALS['pdo'] = $pdo;
    return $pdo;
}

function dsFetchMetrics(PDO $pdo, array $schedule, string $summaryDate): array
{
    $scopeType      = (string)($schedule['scope_type'] ?? 'all');
    $scopeValue     = $schedule['scope_value'] !== null && (string)$schedule['scope_value'] !== ''
        ? (string)$schedule['scope_value']
        : null;
    $highlightLimit = max(1, min(30, (int)($schedule['highlight_limit'] ?? 5)));
    $tz             = (string)($schedule['timezone'] ?? 'Asia/Bangkok');

    $sql = <<<'SQL'
WITH params AS (
    SELECT
        :tz::text AS tz,
        :summary_date::date AS target_date,
        :scope_type::text AS scope_type,
        :scope_value::text AS scope_value,
        :highlight_limit::int AS highlight_limit
),
bounds AS (
    SELECT
        p.tz,
        p.target_date,
        p.scope_type,
        p.scope_value,
        p.highlight_limit,
        (p.target_date::timestamp AT TIME ZONE p.tz) AS day_start,
        ((p.target_date + 1)::timestamp AT TIME ZONE p.tz) AS day_end
    FROM params p
),
scoped_wo AS (
    SELECT
        wo.*,
        a.asset_code,
        a.name AS asset_name
    FROM public.work_orders wo
    CROSS JOIN bounds b
    LEFT JOIN public.assets a
        ON a.id = wo.asset_id
       AND a.deleted_at IS NULL
    WHERE wo.deleted_at IS NULL
      AND (:org_id::text IS NULL OR :org_id::text = '' OR wo.organization_id::text = :org_id::text)
      AND (
          b.scope_type = 'all'
          OR (b.scope_type = 'service_domain' AND wo.service_domain = b.scope_value)
          OR (b.scope_type = 'branch' AND wo.branch_id::text = b.scope_value)
          OR (b.scope_type = 'assignee' AND wo.assigned_user_id::text = b.scope_value)
      )
),
counts AS (
    SELECT
        COUNT(*) FILTER (
            WHERE wo.created_at >= b.day_start
              AND wo.created_at < b.day_end
              AND wo.status NOT IN ('draft', 'cancelled', 'rejected')
        )::int AS opened_today,
        COUNT(*) FILTER (
            WHERE wo.status IN ('completed', 'verified', 'closed')
              AND COALESCE(wo.closed_at, wo.completed_at, wo.updated_at) >= b.day_start
              AND COALESCE(wo.closed_at, wo.completed_at, wo.updated_at) < b.day_end
        )::int AS closed_today,
        COUNT(*) FILTER (
            WHERE wo.status IN ('approved', 'assigned', 'in_progress', 'on_hold')
        )::int AS in_progress_total,
        COUNT(*) FILTER (
            WHERE wo.status NOT IN ('draft', 'completed', 'verified', 'closed', 'cancelled', 'rejected')
        )::int AS backlog_open_total,
        COUNT(*) FILTER (
            WHERE wo.status NOT IN ('draft', 'completed', 'verified', 'closed', 'cancelled', 'rejected')
              AND wo.created_at < b.day_start
        )::int AS carried_over_count,
        COUNT(*) FILTER (
            WHERE wo.status NOT IN ('draft', 'completed', 'verified', 'closed', 'cancelled', 'rejected')
              AND (
                  wo.priority IN ('high', 'critical')
                  OR (wo.due_at IS NOT NULL AND wo.due_at < NOW())
              )
        )::int AS urgent_or_overdue_count
    FROM scoped_wo wo
    CROSS JOIN bounds b
),
highlights AS (
    SELECT
        wo.wo_number,
        wo.title,
        wo.status,
        wo.priority,
        wo.service_domain,
        wo.due_at,
        wo.created_at,
        wo.asset_code,
        wo.asset_name,
        CASE
            WHEN wo.priority = 'critical' THEN 1
            WHEN wo.due_at IS NOT NULL AND wo.due_at < NOW() THEN 2
            WHEN wo.priority = 'high' THEN 3
            ELSE 4
        END AS rank_order
    FROM scoped_wo wo
    WHERE wo.status NOT IN ('draft', 'completed', 'verified', 'closed', 'cancelled', 'rejected')
    ORDER BY rank_order ASC, wo.due_at ASC NULLS LAST, wo.created_at ASC
    LIMIT (SELECT highlight_limit FROM bounds)
)
SELECT jsonb_build_object(
    'summary_date', (SELECT target_date FROM bounds),
    'scope_type', (SELECT scope_type FROM bounds),
    'scope_value', (SELECT scope_value FROM bounds),
    'opened_today', c.opened_today,
    'closed_today', c.closed_today,
    'in_progress_total', c.in_progress_total,
    'backlog_open_total', c.backlog_open_total,
    'carried_over_count', c.carried_over_count,
    'urgent_or_overdue_count', c.urgent_or_overdue_count,
    'total_active_signal', (c.opened_today + c.closed_today + c.backlog_open_total),
    'highlights', COALESCE((
        SELECT jsonb_agg(
            jsonb_build_object(
                'wo_number', h.wo_number,
                'title', h.title,
                'status', h.status,
                'priority', h.priority,
                'service_domain', h.service_domain,
                'asset_code', h.asset_code,
                'asset_name', h.asset_name,
                'due_at', h.due_at
            )
            ORDER BY h.rank_order ASC, h.due_at ASC NULLS LAST, h.created_at ASC
        )
        FROM highlights h
    ), '[]'::jsonb)
) AS metrics_json
FROM counts c;
SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':tz', $tz, PDO::PARAM_STR);
    $stmt->bindValue(':summary_date', $summaryDate, PDO::PARAM_STR);
    $stmt->bindValue(':scope_type', $scopeType, PDO::PARAM_STR);
    if ($scopeValue === null) {
        $stmt->bindValue(':scope_value', null, PDO::PARAM_NULL);
    } else {
        $stmt->bindValue(':scope_value', $scopeValue, PDO::PARAM_STR);
    }
    $orgVal = isset($schedule['organization_id']) && trim((string)$schedule['organization_id']) !== '' ? trim((string)$schedule['organization_id']) : null;
    $stmt->bindValue(':org_id', $orgVal, $orgVal === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindValue(':highlight_limit', $highlightLimit, PDO::PARAM_INT);
    $stmt->execute();

    $raw = (string)$stmt->fetchColumn();
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function dsBuildMessage(array $schedule, array $metrics, string $appBaseUrl = ''): string
{
    $name       = (string)($schedule['name'] ?? 'สรุปงานรายวัน');
    $date       = (string)($metrics['summary_date'] ?? date('Y-m-d'));
    $opened     = (int)($metrics['opened_today'] ?? 0);
    $closed     = (int)($metrics['closed_today'] ?? 0);
    $inProg     = (int)($metrics['in_progress_total'] ?? 0);
    $backlog    = (int)($metrics['backlog_open_total'] ?? 0);
    $urgent     = (int)($metrics['urgent_or_overdue_count'] ?? 0);
    $highlights = is_array($metrics['highlights'] ?? null) ? $metrics['highlights'] : [];

    $lines = [
        "📋 {$name} ({$date})",
        "• เปิดใหม่วันนี้: {$opened} | ปิด/เสร็จวันนี้: {$closed}",
        "• กำลังทำ: {$inProg} | ค้างสะสม: {$backlog} (ด่วน/เลยกำหนด: {$urgent})",
    ];

    if ($highlights !== []) {
        $lines[] = "";
        $lines[] = "🔎 ไฮไลต์งานค้าง:";
        foreach ($highlights as $h) {
            $woNo  = (string)($h['wo_number'] ?? '-');
            $title = mb_strimwidth((string)($h['title'] ?? ''), 0, 42, '…', 'UTF-8');
            $prio  = strtoupper((string)($h['priority'] ?? 'normal'));
            $asset = trim((string)($h['asset_code'] ?? ''));
            $tag   = $asset !== '' ? " [{$asset}]" : '';
            $lines[] = "- {$woNo} ({$prio}){$tag} {$title}";
        }
        $more = max(0, $backlog - count($highlights));
        if ($more > 0) {
            $lines[] = "…และค้างอีก {$more} รายการ";
        }
    }

    if ($appBaseUrl !== '') {
        $lines[] = "";
        $lines[] = "ดูรายการ: " . rtrim($appBaseUrl, '/') . "/work_orders.php";
    }

    return implode("\n", $lines);
}

function dsDispatchMessage(array $schedule, string $message): array
{
    $targetRef = trim((string)($schedule['target_ref'] ?? ''));
    $orgId = trim((string)($schedule['organization_id'] ?? ''));
    $branchId = trim((string)($schedule['branch_id'] ?? ''));
    $scheduleId = trim((string)($schedule['id'] ?? ''));
    $targetType = trim((string)($schedule['target_type'] ?? 'group'));
    $traceId = function_exists('cmms_trace_id')
        ? cmms_trace_id()
        : ('trc_' . bin2hex(random_bytes(8)));

    $notifyFile = __DIR__ . '/line_notify.php';
    if (file_exists($notifyFile)) {
        require_once $notifyFile;
    }

    if ($targetRef === '') {
        if (function_exists('cmms_log_line_dispatch')) {
            cmms_log_line_dispatch([
                'trace_id'        => $traceId,
                'organization_id' => $orgId,
                'branch_id'       => $branchId,
                'event_type'      => 'daily_summary',
                'entity_type'     => 'daily_summary_schedules',
                'entity_id'       => $scheduleId,
                'target_type'     => $targetType !== '' ? $targetType : 'group',
                'line_target_id'  => '',
                'message_type'    => 'flex',
                'alt_text'        => mb_substr(preg_replace('/\s+/u', ' ', trim($message)), 0, 400, 'UTF-8'),
                'http_status'     => 0,
                'ok'              => false,
                'skipped'         => false,
                'error_message'   => 'target_ref is empty',
            ]);
        }
        return ['ok' => false, 'external_ref' => null, 'error' => 'target_ref is empty'];
    }

    $altText = mb_substr(preg_replace('/\s+/u', ' ', trim($message)), 0, 400, 'UTF-8');
    $flexMsg = function_exists('cmms_text_to_flex_message')
        ? cmms_text_to_flex_message($message, $altText !== '' ? $altText : 'สรุปรายวันระบบ CMMS', '#0d6efd')
        : null;

    if (function_exists('line_push_message') && is_array($flexMsg)) {
        $pushRes = line_push_message($orgId, $targetRef, [$flexMsg]);
        $fallbackUsed = false;
        $sentType = 'flex';

        if (empty($pushRes['ok']) && trim($message) !== '') {
            $fbRes = line_push_message($orgId, $targetRef, [
                ['type' => 'text', 'text' => mb_substr($message, 0, 4900, 'UTF-8')],
            ]);
            if (!empty($fbRes['ok'])) {
                $pushRes = $fbRes;
                $fallbackUsed = true;
                $sentType = 'text';
            }
        }

        $reqId = '';
        if (!empty($pushRes['response']) && is_string($pushRes['response'])) {
            $decoded = json_decode($pushRes['response'], true);
            if (is_array($decoded) && !empty($decoded['requestId'])) {
                $reqId = (string)$decoded['requestId'];
            }
        }

        if (function_exists('cmms_log_line_dispatch')) {
            cmms_log_line_dispatch([
                'trace_id'        => $traceId,
                'organization_id' => $orgId,
                'branch_id'       => $branchId,
                'event_type'      => 'daily_summary',
                'entity_type'     => 'daily_summary_schedules',
                'entity_id'       => $scheduleId,
                'target_type'     => $targetType !== '' ? $targetType : 'group',
                'line_target_id'  => $targetRef,
                'message_type'    => $sentType,
                'fallback_used'   => $fallbackUsed,
                'alt_text'        => $altText,
                'payload'         => $flexMsg,
                'http_status'     => (int)($pushRes['http'] ?? 0),
                'ok'              => !empty($pushRes['ok']),
                'skipped'         => !empty($pushRes['skipped']),
                'external_ref'    => $reqId !== '' ? $reqId : null,
                'response'        => $pushRes['response'] ?? null,
                'error_message'   => (string)($pushRes['error'] ?? ''),
            ]);
        }

        return [
            'ok'           => !empty($pushRes['ok']),
            'external_ref' => $reqId !== '' ? $reqId : null,
            'error'        => (string)($pushRes['error'] ?? ''),
        ];
    }

    // รองรับการเรียกใช้งานฟังก์ชันส่งข้อความของโปรเจกต์หากมีอยู่แล้ว
    foreach (['sendLineGroupText', 'sendLineTextMessage', 'linePushText'] as $fn) {
        if (function_exists($fn)) {
            $res = $fn($targetRef, $message);
            $ok = is_array($res) ? (bool)($res['ok'] ?? $res['success'] ?? false) : (bool)$res;
            $extRef = is_array($res) ? (string)($res['message_id'] ?? $res['request_id'] ?? '') : '';
            $errMsg = is_array($res) ? (string)($res['error'] ?? $res['message'] ?? '') : ($ok ? '' : 'Send returned false');
            if (function_exists('cmms_log_line_dispatch')) {
                cmms_log_line_dispatch([
                    'trace_id'        => $traceId,
                    'organization_id' => $orgId,
                    'branch_id'       => $branchId,
                    'event_type'      => 'daily_summary',
                    'entity_type'     => 'daily_summary_schedules',
                    'entity_id'       => $scheduleId,
                    'target_type'     => $targetType !== '' ? $targetType : 'group',
                    'line_target_id'  => $targetRef,
                    'message_type'    => 'text',
                    'fallback_used'   => true,
                    'alt_text'        => $altText,
                    'http_status'     => $ok ? 200 : 0,
                    'ok'              => $ok,
                    'skipped'         => false,
                    'external_ref'    => $extRef !== '' ? $extRef : null,
                    'error_message'   => $errMsg,
                ]);
            }
            if (is_array($res)) {
                return [
                    'ok'           => $ok,
                    'external_ref' => $extRef,
                    'error'        => $errMsg,
                ];
            }
            return ['ok' => $ok, 'external_ref' => null, 'error' => $errMsg];
        }
    }

    // Fallback ส่งตรงผ่าน LINE Messaging API Push เมื่อมี LINE_CHANNEL_ACCESS_TOKEN
    $token = getenv('LINE_CHANNEL_ACCESS_TOKEN') ?: (defined('LINE_CHANNEL_ACCESS_TOKEN') ? LINE_CHANNEL_ACCESS_TOKEN : '');
    if ($token !== '') {
        $messagesPayload = is_array($flexMsg)
            ? [$flexMsg]
            : [['type' => 'text', 'text' => mb_substr($message, 0, 4900, 'UTF-8')]];
        $ch = curl_init('https://api.line.me/v2/bot/message/push');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $token,
            ],
            CURLOPT_POSTFIELDS     => json_encode([
                'to'       => $targetRef,
                'messages' => $messagesPayload,
            ], JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT        => 15,
        ]);
        $rawBody  = curl_exec($ch);
        $curlErr  = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($curlErr !== '') {
            if (function_exists('cmms_log_line_dispatch')) {
                cmms_log_line_dispatch([
                    'trace_id'        => $traceId,
                    'organization_id' => $orgId,
                    'branch_id'       => $branchId,
                    'event_type'      => 'daily_summary',
                    'entity_type'     => 'daily_summary_schedules',
                    'entity_id'       => $scheduleId,
                    'target_type'     => $targetType !== '' ? $targetType : 'group',
                    'line_target_id'  => $targetRef,
                    'message_type'    => is_array($flexMsg) ? 'flex' : 'text',
                    'alt_text'        => $altText,
                    'payload'         => is_array($flexMsg) ? $flexMsg : null,
                    'http_status'     => $httpCode,
                    'ok'              => false,
                    'skipped'         => false,
                    'error_message'   => 'cURL error: ' . $curlErr,
                ]);
            }
            return ['ok' => false, 'external_ref' => null, 'error' => 'cURL error: ' . $curlErr];
        }
        $reqId = '';
        if (is_string($rawBody) && $rawBody !== '') {
            $json = json_decode($rawBody, true);
            if (is_array($json) && isset($json['requestId'])) {
                $reqId = (string)$json['requestId'];
            }
        }
        $ok = ($httpCode >= 200 && $httpCode < 300);
        $errMsg = $ok ? '' : "LINE HTTP {$httpCode}: {$rawBody}";
        if (function_exists('cmms_log_line_dispatch')) {
            cmms_log_line_dispatch([
                'trace_id'        => $traceId,
                'organization_id' => $orgId,
                'branch_id'       => $branchId,
                'event_type'      => 'daily_summary',
                'entity_type'     => 'daily_summary_schedules',
                'entity_id'       => $scheduleId,
                'target_type'     => $targetType !== '' ? $targetType : 'group',
                'line_target_id'  => $targetRef,
                'message_type'    => is_array($flexMsg) ? 'flex' : 'text',
                'alt_text'        => $altText,
                'payload'         => is_array($flexMsg) ? $flexMsg : null,
                'http_status'     => $httpCode,
                'ok'              => $ok,
                'skipped'         => false,
                'external_ref'    => $reqId !== '' ? $reqId : null,
                'response'        => is_string($rawBody) ? $rawBody : null,
                'error_message'   => $errMsg,
            ]);
        }
        if ($ok) {
            return ['ok' => true, 'external_ref' => $reqId ?: null, 'error' => ''];
        }
        return ['ok' => false, 'external_ref' => $reqId ?: null, 'error' => $errMsg];
    }

    if (function_exists('cmms_log_line_dispatch')) {
        cmms_log_line_dispatch([
            'trace_id'        => $traceId,
            'organization_id' => $orgId,
            'branch_id'       => $branchId,
            'event_type'      => 'daily_summary',
            'entity_type'     => 'daily_summary_schedules',
            'entity_id'       => $scheduleId,
            'target_type'     => $targetType !== '' ? $targetType : 'group',
            'line_target_id'  => $targetRef,
            'message_type'    => is_array($flexMsg) ? 'flex' : 'text',
            'alt_text'        => $altText,
            'http_status'     => 0,
            'ok'              => false,
            'skipped'         => false,
            'error_message'   => 'No LINE sender function or LINE_CHANNEL_ACCESS_TOKEN configured',
        ]);
    }

    return [
        'ok'           => false,
        'external_ref' => null,
        'error'        => 'No LINE sender function or LINE_CHANNEL_ACCESS_TOKEN configured',
    ];
}
function dsRunSchedule(
    PDO $pdo,
    array $schedule,
    string $triggerType = 'auto',
    bool $dryRun = false,
    string $appBaseUrl = '',
    ?string $overrideDate = null
): array {
    $scheduleId = (int)$schedule['id'];
    $tz         = (string)($schedule['timezone'] ?? 'Asia/Bangkok');
    $dtNow      = new DateTimeImmutable('now', new DateTimeZone($tz));
    $summaryDate = $overrideDate ?: $dtNow->format('Y-m-d');
    $dtTarget   = new DateTimeImmutable($summaryDate . ' ' . $dtNow->format('H:i:s'), new DateTimeZone($tz));
    $weekday    = (int)$dtTarget->format('N'); // 1=Mon .. 7=Sun

    if ($triggerType === 'auto' && ($schedule['day_mode'] ?? 'all_days') === 'weekdays_only' && $weekday >= 6) {
        return [
            'status'          => 'skipped_weekend',
            'summary_date'    => $summaryDate,
            'message_preview' => '',
        ];
    }

    $metrics = dsFetchMetrics($pdo, $schedule, $summaryDate);
    $message = dsBuildMessage($schedule, $metrics, $appBaseUrl);

    if ($dryRun) {
        return [
            'status'          => 'dry_run',
            'summary_date'    => $summaryDate,
            'metrics'         => $metrics,
            'message_preview' => $message,
        ];
    }

    $metricsJson = json_encode($metrics, JSON_UNESCAPED_UNICODE);

    if ($triggerType === 'auto') {
        $sql = <<<'SQL'
INSERT INTO public.daily_summary_logs
    (schedule_id, summary_date, trigger_type, status, metrics_json, message_preview, attempt_count)
VALUES
    (:schedule_id, :summary_date, 'auto', 'sending', :metrics_json::jsonb, :message_preview, 1)
ON CONFLICT (schedule_id, summary_date) WHERE trigger_type = 'auto'
DO UPDATE SET
    status = 'sending',
    metrics_json = EXCLUDED.metrics_json,
    message_preview = EXCLUDED.message_preview,
    error_message = NULL,
    attempt_count = public.daily_summary_logs.attempt_count + 1,
    updated_at = NOW()
WHERE public.daily_summary_logs.status = 'failed'
   OR (public.daily_summary_logs.status = 'sending' AND public.daily_summary_logs.updated_at < NOW() - INTERVAL '15 minutes')
RETURNING id
SQL;
        $ins = $pdo->prepare($sql);
        $ins->execute([
            ':schedule_id'     => $scheduleId,
            ':summary_date'    => $summaryDate,
            ':metrics_json'    => $metricsJson,
            ':message_preview' => $message,
        ]);
        $logId = $ins->fetchColumn();
        if ($logId === false || $logId === null) {
            return [
                'status'          => 'already_handled',
                'summary_date'    => $summaryDate,
                'metrics'         => $metrics,
                'message_preview' => $message,
            ];
        }
    } else {
        $ins = $pdo->prepare("
            INSERT INTO public.daily_summary_logs
                (schedule_id, summary_date, trigger_type, status, metrics_json, message_preview, attempt_count)
            VALUES
                (:schedule_id, :summary_date, :trigger_type, 'sending', :metrics_json::jsonb, :message_preview, 1)
            RETURNING id
        ");
        $ins->execute([
            ':schedule_id'     => $scheduleId,
            ':summary_date'    => $summaryDate,
            ':trigger_type'    => $triggerType,
            ':metrics_json'    => $metricsJson,
            ':message_preview' => $message,
        ]);
        $logId = $ins->fetchColumn();
    }

    $logId = (int)$logId;

    if (!empty($schedule['skip_if_empty']) && (int)($metrics['total_active_signal'] ?? 0) === 0) {
        $pdo->prepare("
            UPDATE public.daily_summary_logs
            SET status = 'skipped', updated_at = NOW()
            WHERE id = :id
        ")->execute([':id' => $logId]);

        return [
            'status'          => 'skipped',
            'log_id'          => $logId,
            'summary_date'    => $summaryDate,
            'metrics'         => $metrics,
            'message_preview' => $message,
        ];
    }

    $send = dsDispatchMessage($schedule, $message);
    if (!empty($send['ok'])) {
        $pdo->prepare("
            UPDATE public.daily_summary_logs
            SET status = 'sent',
                external_ref = :external_ref,
                error_message = NULL,
                sent_at = NOW(),
                updated_at = NOW()
            WHERE id = :id
        ")->execute([
            ':id'           => $logId,
            ':external_ref' => ($send['external_ref'] ?? '') !== '' ? (string)$send['external_ref'] : null,
        ]);

        return [
            'status'          => 'sent',
            'log_id'          => $logId,
            'summary_date'    => $summaryDate,
            'message_preview' => $message,
        ];
    }

    $errText = mb_strimwidth((string)($send['error'] ?? 'Send failed'), 0, 1000, '…', 'UTF-8');
    $pdo->prepare("
        UPDATE public.daily_summary_logs
        SET status = 'failed',
            error_message = :err,
            updated_at = NOW()
        WHERE id = :id
    ")->execute([
        ':id'  => $logId,
        ':err' => $errText,
    ]);

    return [
        'status'          => 'failed',
        'log_id'          => $logId,
        'summary_date'    => $summaryDate,
        'error'           => $errText,
        'message_preview' => $message,
    ];
}
