<?php

declare(strict_types=1);

function cmms_drive_is_pgsql(PDO $pdo): bool
{
    try {
        return strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'pgsql';
    } catch (Throwable $e) {
        return true;
    }
}

function cmms_drive_tbl(PDO $pdo, string $table): string
{
    return cmms_drive_is_pgsql($pdo) ? 'public.' . $table : $table;
}

function cmms_drive_uuid_cast(PDO $pdo): string
{
    return cmms_drive_is_pgsql($pdo) ? '::uuid' : '';
}

// [CMMS_DRIVE_AUTH_ROLES_DB_V2]
function cmms_drive_has_write_permission(array $user, array $roles = []): bool
{
    $rolePool = array_values(array_unique(array_filter(array_map(
        static fn($r): string => strtolower(trim((string) $r)),
        array_merge(
            $roles,
            is_array($user['roles'] ?? null) ? $user['roles'] : [],
            isset($user['role']) && is_string($user['role']) ? [$user['role']] : []
        )
    ))));

    $readOnlyRoles = ['executive', 'executive_auditor', 'viewer', 'read_only', 'readonly', 'auditor'];
    $writeRoles = [
        'system_admin',
        'central_maint_mgr',
        'branch_manager',
        'regional_manager',
        'department_head',
        'it_technician',
        'general_technician',
        'technician',
    ];

    if (!empty(array_intersect($rolePool, $writeRoles))) {
        return true;
    }

    if (function_exists('can')) {
        if (can('org.manage') || can('work_orders.manage')) {
            return true;
        }
    }

    $perms = $user['permissions'] ?? $user['capabilities'] ?? [];
    if (is_array($perms)) {
        $permList = array_map('strtolower', array_map('strval', $perms));
        if (in_array('org.manage', $permList, true) || in_array('work_orders.manage', $permList, true)) {
            return true;
        }
    }

    if (!empty(array_intersect($rolePool, $readOnlyRoles))) {
        return false;
    }

    return false;
}

