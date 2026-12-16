<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

require_login();

if (!can('org.manage') && !can('identity.manage')) {
    http_response_code(403);
    exit('Forbidden: คุณไม่มีสิทธิ์เข้าถึงหน้าจัดการสาขาและผู้ใช้งาน');
}

$user = current_user();
$sessionOrgId = trim((string) ($user['organization_id'] ?? ''));
$isCurrentPlatformAdmin = !empty($user['is_platform_admin']);
$orgId = $sessionOrgId;

if ($isCurrentPlatformAdmin) {
    $reqOrg = trim((string) ($_POST['target_org_id'] ?? $_GET['org_id'] ?? ''));
    if ($reqOrg !== '' && preg_match('/^[0-9a-fA-F-]{36}$/', $reqOrg)) {
        try {
            $chkOrg = db()->prepare('SELECT id FROM organizations WHERE id = :id LIMIT 1');
            $chkOrg->execute([':id' => $reqOrg]);
            $foundOrg = $chkOrg->fetchColumn();
            if (is_string($foundOrg) && $foundOrg !== '') {
                $orgId = $foundOrg;
            }
        } catch (Throwable $e) {
            // ????? $sessionOrgId ???????????????????
        }
    }
}

$flash = null;
if (!empty($_SESSION['org_users_flash']) && is_array($_SESSION['org_users_flash'])) {
    $flash = $_SESSION['org_users_flash'];
    unset($_SESSION['org_users_flash']);
}

function redirect_org_users(string $type, string $msg): never
{
    $_SESSION['org_users_flash'] = ['type' => $type, 'msg' => $msg];
    $qs = cmms_org_users_filter_query();
    header('Location: /org_users.php' . ($qs !== '' ? '?' . $qs : ''), true, 303);
    exit;
}

function cmms_org_users_filter_query(array $overrides = []): string
{
    global $isCurrentPlatformAdmin, $orgId;
    $keys = ['q', 'role', 'status', 'line'];
    $params = [];
    if (!empty($isCurrentPlatformAdmin) && is_string($orgId) && $orgId !== '') {
        $params['org_id'] = $orgId;
    }
    foreach ($keys as $k) {
        $val = array_key_exists($k, $overrides) ? (string)$overrides[$k] : (string)($_GET[$k] ?? '');
        $val = trim($val);
        if ($val !== '') {
            $params[$k] = $val;
        }
    }
    return http_build_query($params);
}

$roleFriendlyLabels = [
    'system_admin'       => 'ผู้ดูแลระบบ (ทำได้ทุกอย่าง)',
    'central_maint_mgr'  => 'ผู้จัดการซ่อมบำรุงส่วนกลาง (ดูแลทุกสาขา/อนุมัติงาน)',
    'branch_manager'     => 'ผู้จัดการสาขา (ดูแลงานและอนุมัติในสาขา)',
    'it_technician'      => 'ทีมช่าง IT / ระบบ POS',
    'general_technician' => 'ทีมช่างอาคาร / เครื่องจักร',
    'fleet_technician'   => 'ทีมช่างยานพาหนะ / รถขนส่ง',
    'fleet_dispatcher'   => 'ผู้ดูแลคิวรถ / ยานพาหนะ',
    'requester'          => 'พนักงานทั่วไป (แจ้งซ่อมและติดตามงาน)',
    'executive_auditor'  => 'ผู้บริหาร (ดูรายงานสรุปและ KPI)',
];

$pdo = db();

$branchesStmt = $pdo->prepare(
    'SELECT id, code, name, address, is_active
     FROM branches
     WHERE organization_id = :org_id AND deleted_at IS NULL
     ORDER BY code ASC'
);
$branchesStmt->execute(['org_id' => $orgId]);
$branchList = $branchesStmt->fetchAll();

