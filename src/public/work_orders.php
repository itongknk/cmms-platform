<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/wo_extra_fields.php';
require_once __DIR__ . '/includes/issue_dropdown.php';
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/line_notify.php';

if (file_exists(__DIR__ . '/includes/work_order_attachments.php')) {
    require_once __DIR__ . '/includes/work_order_attachments.php';
if (file_exists(__DIR__ . '/includes/google_drive_sync.php')) {
    require_once __DIR__ . '/includes/google_drive_sync.php';
}
}

require_login();

$user = current_user();
/* PROMOTE_ASSET_AUTH_HELPER_START */
function cmms_can_promote_wo_to_asset(array $user, array $woRow, bool $hasAllBranches, array $allowedBranchIds): bool
{
    $roleCodes = array_map(
        static fn($r) => strtolower(trim((string)$r)),
        (array)($user['role_codes'] ?? [])
    );
    $singleRole = strtolower(trim((string)($user['role'] ?? $user['user_role'] ?? '')));
    if ($singleRole !== '') {
        $roleCodes[] = $singleRole;
    }

    $perms = array_map(
        static fn($p) => strtolower(trim((string)$p)),
        (array)($user['permissions'] ?? [])
    );

    $allowedRoles = ['admin', 'super_admin', 'manager', 'technician', 'it_admin', 'it'];
    $allowedPerms  = ['manage_assets', 'manage_work_orders', 'work_orders.manage', 'assets.manage'];

    $hasRole = count(array_intersect($roleCodes, $allowedRoles)) > 0;
    $hasPerm = count(array_intersect($perms, $allowedPerms)) > 0;
    if (!$hasRole && !$hasPerm) {
        return false;
    }

    $userOrg = trim((string)($user['organization_id'] ?? ''));
    $woOrg   = trim((string)($woRow['organization_id'] ?? ''));
    if ($userOrg !== '' && $woOrg !== '' && $userOrg !== $woOrg) {
        return false;
    }

    $woBranch = trim((string)($woRow['branch_id'] ?? ''));
    if (!$hasAllBranches && $woBranch !== '') {
        $allowedSet = array_map('strval', $allowedBranchIds);
        $userBranch = trim((string)($user['branch_id'] ?? ''));
        if ($userBranch !== '') {
            $allowedSet[] = $userBranch;
        }
        if (!in_array($woBranch, $allowedSet, true)) {
            return false;
        }
    }

    return true;
}
/* PROMOTE_ASSET_AUTH_HELPER_END */
$orgId = (string) ($user['organization_id'] ?? '');
$userId = (string) ($user['id'] ?? '');
$rawActorName = (string) ($user['full_name'] ?? $user['username'] ?? 'ผู้ใช้งาน');
if ($userId !== '' && ($rawActorName === '' || strpos($rawActorName, '???') !== false)) {
    try {
        $nameStmt = db()->prepare('SELECT COALESCE(NULLIF(TRIM(full_name), \'\'), username) FROM users WHERE id = :id LIMIT 1');
        $nameStmt->execute([':id' => $userId]);
        $dbName = $nameStmt->fetchColumn();
        if (is_string($dbName) && trim($dbName) !== '') {
            $rawActorName = trim($dbName);
        }
    } catch (Throwable $e) {
    }
}
if (function_exists('mb_check_encoding') && !mb_check_encoding($rawActorName, 'UTF-8') && function_exists('mb_convert_encoding')) {
    $rawActorName = (string) @mb_convert_encoding($rawActorName, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-874, TIS-620');
}
$actorName = $rawActorName !== '' ? $rawActorName : 'ผู้ใช้งาน';

$domainOptions = [
    'it'        => 'IT (ไอที/POS/ระบบ)',
    'facility'  => 'Facility (อาคาร/แอร์/ไฟฟ้า)',
    'machinery' => 'Machinery (เครื่องจักร)',
    'fleet'     => 'Fleet (ยานพาหนะ/รถขนส่ง)',
];

$priorityOptions = [
    'low'      => 'Low (ต่ำ)',
    'normal'   => 'Normal (ปกติ)',
    'high'     => 'High (สูง)',
    'critical' => 'Critical (เร่งด่วนสูงสุด)',
];

$statusOptions = [
    'submitted'   => 'รอดำเนินการ (Submitted)',
    'assigned'    => 'มอบหมายช่างแล้ว (Assigned)',
    'in_progress' => 'กำลังซ่อม (In Progress)',
    'on_hold'     => 'รออะไหล่/พักงาน (On Hold)',
    'completed'   => 'ซ่อมเสร็จแล้ว (Completed)',
    'closed'      => 'ปิดงานแล้ว (Closed)',
    'cancelled'   => 'ยกเลิก (Cancelled)',
];

function table_exists_wo(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        "SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = :t)"
    );
    $stmt->execute(['t' => $table]);
    return (bool) $stmt->fetchColumn();
}

function get_columns_wo(PDO $pdo, string $table): array
{
    $stmt = $pdo->prepare(
        "SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = :t"
    );
    $stmt->execute(['t' => $table]);
    return array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
}

