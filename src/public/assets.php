<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_login();

$user = current_user();
$orgId = (string)($user['organization_id'] ?? '');
$pdo = db();

$roleCodes = array_map('strval', (array)($user['role_codes'] ?? []));
$userPerms = array_map('strval', (array)($user['permissions'] ?? []));
$canManageAssets = in_array('system_admin', $roleCodes, true)
    || in_array('admin', $roleCodes, true)
    || in_array('technician', $roleCodes, true)
    || in_array('assets.manage', $userPerms, true)
    || in_array('manage_assets', $userPerms, true);

$hasAllBranches = !empty($user['has_all_branches']);
$allowedBranches = array_values(array_unique(array_filter(array_merge(
    array_map('strval', (array)($user['branch_ids'] ?? [])),
    [trim((string)($user['branch_id'] ?? ''))]
))));

$flashMsg = '';
$flashType = 'success';
if (!empty($_SESSION['cmms_assets_flash']) && is_array($_SESSION['cmms_assets_flash'])) {
    $flashMsg = (string)($_SESSION['cmms_assets_flash']['message'] ?? '');
    $flashType = (string)($_SESSION['cmms_assets_flash']['type'] ?? 'success');
    unset($_SESSION['cmms_assets_flash']);
}

$branches = [];
if ($orgId !== '') {
    $sqlBr = "SELECT id, code, name FROM branches WHERE organization_id = :org_id AND deleted_at IS NULL";
    $paramsBr = [':org_id' => $orgId];
    if (!$hasAllBranches && count($allowedBranches) > 0) {
        $phList = [];
        foreach ($allowedBranches as $i => $bId) {
            $ph = ':b_' . $i;
            $phList[] = $ph;
            $paramsBr[$ph] = $bId;
        }
        $sqlBr .= " AND id IN (" . implode(',', $phList) . ")";
    }
    $sqlBr .= " ORDER BY name ASC";
    $stBr = $pdo->prepare($sqlBr);
    $stBr->execute($paramsBr);
    $branches = $stBr->fetchAll(PDO::FETCH_ASSOC);
}

