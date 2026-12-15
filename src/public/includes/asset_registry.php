<?php
declare(strict_types=1);

function normalizeAssetKey(string $value): string
{
    $v = mb_strtolower(trim($value), 'UTF-8');
    return preg_replace('/[\s\-_\/]+/u', '', $v) ?? $v;
}

function suggestAssetType(string $code, string $title, string $desc, string $domain): string
{
    $haystack = mb_strtolower($code . ' ' . $title . ' ' . $desc . ' ' . $domain, 'UTF-8');
    $rules = [
        'vehicle'         => ['vehicle', 'car', 'truck', 'van', 'pickup', 'fleet', 'รถ', 'รถยนต์', 'กระบะ', 'รถบรรทุก', 'รถตู้', 'ทะเบียน'],
        'pos_terminal'    => ['pos', 'edc', 'cashier', 'แคชเชียร์', 'เครื่องคิดเงิน'],
        'receipt_printer' => ['printer', 'slip', 'ใบเสร็จ', 'สลิป', 'เครื่องพิมพ์'],
        'barcode_scanner' => ['scanner', 'barcode', 'บาร์โค้ด', 'สแกน'],
        'network_device'  => ['router', 'switch', 'mikrotik', 'unifi', 'wifi', 'ไวไฟ', 'เน็ต', 'lan'],
        'ups'             => ['ups', 'ไฟสำรอง', 'สำรองไฟ'],
        'air_conditioner' => ['air', 'hvac', 'แอร์', 'คอยล์', 'น้ำยาแอร์'],
        'chiller_freezer' => ['fridge', 'freezer', 'chiller', 'ตู้แช่', 'ตู้เย็น', 'ห้องเย็น'],
    ];
    foreach ($rules as $type => $keywords) {
        foreach ($keywords as $kw) {
            if ($kw !== '' && mb_strpos($haystack, $kw, 0, 'UTF-8') !== false) {
                return $type;
            }
        }
    }
    return 'other';
}

function resolveAssetCategoryId(PDO $pdo, string $orgId, string $domain, string $code, string $title, string $desc): ?string
{
    // Try asset_categories table if it exists
    $hasCat = (bool)$pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema='public' AND table_name='asset_categories'")->fetchColumn();
    if (!$hasCat) {
        $row = $pdo->prepare("SELECT category_id FROM assets WHERE organization_id = :org_id AND deleted_at IS NULL LIMIT 1");
        $row->execute([':org_id' => $orgId]);
        $val = $row->fetchColumn();
        return $val ? (string)$val : null;
    }

    $stmt = $pdo->prepare("SELECT id, name, code FROM asset_categories WHERE organization_id = :org_id AND deleted_at IS NULL ORDER BY id ASC");
    $stmt->execute([':org_id' => $orgId]);
    $cats = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$cats) {
        return null;
    }

    $type = suggestAssetType($code, $title, $desc, $domain);
    $haystack = mb_strtolower($type . ' ' . $domain . ' ' . $code . ' ' . $title, 'UTF-8');

    foreach ($cats as $c) {
        $catCode  = mb_strtolower(trim((string)($c['code'] ?? '')), 'UTF-8');
        $catName  = mb_strtolower(trim((string)($c['name'] ?? '')), 'UTF-8');
        $label    = trim($catCode . ' ' . $catName);
        $typeHead = explode('_', $type)[0];

        if ($type === 'vehicle' && ($catCode === 'vehicle' || mb_strpos($label, 'vehicle', 0, 'UTF-8') !== false || mb_strpos($label, 'รถ', 0, 'UTF-8') !== false || mb_strpos($label, 'ยานพาหนะ', 0, 'UTF-8') !== false)) {
            return (string)$c['id'];
        }

        if ($label !== '' && (mb_strpos($haystack, $label, 0, 'UTF-8') !== false || ($type !== 'other' && $typeHead !== '' && mb_strpos($label, $typeHead, 0, 'UTF-8') !== false))) {
            return (string)$c['id'];
        }
    }

    foreach ($cats as $c) {
        $catCode = mb_strtolower(trim((string)($c['code'] ?? '')), 'UTF-8');
        if (in_array($catCode, ['other_asset', 'other', 'general'], true)) {
            return (string)$c['id'];
        }
    }

    return (string)$cats[0]['id'];
}

function findOrCreateAssetFromWorkOrder(
    PDO $pdo,
    array $input,
    string $orgId,
    string $branchId,
    ?string $locationId,
    string $serviceDomain,
    string $workOrderId
): ?string {
    if (!empty($input['asset_id']) && is_string($input['asset_id'])) {
        return trim($input['asset_id']);
    }

    $saveAuto = !empty($input['save_machine_to_registry']);
    $rawCode  = trim((string)($input['asset_code'] ?? $input['serial_number'] ?? ''));
    $rawTitle = trim((string)($input['title'] ?? ''));
    $rawDesc  = trim((string)($input['description'] ?? ''));

    if (!$saveAuto || $orgId === '' || $branchId === '' || ($rawCode === '' && $rawTitle === '')) {
        return null;
    }

    $assetCode = $rawCode !== '' ? $rawCode : mb_substr($rawTitle, 0, 50, 'UTF-8');
    $normKey   = normalizeAssetKey($assetCode);

    $stmt = $pdo->prepare("
        SELECT id, location_id
        FROM assets
        WHERE organization_id = :org_id
          AND branch_id = :branch_id
          AND deleted_at IS NULL
          AND (
              LOWER(REPLACE(REPLACE(REPLACE(TRIM(asset_code), ' ', ''), '-', ''), '_', '')) = :norm_key
              OR LOWER(TRIM(name)) = LOWER(TRIM(:asset_name))
          )
        ORDER BY created_at ASC
        LIMIT 1
    ");
    $stmt->execute([
        ':org_id'     => $orgId,
        ':branch_id'  => $branchId,
        ':norm_key'   => $normKey,
        ':asset_name' => $assetCode,
    ]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        $existingId = (string)$existing['id'];
        if (empty($existing['location_id']) && $locationId !== null && $locationId !== '') {
            $upd = $pdo->prepare("UPDATE assets SET location_id = :loc_id, updated_at = NOW() WHERE id = :id");
            $upd->execute([':loc_id' => $locationId, ':id' => $existingId]);
        }
        return $existingId;
    }

    $categoryId = resolveAssetCategoryId($pdo, $orgId, $serviceDomain, $assetCode, $rawTitle, $rawDesc);
    if ($categoryId === null) {
        return null;
    }

    $noteLine = "[Auto-registered from WO {$workOrderId} | domain={$serviceDomain}]";
    $ins = $pdo->prepare("
        INSERT INTO assets (
            organization_id, branch_id, location_id, category_id,
            asset_code, name, serial_number, status, is_machinery, notes,
            created_at, updated_at
        ) VALUES (
            :org_id, :branch_id, :location_id, :category_id,
            :asset_code, :name, :serial_number, 'active', false, :notes,
            NOW(), NOW()
        )
        RETURNING id
    ");
    $ins->execute([
        ':org_id'        => $orgId,
        ':branch_id'     => $branchId,
        ':location_id'   => ($locationId !== '' ? $locationId : null),
        ':category_id'   => $categoryId,
        ':asset_code'    => $assetCode,
        ':name'          => $assetCode,
        ':serial_number' => ($rawCode !== '' ? $rawCode : null),
        ':notes'         => $noteLine,
    ]);

    $newId = $ins->fetchColumn();
    return $newId !== false ? (string)$newId : null;
}