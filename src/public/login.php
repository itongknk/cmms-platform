<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (current_user()) {
    header('Location: /work_orders.php');
    exit;
}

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

function complete_user_login(array $user, ?string $bindLineUserId = null): void
{
    $pdo = db();

    if ($bindLineUserId !== null && $bindLineUserId !== '') {
        $dupStmt = $pdo->prepare('SELECT id FROM users WHERE line_user_id = :luid AND id <> :uid AND deleted_at IS NULL LIMIT 1');
        $dupStmt->execute(['luid' => $bindLineUserId, 'uid' => $user['id']]);
        if ($dupStmt->fetch()) {
            throw new RuntimeException('บัญชี LINE นี้ถูกผูกกับผู้ใช้งานอื่นในระบบแล้ว กรุณาติดต่อผู้ดูแลระบบ');
        }

        $pdo->prepare('UPDATE users SET line_user_id = :luid, last_login_at = NOW(), updated_at = NOW() WHERE id = :id')
            ->execute(['luid' => $bindLineUserId, 'id' => $user['id']]);
    } else {
        $pdo->prepare('UPDATE users SET last_login_at = NOW(), updated_at = NOW() WHERE id = :id')
            ->execute(['id' => $user['id']]);
    }

    $roleStmt = $pdo->prepare(
        'SELECT r.code, r.name
         FROM user_roles ur
         JOIN roles r ON r.id = ur.role_id
         WHERE ur.user_id = :uid'
    );
    $roleStmt->execute(['uid' => $user['id']]);
    $roleRows = $roleStmt->fetchAll();
    $roleCodes = array_column($roleRows, 'code');
    $roleNames = array_column($roleRows, 'name');

    session_regenerate_id(true);
    $_SESSION['cmms_user'] = [
        'id' => $user['id'],
        'organization_id' => $user['organization_id'],
        'username' => $user['username'],
        'full_name' => $user['full_name'] ?: $user['username'],
        'position_title' => $user['position_title'] ?: '-',
        'organization_name' => $user['organization_name'] ?: 'Enterprise Organization',
        'role_codes' => $roleCodes,
        'roles_label' => $roleNames ? implode(', ', $roleNames) : 'No Role',
        'permissions' => [],
        'has_all_branches' => false,
        'branch_ids' => [],
    ];

    $acl = refresh_user_acl((string) $user['id']);
    $_SESSION['cmms_user']['permissions'] = $acl['permissions'];
    $_SESSION['cmms_user']['has_all_branches'] = $acl['has_all_branches'];
    $_SESSION['cmms_user']['branch_ids'] = $acl['branch_ids'];

    unset($_SESSION['pending_line_bind']);

    write_audit(
        (string) $user['organization_id'],
        null,
        (string) $user['id'],
        $bindLineUserId ? 'auth.login_and_bind_line' : 'auth.login',
        'users',
        (string) $user['id'],
        [],
        ['username' => $user['username'], 'line_bound' => $bindLineUserId !== null]
    );
}

$error = (string) ($_SESSION['login_flash_error'] ?? '');
unset($_SESSION['login_flash_error']);

$pendingLine = $_SESSION['pending_line_bind'] ?? null;
$usernameInput = '';