$categories = [];
if ($orgId !== '') {
    $stCat = $pdo->prepare("
        SELECT id, code, name, domain_type
        FROM asset_categories
        WHERE organization_id = :org_id
          AND deleted_at IS NULL
          AND is_active = TRUE
        ORDER BY name ASC, code ASC
    ");
    $stCat->execute([':org_id' => $orgId]);
    $categories = $stCat->fetchAll(PDO::FETCH_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = trim((string)($_POST['action'] ?? ''));

    if (!$canManageAssets) {
        $_SESSION['cmms_assets_flash'] = ['type' => 'danger', 'message' => 'คุณไม่มีสิทธิ์เพิ่ม แก้ไข หรือลบข้อมูลทะเบียนอุปกรณ์'];
        header('Location: assets.php');
        exit;
    }

    try {
        $pdo->beginTransaction();
        if ($action === 'create_asset') {
            $branchId = trim((string)($_POST['branch_id'] ?? ''));
            if ($branchId === '' && !empty($branches)) {
                $branchId = (string)$branches[0]['id'];
            }
            $categoryId = trim((string)($_POST['category_id'] ?? ''));
            $assetCode = trim((string)($_POST['asset_code'] ?? ''));
            $name = trim((string)($_POST['name'] ?? ''));
            $brand = trim((string)($_POST['brand'] ?? ''));
            $model = trim((string)($_POST['model'] ?? ''));
            $serialNumber = trim((string)($_POST['serial_number'] ?? ''));
            $statusVal = trim((string)($_POST['status'] ?? 'active'));
            $notes = trim((string)($_POST['notes'] ?? ''));

            if (!in_array($statusVal, ['active', 'maintenance', 'retired', 'lost'], true)) {
                $statusVal = 'active';
            }
            if ($orgId === '' || $branchId === '' || $categoryId === '' || $assetCode === '' || $name === '') {
                throw new RuntimeException('กรุณากรอกสาขา หมวดหมู่ รหัสอุปกรณ์/ทะเบียน และชื่ออุปกรณ์ให้ครบถ้วน');
            }
            if (!$hasAllBranches && !in_array($branchId, $allowedBranches, true)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์เพิ่มอุปกรณ์ในสาขาที่เลือก');
            }

            $dupCodeStmt = $pdo->prepare("SELECT id, name FROM assets WHERE organization_id = :org_id AND deleted_at IS NULL AND LOWER(TRIM(asset_code)) = LOWER(TRIM(:code)) LIMIT 1");
            $dupCodeStmt->execute([':org_id' => $orgId, ':code' => $assetCode]);
            if ($dupCodeRow = $dupCodeStmt->fetch(PDO::FETCH_ASSOC)) {
                throw new RuntimeException('รหัสอุปกรณ์/ทะเบียนรถซ้ำกับรายการที่มีอยู่แล้ว: ' . (string)($dupCodeRow['name'] ?? $assetCode));
            }

            if ($serialNumber !== '') {
                $dupSnStmt = $pdo->prepare("SELECT id, name, asset_code FROM assets WHERE organization_id = :org_id AND deleted_at IS NULL AND LOWER(TRIM(serial_number)) = LOWER(TRIM(:sn)) LIMIT 1");
                $dupSnStmt->execute([':org_id' => $orgId, ':sn' => $serialNumber]);
                if ($dupSnRow = $dupSnStmt->fetch(PDO::FETCH_ASSOC)) {
                    throw new RuntimeException('Serial Number / เลขตัวถังซ้ำกับรายการที่มีอยู่แล้ว (' . (string)($dupSnRow['asset_code'] ?? '') . ')');
                }
            }

            $ins = $pdo->prepare("
                INSERT INTO assets (
                    organization_id, branch_id, category_id, asset_code, name,
                    brand, model, serial_number, status, notes, created_at, updated_at
                ) VALUES (
                    :org_id, :branch_id, :category_id, :asset_code, :name,
                    :brand, :model, :serial_number, :status, :notes, NOW(), NOW()
                )
            ");
            $ins->execute([
                ':org_id' => $orgId,
                ':branch_id' => $branchId,
                ':category_id' => $categoryId,
                ':asset_code' => $assetCode,
                ':name' => $name,
                ':brand' => ($brand !== '' ? $brand : null),
                ':model' => ($model !== '' ? $model : null),
                ':serial_number' => ($serialNumber !== '' ? $serialNumber : null),
                ':status' => $statusVal,
                ':notes' => ($notes !== '' ? $notes : null),
            ]);

            $_SESSION['cmms_assets_flash'] = ['type' => 'success', 'message' => 'เพิ่มอุปกรณ์เข้าระบบเรียบร้อยแล้ว'];
        } elseif ($action === 'update_asset') {
            $assetId = trim((string)($_POST['asset_id'] ?? ''));
            $categoryId = trim((string)($_POST['category_id'] ?? ''));
            $assetCode = trim((string)($_POST['asset_code'] ?? ''));
            $name = trim((string)($_POST['name'] ?? ''));
            $brand = trim((string)($_POST['brand'] ?? ''));
            $model = trim((string)($_POST['model'] ?? ''));
            $serialNumber = trim((string)($_POST['serial_number'] ?? ''));
            $statusVal = trim((string)($_POST['status'] ?? 'active'));
            $notes = trim((string)($_POST['notes'] ?? ''));

            if (!in_array($statusVal, ['active', 'maintenance', 'retired', 'lost'], true)) {
                $statusVal = 'active';
            }
            if ($assetId === '' || $categoryId === '' || $assetCode === '' || $name === '') {
                throw new RuntimeException('กรุณากรอกหมวดหมู่ รหัสอุปกรณ์/ทะเบียน และชื่ออุปกรณ์ให้ครบถ้วน');
            }

            $chk = $pdo->prepare("SELECT id, branch_id FROM assets WHERE id = :id AND organization_id = :org_id AND deleted_at IS NULL LIMIT 1");
            $chk->execute([':id' => $assetId, ':org_id' => $orgId]);
            $target = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$target) {
                throw new RuntimeException('ไม่พบข้อมูลอุปกรณ์ที่ต้องการแก้ไข');
            }
            if (!$hasAllBranches && !in_array((string)$target['branch_id'], $allowedBranches, true)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์แก้ไขอุปกรณ์ในสาขานี้');
            }

            $upd = $pdo->prepare("
                UPDATE assets
                SET category_id = :category_id,
                    asset_code = :asset_code,
                    name = :name,
                    brand = :brand,
                    model = :model,
                    serial_number = :serial_number,
                    status = :status,
                    notes = :notes,
                    updated_at = NOW()
                WHERE id = :id AND organization_id = :org_id AND deleted_at IS NULL
            ");
            $upd->execute([
                ':id' => $assetId,
                ':org_id' => $orgId,
                ':category_id' => $categoryId,
                ':asset_code' => $assetCode,
                ':name' => $name,
                ':brand' => ($brand !== '' ? $brand : null),
                ':model' => ($model !== '' ? $model : null),
                ':serial_number' => ($serialNumber !== '' ? $serialNumber : null),
                ':status' => $statusVal,
                ':notes' => ($notes !== '' ? $notes : null),
            ]);

            $_SESSION['cmms_assets_flash'] = ['type' => 'success', 'message' => 'อัปเดตข้อมูลและหมวดหมู่อุปกรณ์เรียบร้อยแล้ว'];
        } elseif ($action === 'soft_delete_asset') {
            $assetId = trim((string)($_POST['asset_id'] ?? ''));
            if ($assetId === '') {
                throw new RuntimeException('ไม่ระบุรายการอุปกรณ์ที่ต้องการลบ');
            }

            $chk = $pdo->prepare("SELECT id, branch_id FROM assets WHERE id = :id AND organization_id = :org_id AND deleted_at IS NULL LIMIT 1");
            $chk->execute([':id' => $assetId, ':org_id' => $orgId]);
            $target = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$target) {
                throw new RuntimeException('ไม่พบข้อมูลอุปกรณ์ที่ต้องการลบ');
            }
            if (!$hasAllBranches && !in_array((string)$target['branch_id'], $allowedBranches, true)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์ลบอุปกรณ์ในสาขานี้');
            }

            $del = $pdo->prepare("
                UPDATE assets
                SET deleted_at = NOW(), updated_at = NOW()
                WHERE id = :id AND organization_id = :org_id AND deleted_at IS NULL
            ");
            $del->execute([':id' => $assetId, ':org_id' => $orgId]);

            $_SESSION['cmms_assets_flash'] = ['type' => 'success', 'message' => 'ลบรายการออกจากทะเบียนเรียบร้อยแล้ว (ประวัติใบแจ้งซ่อมเดิมยังคงอยู่)'];
        } else {
            throw new RuntimeException('ไม่รองรับคำสั่งที่ร้องขอ');
        }

        if ($pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['cmms_assets_flash'] = ['type' => 'danger', 'message' => $e->getMessage()];
    }

    header('Location: assets.php');
    exit;
}

$q = trim((string)($_GET['q'] ?? ''));
$status = trim((string)($_GET['status'] ?? ''));
$categoryIdFilter = trim((string)($_GET['category_id'] ?? ''));

$perPage = 30;
$page = max(1, (int)($_GET['page'] ?? 1));

$whereSql = " FROM assets a LEFT JOIN asset_categories ac ON ac.id = a.category_id AND ac.deleted_at IS NULL WHERE a.deleted_at IS NULL ";
$params = [];
if ($orgId !== '') {
    $whereSql .= " AND a.organization_id = :org_id";
    $params[':org_id'] = $orgId;
}
if (!$hasAllBranches) {
    if (count($allowedBranches) > 0) {
        $brPlaceholders = [];
        foreach ($allowedBranches as $bIdx => $bId) {
            $ph = ':list_br_' . $bIdx;
            $brPlaceholders[] = $ph;
            $params[$ph] = (string)$bId;
        }
        $whereSql .= " AND a.branch_id IN (" . implode(',', $brPlaceholders) . ")";
    } else {
        $whereSql .= " AND 1 = 0";
    }
}
if ($categoryIdFilter !== '') {
    $whereSql .= " AND a.category_id = :category_id";
    $params[':category_id'] = $categoryIdFilter;
}
if ($status !== '') {
    $whereSql .= " AND a.status = :status";
    $params[':status'] = $status;
}

if ($q !== '') {
    $whereSql .= " AND (a.asset_code ILIKE :q OR a.name ILIKE :q OR COALESCE(a.serial_number, '') ILIKE :q OR COALESCE(a.brand, '') ILIKE :q OR COALESCE(ac.name, '') ILIKE :q)";
    $params[':q'] = '%' . $q . '%';
}


$countStmt = $pdo->prepare("SELECT COUNT(*) " . $whereSql);
$countStmt->execute($params);
$totalAssets = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalAssets / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sql = "
    SELECT a.*,
           ac.name AS category_name,
           ac.code AS category_code,
           (SELECT COUNT(*) FROM work_orders w WHERE w.asset_id = a.id AND w.deleted_at IS NULL) AS wo_count
" . $whereSql . " ORDER BY a.created_at DESC LIMIT " . (int)$perPage . " OFFSET " . (int)$offset;

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$assets = $stmt->fetchAll(PDO::FETCH_ASSOC);

$allOrgAssetCodes = [];
if ($orgId !== '') {
    $dupAllStmt = $pdo->prepare("SELECT id, asset_code, serial_number, name FROM assets WHERE organization_id = :org_id AND deleted_at IS NULL");
    $dupAllStmt->execute([':org_id' => $orgId]);
    $allOrgAssetCodes = $dupAllStmt->fetchAll(PDO::FETCH_ASSOC);
}

/* ASSET_REPAIR_HISTORY_START */
$historyAssetId = trim((string)($_GET['history_asset_id'] ?? ''));
$selectedHistoryAsset = null;
$repairHistoryRows = [];

if ($historyAssetId !== '' && $orgId !== '' && isset($pdo) && $pdo instanceof PDO) {
    $stAsset = $pdo->prepare("
        SELECT id, organization_id, branch_id, name, serial_number
        FROM assets
        WHERE id = :aid AND organization_id = :org_id
        LIMIT 1
    ");
    $stAsset->execute([':aid' => $historyAssetId, ':org_id' => $orgId]);
    $foundAsset = $stAsset->fetch(PDO::FETCH_ASSOC);

    if ($foundAsset) {
        $hasAllBr = !empty($user['has_all_branches']);
        $allowedBr = array_values(array_filter(array_map('strval', (array)($user['branch_ids'] ?? []))));
        $userBr = trim((string)($user['branch_id'] ?? ''));
        if ($userBr !== '') {
            $allowedBr[] = $userBr;
        }
        $assetBr = trim((string)($foundAsset['branch_id'] ?? ''));
        $canViewAssetHistory = $hasAllBr || $assetBr === '' || in_array($assetBr, $allowedBr, true);

        if ($canViewAssetHistory) {
            $selectedHistoryAsset = $foundAsset;
            $sqlHist = "
                SELECT id, wo_number, service_domain, title, description, status, created_at,
                       COALESCE(total_cost, actual_cost, repair_cost, estimated_cost, cost, 0) AS repair_cost_amount
                FROM work_orders
                WHERE deleted_at IS NULL
                  AND organization_id = :org_id
                  AND asset_id = :aid
            ";
            $paramsHist = [':org_id' => $orgId, ':aid' => $historyAssetId];
            if (!$hasAllBr && count($allowedBr) > 0) {
                $placeholders = [];
                foreach ($allowedBr as $idx => $brId) {
                    $ph = ':br_' . $idx;
                    $placeholders[] = $ph;
                    $paramsHist[$ph] = $brId;
                }
                $sqlHist .= " AND (branch_id IS NULL OR branch_id IN (" . implode(',', $placeholders) . "))";
            }
            $sqlHist .= " ORDER BY created_at DESC LIMIT 50";
            $stHist = $pdo->prepare($sqlHist);
            $stHist->execute($paramsHist);
            $repairHistoryRows = $stHist->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}
/* ASSET_REPAIR_HISTORY_END */
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <title>ทะเบียนอุปกรณ์ (Asset Registry)</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
<?php if (is_file(__DIR__ . '/includes/nav.php')) { require __DIR__ . '/includes/nav.php'; } ?>
<main class="container-fluid px-3 px-md-4 py-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h4 class="mb-0">ทะเบียนอุปกรณ์ (Asset Registry)</h4>
    <?php if ($canManageAssets): ?>
      <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#createAssetModal">+ เพิ่มอุปกรณ์ใหม่</button>
    <?php endif; ?>
  </div>

  <?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?= h($flashType) ?> alert-dismissible fade show" role="alert">
      <?= h($flashMsg) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>

  <form method="get" class="row g-2 mb-3">
    <div class="col-md-5">
      <div class="input-group">
        <input type="text" name="q" id="assetSearchInput" class="form-control js-search-barcode-input" autocomplete="off" placeholder="ค้นหารหัส / ชื่อ / Serial / ยี่ห้อ / หมวดหมู่" value="<?= h($q) ?>">
        <button type="button" class="btn btn-outline-secondary" id="assetSearchScanFocusBtn" title="โฟกัสช่องค้นหาเพื่อยิงบาร์โค้ด">ยิงรหัส</button>
        <button type="button" class="btn btn-outline-primary" id="assetSearchCameraBtn" title="สแกนบาร์โค้ดผ่านกล้องเพื่อค้นหา">กล้อง</button>
      </div>
      <div class="small mt-1 d-none" id="assetQuickHistoryBar">
        <span class="text-muted" id="assetQuickHistoryText"></span>
        <a href="#" class="ms-1 fw-semibold text-decoration-none" id="assetQuickHistoryLink">ดูประวัติซ่อม</a>
      </div>
    </div>
    <div class="col-md-3">
      <select name="category_id" class="form-select">
        <option value="">-- ทุกหมวดหมู่ --</option>
        <?php foreach ($categories as $cat): ?>
          <option value="<?= h((string)$cat['id']) ?>" <?= $categoryIdFilter === (string)$cat['id'] ? 'selected' : '' ?>>
            <?= h((string)$cat['name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-3">
      <select name="status" class="form-select">
        <option value="">-- ทุกสถานะ --</option>
        <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>ใช้งานอยู่ (active)</option>
        <option value="maintenance" <?= $status === 'maintenance' ? 'selected' : '' ?>>ส่งซ่อม/บำรุงรักษา (maintenance)</option>
        <option value="retired" <?= $status === 'retired' ? 'selected' : '' ?>>ปลดระวาง (retired)</option>
        <option value="lost" <?= $status === 'lost' ? 'selected' : '' ?>>สูญหาย (lost)</option>
      </select>
    </div>
    <div class="col-md-2">
      <button type="submit" class="btn btn-primary w-100">ค้นหา</button>
    </div>
  </form>

  <div class="table-responsive">
    <table class="table table-bordered table-hover align-middle">
      <thead class="table-light">
        <tr>
          <th>รหัสอุปกรณ์ / ทะเบียน</th>
          <th>ชื่อ / Serial</th>
          <th>หมวดหมู่</th>
          <th>ยี่ห้อ / รุ่น</th>
          <th>สถานะ</th>
          <th>ใบแจ้งซ่อม</th>
          <th>จัดการ</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($assets)): ?>
          <tr>
            <td colspan="7" class="text-center text-muted py-4">ไม่พบข้อมูลอุปกรณ์ตามเงื่อนไขที่เลือก</td>
          </tr>
        <?php else: ?>
          <?php foreach ($assets as $a): ?>
            <tr>
              <td class="fw-semibold"><?= h((string)($a['asset_code'] ?? '')) ?></td>
              <td>
                <?= h((string)($a['name'] ?? '')) ?>
                <?php if (!empty($a['serial_number'])): ?>
                  <div class="small text-muted">S/N: <?= h((string)$a['serial_number']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <span class="badge text-bg-light border text-dark">
                  <?= h((string)($a['category_name'] ?? $a['category_code'] ?? 'ทั่วไป')) ?>
                </span>
              </td>
              <td><?= h(trim((string)($a['brand'] ?? '') . ' ' . (string)($a['model'] ?? ''))) ?: '-' ?></td>
              <td><?= h((string)($a['status'] ?? '-')) ?></td>
              <td><span class="badge text-bg-secondary"><?= (int)($a['wo_count'] ?? 0) ?></span></td>
              <td class="text-nowrap">
                <a href="assets.php?history_asset_id=<?= urlencode((string)($a['id'] ?? '')) ?>#repairHistoryCard" class="btn btn-sm btn-outline-info">ประวัติซ่อม</a>
                <?php if ($canManageAssets): ?>
                  <button
                    type="button"
                    class="btn btn-sm btn-outline-primary btn-edit-asset"
                    data-bs-toggle="modal"
                    data-bs-target="#editAssetModal"
                    data-id="<?= h((string)($a['id'] ?? '')) ?>"
                    data-category-id="<?= h((string)($a['category_id'] ?? '')) ?>"
                    data-asset-code="<?= h((string)($a['asset_code'] ?? '')) ?>"
                    data-name="<?= h((string)($a['name'] ?? '')) ?>"
                    data-brand="<?= h((string)($a['brand'] ?? '')) ?>"
                    data-model="<?= h((string)($a['model'] ?? '')) ?>"
                    data-serial-number="<?= h((string)($a['serial_number'] ?? '')) ?>"
                    data-status="<?= h((string)($a['status'] ?? 'active')) ?>"
                    data-notes="<?= h((string)($a['notes'] ?? '')) ?>"
                  >แก้ไข</button>
                  <form method="post" class="d-inline" onsubmit="return confirm('ยืนยันการลบรายการนี้ออกจากทะเบียนหรือไม่?');">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <input type="hidden" name="action" value="soft_delete_asset">
                    <input type="hidden" name="asset_id" value="<?= h((string)($a['id'] ?? '')) ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger">ลบ</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

<!-- ASSET_REPAIR_HISTORY_PANEL_START -->
<?php if (!empty($selectedHistoryAsset)): ?>
<div class="card border-0 shadow-sm mt-4" id="repairHistoryCard">
  <div class="card-header bg-white fw-bold d-flex justify-content-between align-items-center">
    <span>
      ประวัติการซ่อมย้อนหลัง: <?= h((string)($selectedHistoryAsset['name'] ?? '')) ?>
      <?php if (!empty($selectedHistoryAsset['serial_number'])): ?>
        <small class="text-muted">(<?= h((string)$selectedHistoryAsset['serial_number']) ?>)</small>
      <?php endif; ?>
    </span>
    <a href="assets.php" class="btn btn-sm btn-outline-secondary">ปิดประวัติ</a>
  </div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-sm table-striped mb-0">
        <thead>
          <tr>
            <th>เลขที่ใบแจ้งซ่อม</th>
            <th>วันที่แจ้ง</th>
            <th>สายงาน</th>
            <th>หัวข้อ / อาการ</th>
            <th class="text-end">ค่าซ่อม (บาท)</th>
            <th>สถานะ</th>
            <th>พิมพ์</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($repairHistoryRows)): ?>
            <tr>
              <td colspan="7" class="text-center text-muted py-3">ยังไม่มีประวัติใบแจ้งซ่อมสำหรับอุปกรณ์นี้</td>
            </tr>
          <?php else: ?>
            <?php foreach ($repairHistoryRows as $hr): ?>
              <tr>
                <td><?= h((string)($hr['wo_number'] ?? '')) ?></td>
                <td><?= h((string)($hr['created_at'] ?? '')) ?></td>
                <td><?= h((string)($hr['service_domain'] ?? '')) ?></td>
                <td><?= h((string)($hr['title'] ?? '')) ?></td>
                <td class="text-end"><?= number_format((float)($hr['repair_cost_amount'] ?? 0), 2) ?></td>
                <td><?= h((string)($hr['status'] ?? '')) ?></td>
                <td>
                  <a href="print_work_order.php?wo=<?= urlencode((string)($hr['wo_number'] ?? '')) ?>" target="_blank" class="btn btn-sm btn-outline-secondary">พิมพ์</a>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php
      $baseQuery = [];
      if ($q !== '') { $baseQuery['q'] = $q; }
      if ($categoryIdFilter !== '') { $baseQuery['category_id'] = $categoryIdFilter; }
      if ($status !== '') { $baseQuery['status'] = $status; }
      if (isset($historyAssetId) && (string)$historyAssetId !== '') { $baseQuery['history_asset_id'] = (string)$historyAssetId; }
      $fromItem = ($totalAssets === 0) ? 0 : ($offset + 1);
      $toItem = min($totalAssets, $offset + count($assets));
      $buildPageUrl = static function (int $p) use ($baseQuery): string {
          $qArr = $baseQuery;
          if ($p > 1) {
              $qArr['page'] = $p;
          }
          $qs = http_build_query($qArr);
          return 'assets.php' . ($qs !== '' ? '?' . $qs : '');
      };
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
      <div class="small text-muted">
        แสดงรายการที่ <?= (int)$fromItem ?>–<?= (int)$toItem ?> จากทั้งหมด <?= (int)$totalAssets ?> รายการ (หน้า <?= (int)$page ?> / <?= (int)$totalPages ?> · หน้าละ <?= (int)$perPage ?> รายการ)
      </div>
      <?php if ($totalPages > 1): ?>
        <nav aria-label="การแบ่งหน้าทะเบียนอุปกรณ์">
          <ul class="pagination pagination-sm mb-0">
            <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
              <a class="page-link" href="<?= h($buildPageUrl(max(1, $page - 1))) ?>">ก่อนหน้า</a>
            </li>
            <?php
              $startP = max(1, $page - 2);
              $endP = min($totalPages, $page + 2);
              for ($p = $startP; $p <= $endP; $p++):
            ?>
              <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                <a class="page-link" href="<?= h($buildPageUrl($p)) ?>"><?= (int)$p ?></a>
              </li>
            <?php endfor; ?>
            <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
              <a class="page-link" href="<?= h($buildPageUrl(min($totalPages, $page + 1))) ?>">ถัดไป</a>
            </li>
          </ul>
        </nav>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php endif; ?>
<!-- ASSET_REPAIR_HISTORY_PANEL_END -->

<?php if ($canManageAssets): ?>
<div class="card border-primary mb-3 d-none" id="assetSearchCameraBox">
  <div class="card-body py-2">
    <div class="d-flex justify-content-between align-items-center mb-2">
      <span class="small fw-semibold" id="assetSearchCameraTitle">สแกนบาร์โค้ด/QR เพื่อค้นหาอุปกรณ์</span>
      <button type="button" class="btn btn-sm btn-outline-danger" id="assetSearchCameraStopBtn">ปิดกล้อง</button>
    </div>
    <video id="assetSearchCameraVideo" class="w-100 rounded bg-dark" style="max-height: 240px; object-fit: cover;" playsinline muted></video>
    <div class="small text-muted mt-1" id="assetSearchCameraStatus">กำลังเตรียมกล้อง...</div>
  </div>
</div>

<!-- Create Asset Modal -->
<div class="modal fade" id="createAssetModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="create_asset">
        <div class="modal-header">
          <h5 class="modal-title">เพิ่มอุปกรณ์ / ยานพาหนะใหม่</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body row g-3">
          <div class="col-md-6">
            <label class="form-label">สาขา *</label>
            <select name="branch_id" class="form-select" required>
              <?php foreach ($branches as $br): ?>
                <option value="<?= h((string)$br['id']) ?>"><?= h((string)$br['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label">หมวดหมู่ *</label>
            <select name="category_id" class="form-select" required>
              <?php foreach ($categories as $cat): ?>
                <option value="<?= h((string)$cat['id']) ?>"><?= h((string)$cat['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label">รหัสอุปกรณ์ / ทะเบียนรถ *</label>
            <div class="input-group">
              <input type="text" name="asset_code" id="createAssetCode" class="form-control js-barcode-target" data-barcode-field="asset_code" autocomplete="off" required>
              <button type="button" class="btn btn-outline-secondary js-focus-scanner" data-target="#createAssetCode" title="โฟกัสโหมดยิงบาร์โค้ด">ยิงรหัส</button>
              <button type="button" class="btn btn-outline-primary js-open-camera-scan" data-target="#createAssetCode" data-label="รหัสอุปกรณ์ / ทะเบียนรถ">กล้อง</button>
            </div>
            <div class="form-text text-danger d-none" id="dupAssetCodeMsg"></div>
          </div>
          <div class="col-md-6">
            <label class="form-label">ชื่ออุปกรณ์ / รุ่นรถ *</label>
            <input type="text" name="name" class="form-control" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">ยี่ห้อ</label>
            <input type="text" name="brand" class="form-control">
          </div>
          <div class="col-md-4">
            <label class="form-label">รุ่น</label>
            <input type="text" name="model" class="form-control">
          </div>
          <div class="col-md-6">
            <label class="form-label">Serial Number / เลขตัวถัง</label>
            <div class="input-group">
              <input type="text" name="serial_number" id="createAssetSerial" class="form-control js-barcode-target" data-barcode-field="serial_number" autocomplete="off">
              <button type="button" class="btn btn-outline-secondary js-focus-scanner" data-target="#createAssetSerial" title="โฟกัสโหมดยิง Serial">ยิง Serial</button>
              <button type="button" class="btn btn-outline-primary js-open-camera-scan" data-target="#createAssetSerial" data-label="Serial Number / เลขตัวถัง">กล้อง</button>
            </div>
            <div class="form-text text-danger d-none" id="dupAssetSerialMsg"></div>
          </div>
          <div class="col-md-6">
            <label class="form-label">สถานะ</label>
            <select name="status" class="form-select">
              <option value="active">ใช้งานอยู่ (active)</option>
              <option value="maintenance">ส่งซ่อม/บำรุงรักษา (maintenance)</option>
              <option value="retired">ปลดระวาง (retired)</option>
              <option value="lost">สูญหาย (lost)</option>
            </select>
          </div>
          <div class="col-md-12">
            <label class="form-label">หมายเหตุ</label>
            <textarea name="notes" class="form-control" rows="2"></textarea>
          </div>
        </div>
        <div class="px-3 pb-2 d-none" id="assetCameraScannerBox">
          <div class="border rounded p-2 bg-light">
            <div class="d-flex justify-content-between align-items-center mb-2">
              <span class="small fw-semibold" id="assetCameraScannerTitle">สแกนบาร์โค้ดผ่านกล้อง</span>
              <button type="button" class="btn btn-sm btn-outline-danger" id="assetCameraStopBtn">ปิดกล้อง</button>
            </div>
            <video id="assetCameraVideo" class="w-100 rounded bg-dark" style="max-height: 240px; object-fit: cover;" playsinline muted></video>
            <div class="small text-muted mt-1" id="assetCameraStatus">กำลังเตรียมกล้อง...</div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">ยกเลิก</button>
          <button type="submit" class="btn btn-success">บันทึกอุปกรณ์</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Edit Asset Modal -->
<div class="modal fade" id="editAssetModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="update_asset">
        <input type="hidden" name="asset_id" id="editAssetId">
        <div class="modal-header">
          <h5 class="modal-title">แก้ไขข้อมูล / หมวดหมู่อุปกรณ์</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body row g-3">
          <div class="col-md-6">
            <label class="form-label">หมวดหมู่ *</label>
            <select name="category_id" id="editCategoryId" class="form-select" required>
              <?php foreach ($categories as $cat): ?>
                <option value="<?= h((string)$cat['id']) ?>"><?= h((string)$cat['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label">สถานะ</label>
            <select name="status" id="editStatus" class="form-select">
              <option value="active">ใช้งานอยู่ (active)</option>
              <option value="maintenance">ส่งซ่อม/บำรุงรักษา (maintenance)</option>
              <option value="retired">ปลดระวาง (retired)</option>
              <option value="lost">สูญหาย (lost)</option>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label">รหัสอุปกรณ์ / ทะเบียนรถ *</label>
            <input type="text" name="asset_code" id="editAssetCode" class="form-control" required>
          </div>
          <div class="col-md-6">
            <label class="form-label">ชื่ออุปกรณ์ / รุ่นรถ *</label>
            <input type="text" name="name" id="editName" class="form-control" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">ยี่ห้อ</label>
            <input type="text" name="brand" id="editBrand" class="form-control">
          </div>
          <div class="col-md-4">
            <label class="form-label">รุ่น</label>
            <input type="text" name="model" id="editModel" class="form-control">
          </div>
          <div class="col-md-4">
            <label class="form-label">Serial Number / เลขตัวถัง</label>
            <input type="text" name="serial_number" id="editSerialNumber" class="form-control">
          </div>
          <div class="col-md-12">
            <label class="form-label">หมายเหตุ</label>
            <textarea name="notes" id="editNotes" class="form-control" rows="2"></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">ยกเลิก</button>
          <button type="submit" class="btn btn-primary">บันทึกการแก้ไข</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.querySelectorAll('.btn-edit-asset').forEach(function (btn) {
  btn.addEventListener('click', function () {
    document.getElementById('editAssetId').value = btn.getAttribute('data-id') || '';
    document.getElementById('editCategoryId').value = btn.getAttribute('data-category-id') || '';
    document.getElementById('editAssetCode').value = btn.getAttribute('data-asset-code') || '';
    document.getElementById('editName').value = btn.getAttribute('data-name') || '';
    document.getElementById('editBrand').value = btn.getAttribute('data-brand') || '';
    document.getElementById('editModel').value = btn.getAttribute('data-model') || '';
    document.getElementById('editSerialNumber').value = btn.getAttribute('data-serial-number') || '';
    document.getElementById('editStatus').value = btn.getAttribute('data-status') || 'active';
    document.getElementById('editNotes').value = btn.getAttribute('data-notes') || '';
  });
});
</script>
<script>
(function () {
  const existingAssets = <?= json_encode(array_map(static function ($row) {
      return [
          'asset_code'    => mb_strtolower(trim((string)($row['asset_code'] ?? '')), 'UTF-8'),
          'serial_number' => mb_strtolower(trim((string)($row['serial_number'] ?? '')), 'UTF-8'),
          'name'          => (string)($row['name'] ?? ''),
      ];
  }, $allOrgAssetCodes ?? []), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const modalEl = document.getElementById('createAssetModal');
  if (!modalEl) return;

  const formEl = modalEl.querySelector('form');
  const codeInput = document.getElementById('createAssetCode');
  const serialInput = document.getElementById('createAssetSerial');
  const codeMsg = document.getElementById('dupAssetCodeMsg');
  const serialMsg = document.getElementById('dupAssetSerialMsg');
  const camBox = document.getElementById('assetCameraScannerBox');
  const camTitle = document.getElementById('assetCameraScannerTitle');
  const camVideo = document.getElementById('assetCameraVideo');
  const camStatus = document.getElementById('assetCameraStatus');
  const camStopBtn = document.getElementById('assetCameraStopBtn');

  let activeStream = null;
  let scanTimer = null;
  let activeScanTarget = null;

  function checkDuplicates() {
    const cVal = (codeInput?.value || '').trim().toLowerCase();
    const sVal = (serialInput?.value || '').trim().toLowerCase();

    if (codeMsg) {
      const hitCode = cVal ? existingAssets.find(item => item.asset_code && item.asset_code === cVal) : null;
      if (hitCode) {
        codeMsg.textContent = 'พบรหัสซ้ำกับอุปกรณ์: ' + hitCode.name;
        codeMsg.classList.remove('d-none');
      } else {
        codeMsg.textContent = '';
        codeMsg.classList.add('d-none');
      }
    }

    if (serialMsg) {
      const hitSn = sVal ? existingAssets.find(item => item.serial_number && item.serial_number === sVal) : null;
      if (hitSn) {
        serialMsg.textContent = 'พบ Serial ซ้ำกับอุปกรณ์: ' + hitSn.name;
        serialMsg.classList.remove('d-none');
      } else {
        serialMsg.textContent = '';
        serialMsg.classList.add('d-none');
      }
    }
  }

  codeInput?.addEventListener('input', checkDuplicates);
  serialInput?.addEventListener('input', checkDuplicates);
  codeInput?.addEventListener('change', checkDuplicates);
  serialInput?.addEventListener('change', checkDuplicates);

  modalEl.querySelectorAll('.js-focus-scanner').forEach(btn => {
    btn.addEventListener('click', () => {
      const sel = btn.getAttribute('data-target');
      const target = sel ? document.querySelector(sel) : null;
      if (target) {
        target.focus();
        target.select?.();
      }
    });
  });

  // Prevent scanner Enter from submitting form prematurely; move to next input instead
  formEl?.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter') return;
    const tag = (e.target?.tagName || '').toLowerCase();
    if (tag === 'textarea') return;
    if (e.target?.classList?.contains('js-barcode-target')) {
      e.preventDefault();
      checkDuplicates();
      const focusables = Array.from(formEl.querySelectorAll('input:not([type="hidden"]), select, textarea, button[type="submit"]'))
        .filter(el => !el.disabled && el.offsetParent !== null);
      const idx = focusables.indexOf(e.target);
      if (idx >= 0 && idx + 1 < focusables.length) {
        focusables[idx + 1].focus();
      }
    }
  });

  function stopCameraScan() {
    if (scanTimer) {
      clearInterval(scanTimer);
      scanTimer = null;
    }
    if (activeStream) {
      activeStream.getTracks().forEach(t => t.stop());
      activeStream = null;
    }
    if (camVideo) {
      camVideo.srcObject = null;
    }
    camBox?.classList.add('d-none');
    activeScanTarget = null;
  }

  async function startCameraScan(targetEl, labelText) {
    stopCameraScan();
    if (!targetEl) return;
    activeScanTarget = targetEl;
    camBox?.classList.remove('d-none');
    if (camTitle) camTitle.textContent = 'สแกนกล้องสำหรับ: ' + labelText;

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      if (camStatus) camStatus.textContent = 'เบราว์เซอร์นี้ไม่รองรับการเข้าถึงกล้อง หรือไม่ได้เปิดผ่าน HTTPS / localhost';
      return;
    }
    if (typeof window.BarcodeDetector === 'undefined') {
      if (camStatus) camStatus.textContent = 'เบราว์เซอร์นี้ยังไม่รองรับ BarcodeDetector ในตัว สามารถใช้เครื่องยิงบาร์โค้ดหรือกรอกรหัสลงช่องได้โดยตรง';
      return;
    }

    try {
      const detector = new window.BarcodeDetector({
        formats: ['code_128', 'code_39', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'qr_code', 'data_matrix']
      });
      activeStream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: { ideal: 'environment' } },
        audio: false
      });
      if (camVideo) {
        camVideo.srcObject = activeStream;
        await camVideo.play();
      }
      if (camStatus) camStatus.textContent = 'หันกล้องไปที่บาร์โค้ดหรือ QR Code...';

      scanTimer = setInterval(async () => {
        if (!camVideo || camVideo.readyState < 2 || !activeScanTarget) return;
        try {
          const codes = await detector.detect(camVideo);
          if (codes && codes.length > 0) {
            const rawVal = String(codes[0].rawValue || '').trim();
            if (rawVal !== '') {
              activeScanTarget.value = rawVal;
              activeScanTarget.dispatchEvent(new Event('input', { bubbles: true }));
              activeScanTarget.dispatchEvent(new Event('change', { bubbles: true }));
              const nextTarget = activeScanTarget;
              stopCameraScan();
              nextTarget.focus();
            }
          }
        } catch (_) {}
      }, 250);
    } catch (err) {
      if (camStatus) camStatus.textContent = 'ไม่สามารถเปิดกล้องได้: ' + (err?.message || 'ไม่ได้รับอนุญาต');
    }
  }

  modalEl.querySelectorAll('.js-open-camera-scan').forEach(btn => {
    btn.addEventListener('click', () => {
      const sel = btn.getAttribute('data-target');
      const target = sel ? document.querySelector(sel) : null;
      const label = btn.getAttribute('data-label') || 'รหัสอุปกรณ์';
      startCameraScan(target, label);
    });
  });

  camStopBtn?.addEventListener('click', stopCameraScan);
  modalEl.addEventListener('hidden.bs.modal', stopCameraScan);
})();
</script>
</body>
</html>