<?php
declare(strict_types=1);

function line_push_message(string $orgId, string $to, array $messages): array
{
    $cleanOrgId = trim($orgId);
    if ($cleanOrgId === '') {
        return ['ok' => false, 'http' => 0, 'error' => 'ไม่ระบุรหัสองค์กร (organization_id)'];
    }
    $token = trim(get_setting($cleanOrgId, 'line_channel_access_token', ''));
    if ($token === '') {
        return ['ok' => false, 'http' => 0, 'error' => 'ยังไม่ได้ตั้งค่า LINE Channel Access Token สำหรับหน่วยนี้'];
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
                LEFT JOIN user_branch_scopes ubs ON ubs.user_id = u.id AND ubs.organization_id = u.organization_id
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
            $sql .= " AND (ubs.scope_type = 'all' OR ubs.branch_id = :branch_id)";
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
function build_requester_wo_status_flex(array $woData): array
{
    $woNo       = trim((string) ($woData['wo_number'] ?? '-'));
    $title      = trim((string) ($woData['title'] ?? '-'));
    $statusText = trim((string) ($woData['status_label'] ?? ($woData['status'] ?? '-')));
    $actorName  = trim((string) ($woData['actor_name'] ?? ''));
    $note       = trim((string) ($woData['note'] ?? ''));
    $url        = trim((string) ($woData['detail_url'] ?? ''));

    $bodyContents = [
        [
            'type'   => 'text',
            'text'   => $woNo !== '' ? $woNo : '-',
            'weight' => 'bold',
            'size'   => 'sm',
            'color'  => '#0d6efd',
        ],
        [
            'type'   => 'text',
            'text'   => $title !== '' ? $title : '-',
            'weight' => 'bold',
            'size'   => 'md',
            'wrap'   => true,
            'margin' => 'xs',
        ],
        [
            'type'   => 'text',
            'text'   => 'สถานะ: ' . ($statusText !== '' ? $statusText : '-'),
            'size'   => 'sm',
            'color'  => '#198754',
            'weight' => 'bold',
            'wrap'   => true,
            'margin' => 'md',
        ],
    ];

    if ($actorName !== '') {
        $bodyContents[] = [
            'type'   => 'text',
            'text'   => 'ผู้ดำเนินการ: ' . $actorName,
            'size'   => 'xs',
            'color'  => '#6c757d',
            'wrap'   => true,
            'margin' => 'sm',
        ];
    }

    if ($note !== '') {
        $bodyContents[] = [
            'type'   => 'text',
            'text'   => 'หมายเหตุ: ' . $note,
            'size'   => 'xs',
            'color'  => '#495057',
            'wrap'   => true,
            'margin' => 'xs',
        ];
    }

    $bubble = [
        'type' => 'bubble',
        'body' => [
            'type'     => 'box',
            'layout'   => 'vertical',
            'contents' => $bodyContents,
        ],
    ];

    if ($url !== '' && preg_match('#^https?://#i', $url)) {
        $bubble['footer'] = [
            'type'     => 'box',
            'layout'   => 'vertical',
            'contents' => [
                [
                    'type'   => 'button',
                    'style'  => 'primary',
                    'height' => 'sm',
                    'action' => [
                        'type'  => 'uri',
                        'label' => 'เปิดดูใบงาน',
                        'uri'   => $url,
                    ],
                ],
            ],
        ];
    }

    return $bubble;
}

function notify_user_by_id_line_flex(
    string $orgId,
    ?string $userId,
    array $flexContents,
    string $altText,
    string $fallbackText = ''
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

        $safeAlt = mb_substr(trim($altText) !== '' ? trim($altText) : 'อัปเดตสถานะใบแจ้งซ่อม', 0, 400);
        $res = line_push_message($orgId, $lineUserId, [
            [
                'type'     => 'flex',
                'altText'  => $safeAlt,
                'contents' => $flexContents,
            ],
        ]);

        if ((empty($res['ok']) && empty($res['skipped'])) && $fallbackText !== '') {
            return line_push_message($orgId, $lineUserId, [
                ['type' => 'text', 'text' => $fallbackText],
            ]);
        }
        return $res;
    }

    return notify_user_by_id_line($orgId, $uid, $fallbackText !== '' ? $fallbackText : $altText);
}

// Helper functions for cost approval request & decision notification in line_notify.php

function cmms_find_cost_approver_user_ids(string $orgId, ?string $branchId = null, bool $hasBranchScopeFilter = false): array {
    $orgId = trim($orgId);
    if ($orgId === '') { return []; }

    $execRoles = [
        'executive', 'executive_auditor', 'exec', 'director', 'ceo', 'gm',
        'general_manager', 'vp', 'central_maint_mgr', 'regional_manager',
        'branch_manager', 'department_head', 'system_admin'
    ];
    $placeholders = implode(',', array_fill(0, count($execRoles), '?'));

    $sql = "
        SELECT DISTINCT u.id
        FROM users u
        LEFT JOIN user_roles ur ON ur.user_id = u.id
        LEFT JOIN roles r ON r.id = ur.role_id
        LEFT JOIN role_permissions rp ON rp.role_id = r.id
        LEFT JOIN permissions p ON p.id = rp.permission_id
        WHERE u.organization_id = ?
          AND u.deleted_at IS NULL
          AND COALESCE(u.status, 'active') = 'active'
          AND (
              LOWER(COALESCE(p.code, '')) = 'work_orders.approve'
              OR LOWER(COALESCE(r.code, '')) IN ({$placeholders})
          )
    ";
    $params = array_merge([$orgId], $execRoles);

    if ($hasBranchScopeFilter && $branchId !== null && trim($branchId) !== '') {
        $sql .= "
          AND EXISTS (
              SELECT 1 FROM user_branch_scopes ubs
              WHERE ubs.user_id = u.id
                AND (
                    LOWER(COALESCE(ubs.scope_type, '')) IN ('all', 'all_branches', 'organization')
                    OR ubs.branch_id = ?
                )
          )
        ";
        $params[] = trim($branchId);
    }

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $ids = [];
    foreach ((array) $rows as $id) {
        $s = trim((string) $id);
        if ($s !== '') { $ids[$s] = $s; }
    }
    return array_values($ids);
}

function notify_cost_approval_decided(string $orgId, array $woData, string $decision, string $decisionNote, string $detailUrl, string $deciderName = ''): array {
    $normDecision = strtolower(trim($decision));
    if (in_array($normDecision, ['approve', 'approved', 'ok', 'yes'], true)) {
        $normDecision = 'approve';
    } elseif (in_array($normDecision, ['reject_cost', 'cost_rejected', 'reject', 'rejected', 'not_approved'], true)) {
        $normDecision = 'reject_cost';
    } else {
        $normDecision = 'revise';
    }

    [$statusLabel, $badgeColor] = match ($normDecision) {
        'approve'     => ['อนุมัติค่าใช้จ่ายแล้ว', '#15803D'],
        'reject_cost' => ['ไม่อนุมัติงบประมาณ', '#7F1D1D'],
        default       => ['ขอทบทวนค่าใช้จ่าย', '#B91C1C'],
    };

    $targetIds = [];
    foreach (['requester_user_id', 'assigned_user_id', 'created_by'] as $col) {
        $val = trim((string) ($woData[$col] ?? ''));
        if ($val !== '' && !in_array($val, $targetIds, true)) {
            $targetIds[] = $val;
        }
    }

    $woNum = (string) ($woData['wo_number'] ?? '');
    $title = (string) ($woData['title'] ?? '');
    $costFormatted = number_format((float) ($woData['total_cost'] ?? 0), 2);
    $altText = "{$statusLabel}: {$woNum} ({$costFormatted} บาท)";
    $fallbackText = "{$statusLabel} — ใบงาน {$woNum}\nหัวข้อ: {$title}\nยอดพิจารณา: {$costFormatted} บาท"
        . ($deciderName !== '' ? "\nผู้พิจารณา: {$deciderName}" : '')
        . ($decisionNote !== '' ? "\nหมายเหตุ: {$decisionNote}" : '')
        . ($detailUrl !== '' ? "\nตรวจสอบใบงาน: {$detailUrl}" : '');

    $bodyContents = [
        ['type' => 'text', 'text' => $statusLabel, 'weight' => 'bold', 'size' => 'md', 'color' => $badgeColor],
        ['type' => 'text', 'text' => "{$woNum} · {$title}", 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'sm'],
        ['type' => 'text', 'text' => "ยอดค่าใช้จ่าย: {$costFormatted} บาท", 'size' => 'sm', 'weight' => 'bold', 'color' => '#1D4ED8', 'margin' => 'sm'],
        ['type' => 'text', 'text' => 'ผู้พิจารณา: ' . ($deciderName !== '' ? $deciderName : '-'), 'size' => 'xs', 'color' => '#6B7280', 'margin' => 'xs'],
    ];
    if ($decisionNote !== '') {
        $bodyContents[] = [
            'type' => 'text',
            'text' => 'หมายเหตุ: ' . $decisionNote,
            'size' => 'xs',
            'color' => '#374151',
            'wrap' => true,
            'margin' => 'xs',
        ];
    }

    $flexContents = [
        'type' => 'bubble',
        'body' => [
            'type' => 'box',
            'layout' => 'vertical',
            'contents' => $bodyContents,
        ],
        'footer' => [
            'type' => 'box',
            'layout' => 'vertical',
            'contents' => [
                [
                    'type' => 'button',
                    'style' => ($normDecision === 'approve') ? 'primary' : 'secondary',
                    'height' => 'sm',
                    'action' => [
                        'type' => 'uri',
                        'label' => 'เปิดดูใบแจ้งซ่อม',
                        'uri' => $detailUrl,
                    ],
                ],
            ],
        ],
    ];

    $results = [];
    foreach ($targetIds as $uid) {
        if (function_exists('notify_user_by_id_line_flex')) {
            try {
                $results[$uid] = notify_user_by_id_line_flex($orgId, $uid, $flexContents, $altText, $fallbackText);
            } catch (Throwable $e) {
                $results[$uid] = ['ok' => false, 'error' => $e->getMessage()];
            }
        }
    }
    foreach ($results as $uid => $res) {
        if (is_array($res) && empty($res['ok']) && empty($res['skipped'])) {
            error_log('[COST_APPROVAL_DECIDED_PUSH_FAIL] ' . json_encode(['uid' => $uid, 'res' => $res], JSON_UNESCAPED_UNICODE));
        }
    }

    return $results;
}
function notify_cost_approval_requested(string $orgId, array $woData, string $detailUrl, string $requesterName = ''): array {
    $branchId = isset($woData['branch_id']) ? trim((string) $woData['branch_id']) : null;
    $approverIds = cmms_find_cost_approver_user_ids($orgId, $branchId, $branchId !== null && $branchId !== '');
    if (empty($approverIds) && $branchId !== null && $branchId !== '') {
        $approverIds = cmms_find_cost_approver_user_ids($orgId, null, false);
    }

    $woNum = (string) ($woData['wo_number'] ?? '');
    $title = (string) ($woData['title'] ?? '');
    $costFormatted = number_format((float) ($woData['total_cost'] ?? 0), 2);
    $altText = "ขออนุมัติค่าใช้จ่าย {$woNum} ({$costFormatted} บาท)";
    $fallbackText = "ขออนุมัติค่าใช้จ่ายใบงาน {$woNum}\nหัวข้อ: {$title}\nยอดเสนอ: {$costFormatted} บาท"
        . ($requesterName !== '' ? "\nผู้เสนอ: {$requesterName}" : '')
        . ($detailUrl !== '' ? "\nตรวจสอบ/อนุมัติ: {$detailUrl}" : '');

    $flexContents = [
        'type' => 'bubble',
        'body' => [
            'type' => 'box',
            'layout' => 'vertical',
            'contents' => [
                ['type' => 'text', 'text' => 'ขออนุมัติค่าใช้จ่ายใบแจ้งซ่อม', 'weight' => 'bold', 'size' => 'md', 'color' => '#B45309'],
                ['type' => 'text', 'text' => "{$woNum} · {$title}", 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'sm'],
                ['type' => 'text', 'text' => "ยอดค่าใช้จ่าย: {$costFormatted} บาท", 'size' => 'sm', 'weight' => 'bold', 'color' => '#1D4ED8', 'margin' => 'sm'],
                ['type' => 'text', 'text' => 'ผู้เสนอ: ' . ($requesterName !== '' ? $requesterName : '-'), 'size' => 'xs', 'color' => '#6B7280', 'margin' => 'xs'],
            ],
        ],
        'footer' => [
            'type' => 'box',
            'layout' => 'vertical',
            'contents' => [
                [
                    'type' => 'button',
                    'style' => 'primary',
                    'height' => 'sm',
                    'action' => [
                        'type' => 'uri',
                        'label' => 'เปิดพิจารณาในระบบ',
                        'uri' => $detailUrl,
                    ],
                ],
            ],
        ],
    ];

    $results = [];
    foreach ($approverIds as $uid) {
        if (function_exists('notify_user_by_id_line_flex')) {
            try {
                $results[$uid] = notify_user_by_id_line_flex($orgId, $uid, $flexContents, $altText, $fallbackText);
            } catch (Throwable $e) {
                $results[$uid] = ['ok' => false, 'error' => $e->getMessage()];
            }
        }
    }

    return $results;
}

function cmms_text_to_flex_message(string $textMessage, string $altText = '', string $accentColor = '#0d6efd', string $actionLabel = '', string $actionUrl = ''): array
{
    $clean = trim($textMessage);
    $lines = $clean !== '' ? preg_split('/\R/u', $clean) : [];
    $lines = is_array($lines) ? array_values(array_filter(array_map('trim', $lines), static fn(string $l): bool => $l !== '')) : [];

    $title = $lines[0] ?? 'แจ้งเตือนระบบ CMMS';
    $subtitle = $lines[1] ?? '';
    $rows = [];
    for ($i = 2; $i < count($lines); $i++) {
        $line = $lines[$i];
        if (preg_match('/^([^:：]{1,35})[:：]\s*(.+)$/u', $line, $m)) {
            $rows[] = [trim($m[1]), trim($m[2])];
        } else {
            $rows[] = ['รายละเอียด', $line];
        }
    }

    $bubble = cmms_build_alert_flex_bubble($title, $subtitle, $rows, $accentColor, $actionLabel, $actionUrl);
    $resolvedAlt = trim($altText) !== '' ? trim($altText) : mb_substr(preg_replace('/\s+/u', ' ', $clean !== '' ? $clean : $title), 0, 400, 'UTF-8');

    return [
        'type'     => 'flex',
        'altText'  => $resolvedAlt !== '' ? $resolvedAlt : 'แจ้งเตือนระบบ CMMS',
        'contents' => $bubble,
    ];
}

function cmms_send_flex_with_log(
    string $orgId,
    string $to,
    string $textMessage,
    array $logMeta = [],
    string $accentColor = '#0d6efd',
    string $actionLabel = '',
    string $actionUrl = ''
): array {
    $flexMsg = cmms_text_to_flex_message($textMessage, (string) ($logMeta['alt_text'] ?? ''), $accentColor, $actionLabel, $actionUrl);
    $res = line_push_message($orgId, $to, [$flexMsg]);
    $fallbackUsed = false;

    if (empty($res['ok']) && trim($textMessage) !== '') {
        $fbRes = line_push_message($orgId, $to, [
            ['type' => 'text', 'text' => mb_substr($textMessage, 0, 4900, 'UTF-8')],
        ]);
        if (!empty($fbRes['ok'])) {
            $res = $fbRes;
            $fallbackUsed = true;
        }
    }

    cmms_log_line_dispatch(array_merge([
        'organization_id' => $orgId,
        'line_target_id'  => $to,
        'message_type'    => $fallbackUsed ? 'text' : 'flex',
        'fallback_used'   => $fallbackUsed,
        'alt_text'        => $flexMsg['altText'],
        'payload'         => $flexMsg,
        'http_status'     => (int) ($res['http'] ?? 0),
        'ok'              => !empty($res['ok']),
        'skipped'         => !empty($res['skipped']),
        'response'        => $res['response'] ?? null,
        'error_message'   => $res['error'] ?? '',
    ], $logMeta));

    return $res;
}

function cmms_log_line_dispatch(array $entry): void
{
    try {
        $traceId = function_exists('cmms_trace_id') ? cmms_trace_id($entry['trace_id'] ?? null) : (string) ($entry['trace_id'] ?? ('trc_' . bin2hex(random_bytes(6))));
        $orgId = trim((string) ($entry['organization_id'] ?? ''));
        $branchId = trim((string) ($entry['branch_id'] ?? ''));
        $eventType = trim((string) ($entry['event_type'] ?? 'line_dispatch'));
        $entityType = trim((string) ($entry['entity_type'] ?? ''));
        $entityId = trim((string) ($entry['entity_id'] ?? ''));
        $targetType = trim((string) ($entry['target_type'] ?? 'group'));
        $lineTargetId = trim((string) ($entry['line_target_id'] ?? ''));
        $channelName = trim((string) ($entry['channel_name'] ?? ''));
        $messageType = trim((string) ($entry['message_type'] ?? 'flex'));
        $fallbackUsed = !empty($entry['fallback_used']);
        $altText = (string) ($entry['alt_text'] ?? '');
        $httpStatus = (int) ($entry['http_status'] ?? 0);
        $ok = !empty($entry['ok']);
        $skipped = !empty($entry['skipped']);
        $externalRef = trim((string) ($entry['external_ref'] ?? ''));
        $errorMessage = trim((string) ($entry['error_message'] ?? ''));

        $payloadJson = null;
        if (isset($entry['payload']) && is_array($entry['payload'])) {
            $rawJson = json_encode($entry['payload'], JSON_UNESCAPED_UNICODE);
            if (is_string($rawJson) && strlen($rawJson) <= 262144) {
                $payloadJson = $rawJson;
            }
        } elseif (isset($entry['payload_json']) && is_string($entry['payload_json']) && $entry['payload_json'] !== '') {
            $payloadJson = $entry['payload_json'];
        }

        if ($externalRef === '' && isset($entry['response']) && is_string($entry['response']) && $entry['response'] !== '') {
            $decoded = json_decode($entry['response'], true);
            if (is_array($decoded) && !empty($decoded['requestId'])) {
                $externalRef = substr((string) $decoded['requestId'], 0, 160);
            }
        }
        if ($errorMessage === '' && isset($entry['response']) && is_string($entry['response']) && !$ok && !$skipped && $entry['response'] !== '') {
            $errorMessage = substr("HTTP {$httpStatus}: " . $entry['response'], 0, 1000);
        }

        db()->prepare(
            'INSERT INTO line_dispatch_logs (
                trace_id, organization_id, branch_id, event_type, entity_type, entity_id,
                target_type, line_target_id, channel_name, message_type, fallback_used,
                alt_text, payload_json, http_status, ok, skipped, external_ref, error_message
            ) VALUES (
                :trace_id, :org_id, :branch_id, :event_type, :entity_type, :entity_id,
                :target_type, :line_target_id, :channel_name, :message_type, :fallback_used,
                :alt_text, :payload_json::jsonb, :http_status, :ok, :skipped, :external_ref, :error_message
            )'
        )->execute([
            ':trace_id'       => substr($traceId, 0, 64),
            ':org_id'         => $orgId !== '' ? $orgId : null,
            ':branch_id'      => $branchId !== '' ? $branchId : null,
            ':event_type'     => substr($eventType !== '' ? $eventType : 'line_dispatch', 0, 60),
            ':entity_type'    => $entityType !== '' ? substr($entityType, 0, 60) : null,
            ':entity_id'      => $entityId !== '' ? substr($entityId, 0, 100) : null,
            ':target_type'    => substr($targetType !== '' ? $targetType : 'group', 0, 20),
            ':line_target_id' => $lineTargetId !== '' ? substr($lineTargetId, 0, 120) : null,
            ':channel_name'   => $channelName !== '' ? substr($channelName, 0, 150) : null,
            ':message_type'   => substr($messageType !== '' ? $messageType : 'flex', 0, 20),
            ':fallback_used'  => $fallbackUsed ? 't' : 'f',
            ':alt_text'       => $altText !== '' ? mb_substr($altText, 0, 1000, 'UTF-8') : null,
            ':payload_json'   => $payloadJson,
            ':http_status'    => $httpStatus,
            ':ok'             => $ok ? 't' : 'f',
            ':skipped'        => $skipped ? 't' : 'f',
            ':external_ref'   => $externalRef !== '' ? $externalRef : null,
            ':error_message'  => $errorMessage !== '' ? mb_substr($errorMessage, 0, 2000, 'UTF-8') : null,
        ]);
    } catch (Throwable $e) {
        error_log('cmms_log_line_dispatch error: ' . $e->getMessage());
    }
}

