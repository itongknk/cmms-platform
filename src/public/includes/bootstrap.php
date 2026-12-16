<?php

declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function env_val(string $key, string $default = ''): string
{
    $val = getenv($key);
    if ($val === false || $val === '') {
        return $_ENV[$key] ?? $_SERVER[$key] ?? $default;
    }
    return (string) $val;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = env_val('DB_HOST', 'postgres');
    $port = env_val('DB_PORT', '5432');
    $name = env_val('DB_DATABASE', 'cmmsdb');
    $user = env_val('DB_USERNAME', 'tong');
    $pass = env_val('DB_PASSWORD', '');

    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $name);
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

function redis_command(array $parts): array
{
    $host = env_val('REDIS_HOST', 'redis');
    $port = (int) env_val('REDIS_PORT', '6379');
    $password = env_val('REDIS_PASSWORD', '');

    $fp = @fsockopen($host, $port, $errno, $errstr, 3.0);
    if (!$fp) {
        return [
            'ok' => false,
            'message' => sprintf('Connection failed (%d): %s', $errno, $errstr),
        ];
    }

    stream_set_timeout($fp, 3);

    $sendResp = static function ($socket, array $cmdParts): ?string {
        $payload = '*' . count($cmdParts) . "\r\n";
        foreach ($cmdParts as $part) {
            $str = (string) $part;
            $payload .= '$' . strlen($str) . "\r\n" . $str . "\r\n";
        }
        fwrite($socket, $payload);

        $line = fgets($socket);
        if ($line === false) {
            return null;
        }
        $line = rtrim($line, "\r\n");

        if ($line !== '' && $line[0] === '+') {
            return substr($line, 1);
        }

        if ($line !== '' && $line[0] === '$') {
            $len = (int) substr($line, 1);
            if ($len < 0) {
                return null;
            }
            $data = '';
            while (strlen($data) < $len) {
                $chunk = fread($socket, $len - strlen($data));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $data .= $chunk;
            }
            fread($socket, 2);
            return $data;
        }

        return $line;
    };

    if ($password !== '') {
        $authResp = $sendResp($fp, ['AUTH', $password]);
        if ($authResp === null || str_starts_with($authResp, '-ERR')) {
            fclose($fp);
            return [
                'ok' => false,
                'message' => 'AUTH failed: ' . ($authResp ?? 'no response'),
            ];
        }
    }

    $resp = $sendResp($fp, $parts);
    fclose($fp);

    if ($resp === null || str_starts_with($resp, '-ERR')) {
        return [
            'ok' => false,
            'message' => 'Command error: ' . ($resp ?? 'no response'),
        ];
    }

    return [
        'ok' => true,
        'message' => $resp,
    ];
}

function current_user(): ?array
{
    return $_SESSION['cmms_user'] ?? null;
}

function require_login(): void
{
    if (!current_user()) {
        header('Location: /login.php');
        exit;
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['cmms_csrf'])) {
        $_SESSION['cmms_csrf'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['cmms_csrf'];
}

function verify_csrf(): void
{
    $token = (string) ($_POST['csrf_token'] ?? '');
    $sessionToken = (string) ($_SESSION['cmms_csrf'] ?? '');
    if ($sessionToken === '' || !hash_equals($sessionToken, $token)) {
        http_response_code(419);
        exit('Invalid CSRF token. Please refresh the page and try again.');
    }
}

function refresh_user_acl(string $userId): array
{
    $stmt = db()->prepare(
        'SELECT COALESCE(ARRAY_AGG(DISTINCT p.code), ARRAY[]::text[]) AS perms
         FROM user_roles ur
         JOIN role_permissions rp ON rp.role_id = ur.role_id
         JOIN permissions p ON p.id = rp.permission_id
         WHERE ur.user_id = :uid'
    );
    $stmt->execute(['uid' => $userId]);
    $rawPerms = (string) ($stmt->fetchColumn() ?: '{}');
    $perms = array_values(array_filter(explode(',', trim($rawPerms, '{}'))));

    $scopeStmt = db()->prepare(
        'SELECT scope_type, branch_id
         FROM user_branch_scopes
         WHERE user_id = :uid'
    );
    $scopeStmt->execute(['uid' => $userId]);
    $scopes = $scopeStmt->fetchAll();

    $hasAllBranches = in_array('system_admin', $_SESSION['cmms_user']['role_codes'] ?? [], true);
    $branchIds = [];
    foreach ($scopes as $sc) {
        if (($sc['scope_type'] ?? '') === 'all') {
            $hasAllBranches = true;
        }
        if (!empty($sc['branch_id'])) {
            $branchIds[] = (string) $sc['branch_id'];
        }
    }

    return [
        'permissions' => $perms,
        'has_all_branches' => $hasAllBranches,
        'branch_ids' => array_values(array_unique($branchIds)),
    ];
}

function can(string $permissionCode): bool
{
    $u = current_user();
    if (!$u) {
        return false;
    }
    if (in_array('system_admin', $u['role_codes'] ?? [], true)) {
        return true;
    }
    return in_array($permissionCode, $u['permissions'] ?? [], true);
}

function can_access_branch(string $branchId): bool
{
    $u = current_user();
    if (!$u || $branchId === '') {
        return false;
    }
    if (!empty($u['has_all_branches'])) {
        return true;
    }
    return in_array($branchId, $u['branch_ids'] ?? [], true);
}

function cmms_trace_id(?string $setTraceId = null): string
{
    static $current = null;
    if ($setTraceId !== null && trim($setTraceId) !== '') {
        $current = substr(preg_replace('/[^A-Za-z0-9._-]/', '', trim($setTraceId)), 0, 64);
        return $current;
    }
    if ($current !== null && $current !== '') {
        return $current;
    }
    $hdr = trim((string) ($_SERVER['HTTP_X_TRACE_ID'] ?? $_SERVER['HTTP_X_REQUEST_ID'] ?? ''));
    if ($hdr !== '') {
        $current = substr(preg_replace('/[^A-Za-z0-9._-]/', '', $hdr), 0, 64);
        if ($current !== '') {
            return $current;
        }
    }
    try {
        $current = 'trc_' . bin2hex(random_bytes(8));
    } catch (Throwable $e) {
        $current = 'trc_' . uniqid('', true);
    }
    return $current;
}

function write_audit(
    ?string $orgId,
    ?string $branchId,
    ?string $actorUserId,
    string $action,
    string $entityType,
    ?string $entityId = null,
    array $oldValues = [],
    array $newValues = []
): void {
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;

    db()->prepare(
        'INSERT INTO audit_logs (
            organization_id, branch_id, actor_user_id, action, entity_type, entity_id,
            old_values, new_values, ip_address, user_agent
         ) VALUES (
            :org_id, :branch_id, :actor_id, :action, :entity_type, :entity_id,
            :old_val::jsonb, :new_val::jsonb, :ip, :ua
         )'
    )->execute([
        'org_id' => $orgId ?: null,
        'branch_id' => $branchId ?: null,
        'actor_id' => $actorUserId ?: null,
        'action' => $action,
        'entity_type' => $entityType,
        'entity_id' => $entityId ?: null,
        'old_val' => $oldValues ? json_encode($oldValues, JSON_UNESCAPED_UNICODE) : null,
        'new_val' => json_encode(array_merge(['trace_id' => cmms_trace_id()], $newValues), JSON_UNESCAPED_UNICODE),
        'ip' => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null,
        'ua' => $ua,
    ]);
}