function detect_public_base_url_wo(): string
{
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower(trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'])[0])) === 'https')
        || (!empty($_SERVER['HTTP_HOST']) && str_ends_with(strtolower((string) $_SERVER['HTTP_HOST']), '.trycloudflare.com'));
    $scheme = $https ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost:8080');
    return $scheme . '://' . $host;
}

function normalize_wo_attachments(array $rawAttachments): array
{
    $normalized = [];
    foreach ($rawAttachments as $att) {
        if (!is_array($att)) {
            continue;
        }
        $name = (string) ($att['original_name'] ?? $att['file_name'] ?? $att['filename'] ?? $att['name'] ?? 'attachment');
        $mime = (string) ($att['mime_type'] ?? $att['mimetype'] ?? $att['type'] ?? '');
        $url = trim((string) ($att['url'] ?? $att['download_url'] ?? $att['file_url'] ?? $att['view_url'] ?? ''));

        if ($url === '') {
            $rawPath = trim((string) ($att['file_path'] ?? $att['storage_path'] ?? $att['path'] ?? ''));
            if ($rawPath !== '') {
                $cleanPath = ltrim(str_replace('\\', '/', $rawPath), '/');
                if (str_starts_with($cleanPath, 'public/')) {
                    $cleanPath = substr($cleanPath, 7);
                }
                if (preg_match('#^https?://#i', $cleanPath)) {
                    $url = $cleanPath;
                } else {
                    $url = '/' . $cleanPath;
                }
            } elseif (!empty($att['id'])) {
                $url = '/work_order_attachment.php?id=' . urlencode((string) $att['id']);
            }
        }

        if ($mime === '' && $name !== '') {
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $mimeMap = [
                'jpg'  => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'png'  => 'image/png',
                'webp' => 'image/webp',
                'gif'  => 'image/gif',
                'pdf'  => 'application/pdf',
            ];
            $mime = $mimeMap[$ext] ?? 'application/octet-stream';
        }

        $normalized[] = [
            'id'            => (string) ($att['id'] ?? ''),
            'original_name' => $name,
            'mime_type'     => $mime,
            'url'           => $url,
        ];
    }
    return $normalized;
}

function redirect_self_wo(array $preserveQuery = []): never
{
    $target = '/work_orders.php';
    if ($preserveQuery) {
        $qs = http_build_query($preserveQuery);
        if ($qs !== '') {
            $target .= '?' . $qs;
        }
    }
    header('Location: ' . $target, true, 303);
    exit;
}

$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'promote_wo_to_asset') {
    if (function_exists('verify_csrf')) {
        verify_csrf();
    }
    require_once __DIR__ . '/includes/asset_registry.php';

    $promoteFilterQuery = array_filter([
        'branch_id'      => trim((string) ($_GET['branch_id'] ?? '')),
        'service_domain' => strtolower(trim((string) ($_GET['service_domain'] ?? ''))),
        'status'         => strtolower(trim((string) ($_GET['status'] ?? ''))),
        'priority'       => strtolower(trim((string) ($_GET['priority'] ?? ''))),
        'q'              => trim((string) ($_GET['q'] ?? '')),
        'machine_code'   => trim((string) ($_GET['machine_code'] ?? '')),
        'date_from'      => (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) ($_GET['date_from'] ?? ''))) ? trim((string) ($_GET['date_from'] ?? '')) : ''),
        'date_to'        => (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) ($_GET['date_to'] ?? ''))) ? trim((string) ($_GET['date_to'] ?? '')) : ''),
    ], static fn(string $val): bool => $val !== '');

    $targetWoId = trim((string)($_POST['wo_id'] ?? ''));
    $customCode = trim((string)($_POST['custom_asset_code'] ?? ''));
    $actorUser  = (array)($user ?? $_SESSION['cmms_user'] ?? []);
    $orgVal     = trim((string)($orgId ?? $actorUser['organization_id'] ?? ''));
    $actorUid   = trim((string)($userId ?? $actorUser['id'] ?? ''));

    try {
        if ($targetWoId === '' || $orgVal === '' || !isset($pdo) || !($pdo instanceof PDO)) {
            throw new RuntimeException('ข้อมูลใบแจ้งซ่อมหรือองค์กรไม่ครบถ้วน');
        }

        $promHasAll = !empty($actorUser['has_all_branches']);
        $promBranches = array_values(array_filter(array_map('strval', (array)($actorUser['branch_ids'] ?? []))));
        $promUserBr = trim((string)($actorUser['branch_id'] ?? ''));
        if ($promUserBr !== '' && !in_array($promUserBr, $promBranches, true)) {
            $promBranches[] = $promUserBr;
        }
        $promRoles = array_map(
            static fn($r): string => strtolower(trim((string)$r)),
            array_merge((array)($actorUser['role_codes'] ?? []), (array)($_SESSION['user_roles'] ?? []))
        );
        $promSingleRole = strtolower(trim((string)($actorUser['role'] ?? $actorUser['user_role'] ?? '')));
        if ($promSingleRole !== '') {
            $promRoles[] = $promSingleRole;
        }
        if (array_intersect($promRoles, ['system_admin', 'central_maint_mgr'])) {
            $promHasAll = true;
        }
        if ($actorUid !== '' && function_exists('table_exists_wo') && table_exists_wo($pdo, 'user_branch_scopes')) {
            $scStmt = $pdo->prepare(
                "SELECT scope_type, branch_id FROM user_branch_scopes WHERE user_id = :uid AND organization_id = :oid"
            );
            $scStmt->execute([':uid' => $actorUid, ':oid' => $orgVal]);
            foreach ($scStmt->fetchAll(PDO::FETCH_ASSOC) as $scRow) {
                $st = strtolower(trim((string)($scRow['scope_type'] ?? '')));
                if (in_array($st, ['all', 'all_branches', 'global'], true)) {
                    $promHasAll = true;
                }
                $bid = trim((string)($scRow['branch_id'] ?? ''));
                if ($bid !== '' && !in_array($bid, $promBranches, true)) {
                    $promBranches[] = $bid;
                }
            }
        }

        $stWo = $pdo->prepare("
            SELECT id, organization_id, branch_id, location_id, wo_number, service_domain, title, description, asset_id
            FROM work_orders
            WHERE id = :id AND organization_id = :org AND deleted_at IS NULL
            LIMIT 1
        ");
        $stWo->execute([':id' => $targetWoId, ':org' => $orgVal]);
        $woRow = $stWo->fetch(PDO::FETCH_ASSOC);
        if (!$woRow) {
            throw new RuntimeException('ไม่พบใบแจ้งซ่อมที่ต้องการเพิ่มเข้าทะเบียนอุปกรณ์');
        }

        if (!function_exists('cmms_can_promote_wo_to_asset') || !cmms_can_promote_wo_to_asset($actorUser, $woRow, $promHasAll, $promBranches)) {
            throw new RuntimeException('ไม่มีสิทธิ์เพิ่มอุปกรณ์จากใบแจ้งซ่อมนี้หรืออยู่นอกขอบเขตสาขาที่ได้รับสิทธิ์');
        }

        /* PROMOTE_WO_STATUS_MSG_START */
        $codeToUse = $customCode !== '' ? $customCode : trim((string)$woRow['title']);
        if ($codeToUse === '') {
            throw new RuntimeException('กรุณาระบุรหัสเครื่อง ชื่ออุปกรณ์ หรือ Serial');
        }

        $dupCheckAssetId = '';
        $normCode = function_exists('normalizeAssetKey')
            ? normalizeAssetKey($codeToUse)
            : preg_replace('/[\s\-_]+/u', '', mb_strtolower(trim($codeToUse), 'UTF-8'));
        $lowerCode = mb_strtolower(trim($codeToUse), 'UTF-8');
        $woBranchVal = trim((string)($woRow['branch_id'] ?? ''));
        if ($woBranchVal !== '') {
            $stDup = $pdo->prepare("
                SELECT id
                FROM assets
                WHERE organization_id = :org_id
                  AND branch_id = :branch_id
                  AND deleted_at IS NULL
                  AND (
                      LOWER(REPLACE(REPLACE(REPLACE(TRIM(asset_code), ' ', ''), '-', ''), '_', '')) = :norm_key
                      OR LOWER(TRIM(name)) = :asset_name
                  )
                ORDER BY created_at ASC
                LIMIT 1
            ");
            $stDup->execute([
                ':org_id'     => (string)$woRow['organization_id'],
                ':branch_id'  => $woBranchVal,
                ':norm_key'   => $normCode,
                ':asset_name' => $lowerCode,
            ]);
            $dupId = $stDup->fetchColumn();
            if ($dupId !== false && $dupId !== null) {
                $dupCheckAssetId = (string)$dupId;
            }
        }

        $pdo->beginTransaction();
        $newAssetId = findOrCreateAssetFromWorkOrder(
            $pdo,
            [
                'save_machine_to_registry' => '1',
                'asset_code'               => $codeToUse,
                'serial_number'            => $codeToUse,
                'title'                    => (string)$woRow['title'],
                'description'              => (string)($woRow['description'] ?? ''),
            ],
            (string)$woRow['organization_id'],
            (string)$woRow['branch_id'],
            (isset($woRow['location_id']) && trim((string)$woRow['location_id']) !== '') ? (string)$woRow['location_id'] : null,
            (string)($woRow['service_domain'] ?? 'general'),
            (string)$woRow['wo_number']
        );

        if ($newAssetId === null || $newAssetId === '') {
            throw new RuntimeException('ไม่สามารถสร้างรายการอุปกรณ์ได้ (กรุณาตรวจสอบรหัสเครื่องหรือหมวดหมู่)');
        }

        $updWo = $pdo->prepare("UPDATE work_orders SET asset_id = :aid, updated_at = NOW() WHERE id = :id");
        $updWo->execute([':aid' => $newAssetId, ':id' => $woRow['id']]);
        $pdo->commit();

            // [CMMS_DRIVE_POST_COMMIT_SYNC]
            if (!empty($savedAttachments) && function_exists('cmms_drive_handle_sync_post') && function_exists('cmms_drive_upload_attachment_real')) {
                $syncActor = is_array($currentUser ?? null)
                    ? $currentUser
                    : ['id' => $userId !== '' ? $userId : null, 'organization_id' => $orgId, 'branch_id' => $branchId];
                foreach ($savedAttachments as $attRow) {
                    $attId = (string) ($attRow['id'] ?? '');
                    if ($attId === '') { continue; }
                    try {
                        cmms_drive_handle_sync_post($pdo, $syncActor, $attId, 'cmms_drive_upload_attachment_real');
                    } catch (Throwable $driveErr) {
                        error_log('CMMS Drive post-commit sync skipped/failed (' . $attId . '): ' . $driveErr->getMessage());
                    }
                }
            }

        if ($dupCheckAssetId !== '' && (string)$newAssetId === $dupCheckAssetId) {
            $_SESSION['wo_flash'] = [
                'type' => 'warning',
                'msg'  => 'พบข้อมูลซ้ำในทะเบียนอุปกรณ์เดิม (' . $codeToUse . ') — ผูกกับใบแจ้งซ่อม ' . (string)$woRow['wo_number'] . ' เรียบร้อยแล้ว (ไม่ได้สร้างรายการซ้ำ)',
            ];
        } else {
            $_SESSION['wo_flash'] = [
                'type' => 'success',
                'msg'  => 'เพิ่มเข้าทะเบียนอุปกรณ์ใหม่ (' . $codeToUse . ') และผูกกับ ' . (string)$woRow['wo_number'] . ' เรียบร้อยแล้ว',
            ];
        }
        /* PROMOTE_WO_STATUS_MSG_END */
    } catch (Throwable $e) {
        if (isset($pdo) && ($pdo instanceof PDO) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['wo_flash'] = [
            'type' => 'danger',
            'msg'  => $e->getMessage() !== '' ? $e->getMessage() : 'ไม่สามารถเพิ่มอุปกรณ์จากใบแจ้งซ่อมได้',
        ];
    }

    if (function_exists('redirect_self_wo')) {
        redirect_self_wo($promoteFilterQuery);
    }
    $qs = $promoteFilterQuery ? ('?' . http_build_query($promoteFilterQuery)) : '';
    header('Location: work_orders.php' . $qs, true, 303);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'save_wo_schedule') {
    $woId = trim((string)($_POST['wo_id'] ?? ''));
    $techId = trim((string)($_POST['assigned_user_id'] ?? ''));
    $startRaw = trim((string)($_POST['scheduled_start'] ?? ''));
    $endRaw = trim((string)($_POST['scheduled_end'] ?? ''));
    $statusVal = trim((string)($_POST['schedule_status'] ?? 'planned'));
    $reasonVal = trim((string)($_POST['reason'] ?? ''));
    $noteVal = trim((string)($_POST['note'] ?? ''));
    $actorId = trim((string)($user['id'] ?? $_SESSION['cmms_user']['id'] ?? ''));

    $allowedStatus = ['planned', 'confirmed', 'in_progress', 'completed', 'rescheduled', 'cancelled'];
    if (!in_array($statusVal, $allowedStatus, true)) {
        $statusVal = 'planned';
    }

    $startTs = strtotime($startRaw);
    $endTs = strtotime($endRaw);

    if ($woId === '' || $startTs === false || $endTs === false || $endTs <= $startTs) {
        $_SESSION['wo_flash'] = [
            'type' => 'danger',
            'msg'  => 'กรุณาระบุใบแจ้งซ่อมและช่วงเวลานัดหมายให้ถูกต้อง (เวลาสิ้นสุดต้องมากกว่าเวลาเริ่มต้น)',
        ];
        header('Location: work_orders.php');
        exit;
    }

    if (isset($pdo) && $pdo instanceof PDO && table_exists_wo($pdo, 'work_order_schedules')) {
        $stWo = $pdo->prepare("
            SELECT id, organization_id, branch_id, assigned_user_id, wo_number
            FROM public.work_orders
            WHERE id = :id AND deleted_at IS NULL
            LIMIT 1
        ");
        $stWo->execute([':id' => $woId]);
        $woTarget = $stWo->fetch(PDO::FETCH_ASSOC);

        if (!$woTarget) {
            $_SESSION['wo_flash'] = ['type' => 'danger', 'msg' => 'ไม่พบใบแจ้งซ่อมที่ต้องการจัดคิว'];
            header('Location: work_orders.php');
            exit;
        }

                    $schedRoleCodes = array_map('strtolower', array_map('trim', array_map('strval', (array)($user['role_codes'] ?? $_SESSION['user_roles'] ?? $_SESSION['cmms_user']['role_codes'] ?? []))));
                    $schedSingleRole = strtolower(trim((string)($user['role'] ?? $user['user_role'] ?? $_SESSION['user_role'] ?? $_SESSION['cmms_user']['role'] ?? '')));
                    if ($schedSingleRole !== '' && !in_array($schedSingleRole, $schedRoleCodes, true)) { $schedRoleCodes[] = $schedSingleRole; }
                    if (isset($pdo) && $pdo instanceof PDO && $actorId !== '') {
                        try {
                            $rStmt = $pdo->prepare("SELECT LOWER(COALESCE(r.code, '')) FROM public.user_roles ur JOIN public.roles r ON r.id = ur.role_id WHERE ur.user_id = :uid");
                            $rStmt->execute(['uid' => $actorId]);
                            foreach ($rStmt->fetchAll(PDO::FETCH_COLUMN) as $rc) {
                                $rcNorm = strtolower(trim((string)$rc));
                                if ($rcNorm !== '' && !in_array($rcNorm, $schedRoleCodes, true)) { $schedRoleCodes[] = $rcNorm; }
                            }
                        } catch (Throwable $e) {}
                    }
                    $schedHasAll = !empty($user['has_all_branches']) || !empty($_SESSION['has_all_branches']) || !empty($_SESSION['cmms_user']['has_all_branches']);
                    if (array_intersect($schedRoleCodes, ['system_admin', 'central_maint_mgr'])) { $schedHasAll = true; }
                    $schedAllowedBranches = array_values(array_unique(array_filter(array_map('strval', (array)($user['branch_ids'] ?? $_SESSION['branch_ids'] ?? $_SESSION['cmms_user']['branch_ids'] ?? [])), static fn($v) => trim($v) !== '')));
                    $schedOrgId = trim((string)($user['organization_id'] ?? $_SESSION['cmms_user']['organization_id'] ?? (is_array($woTarget) ? ($woTarget['organization_id'] ?? '') : '')));
                    if (isset($pdo) && $pdo instanceof PDO && $actorId !== '') {
                        try {
                            $scSql = $schedOrgId !== ''
                                ? "SELECT scope_type, branch_id FROM public.user_branch_scopes WHERE user_id = :uid AND organization_id = :oid"
                                : "SELECT scope_type, branch_id FROM public.user_branch_scopes WHERE user_id = :uid";
                            $scStmt = $pdo->prepare($scSql);
                            $scStmt->execute($schedOrgId !== '' ? ['uid' => $actorId, 'oid' => $schedOrgId] : ['uid' => $actorId]);
                            foreach ($scStmt->fetchAll(PDO::FETCH_ASSOC) as $scRow) {
                                $st = strtolower(trim((string)($scRow['scope_type'] ?? '')));
                                if (in_array($st, ['all', 'all_branches', 'global'], true)) { $schedHasAll = true; }
                                $bid = trim((string)($scRow['branch_id'] ?? ''));
                                if ($bid !== '' && !in_array($bid, $schedAllowedBranches, true)) { $schedAllowedBranches[] = $bid; }
                            }
                        } catch (Throwable $e) {}
                    }
                    $schedCanUpdate = (bool)($canUpdateWorkOrder ?? false) || (bool)array_intersect($schedRoleCodes, ['system_admin', 'central_maint_mgr', 'regional_manager', 'branch_manager', 'department_head', 'it_technician', 'general_technician', 'admin', 'super_admin', 'manager', 'technician', 'tech', 'engineer', 'supervisor']);
                    $canEditRow = function_exists('can_edit_work_order_row')
                        ? (is_array($woTarget) ? can_edit_work_order_row($woTarget, $schedCanUpdate, $schedHasAll, $schedAllowedBranches, (string)$actorId) : false)
            : true;

        if (!$canEditRow) {
            $_SESSION['wo_flash'] = ['type' => 'danger', 'msg' => 'ไม่มีสิทธิ์จัดคิวงานในสาขานี้'];
            header('Location: work_orders.php');
            exit;
        }

        $woOrgId = (string)$woTarget['organization_id'];
        $woBranchId = (string)$woTarget['branch_id'];
        $startIso = gmdate('c', $startTs);
        $endIso = gmdate('c', $endTs);
        $newTechVal = $techId !== '' ? $techId : null;
        $oldTechVal = !empty($woTarget['assigned_user_id']) ? (string)$woTarget['assigned_user_id'] : null;

        $overlapCount = 0;
        if ($newTechVal !== null && $statusVal !== 'cancelled') {
            $stOv = $pdo->prepare("
                SELECT COUNT(*)
                FROM public.work_order_schedules
                WHERE organization_id = :org_id
                  AND branch_id = :branch_id
                  AND assigned_user_id = :tech_id
                  AND work_order_id <> :wo_id
                  AND schedule_status <> 'cancelled'
                  AND scheduled_start < :end_ts
                  AND scheduled_end > :start_ts
            ");
            $stOv->execute([
                ':org_id'    => $woOrgId,
                ':branch_id' => $woBranchId,
                ':tech_id'   => $newTechVal,
                ':wo_id'     => $woId,
                ':start_ts'  => $startIso,
                ':end_ts'    => $endIso,
            ]);
            $overlapCount = (int)$stOv->fetchColumn();
        }

        $issueSelection = cmms_resolve_issue_selection($pdo, $_POST);
if ($issueSelection['error'] !== null) {
    throw new RuntimeException($issueSelection['error']);
}
if (!empty($issueSelection['issue_title_snapshot']) && trim((string)($title ?? '')) === '') {
    $title = $issueSelection['issue_title_snapshot'];
}
$pdo->beginTransaction();
        try {
            $stPrev = $pdo->prepare("
                SELECT id, assigned_user_id, scheduled_start, scheduled_end
                FROM public.work_order_schedules
                WHERE work_order_id = :wo_id
                ORDER BY scheduled_start DESC
                LIMIT 1
            ");
            $stPrev->execute([':wo_id' => $woId]);
            $prevSched = $stPrev->fetch(PDO::FETCH_ASSOC);

            $stIns = $pdo->prepare("
                INSERT INTO public.work_order_schedules (
                    organization_id, branch_id, work_order_id, assigned_user_id,
                    scheduled_start, scheduled_end, schedule_status, estimated_minutes,
                    note, created_by, updated_by
                ) VALUES (
                    :org_id, :branch_id, :wo_id, :tech_id,
                    :start_ts, :end_ts, :status_val, :est_min,
                    :note_val, :actor_id, :actor_id
                )
                RETURNING id
            ");
            $estMin = max(15, (int)round(($endTs - $startTs) / 60));
            $stIns->execute([
                ':org_id'     => $woOrgId,
                ':branch_id'  => $woBranchId,
                ':wo_id'      => $woId,
                ':tech_id'    => $newTechVal,
                ':start_ts'   => $startIso,
                ':end_ts'     => $endIso,
                ':status_val' => $statusVal,
                ':est_min'    => $estMin,
                ':note_val'   => $noteVal !== '' ? $noteVal : null,
                ':actor_id'   => $actorId !== '' ? $actorId : null,
            ]);
            $newSchedId = (string)$stIns->fetchColumn();

            $woStatusPatchSql = '';
            $woStatusParams = [];
            if ($statusVal === 'in_progress') {
                $woStatusPatchSql = ", status = CASE WHEN status::text IN ('submitted', 'approved', 'assigned', 'planned') THEN 'in_progress' ELSE status END";
            } elseif ($statusVal === 'completed') {
                $woStatusPatchSql = ", status = CASE WHEN status::text NOT IN ('completed', 'verified', 'closed', 'cancelled') THEN 'completed' ELSE status END";
            }

            $dueClause = ($statusVal === 'cancelled') ? 'due_at' : ':end_ts';
            $stUpdWo = $pdo->prepare("
                UPDATE public.work_orders
                SET assigned_user_id = :tech_id,
                    due_at = {$dueClause},
                    updated_at = NOW()
                    {$woStatusPatchSql}
                WHERE id = :wo_id
            ");
            $updParams = [
                ':tech_id' => $newTechVal,
                ':wo_id'   => $woId,
            ];
            if ($statusVal !== 'cancelled') {
                $updParams[':end_ts'] = $endIso;
            }
            $stUpdWo->execute($updParams);

            if (table_exists_wo($pdo, 'work_order_assignment_logs')) {
                $stLog = $pdo->prepare("
                    INSERT INTO public.work_order_assignment_logs (
                        organization_id, branch_id, work_order_id, schedule_id,
                        from_user_id, to_user_id, old_start, old_end, new_start, new_end,
                        reason, changed_by
                    ) VALUES (
                        :org_id, :branch_id, :wo_id, :sched_id,
                        :from_u, :to_u, :old_s, :old_e, :new_s, :new_e,
                        :reason_val, :actor_id
                    )
                ");
                $stLog->execute([
                    ':org_id'     => $woOrgId,
                    ':branch_id'  => $woBranchId,
                    ':wo_id'      => $woId,
                    ':sched_id'   => $newSchedId,
                    ':from_u'     => $prevSched['assigned_user_id'] ?? $oldTechVal,
                    ':to_u'       => $newTechVal,
                    ':old_s'      => $prevSched['scheduled_start'] ?? null,
                    ':old_e'      => $prevSched['scheduled_end'] ?? null,
                    ':new_s'      => $startIso,
                    ':new_e'      => $endIso,
                    ':reason_val' => $reasonVal !== '' ? $reasonVal : 'จัดคิว/อัปเดตนัดหมายช่างจากหน้าใบแจ้งซ่อม',
                    ':actor_id'   => $actorId !== '' ? $actorId : null,
                ]);
            }

            $pdo->commit();
            try {
                $notifyFile = __DIR__ . '/includes/line_notify.php';
                if (file_exists($notifyFile)) {
                    require_once $notifyFile;
                }
                $schedRecipients = array_values(array_unique(array_filter([
                    $newTechVal,
                    ($prevSched['assigned_user_id'] ?? $oldTechVal),
                ])));
                if ($woOrgId !== '' && !empty($schedRecipients)) {
                    $woNoLabel = (string)($woTarget['wo_number'] ?? $woId);
                    $reasonLabel = $reasonVal !== '' ? "\nเหตุผล: {$reasonVal}" : '';
                    $msgSched = "📅 อัปเดตคิวนัดหมายใบงาน {$woNoLabel}\nสถานะคิว: {$statusVal}\nช่วงเวลา: {$startRaw} - {$endRaw}{$reasonLabel}";
                    foreach ($schedRecipients as $rcUid) {
                        if (function_exists('send_line_notify_to_user')) {
                            send_line_notify_to_user($woOrgId, (string)$rcUid, $msgSched);
                        }
                    }
                }
            } catch (Throwable $notifyErr) {
                error_log('[WO_SCHEDULE_NOTIFY_ERR] ' . $notifyErr->getMessage());
            }
            $_SESSION['wo_flash'] = [
                'type' => $overlapCount > 0 ? 'warning' : 'success',
                'msg'  => $overlapCount > 0
                    ? 'บันทึกคิวงาน ' . (string)$woTarget['wo_number'] . ' แล้ว (พบช่วงเวลาคาบเกี่ยว ' . $overlapCount . ' คิวของช่างคนเดียวกัน)'
                    : 'บันทึกคิวงานและประวัติการมอบหมายของ ' . (string)$woTarget['wo_number'] . ' เรียบร้อยแล้ว',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['wo_flash'] = ['type' => 'danger', 'msg' => 'ไม่สามารถบันทึกคิวงานได้'];
        }
    }

    header('Location: work_orders.php');
    exit;
}

$flash = null;
if (!empty($_SESSION['wo_flash']) && is_array($_SESSION['wo_flash'])) {
    $flash = $_SESSION['wo_flash'];
    unset($_SESSION['wo_flash']);
}

$hasAllBranches = !empty($user['has_all_branches']);
$allowedBranchIds = array_values(array_filter(array_map('strval', (array) ($user['branch_ids'] ?? []))));
$woRoleCodes = array_values(array_unique(array_filter(array_map(
    static fn($r): string => strtolower(trim((string) $r)),
    array_merge(
        (array) ($user['role_codes'] ?? []),
        (array) ($_SESSION['user_roles'] ?? []),
        (array) ($_SESSION['cmms_user']['role_codes'] ?? []),
        [
            $user['role'] ?? '',
            $user['user_role'] ?? '',
            $_SESSION['user_role'] ?? '',
            $_SESSION['cmms_user']['role'] ?? '',
        ]
    )
), static fn(string $v): bool => $v !== '')));
if (empty($woRoleCodes) && isset($pdo) && $pdo instanceof PDO) {
    $__roleUid = trim((string) ($user['id'] ?? $_SESSION['user_id'] ?? $_SESSION['cmms_user']['id'] ?? ''));
    if ($__roleUid !== '') {
        try {
            $__urStmt = $pdo->prepare("SELECT LOWER(COALESCE(r.code, '')) FROM public.user_roles ur JOIN public.roles r ON r.id = ur.role_id WHERE ur.user_id::text = :uid");
            $__urStmt->execute(['uid' => $__roleUid]);
            foreach ($__urStmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $__rc) {
                $__rcNorm = strtolower(trim((string) $__rc));
                if ($__rcNorm !== '' && !in_array($__rcNorm, $woRoleCodes, true)) {
                    $woRoleCodes[] = $__rcNorm;
                }
            }
        } catch (Throwable $__urErr) {
            error_log('[WO_ROLE_LOOKUP] ' . $__urErr->getMessage());
        }
    }
}
$woPerms = array_map(
    static fn($p): string => strtolower(trim((string) $p)),
    (array) ($user['permissions'] ?? [])
);
$hasWoPerm = static function (string $perm) use ($woPerms): bool {
    $needle = strtolower(trim($perm));
    if (in_array($needle, $woPerms, true)) {
        return true;
    }
    return function_exists('has_permission') && (bool) has_permission($perm);
};
$canUpdateWorkOrder =
    $hasWoPerm('work_orders.execute')
    || $hasWoPerm('work_orders.assign')
    || $hasWoPerm('work_orders.approve')
    || $hasWoPerm('work_orders.close')
    || (bool) array_intersect($woRoleCodes, [
        'system_admin',
        'central_maint_mgr',
        'regional_manager',
        'branch_manager',
        'department_head',
        'it_technician',
        'general_technician',
    ]);
$__woRoles = array_map(static fn($r) => strtolower(trim((string) $r)), (array) ($user['role_codes'] ?? []));
$__singleRole = strtolower(trim((string) ($user['role'] ?? $user['user_role'] ?? '')));
if ($__singleRole !== '') { $__woRoles[] = $__singleRole; }
$__isStaffOrExec = $hasAllBranches || $canUpdateWorkOrder || (bool) array_intersect($__woRoles, ['system_admin', 'admin', 'super_admin', 'manager', 'executive', 'director', 'technician', 'tech', 'engineer', 'supervisor']);

$isExecReadOnly = (bool) array_intersect($woRoleCodes, [
    'executive',
    'exec',
    'director',
    'ceo',
    'gm',
    'general_manager',
    'vp',
]) && !array_intersect($woRoleCodes, [
    'system_admin',
    'it_technician',
    'general_technician',
]);
function can_edit_work_order_row(
    array $woRow,
    bool $canUpdateWorkOrder,
    bool $hasAllBranches,
    array $allowedBranchIds,
    string $currentUserId = ''
): bool {
    $actorId = trim((string) $currentUserId);
    $requesterId = trim((string) ($woRow['requester_user_id'] ?? $woRow['requester_id'] ?? $woRow['created_by'] ?? ''));
    $woStatus = strtolower(trim((string) ($woRow['status'] ?? '')));
    $hasStaffOrBranchAccess = (bool) $canUpdateWorkOrder && (
        (bool) $hasAllBranches
        || (trim((string) ($woRow['branch_id'] ?? '')) !== '' && in_array(trim((string) ($woRow['branch_id'] ?? '')), (array) $allowedBranchIds, true))
    );
    if ($hasStaffOrBranchAccess) {
        return true;
    }
    if ($actorId !== '' && $requesterId !== '' && hash_equals($actorId, $requesterId) && $woStatus === 'submitted') {
        return true;
    }
    return false;
}

/* WO_LIVE_BRANCH_SCOPE_START */
if ($userId !== '' && $orgId !== '') {
    try {
        $scopeStmt = $pdo->prepare(
            "SELECT scope_type, branch_id FROM user_branch_scopes WHERE user_id = :uid AND organization_id = :oid"
        );
        $scopeStmt->execute(['uid' => $userId, 'oid' => $orgId]);
        $scopeRows = $scopeStmt->fetchAll(PDO::FETCH_ASSOC);
                    $freshIds = array_map('strval', (array)($allowedBranchIds ?? []));
                    $freshAll = (bool)($hasAllBranches ?? false);
                    $rolePool = array_map('strtolower', (array)($__woRoles ?? $_SESSION['user_roles'] ?? []));
                    if (array_intersect($rolePool, ['system_admin', 'central_maint_mgr'])) {
                        $freshAll = true;
                    }
                    if (!empty($scopeRows)) {
                        foreach ($scopeRows as $sr) {
                            $stType = strtolower(trim((string)($sr['scope_type'] ?? '')));
                            if ($stType === 'all_branches' || $stType === 'all' || $stType === 'global') {
                                $freshAll = true;
                            }
                            $bVal = trim((string)($sr['branch_id'] ?? ''));
                            if ($bVal !== '' && !in_array($bVal, $freshIds, true)) {
                                $freshIds[] = $bVal;
                            }
                        }
                    }
                    $empBrStmt = $pdo->prepare(
                        "SELECT e.branch_id FROM users u LEFT JOIN employees e ON e.id = u.employee_id AND e.deleted_at IS NULL WHERE u.id = :uid AND u.organization_id = :oid AND u.deleted_at IS NULL LIMIT 1"
                    );
                    $empBrStmt->execute(['uid' => $userId, 'oid' => $orgId]);
                    $empBrId = trim((string)($empBrStmt->fetchColumn() ?? ''));
                    if ($empBrId !== '' && !in_array($empBrId, $freshIds, true)) {
                        $freshIds[] = $empBrId;
                    }
                    $hasAllBranches = $freshAll;
                    $allowedBranchIds = array_values(array_unique(array_filter($freshIds, static fn($v) => $v !== '')));
        $placeholders = [];
        $params = ['org' => $orgId];
        foreach ($allowedBranchIds as $idx => $bid) {
            $ph = ':br_' . $idx;
            $placeholders[] = $ph;
            $params['br_' . $idx] = $bid;
        }
    } catch (Throwable $e) {
        // fallback to session/user branch list
    }
}
/* WO_LIVE_BRANCH_SCOPE_END */
if ($hasAllBranches) {
    $bStmt = $pdo->prepare(
        'SELECT id, code, name FROM branches WHERE organization_id = :org AND deleted_at IS NULL ORDER BY code ASC'
    );
    $bStmt->execute(['org' => $orgId]);
    $branches = $bStmt->fetchAll();
} elseif (!empty($placeholders)) {
    $bStmt = $pdo->prepare(
        'SELECT id, code, name FROM branches WHERE organization_id = :org AND deleted_at IS NULL AND id IN (' . implode(',', $placeholders) . ') ORDER BY code ASC'
    );
    $bStmt->execute($params);
    $branches = $bStmt->fetchAll();
} else {
    $branches = [];
}
$branchMap = [];
foreach ($branches as $b) {
    $branchMap[(string) $b['id']] = (string) $b['code'] . ' - ' . (string) $b['name'];
}

$assets = [];
if (table_exists_wo($pdo, 'assets')) {
    $aCols = get_columns_wo($pdo, 'assets');
    $hasCatTable = table_exists_wo($pdo, 'asset_categories');
    $hasCatCol = isset($aCols['category_id']);
    $joinSql = '';
    $catCodeExpr = '';
    $catNameExpr = '';
    $domExpr = isset($aCols['service_domain']) ? "COALESCE(a.service_domain::text, 'general')" : "'general'";
    if ($hasCatTable && $hasCatCol) {
        $cCols = get_columns_wo($pdo, 'asset_categories');
        $joinSql = ' LEFT JOIN asset_categories ac ON ac.id = a.category_id';
        if (isset($cCols['deleted_at'])) {
            $joinSql .= ' AND ac.deleted_at IS NULL';
        }
        $catCodeExpr = isset($cCols['code']) ? "COALESCE(ac.code::text, '')" : '';
        $catNameExpr = isset($cCols['name']) ? "COALESCE(ac.name::text, '')" : '';
        if (isset($cCols['domain_type'])) {
    $domExpr = isset($aCols['service_domain']) ? "COALESCE(a.service_domain::text, 'general')" : "'general'";
        }
    }
    $codeCol = isset($aCols['asset_code']) ? 'a.asset_code::text' : 'NULL::text';
    $nameCol = isset($aCols['name']) ? 'a.name::text' : 'NULL::text';
    $baseLabelExpr = (isset($aCols['asset_code']) && isset($aCols['name']))
        ? "COALESCE(NULLIF(TRIM({$codeCol}), '') || ' - ' || NULLIF(TRIM({$nameCol}), ''), NULLIF(TRIM({$nameCol}), ''), NULLIF(TRIM({$codeCol}), ''), a.id::text)"
        : 'COALESCE(a.name::text, a.asset_code::text, a.id::text)';
    $labelExpr = ($hasCatTable && $hasCatCol)
        ? "CASE WHEN {$catNameExpr} <> '' THEN {$baseLabelExpr} || ' [' || {$catNameExpr} || ']' ELSE {$baseLabelExpr} END"
        : $baseLabelExpr;
    $bCol = isset($aCols['branch_id']) ? 'a.branch_id' : 'NULL::uuid AS branch_id';
    $aSql = "SELECT a.id, {$bCol}, {$domExpr} AS service_domain, {$catCodeExpr} AS category_code, {$catNameExpr} AS category_name, {$labelExpr} AS label FROM assets a{$joinSql} WHERE a.organization_id = :org";
    if (isset($aCols['deleted_at'])) {
        $aSql .= ' AND a.deleted_at IS NULL';
    }
    $aSql .= ' ORDER BY label ASC LIMIT 500';
    $aStmt = $pdo->prepare($aSql);
    $aStmt->execute(['org' => $orgId]);
    $assets = $aStmt->fetchAll();
}

$vehicles = [];
if (table_exists_wo($pdo, 'vehicles')) {
    $vCols = get_columns_wo($pdo, 'vehicles');
    $vParts = [];
    if (isset($vCols['plate_number']))  { $vParts[] = "NULLIF(TRIM(plate_number), '')"; }
    if (isset($vCols['license_plate'])) { $vParts[] = "NULLIF(TRIM(license_plate), '')"; }
    if (isset($vCols['vehicle_code']))  { $vParts[] = "NULLIF(TRIM(vehicle_code), '')"; }
    if (isset($vCols['name']))          { $vParts[] = "NULLIF(TRIM(name), '')"; }
    if (isset($vCols['brand']) && isset($vCols['model'])) {
        $vParts[] = "NULLIF(TRIM(COALESCE(brand, '') || ' ' || COALESCE(model, '')), '')";
    }
    $vParts[] = 'id::text';
    $vLabel = 'COALESCE(' . implode(', ', $vParts) . ')';

    $vbCol = isset($vCols['branch_id']) ? 'branch_id' : 'NULL::uuid AS branch_id';
    $vSql = "SELECT id, {$vbCol}, {$vLabel} AS label FROM vehicles";
    $vWhere = [];
    $vParams = [];
    if (isset($vCols['organization_id'])) { $vWhere[] = 'organization_id = :org'; $vParams['org'] = $orgId; }
    if (isset($vCols['deleted_at']))      { $vWhere[] = 'deleted_at IS NULL'; }
    if ($vWhere) { $vSql .= ' WHERE ' . implode(' AND ', $vWhere); }
    $vSql .= ' ORDER BY label ASC LIMIT 300';
    $vStmt = $pdo->prepare($vSql);
    $vStmt->execute($vParams);
    $vehicles = $vStmt->fetchAll();
}

$returnFilterQuery = array_filter([
    'branch_id'      => trim((string) ($_GET['branch_id'] ?? '')),
    'service_domain' => strtolower(trim((string) ($_GET['service_domain'] ?? ''))),
    'status'         => strtolower(trim((string) ($_GET['status'] ?? ''))),
    'priority'       => strtolower(trim((string) ($_GET['priority'] ?? ''))),
    'q'              => trim((string) ($_GET['q'] ?? '')),
    'machine_code'   => trim((string) ($_GET['machine_code'] ?? '')),
        'date_from'      => (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) ($_GET['date_from'] ?? ''))) ? trim((string) ($_GET['date_from'] ?? '')) : ''),
        'date_to'        => (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) ($_GET['date_to'] ?? ''))) ? trim((string) ($_GET['date_to'] ?? '')) : ''),
], static fn(string $val): bool => $val !== '');

// [CMMS_DRIVE_SYNC_ATTACHMENT_POST]
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'sync_drive_attachment') {
    if (function_exists('verify_csrf')) { verify_csrf(); }
    $syncAttId = trim((string) ($_POST['attachment_id'] ?? ''));
    $syncRoles = array_values(array_unique(array_filter(array_map(
        static fn($r) => strtolower(trim((string) $r)),
        array_merge((array) ($user['role_codes'] ?? []), (array) ($_SESSION['user_roles'] ?? []), [$user['role'] ?? $_SESSION['user_role'] ?? ''])
    ))));
    $syncActor = is_array($user ?? null) ? $user : ['id' => $_SESSION['user_id'] ?? null];
    if (!function_exists('cmms_drive_handle_sync_post') || !function_exists('cmms_drive_upload_attachment_real')) {
        $flash = ['type' => 'danger', 'msg' => 'ระบบซิงก์ Google Drive ยังไม่พร้อมใช้งาน'];
    } else {
        $res = cmms_drive_handle_sync_post($pdo, $syncActor, $syncAttId, 'cmms_drive_upload_attachment_real', $syncRoles);
        if (!empty($res['ok'])) {
            $flash = ['type' => 'success', 'msg' => 'ซิงก์ไฟล์ขึ้น Google Drive สำเร็จ (' . ($res['drive_file_id'] ?? '') . ')'];
        } else {
            $errCode = (string) ($res['error'] ?? $res['status'] ?? 'sync_failed');
            $flash = ['type' => 'danger', 'msg' => 'ซิงก์ไฟล์ขึ้น Google Drive ไม่สำเร็จ: ' . $errCode];
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? 'create_wo');

    try {
        if ($action === 'create_wo') {
            $branchId = trim((string) ($_POST['branch_id'] ?? ''));
            $serviceDomain = strtolower(trim((string) ($_POST['service_domain'] ?? 'it')));
            $priority = strtolower(trim((string) ($_POST['priority'] ?? 'normal')));
            $woType = strtolower(trim((string) ($_POST['wo_type'] ?? 'corrective')));
            $title = trim((string) ($_POST['title'] ?? ''));
            $rawDescription = trim((string) ($_POST['description'] ?? ''));
            $manualMachineInfo = trim((string) ($_POST['manual_machine_info'] ?? ''));
            $manualLocationInfo = trim((string) ($_POST['manual_location_info'] ?? ''));
            $selectedAssetId = trim((string) ($_POST['asset_id'] ?? ''));
            $selectedVehicleId = trim((string) ($_POST['vehicle_id'] ?? ''));

            if ($branchId === '' || !isset($branchMap[$branchId])) {
                throw new RuntimeException('กรุณาเลือกสาขาที่แจ้งซ่อมให้ถูกต้อง');
            }
            if (!isset($domainOptions[$serviceDomain])) {
                $serviceDomain = 'facility';
            }
            if (!isset($priorityOptions[$priority])) {
                $priority = 'normal';
            }
            if (!in_array($woType, ['corrective', 'preventive', 'inspection', 'request'], true)) {
                $woType = 'corrective';
            }
            if ($title === '') {
                throw new RuntimeException('กรุณากรอกหัวข้อปัญหา');
            }

            $assetId = null;
            $vehicleId = null;
            if ($serviceDomain === 'fleet') {
                $vehicleId = $selectedVehicleId !== '' ? $selectedVehicleId : null;
            } else {
                $assetId = $selectedAssetId !== '' ? $selectedAssetId : null;
            }

            $detailParts = [];
            if ($manualMachineInfo !== '') {
                $detailParts[] = "ข้อมูลเครื่อง/ทะเบียน (หน้างาน): {$manualMachineInfo}";
            }
            if ($manualLocationInfo !== '') {
                $detailParts[] = "จุดที่ตั้ง/จุดติดตั้ง: {$manualLocationInfo}";
            }
            if ($rawDescription !== '') {
                $detailParts[] = $rawDescription;
            }
            $fullDescription = $detailParts ? implode("\n", $detailParts) : null;

            $woNumber = 'WO-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));

            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            /* USER_MACHINE_REGISTRY_LOGIC_START */
require_once __DIR__ . '/includes/asset_registry.php';

$saveToRegistry = !empty($_POST['save_machine_to_registry']) && (string)$_POST['save_machine_to_registry'] === '1';
if ($saveToRegistry && ($assetId === null || $assetId === '') && $manualMachineInfo !== '' && isset($pdo) && $pdo instanceof PDO) {
    $orgVal = isset($orgId) ? (string)$orgId : (string)($_SESSION['cmms_user']['organization_id'] ?? '');
    $brVal  = isset($branchId) ? (string)$branchId : (string)($_POST['branch_id'] ?? '');
    $domVal = isset($serviceDomain) ? strtolower((string)$serviceDomain) : strtolower((string)($_POST['service_domain'] ?? 'it'));

    $locIdResolved = null;
    if ($brVal !== '' && function_exists('table_exists_wo') && table_exists_wo($pdo, 'locations')) {
        $stLoc = $pdo->prepare("SELECT id FROM locations WHERE branch_id = :br AND deleted_at IS NULL ORDER BY created_at ASC LIMIT 1");
        $stLoc->execute([':br' => $brVal]);
        $foundLoc = $stLoc->fetchColumn();
        if ($foundLoc) {
            $locIdResolved = (string)$foundLoc;
        }
    }

    $locRaw = trim((string)($_POST['location_detail'] ?? $_POST['manual_location'] ?? $manualLocationInfo ?? ''));
    $descRaw = (string)($fullDescription ?? $description ?? $_POST['description'] ?? '');
    $titleRaw = (string)($title ?? $_POST['title'] ?? '');
    $woRef = (string)($woNumber ?? '');

    if ($orgVal !== '' && $brVal !== '' && function_exists('table_exists_wo') && table_exists_wo($pdo, 'assets')) {
        $resolvedAid = findOrCreateAssetFromWorkOrder(
            $pdo,
            [
                'save_machine_to_registry' => '1',
                'asset_code'               => $manualMachineInfo,
                'serial_number'            => $manualMachineInfo,
                'title'                    => $titleRaw,
                'description'              => $descRaw,
            ],
            $orgVal,
            $brVal,
            $locIdResolved,
            $domVal,
            $woRef
        );

        if ($resolvedAid !== null && $resolvedAid !== '') {
            $assetId = $resolvedAid;
            if ($locRaw !== '') {
                $updNote = $pdo->prepare("
                    UPDATE assets
                    SET notes = CASE
                        WHEN notes IS NULL OR notes = '' THEN :note
                        WHEN POSITION(:note_chk IN notes) > 0 THEN notes
                        ELSE notes || ' | ' || :note
                    END,
                    updated_at = NOW()
                    WHERE id = :id
                ");
                $updNote->execute([
                    ':note'     => 'Location: ' . $locRaw,
                    ':note_chk' => $locRaw,
                    ':id'       => $assetId,
                ]);
            }
        }
    }
}
/* USER_MACHINE_REGISTRY_LOGIC_END */
$issueSelection = cmms_resolve_issue_selection($pdo, $_POST);
if ($issueSelection['error'] !== null) {
    throw new RuntimeException($issueSelection['error']);
}
if (!empty($issueSelection['issue_title_snapshot']) && trim((string)($title ?? '')) === '') {
    $title = $issueSelection['issue_title_snapshot'];
}

            $insSql = 'INSERT INTO work_orders (
                organization_id, branch_id, requester_user_id, asset_id, vehicle_id,
                wo_number, service_domain, wo_type, priority, status, title, description,
                issue_template_id, issue_title_snapshot
            ) VALUES (
                :org_id, :branch_id, :req_uid, :asset_id, :vehicle_id,
                :wo_number, :domain, :wo_type, :priority, :status, :title, :description,
                :issue_template_id, :issue_title_snapshot
            ) RETURNING id';

            $insStmt = $pdo->prepare($insSql);
            $insStmt->execute([
                'org_id'      => $orgId,
                'branch_id'   => $branchId,
                'req_uid'     => $userId !== '' ? $userId : null,
                'asset_id'    => $assetId,
                'vehicle_id'  => $vehicleId,
                'wo_number'   => $woNumber,
                'domain'      => $serviceDomain,
                'wo_type'     => $woType,
                'priority'    => $priority,
                'status'      => 'submitted',
                'title'       => $title,
                'description' => $fullDescription,
                        'issue_template_id' => $issueSelection['issue_template_id'],
                        'issue_title_snapshot' => $issueSelection['issue_title_snapshot'],
            ]);
            $woId = (string) $insStmt->fetchColumn();

            $savedAttachments = [];
            if (function_exists('cmms_save_work_order_attachments') && !empty($_FILES['attachments'])) {
                $savedAttachments = cmms_save_work_order_attachments(
                    $pdo,
                    $orgId,
                    $woId,
                    $userId !== '' ? $userId : null,
                    $_FILES['attachments'],
                    'report'
                );
            }

            if (table_exists_wo($pdo, 'work_order_status_logs')) {
                $logCols = get_columns_wo($pdo, 'work_order_status_logs');
                if (isset($logCols['to_status'])) {
                    $pdo->prepare(
                        'INSERT INTO work_order_status_logs (work_order_id, from_status, to_status, changed_by, comment)
                         VALUES (:wo_id, NULL, :to_st, :uid, :note)'
                    )->execute([
                        'wo_id' => $woId,
                        'to_st' => 'submitted',
                        'uid'   => $userId !== '' ? $userId : null,
                        'note'  => 'สร้างใบแจ้งซ่อมใหม่',
                    ]);
                }
            }

            $pdo->commit();

            write_audit($orgId, $branchId, $userId !== '' ? $userId : null, 'work_order.created', 'work_orders', $woId, [], [
                'wo_number'      => $woNumber,
                'service_domain' => $serviceDomain,
                'priority'       => $priority,
                'title'          => $title,
                'machine_info'   => $manualMachineInfo,
                'location_info'  => $manualLocationInfo,
                'attachments'    => count($savedAttachments),
            ]);

            $branchLabel = $branchMap[$branchId] ?? $branchId;
            $baseUrl = detect_public_base_url_wo();
            $lineText = "🛠️ แจ้งซ่อมใหม่: {$woNumber}\n"
                . "สาขา: {$branchLabel}\n"
                . "สายงาน: " . ($domainOptions[$serviceDomain] ?? strtoupper($serviceDomain)) . "\n"
                . "ความเร่งด่วน: " . ($priorityOptions[$priority] ?? $priority) . "\n"
                . "หัวข้อ: {$title}\n"
                . ($manualMachineInfo !== '' ? "เครื่อง/ทะเบียน: {$manualMachineInfo}\n" : '')
                . ($manualLocationInfo !== '' ? "จุดที่ตั้ง: {$manualLocationInfo}\n" : '')
                . ($rawDescription !== '' ? "รายละเอียด: {$rawDescription}\n" : '')
                . ($savedAttachments ? "ไฟล์แนบ: " . count($savedAttachments) . " ไฟล์\n" : '')
                . "ผู้แจ้ง: {$actorName}";

            $pushResults = notify_work_order_to_line_groups($orgId, $branchId, $serviceDomain, $lineText);
        if (function_exists('notify_assignee_users_by_domain_branch')) {
            notify_assignee_users_by_domain_branch($orgId, $branchId, $serviceDomain, $lineText, $userId !== '' ? [$userId] : []);
        }
            $sentOk = count(array_filter($pushResults, static fn(array $r): bool => !empty($r['ok'])));
            $sentTotal = count($pushResults);

            if ($userId !== '' && function_exists('notify_user_by_id_line')) {
                $reqMsg = function_exists('build_requester_wo_created_message')
                    ? build_requester_wo_created_message([
                        'wo_number'      => $woNumber,
                        'title'          => $title,
                        'branch_name'    => $branchLabel,
                        'service_domain' => $domainOptions[$serviceDomain] ?? strtoupper($serviceDomain),
                        'priority'       => $priorityOptions[$priority] ?? $priority,
                        'asset_label'    => $manualMachineInfo,
                        'detail_url'     => $baseUrl . '/work_orders.php',
                    ])
                    : "✅ รับเรื่องแจ้งซ่อม {$woNumber} เรียบร้อยแล้ว ({$title})";
                notify_user_by_id_line($orgId, $userId, $reqMsg);
            }

            if ($sentTotal > 0) {
                $lineNotifySummary = "ส่งแจ้งเตือนกลุ่ม LINE แล้ว {$sentOk}/{$sentTotal} กลุ่ม";
            } else {
                $lineNotifySummary = "บันทึกใบแจ้งซ่อมแล้ว (ยังไม่ได้ผูกกลุ่ม LINE สำหรับสายงาน/สาขานี้)";
            }

            $_SESSION['wo_flash'] = [
                'type' => 'success',
                'msg'  => "สร้างใบแจ้งซ่อม {$woNumber} เรียบร้อยแล้ว — {$lineNotifySummary}",
            ];
            redirect_self_wo($returnFilterQuery);
        } elseif ($action === 'accept_work_order') {
    $woId = trim((string) ($_POST['work_order_id'] ?? $_POST['id'] ?? ''));
    if ($woId === '') {
        $_SESSION['wo_flash'] = ['type' => 'danger', 'msg' => 'ไม่พบรหัสใบแจ้งซ่อมที่ต้องการรับงาน'];
    } elseif ($isExecReadOnly || !$canUpdateWorkOrder) {
        $_SESSION['wo_flash'] = ['type' => 'danger', 'msg' => 'ไม่มีสิทธิ์กดรับงานใบแจ้งซ่อม'];
    } else {
        try {
            $actorUserId = trim((string) ($currentUserId ?? $userId ?? $user['id'] ?? ''));
            $actorEmpId  = trim((string) ($user['employee_id'] ?? $currentEmployeeId ?? ''));
            $stmt = $pdo->prepare('SELECT * FROM work_orders WHERE id::text = :id LIMIT 1');
            $stmt->execute([':id' => $woId]);
            $woRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$woRow) {
                throw new RuntimeException('ไม่พบใบแจ้งซ่อมที่ต้องการรับงาน');
            }
            $woBranchId = trim((string) ($woRow['branch_id'] ?? ''));
            if (!$hasAllBranches && ($woBranchId === '' || !in_array($woBranchId, (array) $allowedBranchIds, true))) {
                throw new RuntimeException('ใบแจ้งซ่อมอยู่นอกขอบเขตสาขาที่ได้รับสิทธิ์');
            }
            $curStatus = strtolower(trim((string) ($woRow['status'] ?? '')));
            $curAssignee = trim((string) ($woRow['assigned_user_id'] ?? $woRow['assigned_to'] ?? ''));
            if (!in_array($curStatus, ['submitted', 'assigned'], true) || $curAssignee !== '') {
                throw new RuntimeException('ใบแจ้งซ่อมนี้ถูกดำเนินการหรือมีผู้รับงานแล้ว');
            }

            $existingCols = table_exists_wo($pdo, 'work_orders') ? get_columns_wo($pdo, 'work_orders') : [];

            $setParts = ["status = 'in_progress'"];
            $params = [':id' => (string) $woRow['id']];
            if (isset($existingCols['assigned_user_id']) && $actorUserId !== '') {
                $setParts[] = 'assigned_user_id = :assigned_user_id';
                $params[':assigned_user_id'] = $actorUserId;
            }
            if (isset($existingCols['assigned_employee_id']) && $actorEmpId !== '') {
                $setParts[] = 'assigned_employee_id = :assigned_employee_id';
                $params[':assigned_employee_id'] = $actorEmpId;
            }
            if (isset($existingCols['assigned_at'])) {
                $setParts[] = 'assigned_at = COALESCE(assigned_at, NOW())';
            }
            if (isset($existingCols['started_at'])) {
                $setParts[] = 'started_at = COALESCE(started_at, NOW())';
            }
            if (isset($existingCols['updated_at'])) {
                $setParts[] = 'updated_at = NOW()';
            }

            $issueSelection = cmms_resolve_issue_selection($pdo, $_POST);
if ($issueSelection['error'] !== null) {
    throw new RuntimeException($issueSelection['error']);
}
if (!empty($issueSelection['issue_title_snapshot']) && trim((string)($title ?? '')) === '') {
    $title = $issueSelection['issue_title_snapshot'];
}
$pdo->beginTransaction();
            $upd = $pdo->prepare('UPDATE work_orders SET ' . implode(', ', $setParts) . ' WHERE id::text = :id');
            $upd->execute($params);

            if (table_exists_wo($pdo, 'work_order_status_logs')) {
                $logCols = get_columns_wo($pdo, 'work_order_status_logs');
                if (isset($logCols['to_status'])) {
                    $pdo->prepare(
                        'INSERT INTO work_order_status_logs (work_order_id, from_status, to_status, changed_by, comment)
                         VALUES (:wo_id, :from_st, :to_st, :uid, :note)'
                    )->execute([
                        'wo_id'   => (string) $woRow['id'],
                        'from_st' => $curStatus !== '' ? $curStatus : 'submitted',
                        'to_st'   => 'in_progress',
                        'uid'     => $actorUserId !== '' ? $actorUserId : null,
                        'note'    => "รับงานโดย {$actorName}",
                    ]);
                }
            }
            $pdo->commit();

            try {
                $accWoNum = (string) ($woRow['wo_number'] ?? $woId);
                $accTitle = (string) ($woRow['title'] ?? '-');
                $accBranchId = (string) ($woRow['branch_id'] ?? '');
                $accDomain = (string) ($woRow['service_domain'] ?? '');
                $acceptMsg = "🛠️ รับงานใบแจ้งซ่อม {$accWoNum}\n"
                    . "หัวข้อ: {$accTitle}\n"
                    . "สถานะ: กำลังซ่อม (In Progress)\n"
                    . "ผู้รับงาน: {$actorName}";

                if (function_exists('notify_work_order_to_line_groups')) {
                    $grpRes = notify_work_order_to_line_groups($orgId, $accBranchId, $accDomain, $acceptMsg);
                    if (is_array($grpRes)) {
                        foreach ($grpRes as $item) {
                            if (is_array($item) && empty($item['ok']) && empty($item['skipped'])) {
                                error_log('accept_work_order group LINE failed: ' . json_encode($item, JSON_UNESCAPED_UNICODE));
                            }
                        }
                    }
                }
                if (function_exists('notify_assignee_users_by_domain_branch')) {
                    $accReqUid = trim((string) ($woRow['requester_user_id'] ?? $woRow['requester_id'] ?? $woRow['requester_uid'] ?? $woRow['user_id'] ?? $woRow['created_by'] ?? ''));
                    $accSkipIds = array_values(array_filter([$accReqUid, $actorUserId], static fn($v) => is_string($v) && $v !== ''));
                    notify_assignee_users_by_domain_branch($orgId, $accBranchId, $accDomain, $acceptMsg, $accSkipIds);
                }
                $accReqUid = trim((string) ($woRow['requester_user_id'] ?? $woRow['requester_id'] ?? $woRow['requester_uid'] ?? ''));
                if ($accReqUid !== '' && (function_exists('notify_user_by_id_line_flex') || function_exists('notify_user_by_id_line'))) {
                    $baseUrl = function_exists('detect_public_base_url_wo') ? detect_public_base_url_wo() : '';
                    $accTargetWoId = trim((string) ($woRow['id'] ?? $woId));
                    $accDetailUrl = ($baseUrl !== '' ? $baseUrl : '') . '/work_orders.php' . ($accTargetWoId !== '' ? ('?wo_id=' . rawurlencode($accTargetWoId)) : '');
                    $accFlexPayload = [
                        'wo_number'    => $accWoNum,
                        'title'        => $accTitle,
                        'status_label' => 'กำลังซ่อม (In Progress)',
                        'actor_name'   => $actorName,
                        'detail_url'   => $accDetailUrl,
                    ];
                    $accReqMsg = function_exists('build_requester_wo_status_message')
                        ? build_requester_wo_status_message($accFlexPayload)
                        : $acceptMsg;
                    if (function_exists('notify_user_by_id_line_flex') && function_exists('build_requester_wo_status_flex')) {
                        $reqRes = notify_user_by_id_line_flex(
                            $orgId,
                            $accReqUid,
                            build_requester_wo_status_flex($accFlexPayload),
                            "อัปเดตสถานะใบแจ้งซ่อม {$accWoNum}: กำลังซ่อม (In Progress)",
                            $accReqMsg
                        );
                    } else {
                        $reqRes = notify_user_by_id_line($orgId, $accReqUid, $accReqMsg);
                    }
                    if (is_array($reqRes) && empty($reqRes['ok']) && empty($reqRes['skipped'])) {
                        error_log('accept_work_order requester LINE failed: ' . json_encode($reqRes, JSON_UNESCAPED_UNICODE));
                    }
                }
            } catch (Throwable $lineErr) {
                error_log('accept_work_order LINE notify error: ' . $lineErr->getMessage());
            }
            $_SESSION['wo_flash'] = [
                'type' => 'success',
                'msg'  => 'รับงานใบแจ้งซ่อม ' . (string) ($woRow['wo_number'] ?? $woId) . ' โดย ' . $actorName . ' และเปลี่ยนสถานะเป็นกำลังซ่อม (In Progress) เรียบร้อยแล้ว',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['wo_flash'] = ['type' => 'danger', 'msg' => $e->getMessage()];
        }
    }
    redirect_self_wo($returnFilterQuery);
}

if ($action === 'decide_cost_approval') {
    if (!function_exists('can_approve_work_order_cost_row')) {
        function can_approve_work_order_cost_row(array $woRow, bool $canApprove, bool $hasAllBranches, array $allowedBranchIds): bool {
            if (!$canApprove) { return false; }
            if ($hasAllBranches) { return true; }
            $bid = trim((string) ($woRow['branch_id'] ?? ''));
            return $bid !== '' && in_array($bid, $allowedBranchIds, true);
        }
    }
    $canApproveWorkOrderCost = (bool) ($canApproveWorkOrderCost ?? false) || (bool) array_intersect($woRoleCodes ?? [], ['system_admin', 'central_maint_mgr', 'regional_manager', 'branch_manager', 'executive', 'executive_auditor', 'exec', 'director', 'ceo', 'gm', 'general_manager', 'vp']);
    $woId = trim((string) ($_POST['wo_id'] ?? ''));
    $rawDecision = strtolower(trim((string) ($_POST['decision'] ?? $_POST['cost_decision'] ?? '')));
if (in_array($rawDecision, ['approve', 'approved', 'ok', 'yes'], true)) {
    $decision = 'approve';
} elseif (in_array($rawDecision, ['reject_cost', 'cost_rejected', 'reject', 'rejected', 'not_approved'], true)) {
    $decision = 'reject_cost';
} elseif (in_array($rawDecision, ['revise', 'revision', 'revision_requested'], true)) {
    $decision = 'revise';
} else {
    $decision = $rawDecision;
}
    $approvalNote = trim((string) ($_POST['approval_note'] ?? ''));
    if ($woId === '') { throw new RuntimeException('ไม่พบรหัสใบแจ้งซ่อม'); }
    if (!in_array($decision, ['approve', 'revise', 'reject_cost'], true)) { throw new RuntimeException('ตัวเลือกการพิจารณาค่าใช้จ่ายไม่ถูกต้อง'); }
    if (in_array($decision, ['revise', 'reject_cost'], true) && $approvalNote === '') { throw new RuntimeException('กรุณาระบุเหตุผลหรือหมายเหตุการพิจารณาค่าใช้จ่าย'); }
    $curStmt = $pdo->prepare('SELECT * FROM work_orders WHERE id::text = :id AND organization_id::text = :org AND deleted_at IS NULL LIMIT 1');
    $curStmt->execute(['id' => $woId, 'org' => $orgId]);
    $woRow = $curStmt->fetch(PDO::FETCH_ASSOC);
    if (!$woRow) { throw new RuntimeException('ไม่พบใบแจ้งซ่อม'); }
    if (!can_approve_work_order_cost_row($woRow, $canApproveWorkOrderCost, $hasAllBranches, $allowedBranchIds)) {
        throw new RuntimeException('ไม่มีสิทธิ์อนุมัติค่าใช้จ่ายของใบแจ้งซ่อมนี้หรืออยู่นอกขอบเขตสาขาที่ได้รับสิทธิ์');
    }
    $currentCost = 0.0;
    foreach (['total_cost', 'repair_cost', 'actual_cost', 'cost'] as $cCol) {
        if (isset($woRow[$cCol]) && is_numeric($woRow[$cCol])) {
            $currentCost = round((float) $woRow[$cCol], 2);
            break;
        }
    }
    if ($currentCost <= 0) { throw new RuntimeException('ใบแจ้งซ่อมนี้ยังไม่มีรายการค่าใช้จ่ายที่ต้องพิจารณา'); }
    $curStatus = strtolower(trim((string) ($woRow['status'] ?? 'submitted')));
    $actorId = trim((string) ($userId ?? $user['id'] ?? ''));
    $decisionTag = match ($decision) {
        'approve'     => 'cost_approved',
        'reject_cost' => 'cost_rejected',
        default       => 'cost_revision_requested',
    };
    $decisionLabel = match ($decision) {
        'approve'     => 'อนุมัติค่าใช้จ่ายแล้ว',
        'reject_cost' => 'ไม่อนุมัติงบประมาณ',
        default       => 'ขอทบทวนค่าใช้จ่าย',
    };
    $logNote = "[$decisionTag] $decisionLabel (" . number_format($currentCost, 2) . " บาท)" . ($approvalNote !== '' ? " — $approvalNote" : '');
    $woCols = function_exists('get_columns_wo') ? get_columns_wo($pdo, 'work_orders') : [];
    $prevApprovedBy = (string) ($woRow['approved_by_user_id'] ?? '');

    $pdo->beginTransaction();
    try {
        if ($decision === 'approve' && isset($woCols['approved_by_user_id']) && $actorId !== '') {
            $pdo->prepare('UPDATE work_orders SET approved_by_user_id = :uid, updated_at = NOW() WHERE id::text = :id')
                ->execute(['uid' => $actorId, 'id' => (string) $woRow['id']]);
        } else {
            $pdo->prepare('UPDATE work_orders SET updated_at = NOW() WHERE id::text = :id')
                ->execute(['id' => (string) $woRow['id']]);
        }
        if (table_exists_wo($pdo, 'work_order_status_logs')) {
            $logCols = get_columns_wo($pdo, 'work_order_status_logs');
            if (isset($logCols['to_status'])) {
                $insLogSql = 'INSERT INTO work_order_status_logs (work_order_id, from_status, to_status, changed_by, comment';
                $insLogVals = 'VALUES (:wo_id, :from_st, :to_st, :uid, :note';
                $logParams = ['wo_id' => (string) $woRow['id'], 'from_st' => $curStatus, 'to_st' => $curStatus, 'uid' => $actorId !== '' ? $actorId : null, 'note' => $logNote];
                if (isset($logCols['total_cost'])) {
                    $insLogSql .= ', total_cost';
                    $insLogVals .= ', :log_cost';
                    $logParams['log_cost'] = $currentCost;
                }
                $insLogSql .= ') ' . $insLogVals . ')';
                $pdo->prepare($insLogSql)->execute($logParams);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }

    $auditAction = match ($decision) {
        'approve'     => 'work_order.cost_approved',
        'reject_cost' => 'work_order.cost_rejected',
        default       => 'work_order.cost_revision_requested',
    };
    $auditState = match ($decision) {
        'approve'     => 'approved',
        'reject_cost' => 'rejected',
        default       => 'revision_requested',
    };
    $oldAudit = ['cost_decision_state' => 'pending', 'total_cost' => $currentCost];
    $newAudit = [
        'cost_decision_state' => $auditState,
        'decision'            => $decision,
        'total_cost'          => $currentCost,
        'approval_note'       => $approvalNote !== '' ? $approvalNote : null,
    ];
    if ($decision === 'approve' && isset($woCols['approved_by_user_id']) && $actorId !== '') {
        $oldAudit['approved_by_user_id'] = $prevApprovedBy !== '' ? $prevApprovedBy : null;
        $newAudit['approved_by_user_id'] = $actorId;
    }

    if (function_exists('write_audit')) {
        write_audit(
            $orgId,
            (string) ($woRow['branch_id'] ?? ''),
            $actorId !== '' ? $actorId : null,
            $auditAction,
            'work_orders',
            (string) $woRow['id'],
            $oldAudit,
            array_filter($newAudit, static fn($v) => $v !== null)
        );
    }

        if (function_exists('notify_cost_approval_decided')) {
        try {
            $notifyOrgId = (string) ($woRow['organization_id'] ?? $orgId ?? '');
            $notifyWoData = $woRow;
            $notifyWoData['total_cost'] = $currentCost;
            $notifyActor = (string) ($user['full_name'] ?? $user['name'] ?? $user['username'] ?? 'ผู้พิจารณา');
            $focusUrl = function_exists('detect_public_base_url_wo')
                ? (detect_public_base_url_wo() . '/work_orders.php?wo_id=' . urlencode((string) ($woRow['id'] ?? $woId)) . '&focus_approval=1')
                : '';
            notify_cost_approval_decided($notifyOrgId, $notifyWoData, $decision, $approvalNote, $focusUrl, $notifyActor);
        } catch (Throwable $notifyErr) {
            error_log('[COST_APPROVAL_DECIDE_LINE_NOTIFY] ' . $notifyErr->getMessage());
        }
    }
    $_SESSION['wo_flash'] = ['type' => 'success', 'msg' => "$decisionLabel สำหรับใบแจ้งซ่อม {$woRow['wo_number']} เรียบร้อยแล้ว"];
    redirect_self_wo();
}

if ($action === 'update_status') {
    $woId = trim((string) ($_POST['wo_id'] ?? ''));
    $newStatus = strtolower(trim((string) ($_POST['status'] ?? '')));
    $rawCost = trim((string) ($_POST['total_cost'] ?? ''));
    $repairNote = trim((string) ($_POST['repair_note'] ?? ''));

    if (!isset($statusOptions[$newStatus])) {
        throw new RuntimeException('สถานะที่เลือกไม่ถูกต้อง');
    }

    $hasCostInput = ($rawCost !== '');
    $parsedCost = 0.0;
    if ($hasCostInput) {
        if (!is_numeric($rawCost) || (float) $rawCost < 0) {
            throw new RuntimeException('ค่าซ่อมต้องเป็นตัวเลขที่ไม่ติดลบ');
        }
        $parsedCost = round((float) $rawCost, 2);
    }

    $curStmt = $pdo->prepare(
        'SELECT * FROM work_orders WHERE id::text = :id AND organization_id::text = :org AND deleted_at IS NULL LIMIT 1'
    );
    $curStmt->execute(['id' => $woId, 'org' => $orgId]);
    $woRow = $curStmt->fetch(PDO::FETCH_ASSOC);
    if (!$woRow) {
        throw new RuntimeException('ไม่พบใบแจ้งซ่อม');
    }

    if ($isExecReadOnly || !can_edit_work_order_row($woRow, $canUpdateWorkOrder, $hasAllBranches, $allowedBranchIds, (string) (trim((string) ($currentUserId ?? $userId ?? $user['id'] ?? ''))))) {
        throw new RuntimeException('ไม่มีสิทธิ์อัปเดตสถานะใบแจ้งซ่อมรายการนี้หรืออยู่นอกขอบเขตสาขาที่ได้รับสิทธิ์');
    }
    if (strtolower(trim((string) ($woRow['status'] ?? ''))) === 'closed' && !in_array('system_admin', array_map('strtolower', (array) ($woRoleCodes ?? [])), true)) {
        throw new RuntimeException('ใบแจ้งซ่อมที่ปิดงานแล้วไม่สามารถเปลี่ยนสถานะซ้ำได้');
    }

    $woCols = table_exists_wo($pdo, 'work_orders') ? get_columns_wo($pdo, 'work_orders') : [];
    $oldStatus = (string) ($woRow['status'] ?? 'submitted');
    $setClauses = ['status = :st', 'updated_at = NOW()'];
    $updParams = [
        'st' => $newStatus,
        'id' => (string) $woRow['id'],
    ];

    if ($newStatus === 'in_progress' && isset($woCols['started_at'])) {
        $setClauses[] = 'started_at = COALESCE(started_at, NOW())';
    } elseif ($newStatus === 'completed' && isset($woCols['completed_at'])) {
        $setClauses[] = 'completed_at = COALESCE(completed_at, NOW())';
    } elseif ($newStatus === 'closed' && isset($woCols['closed_at'])) {
        $setClauses[] = 'closed_at = COALESCE(closed_at, NOW())';
    }

    if ($hasCostInput) {
        foreach (['total_cost', 'repair_cost', 'actual_cost', 'cost'] as $costCol) {
            if (isset($woCols[$costCol])) {
                $paramKey = 'cost_' . $costCol;
                $setClauses[] = "{$costCol} = :{$paramKey}";
                $updParams[$paramKey] = $parsedCost;
            }
        }
    }

    if ($repairNote !== '') {
        foreach (['repair_note', 'resolution_note', 'work_note', 'remarks'] as $noteCol) {
            if (isset($woCols[$noteCol])) {
                $paramKey = 'note_' . $noteCol;
                $setClauses[] = "{$noteCol} = :{$paramKey}";
                $updParams[$paramKey] = $repairNote;
            }
        }
    }

    $logParts = ["อัปเดตสถานะโดย {$actorName}"];
    if ($hasCostInput) {
        $logParts[] = 'ค่าซ่อม: ' . number_format($parsedCost, 2) . ' บาท';
    }
    if ($repairNote !== '') {
        $logParts[] = "รายละเอียด/อะไหล่: {$repairNote}";
    }
    $combinedLogNote = implode(' | ', $logParts);

    $issueSelection = cmms_resolve_issue_selection($pdo, $_POST);
if ($issueSelection['error'] !== null) {
    throw new RuntimeException($issueSelection['error']);
}
if (!empty($issueSelection['issue_title_snapshot']) && trim((string)($title ?? '')) === '') {
    $title = $issueSelection['issue_title_snapshot'];
}
$pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE work_orders SET ' . implode(', ', $setClauses) . ' WHERE id::text = :id')
            ->execute($updParams);

        if (table_exists_wo($pdo, 'work_order_status_logs')) {
            $logCols = get_columns_wo($pdo, 'work_order_status_logs');
            if (isset($logCols['to_status'])) {
                $insLogSql = 'INSERT INTO work_order_status_logs (work_order_id, from_status, to_status, changed_by, comment';
                $insLogVals = 'VALUES (:wo_id, :from_st, :to_st, :uid, :note';
                $logParams = [
                    'wo_id'   => (string) $woRow['id'],
                    'from_st' => $oldStatus,
                    'to_st'   => $newStatus,
                    'uid'     => $userId !== '' ? $userId : null,
                    'note'    => $combinedLogNote,
                ];
                if (isset($logCols['total_cost']) && $hasCostInput) {
                    $insLogSql .= ', total_cost';
                    $insLogVals .= ', :log_cost';
                    $logParams['log_cost'] = $parsedCost;
                }
                $insLogSql .= ') ' . $insLogVals . ')';
                $pdo->prepare($insLogSql)->execute($logParams);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if (strtolower(trim((string) ($_POST['cost_request_mode'] ?? ''))) === 'request_approval') {
        if (table_exists_wo($pdo, 'work_order_status_logs')) {
            $reqLogCols = get_columns_wo($pdo, 'work_order_status_logs');
            if (isset($reqLogCols['to_status'])) {
                $reqCostVal = $hasCostInput ? $parsedCost : (float) ($woRow['total_cost'] ?? $woRow['repair_cost'] ?? $woRow['actual_cost'] ?? $woRow['cost'] ?? 0);
                $reqNoteText = '[cost_approval_requested] ส่งขออนุมัติค่าใช้จ่าย (' . number_format($reqCostVal, 2) . ' บาท)' . ($repairNote !== '' ? ' — ' . $repairNote : '');
                $reqSql = 'INSERT INTO work_order_status_logs (work_order_id, from_status, to_status, changed_by, comment';
                $reqVals = 'VALUES (:wo_id, :from_st, :to_st, :uid, :note';
                $reqParams = ['wo_id' => (string) $woRow['id'], 'from_st' => $oldStatus, 'to_st' => $newStatus, 'uid' => $userId !== '' ? $userId : null, 'note' => $reqNoteText];
                if (isset($reqLogCols['total_cost']) && $reqCostVal > 0) { $reqSql .= ', total_cost'; $reqVals .= ', :log_cost'; $reqParams['log_cost'] = $reqCostVal; }
                $reqSql .= ') ' . $reqVals . ')';
                $pdo->prepare($reqSql)->execute($reqParams);
            }
        }
        if (function_exists('notify_cost_approval_requested')) {
            try {
                $notifyOrgId = (string) ($woRow['organization_id'] ?? $orgId ?? '');
                $notifyWoData = $woRow;
                $resolvedReqCost = $hasCostInput ? $parsedCost : (float) ($woRow['total_cost'] ?? $woRow['repair_cost'] ?? $woRow['actual_cost'] ?? $woRow['cost'] ?? 0);
                if ($resolvedReqCost > 0) { $notifyWoData['total_cost'] = $resolvedReqCost; }
                if ($repairNote !== '') { $notifyWoData['repair_note'] = $repairNote; }
                $notifyActor = (string) ($actorName ?? ($user['full_name'] ?? $user['username'] ?? 'ผู้ใช้งาน'));
                $focusUrl = detect_public_base_url_wo() . '/work_orders.php?wo_id=' . urlencode((string) ($woRow['id'] ?? $woId)) . '&focus_approval=1';
                notify_cost_approval_requested($notifyOrgId, $notifyWoData, $focusUrl, $notifyActor);
            } catch (Throwable $notifyErr) {
                error_log('[COST_APPROVAL_LINE_NOTIFY] ' . $notifyErr->getMessage());
            }
        }
    }

    write_audit(
        $orgId,
        (string) $woRow['branch_id'],
        $userId !== '' ? $userId : null,
        'work_order.status_changed',
        'work_orders',
        (string) $woRow['id'],
        ['status' => $oldStatus],
        array_filter([
            'status'      => $newStatus,
            'total_cost'  => $hasCostInput ? $parsedCost : null,
            'repair_note' => $repairNote !== '' ? $repairNote : null,
        ], static fn($v) => $v !== null)
    );

    $statusLabel = $statusOptions[$newStatus] ?? $newStatus;
    $statusMsg = "🔄 อัปเดตสถานะ {$woRow['wo_number']}\n"
        . "หัวข้อ: {$woRow['title']}\n"
        . "สถานะ: {$statusLabel}\n"
        . ($hasCostInput ? "ค่าซ่อม: " . number_format($parsedCost, 2) . " บาท\n" : '')
        . ($repairNote !== '' ? "รายละเอียด/อะไหล่: {$repairNote}\n" : '')
        . "ผู้ดำเนินการ: {$actorName}";
    notify_work_order_to_line_groups($orgId, (string) $woRow['branch_id'], (string) $woRow['service_domain'], $statusMsg);
    if (function_exists('notify_assignee_users_by_domain_branch')) {
        $requesterUid = trim((string)($requesterUid ?? ($woRow['requester_id'] ?? $woRow['requester_uid'] ?? $woRow['user_id'] ?? $woRow['created_by'] ?? '')));
        $skipIds = array_values(array_filter([$requesterUid, $userId], static fn($v) => is_string($v) && $v !== ''));
        notify_assignee_users_by_domain_branch($orgId, (string) $woRow['branch_id'], (string) $woRow['service_domain'], $statusMsg, $skipIds);
    }

    $requesterUid = (string) ($woRow['requester_user_id'] ?? '');
    if ($requesterUid !== '' && (function_exists('notify_user_by_id_line_flex') || function_exists('notify_user_by_id_line'))) {
        $baseUrl = function_exists('detect_public_base_url_wo') ? detect_public_base_url_wo() : '';
        $targetWoId = trim((string) ($woRow['id'] ?? $woId));
        $reqDetailUrl = ($baseUrl !== '' ? $baseUrl : '') . '/work_orders.php' . ($targetWoId !== '' ? ('?wo_id=' . rawurlencode($targetWoId)) : '');
        $reqFlexPayload = [
            'wo_number'    => (string) $woRow['wo_number'],
            'title'        => (string) $woRow['title'],
            'status_label' => $statusLabel,
            'actor_name'   => $actorName,
            'note'         => $repairNote,
            'detail_url'   => $reqDetailUrl,
        ];
        $reqStatusMsg = function_exists('build_requester_wo_status_message')
            ? build_requester_wo_status_message($reqFlexPayload)
            : $statusMsg;
        if (function_exists('notify_user_by_id_line_flex') && function_exists('build_requester_wo_status_flex')) {
            notify_user_by_id_line_flex(
                $orgId,
                $requesterUid,
                build_requester_wo_status_flex($reqFlexPayload),
                "อัปเดตสถานะใบแจ้งซ่อม {$woRow['wo_number']}: {$statusLabel}",
                $reqStatusMsg
            );
        } elseif (function_exists('notify_user_by_id_line')) {
            notify_user_by_id_line($orgId, $requesterUid, $reqStatusMsg);
        }
    }

    $flashParts = ["อัปเดตสถานะใบแจ้งซ่อม {$woRow['wo_number']} เป็น {$statusLabel} เรียบร้อยแล้ว"];
    if ($hasCostInput) {
        $flashParts[] = 'ค่าซ่อม ' . number_format($parsedCost, 2) . ' บาท';
    }
    if ($repairNote !== '') {
        $flashParts[] = "หมายเหตุ: {$repairNote}";
    }

    $_SESSION['wo_flash'] = [
        'type' => 'success',
        'msg'  => implode(' — ', $flashParts),
    ];
    redirect_self_wo($returnFilterQuery);
}
} catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['wo_flash'] = ['type' => 'danger', 'msg' => $e->getMessage()];
        redirect_self_wo($returnFilterQuery);
    }
}

$filterBranchId = trim((string) ($_GET['branch_id'] ?? ''));
$filterDomain = strtolower(trim((string) ($_GET['service_domain'] ?? '')));
$filterStatus = strtolower(trim((string) ($_GET['status'] ?? '')));
$filterPriority = strtolower(trim((string) ($_GET['priority'] ?? '')));
$filterQuery = trim((string) ($_GET['q'] ?? ''));
$rawDateFrom = trim((string) ($_GET['date_from'] ?? ''));
$rawDateTo = trim((string) ($_GET['date_to'] ?? ''));
$filterDateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDateFrom) ? $rawDateFrom : '';
$filterDateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDateTo) ? $rawDateTo : '';

        $listSql = "SELECT wo.id, wo.wo_number, wo.branch_id, wo.asset_id, wo.requester_user_id, wo.service_domain, wo.priority, wo.status, wo.title, wo.description, wo.actual_cost, wo.created_at,
                       a.asset_code, a.name AS asset_name,
                       b.code AS branch_code, b.name AS branch_name,
                       COALESCE(e.full_name, u.username, '-') AS requester_name,
                       COALESCE(ae.full_name, au.username, '') AS assignee_name
                FROM work_orders wo
                LEFT JOIN public.assets a ON a.id = wo.asset_id
                LEFT JOIN branches b ON b.id = wo.branch_id
            LEFT JOIN users u ON u.id = wo.requester_user_id
            LEFT JOIN employees e ON e.id = u.employee_id
            LEFT JOIN users au ON au.id = wo.assigned_user_id
            LEFT JOIN employees ae ON ae.id = au.employee_id
            WHERE wo.organization_id = :org AND wo.deleted_at IS NULL";
$listParams = ['org' => $orgId];
if ($filterDateFrom !== '') {
    $listSql .= " AND wo.created_at::date >= :date_from";
    $listParams[':date_from'] = $filterDateFrom;
}
if ($filterDateTo !== '') {
    $listSql .= " AND wo.created_at::date <= :date_to";
    $listParams[':date_to'] = $filterDateTo;
}

if (!$hasAllBranches && $allowedBranchIds) {
    $inPlaceholders = [];
    foreach ($allowedBranchIds as $idx => $bid) {
        $k = ':lb' . $idx;
        $inPlaceholders[] = $k;
        $listParams[$k] = $bid;
    }
    $listSql .= ' AND wo.branch_id IN (' . implode(',', $inPlaceholders) . ')';
} elseif (!$hasAllBranches) {
    $listSql .= ' AND 1 = 0';
}

if ($filterBranchId !== '' && isset($branchMap[$filterBranchId])) {
    $listSql .= ' AND wo.branch_id = :f_branch';
    $listParams['f_branch'] = $filterBranchId;
}
if ($filterDomain !== '' && isset($domainOptions[$filterDomain])) {
    $listSql .= ' AND wo.service_domain = :f_domain';
    $listParams['f_domain'] = $filterDomain;
}
if ($filterStatus !== '' && isset($statusOptions[$filterStatus])) {
    $listSql .= ' AND wo.status = :f_status';
    $listParams['f_status'] = $filterStatus;
}
if ($filterPriority !== '' && isset($priorityOptions[$filterPriority])) {
    $listSql .= ' AND wo.priority = :f_priority';
    $listParams['f_priority'] = $filterPriority;
}
if ($filterQuery !== '') {
    $listSql .= " AND (
        wo.wo_number ILIKE :f_q
        OR wo.title ILIKE :f_q
        OR COALESCE(wo.description, '') ILIKE :f_q
        OR COALESCE(e.full_name, u.username, '') ILIKE :f_q
    )";
    $listParams['f_q'] = '%' . $filterQuery . '%';
}

$listSql .= ' ORDER BY wo.created_at DESC LIMIT 100';

$listStmt = $pdo->prepare($listSql);
$listStmt->execute($listParams);
$workOrders = $listStmt->fetchAll();

$attachmentsByWo = [];
if ($workOrders && function_exists('cmms_get_work_order_attachments') && table_exists_wo($pdo, 'work_order_attachments')) {
    foreach ($workOrders as $woItem) {
        $wid = (string) $woItem['id'];
        $rawAtts = cmms_get_work_order_attachments($pdo, $orgId, $wid);
        $__rowBranch = isset($wo['branch_id']) && $wo['branch_id'] !== '' ? (string) $wo['branch_id'] : null;
        $GLOBALS['__cmms_can_sync_drive_default'] = function_exists('cmms_drive_authorize')
            ? (bool) (cmms_drive_authorize($pdo, (array) ($user ?? []), 'sync_push', (string) ($orgId ?? ''), $__rowBranch, (array) ($woRoleCodes ?? []))['allowed'] ?? false)
            : false;
        $attachmentsByWo[$wid] = normalize_wo_attachments(is_array($rawAtts) ? $rawAtts : []);
    }
}

$defaultBranchId = (string) ($branches[0]['id'] ?? '');
$hasActiveFilter = ($filterBranchId !== '' || $filterDomain !== '' || $filterStatus !== '' || $filterPriority !== '' || $filterQuery !== '');

// WO_PENDING_FILTER_START
$activeStatuses = ['submitted', 'assigned', 'in_progress', 'on_hold'];
$doneStatuses = ['completed', 'closed', 'cancelled'];
$viewMode = strtolower(trim((string) ($_GET['view_mode'] ?? '')));
$hasExplicitFilter = ($filterBranchId !== '' || $filterDomain !== '' || $filterStatus !== '' || $filterPriority !== '' || $filterQuery !== '');

if ($viewMode === '') {
    $viewMode = $hasExplicitFilter ? 'all' : 'pending';
}

$statusCounts = [
    'pending'     => 0,
    'submitted'   => 0,
    'assigned'    => 0,
    'in_progress' => 0,
    'on_hold'     => 0,
    'completed'   => 0,
    'closed'      => 0,
    'cancelled'   => 0,
];

foreach ($workOrders as $woCntRow) {
    $stVal = strtolower((string) ($woCntRow['status'] ?? 'submitted'));
    if (isset($statusCounts[$stVal])) {
        $statusCounts[$stVal]++;
    }
    if (in_array($stVal, $activeStatuses, true)) {
        $statusCounts['pending']++;
    }
}

$filterCostApproval = strtolower(trim((string) ($_GET['cost_approval'] ?? '')));
$costApprovalMetaByWoId = [];
if (!empty($workOrders) && function_exists('table_exists_wo') && table_exists_wo($pdo, 'work_order_status_logs')) {
    $__allWoIds = array_values(array_unique(array_filter(array_map(static fn($r) => trim((string) ($r['id'] ?? '')), $workOrders))));
    if (!empty($__allWoIds)) {
        $__ph = implode(',', array_fill(0, count($__allWoIds), '?'));
        $__logStmt = $pdo->prepare("SELECT work_order_id, comment, created_at FROM work_order_status_logs WHERE work_order_id::text IN ({$__ph}) AND (comment LIKE '[cost_approved]%' OR comment LIKE '[cost_revision_requested]%' OR comment LIKE '[cost_rejected]%' OR comment LIKE '[cost_approval_requested]%') ORDER BY created_at DESC, id DESC");
        $__logStmt->execute($__allWoIds);
        foreach ($__logStmt->fetchAll(PDO::FETCH_ASSOC) as $__lg) {
            $__wk = trim((string) ($__lg['work_order_id'] ?? ''));
            if ($__wk === '' || isset($costApprovalMetaByWoId[$__wk])) { continue; }
            $__cm = trim((string) ($__lg['comment'] ?? ''));
            $__st = 'pending';
            if (str_starts_with($__cm, '[cost_approved]')) { $__st = 'approved'; }
            elseif (str_starts_with($__cm, '[cost_revision_requested]')) { $__st = 'revision_requested'; }
            elseif (str_starts_with($__cm, '[cost_rejected]')) { $__st = 'rejected'; }
            elseif (str_starts_with($__cm, '[cost_approval_requested]')) { $__st = 'pending'; }
            $__nt = '';
            if (preg_match('/—\s*(.+)$/u', $__cm, $__m)) { $__nt = trim((string) $__m[1]); }
            $costApprovalMetaByWoId[$__wk] = ['status' => $__st, 'note' => $__nt];
        }
    }
}

$visibleWorkOrders = array_values(array_filter($workOrders, static function (array $row) use ($viewMode, $activeStatuses, $doneStatuses, $filterStatus, $filterCostApproval, $costApprovalMetaByWoId): bool {
    if ($filterCostApproval === 'pending') { $__rid = trim((string) ($row['id'] ?? '')); if ($__rid === '' || strtolower(trim((string) ($costApprovalMetaByWoId[$__rid]['status'] ?? ''))) !== 'pending') { return false; } }
    $st = strtolower((string) ($row['status'] ?? 'submitted'));
    if ($filterStatus !== '') {
        return true;
    }
    if ($viewMode === 'pending') {
        return in_array($st, $activeStatuses, true);
    }
    if ($viewMode === 'done') {
        return in_array($st, $doneStatuses, true);
    }
    return true;
}));

$woStatusStripMap = [
    'submitted'   => ['cls' => 'wo-st-submitted'],
    'assigned'    => ['cls' => 'wo-st-assigned'],
    'in_progress' => ['cls' => 'wo-st-in_progress'],
    'on_hold'     => ['cls' => 'wo-st-on_hold'],
    'completed'   => ['cls' => 'wo-st-completed'],
    'closed'      => ['cls' => 'wo-st-closed'],
    'cancelled'   => ['cls' => 'wo-st-cancelled'],
];
// WO_PENDING_FILTER_END

$machineFilterRaw = trim((string) ($_GET['machine_code'] ?? ''));
$machineFilterNorm = strtoupper(preg_replace('/\s+/', '', $machineFilterRaw));
$machineHistoryGroups = [];
foreach ($workOrders as $rowItem) {
    $blobText = (string) ($rowItem['title'] ?? '') . ' ' . (string) ($rowItem['description'] ?? '');
    $assetCodeVal = strtoupper(trim((string) ($rowItem['asset_code'] ?? '')));
    if ($assetCodeVal !== '') {
        $codeKey = $assetCodeVal;
    } elseif (preg_match('/(?:รหัส(?:เครื่อง|สินทรัพย์|ครุภัณฑ์)?|เครื่อง|Asset|Serial|code)\s*[:\-]?\s*([A-Za-z0-9\-_ก-ฮ]+)/iu', $blobText, $mCode)) {
        $codeKey = strtoupper(trim((string) $mCode[1]));
    } elseif (preg_match('/\b(0\d{2}|[A-Za-z]{2,}-?\d{1,})\b/', $blobText, $mNum)) {
        $codeKey = strtoupper(trim((string) $mNum[1]));
    } else {
        $codeKey = 'UNSPECIFIED';
    }
    if ($machineFilterNorm !== '' && stripos($codeKey, $machineFilterNorm) === false && mb_stripos($blobText, $machineFilterRaw) === false) {
        continue;
    }
    if (!isset($machineHistoryGroups[$codeKey])) {
        $machineHistoryGroups[$codeKey] = [
            'code'          => $codeKey,
            'count'         => 0,
            'latest_status' => (string) ($rowItem['status'] ?? 'submitted'),
            'items'         => [],
        ];
    }
    $machineHistoryGroups[$codeKey]['count']++;
    $machineHistoryGroups[$codeKey]['items'][] = $rowItem;
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ใบแจ้งซ่อม (Work Orders) | Enterprise CMMS</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
  <style>
    body { overflow-x: hidden; }
    .card, .card-body { min-width: 0; }
  /* WO_STATUS_BAR_CSS_START */
    .wo-st-submitted   { border-left: 4px solid #f59e0b !important; }
    .wo-st-assigned    { border-left: 4px solid #0ea5e9 !important; }
    .wo-st-in_progress { border-left: 4px solid #2563eb !important; }
    .wo-st-on_hold     { border-left: 4px solid #64748b !important; }
    .wo-st-completed   { border-left: 4px solid #16a34a !important; }
    .wo-st-closed      { border-left: 4px solid #15803d !important; }
    .wo-st-cancelled   { border-left: 4px solid #dc2626 !important; }
    .wo-track-chip { cursor: pointer; transition: transform .12s ease, box-shadow .12s ease; }
    .wo-track-chip:hover { transform: translateY(-1px); box-shadow: 0 2px 6px rgba(0,0,0,.08); }
/* WO_STATUS_BAR_CSS_END */
  </style>
</head>
<body class="bg-light">

<!-- WO_UX_START -->
<div id="wo-mobile-ux-bar" class="d-lg-none d-flex gap-2 my-2 px-2 py-2 bg-white border-bottom sticky-top" style="z-index:1030;">
  <button type="button" class="btn btn-outline-primary btn-sm flex-fill fw-semibold" id="btnWoTabCreate" onclick="window.woSwitchMobileSection&&window.woSwitchMobileSection('create')">แจ้งซ่อมใหม่</button>
  <button type="button" class="btn btn-primary btn-sm flex-fill fw-semibold" id="btnWoTabList" onclick="window.woSwitchMobileSection&&window.woSwitchMobileSection('list')">รายการใบแจ้งซ่อม</button>
</div>
<script>
(function(){
  function getSecs(){
    var c = document.querySelector('[data-wo-section="create"],#createWorkOrderCard,#createWorkOrderSection,.wo-create-section');
    var l = document.querySelector('[data-wo-section="list"],#workOrderListCard,#workOrderListSection,.wo-list-section');
    if(!c){
      var els = document.querySelectorAll('h1,h2,h3,h4,h5,.card-header,.fw-bold,.fw-semibold,button,a,label,div');
      for(var i=0;i<els.length;i++){
        var t=(els[i].textContent||'').replace(/\s+/g,' ').trim();
        if(t.indexOf('เปิดใบแจ้งซ่อมใหม่')!==-1){
          var b=els[i].closest('.card,section,.box,.panel');
          if(!b){var f=document.querySelector('form');b=f?(f.closest('.card,section,div')||f):els[i].parentElement;}
          if(b && b.id!=='wo-mobile-ux-bar'){c=b;break;}
        }
      }
    }
    if(!l){
      var lels = document.querySelectorAll('h1,h2,h3,h4,h5,.card-header,.fw-bold,.fw-semibold,div');
      for(var j=0;j<lels.length;j++){
        var lt=(lels[j].textContent||'').replace(/\s+/g,' ').trim();
        if(lt.indexOf('รายการใบแจ้งซ่อม')!==-1 && lels[j].id!=='btnWoTabList'){
          var lb=lels[j].closest('.card,section,.box,.panel');
          if(!lb){var tb=document.querySelector('table');lb=tb?(tb.closest('.card,.table-responsive,section,div')||tb):lels[j].parentElement;}
          if(lb && lb!==c && lb.id!=='wo-mobile-ux-bar'){l=lb;break;}
        }
      }
    }
    return {c:c,l:l};
  }
  function applyMode(mode){
    var s=getSecs(),c=s.c,l=s.l,bc=document.getElementById('btnWoTabCreate'),bl=document.getElementById('btnWoTabList');
    if(window.innerWidth>=992){if(c)c.classList.remove('d-none');if(l)l.classList.remove('d-none');return;}
    if(c&&l&&c!==l){c.classList.toggle('d-none',mode!=='create');l.classList.toggle('d-none',mode!=='list');}
    if(bc&&bl){
      bc.className='btn btn-sm flex-fill fw-semibold '+(mode==='create'?'btn-primary':'btn-outline-primary');
      bl.className='btn btn-sm flex-fill fw-semibold '+(mode==='list'?'btn-primary':'btn-outline-primary');
    }
  }
  window.woSwitchMobileSection=function(mode){window.__woTab=mode;applyMode(mode);};
  window.__woTab='list';
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',function(){applyMode(window.__woTab);});
  else applyMode(window.__woTab);
  window.addEventListener('resize',function(){applyMode(window.__woTab);});
})();
</script>
<!-- WO_UX_END -->

  <?php require __DIR__ . '/includes/nav.php'; ?>

  <main class="container-fluid px-3 px-md-4 pb-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-3 gap-2">
      <div class="min-w-0">
        <h4 class="fw-bold mb-0"><i class="fa-solid fa-clipboard-list text-primary me-2"></i>ใบแจ้งซ่อม (Work Orders)</h4>
        <div class="small text-muted">แจ้งซ่อมแยกตามสาขาและสายงานช่าง พร้อมส่งแจ้งเตือนเข้ากลุ่ม LINE และแจ้งกลับผู้แจ้งอัตโนมัติ</div>
      </div>
      <div class="d-flex flex-wrap gap-2">
        <?php if (file_exists(__DIR__ . '/calendar.php')): ?>
          <a href="/calendar.php" class="btn btn-outline-primary btn-sm">
            <i class="fa-regular fa-calendar-days me-1"></i> ปฏิทินงานส่วนกลาง
          </a>
        <?php endif; ?>
        <?php if (can('org.manage') || can('audit.view')): ?>
          <a href="/line_groups.php" class="btn btn-outline-success btn-sm">
            <i class="fa-brands fa-line me-1"></i> ตั้งค่ากลุ่ม LINE ทีมช่าง
          </a>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($flash): ?>
      <div class="alert alert-<?= h((string) $flash['type']) ?> alert-dismissible fade show" role="alert">
        <div class="text-break"><?= h((string) $flash['msg']) ?></div>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="ปิด"></button>
      </div>
    <?php endif; ?>

    <div class="card border-0 shadow-sm mb-3 mb-md-4">
      <div class="card-header bg-white fw-bold py-3">
        <i class="fa-solid fa-plus text-success me-1"></i> เปิดใบแจ้งซ่อมใหม่
      </div>
      <div class="card-body">
        <form method="post" id="woForm" enctype="multipart/form-data">
          <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
          <input type="hidden" name="action" value="create_wo">

          <div class="row g-3 mb-3">
            <div class="col-12 col-md-3">
              <label class="form-label fw-semibold">สาขา *</label>
              <select name="branch_id" id="woBranchSelect" class="form-select" required>
                <option value="">-- เลือกสาขา --</option>
                <?php foreach ($branches as $b): ?>
                  <option value="<?= h((string) $b['id']) ?>" <?= $defaultBranchId === (string) $b['id'] ? 'selected' : '' ?>>
                    <?= h((string) $b['code']) ?> - <?= h((string) $b['name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-12 col-md-3">
              <label class="form-label fw-semibold">สายงาน *</label>
              <select name="service_domain" id="serviceDomain" class="form-select" required>
                                    <?php $preDomain = strtolower(trim((string) ($_GET['service_domain'] ?? ''))); if (!isset($domainOptions[$preDomain])) { $preDomain = ''; } foreach ($domainOptions as $k => $v): ?>
                                        <option value="<?= h($k) ?>"<?= $preDomain === $k ? ' selected' : '' ?>><?= h($v) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-12 col-md-2">
              <label class="form-label fw-semibold">ความเร่งด่วน *</label>
              <select name="priority" class="form-select" required>
                                    <?php $prePriority = strtolower(trim((string) ($_GET['priority'] ?? ''))); if (!isset($priorityOptions[$prePriority])) { $prePriority = 'normal'; } foreach ($priorityOptions as $k => $v): ?>
                                        <option value="<?= h($k) ?>"<?= $prePriority === $k ? ' selected' : '' ?>><?= h($v) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-12 col-md-4">
              <label class="form-label fw-semibold">หัวข้อปัญหา *</label>
              <input type="text" name="title" class="form-control" placeholder="เช่น เครื่อง POS สาขากันทรลักษณ์ไม่พิมพ์ใบเสร็จ" required>
            </div>
                  <div class="col-12 mt-2">
                    <label for="issueTemplateSelect" class="form-label fw-semibold">รายการปัญหา (Dropdown)</label>
                    <select name="issue_template_id" id="issueTemplateSelect" class="form-select">
                      <option value="">-- เลือกรายการปัญหา --</option>
                      <?php
                        $__issueData = cmms_load_issue_dropdown_data($pdo, $preDomain !== '' ? $preDomain : 'it');
                        foreach ($__issueData['categories'] as $__cat):
                          $__cid = (int) $__cat['id'];
                          if (empty($__issueData['templates_by_category'][$__cid])) continue;
                      ?>
                        <optgroup label="<?= h((string) $__cat['name']) ?>">
                          <?php foreach ($__issueData['templates_by_category'][$__cid] as $__tpl): ?>
                            <option value="<?= (int) $__tpl['id'] ?>" data-title="<?= h((string) $__tpl['title']) ?>" data-priority="<?= h((string) $__tpl['default_priority']) ?>">
                              <?= h((string) $__tpl['title']) ?>
                            </option>
                          <?php endforeach; ?>
                        </optgroup>
                      <?php endforeach; ?>
                      <option value="other">อื่นๆ (โปรดระบุรายละเอียดเพิ่มเติม)</option>
                    </select>
                  </div>
                  <div class="col-12 mt-2" id="customIssueTitleBox" style="display:none;">
                    <label for="customIssueTitleInput" class="form-label fw-semibold">ระบุรายการปัญหาเพิ่มเติม</label>
                    <input type="text" name="custom_issue_title" id="customIssueTitleInput" class="form-control" maxlength="200" placeholder="ระบุอาการหรือหัวข้อปัญหาเพิ่มเติม">
                  </div>
                  <script>
                  (function () {
                    const sel = document.getElementById('issueTemplateSelect');
                    const box = document.getElementById('customIssueTitleBox');
                    const titleField = document.querySelector('input[name="title"]');
                    if (!sel || !box) return;
                    function syncIssueUi() {
                      const isOther = sel.value === 'other';
                      box.style.display = isOther ? '' : 'none';
                      const opt = sel.options[sel.selectedIndex];
                      if (!isOther && sel.value !== '' && opt && titleField && titleField.value.trim() === '') {
                        titleField.value = opt.getAttribute('data-title') || opt.textContent.trim();
                      }
                    }
                    sel.addEventListener('change', syncIssueUi);
                    syncIssueUi();
                  })();
                  </script>
          </div>

          <div class="row g-3 mb-3">
            <div class="col-12 col-md-4" id="assetSelectGroup">
              <label class="form-label fw-semibold">เลือกทรัพย์สิน/เครื่องจากระบบ (ถ้ามี)</label>
              <select name="asset_id" id="assetSelect" class="form-select">
                <option value="">-- ไม่ระบุ / กรอกข้อมูลเครื่องเองด้านข้าง --</option>
                <?php foreach ($assets as $a): ?>
                  <option value="<?= h((string) $a['id']) ?>" data-branch="<?= h((string) ($a['branch_id'] ?? '')) ?>" data-domain="<?= h(strtolower((string) ($a['service_domain'] ?? ''))) ?>" data-category-code="<?= h(strtolower((string) ($a['category_code'] ?? ''))) ?>">
                    <?= h((string) $a['label']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-12 col-md-4 d-none" id="vehicleSelectGroup">
              <label class="form-label fw-semibold">เลือกทะเบียนรถจากระบบ (ถ้ามี)</label>
              <select name="vehicle_id" id="vehicleSelect" class="form-select">
                <option value="">-- ไม่ระบุ / กรอกทะเบียนรถเองด้านข้าง --</option>
                <?php foreach ($vehicles as $v): ?>
                  <option value="<?= h((string) $v['id']) ?>" data-branch="<?= h((string) ($v['branch_id'] ?? '')) ?>">
                    <?= h((string) $v['label']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-12 col-md-4">
              <label class="form-label fw-semibold">รหัสเครื่อง / Serial / ทะเบียนรถ (กรอกเพิ่มได้)</label>
              <input type="text" name="manual_machine_info" class="form-control" placeholder="เช่น POS-02, S/N 99812, กข-4567 หรือเครื่องสำรอง">
            </div>

            <div class="col-12 col-md-4">
              <label class="form-label fw-semibold">จุดที่ตั้ง / จุดติดตั้ง (กรอกเพิ่มได้)</label>
              <input type="text" name="manual_location_info" class="form-control" placeholder="เช่น เคาน์เตอร์ 1, ห้องเย็นหลังร้าน, ลานจอดรถ">
            </div>
          </div>

          <!-- USER_MACHINE_REGISTRY_UI_START -->
<div class="border border-primary-subtle bg-primary-subtle bg-opacity-25 rounded-2 px-3 py-2 mb-3">
  <div class="form-check mb-1">
    <input class="form-check-input border-primary" type="checkbox" name="save_machine_to_registry" value="1" id="saveMachineToRegistry">
    <label class="form-check-label small fw-semibold text-primary-emphasis" for="saveMachineToRegistry">
      บันทึกอุปกรณ์ที่ไม่มีในระบบลงทะเบียนอัตโนมัติ
    </label>
  </div>
  <div class="small text-muted ps-4">
    <div>คำแนะนำการจัดหมวดอัตโนมัติ (อ้างอิงจากรหัส/ชื่อ/รายละเอียด):</div>
    <ul class="mb-0 mt-1 ps-3">
      <li><strong>รถยนต์ / ยานพาหนะ:</strong> ใส่คำว่า รถ, รถยนต์, กระบะ, รถบรรทุก, รถตู้ หรือเลขทะเบียน/ยี่ห้อรถ</li>
      <li><strong>ไอที / อุปกรณ์ร้าน:</strong> ใส่คำว่า POS, เครื่องคิดเงิน, เครื่องพิมพ์, สลิป, บาร์โคด, Router, Wi-Fi, UPS</li>
      <li><strong>อุปกรณ์อื่น ๆ / ทั่วไป:</strong> รายการที่ไม่เข้าข่ายหมวดเฉพาะ จะถูกจัดเข้าหมวดทั่วไป/อื่น ๆ และปรับหมวดย้อนหลังได้ที่หน้า <strong>ทะเบียนอุปกรณ์</strong></li>
    </ul>
  </div>
</div>
<!-- USER_MACHINE_REGISTRY_UI_END -->
<div class="mb-3">
            <label class="form-label fw-semibold">รายละเอียดเพิ่มเติม</label>
            <textarea name="description" rows="2" class="form-control" placeholder="อาการเสียที่พบ ข้อความ Error หรือเวลาที่เริ่มเกิดปัญหา"></textarea>
          </div>

          <div class="mb-3">
            <label for="attachments" class="form-label fw-semibold">แนบรูปภาพ / เอกสารประกอบ (สูงสุด 5 ไฟล์, ไฟล์ละไม่เกิน 10 MB)</label>
            <input
              type="file"
              class="form-control"
              id="attachments"
              name="attachments[]"
              accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf"
              multiple
            >
            <div class="form-text">รองรับไฟล์ JPG, PNG, WEBP และ PDF สำหรับแนบรูปหน้าจอ Error หรือจุดเกิดปัญหา</div>
          </div>

          <button type="submit" class="btn btn-primary w-100 w-md-auto" id="submitWoBtn">
            <i class="fa-solid fa-paper-plane me-1"></i> ส่งใบแจ้งซ่อม
          </button>
        </form>
      </div>
    </div>

    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white py-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
          <span class="fw-bold">
            <i class="fa-solid fa-filter text-primary me-1"></i>
            รายการใบแจ้งซ่อม (แสดง <?= count($visibleWorkOrders) ?> / ทั้งหมด <?= count($workOrders) ?>)
          </span>
          <?php if ($hasActiveFilter): ?>
            <a href="/work_orders.php" class="btn btn-sm btn-outline-secondary">
              <i class="fa-solid fa-rotate-left me-1"></i> ล้างตัวกรองทั้งหมด
            </a>
          <?php endif; ?>
        </div>

        <form method="get" class="row g-2">
          <div class="col-12 col-sm-6 col-md-2">
            <select name="branch_id" class="form-select form-select-sm" aria-label="กรองตามสาขา">
              <option value="">ทุกสาขา</option>
              <?php foreach ($branches as $b): ?>
                <option value="<?= h((string) $b['id']) ?>" <?= $filterBranchId === (string) $b['id'] ? 'selected' : '' ?>>
                  <?= h((string) $b['code']) ?> - <?= h((string) $b['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="col-12 col-sm-6 col-md-2">
            <select name="service_domain" class="form-select form-select-sm" aria-label="กรองตามสายงาน">
              <option value="">ทุกสายงาน</option>
              <?php foreach ($domainOptions as $k => $v): ?>
                <option value="<?= h($k) ?>" <?= $filterDomain === $k ? 'selected' : '' ?>><?= h($v) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="col-6 col-md-2">
            <select name="status" class="form-select form-select-sm" aria-label="กรองตามสถานะ">
              <option value="">ทุกสถานะ</option>
              <?php foreach ($statusOptions as $k => $v): ?>
                <option value="<?= h($k) ?>" <?= $filterStatus === $k ? 'selected' : '' ?>><?= h($v) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
                <div class="col-6 col-md-2">
                    <input type="date" name="date_from" class="form-control form-control-sm" aria-label="ตั้งแต่วันที่" value="<?= h($filterDateFrom) ?>">
                </div>
                <div class="col-6 col-md-2">
                    <input type="date" name="date_to" class="form-control form-control-sm" aria-label="ถึงวันที่" value="<?= h($filterDateTo) ?>">
                </div>

          <div class="col-6 col-md-2">
            <select name="priority" class="form-select form-select-sm" aria-label="กรองตามความเร่งด่วน">
              <option value="">ทุกความเร่งด่วน</option>
              <?php foreach ($priorityOptions as $k => $v): ?>
                <option value="<?= h($k) ?>" <?= $filterPriority === $k ? 'selected' : '' ?>><?= h($v) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="col-12 col-md-4 d-flex flex-column flex-sm-row gap-2">
            <input
              type="text"
              name="q"
              value="<?= h($filterQuery) ?>"
              class="form-control form-control-sm"
              placeholder="ค้นหาเลขที่ WO, หัวข้อ, รายละเอียด หรือผู้แจ้ง"
            >
            <button type="submit" class="btn btn-sm btn-primary flex-shrink-0">
              <i class="fa-solid fa-magnifying-glass me-1"></i> กรอง
            </button>
          </div>
        </form>
      </div>

      <script id="wo-mobile-domain-focus">
(function () {
  function isMobileView() {
    return window.innerWidth < 992;
  }

  function showListAndScroll(smooth) {
    if (!isMobileView()) return;
    if (typeof window.woSwitchMobileSection === 'function') {
      window.woSwitchMobileSection('list');
    }
    var target =
      document.getElementById('WO_STATUS_TRACK_START') ||
      document.querySelector('[data-wo-section="list"],#workOrderListCard,#workOrderListSection,.wo-list-section') ||
      document.querySelector('table');
    if (target) {
      var topbarOffset = 68;
      var y = target.getBoundingClientRect().top + window.scrollY - topbarOffset;
      window.scrollTo({
        top: Math.max(0, y),
        behavior: smooth ? 'smooth' : 'auto'
      });
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    var params = new URLSearchParams(window.location.search);
    var hasFilter = ['service_domain', 'status', 'branch_id', 'priority', 'q', 'date_from', 'date_to'].some(function (k) {
      var v = params.get(k);
      return v !== null && v.trim() !== '';
    });

    if (hasFilter && isMobileView()) {
      setTimeout(function () {
        showListAndScroll(false);
      }, 80);
    }

    var domainSelect = document.querySelector('form[method="get"] select[name="service_domain"]');
    if (domainSelect) {
      domainSelect.addEventListener('change', function () {
        if (!isMobileView()) return;
        if (typeof window.woSwitchMobileSection === 'function') {
          window.woSwitchMobileSection('list');
        }
        var form = domainSelect.closest('form');
        if (form) {
          form.submit();
        } else {
          showListAndScroll(true);
        }
      });
    }
  });
})();
</script>
      <!-- WO_EXEC_SUMMARY_START -->
<?php
$execRoleCodes = ['executive', 'exec', 'director', 'ceo', 'gm', 'general_manager', 'vp', 'central_maint_mgr', 'regional_manager', 'branch_manager', 'department_head', 'system_admin'];
$isExecutiveView = (bool) array_intersect($woRoleCodes, $execRoleCodes) || !$canUpdateWorkOrder;
if ($isExecutiveView):
    $execTotalCount = count($workOrders);
    $execPendingCount = (int) ($statusCounts['pending'] ?? 0);
    $execDoneCount = (int) (($statusCounts['completed'] ?? 0) + ($statusCounts['closed'] ?? 0));
    $execTotalCost = 0.0;
    $execApprovedCost = 0.0;
    $execRevisionCost = 0.0;
    $execBranchSummary = [];

    foreach ($execWoRowLoopList = $workOrders as $execWoRow) {
        $rowCost = 0.0;
        foreach (['actual_cost', 'estimated_cost'] as $__cCol) {
            if (isset($execWoRow[$__cCol]) && is_numeric($execWoRow[$__cCol])) {
                $rowCost = round((float) $execWoRow[$__cCol], 2);
                break;
            }
        }
        $__rowId = trim((string) ($execWoRow['id'] ?? ''));
        $__appSt = strtolower(trim((string) ($costApprovalMetaByWoId[$__rowId]['status'] ?? '')));
        $stNorm = strtolower(trim((string) ($execWoRow['status'] ?? 'submitted')));
        $isCancelled = in_array($stNorm, ['cancelled', 'canceled', 'void', 'rejected'], true);
        $isRevision = ($__appSt === 'revision_requested' || $__appSt === 'rejected');

        $bId = trim((string) ($execWoRow['branch_id'] ?? ''));
        $bKey = $bId !== '' ? $bId : '_unassigned_';
        if (!isset($execBranchSummary[$bKey])) {
            $bLabel = $bId !== ''
                ? is_array($branchMap[$bId] ?? null) ? (string) ($branchMap[$bId]['name'] ?? $branchMap[$bId]['branch_name'] ?? ('สาขา ' . substr($bId, 0, 8))) : (string) ($branchMap[$bId] ?? $branchOptions[$bId] ?? ('สาขา ' . substr($bId, 0, 8)))
                : 'ไม่ระบุสาขา';
            $execBranchSummary[$bKey] = [
                'branch_id' => $bId,
                'label'     => $bLabel,
                'count'     => 0,
                'active'    => 0,
                'cost'      => 0.0,
                'approved_cost' => 0.0,
                'revision_cost' => 0.0,
            ];
        }
        $execBranchSummary[$bKey]['count']++;

        if (!$isCancelled && !$isRevision) {
            $execTotalCost += $rowCost;
            $execBranchSummary[$bKey]['cost'] += $rowCost;
            if ($__appSt === 'approved') {
                $execApprovedCost += $rowCost;
                $execBranchSummary[$bKey]['approved_cost'] += $rowCost;
            }
        } elseif ($isRevision) {
            $execRevisionCost += $rowCost;
            $execBranchSummary[$bKey]['revision_cost'] += $rowCost;
        }

        if (in_array($stNorm, $activeStatuses, true)) {
            $execBranchSummary[$bKey]['active']++;
        }
    }

    usort($execBranchSummary, static function (array $a, array $b): int {
        return ($b['cost'] <=> $a['cost']) ?: ($b['count'] <=> $a['count']);
    });
    $execTopBranches = array_slice($execBranchSummary, 0, 5);
    $execAvgCost = $execTotalCount > 0 ? ($execTotalCost / $execTotalCount) : 0.0;

    $donutSegments = [
        ['key' => 'submitted',   'label' => $statusOptions['submitted'] ?? 'รอรับเรื่อง',    'count' => (int) ($statusCounts['submitted'] ?? 0),   'color' => '#f59e0b'],
        ['key' => 'assigned',    'label' => $statusOptions['assigned'] ?? 'มอบหมายแล้ว',      'count' => (int) ($statusCounts['assigned'] ?? 0),    'color' => '#3b82f6'],
        ['key' => 'in_progress', 'label' => $statusOptions['in_progress'] ?? 'กำลังดำเนินการ', 'count' => (int) ($statusCounts['in_progress'] ?? 0), 'color' => '#0ea5e9'],
        ['key' => 'on_hold',     'label' => $statusOptions['on_hold'] ?? 'รออะไหล่/พักงาน',  'count' => (int) ($statusCounts['on_hold'] ?? 0),     'color' => '#64748b'],
        ['key' => 'completed',   'label' => $statusOptions['completed'] ?? 'เสร็จสิ้น',       'count' => (int) ($statusCounts['completed'] ?? 0),   'color' => '#10b981'],
        ['key' => 'closed',      'label' => $statusOptions['closed'] ?? 'ปิดงาน',            'count' => (int) ($statusCounts['closed'] ?? 0),      'color' => '#059669'],
        ['key' => 'cancelled',   'label' => $statusOptions['cancelled'] ?? 'ยกเลิก',          'count' => (int) ($statusCounts['cancelled'] ?? 0),   'color' => '#ef4444'],
    ];
    $donutRadius = 42;
    $donutCircumference = 2 * M_PI * $donutRadius;
    $donutOffset = 0.0;
    $execBaseParams = $_GET;
    unset($execBaseParams['status'], $execBaseParams['view_mode']);
?>
<div class="p-3 bg-white border-bottom" id="execSummaryPanel">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <?php if ($__isStaffOrExec): ?>
<div>
            <span class="badge text-bg-dark me-2">Executive Summary</span>
            <span class="fw-semibold">สรุปภาพรวมใบแจ้งซ่อมสำหรับผู้บริหาร</span>
        </div>
        <div class="small text-muted">
            ขอบเขต: <?= $hasAllBranches ? 'ทุกสาขาที่เข้าถึงได้' : 'สาขาที่ได้รับสิทธิ์ (' . count($allowedBranchIds) . ' สาขา)' ?>
        </div>
    </div>

    <div class="row g-3 align-items-stretch">
        <div class="col-12 col-xl-5">
            <div class="d-flex flex-wrap align-items-center gap-3 p-2 rounded border bg-light-subtle h-100">
                <div class="position-relative d-inline-flex align-items-center justify-content-center" style="width:116px;height:116px;flex:0 0 116px;">
                    <svg width="116" height="116" viewBox="0 0 116 116" aria-label="กราฟสัดส่วนสถานะใบแจ้งซ่อม">
                        <circle cx="58" cy="58" r="<?= $donutRadius ?>" fill="none" stroke="#e2e8f0" stroke-width="14"></circle>
                        <?php if ($execTotalCount > 0): ?>
                            <?php foreach ($donutSegments as $seg): ?>
                                <?php if ($seg['count'] <= 0) continue; ?>
                                <?php $segLen = ($seg['count'] / $execTotalCount) * $donutCircumference; ?>
                                <circle
                                    cx="58"
                                    cy="58"
                                    r="<?= $donutRadius ?>"
                                    fill="none"
                                    stroke="<?= h($seg['color']) ?>"
                                    stroke-width="14"
                                    stroke-dasharray="<?= number_format($segLen, 2, '.', '') ?> <?= number_format($donutCircumference, 2, '.', '') ?>"
                                    stroke-dashoffset="<?= number_format(-$donutOffset, 2, '.', '') ?>"
                                    transform="rotate(-90 58 58)">
                                </circle>
                                <?php $donutOffset += $segLen; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
<?php endif; ?>
                    </svg>
                    <div class="position-absolute text-center lh-sm">
                        <div class="fw-bold fs-6"><?= number_format($execTotalCount) ?></div>
                        <div class="text-muted" style="font-size:0.7rem;">รายการ</div>
                    </div>
                </div>

                <div class="flex-grow-1">
                    <div class="small fw-semibold mb-1">สัดส่วนตามสถานะ (คลิกเพื่อกรอง)</div>
                    <div class="d-flex flex-wrap gap-1">
                        <?php foreach ($donutSegments as $seg): ?>
                            <?php
                                $segHref = '?' . http_build_query(array_merge($execBaseParams, ['status' => $seg['key']]));
                                $isSelectedSeg = ($filterStatus === $seg['key']);
                            ?>
                            <a href="<?= h($segHref) ?>" class="badge rounded-pill text-decoration-none d-inline-flex align-items-center gap-1 <?= $isSelectedSeg ? 'text-bg-dark' : 'bg-light text-dark border' ?>">
                                <span style="width:8px;height:8px;border-radius:50%;background:<?= h($seg['color']) ?>;display:inline-block;"></span>
                                <span><?= h($seg['label']) ?></span>
                                <strong><?= (int) $seg['count'] ?></strong>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-7">
            <div class="row g-2 mb-2">
                <div class="col-6 col-sm-3">
                    <div class="p-2 rounded border h-100">
                        <div class="small text-muted">ทั้งหมด</div>
                        <div class="fs-5 fw-bold"><?= number_format($execTotalCount) ?></div>
                    </div>
                </div>
                <div class="col-6 col-sm-3">
                    <div class="p-2 rounded border h-100">
                        <div class="small text-muted">ค้าง/กำลังทำ</div>
                        <div class="fs-5 fw-bold text-warning-emphasis"><?= number_format($execPendingCount) ?></div>
                    </div>
                </div>
                <div class="col-6 col-sm-3">
                    <div class="p-2 rounded border h-100">
                        <div class="small text-muted">เสร็จ/ปิดงาน</div>
                        <div class="fs-5 fw-bold text-success"><?= number_format($execDoneCount) ?></div>
                    </div>
                </div>
                <div class="col-6 col-sm-3">
                    <div class="p-2 rounded border h-100">
                        <div class="small text-muted">ยอดรวม / เฉลี่ย</div>
                        <div class="fs-6 fw-bold text-primary"><?= number_format($execTotalCost, 2) ?> ฿</div>
                        <div class="text-muted" style="font-size:0.72rem;">เฉลี่ย <?= number_format($execAvgCost, 2) ?> ฿/ใบ</div>
                    </div>
                </div>
            </div>

            <?php if ($__isStaffOrExec): ?>
<div class="p-2 rounded border bg-light-subtle">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small fw-semibold">สรุปตามสาขา (เรียงตามยอดค่าใช้จ่ายสูงสุด 5 อันดับแรก)</span>
                    <span class="small text-muted"><?= count($execBranchSummary) ?> สาขา</span>
                </div>
                <?php if (!$execTopBranches): ?>
                    <div class="small text-muted">ไม่มีข้อมูลใบแจ้งซ่อมในช่วง/ขอบเขตที่เลือก</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-borderless align-middle mb-0 small">
                            <thead>
                                <tr class="text-muted border-bottom">
                                    <th>สาขา</th>
                                    <th class="text-end">ใบงาน</th>
                                    <th class="text-end">ค้างทำ</th>
                                    <th class="text-end">ค่าใช้จ่าย</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($execTopBranches as $bRow): ?>
                                    <?php
                                        $bHref = '?' . http_build_query(array_merge($_GET, ['branch_id' => $bRow['branch_id']]));
                                        $isCurBranch = ($bRow['branch_id'] !== '' && $filterBranchId === $bRow['branch_id']);
                                    ?>
                                    <tr class="<?= $isCurBranch ? 'table-active fw-semibold' : '' ?>">
                                        <td>
                                            <?php if ($bRow['branch_id'] !== ''): ?>
                                                <a href="<?= h($bHref) ?>" class="text-decoration-none"><?= h($bRow['label']) ?></a>
                                            <?php else: ?>
                                                <span><?= h($bRow['label']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end"><?= (int) $bRow['count'] ?></td>
                                        <td class="text-end text-warning-emphasis"><?= (int) $bRow['active'] ?></td>
                                        <td class="text-end"><?= number_format((float) $bRow['cost'], 2) ?> ฿</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
<?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>
<!-- WO_EXEC_SUMMARY_END -->
<!-- WO_STATUS_TRACK_START -->
<?php
$totalAllWo = max(1, count($workOrders));
$pctPending = (int) round(($statusCounts['pending'] / $totalAllWo) * 100);
$pctProgress = (int) round((($statusCounts['assigned'] + $statusCounts['in_progress'] + $statusCounts['on_hold']) / $totalAllWo) * 100);
$pctDone = (int) round((($statusCounts['completed'] + $statusCounts['closed']) / $totalAllWo) * 100);
?>
<div class="px-3 pt-3 pb-2 bg-light-subtle border-bottom">
  <?php if ($__isStaffOrExec): ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <div class="d-flex flex-wrap gap-1 align-items-center small">
      <span class="fw-semibold text-muted me-1"><i class="fa-solid fa-signal me-1"></i>ติดตามสถานะ:</span>
      <a href="?view_mode=pending" class="badge rounded-pill text-decoration-none wo-track-chip <?= $viewMode === 'pending' && $filterStatus === '' ? 'bg-warning text-dark border border-dark' : 'bg-warning-subtle text-dark border' ?>">รอซ่อม/ค้างงาน (<?= (int) $statusCounts['pending'] ?>)</a>
      <a href="?status=submitted" class="badge rounded-pill text-decoration-none wo-track-chip <?= $filterStatus === 'submitted' ? 'bg-warning text-dark border border-dark' : 'bg-light text-dark border' ?>">รอดำเนินการ (<?= (int) $statusCounts['submitted'] ?>)</a>
      <a href="?status=in_progress" class="badge rounded-pill text-decoration-none wo-track-chip <?= $filterStatus === 'in_progress' ? 'bg-primary' : 'bg-primary-subtle text-dark border' ?>">กำลังซ่อม (<?= (int) $statusCounts['in_progress'] ?>)</a>
      <a href="?status=on_hold" class="badge rounded-pill text-decoration-none wo-track-chip <?= $filterStatus === 'on_hold' ? 'bg-secondary' : 'bg-secondary-subtle text-dark border' ?>">รออะไหล่ (<?= (int) $statusCounts['on_hold'] ?>)</a>
      <a href="?view_mode=done" class="badge rounded-pill text-decoration-none wo-track-chip <?= $viewMode === 'done' ? 'bg-success' : 'bg-success-subtle text-dark border' ?>">เสร็จ/ปิดงาน (<?= (int) ($statusCounts['completed'] + $statusCounts['closed']) ?>)</a>
                <a href="?status=cancelled" class="badge rounded-pill text-decoration-none wo-track-chip <?= $filterStatus === 'cancelled' ? 'bg-danger text-white' : 'bg-danger-subtle text-dark border' ?>">ยกเลิก (<?= (int) ($statusCounts['cancelled'] ?? 0) ?>)</a>
      <a href="?view_mode=all" class="badge rounded-pill text-decoration-none wo-track-chip <?= $viewMode === 'all' && $filterStatus === '' ? 'bg-dark' : 'bg-white text-dark border' ?>">ทั้งหมด (<?= count($workOrders) ?>)</a>
      <?php $__pendingCostApprovalCnt = 0; foreach (($workOrders ?? []) as $__woCntItem) { $__woKeyId = trim((string) ($__woCntItem['id'] ?? '')); if ($__woKeyId !== '' && strtolower(trim((string) ($costApprovalMetaByWoId[$__woKeyId]['status'] ?? ''))) === 'pending') { $__pendingCostApprovalCnt++; } } ?>
      <a href="?cost_approval=pending" class="badge rounded-pill text-decoration-none wo-track-chip <?= ($filterCostApproval ?? '') === 'pending' ? 'bg-info text-dark border border-dark' : 'bg-info-subtle text-dark border' ?>">รออนุมัติค่าใช้จ่าย (<?= (int) $__pendingCostApprovalCnt ?>)</a>
    </div>
    <div class="small text-muted">
      โหมดปัจจุบัน: <strong><?= ($filterCostApproval ?? '') === 'pending' ? 'รออนุมัติค่าใช้จ่าย' : ($filterStatus !== '' ? h($statusOptions[$filterStatus] ?? $filterStatus) : ($viewMode === 'pending' ? 'รอซ่อม/ค้างงาน' : ($viewMode === 'done' ? 'เสร็จ/ปิดงาน/ยกเลิก' : 'ทั้งหมด'))) ?></strong>
    </div>
  </div>
<?php endif; ?>
  <div class="progress" style="height: 6px;">
    <div class="progress-bar bg-warning" style="width: <?= $pctPending ?>%"></div>
    <div class="progress-bar bg-primary" style="width: <?= $pctProgress ?>%"></div>
    <div class="progress-bar bg-success" style="width: <?= $pctDone ?>%"></div>
  </div>
</div>
<!-- WO_STATUS_TRACK_END -->
      <div class="d-md-none list-group list-group-flush">
        <?php if (!$workOrders): ?>
          <div class="list-group-item text-center text-muted py-4 small">
            <?= $hasActiveFilter ? 'ไม่พบรายการใบแจ้งซ่อมที่ตรงกับเงื่อนไขการกรอง' : 'ยังไม่มีรายการใบแจ้งซ่อมในขอบเขตสาขาของคุณ' ?>
          </div>
        <?php else: ?>
          <?php foreach ($visibleWorkOrders as $wo): ?>
            <?php
              $wid = (string) $wo['id'];
              $woAtts = $attachmentsByWo[$wid] ?? [];
              $branchDisplay = (string) (($wo['branch_code'] ?? '') ? ($wo['branch_code'] . ' - ' . $wo['branch_name']) : $wo['branch_id']);
              $stKey = (string) ($wo['status'] ?? '');
              $prKey = (string) ($wo['priority'] ?? '');
              $dmKey = (string) ($wo['service_domain'] ?? '');
              $modalPayload = [
                'id'             => $wid,
                'wo_number'      => (string) ($wo['wo_number'] ?? ''),
                'branch_name'    => $branchDisplay,
                'service_domain' => $domainOptions[$dmKey] ?? strtoupper($dmKey),
                'priority'       => $priorityOptions[$prKey] ?? $prKey,
                'status'         => $statusOptions[$stKey] ?? $stKey,
                'title'          => (string) ($wo['title'] ?? ''),
                'description'    => (string) ($wo['description'] ?? ''),
                'requester_name' => (string) ($wo['requester_name'] ?? '-'),
                'created_at'     => (string) ($wo['created_at'] ?? ''),
            'schedule_summary' => !empty($wo['schedule_summary']) ? (string)$wo['schedule_summary'] : (!empty($wo['assignee_name']) ? 'ผู้รับผิดชอบ: ' . (string)$wo['assignee_name'] : 'รอจัดคิวช่าง'),
                'attachments'    => $woAtts,
              ];
            ?>
            <div class="list-group-item p-3 <?= h((string) ($woStatusStripMap[strtolower((string) ($wo['status'] ?? ''))]['cls'] ?? 'wo-st-submitted')) ?>">
              <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                <span class="font-monospace fw-bold small text-primary"><?= h((string) $wo['wo_number']) ?></span>
                <span class="badge bg-primary"><?= h($statusOptions[$stKey] ?? $stKey) ?></span>
              </div>

              <div class="fw-bold text-break mb-1"><?= h((string) $wo['title']) ?></div>

              <div class="d-flex flex-wrap gap-1 mb-2">
                <span class="badge bg-light text-dark border"><?= h($branchDisplay) ?></span>
                <span class="badge bg-secondary-subtle text-dark"><?= h(strtoupper($dmKey)) ?></span>
                <span class="badge bg-warning-subtle text-dark"><?= h($priorityOptions[$prKey] ?? $prKey) ?></span>
              </div>

              <?php if (!empty($wo['description'])): ?>
                <div class="small text-muted text-break mb-2"><?= nl2br(h((string) $wo['description'])) ?></div>
              <?php endif; ?>

              <?php if ($woAtts): ?>
                <div class="small text-primary mb-2">
                  <i class="fa-solid fa-paperclip me-1"></i> แนบไฟล์ <?= count($woAtts) ?> รายการ
                </div>
              <?php endif; ?>

              <?php
$__mWoSt = strtolower(trim((string) ($wo['status'] ?? '')));
    $__mWoAssignee = trim((string) ($wo['assigned_user_id'] ?? $wo['assigned_to'] ?? $wo['assignee_name'] ?? ''));
$__mWoBranch = trim((string) ($wo['branch_id'] ?? ''));
$__mCanClaimWo = !$isExecReadOnly && (bool) $canUpdateWorkOrder
    && ($hasAllBranches || ($__mWoBranch !== '' && in_array($__mWoBranch, (array) $allowedBranchIds, true)))
    && in_array($__mWoSt, ['submitted', 'assigned'], true)
    && $__mWoAssignee === '';
?>
<?php if ($__mCanClaimWo): ?>
  <form method="post" action="/work_orders.php<?= !empty($returnFilterQuery) ? '?' . h(http_build_query($returnFilterQuery)) : '' ?>" class="mb-2">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="accept_work_order">
    <input type="hidden" name="work_order_id" value="<?= h($wid) ?>">
    <button type="submit" class="btn btn-sm btn-success w-100"><i class="fa-solid fa-hand-holding-hand me-1"></i>รับงาน</button>
  </form>
<?php endif; ?>
<form method="post" action="/work_orders.php<?= $returnFilterQuery ? '?' . h(http_build_query($returnFilterQuery)) : '' ?>" class="d-flex gap-2 mb-2 status-update-form">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="update_status">
                <input type="hidden" name="wo_id" value="<?= h($wid) ?>">
                <select name="status" class="form-select form-select-sm" aria-label="อัปเดตสถานะ">
                  <?php foreach ($statusOptions as $sk => $sv): ?>
                    <option value="<?= h($sk) ?>" <?= $stKey === $sk ? 'selected' : '' ?>><?= h($sv) ?></option>
                  <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-sm btn-outline-primary flex-shrink-0">บันทึก</button>
              </form>
                        <div class="row g-1 mt-1">
                            <div class="col-5">
                                <input type="number" step="0.01" min="0" name="total_cost" form="statusForm_<?= h($wid) ?>" class="form-control form-control-sm" placeholder="ค่าซ่อม (บาท)">
                            </div>
                            <div class="col-7">
                                <input type="text" name="repair_note" form="statusForm_<?= h($wid) ?>" class="form-control form-control-sm" placeholder="รายละเอียด/อะไหล่">
                            </div>
                        <?php $__curApprovalMeta = $costApprovalMetaByWoId[$wid] ?? null; $__curApprovalStatus = strtolower(trim((string) ($__curApprovalMeta['status'] ?? ''))); $__curApprovalNote = trim((string) ($__curApprovalMeta['note'] ?? '')); $__rowCostVal = (float) ($wo['total_cost'] ?? $wo['repair_cost'] ?? $wo['actual_cost'] ?? $wo['cost'] ?? 0); $__canDecideCostRow = (bool) array_intersect(array_map('strtolower', (array) ($woRoleCodes ?? [])), ['system_admin', 'central_maint_mgr', 'regional_manager', 'branch_manager', 'executive', 'executive_auditor', 'exec', 'director', 'ceo', 'gm', 'general_manager', 'vp']) || (function_exists('has_permission') && (bool) has_permission('work_orders.approve_cost')); ?>
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-1 mt-1">
                          <div class="d-flex flex-wrap align-items-center gap-1">
                            <button type="submit" form="statusForm_<?= h($wid) ?>" name="cost_request_mode" value="request_approval" class="btn btn-sm btn-outline-warning text-dark">ส่งขออนุมัติค่าใช้จ่าย</button>
                            <?php if ($__curApprovalStatus === 'pending'): ?>
                              <span class="badge bg-info text-dark">รออนุมัติค่าใช้จ่าย</span>
                            <?php elseif ($__curApprovalStatus === 'approved'): ?>
                              <span class="badge bg-success">อนุมัติค่าใช้จ่ายแล้ว</span>
                            <?php elseif ($__curApprovalStatus === 'revision_requested'): ?>
                              <span class="badge bg-danger">ขอทบทวนค่าใช้จ่าย</span>
                            <?php elseif ($__curApprovalStatus === 'rejected'): ?>
                              <span class="badge bg-dark">ไม่อนุมัติงบประมาณ</span>
                            <?php endif; ?>
                          </div>
                          <?php if ($__curApprovalNote !== ''): ?>
                            <span class="small text-muted">หมายเหตุ: <?= h($__curApprovalNote) ?></span>
                          <?php endif; ?>
                        </div>
                        <?php if ($__curApprovalStatus === 'pending' && $__canDecideCostRow && $__rowCostVal > 0): ?>
                          <form method="post" action="/work_orders.php<?= $returnFilterQuery ? '?' . h(http_build_query($returnFilterQuery)) : '' ?>" class="d-flex flex-wrap gap-1 mt-1">
                            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                            <input type="hidden" name="action" value="decide_cost_approval">
                            <input type="hidden" name="wo_id" value="<?= h($wid) ?>">
                            <input type="text" name="approval_note" class="form-control form-control-sm" style="max-width: 180px;" placeholder="เหตุผล/หมายเหตุพิจารณา">
                            <input type="hidden" name="decision" value="" class="js-cost-decision-input">
                            <button type="submit" name="decision" value="approve" class="btn btn-sm btn-success" onclick="var f=this.closest('form');var i=f&&f.querySelector('.js-cost-decision-input');if(i){i.value='approve';}">อนุมัติ</button>
                            <button type="submit" name="decision" value="revise" class="btn btn-sm btn-outline-danger" onclick="var f=this.closest('form');var i=f&&f.querySelector('.js-cost-decision-input');if(i){i.value='revise';}">ขอทบทวน</button>
                          </form>
                        <?php endif; ?>
                        </div>

              <button
                type="button"
                class="btn btn-sm btn-outline-secondary w-100"
                data-bs-toggle="modal"
                data-bs-target="#woDetailModal"
                onclick='openWorkOrderModal(<?= json_encode($modalPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_TAG) ?>)'
              >
                <i class="fa-regular fa-eye me-1"></i> ดูรายละเอียดและไฟล์แนบ
              </button>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>

      <div class="d-none d-md-block table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th>เลขที่</th>
              <th>สาขา</th>
              <th>สายงาน / เร่งด่วน</th>
              <th>หัวข้อ</th>
              <th>สถานะ</th>
              <th style="min-width: 220px;">อัปเดตสถานะ</th>
              <th style="width: 125px;">รายละเอียด</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$workOrders): ?>
              <tr>
                <td colspan="7" class="text-center text-muted py-4">
                  <?= $hasActiveFilter ? 'ไม่พบรายการใบแจ้งซ่อมที่ตรงกับเงื่อนไขการกรอง' : 'ยังไม่มีรายการใบแจ้งซ่อมในขอบเขตสาขาของคุณ' ?>
                            
                                <button type="button"
                                        class="btn btn-sm btn-outline-dark w-100 mt-1 js-open-wo-schedule"
                                        data-bs-toggle="modal"
                                        data-bs-target="#woScheduleModal"
                                        data-wo-id="<?= h((string)($wo['id'] ?? '')) ?>"
                                        data-wo-number="<?= h((string)($wo['wo_number'] ?? '')) ?>"
                                        data-tech-id="<?= h((string)($wo['assigned_user_id'] ?? '')) ?>">
                                    จัดคิวช่าง
                                </button>
                            </td>
              </tr>
            <?php else: ?>
              <?php foreach ($visibleWorkOrders as $wo): ?>
                <?php
                  $wid = (string) $wo['id'];
                  $woAtts = $attachmentsByWo[$wid] ?? [];
                  $branchDisplay = (string) (($wo['branch_code'] ?? '') ? ($wo['branch_code'] . ' - ' . $wo['branch_name']) : $wo['branch_id']);
                  $stKey = (string) ($wo['status'] ?? '');
                  $prKey = (string) ($wo['priority'] ?? '');
                  $dmKey = (string) ($wo['service_domain'] ?? '');
                  $modalPayload = [
                    'id'             => $wid,
                    'wo_number'      => (string) ($wo['wo_number'] ?? ''),
                    'branch_name'    => $branchDisplay,
                    'service_domain' => $domainOptions[$dmKey] ?? strtoupper($dmKey),
                    'priority'       => $priorityOptions[$prKey] ?? $prKey,
                    'status'         => $statusOptions[$stKey] ?? $stKey,
                    'title'          => (string) ($wo['title'] ?? ''),
                    'description'    => (string) ($wo['description'] ?? ''),
                    'requester_name' => (string) ($wo['requester_name'] ?? '-'),
                    'created_at'     => (string) ($wo['created_at'] ?? ''),
                    'attachments'    => $woAtts,
                  ];
                ?>
                <tr class="<?= h((string) ($woStatusStripMap[strtolower((string) ($wo['status'] ?? ''))]['cls'] ?? 'wo-st-submitted')) ?>">
                  <td class="font-monospace fw-semibold"><?= h((string) $wo['wo_number']) ?></td>
                  <td class="small"><?= h($branchDisplay) ?></td>
                  <td class="small">
                    <span class="badge bg-secondary-subtle text-dark"><?= h(strtoupper($dmKey)) ?></span>
                    <span class="badge bg-warning-subtle text-dark"><?= h($priorityOptions[$prKey] ?? $prKey) ?></span>
                  </td>
                  <td>
                    <div class="fw-semibold"><?= h((string) $wo['title']) ?></div>
                    <?php if (!empty($wo['description'])): ?>
                      <div class="small text-muted text-break"><?= nl2br(h((string) $wo['description'])) ?></div>
                    <?php endif; ?>
                    <?php if ($woAtts): ?>
                      <div class="small text-primary mt-1">
                        <i class="fa-solid fa-paperclip me-1"></i> แนบไฟล์ <?= count($woAtts) ?> รายการ
                      </div>
                    <?php endif; ?>
                  </td>
                  <td><span class="badge bg-primary"><?= h($statusOptions[$stKey] ?? $stKey) ?></span><?php if (!empty($wo['assignee_name'])): ?><div class="small text-success fw-semibold mt-1"><i class="fa-solid fa-user-check me-1"></i>รับงานแล้ว: <?= h((string) $wo['assignee_name']) ?></div><?php endif; ?></td>
                  <td>
<?php
$__woSt = strtolower(trim((string) ($wo['status'] ?? '')));
    $__woAssignee = trim((string) ($wo['assigned_user_id'] ?? $wo['assigned_to'] ?? $wo['assignee_name'] ?? ''));
$__woBranch = trim((string) ($wo['branch_id'] ?? ''));
$__canClaimWo = !$isExecReadOnly && (bool) $canUpdateWorkOrder
    && ($hasAllBranches || ($__woBranch !== '' && in_array($__woBranch, (array) $allowedBranchIds, true)))
    && in_array($__woSt, ['submitted', 'assigned'], true)
    && $__woAssignee === '';
?>
<?php if ($__canClaimWo): ?>
    <form method="post" action="/work_orders.php<?= !empty($returnFilterQuery) ? '?' . h(http_build_query($returnFilterQuery)) : '' ?>" class="d-inline me-1">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="accept_work_order">
        <input type="hidden" name="work_order_id" value="<?= h($wid) ?>">
        <button type="submit" class="btn btn-sm btn-success">รับงาน</button>
    </form>
<?php endif; ?>
<?php $__curApprovalMeta = $costApprovalMetaByWoId[$wid] ?? null; $__curApprovalStatus = strtolower(trim((string) ($__curApprovalMeta['status'] ?? ''))); $__curApprovalNote = trim((string) ($__curApprovalMeta['note'] ?? '')); $__rowCostVal = (float) ($wo['total_cost'] ?? $wo['repair_cost'] ?? $wo['actual_cost'] ?? $wo['cost'] ?? 0); $__canDecideCostRow = (bool) array_intersect(array_map('strtolower', (array) ($woRoleCodes ?? [])), ['system_admin', 'central_maint_mgr', 'regional_manager', 'branch_manager', 'executive', 'executive_auditor', 'exec', 'director', 'ceo', 'gm', 'general_manager', 'vp']) || (function_exists('has_permission') && (bool) has_permission('work_orders.approve_cost')); ?>
<?php if (!$isExecReadOnly && can_edit_work_order_row($wo, $canUpdateWorkOrder, $hasAllBranches, $allowedBranchIds, (string) (trim((string) ($currentUserId ?? $userId ?? $user['id'] ?? ''))))): ?>
                    <form method="post" action="/work_orders.php<?= $returnFilterQuery ? '?' . h(http_build_query($returnFilterQuery)) : '' ?>" id="statusForm_<?= h($wid) ?>" class="d-flex gap-1 status-update-form">
                      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                      <input type="hidden" name="action" value="update_status">
                      <input type="hidden" name="wo_id" value="<?= h($wid) ?>">
                      <select name="status" class="form-select form-select-sm">
                        <?php foreach ($statusOptions as $sk => $sv): ?>
                          <option value="<?= h($sk) ?>" <?= $stKey === $sk ? 'selected' : '' ?>><?= h($sv) ?></option>
                        <?php endforeach; ?>
                      </select>
                      <button type="submit" class="btn btn-sm btn-outline-primary">บันทึก</button>
                    </form>
                        <div class="row g-1 mt-1">
                            <div class="col-5">
                                <input type="number" step="0.01" min="0" name="total_cost" form="statusForm_<?= h($wid) ?>" class="form-control form-control-sm" placeholder="ค่าซ่อม (บาท)">
                            </div>
                            <div class="col-7">
                                <input type="text" name="repair_note" form="statusForm_<?= h($wid) ?>" class="form-control form-control-sm" placeholder="รายละเอียด/อะไหล่">
                            </div>
                        <?php $__curApprovalMeta = $costApprovalMetaByWoId[$wid] ?? null; $__curApprovalStatus = strtolower(trim((string) ($__curApprovalMeta['status'] ?? ''))); $__curApprovalNote = trim((string) ($__curApprovalMeta['note'] ?? '')); $__rowCostVal = (float) ($wo['total_cost'] ?? $wo['repair_cost'] ?? $wo['actual_cost'] ?? $wo['cost'] ?? 0); $__canDecideCostRow = (bool) array_intersect(array_map('strtolower', (array) ($woRoleCodes ?? [])), ['system_admin', 'central_maint_mgr', 'regional_manager', 'branch_manager', 'executive', 'executive_auditor', 'exec', 'director', 'ceo', 'gm', 'general_manager', 'vp']) || (function_exists('has_permission') && (bool) has_permission('work_orders.approve_cost')); ?>
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-1 mt-1">
                          <div class="d-flex flex-wrap align-items-center gap-1">
                            <button type="submit" form="statusForm_<?= h($wid) ?>" name="cost_request_mode" value="request_approval" class="btn btn-sm btn-outline-warning text-dark">ส่งขออนุมัติค่าใช้จ่าย</button>
                            <?php if ($__curApprovalStatus === 'pending'): ?>
                              <span class="badge bg-info text-dark">รออนุมัติค่าใช้จ่าย</span>
                            <?php elseif ($__curApprovalStatus === 'approved'): ?>
                              <span class="badge bg-success">อนุมัติค่าใช้จ่ายแล้ว</span>
                            <?php elseif ($__curApprovalStatus === 'revision_requested'): ?>
                              <span class="badge bg-danger">ขอทบทวนค่าใช้จ่าย</span>
                            <?php elseif ($__curApprovalStatus === 'rejected'): ?>
                              <span class="badge bg-dark">ไม่อนุมัติงบประมาณ</span>
                            <?php endif; ?>
                          </div>
                          <?php if ($__curApprovalNote !== ''): ?>
                            <span class="small text-muted">หมายเหตุ: <?= h($__curApprovalNote) ?></span>
                          <?php endif; ?>
                        </div>
                        </div>
<?php else: ?>
<div class="small text-muted">อ่านอย่างเดียว (เฉพาะสิทธิ์ดำเนินงาน/สาขาที่รับผิดชอบ)</div>
<?php if ($__curApprovalStatus !== ''): ?>
  <div class="d-flex flex-wrap align-items-center gap-1 mt-1">
    <?php if ($__curApprovalStatus === 'pending'): ?>
      <span class="badge bg-info text-dark">รออนุมัติค่าใช้จ่าย (<?= number_format($__rowCostVal, 2) ?> บาท)</span>
    <?php elseif ($__curApprovalStatus === 'approved'): ?>
      <span class="badge bg-success">อนุมัติค่าใช้จ่ายแล้ว (<?= number_format($__rowCostVal, 2) ?> บาท)</span>
    <?php elseif ($__curApprovalStatus === 'revision_requested'): ?>
      <span class="badge bg-danger">ขอทบทวนค่าใช้จ่าย (<?= number_format($__rowCostVal, 2) ?> บาท)</span>
    <?php elseif ($__curApprovalStatus === 'rejected'): ?>
      <span class="badge bg-dark">ไม่อนุมัติงบประมาณ (<?= number_format($__rowCostVal, 2) ?> บาท)</span>
    <?php endif; ?>
    <?php if ($__curApprovalNote !== ''): ?>
      <span class="small text-muted">หมายเหตุ: <?= h($__curApprovalNote) ?></span>
    <?php endif; ?>
  </div>
<?php endif; ?>
<?php endif; ?>
                        <?php if ($__curApprovalStatus === 'pending' && $__canDecideCostRow && $__rowCostVal > 0): ?>
                          <form method="post" action="/work_orders.php<?= $returnFilterQuery ? '?' . h(http_build_query($returnFilterQuery)) : '' ?>" class="d-flex flex-wrap gap-1 mt-1">
                            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                            <input type="hidden" name="action" value="decide_cost_approval">
                            <input type="hidden" name="wo_id" value="<?= h($wid) ?>">
                            <input type="text" name="approval_note" class="form-control form-control-sm" style="max-width: 180px;" placeholder="เหตุผล/หมายเหตุพิจารณา">
                            <input type="hidden" name="decision" value="" class="js-cost-decision-input">
                            <button type="submit" name="decision" value="approve" class="btn btn-sm btn-success" onclick="var f=this.closest('form');var i=f&&f.querySelector('.js-cost-decision-input');if(i){i.value='approve';}">อนุมัติ</button>
                            <button type="submit" name="decision" value="revise" class="btn btn-sm btn-outline-danger" onclick="var f=this.closest('form');var i=f&&f.querySelector('.js-cost-decision-input');if(i){i.value='revise';}">ขอทบทวน</button>
                          </form>
                        <?php endif; ?>
                  </td>
                  <td>
                    <button
                      type="button"
                      class="btn btn-sm btn-outline-secondary w-100"
                      data-bs-toggle="modal"
                      data-bs-target="#woDetailModal"
                      onclick='openWorkOrderModal(<?= json_encode($modalPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_TAG) ?>)'
                    >
                      <i class="fa-regular fa-eye me-1"></i> เปิดดู
                    </button> <a href="print_work_order.php" data-print-wo-link target="_blank" class="btn btn-outline-secondary btn-sm">พิมพ์ใบซ่อม</a>
<?php if (empty($wo['asset_id']) && cmms_can_promote_wo_to_asset((array)($user ?? []), (array)$wo, (bool)($hasAllBranches ?? false), (array)($allowedBranchIds ?? []))): ?>
  <button type="button"
          class="btn btn-sm btn-outline-primary w-100 mt-1 js-open-promote-asset"
          data-bs-toggle="modal"
          data-bs-target="#promoteAssetModal"
          data-wo-id="<?= h((string)($wo['id'] ?? '')) ?>"
          data-wo-number="<?= h((string)($wo['wo_number'] ?? '')) ?>"
          data-suggested-code="<?= h((string)($wo['title'] ?? '')) ?>">
    + เพิ่มเข้าทะเบียน
  </button>
<button type="button" class="btn btn-sm btn-outline-dark w-100 mt-1 js-open-wo-schedule" data-bs-toggle="modal" data-bs-target="#woScheduleModal" data-wo-id="<?= h((string)($wo['id'] ?? '')) ?>" data-wo-number="<?= h((string)($wo['wo_number'] ?? '')) ?>" data-tech-id="<?= h((string)($wo['assigned_user_id'] ?? '')) ?>">จัดคิว / เลือกช่าง</button>
<?php else: ?>
  <a href="assets.php" class="btn btn-sm btn-outline-success w-100 mt-1">ในทะเบียนแล้ว</a>
<?php endif; ?>

                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card border-0 shadow-sm mt-3 mt-md-4">
      <?php if ($__isStaffOrExec): ?>
<?php
$__schedRows = [];
$__schedLogs = [];
$__schedTechs = [];
$__schedErr = '';
if (isset($pdo) && $pdo instanceof PDO) {
    try {
                    $stTech = $pdo->query("
                        SELECT DISTINCT u.id, COALESCE(NULLIF(TRIM(e.full_name), ''), NULLIF(TRIM(u.username), ''), u.id::text) AS display_name
                        FROM public.users u
                        INNER JOIN public.user_roles ur ON ur.user_id = u.id
                        INNER JOIN public.roles r ON r.id = ur.role_id
                        LEFT JOIN public.employees e ON e.id = u.employee_id
                        WHERE u.deleted_at IS NULL
                  AND r.code IN ('system_admin', 'general_technician', 'it_technician')
                        ORDER BY display_name ASC
                        LIMIT 100
                    ");
                    $__schedTechs = $stTech ? ($stTech->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    } catch (Throwable $e) {
        $__schedErr .= 'TECH_ERR: ' . $e->getMessage() . ' ';
    }
    try {
        $stSc = $pdo->query("
            SELECT s.id, s.work_order_id, s.assigned_user_id, s.scheduled_start, s.scheduled_end,
                   s.schedule_status, s.note,
                   wo.wo_number, wo.title AS wo_title,
                   COALESCE(NULLIF(TRIM(u.username), ''), '-') AS tech_name
            FROM public.work_order_schedules s
            LEFT JOIN public.work_orders wo ON wo.id = s.work_order_id
            LEFT JOIN public.users u ON u.id = s.assigned_user_id
            ORDER BY s.created_at DESC NULLS LAST, s.scheduled_start ASC
            LIMIT 15
        ");
        $__schedRows = $stSc ? ($stSc->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    } catch (Throwable $e) {
        $__schedErr .= 'SCHED_ERR: ' . $e->getMessage() . ' ';
    }
    try {
        $stLg = $pdo->query("
            SELECT l.changed_at, l.reason, l.new_start, l.new_end,
                   wo.wo_number,
                   COALESCE(NULLIF(TRIM(tu.username), ''), '-') AS to_tech_name
            FROM public.work_order_assignment_logs l
            LEFT JOIN public.work_orders wo ON wo.id = l.work_order_id
            LEFT JOIN public.users tu ON tu.id = l.to_user_id
            ORDER BY l.changed_at DESC
            LIMIT 10
        ");
        $__schedLogs = $stLg ? ($stLg->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    } catch (Throwable $e) {
        $__schedErr .= 'LOG_ERR: ' . $e->getMessage() . ' ';
    }
}
?>
<div class="container-fluid my-4" id="woSchedulePanel">
    <?php if ($__schedErr !== ''): ?>
        <div class="alert alert-warning small"><?= h($__schedErr) ?></div>
    <?php endif; ?>
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-white fw-bold">ตารางคิวช่างและนัดหมายใบแจ้งซ่อม (ล่าสุด 15 รายการ)</div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>เลขใบงาน</th>
                            <th>ชื่องาน</th>
                            <th>ช่างผู้รับผิดชอบ</th>
                            <th>ช่วงเวลานัดหมาย</th>
                            <th>สถานะคิว</th>
                            <th>หมายเหตุ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($__schedRows)): ?>
                            <tr><td colspan="6" class="text-center text-muted py-3">ยังไม่มีรายการคิวงาน</td></tr>
                        <?php else: ?>
                            <?php foreach ($__schedRows as $sr): ?>
                                <tr>
                                    <td><?= h((string)($sr['wo_number'] ?? '')) ?></td>
                                    <td><?= h((string)($sr['wo_title'] ?? '')) ?></td>
                                    <td><?= h((string)($sr['tech_name'] ?? '-')) ?></td>
                                    <td><?= h((string)($sr['scheduled_start'] ?? '')) ?> - <?= h((string)($sr['scheduled_end'] ?? '')) ?></td>
                                    <td><?= h((string)($sr['schedule_status'] ?? '')) ?></td>
                                    <td><?= h((string)($sr['note'] ?? '-')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-bold">ประวัติการจัดคิวและเลื่อนนัดล่าสุด</div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>เวลาที่เปลี่ยน</th>
                            <th>เลขใบงาน</th>
                            <th>ช่างที่รับมอบหมาย</th>
                            <th>ช่วงเวลาใหม่</th>
                            <th>เหตุผล</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($__schedLogs)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-3">ยังไม่มีประวัติการเปลี่ยนคิว</td></tr>
                        <?php else: ?>
                            <?php foreach ($__schedLogs as $lg): ?>
                                <tr>
                                    <td><?= h((string)($lg['changed_at'] ?? '')) ?></td>
                                    <td><?= h((string)($lg['wo_number'] ?? '')) ?></td>
                                    <td><?= h((string)($lg['to_tech_name'] ?? '-')) ?></td>
                                    <td><?= h((string)($lg['new_start'] ?? '')) ?> - <?= h((string)($lg['new_end'] ?? '')) ?></td>
                                    <td><?= h((string)($lg['reason'] ?? '-')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>


<div class="card-header bg-white fw-bold d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 py-3">
        <span class="text-break">ประวัติการซ่อมตามรหัสเครื่อง (อ้างอิงจากใบแจ้งซ่อมในขอบเขตสิทธิ์ของคุณ)</span>
        <form method="get" class="d-flex flex-column flex-sm-row gap-2">
          <input type="text" name="machine_code" value="<?= h($machineFilterRaw) ?>" placeholder="เช่น 001, 002, POS-02" class="form-control form-control-sm">
          <div class="d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-primary flex-fill text-nowrap">ค้นหาประวัติ</button>
            <a href="/work_orders.php" class="btn btn-sm btn-outline-secondary text-nowrap">ล้าง</a>
          </div>
        </form>
      </div>
<?php endif; ?>
      <div class="card-body">
        <?php if (empty($machineHistoryGroups)): ?>
          <div class="text-muted small py-2">ไม่พบประวัติการซ่อมตามรหัสเครื่องที่ค้นหา</div>
        <?php else: ?>
          <div class="row g-3">
            <?php foreach ($machineHistoryGroups as $grp): ?>
              <div class="col-12 col-md-6">
                <div class="border rounded p-3 h-100 bg-light-subtle">
                  <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                    <strong class="text-primary text-break">รหัสอ้างอิง: <?= h((string) $grp['code']) ?></strong>
                    <span class="badge bg-dark flex-shrink-0">ซ่อมแล้ว <?= (int) $grp['count'] ?> ครั้ง</span>
                  </div>
                  <ul class="list-unstyled small mb-0">
                    <?php foreach ($grp['items'] as $it): ?>
                      <?php $itSt = (string) ($it['status'] ?? 'submitted'); ?>
                      <li class="py-1 border-top">
                        <span class="badge bg-secondary"><?= h($statusOptions[$itSt] ?? $itSt) ?></span>
                        <strong class="text-break"><?= h((string) ($it['wo_number'] ?? '')) ?></strong> - <span class="text-break"><?= h((string) ($it['title'] ?? '')) ?></span>
                        <div class="text-muted"><?= h((string) ($it['created_at'] ?? '')) ?></div>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </main>

  <div class="modal fade" id="woDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title fw-bold text-break" id="woModalTitle">รายละเอียดใบแจ้งซ่อม</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
        </div>
        <div class="modal-body">
          <div class="row g-2 mb-3 small">
            <div class="col-12 col-md-6 text-break"><strong>สาขา:</strong> <span id="woModalBranch">-</span></div>
            <div class="col-12 col-md-6 text-break"><strong>สายงาน / ความเร่งด่วน:</strong> <span id="woModalDomainPriority">-</span></div>
            <div class="col-12 col-md-6 text-break"><strong>สถานะ:</strong> <span id="woModalStatus">-</span></div>
            <div class="col-12 col-md-6 text-break"><strong>ผู้แจ้ง / เวลา:</strong> <span id="woModalRequester">-</span></div>
            <div class="col-12 text-break"><strong>นัดหมาย / ช่างผู้รับผิดชอบ:</strong> <span id="woModalScheduleSummary">รอจัดคิวช่าง</span></div>
          </div>

          <div class="mb-3">
            <div class="fw-semibold mb-1">หัวข้อปัญหา</div>
            <div class="p-2 bg-light rounded border text-break" id="woModalSubject">-</div>
          </div>

          <div class="mb-3">
            <div class="fw-semibold mb-1">รายละเอียดเพิ่มเติม</div>
            <div class="p-2 bg-light rounded border text-break" style="white-space: pre-line;" id="woModalDesc">-</div>
          </div>

          <div>
            <div class="fw-semibold mb-2">ไฟล์แนบ (<span id="woModalAttachCount">0</span>)</div>
            <div id="woModalAttachments" class="row g-2"></div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary w-100 w-sm-auto" data-bs-dismiss="modal">ปิด</button>
        </div>
      </div>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    const domainSel = document.getElementById('serviceDomain');
    const branchSel = document.getElementById('woBranchSelect');
    const assetGrp = document.getElementById('assetSelectGroup');
    const vehicleGrp = document.getElementById('vehicleSelectGroup');
    const assetSelect = document.getElementById('assetSelect');
    const vehicleSelect = document.getElementById('vehicleSelect');

    function matchesSelectedDomain(opt, selectedDomain) {
      if (!selectedDomain) return true;
      const dom = String(selectedDomain).toLowerCase().trim();
      const optDom = String(opt.dataset.domain || '').toLowerCase().trim();
      const catCode = String(opt.dataset.categoryCode || '').toLowerCase().trim();

      if (dom === 'fleet' || dom === 'vehicle') {
        return optDom === 'fleet' || optDom === 'vehicle' || catCode === 'vehicle' || catCode.includes('vehicle');
      }
      if (dom === 'general' || dom === 'other') {
        return optDom === 'general' || optDom === 'other' || ['other_asset', 'other', 'general'].includes(catCode);
      }
      if (dom === 'it') {
        return optDom === 'it' || ['pos_terminal', 'receipt_printer', 'barcode_scanner', 'network_device', 'ups', 'it'].includes(catCode);
      }
      return optDom === dom || catCode === dom;
    }

    function matchesSelectedDomain(opt, selectedDomain) {
      const dom = String(selectedDomain || '').toLowerCase().trim();
      if (!dom || dom === 'all') return true;
      const optDom = String(opt.dataset.domain || '').toLowerCase().trim();
      const catCode = String(opt.dataset.categoryCode || '').toLowerCase().trim();
      if (!optDom && !catCode) return true;
      if (dom === 'it') {
        return optDom === 'it' || ['pos_terminal', 'receipt_printer', 'barcode_scanner', 'network_device', 'ups', 'it', 'pos'].includes(catCode);
      }
      if (dom === 'facility') {
        return optDom === 'facility' || ['facility', 'aircon', 'ac', 'electrical', 'plumbing', 'building'].includes(catCode);
      }
      if (dom === 'machinery') {
        return optDom === 'machinery' || ['machinery', 'machine', 'equipment'].includes(catCode);
      }
      if (dom === 'general') {
        return optDom === 'general' || catCode === 'general';
      }
      return optDom === dom || catCode === dom;
    }

    function matchesSelectedDomain(opt, selectedDomain) {
      const dom = String(selectedDomain || '').toLowerCase().trim();
      if (!dom || dom === 'all') return true;
      const optDom = String(opt.dataset.domain || '').toLowerCase().trim();
      const catCode = String(opt.dataset.categoryCode || '').toLowerCase().trim();
      if (dom === 'it') {
        return optDom === 'it' || ['it-01', 'it', 'pos_terminal', 'receipt_printer', 'barcode_scanner', 'network_device', 'ups'].includes(catCode);
      }
      if (dom === 'facility') {
        return optDom === 'facility' || ['fac-01', 'facility', 'aircon', 'ac', 'electrical', 'plumbing', 'building'].includes(catCode);
      }
      if (dom === 'machinery') {
        return optDom === 'machinery' || ['mch-01', 'machinery', 'machine', 'equipment'].includes(catCode);
      }
      if (dom === 'general') {
        return optDom === 'general' || ['gen-01', 'other_asset', 'vehicle', 'general'].includes(catCode);
      }
      return optDom === dom || catCode === dom;
    }

    function filterOptionsByBranchAndDomain(selectEl, selectedBranch, selectedDomain, enforceDomain) {
      if (!selectEl) return;
      Array.from(selectEl.options).forEach(function (opt) {
        opt.disabled = false;
        if (!opt.value) {
          opt.hidden = false;
          return;
        }
        const optBranch = opt.dataset.branch || '';
        const branchMatch = !selectedBranch || !optBranch || optBranch === selectedBranch;
        const domainMatch = !enforceDomain || matchesSelectedDomain(opt, selectedDomain);
        const match = branchMatch && domainMatch;
        opt.hidden = !match;
        if (!match && opt.selected) {
          selectEl.value = '';
        }
      });
    }

    function syncTargetPicker() {
      const currentDomain = domainSel ? String(domainSel.value || '').toLowerCase().trim() : '';
      const isFleet = currentDomain === 'fleet';
      assetGrp?.classList.toggle('d-none', isFleet);
      vehicleGrp?.classList.toggle('d-none', !isFleet);
      const currentBranch = branchSel ? branchSel.value : '';
      filterOptionsByBranchAndDomain(assetSelect, currentBranch, currentDomain, true);
      filterOptionsByBranchAndDomain(vehicleSelect, currentBranch, currentDomain, false);
    }

    domainSel?.addEventListener('change', syncTargetPicker);
    branchSel?.addEventListener('change', syncTargetPicker);
    syncTargetPicker();

    document.querySelectorAll('form').forEach(function (formEl) {
      formEl.addEventListener('submit', function () {
        const submitBtn = formEl.querySelector('button[type="submit"]');
        if (submitBtn && formEl.method.toLowerCase() === 'post') {
          submitBtn.disabled = true;
        }
      });
    });

    function escapeHtmlWo(str) {
      return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
    }

    function isSafeAttachmentUrl(rawUrl) {
      if (!rawUrl || typeof rawUrl !== 'string') return false;
      const trimmed = rawUrl.trim();
      if (trimmed === '' || trimmed === '#') return false;
      return /^(https?:\/\/|\/)/i.test(trimmed) && !/^javascript:/i.test(trimmed);
    }

    function openWorkOrderModal(data) {
      document.getElementById('woModalTitle').textContent = 'รายละเอียดใบแจ้งซ่อม: ' + (data.wo_number || '');
      document.getElementById('woModalBranch').textContent = data.branch_name || '-';
      document.getElementById('woModalDomainPriority').textContent = (data.service_domain || '-') + ' / ' + (data.priority || '-');
      document.getElementById('woModalStatus').textContent = data.status || '-';
      document.getElementById('woModalRequester').textContent = (data.requester_name || '-') + (data.created_at ? ' (' + data.created_at + ')' : '');
      const schedEl = document.getElementById('woModalScheduleSummary'); if (schedEl) { schedEl.textContent = data.schedule_summary || 'รอจัดคิวช่าง'; }
      document.getElementById('woModalSubject').textContent = data.title || '-';
      document.getElementById('woModalDesc').textContent = data.description || '-';

      const list = Array.isArray(data.attachments) ? data.attachments : [];
      document.getElementById('woModalAttachCount').textContent = String(list.length);
      const container = document.getElementById('woModalAttachments');
      container.innerHTML = '';

      if (list.length === 0) {
        container.innerHTML = '<div class="col-12 text-muted small">ไม่มีไฟล์แนบในใบงานนี้</div>';
        return;
      }

      list.forEach(function (att) {
        const col = document.createElement('div');
        col.className = 'col-12 col-md-6';
        const mime = typeof att.mime_type === 'string' ? att.mime_type.toLowerCase() : '';
        const safeName = escapeHtmlWo(att.original_name || 'attachment');
        const hasValidUrl = isSafeAttachmentUrl(att.url);
        const safeUrl = hasValidUrl ? escapeHtmlWo(att.url.trim()) : '';
        const isImage = hasValidUrl && (mime.startsWith('image/') || /\.(jpg|jpeg|png|webp|gif)$/i.test(safeUrl));

        const actionHtml = hasValidUrl
          ? `<a href="${safeUrl}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary w-100">
               <i class="fa-solid fa-arrow-up-right-from-square me-1"></i> เปิดดูไฟล์
             </a>`
          : `<span class="badge bg-warning-subtle text-dark">ไม่พบลิงก์ไฟล์แนบ</span>`;

        col.innerHTML = `
          <div class="border rounded p-2 h-100 d-flex flex-column justify-content-between">
            <div>
              <div class="fw-semibold small text-truncate mb-1" title="${safeName}">${safeName}</div>
              ${isImage
                ? `<a href="${safeUrl}" target="_blank" rel="noopener noreferrer">
                     <img src="${safeUrl}" alt="${safeName}" class="img-fluid rounded mb-2" style="max-height: 180px; object-fit: cover;">
                   </a>`
                : `<div class="py-3 text-center bg-light rounded mb-2 small text-muted">
                     <i class="fa-regular fa-file-lines fa-2x d-block mb-1"></i>เอกสารแนบ
                   </div>`
              }
            </div>
            <div>${actionHtml}</div>
          </div>
        `;
        container.appendChild(col);
      });
    }
  </script>
<script>
/* WO_ROW_PRINT_PARAM */
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('a[data-print-wo-link]').forEach(function (link) {
    var row = link.closest('tr');
    if (!row) return;
    var text = (row.innerText || row.textContent || '');
    var m = text.match(/\bWO-[A-Za-z0-9_-]+\b/);
    if (m && m[0]) {
      link.setAttribute('href', 'print_work_order.php?wo=' + encodeURIComponent(m[0]));
    }
  });
});
</script>

<div class="modal fade" id="promoteAssetModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">เพิ่มเข้าทะเบียนอุปกรณ์ย้อนหลัง</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="promote_wo_to_asset">
        <input type="hidden" name="wo_id" id="promoteWoId" value="">
        <div class="mb-2 small text-muted">
          ใบแจ้งซ่อม: <strong id="promoteWoNumber">-</strong>
        </div>
        <div class="mb-3">
          <label for="promoteAssetCode" class="form-label fw-semibold">รหัสเครื่อง / ชื่ออุปกรณ์ / Serial</label>
          <input type="text" class="form-control" name="custom_asset_code" id="promoteAssetCode" required placeholder="เช่น POS-01, AC-BR01, S/N 12345">
          <div class="form-text">ระบบจะเช็กซ้ำและจำแนกหมวดหมู่ตามสายงานของใบแจ้งซ่อมให้อัตโนมัติ</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">ยกเลิก</button>
        <button type="submit" class="btn btn-primary">บันทึกเข้าทะเบียน</button>
      </div>
    </form>
  </div>
</div>
<script>
document.addEventListener('click', function (e) {
  const btn = e.target.closest('.js-open-promote-asset');
  if (!btn) return;
  document.getElementById('promoteWoId').value = btn.getAttribute('data-wo-id') || '';
  document.getElementById('promoteWoNumber').textContent = btn.getAttribute('data-wo-number') || '-';
  document.getElementById('promoteAssetCode').value = btn.getAttribute('data-suggested-code') || '';
});
</script>


<?php
$__schedRows = [];
$__schedLogs = [];
$__schedTechs = [];
$__schedErr = '';
if (isset($pdo) && $pdo instanceof PDO) {
    try {
            $stTech = $pdo->query("
                SELECT DISTINCT u.id, COALESCE(NULLIF(TRIM(e.full_name), ''), NULLIF(TRIM(u.username), ''), u.id::text) AS display_name
                FROM public.users u
                INNER JOIN public.user_roles ur ON ur.user_id = u.id
                INNER JOIN public.roles r ON r.id = ur.role_id
                LEFT JOIN public.employees e ON e.id = u.employee_id
                WHERE u.deleted_at IS NULL
                  AND r.code IN ('system_admin', 'general_technician', 'it_technician')
                ORDER BY display_name ASC
                LIMIT 100
            ");
                    $__schedTechs = $stTech ? ($stTech->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    } catch (Throwable $e) {
        $__schedErr .= 'TECH_ERR: ' . $e->getMessage() . ' ';
    }
    try {
        $stSc = $pdo->query("
            SELECT s.id, s.work_order_id, s.assigned_user_id, s.scheduled_start, s.scheduled_end,
                   s.schedule_status, s.note,
                   wo.wo_number, wo.title AS wo_title,
                   COALESCE(NULLIF(TRIM(u.username), ''), '-') AS tech_name
            FROM public.work_order_schedules s
            LEFT JOIN public.work_orders wo ON wo.id = s.work_order_id
            LEFT JOIN public.users u ON u.id = s.assigned_user_id
            ORDER BY s.created_at DESC NULLS LAST, s.scheduled_start ASC
            LIMIT 15
        ");
        $__schedRows = $stSc ? ($stSc->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    } catch (Throwable $e) {
        $__schedErr .= 'SCHED_ERR: ' . $e->getMessage() . ' ';
    }
    try {
        $stLg = $pdo->query("
            SELECT l.changed_at, l.reason, l.new_start, l.new_end,
                   wo.wo_number,
                   COALESCE(NULLIF(TRIM(tu.username), ''), '-') AS to_tech_name
            FROM public.work_order_assignment_logs l
            LEFT JOIN public.work_orders wo ON wo.id = l.work_order_id
            LEFT JOIN public.users tu ON tu.id = l.to_user_id
            ORDER BY l.changed_at DESC
            LIMIT 10
        ");
        $__schedLogs = $stLg ? ($stLg->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    } catch (Throwable $e) {
        $__schedErr .= 'LOG_ERR: ' . $e->getMessage() . ' ';
    }
}
?>

<div class="modal fade" id="woScheduleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">จัดคิวช่าง / กำหนดนัดหมาย</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" value="save_wo_schedule">
                <input type="hidden" name="wo_id" id="woScheduleWoId" value="">
                <div class="mb-2 small text-muted">
                    ใบแจ้งซ่อม: <strong id="woScheduleWoNumber">-</strong>
                </div>
                <div class="mb-3">
                    <label for="woScheduleTech" class="form-label fw-semibold">ช่างผู้รับผิดชอบ</label>
                    <select name="assigned_user_id" id="woScheduleTech" class="form-select">
                        <option value="">-- ไม่ระบุ / รอจัดสรร --</option>
                        <?php foreach ($__schedTechs as $stU): ?>
                            <option value="<?= h((string)($stU['id'] ?? '')) ?>"><?= h((string)($stU['display_name'] ?? '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label for="woScheduleStart" class="form-label fw-semibold">วันเวลาเริ่มนัด</label>
                        <input type="datetime-local" name="scheduled_start" id="woScheduleStart" class="form-control" required>
                    </div>
                    <div class="col-md-6">
                        <label for="woScheduleEnd" class="form-label fw-semibold">วันเวลาสิ้นสุดนัด</label>
                        <input type="datetime-local" name="scheduled_end" id="woScheduleEnd" class="form-control" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label for="woScheduleStatus" class="form-label fw-semibold">สถานะคิว</label>
                    <select name="schedule_status" id="woScheduleStatus" class="form-select">
                        <option value="planned">planned (วางแผนแล้ว)</option>
                        <option value="confirmed">confirmed (ยืนยันนัดหมาย)</option>
                        <option value="in_progress">in_progress (กำลังเข้าหน้างาน)</option>
                        <option value="rescheduled">rescheduled (เลื่อนนัด)</option>
                        <option value="completed">completed (เสร็จสิ้นตามนัด)</option>
                        <option value="cancelled">cancelled (ยกเลิกคิว)</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="woScheduleReason" class="form-label fw-semibold">เหตุผลการจัดคิว / การเลื่อนนัด</label>
                    <input type="text" name="reason" id="woScheduleReason" class="form-control" placeholder="เช่น มอบหมายช่างประจำสาขา หรือ เลื่อนตามคิวอะไหล่">
                </div>
                <div class="mb-2">
                    <label for="woScheduleNote" class="form-label fw-semibold">หมายเหตุหน้างาน</label>
                    <input type="text" name="note" id="woScheduleNote" class="form-control" placeholder="รายละเอียดเพิ่มเติม">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">ยกเลิก</button>
                <button type="submit" class="btn btn-primary">บันทึกคิวงาน</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.js-open-wo-schedule');
    if (!btn) return;
    document.getElementById('woScheduleWoId').value = btn.getAttribute('data-wo-id') || '';
    document.getElementById('woScheduleWoNumber').textContent = btn.getAttribute('data-wo-number') || '-';
    const techSelect = document.getElementById('woScheduleTech');
    if (techSelect) {
        techSelect.value = btn.getAttribute('data-tech-id') || '';
    }
    const startInput = document.getElementById('woScheduleStart');
    const endInput = document.getElementById('woScheduleEnd');
    if (startInput && endInput && !startInput.value) {
        const now = new Date();
        now.setMinutes(0, 0, 0);
        now.setHours(now.getHours() + 1);
        const pad = (n) => String(n).padStart(2, '0');
        const fmt = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
        startInput.value = fmt(now);
        const end = new Date(now.getTime() + 60 * 60 * 1000);
        endInput.value = fmt(end);
    }
});
</script>

<script>
document.addEventListener('DOMContentLoaded', function () {
  const params = new URLSearchParams(window.location.search);
  const focusWoId = (params.get('wo_id') || '').trim();
  if (!focusWoId || typeof openWorkOrderModal !== 'function') return;

  const triggerBtn = Array.from(document.querySelectorAll('[onclick*="openWorkOrderModal"]')).find(function (el) {
    const raw = el.getAttribute('onclick') || '';
    return raw.includes(focusWoId);
  });

  if (triggerBtn) {
    triggerBtn.click();
  }
});
</script>
</body>
</html>