function cmms_build_alert_flex_bubble(
    string $headerTitle,
    string $subtitle,
    array $rows = [],
    string $accentColor = '#0d6efd',
    string $actionLabel = '',
    string $actionUrl = ''
): array {
    $body = [
        [
            'type'   => 'text',
            'text'   => mb_substr(trim($headerTitle) !== '' ? trim($headerTitle) : 'แจ้งเตือนระบบ CMMS', 0, 120, 'UTF-8'),
            'weight' => 'bold',
            'size'   => 'md',
            'color'  => $accentColor,
            'wrap'   => true,
        ],
    ];

    if (trim($subtitle) !== '') {
        $body[] = [
            'type'   => 'text',
            'text'   => mb_substr(trim($subtitle), 0, 300, 'UTF-8'),
            'weight' => 'bold',
            'size'   => 'sm',
            'color'  => '#111827',
            'wrap'   => true,
            'margin' => 'xs',
        ];
    }

    if ($rows) {
        $body[] = [
            'type'   => 'separator',
            'margin' => 'md',
        ];
        foreach ($rows as $pair) {
            $k = trim((string) ($pair[0] ?? ''));
            $v = trim((string) ($pair[1] ?? ''));
            if ($k === '' && $v === '') {
                continue;
            }
            $body[] = [
                'type'     => 'box',
                'layout'   => 'baseline',
                'margin'   => 'sm',
                'spacing'  => 'sm',
                'contents' => [
                    [
                        'type'  => 'text',
                        'text'  => mb_substr($k !== '' ? $k : '-', 0, 40, 'UTF-8'),
                        'color' => '#6b7280',
                        'size'  => 'xs',
                        'flex'  => 4,
                        'wrap'  => true,
                    ],
                    [
                        'type'  => 'text',
                        'text'  => mb_substr($v !== '' ? $v : '-', 0, 240, 'UTF-8'),
                        'color' => '#1f2937',
                        'size'  => 'xs',
                        'flex'  => 7,
                        'wrap'  => true,
                    ],
                ],
            ];
        }
    }

    $bubble = [
        'type' => 'bubble',
        'body' => [
            'type'     => 'box',
            'layout'   => 'vertical',
            'contents' => $body,
        ],
    ];

    if ($actionLabel !== '' && $actionUrl !== '' && preg_match('#^https?://#i', $actionUrl)) {
        $bubble['footer'] = [
            'type'     => 'box',
            'layout'   => 'vertical',
            'contents' => [
                [
                    'type'   => 'button',
                    'style'  => 'primary',
                    'height' => 'sm',
                    'action' => [
                        'type'  => 'uri',
                        'label' => mb_substr(trim($actionLabel), 0, 40, 'UTF-8'),
                        'uri'   => trim($actionUrl),
                    ],
                ],
            ],
        ];
    }

    return $bubble;
}