$validBranchIds = [];
foreach ($branchList as $br) {
    $validBranchIds[(string) $br['id']] = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_branch') {
            if (!can('org.manage')) {
                throw new RuntimeException('ไม่มีสิทธิ์สร้างสาขา');
            }
            $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
            $name = trim((string) ($_POST['name'] ?? ''));
            $address = trim((string) ($_POST['address'] ?? ''));

            if ($code === '' || $name === '') {
                throw new InvalidArgumentException('กรุณากรอกรหัสสาขาและชื่อสาขา');
            }

            $stmt = $pdo->prepare(
                "INSERT INTO branches (organization_id, code, name, address, timezone, is_active)
                 VALUES (:org_id, :code, :name, :address, 'Asia/Bangkok', TRUE)
                 RETURNING id"
            );
            $stmt->execute([
                'org_id'  => $orgId,
                'code'    => $code,
                'name'    => $name,
                'address' => $address !== '' ? $address : null,
            ]);
            $newBranchId = (string) $stmt->fetchColumn();

            write_audit($orgId, $newBranchId, (string) $user['id'], 'branch.created', 'branches', $newBranchId, [], [
                'code' => $code,
                'name' => $name,
            ]);

            redirect_org_users('success', "เพิ่มสาขา {$code} - {$name} เรียบร้อยแล้ว");
        } elseif ($action === 'create_user') {
            if (!can('identity.manage')) {
                throw new RuntimeException('ไม่มีสิทธิ์สร้างผู้ใช้งาน');
            }

            $fullName = trim((string) ($_POST['full_name'] ?? ''));
            $empCode = strtoupper(trim((string) ($_POST['employee_code'] ?? '')));
            $username = strtolower(trim((string) ($_POST['username'] ?? '')));
            $password = (string) ($_POST['password'] ?? '');
            $roleId = trim((string) ($_POST['role_id'] ?? ''));
            $scopeMode = (string) ($_POST['scope_mode'] ?? 'branch');
            $branchId = trim((string) ($_POST['branch_id'] ?? ''));
            $lineUserId = trim((string) ($_POST['line_user_id'] ?? ''));

            if ($empCode === '') {
                $empCode = 'EMP-' . strtoupper(bin2hex(random_bytes(2)));
            }

            if ($fullName === '' || $username === '' || strlen($password) < 6 || $roleId === '') {
                throw new InvalidArgumentException('กรุณากรอกชื่อ-นามสกุล, Username, บทบาท และรหัสผ่านอย่างน้อย 6 ตัวอักษร');
            }
            if (!preg_match('/^[a-z0-9._-]{3,50}$/', $username)) {
                throw new InvalidArgumentException('Username ใช้ได้เฉพาะ a-z, 0-9, ., _, - ความยาว 3-50 ตัวอักษร');
            }
            if ($scopeMode === 'branch' && ($branchId === '' || !isset($validBranchIds[$branchId]))) {
                throw new InvalidArgumentException('กรุณาเลือกสาขาที่ถูกต้องสำหรับผู้ใช้งานประจำสาขา');
            }
            if ($branchId !== '' && !isset($validBranchIds[$branchId])) {
                throw new InvalidArgumentException('สาขาที่เลือกไม่อยู่ในองค์กรนี้');
            }

            $roleCheck = $pdo->prepare('SELECT id FROM roles WHERE id = :rid AND organization_id = :org_id LIMIT 1');
            $roleCheck->execute(['rid' => $roleId, 'org_id' => $orgId]);
            if (!$roleCheck->fetchColumn()) {
                throw new InvalidArgumentException('บทบาทที่เลือกไม่ถูกต้อง');
            }

            $pdo->beginTransaction();

            $empStmt = $pdo->prepare(
                'INSERT INTO employees (organization_id, branch_id, employee_code, full_name, is_active)
                 VALUES (:org_id, :branch_id, :code, :full_name, TRUE)
                 RETURNING id'
            );
            $empStmt->execute([
                'org_id'    => $orgId,
                'branch_id' => $branchId !== '' ? $branchId : null,
                'code'      => $empCode,
                'full_name' => $fullName,
            ]);
            $empId = (string) $empStmt->fetchColumn();

            $hash = password_hash($password, PASSWORD_BCRYPT);
            $userStmt = $pdo->prepare(
                "INSERT INTO users (organization_id, employee_id, username, password_hash, line_user_id, status)
                 VALUES (:org_id, :emp_id, :username, :hash, :luid, 'active')
                 RETURNING id"
            );
            $userStmt->execute([
                'org_id'   => $orgId,
                'emp_id'   => $empId,
                'username' => $username,
                'hash'     => $hash,
                'luid'     => $lineUserId !== '' ? $lineUserId : null,
            ]);
            $newUserId = (string) $userStmt->fetchColumn();

            $pdo->prepare(
                'INSERT INTO user_roles (user_id, role_id, assigned_by)
                 VALUES (:uid, :rid, :by_id)'
            )->execute([
                'uid'   => $newUserId,
                'rid'   => $roleId,
                'by_id' => $user['id'],
            ]);

            if ($scopeMode === 'all') {
                $pdo->prepare(
                    "INSERT INTO user_branch_scopes (user_id, organization_id, scope_type)
                     VALUES (:uid, :org_id, 'all')"
                )->execute([
                    'uid'    => $newUserId,
                    'org_id' => $orgId,
                ]);
            } else {
                $pdo->prepare(
                    "INSERT INTO user_branch_scopes (user_id, organization_id, branch_id, scope_type)
                     VALUES (:uid, :org_id, :bid, 'branch')"
                )->execute([
                    'uid'    => $newUserId,
                    'org_id' => $orgId,
                    'bid'    => $branchId,
                ]);
            }

            $pdo->commit();

            write_audit($orgId, $branchId !== '' ? $branchId : null, (string) $user['id'], 'user.created', 'users', $newUserId, [], [
                'username'   => $username,
                'full_name'  => $fullName,
                'scope_mode' => $scopeMode,
            ]);

            /* ORG_USER_CREATE_LINE_NOTIFY_START */
try {
    $lineNotifyFile = __DIR__ . '/includes/line_notify.php';
    if (is_file($lineNotifyFile)) {
        require_once $lineNotifyFile;
    }
    if (function_exists('notify_admins_new_line_registration')) {
        $branchLabelNotify = ($scopeMode === 'all')
            ? 'ทุกสาขา'
            : ($branchId !== '' ? $branchId : 'ยังไม่ผูกสาขา');
        $empCodeNotify = $empCode !== '' ? $empCode : '-';
        notify_admins_new_line_registration(
            (string)$orgId,
            $branchId !== '' ? (string)$branchId : null,
            (string)$fullName,
            (string)$empCodeNotify,
            (string)$branchLabelNotify,
            ''
        );
    }
} catch (Throwable $notifyErr) {
    error_log('org_users new user LINE notify skipped: ' . $notifyErr->getMessage());
}
$msgCreated = "เพิ่มผู้ใช้งาน {$fullName} ({$username}) เรียบร้อยแล้ว";
if ($scopeMode !== 'all' && $branchId === '') {
    $msgCreated .= " — คำเตือน: ยังไม่ได้ผูกสาขา กรุณาเลือกสาขาให้ผู้ใช้นี้ก่อนใช้งานตามสาขา";
}
redirect_org_users('success', $msgCreated);
/* ORG_USER_CREATE_LINE_NOTIFY_END */
        } elseif ($action === 'update_user') {
            if (!can('identity.manage')) {
                throw new RuntimeException('ไม่มีสิทธิ์แก้ไขข้อมูลผู้ใช้งาน');
            }

            $targetUserId = trim((string) ($_POST['target_user_id'] ?? ''));
            $fullName = trim((string) ($_POST['full_name'] ?? ''));
            $empCode = strtoupper(trim((string) ($_POST['employee_code'] ?? '')));
            $username = strtolower(trim((string) ($_POST['username'] ?? '')));
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $roleId = trim((string) ($_POST['role_id'] ?? ''));
            $scopeMode = (string) ($_POST['scope_mode'] ?? 'branch');
            $branchId = trim((string) ($_POST['branch_id'] ?? ''));
            $lineUserId = trim((string) ($_POST['line_user_id'] ?? ''));

            if ($targetUserId === '' || $fullName === '' || $username === '' || $roleId === '') {
                throw new InvalidArgumentException('กรุณากรอกชื่อ-นามสกุล, Username และหน้าที่งานให้ครบถ้วน');
            }
            if (!preg_match('/^[a-z0-9._-]{3,50}$/', $username)) {
                throw new InvalidArgumentException('Username ใช้ได้เฉพาะ a-z, 0-9, ., _, - ความยาว 3-50 ตัวอักษร');
            }
            if ($newPassword !== '' && strlen($newPassword) < 6) {
                throw new InvalidArgumentException('รหัสผ่านใหม่ต้องมีอย่างน้อย 6 ตัวอักษร');
            }
            if ($scopeMode === 'branch' && ($branchId === '' || !isset($validBranchIds[$branchId]))) {
                throw new InvalidArgumentException('กรุณาเลือกสาขาที่ถูกต้องสำหรับผู้ใช้งานประจำสาขา');
            }
            if ($branchId !== '' && !isset($validBranchIds[$branchId])) {
                throw new InvalidArgumentException('สาขาที่เลือกไม่อยู่ในองค์กรนี้');
            }

            $curStmt = $pdo->prepare(
                'SELECT id, employee_id, username FROM users WHERE id = :id AND organization_id = :org_id AND deleted_at IS NULL LIMIT 1'
            );
            $curStmt->execute(['id' => $targetUserId, 'org_id' => $orgId]);
            $existing = $curStmt->fetch();
            if (!$existing) {
                throw new RuntimeException('ไม่พบข้อมูลผู้ใช้งานที่ต้องการแก้ไข');
            }

            $dupUser = $pdo->prepare('SELECT id FROM users WHERE username = :u AND id <> :id AND deleted_at IS NULL LIMIT 1');
            $dupUser->execute(['u' => $username, 'id' => $targetUserId]);
            if ($dupUser->fetch()) {
                throw new InvalidArgumentException("Username '{$username}' มีผู้ใช้งานอื่นใช้แล้ว");
            }

            if ($lineUserId !== '') {
                $dupLine = $pdo->prepare('SELECT id FROM users WHERE line_user_id = :l AND id <> :id AND deleted_at IS NULL LIMIT 1');
                $dupLine->execute(['l' => $lineUserId, 'id' => $targetUserId]);
                if ($dupLine->fetch()) {
                    throw new InvalidArgumentException('LINE User ID นี้ถูกผูกกับบัญชีอื่นอยู่แล้ว');
                }
            }

            $pdo->beginTransaction();

            $empBranchId = $scopeMode === 'branch' ? $branchId : ($branchId !== '' ? $branchId : null);
            if (!empty($existing['employee_id'])) {
                $pdo->prepare(
                    "UPDATE employees
                     SET full_name = :full_name,
                         employee_code = COALESCE(NULLIF(:code, ''), employee_code),
                         branch_id = :branch_id,
                         updated_at = NOW()
                     WHERE id = :emp_id"
                )->execute([
                    'full_name' => $fullName,
                    'code'      => $empCode,
                    'branch_id' => $empBranchId,
                    'emp_id'    => $existing['employee_id'],
                ]);
            } else {
                $genCode = $empCode !== '' ? $empCode : ('EMP-' . strtoupper(bin2hex(random_bytes(2))));
                $insEmp = $pdo->prepare(
                    'INSERT INTO employees (organization_id, branch_id, employee_code, full_name, is_active)
                     VALUES (:org_id, :branch_id, :code, :full_name, TRUE)
                     RETURNING id'
                );
                $insEmp->execute([
                    'org_id'    => $orgId,
                    'branch_id' => $empBranchId,
                    'code'      => $genCode,
                    'full_name' => $fullName,
                ]);
                $newEmpId = (string) $insEmp->fetchColumn();
                $pdo->prepare('UPDATE users SET employee_id = :emp_id WHERE id = :uid')
                    ->execute(['emp_id' => $newEmpId, 'uid' => $targetUserId]);
            }

            if ($newPassword !== '') {
                $pdo->prepare(
                    'UPDATE users
                     SET username = :username,
                         password_hash = :hash,
                         line_user_id = :luid,
                         updated_at = NOW()
                     WHERE id = :uid'
                )->execute([
                    'username' => $username,
                    'hash'     => password_hash($newPassword, PASSWORD_BCRYPT),
                    'luid'     => $lineUserId !== '' ? $lineUserId : null,
                    'uid'      => $targetUserId,
                ]);
            } else {
                $pdo->prepare(
                    'UPDATE users
                     SET username = :username,
                         line_user_id = :luid,
                         updated_at = NOW()
                     WHERE id = :uid'
                )->execute([
                    'username' => $username,
                    'luid'     => $lineUserId !== '' ? $lineUserId : null,
                    'uid'      => $targetUserId,
                ]);
            }

            $pdo->prepare('DELETE FROM user_roles WHERE user_id = :uid')->execute(['uid' => $targetUserId]);
            $pdo->prepare('INSERT INTO user_roles (user_id, role_id, assigned_by) VALUES (:uid, :rid, :by_id)')
                ->execute([
                    'uid'   => $targetUserId,
                    'rid'   => $roleId,
                    'by_id' => $user['id'],
                ]);

            $targetUserId = trim((string) ($targetUserId ?? $_POST['target_user_id'] ?? $_POST['user_id'] ?? ''));
            $scopeMode    = (string) ($scopeMode ?? $_POST['scope_mode'] ?? 'branch');
            $branchId     = trim((string) ($branchId ?? $_POST['branch_id'] ?? ''));
            $pdo->prepare('DELETE FROM user_branch_scopes WHERE user_id = :uid')->execute(['uid' => $targetUserId]);
            if ($scopeMode === 'all') {
                $pdo->prepare(
                    "INSERT INTO user_branch_scopes (user_id, organization_id, scope_type)
                     VALUES (:uid, :org_id, 'all')"
                )->execute([
                    'uid'    => $targetUserId,
                    'org_id' => $orgId,
                ]);
            } else {
                $pdo->prepare(
                    "INSERT INTO user_branch_scopes (user_id, organization_id, branch_id, scope_type)
                     VALUES (:uid, :org_id, :bid, 'branch')"
                )->execute([
                    'uid'    => $targetUserId,
                    'org_id' => $orgId,
                    'bid'    => $branchId,
                ]);
            }

            $pdo->commit();

            if ($targetUserId === (string) $user['id']) {
                $_SESSION['cmms_user']['username'] = $username;
                $_SESSION['cmms_user']['full_name'] = $fullName;
                $acl = refresh_user_acl($targetUserId);
                $_SESSION['cmms_user']['permissions'] = $acl['permissions'];
                $_SESSION['cmms_user']['has_all_branches'] = $acl['has_all_branches'];
                $_SESSION['cmms_user']['branch_ids'] = $acl['branch_ids'];
            }

            write_audit($orgId, $scopeMode === 'branch' ? $branchId : null, (string) $user['id'], 'user.updated', 'users', $targetUserId, [], [
                'username'         => $username,
                'full_name'        => $fullName,
                'scope_mode'       => $scopeMode,
                'password_changed' => $newPassword !== '',
            ]);

            redirect_org_users('success', "บันทึกการแก้ไขข้อมูลของ {$fullName} ({$username}) เรียบร้อยแล้ว");
        }

        elseif ($action === 'toggle_user_line_notify') {
    if (!can('identity.manage')) {
        throw new RuntimeException('ไม่มีสิทธิ์จัดการการแจ้งเตือนผู้ใช้งาน');
    }
    $targetUserId = trim((string) ($_POST['target_user_id'] ?? ''));
    if ($targetUserId === '') {
        throw new InvalidArgumentException('ไม่พบผู้ใช้งานเป้าหมาย');
    }
    $notifyCol = cmms_resolve_user_line_notify_col($pdo);
    if ($notifyCol === null) {
        throw new RuntimeException('ยังไม่มีคอลัมน์เปิด/ปิดการแจ้งเตือนรายบุคคลในตาราง users');
    }
    $uStmt = $pdo->prepare("SELECT id, username, line_user_id, {$notifyCol} AS notify_val FROM users WHERE id = :id AND organization_id = :org_id AND deleted_at IS NULL LIMIT 1");
    $uStmt->execute(['id' => $targetUserId, 'org_id' => $orgId]);
    $uTarget = $uStmt->fetch();
    if (!$uTarget) {
        throw new RuntimeException('ไม่พบบัญชีผู้ใช้งาน');
    }
    if (empty($uTarget['line_user_id'])) {
        throw new RuntimeException('ผู้ใช้งานนี้ยังไม่ได้ผูกบัญชี LINE');
    }
    $currEnabled = cmms_user_line_notify_is_enabled(['line_notify_enabled' => $uTarget['notify_val']]);
    $nextEnabled = !$currEnabled;
    $updNotify = $pdo->prepare("UPDATE users SET {$notifyCol} = :en, updated_at = NOW() WHERE id = :id");
    $updNotify->bindValue(':en', $nextEnabled, PDO::PARAM_BOOL);
    $updNotify->bindValue(':id', $targetUserId);
    $updNotify->execute();
    $stateLabel = $nextEnabled ? 'เปิดรับแจ้งเตือน LINE' : 'ปิดรับแจ้งเตือน LINE';
    redirect_org_users('success', "{$stateLabel} ของ {$uTarget['username']} แล้ว");
} elseif ($action === 'toggle_user_status') {
            if (!can('identity.manage')) {
                throw new RuntimeException('ไม่มีสิทธิ์เปลี่ยนสถานะผู้ใช้งาน');
            }
            $targetUserId = trim((string) ($_POST['target_user_id'] ?? ''));
            if ($targetUserId === '' || $targetUserId === (string) $user['id']) {
                throw new InvalidArgumentException('ไม่สามารถระงับบัญชีของตัวเองได้');
            }

            $curStmt = $pdo->prepare('SELECT username, status FROM users WHERE id = :id AND organization_id = :org_id AND deleted_at IS NULL');
            $curStmt->execute(['id' => $targetUserId, 'org_id' => $orgId]);
            $target = $curStmt->fetch();
            if (!$target) {
                throw new RuntimeException('ไม่พบบัญชีผู้ใช้งาน');
            }

            $nextStatus = $target['status'] === 'active' ? 'inactive' : 'active';
            $pdo->prepare('UPDATE users SET status = :st, updated_at = NOW() WHERE id = :id')
                ->execute(['st' => $nextStatus, 'id' => $targetUserId]);

            write_audit($orgId, null, (string) $user['id'], 'user.status_toggled', 'users', $targetUserId, [
                'status' => $target['status'],
            ], [
                'status'   => $nextStatus,
                'username' => $target['username'],
            ]);

            redirect_org_users('success', "อัปเดตสถานะของ {$target['username']} เป็น {$nextStatus} แล้ว");
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        redirect_org_users('danger', $e->getMessage());
    }
}

