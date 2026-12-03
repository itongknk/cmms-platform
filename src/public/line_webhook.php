<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

function detect_webhook_scheme(): string
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return 'https';
    }

    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        $proto = strtolower(trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
        if ($proto === 'https' || $proto === 'http') {
            return $proto;
        }
    }

    if (!empty($_SERVER['HTTP_CF_VISITOR']) && strpos((string) $_SERVER['HTTP_CF_VISITOR'], '"https"') !== false) {
        return 'https';
    }

    if (!empty($_SERVER['HTTP_HOST']) && str_ends_with(strtolower((string) $_SERVER['HTTP_HOST']), '.trycloudflare.com')) {
        return 'https';
    }

    return 'http';
}

function resolve_line_access_token(?string $orgId): string
{
    $envToken = trim((string) env_val('LINE_CHANNEL_ACCESS_TOKEN', ''));
    if ($envToken !== '') {
        return $envToken;
    }

    if ($orgId !== null && $orgId !== '' && function_exists('get_setting')) {
        $dbToken = trim((string) get_setting($orgId, 'line_channel_access_token', ''));
        if ($dbToken !== '') {
            return $dbToken;
        }
    }

    if (function_exists('db')) {
        try {
            $stmt = db()->query('SELECT id FROM organizations WHERE deleted_at IS NULL ORDER BY created_at ASC LIMIT 1');
            $firstOrgId = (string) ($stmt->fetchColumn() ?: '');
            if ($firstOrgId !== '' && function_exists('get_setting')) {
                return trim((string) get_setting($firstOrgId, 'line_channel_access_token', ''));
            }
        } catch (Throwable $e) {
        }
    }

    return '';
}

function detect_flexible_intent(string $rawText): ?string
{
    $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $rawText)));
    if ($text === '') {
        return null;
    }

    $loginExact = ['เข้าระบบ', 'เข้าสู่ระบบ', 'ล็อกอิน', 'login', 'ลงทะเบียน', 'สมัคร', 'สมัครสมาชิก', 'ผูกบัญชี'];
    if (
        in_array($text, $loginExact, true)
        || mb_strpos($text, 'เข้าระบบ') !== false
        || mb_strpos($text, 'เข้าสู่ระบบ') !== false
        || mb_strpos($text, 'ลงทะเบียน') !== false
    ) {
        return 'login';
    }

    $repairExact = ['แจ้งซ่อม', 'แจ้ง', 'ซ่อม', 'ใบแจ้งซ่อม', 'work order', 'work_orders', 'ซ่อมด่วน', 'แจ้งซ่อมด่วน', 'เมนู', 'help', 'ช่วยเหลือ'];
    if (in_array($text, $repairExact, true)) {
        return 'repair';
    }

    if (mb_strpos($text, 'แจ้งซ่อม') !== false) {
        return 'repair';
    }

    if (mb_strpos($text, 'แจ้ง') === 0 && mb_strlen($text) <= 30) {
        return 'repair';
    }

    return null;
}

function send_line_reply_text(string $replyToken, string $accessToken, string $text, ?string &$errDetail = null): bool
{
    if ($replyToken === '' || $accessToken === '' || $text === '') {
        $errDetail = 'empty params';
        return false;
    }

    $ch = curl_init('https://api.line.me/v2/bot/message/reply');
    if ($ch === false) {
        $errDetail = 'curl_init failed';
        return false;
    }

    $payload = json_encode([
        'replyToken' => $replyToken,
        'messages' => [
            [
                'type' => 'text',
                'text' => mb_substr($text, 0, 5000),
            ],
        ],
    ], JSON_UNESCAPED_UNICODE);

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken,
        ],
        CURLOPT_POSTFIELDS => (string) $payload,
        CURLOPT_TIMEOUT => 10,
    ]);

    $resp = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode < 200 || $httpCode >= 300) {
        $errDetail = "HTTP {$httpCode} curl_err={$curlErr} body=" . (string) $resp;
        return false;
    }

    return true;
}

$channelSecret = env_val('LINE_CHANNEL_SECRET', '');
$signature = (string) ($_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '');
$rawBody = (string) file_get_contents('php://input');
if ($rawBody !== '') {
    @file_put_contents('/tmp/last_line_webhook.json', $rawBody);
}

if ($channelSecret === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'LINE_CHANNEL_SECRET is not configured']);
    exit;
}

$expectedSignature = base64_encode(hash_hmac('sha256', $rawBody, $channelSecret, true));
if ($signature === '' || !hash_equals($expectedSignature, $signature)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Invalid signature']);
    exit;
}

