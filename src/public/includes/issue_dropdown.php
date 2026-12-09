<?php
declare(strict_types=1);

function cmms_load_issue_dropdown_data(PDO $pdo, ?string $serviceDomain = null): array
{
    $sqlCat = "
        SELECT id, name, service_domain, line_group_id, sort_order
        FROM issue_categories
        WHERE is_active = TRUE
    ";
    $paramsCat = [];
    if ($serviceDomain !== null && $serviceDomain !== '' && $serviceDomain !== 'all') {
        $sqlCat .= " AND (service_domain IS NULL OR service_domain = '' OR service_domain = :domain)";
        $paramsCat[':domain'] = strtolower(trim($serviceDomain));
    }
    $sqlCat .= " ORDER BY sort_order ASC, id ASC";

    $stmtCat = $pdo->prepare($sqlCat);
    $stmtCat->execute($paramsCat);
    $categories = $stmtCat->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $stmtTpl = $pdo->prepare("
        SELECT id, category_id, title, default_priority, sort_order
        FROM issue_templates
        WHERE is_active = TRUE
        ORDER BY sort_order ASC, id ASC
    ");
    $stmtTpl->execute();
    $allTemplates = $stmtTpl->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $templatesByCategory = [];
    $templatesById = [];
    foreach ($allTemplates as $tpl) {
        $tid = (int) $tpl['id'];
        $cid = (int) $tpl['category_id'];
        $templatesById[$tid] = $tpl;
        $templatesByCategory[$cid][] = $tpl;
    }

    return [
        'categories' => $categories,
        'templates_by_category' => $templatesByCategory,
        'templates_by_id' => $templatesById,
    ];
}

function cmms_resolve_issue_selection(PDO $pdo, array $post): array
{
    $rawTemplateId = trim((string) ($post['issue_template_id'] ?? ''));
    $customTitle = trim((string) ($post['custom_issue_title'] ?? ''));

    if ($rawTemplateId === '') {
        return [
            'issue_template_id' => null,
            'issue_title_snapshot' => null,
            'default_priority' => null,
            'error' => null,
        ];
    }

    if ($rawTemplateId === 'other') {
        if ($customTitle === '') {
            return [
                'issue_template_id' => null,
                'issue_title_snapshot' => null,
                'default_priority' => null,
                'error' => 'กรุณาระบุรายการปัญหาเพิ่มเติมเมื่อเลือก "อื่นๆ"',
            ];
        }
        return [
            'issue_template_id' => null,
            'issue_title_snapshot' => mb_substr($customTitle, 0, 200),
            'default_priority' => null,
            'error' => null,
        ];
    }

    if (!ctype_digit($rawTemplateId)) {
        return [
            'issue_template_id' => null,
            'issue_title_snapshot' => null,
            'default_priority' => null,
            'error' => 'รูปแบบรายการปัญหาไม่ถูกต้อง',
        ];
    }

    $templateId = (int) $rawTemplateId;
    $stmt = $pdo->prepare("
        SELECT id, title, default_priority
        FROM issue_templates
        WHERE id = :id AND is_active = TRUE
        LIMIT 1
    ");
    $stmt->execute([':id' => $templateId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return [
            'issue_template_id' => null,
            'issue_title_snapshot' => null,
            'default_priority' => null,
            'error' => 'รายการปัญหาที่เลือกถูกปิดใช้งานหรือไม่พบในระบบ',
        ];
    }

    $snapshotTitle = $customTitle !== ''
        ? mb_substr((string) $row['title'] . ' (' . $customTitle . ')', 0, 200)
        : mb_substr((string) $row['title'], 0, 200);

    return [
        'issue_template_id' => (int) $row['id'],
        'issue_title_snapshot' => $snapshotTitle,
        'default_priority' => (string) $row['default_priority'],
        'error' => null,
    ];
}