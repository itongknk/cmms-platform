<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

function detect_request_scheme(): string
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return 'https';
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        $proto = strtolower(trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
        if ($proto === 'https') {
            return 'https';
        }
        if ($proto === 'http') {
            return 'http';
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

$state = (string) ($_GET['state'] ?? '');
$code = (string) ($_GET['code'] ?? '');
$expectedState = (string) ($_SESSION['line_oauth_state'] ?? '');
unset($_SESSION['line_oauth_state']);

if ($state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
    $_SESSION['login_flash_error'] = 'การยืนยันตัวตน LINE ไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    header('Location: /login.php');
    exit;
}

if ($code === '') {
    $_SESSION['login_flash_error'] = 'ยกเลิกการเข้าสู่ระบบด้วย LINE';
    header('Location: /login.php');
    exit;
}

try {
    $orgStmt = db()->query('SELECT id FROM organizations WHERE deleted_at IS NULL ORDER BY created_at ASC LIMIT 1');
    $defaultOrgId = (string) ($orgStmt->fetchColumn() ?: '');

    $channelId = get_setting($defaultOrgId, 'line_login_channel_id', env_val('LINE_LOGIN_CHANNEL_ID', ''));
    $channelSecret = get_setting($defaultOrgId, 'line_login_channel_secret', env_val('LINE_LOGIN_CHANNEL_SECRET', ''));

    if ($channelId === '' || $channelSecret === '') {
        throw new RuntimeException('ยังไม่ได้ตั้งค่า LINE Login Channel ID หรือ Channel Secret ในหน้าตั้งค่าระบบ');
    }

    $scheme = detect_request_scheme();
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost:8080');
    $redirectUri = $scheme . '://' . $host . '/line_login_callback.php';

    $ch = curl_init('https://api.line.me/oauth2/v2.1/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $channelId,
            'client_secret' => $channelSecret,
        ]),
        CURLOPT_TIMEOUT => 10,
    ]);
    $tokenRaw = curl_exec($ch);
    $tokenHttp = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $tokenData = is_string($tokenRaw) ? json_decode($tokenRaw, true) : null;
    if ($tokenHttp !== 200 || empty($tokenData['access_token'])) {
        throw new RuntimeException('ไม่สามารถรับ Token จาก LINE ได้ (HTTP ' . $tokenHttp . ')');
    }

    $chProf = curl_init('https://api.line.me/v2/profile');
    curl_setopt_array($chProf, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tokenData['access_token']],
        CURLOPT_TIMEOUT => 10,
    ]);
    $profRaw = curl_exec($chProf);
    $profHttp = (int) curl_getinfo($chProf, CURLINFO_HTTP_CODE);
    curl_close($chProf);

    $profile = is_string($profRaw) ? json_decode($profRaw, true) : null;
    if ($profHttp !== 200 || empty($profile['userId'])) {
        throw new RuntimeException('ไม่สามารถดึงข้อมูลโปรไฟล์ LINE ได้');
    }

    $lineUserId = (string) $profile['userId'];
    $displayName = (string) ($profile['displayName'] ?? 'ผู้ใช้งาน LINE');

    $stmt = db()->prepare(
        'SELECT u.id,
                u.organization_id,
                u.username,
                u.status,
                e.full_name,
                e.position_title,
                o.name AS organization_name
         FROM users u
         LEFT JOIN employees e ON e.id = u.employee_id
         LEFT JOIN organizations o ON o.id = u.organization_id
         WHERE u.line_user_id = :luid
           AND u.deleted_at IS NULL
         LIMIT 1'
    );
    $stmt->execute(['luid' => $lineUserId]);
    $user = $stmt->fetch();

    if ($user) {
        if ($user['status'] !== 'active') {
            $_SESSION['login_flash_error'] = 'บัญชีของคุณถูกระงับการใช้งาน (' . $user['status'] . ')';
            header('Location: /login.php');
            exit;
        }

        $roleStmt = db()->prepare(
            'SELECT r.code, r.name
             FROM user_roles ur
             JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = :uid'
        );
        $roleStmt->execute(['uid' => $user['id']]);
        $roleRows = $roleStmt->fetchAll();

        db()->prepare('UPDATE users SET last_login_at = NOW(), updated_at = NOW() WHERE id = :id')
            ->execute(['id' => $user['id']]);

        session_regenerate_id(true);
        $_SESSION['cmms_user'] = [
            'id' => $user['id'],
            'organization_id' => $user['organization_id'],
            'username' => $user['username'],
            'full_name' => $user['full_name'] ?: $displayName,
            'position_title' => $user['position_title'] ?: '-',
            'organization_name' => $user['organization_name'] ?: 'Enterprise Organization',
            'role_codes' => array_column($roleRows, 'code'),
            'roles_label' => $roleRows ? implode(', ', array_column($roleRows, 'name')) : 'No Role',
            'permissions' => [],
            'has_all_branches' => false,
            'branch_ids' => [],
        ];

        $acl = refresh_user_acl((string) $user['id']);
        $_SESSION['cmms_user']['permissions'] = $acl['permissions'];
        $_SESSION['cmms_user']['has_all_branches'] = $acl['has_all_branches'];
        $_SESSION['cmms_user']['branch_ids'] = $acl['branch_ids'];

        write_audit(
            (string) $user['organization_id'],
            null,
            (string) $user['id'],
            'auth.login_line',
            'users',
            (string) $user['id'],
            [],
            ['line_user_id' => $lineUserId]
        );

        header('Location: /work_orders.php');
        exit;
    }

    $_SESSION['pending_line_bind'] = [
        'line_user_id' => $lineUserId,
        'display_name' => $displayName,
    ];
    header('Location: /login.php');
    exit;
} catch (Throwable $e) {
    $_SESSION['login_flash_error'] = $e->getMessage();
    header('Location: /login.php');
    exit;
}