$payload = json_decode($rawBody, true);
if (!is_array($payload) || !isset($payload['events']) || !is_array($payload['events'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid payload']);
    exit;
}

$processed = 0;
$skippedDuplicate = 0;
$replied = 0;

$scheme = detect_webhook_scheme();
$host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost:8080');
$baseUrl = $scheme . '://' . $host;
$workOrdersUrl = $baseUrl . '/work_orders.php';
$lineLoginUrl = $baseUrl . '/login.php?action=line_login';

foreach ($payload['events'] as $event) {
    if (!is_array($event)) {
        continue;
    }

    $eventId = (string) ($event['webhookEventId'] ?? '');
    if ($eventId !== '') {
        $dedupKey = 'line:webhook:event:' . $eventId;
        $setNx = redis_command(['SET', $dedupKey, '1', 'NX', 'EX', '86400']);
        if (!$setNx['ok'] || $setNx['message'] !== 'OK') {
            $skippedDuplicate++;
            @file_put_contents('/tmp/last_line_debug.txt', "duplicate eventId={$eventId}\n", FILE_APPEND);
            continue;
        }
    }

    $eventType = (string) ($event['type'] ?? 'unknown');
    $lineUserId = (string) ($event['source']['userId'] ?? '');

    $matchedUserId = null;
    $matchedOrgId = null;
    if ($lineUserId !== '') {
        try {
            $uStmt = db()->prepare(
                'SELECT id, organization_id
                 FROM users
                 WHERE line_user_id = :luid AND deleted_at IS NULL AND status = 'active'
                 LIMIT 1'
            );
            $uStmt->execute(['luid' => $lineUserId]);
            $uRow = $uStmt->fetch();
            if ($uRow) {
                $matchedUserId = (string) $uRow['id'];
                $matchedOrgId = (string) $uRow['organization_id'];
            }
        } catch (Throwable $e) {
            @file_put_contents('/tmp/last_line_debug.txt', 'db error: ' . $e->getMessage() . "\n", FILE_APPEND);
        }
    }

    try {
        write_audit(
            $matchedOrgId,
            null,
            $matchedUserId,
            'line.webhook.' . $eventType,
            'line_events',
            null,
            [],
            [
                'webhookEventId' => $eventId !== '' ? $eventId : null,
                'lineUserId' => $lineUserId !== '' ? $lineUserId : null,
                'type' => $eventType,
            ]
        );
    } catch (Throwable $e) {
        @file_put_contents('/tmp/last_line_debug.txt', 'audit error: ' . $e->getMessage() . "\n", FILE_APPEND);
    }

    $msgType = (string) ($event['message']['type'] ?? '');
    $rawText = (string) ($event['message']['text'] ?? '');
    $replyToken = (string) ($event['replyToken'] ?? '');
    $intent = ($eventType === 'message' && $msgType === 'text') ? detect_flexible_intent($rawText) : null;

    if ($replyToken !== '' && ($eventType === 'follow' || $intent !== null)) {
        $accessToken = resolve_line_access_token($matchedOrgId);
        if ($accessToken !== '') {
            if ($eventType === 'follow') {
                if ($matchedUserId === null) {
                    $replyText = "ยินดีต้อนรับสู่ระบบแจ้งซ่อม CMMS ครับ 👋\n"
                        . "เริ่มต้นใช้งานง่ายๆ ใน 2 ขั้นตอน:\n"
                        . "1) กดลิงก์ด้านล่างเพื่อลงทะเบียน / ผูกบัญชี LINE ครั้งแรก\n"
                        . "2) เลือกสาขาและกดยืนยัน จากนั้นเปิดใบแจ้งซ่อมและรับแจ้งเตือนสถานะผ่านแชตนี้ได้ทันที\n\n"
                        . "👉 ลงทะเบียน / เข้าสู่ระบบด้วย LINE:\n" . $lineLoginUrl;
                } else {
                    $replyText = "ยินดีต้อนรับกลับมาครับ 👋 บัญชี LINE ของคุณผูกกับระบบ CMMS เรียบร้อยแล้ว\n"
                        . "สามารถเปิดใบแจ้งซ่อมได้ทันทีที่นี่ครับ:\n" . $workOrdersUrl;
                }
            } elseif ($intent === 'login' || $matchedUserId === null) {
                $replyText = "บัญชี LINE นี้ยังไม่ได้ลงทะเบียนหรือผูกกับระบบ CMMS\n"
                    . "กดลิงก์ด้านล่างเพื่อลงทะเบียนด้วย LINE (ใช้เวลาไม่ถึง 1 นาที) แล้วเริ่มแจ้งซ่อมได้ทันทีครับ:\n"
                    . $lineLoginUrl;
            } else {
                $replyText = "เปิดหน้าแจ้งซ่อมระบบ CMMS ได้ที่นี่ครับ:\n" . $workOrdersUrl;
            }

            $errDetail = null;
            if (send_line_reply_text($replyToken, $accessToken, $replyText, $errDetail)) {
                $replied++;
            } else {
                @file_put_contents('/tmp/last_line_debug.txt', 'reply failed: ' . (string) $errDetail . "\n", FILE_APPEND);
            }
        }
    }

    $processed++;
}

http_response_code(200);
echo json_encode([
    'ok' => true,
    'processed' => $processed,
    'skipped_duplicate' => $skippedDuplicate,
    'replied' => $replied,
], JSON_UNESCAPED_UNICODE);
