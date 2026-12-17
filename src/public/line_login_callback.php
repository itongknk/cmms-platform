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
return 'http';
}

try {
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (!empty($_GET['error'])) {
    $errDesc = trim((string) ($_GET['error_description'] ?? $_GET['error']));
    $_SESSION['login_flash_error'] = 'LINE Login ถูกยกเลิกหรือไม่สำเร็จ: ' . $errDesc;
    header('Location: /login.php');
    exit;
}

$code  = trim((string) ($_GET['code'] ?? ''));
$state = trim((string) ($_GET['state'] ?? ''));
$expectedState = (string) ($_SESSION['line_oauth_state'] ?? '');
unset($_SESSION['line_oauth_state']);

if ($code === '' || $state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
    $_SESSION['login_flash_error'] = 'สถานะการยืนยันตัวตน LINE Login ไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    header('Location: /login.php');
    exit;
}

$requestedOrgId = trim((string) ($_SESSION['line_oauth_org_id'] ?? ''));
unset($_SESSION['line_oauth_org_id']);

$orgStmt = db()->query('SELECT id FROM organizations WHERE deleted_at IS NULL ORDER BY created_at ASC LIMIT 1');
$defaultOrgId = (string) ($orgStmt ? ($orgStmt->fetchColumn() ?: '') : '');

$resolvedOrgId = '';
if ($requestedOrgId !== '') {
    $checkOrg = db()->prepare('SELECT id FROM organizations WHERE id::text = :oid AND deleted_at IS NULL LIMIT 1');
    $checkOrg->execute(['oid' => $requestedOrgId]);
    $resolvedOrgId = (string) ($checkOrg->fetchColumn() ?: '');
}
$lookupOrgId = $resolvedOrgId !== '' ? $resolvedOrgId : $defaultOrgId;

$channelId = trim((string) get_setting($lookupOrgId, 'line_login_channel_id', env_val('LINE_LOGIN_CHANNEL_ID', '')));
$channelSecret = trim((string) get_setting($lookupOrgId, 'line_login_channel_secret', env_val('LINE_LOGIN_CHANNEL_SECRET', '')));

if ($channelId === '' || $channelSecret === '') {
    $_SESSION['login_flash_error'] = 'ยังไม่ได้ตั้งค่า LINE Login Channel ID หรือ Channel Secret';
    header('Location: /login.php');
    exit;
}

$scheme = detect_request_scheme();
$host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
$redirectUri = $scheme . '://' . $host . '/line_login_callback.php';

$tokenCh = curl_init('https://api.line.me/oauth2/v2.1/token');
curl_setopt_array($tokenCh, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => $redirectUri,
        'client_id' => $channelId,
        'client_secret' => $channelSecret,
    ]),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 15,
]);
$tokenRaw = curl_exec($tokenCh);
$tokenCode = (int) curl_getinfo($tokenCh, CURLINFO_HTTP_CODE);
curl_close($tokenCh);

$tokenData = is_string($tokenRaw) ? json_decode($tokenRaw, true) : null;
$accessToken = is_array($tokenData) ? (string) ($tokenData['access_token'] ?? '') : '';

if ($tokenCode < 200 || $tokenCode >= 300 || $accessToken === '') {
    throw new RuntimeException('ไม่สามารถแลก Access Token จาก LINE ได้');
}

$profCh = curl_init('https://api.line.me/v2/profile');
curl_setopt_array($profCh, [
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 15,
]);
$profRaw = curl_exec($profCh);
$profCode = (int) curl_getinfo($profCh, CURLINFO_HTTP_CODE);
curl_close($profCh);

$profData = is_string($profRaw) ? json_decode($profRaw, true) : null;
$lineUserId = is_array($profData) ? trim((string) ($profData['userId'] ?? '')) : '';
$displayName = is_array($profData) ? trim((string) ($profData['displayName'] ?? 'LINE User')) : 'LINE User';
$pictureUrl = is_array($profData) ? trim((string) ($profData['pictureUrl'] ?? '')) : '';

if ($profCode < 200 || $profCode >= 300 || $lineUserId === '') {
    throw new RuntimeException('ไม่สามารถดึงข้อมูลโปรไฟล์ผู้ใช้จาก LINE ได้');
}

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
    if ((string) $user['status'] !== 'active') {
        $_SESSION['login_flash_error'] = 'บัญชีผู้ใช้นี้ไม่ได้เปิดใช้งาน (' . (string) $user['status'] . ')';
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
    'line_user_id'    => $lineUserId,
    'display_name'    => $displayName,
    'organization_id' => $lookupOrgId,
];
$_SESSION['pending_line_profile'] = [
    'line_user_id'    => $lineUserId,
    'display_name'    => $displayName,
    'picture_url'     => $pictureUrl,
    'organization_id' => $lookupOrgId,
];
header('Location: /login.php');
exit;
} catch (Throwable $e) {
$_SESSION['login_flash_error'] = $e->getMessage();
header('Location: /login.php');
exit;
}