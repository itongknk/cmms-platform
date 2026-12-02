<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/wo_extra_fields.php';
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/line_notify.php';

require_login();

$user = current_user();
$orgId = (string) ($user['organization_id'] ?? '');
$userId = (string) ($user['id'] ?? '');
$actorName = (string) ($user['full_name'] ?? $user['username'] ?? 'ผู้ใช้งาน');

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

$pdo = db();
$flash = null;
$lineNotifySummary = null;

// ดึงรายชื่อสาขาที่ผู้ใช้เข้าถึงได้
$hasAllBranches = !empty($user['has_all_branches']);
$allowedBranchIds = array_values(array_filter(array_map('strval', (array) ($user['branch_ids'] ?? []))));

if ($hasAllBranches || !$allowedBranchIds) {
    $bStmt = $pdo->prepare(
        'SELECT id, code, name FROM branches WHERE organization_id = :org AND deleted_at IS NULL ORDER BY code ASC'
    );
    $bStmt->execute(['org' => $orgId]);
    $branches = $bStmt->fetchAll();
} else {
    $placeholders = [];
    $params = ['org' => $orgId];
    foreach ($allowedBranchIds as $idx => $bid) {
        $key = ':b' . $idx;
        $placeholders[] = $key;
        $params[$key] = $bid;
    }
    $bStmt = $pdo->prepare(
        'SELECT id, code, name FROM branches WHERE organization_id = :org AND deleted_at IS NULL AND id IN (' . implode(',', $placeholders) . ') ORDER BY code ASC'
    );
    $bStmt->execute($params);
    $branches = $bStmt->fetchAll();
}

$branchMap = [];
foreach ($branches as $b) {
    $branchMap[(string) $b['id']] = (string) $b['code'] . ' - ' . (string) $b['name'];
}

