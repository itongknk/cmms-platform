<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$u = current_user();
if ($u) {
    try {
        write_audit(
            (string) ($u['organization_id'] ?? ''),
            null,
            (string) ($u['id'] ?? ''),
            'auth.logout',
            'users',
            (string) ($u['id'] ?? ''),
            [],
            ['username' => $u['username'] ?? '']
        );
    } catch (Throwable) {
        // ข้ามการบันทึก audit หากมีปัญหาชั่วคราว เพื่อไม่ให้ขัดขวางการออกจากระบบ
    }
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'] ?: '/',
        $params['domain'] ?: '',
        (bool) $params['secure'],
        (bool) $params['httponly']
    );
}

session_destroy();

header('Location: /login.php');
exit;