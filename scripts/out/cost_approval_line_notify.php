<?php
// Helper functions for cost approval request & decision notification in line_notify.php

function cmms_find_cost_approver_user_ids(string $orgId, ?string $branchId = null, bool $hasBranchScopeFilter = false): array {
    $orgId = trim($orgId);
    if ($orgId === '') { return []; }

    $execRoles = [
        'executive', 'executive_auditor', 'exec', 'director', 'ceo', 'gm',
        'general_manager', 'vp', 'central_maint_mgr', 'regional_manager',
        'branch_manager', 'department_head', 'system_admin'
    ];
    $placeholders = implode(',', array_fill(0, count($execRoles), '?'));

    $sql = "
        SELECT DISTINCT u.id
        FROM users u
        LEFT JOIN user_roles ur ON ur.user_id = u.id
        LEFT JOIN roles r ON r.id = ur.role_id
        LEFT JOIN role_permissions rp ON rp.role_id = r.id
        LEFT JOIN permissions p ON p.id = rp.permission_id
        WHERE u.organization_id = ?
          AND u.deleted_at IS NULL
          AND COALESCE(u.status, 'active') = 'active'
          AND (
              LOWER(COALESCE(p.code, '')) = 'work_orders.approve'
              OR LOWER(COALESCE(r.code, '')) IN ({$placeholders})
          )
    ";
    $params = array_merge([$orgId], $execRoles);

    if ($hasBranchScopeFilter && $branchId !== null && trim($branchId) !== '') {
        $sql .= "
          AND (
              EXISTS (
                  SELECT 1 FROM user_branch_scopes ubs
                  WHERE ubs.user_id = u.id
                    AND (
                        LOWER(COALESCE(ubs.scope_type, '')) IN ('all', 'all_branches', 'organization')
                        OR ubs.branch_id = ?
                    )
              )
              OR u.branch_id = ?
          )
        ";
        $params[] = trim($branchId);
        $params[] = trim($branchId);
    }

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $ids = [];
    foreach ((array) $rows as $id) {
        $s = trim((string) $id);
        if ($s !== '') { $ids[$s] = $s; }
    }
    return array_values($ids);
}

function notify_cost_approval_requested(string $orgId, array $woData, string $detailUrl, string $requesterName = ''): array {
    $branchId = isset($woData['branch_id']) ? trim((string) $woData['branch_id']) : null;
    $approverIds = cmms_find_cost_approver_user_ids($orgId, $branchId, $branchId !== null && $branchId !== '');

    $woNum = (string) ($woData['wo_number'] ?? '');
    $title = (string) ($woData['title'] ?? '');
    $costFormatted = number_format((float) ($woData['total_cost'] ?? 0), 2);
    $altText = "ขออนุมัติค่าใช้จ่าย {$woNum} ({$costFormatted} บาท)";
    $fallbackText = "ขออนุมัติค่าใช้จ่ายใบงาน {$woNum}\nหัวข้อ: {$title}\nยอดเสนอ: {$costFormatted} บาท"
        . ($requesterName !== '' ? "\nผู้เสนอ: {$requesterName}" : '')
        . ($detailUrl !== '' ? "\nตรวจสอบ/อนุมัติ: {$detailUrl}" : '');

    $flexContents = [
        'type' => 'bubble',
        'body' => [
            'type' => 'box',
            'layout' => 'vertical',
            'contents' => [
                ['type' => 'text', 'text' => 'ขออนุมัติค่าใช้จ่ายใบแจ้งซ่อม', 'weight' => 'bold', 'size' => 'md', 'color' => '#B45309'],
                ['type' => 'text', 'text' => "{$woNum} · {$title}", 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'sm'],
                ['type' => 'text', 'text' => "ยอดค่าใช้จ่าย: {$costFormatted} บาท", 'size' => 'sm', 'weight' => 'bold', 'color' => '#1D4ED8', 'margin' => 'sm'],
                ['type' => 'text', 'text' => 'ผู้เสนอ: ' . ($requesterName !== '' ? $requesterName : '-'), 'size' => 'xs', 'color' => '#6B7280', 'margin' => 'xs'],
            ],
        ],
        'footer' => [
            'type' => 'box',
            'layout' => 'vertical',
            'contents' => [
                [
                    'type' => 'button',
                    'style' => 'primary',
                    'height' => 'sm',
                    'action' => [
                        'type' => 'uri',
                        'label' => 'เปิดพิจารณาในระบบ',
                        'uri' => $detailUrl,
                    ],
                ],
            ],
        ],
    ];

    $results = [];
    foreach ($approverIds as $uid) {
        if (function_exists('notify_user_by_id_line_flex')) {
            try {
                $results[$uid] = notify_user_by_id_line_flex($orgId, $uid, $flexContents, $altText, $fallbackText);
            } catch (Throwable $e) {
                $results[$uid] = ['ok' => false, 'error' => $e->getMessage()];
            }
        }
    }
    return $results;
}
