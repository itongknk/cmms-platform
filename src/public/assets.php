<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_login();

$user = current_user();
$orgId = (string)($user['organization_id'] ?? '');
$pdo = db();

$q = trim((string)($_GET['q'] ?? ''));
$status = trim((string)($_GET['status'] ?? ''));

$sql = "
    SELECT a.*,
           (SELECT COUNT(*) FROM work_orders w WHERE w.asset_id = a.id AND w.deleted_at IS NULL) AS wo_count
    FROM assets a
    WHERE a.deleted_at IS NULL
";
$params = [];
if ($orgId !== '') {
    $sql .= " AND a.organization_id = :org_id";
    $params[':org_id'] = $orgId;
}
if ($status !== '') {
    $sql .= " AND a.status = :status";
    $params[':status'] = $status;
}
if ($q !== '') {
    $sql .= " AND (a.asset_code ILIKE :q OR a.name ILIKE :q OR COALESCE(a.serial_number, '') ILIKE :q OR COALESCE(a.brand, '') ILIKE :q)";
    $params[':q'] = '%' . $q . '%';
}
$sql .= " ORDER BY a.created_at DESC LIMIT 200";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$assets = $stmt->fetchAll(PDO::FETCH_ASSOC);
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
                SELECT id, wo_number, service_domain, title, description, status, created_at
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
  <h4 class="mb-3">ทะเบียนอุปกรณ์ (Asset Registry)</h4>
  <form method="get" class="row g-2 mb-3">
    <div class="col-md-6"><input type="text" name="q" class="form-control" placeholder="ค้นหารหัส / ชื่อ / Serial / ยี่ห้อ" value="<?= h($q) ?>"></div>
    <div class="col-md-4">
      <select name="status" class="form-select">
        <option value="">-- ทุกสถานะ --</option>
        <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>ใช้งานอยู่ (active)</option>
        <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>ไม่ใช้งาน (inactive)</option>
      </select>
    </div>
    <div class="col-md-2"><button type="submit" class="btn btn-primary w-100">ค้นหา</button></div>
  </form>
  <div class="table-responsive">
    <table class="table table-bordered table-hover align-middle">
      <thead class="table-light">
        <tr>
          <th>รหัสอุปกรณ์</th>
          <th>ชื่อ / Serial</th>
          <th>ยี่ห้อ / รุ่น</th>
          <th>สถานะ</th>
          <th>ใบแจ้งซ่อม</th>
        </tr>
      </thead>
      <tbody>
<?php foreach ($assets as $a): ?>
        <tr>
          <td class="fw-semibold"><?= h((string)($a['asset_code'] ?? '')) ?></td>
          <td>
            <?= h((string)($a['name'] ?? '')) ?>
            <?php if (!empty($a['serial_number'])): ?>
              <div class="small text-muted">S/N: <?= h((string)$a['serial_number']) ?></div>
            <?php endif; ?>
          </td>
          <td><?= h(trim((string)($a['brand'] ?? '') . ' ' . (string)($a['model'] ?? ''))) ?: '-' ?></td>
          <td><?= h((string)($a['status'] ?? '-')) ?></td>
          <td><span class="badge text-bg-secondary"><?= (int)($a['wo_count'] ?? 0) ?></span></td>
        <td><a href="assets.php?history_asset_id=<?= urlencode((string)($a['id'] ?? '')) ?>#repairHistoryCard" class="btn btn-sm btn-outline-info">ประวัติซ่อม</a></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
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
            <th>สถานะ</th>
            <th>พิมพ์</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($repairHistoryRows)): ?>
            <tr>
              <td colspan="6" class="text-center text-muted py-3">ยังไม่มีประวัติใบแจ้งซ่อมสำหรับอุปกรณ์นี้</td>
            </tr>
          <?php else: ?>
            <?php foreach ($repairHistoryRows as $hr): ?>
              <tr>
                <td><?= h((string)($hr['wo_number'] ?? '')) ?></td>
                <td><?= h((string)($hr['created_at'] ?? '')) ?></td>
                <td><?= h((string)($hr['service_domain'] ?? '')) ?></td>
                <td><?= h((string)($hr['title'] ?? '')) ?></td>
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
  </div>
</div>
<?php endif; ?>
<!-- ASSET_REPAIR_HISTORY_PANEL_END -->
  </div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>