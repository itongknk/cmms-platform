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


function cmms_sanitize_utf8_text(string $text): string
{
    if ($text === '') {
        return '';
    }
    if (function_exists('mb_check_encoding') && !mb_check_encoding($text, 'UTF-8') && function_exists('mb_convert_encoding')) {
        $converted = @mb_convert_encoding($text, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-874, TIS-620');
        if (is_string($converted) && $converted !== '') {
            $text = $converted;
        }
    }
    $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
    return is_string($clean) ? trim($clean) : trim($text);
}

function cmms_handle_group_link_command(array $event, string $rawText, ?string $defaultOrgId, ?string $matchedUserId): ?array
{
    $trimmed = trim($rawText);
    if (!preg_match('/^\/?link\s+(LINK-[A-Z0-9]{4,16})$/i', $trimmed, $m)) {
        return null;
    }

    $code = strtoupper($m[1]);
    $source = is_array($event['source'] ?? null) ? $event['source'] : [];
    $sourceType = (string) ($source['type'] ?? '');
    $targetId = '';
    $channelType = 'group';

    if ($sourceType === 'group' && !empty($source['groupId'])) {
        $targetId = (string) $source['groupId'];
        $channelType = 'group';
    } elseif ($sourceType === 'room' && !empty($source['roomId'])) {
        $targetId = (string) $source['roomId'];
        $channelType = 'room';
    } else {
        return [
            'ok' => false,
            'message' => 'คำสั่งผูกกลุ่มต้องพิมพ์ภายใน "กลุ่ม LINE" ที่ดึงบอทเข้าไว้แล้วเท่านั้นครับ',
        ];
    }

    if (!function_exists('redis_command')) {
        return [
            'ok' => false,
            'message' => "ไม่สามารถเชื่อมต่อ Redis สำหรับตรวจสอบรหัส {$code} ได้ครับ",
        ];
    }

    $redisKey = 'cmms:line_link:' . $code;
    $getRes = redis_command(['GET', $redisKey]);
    $rawMeta = is_array($getRes) ? ($getRes['message'] ?? $getRes['value'] ?? $getRes['result'] ?? null) : null;
    if (!is_string($rawMeta) || $rawMeta === '') {
        return [
            'ok' => false,
            'message' => "ไม่พบรหัสผูกกลุ่ม {$code} หรือรหัสหมดอายุ (15 นาที) แล้ว กรุณาสร้างรหัสใหม่ที่หน้าจัดการกลุ่ม LINE ครับ",
        ];
    }

    $meta = json_decode($rawMeta, true);
    if (!is_array($meta)) {
        return [
            'ok' => false,
            'message' => "ข้อมูลรหัสผูกกลุ่ม {$code} ไม่ถูกต้อง กรุณาสร้างรหัสใหม่อีกครั้งครับ",
        ];
    }

    $orgId = trim((string) ($meta['organization_id'] ?? $defaultOrgId ?? ''));
    if ($orgId === '') {
        return [
            'ok' => false,
            'message' => "ไม่พบข้อมูลองค์กรของรหัส {$code} ครับ",
        ];
    }

    $branchId = !empty($meta['branch_id']) ? (string) $meta['branch_id'] : null;
    $serviceDomain = trim((string) ($meta['service_domain'] ?? 'all'));
    if ($serviceDomain === '') {
        $serviceDomain = 'all';
    }
    $label = cmms_sanitize_utf8_text((string) ($meta['label'] ?? ''));
    if ($label === '') {
        $label = 'กลุ่ม LINE (' . substr($targetId, 0, 8) . ')';
    }
    $linkedBy = !empty($meta['user_id']) ? (string) $meta['user_id'] : ($matchedUserId ?: null);

    $pdo = db();
    $findSql = 'SELECT id FROM line_channels WHERE organization_id = :org_id AND line_target_id = :target_id AND service_domain = :domain';
    $findParams = [
        ':org_id' => $orgId,
        ':target_id' => $targetId,
        ':domain' => $serviceDomain,
    ];
    if ($branchId === null) {
        $findSql .= ' AND branch_id IS NULL';
    } else {
        $findSql .= ' AND branch_id = :branch_id';
        $findParams[':branch_id'] = $branchId;
    }
    $findSql .= ' LIMIT 1';

    $findStmt = $pdo->prepare($findSql);
    $findStmt->execute($findParams);
    $existingId = $findStmt->fetchColumn();

    if ($existingId) {
        $updStmt = $pdo->prepare(
            'UPDATE line_channels
             SET channel_type = :channel_type,
                 channel_name = :channel_name,
                 is_active = TRUE,
                 linked_by = COALESCE(:linked_by, linked_by),
                 updated_at = NOW()
             WHERE id = :id'
        );
        $updStmt->execute([
            ':channel_type' => $channelType,
            ':channel_name' => $label,
            ':linked_by' => $linkedBy,
            ':id' => $existingId,
        ]);
    } else {
        $id = sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0x0fff) | 0x4000,
            random_int(0, 0x3fff) | 0x8000,
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff)
        );
        $insStmt = $pdo->prepare(
            'INSERT INTO line_channels
                (id, organization_id, branch_id, service_domain, channel_type, line_target_id, channel_name, is_active, linked_by, created_at, updated_at)
             VALUES
                (:id, :org_id, :branch_id, :domain, :channel_type, :target_id, :channel_name, TRUE, :linked_by, NOW(), NOW())'
        );
        $insStmt->execute([
            ':id' => $id,
            ':org_id' => $orgId,
            ':branch_id' => $branchId,
            ':domain' => $serviceDomain,
            ':channel_type' => $channelType,
            ':target_id' => $targetId,
            ':channel_name' => $label,
            ':linked_by' => $linkedBy,
        ]);
    }

    redis_command(['DEL', $redisKey]);

    $scopeText = $branchId ? 'เฉพาะสาขาที่เลือก' : 'ทุกสาขา / ส่วนกลาง';
    return [
        'ok' => true,
        'org_id' => $orgId,
        'message' => "✅ ผูกกลุ่ม LINE สำเร็จแล้ว\n"
            . "ชื่อช่อง: {$label}\n"
            . "สายงาน: {$serviceDomain}\n"
            . "ขอบเขต: {$scopeText}",
    ];
}