function cmms_drive_resolve_branch_scopes(PDO $pdo, string $userId, string $orgId, array $roles = []): array
{
    $rolePool = array_map('strtolower', $roles);
    $hasAll = (bool) array_intersect($rolePool, ['system_admin', 'central_maint_mgr']);
    $branchIds = [];

    if ($userId !== '' && $orgId !== '') {
        try {
            $tbl = cmms_drive_tbl($pdo, 'user_branch_scopes');
            $stmt = $pdo->prepare(
                "SELECT scope_type, branch_id FROM {$tbl} WHERE user_id = :uid AND organization_id = :oid"
            );
            $stmt->execute([':uid' => $userId, ':oid' => $orgId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $st = strtolower(trim((string) ($row['scope_type'] ?? '')));
                if (in_array($st, ['all', 'all_branches', 'global'], true)) {
                    $hasAll = true;
                }
                $bid = trim((string) ($row['branch_id'] ?? ''));
                if ($bid !== '' && !in_array($bid, $branchIds, true)) {
                    $branchIds[] = $bid;
                }
            }
        } catch (Throwable $e) {
            // เน€เธยเน€เธยเน€เธยเน€เธยเน€เธเธ’เน€เธโ€ขเน€เธเธ’เน€เธเธเน€เธยเน€เธโ€”เน€เธยเน€เธเธ’เน€เธโ€”เน€เธยเน€เธเธ…เน€เธเธเน€เธเธเน€เธเธ’เน€เธเธเน€เธยเน€เธเธ’เน€เธเธเน€เธเธเน€เธเธ’เน€เธยเน€เธเธ’เน€เธโ€”เน€เธเธ•เน€เธยเน€เธยเน€เธย
        }
    }

    return ['has_all' => $hasAll, 'branch_ids' => $branchIds];
}

function cmms_drive_authorize(
    PDO $pdo,
    array $user,
    string $action,
    string $targetOrgId,
    ?string $targetBranchId = null,
    array $roles = []
): array {
    $userId = trim((string) ($user['id'] ?? ''));
    $userOrgId = trim((string) ($user['organization_id'] ?? ''));
    $isPlatformAdmin = !empty($user['is_platform_admin']) || !empty($_SESSION['is_platform_admin']);
    if (!$isPlatformAdmin && $userId !== '' && preg_match('/^[0-9a-fA-F-]{36}$/', $userId)) {
        try {
            $uTbl = cmms_drive_tbl($pdo, 'users');
            $uCast = cmms_drive_uuid_cast($pdo);
            $uStmt = $pdo->prepare("SELECT is_platform_admin, organization_id FROM {$uTbl} WHERE id = :uid{$uCast} LIMIT 1");
            $uStmt->execute([':uid' => $userId]);
            $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($uRow)) {
                $flag = $uRow['is_platform_admin'] ?? false;
                $isPlatformAdmin = ($flag === true || $flag === 1 || $flag === '1' || strtolower((string) $flag) === 't' || strtolower((string) $flag) === 'true');
                if ($userOrgId === '' && !empty($uRow['organization_id'])) {
                    $userOrgId = trim((string) $uRow['organization_id']);
                }
            }
        } catch (Throwable $e) {
            // keep existing flag
        }
    }

    if ($userId === '') {
        return ['allowed' => false, 'reason' => 'unauthenticated'];
    }

    if ($targetOrgId === '' || !preg_match('/^[0-9a-fA-F-]{36}$/', $targetOrgId)) {
        return ['allowed' => false, 'reason' => 'invalid_org_scope'];
    }

    if (!$isPlatformAdmin && ($userOrgId === '' || !hash_equals(strtolower($userOrgId), strtolower($targetOrgId)))) {
        return ['allowed' => false, 'reason' => 'org_mismatch'];
    }

    if ($action === 'config_system') {
        if (!$isPlatformAdmin) {
            return ['allowed' => false, 'reason' => 'platform_admin_required'];
        }
        return ['allowed' => true, 'scope' => 'platform', 'org_id' => $targetOrgId, 'branch_id' => null];
    }

    if ($isPlatformAdmin) {
        return ['allowed' => true, 'scope' => 'platform', 'org_id' => $targetOrgId, 'branch_id' => $targetBranchId];
    }

    $scopeInfo = cmms_drive_resolve_branch_scopes($pdo, $userId, $targetOrgId, $roles);
    $hasAll = !empty($scopeInfo['has_all']);
    $allowedBranches = (array) ($scopeInfo['branch_ids'] ?? []);

    if ($targetBranchId !== null && $targetBranchId !== '') {
        if (!$hasAll && !in_array($targetBranchId, $allowedBranches, true)) {
            return ['allowed' => false, 'reason' => 'branch_out_of_scope'];
        }
    } elseif ($action === 'config_branch' || $action === 'sync_push') {
        if (!$hasAll) {
            return ['allowed' => false, 'reason' => 'branch_scope_required'];
        }
    }

    if ($action === 'config_branch' || $action === 'sync_push') {
        if (!cmms_drive_has_write_permission($user, $roles)) {
            return ['allowed' => false, 'reason' => 'write_sync_forbidden'];
        }
        return ['allowed' => true, 'scope' => 'branch_scoped', 'org_id' => $targetOrgId, 'branch_id' => $targetBranchId];
    }

    if ($action === 'view_file') {
        return ['allowed' => true, 'scope' => 'branch_scoped', 'org_id' => $targetOrgId, 'branch_id' => $targetBranchId];
    }

    return ['allowed' => false, 'reason' => 'unknown_action'];
}

function cmms_drive_resolve_target_config(PDO $pdo, string $orgId, ?string $branchId): ?array
{
    $cfgTbl = cmms_drive_tbl($pdo, 'google_drive_configs');
    $cast = cmms_drive_uuid_cast($pdo);

    if ($branchId !== null && $branchId !== '') {
        $stmt = $pdo->prepare(
            "SELECT * FROM {$cfgTbl}
             WHERE organization_id = :org_id{$cast} AND branch_id = :branch_id{$cast} AND is_enabled = 1
             LIMIT 1"
        );
        $stmt->execute([':org_id' => $orgId, ':branch_id' => $branchId]);
        $branchCfg = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($branchCfg)) {
            return $branchCfg;
        }
    }

    $orgStmt = $pdo->prepare(
        "SELECT * FROM {$cfgTbl}
         WHERE organization_id = :org_id{$cast} AND branch_id IS NULL AND is_enabled = 1
         LIMIT 1"
    );
    $orgStmt->execute([':org_id' => $orgId]);
    $orgCfg = $orgStmt->fetch(PDO::FETCH_ASSOC);

    return is_array($orgCfg) ? $orgCfg : null;
}

