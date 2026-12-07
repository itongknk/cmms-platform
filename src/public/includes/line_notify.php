<?php
declare(strict_types=1);

function line_push_message(string $orgId, string $to, array $messages): array
{
    $token = trim(get_setting($orgId, 'line_channel_access_token', env_val('LINE_CHANNEL_ACCESS_TOKEN', '')));
    if ($token === '') {
        return ['ok' => false, 'http' => 0, 'error' => 'ยังไม่ได้ตั้งค่า LINE Channel Access Token'];
    }
    if (trim($to) === '' || !$messages) {
        return ['ok' => false, 'http' => 0, 'error' => 'ไม่มีปลายทางหรือข้อความที่จะส่ง'];
    }

    $ch = curl_init('https://api.line.me/v2/bot/message/push');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
        ],
        CURLOPT_POSTFIELDS     => json_encode([
            'to'       => $to,
            'messages' => $messages,
        ], JSON_UNESCAPED_UNICODE),
    ]);

    $resp = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    return [
        'ok'       => ($http >= 200 && $http < 300),
        'http'     => $http,
        'response' => $resp,
        'error'    => $err,
    ];
}

function line_reply_message(string $orgId, string $replyToken, array $messages): array
{
    $token = trim(get_setting($orgId, 'line_channel_access_token', env_val('LINE_CHANNEL_ACCESS_TOKEN', '')));
    if ($token === '' || trim($replyToken) === '') {
        return ['ok' => false, 'http' => 0, 'error' => 'ไม่มี Token หรือ replyToken'];
    }

    $ch = curl_init('https://api.line.me/v2/bot/message/reply');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
        ],
        CURLOPT_POSTFIELDS     => json_encode([
            'replyToken' => $replyToken,
            'messages'   => $messages,
        ], JSON_UNESCAPED_UNICODE),
    ]);

    $resp = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    return [
        'ok'       => ($http >= 200 && $http < 300),
        'http'     => $http,
        'response' => $resp,
        'error'    => $err,
    ];
}

function line_fetch_group_name(string $orgId, string $groupId): string
{
    $token = trim(get_setting($orgId, 'line_channel_access_token', env_val('LINE_CHANNEL_ACCESS_TOKEN', '')));
    if ($token === '' || $groupId === '') {
        return 'กลุ่มช่าง LINE';
    }

    $ch = curl_init('https://api.line.me/v2/bot/group/' . rawurlencode($groupId) . '/summary');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
        ],
    ]);
    $resp = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http >= 200 && $http < 300 && is_string($resp)) {
        $data = json_decode($resp, true);
        if (!empty($data['groupName'])) {
            return (string) $data['groupName'];
        }
    }
    return 'กลุ่ม LINE (' . substr($groupId, 0, 8) . ')';
}