$roles = $pdo->prepare(
    'SELECT id, code, name
     FROM roles
     WHERE organization_id = :org_id
     ORDER BY name ASC'
);
$roles->execute(['org_id' => $orgId]);
$roleList = $roles->fetchAll();

$filterQ      = trim((string)($_GET['q'] ?? ''));
$filterRole   = trim((string)($_GET['role'] ?? ''));
$filterStatus = trim((string)($_GET['status'] ?? ''));
$filterLine   = trim((string)($_GET['line'] ?? ''));

$validRoleCodes = [];
foreach ($roleList as $rItem) {
    if (!empty($rItem['code'])) {
        $validRoleCodes[(string)$rItem['code']] = true;
    }
}
if ($filterRole !== '' && !isset($validRoleCodes[$filterRole])) {
    $filterRole = '';
}
if (!in_array($filterStatus, ['active', 'inactive'], true)) {
    $filterStatus = '';
}
if (!in_array($filterLine, ['linked', 'unlinked'], true)) {
    $filterLine = '';
}

$whereParts = ['u.organization_id = :org_id', 'u.deleted_at IS NULL'];
$queryParams = ['org_id' => $orgId];

if ($filterQ !== '') {
    $escapedQ = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filterQ);
    $whereParts[] = "(u.username ILIKE :q OR COALESCE(e.full_name, '') ILIKE :q OR COALESCE(e.employee_code, '') ILIKE :q OR COALESCE(u.line_user_id, '') ILIKE :q)";
    $queryParams['q'] = '%' . $escapedQ . '%';
}
if ($filterRole !== '') {
    $whereParts[] = "EXISTS (
        SELECT 1 FROM user_roles urf
        JOIN roles rf ON rf.id = urf.role_id
        WHERE urf.user_id = u.id AND rf.code = :role_code
    )";
    $queryParams['role_code'] = $filterRole;
}
if ($filterStatus !== '') {
    $whereParts[] = "u.status = :user_status";
    $queryParams['user_status'] = $filterStatus;
}
if ($filterLine === 'linked') {
    $whereParts[] = "COALESCE(TRIM(u.line_user_id), '') <> ''";
} elseif ($filterLine === 'unlinked') {
    $whereParts[] = "COALESCE(TRIM(u.line_user_id), '') = ''";
}