function cmms_drive_sync_attachment(
    PDO $pdo,
    array $user,
    string $attachmentId,
    callable $uploader,
    array $roles = []
): array {
    $attTbl = cmms_drive_tbl($pdo, 'work_order_attachments');
    $woTbl  = cmms_drive_tbl($pdo, 'work_orders');
    $cast   = cmms_drive_uuid_cast($pdo);

    $q = $pdo->prepare(
        "SELECT a.*, w.branch_id AS wo_branch_id, w.wo_number
         FROM {$attTbl} a
         INNER JOIN {$woTbl} w ON w.id = a.work_order_id
         WHERE a.id = :att_id{$cast}
         LIMIT 1"
    );
    $q->execute([':att_id' => $attachmentId]);
    $att = $q->fetch(PDO::FETCH_ASSOC);

    if (!is_array($att)) {
        return ['ok' => false, 'status' => 'failed', 'error' => 'attachment_not_found'];
    }

    $orgId = (string) $att['organization_id'];
    $branchId = isset($att['wo_branch_id']) && $att['wo_branch_id'] !== '' ? (string) $att['wo_branch_id'] : null;

    $auth = cmms_drive_authorize($pdo, $user, 'sync_push', $orgId, $branchId, $roles);
    if (empty($auth['allowed'])) {
        return ['ok' => false, 'status' => 'forbidden', 'error' => (string) ($auth['reason'] ?? 'forbidden')];
    }

    if (($att['drive_sync_status'] ?? '') === 'synced' && !empty($att['drive_file_id'])) {
        return ['ok' => true, 'status' => 'synced', 'drive_file_id' => (string) $att['drive_file_id']];
    }

    $cfg = cmms_drive_resolve_target_config($pdo, $orgId, $branchId);
    $folderId = trim((string) ($cfg['target_folder_id'] ?? $cfg['root_folder_id'] ?? ''));
    if ($cfg === null || $folderId === '') {
        $err = 'drive_not_enabled_or_folder_missing';
        $pdo->prepare(
            "UPDATE {$attTbl}
             SET drive_sync_status = 'failed', drive_last_error = :err, drive_updated_at = CURRENT_TIMESTAMP
             WHERE id = :id{$cast}"
        )->execute([':err' => $err, ':id' => $attachmentId]);
        return ['ok' => false, 'status' => 'failed', 'error' => $err];
    }

    try {
        $remote = $uploader($att, $folderId, $cfg);
        $fileId = trim((string) ($remote['file_id'] ?? ''));
        if ($fileId === '') {
            throw new RuntimeException('empty_drive_file_id');
        }

        $pdo->prepare(
            "UPDATE {$attTbl}
             SET drive_sync_status = 'synced',
                 drive_file_id = :file_id,
                 drive_folder_id = :folder_id,
                 drive_last_error = NULL,
                 drive_synced_at = CURRENT_TIMESTAMP,
                 drive_updated_at = CURRENT_TIMESTAMP
             WHERE id = :id{$cast}"
        )->execute([
            ':file_id'   => $fileId,
            ':folder_id' => $folderId,
            ':id'        => $attachmentId,
        ]);

        if (function_exists('write_audit')) {
            write_audit($orgId, $branchId, (string) $user['id'], 'drive.attachment_synced', 'work_order_attachments', $attachmentId, [], [
                'drive_file_id'   => $fileId,
                'drive_folder_id' => $folderId,
            ]);
        }

        return ['ok' => true, 'status' => 'synced', 'drive_file_id' => $fileId];
    } catch (Throwable $e) {
        $shortErr = mb_substr($e->getMessage(), 0, 250);
        $pdo->prepare(
            "UPDATE {$attTbl}
             SET drive_sync_status = 'failed',
                 drive_last_error = :err,
                 drive_updated_at = CURRENT_TIMESTAMP
             WHERE id = :id{$cast}"
        )->execute([
            ':err' => $shortErr,
            ':id'  => $attachmentId,
        ]);
        return ['ok' => false, 'status' => 'failed', 'error' => $shortErr];
    }
}

