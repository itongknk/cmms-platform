<?php
declare(strict_types=1);

function cmms_prov_pdo(?PDO $pdo = null): PDO
{
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    if (function_exists('db')) {
        return db();
    }
    throw new RuntimeException('ไม่พบการเชื่อมต่อฐานข้อมูล (PDO)');
}

function cmms_prov_audit(?PDO $pdo, ?string $orgId, ?string $actorUserId, string $action, string $entityType, string $entityId, array $oldVals, array $newVals): void
{
    if (!function_exists('write_audit')) {
        return;
    }
    try {
        write_audit($orgId, null, $actorUserId, $action, $entityType, $entityId, $oldVals, $newVals);
    } catch (Throwable $e) {
        error_log('[tenant_provisioning audit] ' . $e->getMessage());
    }
}

function cmms_submit_tenant_request(array $input, ?string $traceId = null, ?PDO $pdo = null): array
{
    $db = cmms_prov_pdo($pdo);

    $lineUserId   = trim((string)($input['line_user_id'] ?? ''));
    $lineName     = trim((string)($input['line_display_name'] ?? '')) ?: null;
    $linePicture  = trim((string)($input['line_picture_url'] ?? '')) ?: null;
    $orgName      = trim((string)($input['org_name'] ?? ''));
    $businessType = trim((string)($input['business_type'] ?? 'general')) ?: 'general';
    $contactName  = trim((string)($input['contact_name'] ?? ''));
    $contactPhone = trim((string)($input['contact_phone'] ?? ''));

    if ($lineUserId === '' || $orgName === '' || $contactName === '' || $contactPhone === '') {
        throw new InvalidArgumentException('กรุณากรอกข้อมูลการเปิดหน่วยงานให้ครบถ้วน');
    }

    $traceId = $traceId ?: (function_exists('cmms_trace_id') ? cmms_trace_id() : bin2hex(random_bytes(12)));

    $checkStmt = $db->prepare(
        "SELECT id, trace_id, org_name, business_type, contact_name, contact_phone, status, created_at
         FROM public.tenant_requests
         WHERE line_user_id = :line_user_id AND status = 'pending'
         ORDER BY id DESC LIMIT 1"
    );
    $checkStmt->execute([':line_user_id' => $lineUserId]);
    $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        return ['already_pending' => true, 'request' => $existing, 'trace_id' => $existing['trace_id']];
    }

    $insStmt = $db->prepare(
        "INSERT INTO public.tenant_requests (
            trace_id, line_user_id, line_display_name, line_picture_url,
            org_name, business_type, contact_name, contact_phone, status
         ) VALUES (
            :trace_id, :line_user_id, :line_display_name, :line_picture_url,
            :org_name, :business_type, :contact_name, :contact_phone, 'pending'
         )
         RETURNING *"
    );
    $insStmt->execute([
        ':trace_id'          => $traceId,
        ':line_user_id'      => $lineUserId,
        ':line_display_name' => $lineName,
        ':line_picture_url'  => $linePicture,
        ':org_name'          => $orgName,
        ':business_type'     => $businessType,
        ':contact_name'      => $contactName,
        ':contact_phone'     => $contactPhone,
    ]);
    $created = $insStmt->fetch(PDO::FETCH_ASSOC);

    cmms_prov_audit($db, null, null, 'tenant_request.submitted', 'tenant_requests', (string)$created['id'], [], [
        'trace_id'      => $traceId,
        'org_name'      => $orgName,
        'business_type' => $businessType,
        'line_user_id'  => $lineUserId,
    ]);

    return ['already_pending' => false, 'request' => $created, 'trace_id' => $traceId];
}