$whereSql = implode(' AND ', $whereParts);

$filterQ      = trim((string)($_GET['q'] ?? ''));
$filterRole   = trim((string)($_GET['role'] ?? ''));
$filterStatus = trim((string)($_GET['status'] ?? ''));
$filterLine   = trim((string)($_GET['line'] ?? ''));

$validRoleCodes = [];
foreach ($roleList as $rItem) {
    if (!empty($rItem['code'])) {
        $validRoleCodes[(string)$rItem['code']] = true;
    }
}
if ($filterRole !== '' && !isset($validRoleCodes[$filterRole])) {
    $filterRole = '';
}
if (!in_array($filterStatus, ['active', 'inactive'], true)) {
    $filterStatus = '';
}
if (!in_array($filterLine, ['linked', 'unlinked'], true)) {
    $filterLine = '';
}

$whereParts = ['u.organization_id = :org_id', 'u.deleted_at IS NULL'];
$queryParams = ['org_id' => $orgId];

if ($filterQ !== '') {
    $escapedQ = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filterQ);
    $whereParts[] = "(u.username ILIKE :q OR COALESCE(e.full_name, '') ILIKE :q OR COALESCE(e.employee_code, '') ILIKE :q OR COALESCE(u.line_user_id, '') ILIKE :q)";
    $queryParams['q'] = '%' . $escapedQ . '%';
}
if ($filterRole !== '') {
    $whereParts[] = "EXISTS (
        SELECT 1 FROM user_roles urf
        JOIN roles rf ON rf.id = urf.role_id
        WHERE urf.user_id = u.id AND rf.code = :role_code
    )";
    $queryParams['role_code'] = $filterRole;
}
if ($filterStatus !== '') {
    $whereParts[] = "u.status = :user_status";
    $queryParams['user_status'] = $filterStatus;
}
if ($filterLine === 'linked') {
    $whereParts[] = "COALESCE(TRIM(u.line_user_id), '') <> ''";
} elseif ($filterLine === 'unlinked') {
    $whereParts[] = "COALESCE(TRIM(u.line_user_id), '') = ''";
}

$whereSql = implode(' AND ', $whereParts);