function cmms_drive_save_config(
    PDO $pdo,
    array $user,
    string $targetOrgId,
    ?string $targetBranchId,
    array $input,
    array $roles = []
): array {
    $isSystemConfig = ($targetBranchId === null || $targetBranchId === '');
    $action = $isSystemConfig ? 'config_system' : 'config_branch';
    $auth = cmms_drive_authorize($pdo, $user, $action, $targetOrgId, $targetBranchId, $roles);
    if (empty($auth['allowed'])) {
        return ['ok' => false, 'error' => (string) ($auth['reason'] ?? 'forbidden')];
    }

    $cfgTbl = cmms_drive_tbl($pdo, 'google_drive_configs');
    $cast = cmms_drive_uuid_cast($pdo);
    $isEnabled = !empty($input['is_enabled']) ? 1 : 0;
    $authMode = in_array((string) ($input['auth_mode'] ?? 'service_account'), ['service_account', 'oauth'], true) ? (string) ($input['auth_mode'] ?? 'service_account') : 'service_account';
    $rootFolderId = trim((string) ($input['root_folder_id'] ?? ''));
    $targetFolderId = trim((string) ($input['target_folder_id'] ?? ''));
    $credentialEncrypted = isset($input['credential_encrypted']) && trim((string) $input['credential_encrypted']) !== ''
        ? trim((string) $input['credential_encrypted'])
        : null;

    if ($targetBranchId !== null && $targetBranchId !== '') {
        $find = $pdo->prepare(
            "SELECT id FROM {$cfgTbl} WHERE organization_id = :oid{$cast} AND branch_id = :bid{$cast} LIMIT 1"
        );
        $find->execute([':oid' => $targetOrgId, ':bid' => $targetBranchId]);
        $existingId = $find->fetchColumn();

        if ($existingId !== false && $existingId !== null) {
            $sql = "UPDATE {$cfgTbl}
                    SET is_enabled = :en, auth_mode = :am, target_folder_id = :tf,
                        root_folder_id = COALESCE(NULLIF(:rf, ''), root_folder_id),
                        credential_encrypted = COALESCE(:cred, credential_encrypted),
                        updated_by = :ub{$cast}, updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id";
            $pdo->prepare($sql)->execute([
                ':en' => $isEnabled,
                ':am' => $authMode,
                ':tf' => $targetFolderId !== '' ? $targetFolderId : null,
                ':rf' => $rootFolderId,
                ':cred' => $credentialEncrypted,
                ':ub' => (string) $user['id'],
                ':id' => $existingId,
            ]);
        } else {
            $sql = "INSERT INTO {$cfgTbl}
                    (organization_id, branch_id, is_enabled, auth_mode, root_folder_id, target_folder_id, credential_encrypted, updated_by)
                    VALUES (:oid{$cast}, :bid{$cast}, :en, :am, :rf, :tf, :cred, :ub{$cast})";
            $pdo->prepare($sql)->execute([
                ':oid' => $targetOrgId,
                ':bid' => $targetBranchId,
                ':en' => $isEnabled,
                ':am' => $authMode,
                ':rf' => $rootFolderId !== '' ? $rootFolderId : null,
                ':tf' => $targetFolderId !== '' ? $targetFolderId : null,
                ':cred' => $credentialEncrypted,
                ':ub' => (string) $user['id'],
            ]);
        }
    } else {
        $find = $pdo->prepare(
            "SELECT id FROM {$cfgTbl} WHERE organization_id = :oid{$cast} AND branch_id IS NULL LIMIT 1"
        );
        $find->execute([':oid' => $targetOrgId]);
        $existingId = $find->fetchColumn();

        if ($existingId !== false && $existingId !== null) {
            $sql = "UPDATE {$cfgTbl}
                    SET is_enabled = :en, auth_mode = :am,
                        root_folder_id = :rf,
                        target_folder_id = COALESCE(NULLIF(:tf, ''), target_folder_id),
                        credential_encrypted = COALESCE(:cred, credential_encrypted),
                        updated_by = :ub{$cast}, updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id";
            $pdo->prepare($sql)->execute([
                ':en' => $isEnabled,
                ':am' => $authMode,
                ':rf' => $rootFolderId !== '' ? $rootFolderId : null,
                ':tf' => $targetFolderId,
                ':cred' => $credentialEncrypted,
                ':ub' => (string) $user['id'],
                ':id' => $existingId,
            ]);
        } else {
            $sql = "INSERT INTO {$cfgTbl}
                    (organization_id, branch_id, is_enabled, auth_mode, root_folder_id, target_folder_id, credential_encrypted, updated_by)
                    VALUES (:oid{$cast}, NULL, :en, :am, :rf, :tf, :cred, :ub{$cast})";
            $pdo->prepare($sql)->execute([
                ':oid' => $targetOrgId,
                ':en' => $isEnabled,
                ':am' => $authMode,
                ':rf' => $rootFolderId !== '' ? $rootFolderId : null,
                ':tf' => $targetFolderId !== '' ? $targetFolderId : null,
                ':cred' => $credentialEncrypted,
                ':ub' => (string) $user['id'],
            ]);
        }
    }

    if (function_exists('write_audit')) {
        write_audit($targetOrgId, $targetBranchId, (string) $user['id'], 'drive.config_saved', 'google_drive_configs', null, [], [
            'is_enabled' => $isEnabled === 1,
            'auth_mode'  => $authMode,
            'scope'      => $auth['scope'] ?? 'branch_scoped',
        ]);
    }

    return ['ok' => true, 'scope' => $auth['scope'] ?? 'branch_scoped'];
}

