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
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</main>
</body>
</html>