$usersStmt = $pdo->prepare(
    "SELECT u.id, u.organization_id, u.username, u.status, u.line_user_id,
              COALESCE(u.is_platform_admin, FALSE) AS is_platform_admin,
            COALESCE(u.line_notify_enabled, TRUE) AS line_notify_enabled,
            e.employee_code, e.full_name, e.branch_id AS emp_branch_id,
            COALESCE(MAX(CASE WHEN ubs.scope_type = 'branch' THEN ubs.branch_id::text END), e.branch_id::text) AS primary_branch_id,
            CASE
                WHEN COALESCE(BOOL_OR(ubs.scope_type = 'all_branches'), FALSE) THEN 'all'
                WHEN COALESCE(BOOL_OR(ubs.scope_type = 'branch_group'), FALSE) THEN 'branch_group'
                ELSE 'branch'
            END AS scope_mode,
            COALESCE(STRING_AGG(DISTINCT r.code, ', ' ORDER BY r.code), '') AS role_codes_str,
            COALESCE(STRING_AGG(DISTINCT COALESCE(NULLIF(r.name, ''), r.name, r.code), ', ' ORDER BY COALESCE(NULLIF(r.name, ''), r.name, r.code)), '') AS roles_label,
            CASE
                WHEN COALESCE(BOOL_OR(ubs.scope_type = 'all_branches'), FALSE) THEN 'ทุกสาขา'
                WHEN COALESCE(BOOL_OR(ubs.scope_type = 'branch_group'), FALSE) THEN 'กลุ่มสาขา'
                WHEN e.branch_id IS NOT NULL THEN 'ตามสาขา'
                ELSE '-'
            END AS scope_label
     FROM users u
     LEFT JOIN employees e ON e.id = u.employee_id AND e.deleted_at IS NULL
     LEFT JOIN user_roles ur ON ur.user_id = u.id
     LEFT JOIN roles r ON r.id = ur.role_id
     LEFT JOIN user_branch_scopes ubs ON ubs.user_id = u.id AND ubs.organization_id = u.organization_id
     WHERE {$whereSql}
     GROUP BY u.id, u.organization_id, u.username, u.status, u.line_user_id, u.is_platform_admin, u.line_notify_enabled, u.created_at,
              e.employee_code, e.full_name, e.branch_id
     ORDER BY u.created_at DESC"
);
$usersStmt->execute($queryParams);
$userList = $usersStmt->fetchAll();
?>
<?php

function cmms_resolve_user_line_notify_col(PDO $pdo): ?string {
    static $col = false;
    if ($col !== false) {
        return $col;
    }
    foreach (['line_notify_enabled', 'notify_line_enabled', 'is_line_notify_enabled'] as $candidate) {
        $st = $pdo->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'users' AND column_name = :c LIMIT 1");
        $st->execute(['c' => $candidate]);
        if ($st->fetchColumn()) {
            $col = $candidate;
            return $col;
        }
    }
    $col = null;
    return null;
}