function cmms_drive_handle_sync_post(
    PDO $pdo,
    array $user,
    string $attachmentId,
    callable $uploader,
    array $roles = []
): array {
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $attachmentId)) {
        return ['ok' => false, 'status' => 'failed', 'error' => 'invalid_attachment_id'];
    }
    return cmms_drive_sync_attachment($pdo, $user, $attachmentId, $uploader, $roles);
}

function cmms_drive_fetch_print_attachments(PDO $pdo, string $workOrderId): array
{
    try {
        $attTbl = cmms_drive_tbl($pdo, 'work_order_attachments');
        $cast = cmms_drive_uuid_cast($pdo);
        $stmt = $pdo->prepare(
            "SELECT id, original_name, file_name, drive_sync_status, drive_file_id, drive_synced_at
             FROM {$attTbl}
             WHERE work_order_id = :wid{$cast}
             ORDER BY created_at ASC, id ASC"
        );
        $stmt->execute([':wid' => $workOrderId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        return [];
    }
}

function cmms_drive_resolve_local_file_path(array $attachment): string
{
    $candidates = [
        (string) ($attachment['file_path'] ?? ''),
        (string) ($attachment['url'] ?? ''),
        (string) ($attachment['storage_path'] ?? ''),
    ];

    $publicRoot = realpath(__DIR__ . '/..') ?: dirname(__DIR__);

    foreach ($candidates as $raw) {
        $raw = trim($raw);
        if ($raw === '') {
            continue;
        }
        if (is_file($raw) && is_readable($raw)) {
            return $raw;
        }
        $rel = ltrim(str_replace('\\', '/', $raw), '/');
        if (str_starts_with($rel, 'public/')) {
            $rel = substr($rel, 7);
        }
        $joined = $publicRoot . '/' . $rel;
        if (is_file($joined) && is_readable($joined)) {
            return $joined;
        }
    }

    return '';
}

function cmms_drive_resolve_access_token(array $cfg): string
{
    return cmms_drive_obtain_access_token($cfg);
}
function cmms_drive_base64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function cmms_drive_parse_credential_payload(array $cfg): array
{
    $payload = [];
    foreach (['client_id', 'client_secret', 'refresh_token', 'access_token', 'token_uri', 'service_account_json'] as $k) {
        if (!empty($cfg[$k])) {
            $payload[$k] = $cfg[$k];
        }
    }

    $enc = trim((string) ($cfg['credential_encrypted'] ?? ''));
    if ($enc !== '') {
        $decoded = json_decode($enc, true);
        if (is_array($decoded)) {
            $payload = array_merge($payload, $decoded);
        } else {
            $key = (string) (getenv('CMMS_DRIVE_ENC_KEY') ?: getenv('APP_KEY') ?: '');
            if ($key !== '' && function_exists('openssl_decrypt')) {
                $raw = base64_decode($enc, true);
                if ($raw !== false && strlen($raw) > 16) {
                    $iv = substr($raw, 0, 16);
                    $cipher = substr($raw, 16);
                    $plain = @openssl_decrypt($cipher, 'AES-256-CBC', hash('sha256', $key, true), OPENSSL_RAW_DATA, $iv);
                    if (is_string($plain) && $plain !== '') {
                        $pJson = json_decode($plain, true);
                        if (is_array($pJson)) {
                            $payload = array_merge($payload, $pJson);
                        } elseif (str_starts_with(trim($plain), 'ya29.')) {
                            $payload['access_token'] = trim($plain);
                        }
                    }
                }
            }
        }
    }

    if (empty($payload['client_id']) && getenv('GOOGLE_CLIENT_ID')) {
        $payload['client_id'] = (string) getenv('GOOGLE_CLIENT_ID');
    }
    if (empty($payload['client_secret']) && getenv('GOOGLE_CLIENT_SECRET')) {
        $payload['client_secret'] = (string) getenv('GOOGLE_CLIENT_SECRET');
    }
    if (empty($payload['refresh_token']) && getenv('GOOGLE_DRIVE_REFRESH_TOKEN')) {
        $payload['refresh_token'] = (string) getenv('GOOGLE_DRIVE_REFRESH_TOKEN');
    }
    if (empty($payload['access_token']) && getenv('GOOGLE_DRIVE_ACCESS_TOKEN')) {
        $payload['access_token'] = (string) getenv('GOOGLE_DRIVE_ACCESS_TOKEN');
    }

    return $payload;
}

function cmms_drive_obtain_access_token(array $cfg): string
{
    $payload = cmms_drive_parse_credential_payload($cfg);

    $refreshToken = trim((string) ($payload['refresh_token'] ?? ''));
    $clientId     = trim((string) ($payload['client_id'] ?? ''));
    $clientSecret = trim((string) ($payload['client_secret'] ?? ''));
    $tokenUri     = trim((string) ($payload['token_uri'] ?? 'https://oauth2.googleapis.com/token'));
    if ($tokenUri === '') {
        $tokenUri = 'https://oauth2.googleapis.com/token';
    }

    if ($refreshToken !== '' && $clientId !== '') {
        $cacheFile = sys_get_temp_dir() . '/cmms_gdrv_tok_' . md5($clientId . '|' . $refreshToken) . '.json';
        if (is_file($cacheFile)) {
            $cached = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['access_token']) && ((int) ($cached['expires_at'] ?? 0)) > time() + 60) {
                return (string) $cached['access_token'];
            }
        }

        $postFields = [
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id'     => $clientId,
        ];
        if ($clientSecret !== '') {
            $postFields['client_secret'] = $clientSecret;
        }

        $ch = curl_init($tokenUri);
        if ($ch === false) {
            throw new RuntimeException('oauth_curl_init_failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($postFields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $resp = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $resp === false) {
            throw new RuntimeException('oauth_refresh_curl_error: ' . ($err !== '' ? $err : ('errno_' . $errno)));
        }
        $data = json_decode((string) $resp, true);
        if ($code < 200 || $code >= 300 || !is_array($data) || empty($data['access_token'])) {
            $msg = is_array($data) && isset($data['error_description'])
                ? (string) $data['error_description']
                : substr(trim((string) $resp), 0, 200);
            throw new RuntimeException("oauth_refresh_http_{$code}: {$msg}");
        }

        $accessToken = (string) $data['access_token'];
        $expiresIn = max(60, (int) ($data['expires_in'] ?? 3600));
        @file_put_contents($cacheFile, json_encode([
            'access_token' => $accessToken,
            'expires_at'   => time() + $expiresIn,
        ]), LOCK_EX);

        return $accessToken;
    }

    $sa = $payload;
    if (!empty($payload['service_account_json']) && is_string($payload['service_account_json'])) {
        $saDec = json_decode($payload['service_account_json'], true);
        if (is_array($saDec)) {
            $sa = array_merge($sa, $saDec);
        }
    }

    $clientEmail = trim((string) ($sa['client_email'] ?? ''));
    $privateKey  = (string) ($sa['private_key'] ?? '');
    if ($clientEmail !== '' && $privateKey !== '' && function_exists('openssl_sign')) {
        $now = time();
        $header = cmms_drive_base64url_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']) ?: '{}');
        $claim  = cmms_drive_base64url_encode(json_encode([
            'iss'   => $clientEmail,
            'scope' => 'https://www.googleapis.com/auth/drive.file',
            'aud'   => $tokenUri,
            'iat'   => $now,
            'exp'   => $now + 3600,
        ]) ?: '{}');
        $signingInput = $header . '.' . $claim;
        $sig = '';
        if (!@openssl_sign($signingInput, $sig, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('service_account_jwt_sign_failed');
        }
        $jwt = $signingInput . '.' . cmms_drive_base64url_encode($sig);

        $ch = curl_init($tokenUri);
        if ($ch === false) {
            throw new RuntimeException('jwt_curl_init_failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $resp = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $resp === false) {
            throw new RuntimeException('jwt_token_curl_error: ' . ($err !== '' ? $err : ('errno_' . $errno)));
        }
        $data = json_decode((string) $resp, true);
        if ($code < 200 || $code >= 300 || !is_array($data) || empty($data['access_token'])) {
            throw new RuntimeException("jwt_token_http_{$code}");
        }
        return (string) $data['access_token'];
    }

    $directToken = trim((string) ($payload['access_token'] ?? ''));
    if ($directToken !== '') {
        return $directToken;
    }

    throw new RuntimeException('missing_google_drive_access_token');
}

function cmms_drive_upload_attachment_real(array $attachment, string $folderId, array $cfg = []): array
{
    $accessToken = cmms_drive_resolve_access_token($cfg);
    if ($accessToken === '') {
        throw new RuntimeException('missing_google_drive_access_token');
    }

    $localPath = cmms_drive_resolve_local_file_path($attachment);
    if ($localPath === '') {
        throw new RuntimeException('attachment_local_file_not_found');
    }

    $bytes = file_get_contents($localPath);
    if ($bytes === false) {
        throw new RuntimeException('failed_to_read_attachment_file');
    }

    $fileName = trim((string) ($attachment['original_name'] ?? $attachment['stored_name'] ?? basename($localPath)));
    if ($fileName === '') {
        $fileName = basename($localPath);
    }

    $mimeType = trim((string) ($attachment['mime_type'] ?? ''));
    if ($mimeType === '' && function_exists('mime_content_type')) {
        $m = @mime_content_type($localPath);
        if (is_string($m) && $m !== '') {
            $mimeType = $m;
        }
    }
    if ($mimeType === '') {
        $mimeType = 'application/octet-stream';
    }

    $metadata = ['name' => $fileName];
    $cleanFolderId = trim($folderId);
    if ($cleanFolderId !== '') {
        $metadata['parents'] = [$cleanFolderId];
    }

    $metaJson = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($metaJson === false) {
        throw new RuntimeException('failed_to_encode_drive_metadata');
    }

    $boundary = 'cmms_drive_boundary_' . bin2hex(random_bytes(12));
    $body = "--{$boundary}\r\n"
        . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
        . $metaJson . "\r\n"
        . "--{$boundary}\r\n"
        . "Content-Type: {$mimeType}\r\n\r\n"
        . $bytes . "\r\n"
        . "--{$boundary}--\r\n";

    $ch = curl_init('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,name,parents');
    if ($ch === false) {
        throw new RuntimeException('curl_init_failed');
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: multipart/related; boundary=' . $boundary,
            'Content-Length: ' . strlen($body),
        ],
    ]);

    $resp = curl_exec($ch);
    $errno = curl_errno($ch);
    $errStr = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0 || $resp === false) {
        throw new RuntimeException('google_drive_curl_error: ' . ($errStr !== '' ? $errStr : ('errno_' . $errno)));
    }

    $json = json_decode((string) $resp, true);
    if ($code < 200 || $code >= 300 || !is_array($json) || empty($json['id'])) {
        $msg = is_array($json) && isset($json['error']['message'])
            ? (string) $json['error']['message']
            : substr(trim((string) $resp), 0, 240);
        throw new RuntimeException("google_drive_api_http_{$code}: {$msg}");
    }

    return [
        'file_id' => (string) $json['id'],
        'folder_id' => $cleanFolderId,
    ];
}