if (isset($_GET['cancel_bind'])) {
    unset($_SESSION['pending_line_bind']);
    header('Location: /login.php');
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'line_login') {
    try {
        $orgStmt = db()->query('SELECT id FROM organizations WHERE deleted_at IS NULL ORDER BY created_at ASC LIMIT 1');
        $defaultOrgId = (string) ($orgStmt ? ($orgStmt->fetchColumn() ?: '') : '');

        $requestedOrgId   = trim((string) ($_GET['org_id'] ?? ''));
        $requestedOrgCode = strtoupper(trim((string) ($_GET['org_code'] ?? '')));
        $targetOrgId      = $defaultOrgId;

        if ($requestedOrgId !== '') {
            $stmtOrg = db()->prepare(
                "SELECT id FROM organizations
                 WHERE id::text = :oid
                   AND deleted_at IS NULL
                   AND COALESCE(status, 'active') = 'active'
                 LIMIT 1"
            );
            $stmtOrg->execute(['oid' => $requestedOrgId]);
            $foundOrgId = (string) ($stmtOrg->fetchColumn() ?: '');
            if ($foundOrgId !== '') {
                $targetOrgId = $foundOrgId;
            }
        } elseif ($requestedOrgCode !== '') {
            $stmtOrg = db()->prepare(
                "SELECT id FROM organizations
                 WHERE UPPER(code) = :ocode
                   AND deleted_at IS NULL
                   AND COALESCE(status, 'active') = 'active'
                 LIMIT 1"
            );
            $stmtOrg->execute(['ocode' => $requestedOrgCode]);
            $foundOrgId = (string) ($stmtOrg->fetchColumn() ?: '');
            if ($foundOrgId !== '') {
                $targetOrgId = $foundOrgId;
            }
        }

        $lineLoginChannelId = trim((string) get_setting(
            $targetOrgId,
            'line_login_channel_id',
            env_val('LINE_LOGIN_CHANNEL_ID', '')
        ));

        if ($lineLoginChannelId === '') {
            $error = '???????????????? LINE Login Channel ID ????????????????? ???????????????????? Username/Password ????';
        } else {
            $state = bin2hex(random_bytes(16));
            $_SESSION['line_oauth_state']  = $state;
            $_SESSION['line_oauth_org_id'] = $targetOrgId;

            $scheme = detect_request_scheme();
            $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost:8080');
            $redirectUri = $scheme . '://' . $host . '/line_login_callback.php';

            $authUrl = 'https://access.line.me/oauth2/v2.1/authorize?' . http_build_query([
                'response_type' => 'code',
                'client_id'     => $lineLoginChannelId,
                'redirect_uri'  => $redirectUri,
                'state'         => $state,
                'scope'         => 'profile openid',
            ]);

            header('Location: ' . $authUrl);
            exit;
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usernameInput = trim((string) ($_POST['username'] ?? ''));
    $passwordInput = (string) ($_POST['password'] ?? '');
    $bindLineUserId = is_array($pendingLine) ? (string) ($pendingLine['line_user_id'] ?? '') : '';

    try {
        if ($usernameInput === '' || $passwordInput === '') {
            throw new RuntimeException('กรุณากรอกชื่อผู้ใช้งานและรหัสผ่าน');
        }

        $stmt = db()->prepare(
            'SELECT u.id,
                    u.organization_id,
                    u.username,
                    u.password_hash,
                    u.status,
                    e.full_name,
                    e.position_title,
                    o.name AS organization_name
             FROM users u
             LEFT JOIN employees e ON e.id = u.employee_id
             LEFT JOIN organizations o ON o.id = u.organization_id
             WHERE LOWER(u.username) = LOWER(:username)
               AND u.deleted_at IS NULL
             LIMIT 1'
        );
        $stmt->execute(['username' => $usernameInput]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($passwordInput, (string) $user['password_hash'])) {
            throw new RuntimeException('ชื่อผู้ใช้งานหรือรหัสผ่านไม่ถูกต้อง');
        }

        if ($user['status'] !== 'active') {
            throw new RuntimeException('บัญชีของคุณถูกระงับการใช้งาน (' . $user['status'] . ')');
        }

        complete_user_login($user, $bindLineUserId !== '' ? $bindLineUserId : null);
        header('Location: /work_orders.php');
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>เข้าสู่ระบบ - CMMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <style>
        body {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f4f6f9;
        }
        .login-card {
            width: 100%;
            max-width: 420px;
            border-radius: 12px;
        }
        .btn-line {
            background-color: #06c755;
            border-color: #06c755;
            color: #fff;
        }
        .btn-line:hover {
            background-color: #05b34c;
            border-color: #05b34c;
            color: #fff;
        }
    </style>
</head>
<body>
    <div class="card login-card shadow-sm border-0 p-4">
        <h4 class="mb-3 text-center fw-bold">เข้าสู่ระบบ CMMS</h4>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger py-2" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php if (is_array($pendingLine) && !empty($pendingLine['line_user_id'])): ?>
            <div class="alert alert-info py-2">
                <div class="fw-semibold">บัญชี LINE: <?= htmlspecialchars((string) ($pendingLine['display_name'] ?? 'ผู้ใช้งาน LINE'), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="small">กรุณายืนยัน Username และ Password เพื่อผูกบัญชีในครั้งแรก</div>
                <div class="d-flex justify-content-between align-items-center mt-1">
                                    <a href="/login.php?cancel_bind=1" class="small text-decoration-none">ยกเลิกการผูกบัญชี LINE</a>
                                    <div class="d-flex flex-column align-items-end gap-1"><a href="/register_line.php" class="small fw-semibold text-success text-decoration-none">สมัครเข้าหน่วยเดิม (แจ้งซ่อม)</a><a href="/register_org.php" class="small fw-semibold text-primary text-decoration-none">สมัครเปิดหน่วยงานใหม่ (Sub-data)</a></div>
                                </div>
            </div>
        <?php endif; ?>

        <form method="post" action="/login.php" novalidate>
            <div class="mb-3">
                <label for="username" class="form-label">ชื่อผู้ใช้งาน (Username)</label>
                <input type="text" class="form-control" id="username" name="username" value="<?= htmlspecialchars($usernameInput, ENT_QUOTES, 'UTF-8') ?>" required autofocus>
            </div>
            <div class="mb-3">
                <label for="password" class="form-label">รหัสผ่าน (Password)</label>
                <input type="password" class="form-control" id="password" name="password" required>
            </div>
            <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold mb-3">
                <i class="fa-solid fa-right-to-bracket me-1"></i> เข้าสู่ระบบ
            </button>
        </form>
        <div class="text-center mt-2">
            <a href="/register_org.php" class="small fw-semibold text-decoration-none">????????????????????? (Sub-data)</a>
        </div>


        <hr class="my-3">

        <a href="/login.php?action=line_login" class="btn btn-line w-100 py-2 fw-semibold">
            <i class="fa-brands fa-line fa-lg me-1"></i> เข้าสู่ระบบด้วย LINE
        </a>
    </div>
</body>
</html>