function cmms_user_line_notify_is_enabled(array $uRow): bool {
    foreach (['line_notify_enabled', 'notify_line_enabled', 'is_line_notify_enabled'] as $k) {
        if (array_key_exists($k, $uRow) && $uRow[$k] !== null && $uRow[$k] !== '') {
            if (is_bool($uRow[$k])) {
                return $uRow[$k];
            }
            $v = strtolower(trim((string) $uRow[$k]));
            return in_array($v, ['1', 't', 'true', 'yes', 'on'], true);
        }
    }
    return true;
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>จัดการสาขาและผู้ใช้งาน | Enterprise CMMS</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
  <style>
    body { overflow-x: hidden; }
    .card, .card-body { min-width: 0; }
  </style>
</head>
<body class="bg-light">
  <?php require __DIR__ . '/includes/nav.php'; ?>

  <main class="container-fluid px-3 px-md-4 pb-5">
<?php /* ORG_NOTIFICATIONS_LINK_START */ ?>
<?php
$notifUrl = '/org_notifications.php';
if (!empty($isCurrentPlatformAdmin) && is_string($orgId) && $orgId !== '') {
    $notifUrl .= '?org_id=' . rawurlencode($orgId);
}
?>
    <div class="d-flex justify-content-end mb-3 pt-2">
      <a href="<?= h($notifUrl) ?>" class="btn btn-sm btn-outline-success">
        <i class="fa-solid fa-bell me-1"></i> ??????????????????????????? LINE
      </a>
    </div>
<?php /* ORG_NOTIFICATIONS_LINK_END */ ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div>
        <h4 class="fw-bold mb-0"><i class="fa-solid fa-building-user me-2 text-primary"></i>จัดการสาขาและผู้ใช้งาน</h4>
        <div class="small text-muted">เพิ่มสาขา สร้างผู้ใช้งาน และแก้ไขข้อมูล/รหัสผ่าน/สิทธิ์สาขาได้ในหน้าเดียว</div>
      </div>
    </div>

    <?php if ($flash): ?>
      <div class="alert alert-<?= h((string) $flash['type']) ?> alert-dismissible fade show" role="alert">
        <div class="text-break"><?= h((string) $flash['msg']) ?></div>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <div class="row g-3 g-md-4 mb-4">
      <?php if (can('org.manage')): ?>
        <div class="col-12 col-lg-4">
          <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-bold py-3">
              <i class="fa-solid fa-store me-1 text-success"></i> 1. เพิ่มสาขาใหม่
            </div>
            <div class="card-body">
              <form method="post">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="create_branch">
                <div class="mb-3">
                  <label class="form-label fw-semibold">รหัสสาขา *</label>
                  <input type="text" name="code" class="form-control" placeholder="เช่น BR-KTL" required>
                </div>
                <div class="mb-3">
                  <label class="form-label fw-semibold">ชื่อสาขา *</label>
                  <input type="text" name="name" class="form-control" placeholder="เช่น สาขากันทรลักษณ์" required>
                </div>
                <div class="mb-3">
                  <label class="form-label fw-semibold">ที่อยู่ / หมายเหตุ (ไม่บังคับ)</label>
                  <input type="text" name="address" class="form-control" placeholder="ระบุสถานที่ตั้งสั้นๆ">
                </div>
                <button type="submit" class="btn btn-success w-100">
                  <i class="fa-solid fa-plus me-1"></i> บันทึกสาขา
                </button>
              </form>
            </div>
          </div>
        </div>
      <?php endif; ?>

      <?php if (can('identity.manage')): ?>
        <div class="col-12 col-lg-8">
          <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-bold py-3">
              <i class="fa-solid fa-user-plus me-1 text-primary"></i> 2. เพิ่มผู้ใช้งาน (กำหนดหน้าที่และสาขาในขั้นตอนเดียว)
            </div>
            <div class="card-body">
              <form method="post" class="row g-3" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="create_user">

                <div class="col-12 col-md-6">
                  <label class="form-label fw-semibold">ชื่อ-นามสกุล *</label>
                  <input type="text" name="full_name" class="form-control" placeholder="เช่น นายสมชาย ใจดี" required>
                </div>

                <div class="col-12 col-md-6">
                  <label class="form-label fw-semibold">หน้าที่ในระบบ (Role) *</label>
                  <select name="role_id" class="form-select" required>
                    <option value="">-- เลือกหน้าที่งาน --</option>
                    <?php foreach ($roleList as $r): ?>
                      <?php $label = $roleFriendlyLabels[$r['code']] ?? ($r['name'] . ' (' . $r['code'] . ')'); ?>
                      <option value="<?= h((string) $r['id']) ?>"><?= h($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div class="col-12 col-md-4">
                  <label class="form-label fw-semibold">Username เข้าเว็บ *</label>
                  <input type="text" name="username" class="form-control" placeholder="somchai" autocomplete="new-username" required>
                </div>

                <div class="col-12 col-md-4">
                  <label class="form-label fw-semibold">รหัสผ่าน (อย่างน้อย 6 ตัว) *</label>
                  <input type="password" name="password" class="form-control" minlength="6" autocomplete="new-password" required>
                </div>

                <div class="col-12 col-md-4">
                  <label class="form-label fw-semibold">รหัสพนักงาน (สร้างอัตโนมัติได้)</label>
                  <input type="text" name="employee_code" class="form-control" placeholder="เว้นว่าง = สุ่มอัตโนมัติ">
                </div>

                <div class="col-12 col-md-5">
                  <label class="form-label fw-semibold">ขอบเขตสาขาที่ดูแล *</label>
                  <select name="scope_mode" id="scopeMode" class="form-select" onchange="toggleBranchSelect()">
                    <option value="branch">ประจำสาขาเดียว (เห็นเฉพาะสาขานั้น)</option>
                    <option value="all">ดูแลทุกสาขา (ส่วนกลาง / ผู้บริหาร)</option>
                  </select>
                </div>

                <div class="col-12 col-md-4" id="branchSelectWrap">
                  <label class="form-label fw-semibold">เลือกสาขา *</label>
                  <select name="branch_id" class="form-select">
                    <option value="">-- เลือกสาขา --</option>
                    <?php foreach ($branchList as $b): ?>
                      <option value="<?= h((string) $b['id']) ?>"><?= h((string) $b['code']) ?> - <?= h((string) $b['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div class="col-12 col-md-3">
                  <label class="form-label fw-semibold">LINE User ID (ถ้ามี)</label>
                  <input type="text" name="line_user_id" class="form-control" placeholder="Uxxxxxxxx...">
                </div>

                <div class="col-12">
                  <button type="submit" class="btn btn-primary w-100 w-md-auto">
                    <i class="fa-solid fa-user-check me-1"></i> สร้างผู้ใช้งาน
                  </button>
                </div>
              </form>
            </div>
          </div>
        </div>
      <?php endif; ?>
    </div>

    <div class="row g-3 g-md-4">
      <div class="col-12 col-lg-4">
        <div class="card border-0 shadow-sm">
          <div class="card-header bg-white fw-bold py-3">สาขาทั้งหมด (<?= count($branchList) ?>)</div>
          <div class="list-group list-group-flush">
            <?php if (!$branchList): ?>
              <div class="list-group-item text-muted small py-3">ยังไม่มีสาขาในระบบ</div>
            <?php else: ?>
              <?php foreach ($branchList as $b): ?>
                <div class="list-group-item d-flex justify-content-between align-items-center gap-2">
                  <div class="min-w-0">
                    <div class="fw-bold text-break"><?= h((string) $b['code']) ?> · <?= h((string) $b['name']) ?></div>
                    <?php if (!empty($b['address'])): ?>
                      <div class="small text-muted text-break"><?= h((string) $b['address']) ?></div>
                    <?php endif; ?>
                  </div>
                  <span class="badge bg-<?= !empty($b['is_active']) ? 'success' : 'secondary' ?> flex-shrink-0">
                    <?= !empty($b['is_active']) ? 'ใช้งาน' : 'ปิด' ?>
                  </span>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="col-12 col-lg-8">
        <div class="card border-0 shadow-sm">
          <div class="card-header bg-white fw-bold py-3">ผู้ใช้งานทั้งหมด (<?= count($userList) ?>)</div>

          <!-- มุมมองมือถือ (การ์ดเรียงแนวตั้ง) -->
          <div class="p-3 border-bottom bg-light-subtle">
    <form method="get" action="/org_users.php" class="row g-2 align-items-end">
        <div class="col-12 col-md-4">
            <label class="form-label small mb-1">ค้นหา (ชื่อ / Username / รหัส / LINE ID)</label>
            <input type="text" name="q" value="<?= h($filterQ) ?>" class="form-control form-control-sm" placeholder="พิมพ์คำค้นหา...">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1">บทบาท</label>
            <select name="role" class="form-select form-select-sm">
                <option value="">ทั้งหมด</option>
                <?php foreach ($roleList as $rOpt): ?>
                    <?php $rCode = (string)($rOpt['code'] ?? ''); ?>
                    <?php if ($rCode === '') continue; ?>
                    <?php $rLabel = $roleFriendlyLabels[$rCode] ?? ($rOpt['name'] ?: $rCode); ?>
                    <option value="<?= h($rCode) ?>" <?= $filterRole === $rCode ? 'selected' : '' ?>><?= h($rLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1">สถานะ</label>
            <select name="status" class="form-select form-select-sm">
                <option value="">ทั้งหมด</option>
                <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>ใช้งาน</option>
                <option value="inactive" <?= $filterStatus === 'inactive' ? 'selected' : '' ?>>ปิดใช้งาน</option>
            </select>
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1">สถานะผูก LINE</label>
            <select name="line" class="form-select form-select-sm">
                <option value="">ทั้งหมด</option>
                <option value="linked" <?= $filterLine === 'linked' ? 'selected' : '' ?>>ผูก LINE แล้ว</option>
                <option value="unlinked" <?= $filterLine === 'unlinked' ? 'selected' : '' ?>>ยังไม่ผูก LINE</option>
            </select>
        </div>
        <div class="col-6 col-md-12 d-flex justify-content-end gap-2 pt-1">
            <a href="/org_users.php" class="btn btn-sm btn-outline-secondary">ล้างตัวกรอง</a>
            <button type="submit" class="btn btn-sm btn-primary">กรองข้อมูล</button>
        </div>
    </form>
</div>
<div class="d-md-none list-group list-group-flush">
            <?php foreach ($userList as $uRow): ?>
              <?php
              $firstRoleCode = trim(explode(',', (string) $uRow['role_codes_str'])[0] ?? '');
              $friendlyRole = $roleFriendlyLabels[$firstRoleCode] ?? $uRow['roles_label'];
              ?>
              <div class="list-group-item p-3">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                  <div class="min-w-0">
                    <div class="fw-bold text-break"><?= h((string) ($uRow['full_name'] ?: '-')) ?></div>
                    <div class="small text-muted">
                      <code><?= h((string) $uRow['username']) ?></code>
                      <?php if (!empty($uRow['employee_code'])): ?>
                        · <?= h((string) $uRow['employee_code']) ?>
                      <?php endif; ?>
                    </div>
                  </div>
                  <span class="badge bg-<?= $uRow['status'] === 'active' ? 'success' : 'secondary' ?> flex-shrink-0">
                    <?= $uRow['status'] === 'active' ? 'ใช้งานอยู่' : 'ระงับ' ?>
                  </span>
                </div>
                <div class="small text-break mb-1"><strong>หน้าที่:</strong> <?= h((string) $friendlyRole) ?></div>
                <div class="small text-break mb-2"><strong>สาขา:</strong> <?= h((string) $uRow['scope_label']) ?></div>
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                  <div>
                    <?php if (!empty($uRow['line_user_id'])): ?>
                      <span class="badge bg-success-subtle text-success border border-success-subtle">ผูก LINE แล้ว</span>
                    <?php else: ?>
                      <span class="badge bg-light text-muted border">ยังไม่ผูก LINE</span>
                    <?php endif; ?>
<?php if (can('identity.manage') && !empty($uRow['line_user_id'])): ?>
  <?php $lineNotifyOn = cmms_user_line_notify_is_enabled($uRow); ?>
  <form method="post" class="d-inline ms-1">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="toggle_user_line_notify">
    <input type="hidden" name="target_user_id" value="<?= h((string) $uRow['id']) ?>">
    <button type="submit" class="btn btn-sm <?= $lineNotifyOn ? 'btn-outline-primary' : 'btn-outline-secondary' ?>" title="สลับการแจ้งเตือน LINE รายบุคคล">
      <?= $lineNotifyOn ? 'แจ้งเตือน: เปิด' : 'แจ้งเตือน: ปิด' ?>
    </button>
  </form>
<?php endif; ?>
                  </div>
                  <div class="d-flex flex-wrap gap-2">
                    <?php if (can('identity.manage') && (string) $uRow['id'] !== (string) $user['id']): ?>
                      <form method="post" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="action" value="toggle_user_status">
                        <input type="hidden" name="target_user_id" value="<?= h((string) $uRow['id']) ?>">
                        <button type="submit" class="btn btn-sm btn-<?= $uRow['status'] === 'active' ? 'outline-secondary' : 'outline-success' ?>">
                          <?= $uRow['status'] === 'active' ? 'ระงับ' : 'เปิดใช้' ?>
                        </button>
                      </form>
                    <?php endif; ?>
                    <?php if (can('identity.manage')): ?>
                      <button
                        type="button"
                        class="btn btn-sm btn-outline-primary"
                        data-bs-toggle="modal"
                        data-bs-target="#editUserModal"
                        data-id="<?= h((string) $uRow['id']) ?>"
                        data-fullname="<?= h((string) ($uRow['full_name'] ?? '')) ?>"
                        data-empcode="<?= h((string) ($uRow['employee_code'] ?? '')) ?>"
                        data-username="<?= h((string) $uRow['username']) ?>"
                        data-roleid="<?= h((string) ($uRow['primary_role_id'] ?? '')) ?>"
                        data-scopemode="<?= h((string) ($uRow['scope_mode'] ?? 'branch')) ?>"
                        data-branchid="<?= h((string) ($uRow['primary_branch_id'] ?? '')) ?>
"
                        data-lineuid="<?= h((string) ($uRow['line_user_id'] ?? '')) ?>"
                        data-orgid="<?= h((string) ($uRow['organization_id'] ?? '')) ?>"
                        data-isplatformadmin="<?= !empty($uRow['is_platform_admin']) ? '1' : '0' ?>"
                        onclick="openEditUserModal(this)"
                      >
                        <i class="fa-solid fa-pen-to-square me-1"></i> แก้ไข
                      </button>
                <?php /* ORG_USER_UNLINKED_BRANCH_BADGE_START */ ?>
<?php if (empty($uRow['primary_branch_id'])): ?>
  <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-1">ยังไม่ผูกสาขา</span>
<?php endif; ?>
<?php /* ORG_USER_UNLINKED_BRANCH_BADGE_END */ ?>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>

          <!-- มุมมองเดสก์ท็อป/แท็บเล็ต -->
          <div class="d-none d-md-block table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th>ชื่อ-นามสกุล</th>
                  <th>Username</th>
                  <th>หน้าที่งาน</th>
                  <th>สาขาที่ดูแล</th>
                  <th>LINE</th>
                  <th>สถานะ</th>
                  <th class="text-end">จัดการ</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($userList as $uRow): ?>
                  <?php
                  $firstRoleCode = trim(explode(',', (string) $uRow['role_codes_str'])[0] ?? '');
                  $friendlyRole = $roleFriendlyLabels[$firstRoleCode] ?? $uRow['roles_label'];
                  ?>
                  <tr>
                    <td>
                      <div class="fw-semibold"><?= h((string) ($uRow['full_name'] ?: '-')) ?></div>
                      <div class="small text-muted"><?= h((string) ($uRow['employee_code'] ?: '-')) ?></div>
                    </td>
                    <td><code><?= h((string) $uRow['username']) ?></code></td>
                    <td class="small"><?= h((string) $friendlyRole) ?></td>
                    <td class="small"><?= h((string) $uRow['scope_label']) ?></td>
                    <td>
                      <?php if (!empty($uRow['line_user_id'])): ?>
                        <span class="badge bg-success-subtle text-success border border-success-subtle" title="<?= h((string) $uRow['line_user_id']) ?>">ผูกแล้ว</span>
                      <?php else: ?>
                        <span class="badge bg-light text-muted border">ยังไม่ผูก</span>
                      <?php endif; ?>
<?php if (can('identity.manage') && !empty($uRow['line_user_id'])): ?>
  <?php $lineNotifyOn = cmms_user_line_notify_is_enabled($uRow); ?>
  <form method="post" class="d-inline ms-1">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="toggle_user_line_notify">
    <input type="hidden" name="target_user_id" value="<?= h((string) $uRow['id']) ?>">
    <button type="submit" class="btn btn-sm <?= $lineNotifyOn ? 'btn-outline-primary' : 'btn-outline-secondary' ?>" title="สลับการแจ้งเตือน LINE รายบุคคล">
      <?= $lineNotifyOn ? 'แจ้งเตือน: เปิด' : 'แจ้งเตือน: ปิด' ?>
    </button>
  </form>
<?php endif; ?>
                    </td>
                    <td>
                      <?php if (can('identity.manage') && (string) $uRow['id'] !== (string) $user['id']): ?>
                        <form method="post" class="d-inline">
                          <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                          <input type="hidden" name="action" value="toggle_user_status">
                          <input type="hidden" name="target_user_id" value="<?= h((string) $uRow['id']) ?>">
                          <button type="submit" class="btn btn-sm btn-<?= $uRow['status'] === 'active' ? 'outline-success' : 'outline-secondary' ?>">
                            <?= $uRow['status'] === 'active' ? 'ใช้งานอยู่' : 'ระงับชั่วคราว' ?>
                          </button>
                        </form>
                      <?php else: ?>
                        <span class="badge bg-success"><?= h((string) $uRow['status']) ?></span>
                      <?php endif; ?>
                    </td>
                    <td class="text-end">
                      <?php if (can('identity.manage')): ?>
                        <button
                          type="button"
                          class="btn btn-sm btn-outline-primary"
                          data-bs-toggle="modal"
                          data-bs-target="#editUserModal"
                          data-id="<?= h((string) $uRow['id']) ?>"
                          data-fullname="<?= h((string) ($uRow['full_name'] ?? '')) ?>"
                          data-empcode="<?= h((string) ($uRow['employee_code'] ?? '')) ?>"
                          data-username="<?= h((string) $uRow['username']) ?>"
                          data-roleid="<?= h((string) ($uRow['primary_role_id'] ?? '')) ?>"
                          data-scopemode="<?= h((string) ($uRow['scope_mode'] ?? 'branch')) ?>"
                          data-branchid="<?= h((string) ($uRow['primary_branch_id'] ?? '')) ?>"
                          data-lineuid="<?= h((string) ($uRow['line_user_id'] ?? '')) ?>"
                        data-orgid="<?= h((string) ($uRow['organization_id'] ?? '')) ?>"
                        data-isplatformadmin="<?= !empty($uRow['is_platform_admin']) ? '1' : '0' ?>"
                          onclick="openEditUserModal(this)"
                        >
                          <i class="fa-solid fa-pen-to-square me-1"></i> แก้ไข
                        </button>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </main>

  <?php if (can('identity.manage')): ?>
    <div class="modal fade" id="editUserModal" tabindex="-1" aria-hidden="true">
      <div class="modal-dialog modal-lg modal-dialog-centered modal-fullscreen-sm-down">
        <div class="modal-content border-0 shadow">
          <form method="post" autocomplete="off">
            <div class="modal-header bg-light">
              <h5 class="modal-title fw-bold"><i class="fa-solid fa-user-pen text-primary me-2"></i>แก้ไขข้อมูลผู้ใช้งาน</h5>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
              <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action" value="update_user">
              <input type="hidden" name="target_user_id" id="editTargetUserId">

              <div class="row g-3">
                <div class="col-md-6">
                  <label class="form-label fw-semibold">ชื่อ-นามสกุล *</label>
                  <input type="text" name="full_name" id="editFullName" class="form-control" required>
                </div>

                <div class="col-md-6">
                  <label class="form-label fw-semibold">หน้าที่ในระบบ (Role) *</label>
                  <select name="role_id" id="editRoleId" class="form-select" required>
                    <option value="">-- เลือกหน้าที่งาน --</option>
                    <?php foreach ($roleList as $r): ?>
                      <?php $label = $roleFriendlyLabels[$r['code']] ?? ($r['name'] . ' (' . $r['code'] . ')'); ?>
                      <option value="<?= h((string) $r['id']) ?>"><?= h($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div class="col-md-4">
                  <label class="form-label fw-semibold">Username เข้าเว็บ *</label>
                  <input type="text" name="username" id="editUsername" class="form-control" required>
                </div>

                <div class="col-md-4">
                  <label class="form-label fw-semibold">รหัสผ่านใหม่ (เว้นว่างถ้าไม่เปลี่ยน)</label>
                  <input type="password" name="new_password" id="editNewPassword" class="form-control" minlength="6" placeholder="กรอกเมื่อต้องการเปลี่ยน" autocomplete="new-password">
                </div>

                <div class="col-md-4">
                  <label class="form-label fw-semibold">รหัสพนักงาน</label>
                  <input type="text" name="employee_code" id="editEmpCode" class="form-control">
                </div>

                <div class="col-md-5">
                  <label class="form-label fw-semibold">ขอบเขตสาขาที่ดูแล *</label>
                  <select name="scope_mode" id="editScopeMode" class="form-select" onchange="toggleEditBranchSelect()">
                    <option value="branch">ประจำสาขาเดียว (เห็นเฉพาะสาขานั้น)</option>
                    <option value="all">ดูแลทุกสาขา (ส่วนกลาง / ผู้บริหาร)</option>
                  </select>
                </div>

                <div class="col-md-4" id="editBranchSelectWrap">
                  <label class="form-label fw-semibold">เลือกสาขา *</label>
                  <select name="branch_id" id="editBranchId" class="form-select">
                    <option value="">-- เลือกสาขา --</option>
                    <?php foreach ($branchList as $b): ?>
                      <option value="<?= h((string) $b['id']) ?>"><?= h((string) $b['code']) ?> - <?= h((string) $b['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div class="col-md-3">
                  <label class="form-label fw-semibold">LINE User ID</label>
                  <input type="text" name="line_user_id" id="editLineUid" class="form-control" placeholder="Uxxxxxxxx...">
                </div>
              </div>
                <div class="col-12 mt-3">
                  <div class="border rounded-3 p-3 bg-light-subtle">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                      <span class="fw-semibold text-primary">
                        <i class="fa-solid fa-layer-group me-1"></i> อีกส่วน: สิทธิ์ระดับแพลตฟอร์ม &amp; ขอบเขต Sub-data
                      </span>
                      <span class="badge bg-secondary-subtle text-dark border" id="editSubdataOrgBadge">Sub-data / องค์กร</span>
                    </div>
                    <div class="small text-muted mb-2">
                      แยกขอบเขตชัดเจน: Super Admin คุมภาพรวมแพลตฟอร์มและเปิด Sub-data ส่วน Admin Sub-data, ช่าง และผู้ใช้ทั่วไป/Sub-data อยู่ภายใต้ Sub-data และขอบเขตสาขาที่กำหนด
                    </div>
                    <?php if (!empty($isCurrentPlatformAdmin)): ?>
                      <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="editIsPlatformAdmin" name="is_platform_admin" value="1">
                        <label class="form-check-label fw-semibold" for="editIsPlatformAdmin">
                          Super Admin แพลตฟอร์ม (is_platform_admin) — อนุมัติเปิด Sub-data และดูภาพรวมระบบ
                        </label>
                      </div>
                    <?php else: ?>
                      <div class="small text-secondary">
                        สิทธิ์ระดับแพลตฟอร์ม (<code>is_platform_admin</code>) จัดการได้เฉพาะผู้ดูแลระดับแพลตฟอร์ม
                      </div>
                    <?php endif; ?>
                  </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
              <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">ยกเลิก</button>
              <button type="submit" class="btn btn-primary">
                <i class="fa-solid fa-floppy-disk me-1"></i> บันทึกการเปลี่ยนแปลง
              </button>
            </div>
          </form>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <script>
    function toggleBranchSelect() {
      const mode = document.getElementById('scopeMode')?.value;
      const wrap = document.getElementById('branchSelectWrap');
      if (wrap) {
        wrap.style.display = mode === 'all' ? 'none' : 'block';
      }
    }

    function toggleEditBranchSelect() {
      const mode = document.getElementById('editScopeMode')?.value;
      const wrap = document.getElementById('editBranchSelectWrap');
      if (wrap) {
        wrap.style.display = mode === 'all' ? 'none' : 'block';
      }
    }

    function openEditUserModal(btn) {
      document.getElementById('editTargetUserId').value = btn.dataset.id || '';
      document.getElementById('editFullName').value = btn.dataset.fullname || '';
      document.getElementById('editEmpCode').value = btn.dataset.empcode || '';
      document.getElementById('editUsername').value = btn.dataset.username || '';
      document.getElementById('editNewPassword').value = '';
      document.getElementById('editRoleId').value = btn.dataset.roleid || '';
      document.getElementById('editScopeMode').value = btn.dataset.scopemode || 'branch';
      document.getElementById('editBranchId').value = btn.dataset.branchid || '';
      document.getElementById('editLineUid').value = btn.dataset.lineuid || '';
      toggleEditBranchSelect();
    }
  </script>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