function h(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function get_setting(string $orgId, string $key, string $default = '', ?string $branchId = null): string
{
    try {
        if ($branchId !== null && $branchId !== '') {
            $stmt = db()->prepare(
                'SELECT setting_value
                 FROM system_settings
                 WHERE organization_id = :org_id
                   AND branch_id = :branch_id
                   AND setting_key = :k
                 LIMIT 1'
            );
            $stmt->execute([
                'org_id' => $orgId,
                'branch_id' => $branchId,
                'k' => $key,
            ]);
        } else {
            $stmt = db()->prepare(
                'SELECT setting_value
                 FROM system_settings
                 WHERE organization_id = :org_id
                   AND branch_id IS NULL
                   AND setting_key = :k
                 LIMIT 1'
            );
            $stmt->execute([
                'org_id' => $orgId,
                'k' => $key,
            ]);
        }

        $raw = $stmt->fetchColumn();
        if ($raw === false || $raw === null) {
            return $default;
        }

        $decoded = json_decode((string) $raw, true);
        if (is_array($decoded) && array_key_exists('value', $decoded)) {
            return (string) $decoded['value'];
        }

        return is_scalar($decoded) ? (string) $decoded : $default;
    } catch (Throwable) {
        return $default;
    }
}

function set_setting(string $orgId, string $key, string $value, ?string $actorUserId = null, ?string $branchId = null): void
{
    $jsonPayload = json_encode(['value' => $value], JSON_UNESCAPED_UNICODE);

    if ($branchId !== null && $branchId !== '') {
        $existing = db()->prepare(
            'SELECT id FROM system_settings
             WHERE organization_id = :org_id AND branch_id = :branch_id AND setting_key = :k'
        );
        $existing->execute(['org_id' => $orgId, 'branch_id' => $branchId, 'k' => $key]);
        $id = $existing->fetchColumn();

        if ($id) {
            db()->prepare(
                'UPDATE system_settings
                 SET setting_value = :val::jsonb, updated_by = :uid, updated_at = NOW()
                 WHERE id = :id'
            )->execute(['val' => $jsonPayload, 'uid' => $actorUserId, 'id' => $id]);
        } else {
            db()->prepare(
                'INSERT INTO system_settings (organization_id, branch_id, setting_key, setting_value, updated_by)
                 VALUES (:org_id, :branch_id, :k, :val::jsonb, :uid)'
            )->execute(['org_id' => $orgId, 'branch_id' => $branchId, 'k' => $key, 'val' => $jsonPayload, 'uid' => $actorUserId]);
        }
    } else {
        $existing = db()->prepare(
            'SELECT id FROM system_settings
             WHERE organization_id = :org_id AND branch_id IS NULL AND setting_key = :k'
        );
        $existing->execute(['org_id' => $orgId, 'k' => $key]);
        $id = $existing->fetchColumn();

        if ($id) {
            db()->prepare(
                'UPDATE system_settings
                 SET setting_value = :val::jsonb, updated_by = :uid, updated_at = NOW()
                 WHERE id = :id'
            )->execute(['val' => $jsonPayload, 'uid' => $actorUserId, 'id' => $id]);
        } else {
            db()->prepare(
                'INSERT INTO system_settings (organization_id, branch_id, setting_key, setting_value, updated_by)
                 VALUES (:org_id, NULL, :k, :val::jsonb, :uid)'
            )->execute(['org_id' => $orgId, 'k' => $key, 'val' => $jsonPayload, 'uid' => $actorUserId]);
        }
    }
}

function mask_secret(string $secret): string
{
    $len = strlen($secret);
    if ($len === 0) {
        return 'ยังไม่ได้ตั้งค่า';
    }
    if ($len <= 8) {
        return str_repeat('*', $len);
    }
    return substr($secret, 0, 4) . str_repeat('*', min(12, $len - 8)) . substr($secret, -4);
}