// ดึงข้อมูลทรัพย์สิน (assets) และยานพาหนะ (vehicles) หากมีตาราง
$assets = [];
if (table_exists_wo($pdo, 'assets')) {
    $aCols = get_columns_wo($pdo, 'assets');
    $labelExpr = isset($aCols['asset_code']) && isset($aCols['name'])
        ? "COALESCE(asset_code || ' - ' || name, name, id::text)"
        : "COALESCE(id::text)";
    $bCol = isset($aCols['branch_id']) ? 'branch_id' : 'NULL::uuid AS branch_id';
    $dCol = isset($aCols['service_domain']) ? "COALESCE(service_domain, 'facility')" : "'facility'";
    $aSql = "SELECT id, {$bCol}, {$dCol} AS service_domain, {$labelExpr} AS label FROM assets WHERE organization_id = :org";
    if (isset($aCols['deleted_at'])) {
        $aSql .= ' AND deleted_at IS NULL';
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

            // เคารพ constraint chk_wo_target_exclusive (ห้ามใส่ asset_id และ vehicle_id พร้อมกัน)
            $assetId = null;
            $vehicleId = null;
            if ($serviceDomain === 'fleet') {
                $vehicleId = $selectedVehicleId !== '' ? $selectedVehicleId : null;
            } else {
                $assetId = $selectedAssetId !== '' ? $selectedAssetId : null;
            }

            // รวมข้อมูลตัวเครื่อง / ทะเบียน / จุดที่ตั้งที่กรอกอิสระ เข้ากับรายละเอียด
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

            $pdo->beginTransaction();

            $insSql = 'INSERT INTO work_orders (
                organization_id, branch_id, requester_user_id, asset_id, vehicle_id,
                wo_number, service_domain, wo_type, priority, status, title, description
            ) VALUES (
                :org_id, :branch_id, :req_uid, :asset_id, :vehicle_id,
                :wo_number, :domain, :wo_type, :priority, :status, :title, :description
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
            ]);
            $woId = (string) $insStmt->fetchColumn();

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
            ]);

            // ส่งแจ้งเตือนเข้ากลุ่ม LINE ตามสายงานช่างและสาขา
            $branchLabel = $branchMap[$branchId] ?? $branchId;
            $lineText = "🛠️ แจ้งซ่อมใหม่: {$woNumber}\n"
                . "สาขา: {$branchLabel}\n"
                . "สายงาน: " . ($domainOptions[$serviceDomain] ?? strtoupper($serviceDomain)) . "\n"
                . "ความเร่งด่วน: " . ($priorityOptions[$priority] ?? $priority) . "\n"
                . "หัวข้อ: {$title}\n"
                . ($manualMachineInfo !== '' ? "เครื่อง/ทะเบียน: {$manualMachineInfo}\n" : '')
                . ($manualLocationInfo !== '' ? "จุดที่ตั้ง: {$manualLocationInfo}\n" : '')
                . ($rawDescription !== '' ? "รายละเอียด: {$rawDescription}\n" : '')
                . "ผู้แจ้ง: {$actorName}";

            $pushResults = notify_work_order_to_line_groups($orgId, $branchId, $serviceDomain, $lineText);
            $sentOk = count(array_filter($pushResults, static fn(array $r): bool => !empty($r['ok'])));
            $sentTotal = count($pushResults);

            if ($sentTotal > 0) {
                $lineNotifySummary = "ส่งแจ้งเตือนกลุ่ม LINE แล้ว {$sentOk}/{$sentTotal} กลุ่ม";
            } else {
                $lineNotifySummary = "บันทึกใบแจ้งซ่อมแล้ว (ยังไม่ได้ผูกกลุ่ม LINE สำหรับสายงาน/สาขานี้)";
            }

            $flash = [
                'type' => 'success',
                'msg'  => "สร้างใบแจ้งซ่อม {$woNumber} เรียบร้อยแล้ว — {$lineNotifySummary}",
            ];
        } elseif ($action === 'update_status') {
            $woId = trim((string) ($_POST['wo_id'] ?? ''));
            $newStatus = strtolower(trim((string) ($_POST['status'] ?? '')));
            if (!isset($statusOptions[$newStatus])) {
                throw new RuntimeException('สถานะที่เลือกไม่ถูกต้อง');
            }

            $curStmt = $pdo->prepare(
                'SELECT id, wo_number, branch_id, service_domain, title, status FROM work_orders WHERE id = :id AND organization_id = :org AND deleted_at IS NULL'
            );
            $curStmt->execute(['id' => $woId, 'org' => $orgId]);
            $woRow = $curStmt->fetch();
            if (!$woRow) {
                throw new RuntimeException('ไม่พบใบแจ้งซ่อม');
            }

            $oldStatus = (string) $woRow['status'];
            $extraSet = '';
            if ($newStatus === 'in_progress') {
                $extraSet = ', started_at = COALESCE(started_at, NOW())';
            } elseif ($newStatus === 'completed') {
                $extraSet = ', completed_at = COALESCE(completed_at, NOW())';
            } elseif ($newStatus === 'closed') {
                $extraSet = ', closed_at = COALESCE(closed_at, NOW())';
            }

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE work_orders SET status = :st, updated_at = NOW(){$extraSet} WHERE id = :id")
                ->execute(['st' => $newStatus, 'id' => $woId]);

            if (table_exists_wo($pdo, 'work_order_status_logs')) {
                $logCols = get_columns_wo($pdo, 'work_order_status_logs');
                if (isset($logCols['to_status'])) {
                    $pdo->prepare(
                        'INSERT INTO work_order_status_logs (work_order_id, from_status, to_status, changed_by, comment)
                         VALUES (:wo_id, :from_st, :to_st, :uid, :note)'
                    )->execute([
                        'wo_id'   => $woId,
                        'from_st' => $oldStatus,
                        'to_st'   => $newStatus,
                        'uid'     => $userId !== '' ? $userId : null,
                        'note'    => "อัปเดตสถานะโดย {$actorName}",
                    ]);
                }
            }
            $pdo->commit();

            write_audit($orgId, (string) $woRow['branch_id'], $userId !== '' ? $userId : null, 'work_order.status_changed', 'work_orders', $woId, ['status' => $oldStatus], ['status' => $newStatus]);

            $statusMsg = "🔄 อัปเดตสถานะ {$woRow['wo_number']}\n"
                . "หัวข้อ: {$woRow['title']}\n"
                . "สถานะ: " . ($statusOptions[$newStatus] ?? $newStatus) . "\n"
                . "ผู้ดำเนินการ: {$actorName}";
            notify_work_order_to_line_groups($orgId, (string) $woRow['branch_id'], (string) $woRow['service_domain'], $statusMsg);

            $flash = ['type' => 'success', 'msg' => "อัปเดตสถานะใบแจ้งซ่อม {$woRow['wo_number']} เป็น {$newStatus} เรียบร้อยแล้ว"];
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $flash = ['type' => 'danger', 'msg' => $e->getMessage()];
    }
}