function cmms_build_wo_created_flex(array $woData): array
{
    $woNo     = trim((string) ($woData['wo_number'] ?? '-'));
    $title    = trim((string) ($woData['title'] ?? '-'));
    $branch   = trim((string) ($woData['branch_name'] ?? '-'));
    $domain   = trim((string) ($woData['service_domain'] ?? '-'));
    $priority = trim((string) ($woData['priority'] ?? 'normal'));
    $asset    = trim((string) ($woData['asset_label'] ?? ''));
    $location = trim((string) ($woData['location_info'] ?? ''));
    $actor    = trim((string) ($woData['actor_name'] ?? ''));
    $url      = trim((string) ($woData['detail_url'] ?? ''));

    $rows = [
        ['เลขที่ใบงาน', $woNo !== '' ? $woNo : '-'],
        ['สาขา/สายงาน', trim($branch . ' (' . $domain . ')')],
        ['ความเร่งด่วน', $priority !== '' ? $priority : 'normal'],
    ];
    if ($asset !== '') {
        $rows[] = ['ทรัพย์สิน', $asset];
    }
    if ($location !== '') {
        $rows[] = ['จุดที่ตั้ง', $location];
    }
    if ($actor !== '') {
        $rows[] = ['ผู้แจ้ง', $actor];
    }
    $rows[] = ['สถานะ', 'รอดำเนินการ (Submitted)'];

    return cmms_build_alert_flex_bubble(
        'รับเรื่องแจ้งซ่อมใหม่',
        $title !== '' ? $title : '-',
        $rows,
        '#0d6efd',
        'เปิดดูใบงาน',
        $url
    );
}