function notify_work_order_to_line_groups(
    string $orgId,
    ?string $branchId,
    string $serviceDomain,
    string $textMessage,
    ?string $woType = null
): array {
    $domain = strtolower(trim($serviceDomain)) ?: 'facility';
    $normalizedWoType = strtolower(trim((string) ($woType ?? '')));
    $hasWoType = ($normalizedWoType !== '' && $normalizedWoType !== 'all');
    $hasBranch = ($branchId !== null && trim($branchId) !== '');

    $hasWoTypeCol = false;
    try {
        $colStmt = db()->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'line_channels' AND column_name = 'wo_type' LIMIT 1");
        $colStmt->execute();
        $hasWoTypeCol = (bool) $colStmt->fetchColumn();
    } catch (Throwable $e) {
        $hasWoTypeCol = false;
    }

    $woTypeClause = '';
    if ($hasWoTypeCol) {
        $woTypeClause = "\n              AND (:has_wo_type = FALSE OR wo_type IS NULL OR wo_type = '' OR wo_type = 'all' OR LOWER(wo_type) = :wo_type)";
    }

    $sql = 'SELECT DISTINCT line_target_id, channel_name
            FROM line_channels
            WHERE organization_id = :org_id
              AND is_active = TRUE
              AND service_domain IN (:dom, \'all\')'
            . $woTypeClause . '
              AND (branch_id IS NULL OR (:has_branch = TRUE AND branch_id = :branch_id))';

    $params = [
        'org_id'     => $orgId,
        'dom'        => $domain,
        'has_branch' => $hasBranch ? 1 : 0,
        'branch_id'  => $hasBranch ? $branchId : null,
    ];
    if ($hasWoTypeCol) {
        $params['has_wo_type'] = $hasWoType ? 1 : 0;
        $params['wo_type'] = $normalizedWoType;
    }

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $targets = $stmt->fetchAll();

    $results = [];
    foreach ($targets as $row) {
        $targetId = (string) $row['line_target_id'];
        $res = line_push_message($orgId, $targetId, [
            ['type' => 'text', 'text' => $textMessage],
        ]);
        $results[] = [
            'target_id'    => $targetId,
            'channel_name' => $row['channel_name'],
            'ok'           => $res['ok'],
            'http'         => $res['http'],
            'error'        => $res['error'],
        ];
    }

    return $results;
}

/**
 * แจ้งเตือนกลับไปยังผู้แจ้งซ่อม (Requester) ผ่าน LINE User ID
 */
function notify_requester_line(
    string $orgId,
    ?string $requesterLineUserId,
    string $textMessage
): array {
    $lineUserId = trim((string) $requesterLineUserId);
    if ($lineUserId === '') {
        return ['ok' => false, 'skipped' => true, 'http' => 0, 'error' => 'No requester LINE user ID'];
    }

    if (function_exists('cmms_fetch_user_line_notify_row') && function_exists('cmms_user_can_receive_line_notify')) {
        $uRow = cmms_fetch_user_line_notify_row($orgId, null, $lineUserId);
        if ($uRow !== null && !cmms_user_can_receive_line_notify($uRow)) {
            return ['ok' => false, 'skipped' => true, 'http' => 0, 'error' => 'User line notification disabled or inactive'];
        }
    }

    return line_push_message($orgId, $lineUserId, [
        ['type' => 'text', 'text' => $textMessage],
    ]);
}
function notify_user_by_id_line(
    string $orgId,
    ?string $userId,
    string $textMessage
): array {
    $uid = trim((string) $userId);
    if ($uid === '') {
        return ['ok' => false, 'skipped' => true, 'http' => 0, 'error' => 'Empty user ID'];
    }

    if (function_exists('cmms_fetch_user_line_notify_row') && function_exists('cmms_user_can_receive_line_notify')) {
        $uRow = cmms_fetch_user_line_notify_row($orgId, $uid, null);
        if ($uRow === null) {
            return ['ok' => false, 'skipped' => true, 'http' => 0, 'error' => 'User not found'];
        }
        if (!cmms_user_can_receive_line_notify($uRow)) {
            return ['ok' => false, 'skipped' => true, 'http' => 0, 'error' => 'User line notification disabled or inactive'];
        }
        $lineUserId = trim((string) ($uRow['line_user_id'] ?? ''));
        if ($lineUserId === '') {
            return ['ok' => false, 'skipped' => true, 'http' => 0, 'error' => 'No LINE user ID'];
        }
        return line_push_message($orgId, $lineUserId, [
            ['type' => 'text', 'text' => $textMessage],
        ]);
    }

    $stmt = db()->prepare(
        'SELECT line_user_id FROM users WHERE id = :id AND organization_id = :org AND deleted_at IS NULL LIMIT 1'
    );
    $stmt->execute([':id' => $uid, ':org' => $orgId]);
    $lineUserId = (string) ($stmt->fetchColumn() ?: '');

    return notify_requester_line($orgId, $lineUserId, $textMessage);
}
function build_requester_wo_created_message(array $woData): string
{
    $woNo     = (string) ($woData['wo_number'] ?? '-');
    $title    = (string) ($woData['title'] ?? '-');
    $branch   = (string) ($woData['branch_name'] ?? '-');
    $domain   = (string) ($woData['service_domain'] ?? '-');
    $priority = (string) ($woData['priority'] ?? 'normal');
    $asset    = trim((string) ($woData['asset_label'] ?? ''));
    $url      = trim((string) ($woData['detail_url'] ?? ''));

    $lines = [
        "✅ รับเรื่องแจ้งซ่อมเรียบร้อยแล้ว",
        "เลขที่ใบงาน: {$woNo}",
        "หัวข้อ: {$title}",
        "สาขา/สายงาน: {$branch} ({$domain})",
        "ความเร่งด่วน: {$priority}",
    ];
    if ($asset !== '') {
        $lines[] = "เครื่อง/ทรัพย์สิน: {$asset}";
    }
    $lines[] = "สถานะปัจจุบัน: รอดำเนินการ (Submitted)";
    if ($url !== '') {
        $lines[] = "ติดตามรายละเอียด: {$url}";
    }
    return implode("
", $lines);
}

/**
 * สร้างข้อความแจ้งผู้แจ้งซ่อมเมื่อสถานะใบงานเปลี่ยนแปลง
 */
function build_requester_wo_status_message(array $woData): string
{
    $woNo       = (string) ($woData['wo_number'] ?? '-');
    $title      = (string) ($woData['title'] ?? '-');
    $statusText = (string) ($woData['status_label'] ?? ($woData['status'] ?? '-'));
    $actorName  = trim((string) ($woData['actor_name'] ?? ''));
    $note       = trim((string) ($woData['note'] ?? ''));
    $url        = trim((string) ($woData['detail_url'] ?? ''));

    $lines = [
        "🔔 อัปเดตสถานะใบแจ้งซ่อม",
        "เลขที่ใบงาน: {$woNo}",
        "หัวข้อ: {$title}",
        "สถานะล่าสุด: {$statusText}",
    ];
    if ($actorName !== '') {
        $lines[] = "ผู้ดำเนินการ: {$actorName}";
    }
    if ($note !== '') {
        $lines[] = "หมายเหตุ: {$note}";
    }
    if ($url !== '') {
        $lines[] = "ดูรายละเอียด: {$url}";
    }
    return implode("
", $lines);
}

/**
 * แจ้งเตือนแอดมินเมื่อมีผู้ใช้งานใหม่ลงทะเบียนผ่าน LINE
 */
function notify_admins_new_line_registration(
    string $orgId,
    ?string $branchId,
    string $fullName,
    string $empCode,
    string $branchName,
    string $loginUrl = ''
): array {
    $msgLines = [
        "👤 มีผู้ใช้งานลงทะเบียนผ่าน LINE ใหม่",
        "ชื่อ-นามสกุล: {$fullName}",
        "รหัสพนักงาน: {$empCode}",
        "สาขา: {$branchName}",
        "สิทธิ์เริ่มต้น: ผู้แจ้งซ่อม (Requester)",
    ];
    if ($loginUrl !== '') {
        $msgLines[] = "ตรวจสอบผู้ใช้งาน: {$loginUrl}";
    }
    $text = implode("
", $msgLines);

    return notify_work_order_to_line_groups($orgId, $branchId, 'all', $text);
}


function notify_assignee_users_by_domain_branch(
    string $orgId,
    ?string $branchId,
    string $serviceDomain,
    string $textMessage,
    array $excludeUserIds = []
): array {
    $domain = strtolower(trim($serviceDomain));
    $bId = $branchId !== null && trim($branchId) !== '' ? trim($branchId) : null;
    $excluded = array_values(array_unique(array_filter(array_map('trim', $excludeUserIds), fn($v) => $v !== '')));

    $results = [];
    try {
        $pdo = db();
        $sql = "SELECT DISTINCT u.id, u.line_user_id
                FROM users u
                LEFT JOIN user_roles ur ON ur.user_id = u.id
                LEFT JOIN roles r ON r.id = ur.role_id
                LEFT JOIN user_branch_scopes ubs ON ubs.user_id = u.id
                WHERE u.organization_id = :org_id
                  AND u.deleted_at IS NULL
                  AND COALESCE(LOWER(u.status), 'active') = 'active'
                  AND COALESCE(u.line_notify_enabled, TRUE) = TRUE
                  AND u.line_user_id IS NOT NULL
                  AND TRIM(u.line_user_id) <> ''
                  AND (
                      LOWER(COALESCE(r.code, '')) LIKE '%tech%'
                      OR LOWER(COALESCE(r.code, '')) LIKE '%engineer%'
                      OR LOWER(COALESCE(r.code, '')) LIKE '%admin%'
                      OR LOWER(COALESCE(r.code, '')) LIKE '%manager%'
                      OR LOWER(COALESCE(r.name, '')) LIKE '%ช่าง%'
                      OR (:domain <> '' AND (
                          LOWER(COALESCE(r.code, '')) LIKE :dom_like
                          OR LOWER(COALESCE(r.name, '')) LIKE :dom_like
                      ))
                  )";

        $params = [
            ':org_id' => $orgId,
            ':domain' => $domain,
            ':dom_like' => '%' . $domain . '%',
        ];

        if ($bId !== null) {
            $sql .= " AND (ubs.branch_id = :branch_id OR ubs.branch_id IS NULL)";
            $params[':branch_id'] = $bId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $uid = trim((string) ($row['id'] ?? ''));
            if ($uid === '' || in_array($uid, $excluded, true)) {
                continue;
            }
            $excluded[] = $uid;
            $lineTarget = trim((string) ($row['line_user_id'] ?? ''));
            if ($lineTarget !== '') {
                $results[$uid] = notify_requester_line($orgId, $lineTarget, $textMessage);
            }
        }
    } catch (Throwable $e) {
        $results['_error'] = ['ok' => false, 'error' => $e->getMessage()];
    }

    return $results;
}

function cmms_fetch_user_line_notify_row(string $orgId, ?string $userId = null, ?string $lineUserId = null): ?array {
    $uid = trim((string) $userId);
    $lid = trim((string) $lineUserId);
    if ($uid === '' && $lid === '') {
        return null;
    }

    try {
        $pdo = db();
        $colStmt = $pdo->prepare(
            "SELECT 1 FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = 'users' AND column_name = 'line_notify_enabled' LIMIT 1"
        );
        $colStmt->execute();
        $hasNotifyCol = (bool) $colStmt->fetchColumn();
        $notifyExpr = $hasNotifyCol ? 'COALESCE(u.line_notify_enabled, TRUE)' : 'TRUE';

        if ($uid !== '') {
            $stmt = $pdo->prepare(
                "SELECT u.id, u.status, u.line_user_id, {$notifyExpr} AS line_notify_enabled
                 FROM users u
                 WHERE u.id = :uid AND u.organization_id = :org AND u.deleted_at IS NULL
                 LIMIT 1"
            );
            $stmt->execute([':uid' => $uid, ':org' => $orgId]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT u.id, u.status, u.line_user_id, {$notifyExpr} AS line_notify_enabled
                 FROM users u
                 WHERE u.line_user_id = :lid AND u.organization_id = :org AND u.deleted_at IS NULL
                 ORDER BY CASE WHEN LOWER(COALESCE(u.status, '')) = 'active' THEN 0 ELSE 1 END, u.created_at DESC
                 LIMIT 1"
            );
            $stmt->execute([':lid' => $lid, ':org' => $orgId]);
        }

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

function cmms_user_can_receive_line_notify(array $uRow): bool {
    $lineUserId = trim((string) ($uRow['line_user_id'] ?? ''));
    if ($lineUserId === '') {
        return false;
    }
    $status = strtolower(trim((string) ($uRow['status'] ?? 'active')));
    if ($status !== '' && $status !== 'active') {
        return false;
    }
    if (array_key_exists('line_notify_enabled', $uRow) && $uRow['line_notify_enabled'] !== null && $uRow['line_notify_enabled'] !== '') {
        if (is_bool($uRow['line_notify_enabled'])) {
            return $uRow['line_notify_enabled'];
        }
        $v = strtolower(trim((string) $uRow['line_notify_enabled']));
        return in_array($v, ['1', 't', 'true', 'yes', 'on'], true);
    }
    return true;
}

function send_line_notify_to_user(string $orgId, string $targetUserId, string $textMessage): array {
    $textMessage = trim($textMessage);
    if ($textMessage === '') {
        return ['ok' => false, 'skipped' => true, 'reason' => 'empty_message'];
    }
    $hasNotifyCol = false;
    try {
        $colStmt = db()->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'users' AND column_name = 'line_notify_enabled' LIMIT 1");
        $colStmt->execute();
        $hasNotifyCol = (bool) $colStmt->fetchColumn();
    } catch (Throwable $e) {
        $hasNotifyCol = false;
    }

    $selectNotify = $hasNotifyCol ? 'line_notify_enabled' : 'TRUE AS line_notify_enabled';
    $stmt = db()->prepare("SELECT id, username, status, line_user_id, {$selectNotify} FROM users WHERE id = :uid AND organization_id = :org_id AND deleted_at IS NULL LIMIT 1");
    $stmt->execute(['uid' => $targetUserId, 'org_id' => $orgId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'user_not_found'];
    }
    if (!cmms_user_can_receive_line_notify($row)) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'notify_disabled_or_unlinked'];
    }

    return line_push_message($orgId, (string) $row['line_user_id'], [
        ['type' => 'text', 'text' => $textMessage],
    ]);
}
