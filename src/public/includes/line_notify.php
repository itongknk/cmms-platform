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
    string $textMessage
): array {
    $domain = strtolower(trim($serviceDomain)) ?: 'facility';

    $sql = 'SELECT DISTINCT line_target_id, channel_name
            FROM line_channels
            WHERE organization_id = :org_id
              AND is_active = TRUE
              AND service_domain IN (:dom, \'all\')
              AND (branch_id IS NULL OR branch_id = :branch_id)';

    $stmt = db()->prepare($sql);
    $stmt->execute([
        'org_id'    => $orgId,
        'dom'       => $domain,
        'branch_id' => ($branchId !== null && $branchId !== '') ? $branchId : null,
    ]);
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