function cmms_approve_tenant_request(int $requestId, ?string $reviewedByUserId = null, string $planCode = 'starter', ?string $traceId = null, ?PDO $pdo = null): array
{
    $db = cmms_prov_pdo($pdo);
    $traceId = $traceId ?: (function_exists('cmms_trace_id') ? cmms_trace_id() : bin2hex(random_bytes(12)));

    $db->beginTransaction();
    try {
        $reqStmt = $db->prepare("SELECT * FROM public.tenant_requests WHERE id = :id FOR UPDATE");
        $reqStmt->execute([':id' => $requestId]);
        $req = $reqStmt->fetch(PDO::FETCH_ASSOC);

        if (!$req) {
            throw new RuntimeException('ไม่พบคำขอเปิดหน่วยงาน #' . $requestId);
        }
        if ($req['status'] !== 'pending') {
            throw new RuntimeException('คำขอนี้ถูกดำเนินการไปแล้ว (สถานะ: ' . $req['status'] . ')');
        }

        $orgCode = 'ORG-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $orgStmt = $db->prepare(
            "INSERT INTO public.organizations (code, name, is_active, status, plan_code)
             VALUES (:code, :name, TRUE, 'active', :plan_code)
             RETURNING id, code, name, status, plan_code"
        );
        $orgStmt->execute([
            ':code'      => $orgCode,
            ':name'      => $req['org_name'],
            ':plan_code' => $planCode,
        ]);
        $org = $orgStmt->fetch(PDO::FETCH_ASSOC);
        $orgId = (string)$org['id'];

        $branchStmt = $db->prepare(
            "INSERT INTO public.branches (organization_id, code, name, timezone, is_active)
             VALUES (:organization_id, 'HQ', :name, 'Asia/Bangkok', TRUE)
             RETURNING id, code, name"
        );
        $branchStmt->execute([
            ':organization_id' => $orgId,
            ':name'            => $req['org_name'] . ' (สำนักงานใหญ่)',
        ]);
        $branch = $branchStmt->fetch(PDO::FETCH_ASSOC);

        $baseUsername = 'admin_' . preg_replace('/[^a-zA-Z0-9_]/', '', substr((string)$req['line_user_id'], -8));
        if ($baseUsername === 'admin_') {
            $baseUsername = 'admin_' . substr(bin2hex(random_bytes(3)), 0, 6);
        }
        $username = $baseUsername . '_' . substr(bin2hex(random_bytes(2)), 0, 4);

        $userStmt = $db->prepare(
            "INSERT INTO public.users (organization_id, username, line_user_id, status, line_notify_enabled, is_platform_admin)
             VALUES (:organization_id, :username, :line_user_id, 'active', TRUE, FALSE)
             RETURNING id, username, line_user_id, status"
        );
        $userStmt->execute([
            ':organization_id' => $orgId,
            ':username'        => $username,
            ':line_user_id'    => $req['line_user_id'],
        ]);
        $adminUser = $userStmt->fetch(PDO::FETCH_ASSOC);

        $seedRolesStmt = $db->prepare(
            "INSERT INTO public.roles (organization_id, code, name, description, is_system)
             SELECT :organization_id, src.code, src.name, src.description, src.is_system
             FROM public.roles src
             WHERE src.organization_id = '11111111-1111-4111-8111-111111111111'
             ON CONFLICT (organization_id, code) DO NOTHING"
        );
        $seedRolesStmt->execute([':organization_id' => $orgId]);

        $roleStmt = $db->prepare(
            "INSERT INTO public.user_roles (user_id, role_id, assigned_by)
             SELECT :user_id, r.id, :assigned_by
             FROM public.roles r
             WHERE r.code = 'system_admin' AND r.organization_id = :organization_id
             ON CONFLICT (user_id, role_id) DO NOTHING"
        );
        $roleStmt->execute([
            ':user_id'         => $adminUser['id'],
            ':assigned_by'     => ($reviewedByUserId && $reviewedByUserId !== '') ? $reviewedByUserId : null,
            ':organization_id' => $orgId,
        ]);

        $catStmt = $db->query("SELECT id FROM public.issue_categories ORDER BY id ASC LIMIT 1");
        $defaultCategoryId = $catStmt ? $catStmt->fetchColumn() : false;
        $seededTemplates = 0;

        if ($defaultCategoryId !== false && $defaultCategoryId !== null) {
            $starterTitles = [
                'แจ้งปัญหาการใช้งาน / อุปกรณ์ขัดข้อง',
                'ขอตรวจสอบหรือซ่อมบำรุงหน้างาน',
                'ขอติดตั้งหรือตั้งค่าเพิ่มเติม',
                'แจ้งเหตุเร่งด่วนที่กระทบการทำงาน',
            ];
            $tplStmt = $db->prepare(
                "INSERT INTO public.issue_templates (category_id, title, default_priority, sort_order, is_active)
                 VALUES (:category_id, :title, 'normal', :sort_order, TRUE)
                 ON CONFLICT (category_id, title) DO NOTHING"
            );
            foreach ($starterTitles as $idx => $title) {
                $tplStmt->execute([
                    ':category_id' => (int)$defaultCategoryId,
                    ':title'       => $title,
                    ':sort_order'  => ($idx + 1) * 10,
                ]);
                if ($tplStmt->rowCount() > 0) {
                    $seededTemplates++;
                }
            }
        }

        $updReqStmt = $db->prepare(
            "UPDATE public.tenant_requests
             SET status = 'approved',
                 reviewed_by = NULL,
                 reviewed_at = NOW(),
                 created_organization_id = :created_organization_id,
                 updated_at = NOW()
             WHERE id = :id"
        );
        $updReqStmt->execute([
            ':created_organization_id' => $orgId,
            ':id'                      => $requestId,
        ]);

        cmms_prov_audit($db, $orgId, $reviewedByUserId, 'tenant_request.approved', 'organizations', $orgId, [], [
            'trace_id'         => $traceId,
            'request_id'       => $requestId,
            'org_code'         => $org['code'],
            'branch_id'        => $branch['id'],
            'admin_user_id'    => $adminUser['id'],
            'seeded_templates' => $seededTemplates,
        ]);

        $db->commit();

        return [
            'organization'     => $org,
            'branch'           => $branch,
            'admin_user'       => $adminUser,
            'seeded_templates' => $seededTemplates,
            'trace_id'         => $traceId,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}