// ดึงรายการใบแจ้งซ่อมตามขอบเขตสาขา
$listSql = 'SELECT wo.id, wo.wo_number, wo.branch_id, wo.service_domain, wo.priority, wo.status, wo.title, wo.description, wo.created_at,
                   b.code AS branch_code, b.name AS branch_name
            FROM work_orders wo
            LEFT JOIN branches b ON b.id = wo.branch_id
            WHERE wo.organization_id = :org AND wo.deleted_at IS NULL';
$listParams = ['org' => $orgId];

if (!$hasAllBranches && $allowedBranchIds) {
    $inPlaceholders = [];
    foreach ($allowedBranchIds as $idx => $bid) {
        $k = ':lb' . $idx;
        $inPlaceholders[] = $k;
        $listParams[$k] = $bid;
    }
    $listSql .= ' AND wo.branch_id IN (' . implode(',', $inPlaceholders) . ')';
}
$listSql .= ' ORDER BY wo.created_at DESC LIMIT 100';

$listStmt = $pdo->prepare($listSql);
$listStmt->execute($listParams);
$workOrders = $listStmt->fetchAll();

$defaultBranchId = $branches[0]['id'] ?? '';
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ใบแจ้งซ่อม (Work Orders) | Enterprise CMMS</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-light">
  <?php require __DIR__ . '/includes/nav.php'; ?>

  <main class="container-fluid px-4 pb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
      <div>
        <h4 class="fw-bold mb-0"><i class="fa-solid fa-clipboard-list text-primary me-2"></i>ใบแจ้งซ่อม (Work Orders)</h4>
        <div class="small text-muted">แจ้งซ่อมแยกตามสาขาและสายงานช่าง พร้อมส่งแจ้งเตือนเข้ากลุ่ม LINE ทันที</div>
      </div>
      <?php if (can('org.manage') || can('audit.view')): ?>
        <a href="/line_groups.php" class="btn btn-outline-success btn-sm">
          <i class="fa-brands fa-line me-1"></i> ตั้งค่ากลุ่ม LINE ทีมช่าง
        </a>
      <?php endif; ?>
    </div>

    <?php if ($flash): ?>
      <div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
        <?= h($flash['msg']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <div class="card border-0 shadow-sm mb-4">
      <div class="card-header bg-white fw-bold py-3">
        <i class="fa-solid fa-plus text-success me-1"></i> เปิดใบแจ้งซ่อมใหม่
      </div>
      <div class="card-body">
        <form method="post" id="woForm">
          <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
          <input type="hidden" name="action" value="create_wo">

          <div class="row g-3 mb-3">
            <div class="col-md-3">
              <label class="form-label fw-semibold">สาขา *</label>
              <select name="branch_id" class="form-select" required>
                <option value="">-- เลือกสาขา --</option>
                <?php foreach ($branches as $b): ?>
                  <option value="<?= h((string) $b['id']) ?>" <?= $defaultBranchId === (string) $b['id'] ? 'selected' : '' ?>>
                    <?= h((string) $b['code']) ?> - <?= h((string) $b['name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-3">
              <label class="form-label fw-semibold">สายงาน *</label>
              <select name="service_domain" id="serviceDomain" class="form-select" required>
                <?php foreach ($domainOptions as $k => $v): ?>
                  <option value="<?= h($k) ?>"><?= h($v) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-2">
              <label class="form-label fw-semibold">ความเร่งด่วน *</label>
              <select name="priority" class="form-select" required>
                <?php foreach ($priorityOptions as $k => $v): ?>
                  <option value="<?= h($k) ?>" <?= $k === 'normal' ? 'selected' : '' ?>><?= h($v) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-4">
              <label class="form-label fw-semibold">หัวข้อปัญหา *</label>
              <input type="text" name="title" class="form-control" placeholder="เช่น เครื่อง POS สาขากันทรลักษณ์ไม่พิมพ์ใบเสร็จ" required>
            </div>
          </div>

          <div class="row g-3 mb-3">
            <div class="col-md-4" id="assetSelectGroup">
              <label class="form-label fw-semibold">เลือกทรัพย์สิน/เครื่องจากระบบ (ถ้ามี)</label>
              <select name="asset_id" class="form-select">
                <option value="">-- ไม่ระบุ / กรอกข้อมูลเครื่องเองด้านข้าง --</option>
                <?php foreach ($assets as $a): ?>
                  <option value="<?= h((string) $a['id']) ?>"><?= h((string) $a['label']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-4 d-none" id="vehicleSelectGroup">
              <label class="form-label fw-semibold">เลือกทะเบียนรถจากระบบ (ถ้ามี)</label>
              <select name="vehicle_id" class="form-select">
                <option value="">-- ไม่ระบุ / กรอกทะเบียนรถเองด้านข้าง --</option>
                <?php foreach ($vehicles as $v): ?>
                  <option value="<?= h((string) $v['id']) ?>"><?= h((string) $v['label']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-4">
              <label class="form-label fw-semibold">รหัสเครื่อง / Serial / ทะเบียนรถ (กรอกเพิ่มได้)</label>
              <input type="text" name="manual_machine_info" class="form-control" placeholder="เช่น POS-02, S/N 99812, กข-4567 หรือเครื่องสำรอง">
            </div>

            <div class="col-md-4">
              <label class="form-label fw-semibold">จุดที่ตั้ง / จุดติดตั้ง (กรอกเพิ่มได้)</label>
              <input type="text" name="manual_location_info" class="form-control" placeholder="เช่น เคาน์เตอร์ 1, ห้องเย็นหลังร้าน, ลานจอดรถ">
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label fw-semibold">รายละเอียดเพิ่มเติม</label>
            <textarea name="description" rows="2" class="form-control" placeholder="อาการเสียที่พบ ข้อความ Error หรือเวลาที่เริ่มเกิดปัญหา"></textarea>
          </div>

          <button type="submit" class="btn btn-primary">
            <i class="fa-solid fa-paper-plane me-1"></i> ส่งใบแจ้งซ่อม
          </button>
        </form>
      </div>
    </div>

    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white fw-bold py-3">
        รายการใบแจ้งซ่อม (<?= count($workOrders) ?>)
      </div>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th>เลขที่</th>
              <th>สาขา</th>
              <th>สายงาน / เร่งด่วน</th>
              <th>หัวข้อ</th>
              <th>สถานะ</th>
              <th style="min-width: 210px;">อัปเดตสถานะ</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$workOrders): ?>
              <tr>
                <td colspan="6" class="text-center text-muted py-4">ยังไม่มีรายการใบแจ้งซ่อมในขอบเขตสาขาของคุณ</td>
              </tr>
            <?php else: ?>
              <?php foreach ($workOrders as $wo): ?>
                <tr>
                  <td class="font-monospace fw-semibold"><?= h((string) $wo['wo_number']) ?></td>
                  <td class="small"><?= h((string) (($wo['branch_code'] ?? '') ? ($wo['branch_code'] . ' - ' . $wo['branch_name']) : $wo['branch_id'])) ?></td>
                  <td class="small">
                    <span class="badge bg-secondary-subtle text-dark"><?= h(strtoupper((string) $wo['service_domain'])) ?></span>
                    <span class="badge bg-warning-subtle text-dark"><?= h((string) $wo['priority']) ?></span>
                  </td>
                  <td>
                    <div class="fw-semibold"><?= h((string) $wo['title']) ?></div>
                    <?php if (!empty($wo['description'])): ?>
                      <div class="small text-muted text-break"><?= nl2br(h((string) $wo['description'])) ?></div>
                    <?php endif; ?>
                  </td>
                  <td><span class="badge bg-primary"><?= h((string) $wo['status']) ?></span></td>
                  <td>
                    <form method="post" class="d-flex gap-1">
                      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                      <input type="hidden" name="action" value="update_status">
                      <input type="hidden" name="wo_id" value="<?= h((string) $wo['id']) ?>">
                      <select name="status" class="form-select form-select-sm">
                        <?php foreach ($statusOptions as $sk => $sv): ?>
                          <option value="<?= h($sk) ?>" <?= (string) $wo['status'] === $sk ? 'selected' : '' ?>><?= h($sv) ?></option>
                        <?php endforeach; ?>
                      </select>
                      <button type="submit" class="btn btn-sm btn-outline-primary">บันทึก</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </main>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    const domainSel = document.getElementById('serviceDomain');
    const assetGrp = document.getElementById('assetSelectGroup');
    const vehicleGrp = document.getElementById('vehicleSelectGroup');
    function syncTargetPicker() {
      const isFleet = domainSel && domainSel.value === 'fleet';
      assetGrp.classList.toggle('d-none', isFleet);
      vehicleGrp.classList.toggle('d-none', !isFleet);
    }
    domainSel?.addEventListener('change', syncTargetPicker);
    syncTargetPicker();
  </script>
</body>
</html>
<div class="container-fluid py-2 px-4 d-flex justify-content-end"><a href="calendar.php" class="btn btn-outline-primary btn-sm">เธเธเธดเธ—เธดเธเธเธฒเธเธชเนเธงเธเธเธฅเธฒเธ</a></div>