function cmms_suggest_domain_priority(string $rawText): array {
    $t = mb_strtolower(trim($rawText));
    $domain = 'facility';
    $domainLabel = 'Facility (อาคาร/แอร์/ไฟฟ้า)';

    $itKeys = ['เน็ต', 'wifi', 'ไวไฟ', 'คอม', 'pc', 'โน้ตบุ๊ก', 'laptop', 'pos', 'ปริ้นเตอร์', 'เครื่องพิมพ์', 'สแกน', 'กล้อง', 'cctv', 'เซิร์ฟเวอร์', 'server', 'ระบบ', 'โปรแกรม', 'login', 'ล็อกอิน', 'อีเมล', 'email', 'จอดำ', 'ค้าง', 'it'];
    $machKeys = ['เครื่องจักร', 'มอเตอร์', 'สายพาน', 'ปั๊ม', 'เครื่องตัด', 'เครื่องบด', 'cnc', 'ไฮดรอลิก', 'นิวเมติก', 'เกียร์', 'ลูกปืน', 'ไลน์ผลิต', 'เครื่องมือกล'];
    $fleetKeys = ['รถ', 'รถยนต์', 'รถกระบะ', 'รถบรรทุก', 'รถส่งของ', 'ยางรั่ว', 'แบตเตอรี่รถ', 'สตาร์ทไม่ติด', 'เบรก', 'ทะเบียน', 'น้ำมันรถ', 'ขนส่ง', 'fleet'];

    foreach ($itKeys as $k) {
        if ($k !== '' && mb_strpos($t, $k) !== false) {
            $domain = 'it';
            $domainLabel = 'IT (ไอที/POS/ระบบ)';
            break;
        }
    }
    if ($domain !== 'it') {
        foreach ($machKeys as $k) {
            if ($k !== '' && mb_strpos($t, $k) !== false) {
                $domain = 'machinery';
                $domainLabel = 'Machinery (เครื่องจักร)';
                break;
            }
        }
    }
    if ($domain !== 'it' && $domain !== 'machinery') {
        foreach ($fleetKeys as $k) {
            if ($k !== '' && mb_strpos($t, $k) !== false) {
                $domain = 'fleet';
                $domainLabel = 'Fleet (ยานพาหนะ/รถขนส่ง)';
                break;
            }
        }
    }

    $priority = 'normal';
    $priorityLabel = 'Normal (ปกติ)';
    $critKeys = ['ไฟไหม้', 'ควัน', 'ไฟช็อต', 'ระเบิด', 'แก๊สรั่ว', 'น้ำท่วม', 'อันตราย', 'หยุดทั้งระบบ', 'ล่ม', 'ฉุกเฉิน'];
    $highKeys = ['ด่วน', 'เร่งด่วน', 'เสีย', 'พัง', 'ใช้ไม่ได้', 'ดับ', 'รั่ว', 'ค้าง', 'ติดขัด', 'ช้ามาก'];

    foreach ($critKeys as $k) {
        if ($k !== '' && mb_strpos($t, $k) !== false) {
            $priority = 'critical';
            $priorityLabel = 'Critical (เร่งด่วนสูงสุด)';
            break;
        }
    }
    if ($priority !== 'critical') {
        foreach ($highKeys as $k) {
            if ($k !== '' && mb_strpos($t, $k) !== false) {
                $priority = 'high';
                $priorityLabel = 'High (สูง)';
                break;
            }
        }
    }

    return [
        'service_domain' => $domain,
        'domain_label' => $domainLabel,
        'priority' => $priority,
        'priority_label' => $priorityLabel,
    ];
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

    $flexReply = function_exists('cmms_text_to_flex_message')
        ? cmms_text_to_flex_message($text, mb_substr(preg_replace('/\s+/u', ' ', trim($text)), 0, 400, 'UTF-8'), '#0d6efd')
        : null;
    $replyMessages = is_array($flexReply)
        ? [$flexReply]
        : [
            [
                'type' => 'text',
                'text' => mb_substr($text, 0, 5000),
            ],
        ];

    $payload = json_encode([
        'replyToken' => $replyToken,
        'messages' => $replyMessages,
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
                     WHERE line_user_id = :luid AND deleted_at IS NULL AND status = \'active\'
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

    $linkResult = ($eventType === 'message' && $msgType === 'text')
        ? cmms_handle_group_link_command($event, $rawText, $matchedOrgId, $matchedUserId)
        : null;

    if ($replyToken !== '' && ($linkResult !== null || $eventType === 'follow' || $intent !== null)) {
        $linkOrgId = is_array($linkResult) ? ($linkResult['org_id'] ?? $matchedOrgId) : $matchedOrgId;
        $accessToken = resolve_line_access_token($linkOrgId);
        if ($accessToken !== '') {
            if ($linkResult !== null) {
                $replyText = (string) ($linkResult['message'] ?? '');
            } elseif ($eventType === 'follow') {
    if ($matchedUserId === null) {
        $replyText = "ยินดีต้อนรับสู่ระบบแจ้งซ่อม CMMS ครับ\n"
            . "ใช้เวลาลงทะเบียน/ผูกบัญชีไม่นาน เลือกสาขาแล้วเริ่มใช้งานได้เลย\n"
            . "ลงทะเบียน / ผูกบัญชี LINE: " . $lineLoginUrl;
    } else {
        $replyText = "ยินดีต้อนรับกลับครับ บัญชี LINE ของคุณผูกกับระบบ CMMS เรียบร้อยแล้ว\n"
            . "เปิดหน้าใบแจ้งซ่อม: " . $workOrdersUrl;
    }
            } elseif ($intent === 'login' || $matchedUserId === null) {
    $replyText = "บัญชี LINE นี้ยังไม่ได้ผูกกับระบบ CMMS\n"
        . "กดลิงก์เพื่อลงทะเบียน / ผูกบัญชี LINE: " . $lineLoginUrl;
            } else {
                $sug = cmms_suggest_domain_priority($rawText);
                    $sep = (strpos($workOrdersUrl, '?') !== false) ? '&' : '?';
                    $prefillUrl = $workOrdersUrl . $sep . http_build_query([
                        'service_domain' => $sug['service_domain'],
                        'priority' => $sug['priority'],
                    ]);
                    $replyText = "แนะนำเบื้องต้นจากข้อความครับ\n"
                        . "• สายงาน: " . $sug['domain_label'] . "\n"
                        . "• ความเร่งด่วน: " . $sug['priority_label'] . "\n\n"
                        . "กดเปิดฟอร์มแจ้งซ่อม (เลือกค่าเริ่มต้นให้แล้ว สามารถแก้ก่อนส่งได้):\n" . $prefillUrl;
            }

            $errDetail = null;
            $sentOk = false;

            if ($eventType === 'follow') {
                $flexPath = __DIR__ . '/assets/line_welcome_flex.json';
                $flexRaw = is_readable($flexPath) ? (string) file_get_contents($flexPath) : '';
                $flexDecoded = $flexRaw !== '' ? json_decode($flexRaw, true) : null;

                if (is_array($flexDecoded) && json_last_error() === JSON_ERROR_NONE) {
                    $chFlex = curl_init('https://api.line.me/v2/bot/message/reply');
                    curl_setopt_array($chFlex, [
                        CURLOPT_POST => true,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 10,
                        CURLOPT_HTTPHEADER => [
                            'Content-Type: application/json',
                            'Authorization: Bearer ' . $accessToken,
                        ],
                        CURLOPT_POSTFIELDS => json_encode([
                            'replyToken' => $replyToken,
                            'messages' => [$flexDecoded],
                        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                    $flexResp = curl_exec($chFlex);
                    $flexCode = (int) curl_getinfo($chFlex, CURLINFO_HTTP_CODE);
                    $flexErr = curl_error($chFlex);
                    curl_close($chFlex);

                    if ($flexResp !== false && $flexCode >= 200 && $flexCode < 300) {
                        $sentOk = true;
                    } else {
                        $errDetail = 'flex_reply_failed(' . $flexCode . '): ' . ($flexErr !== '' ? $flexErr : (string) $flexResp);
                    }
                }
            }

            if (!$sentOk && send_line_reply_text($replyToken, $accessToken, $replyText, $errDetail)) {
                $sentOk = true;
            }

            if ($sentOk) {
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
