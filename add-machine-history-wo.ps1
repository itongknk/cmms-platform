Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$woFile = Join-Path $PSScriptRoot "src\public\work_orders.php"
$utf8 = New-Object System.Text.UTF8Encoding($false)
$raw = [System.IO.File]::ReadAllText($woFile, $utf8)

$startMark = "<!-- MACHINE_HISTORY_SECTION_START -->"
$endMark   = "<!-- MACHINE_HISTORY_SECTION_END -->"

$histBlock = @"
// --- RECENT_WO_FIX_START ---
<?php
$machineFilterRaw = trim((string) ($_GET['machine_code'] ?? ''));
$machineFilterNorm = strtoupper(preg_replace('/\s+/', '', $machineFilterRaw));
$machineHistoryGroups = [];
$sourceRows = isset($workOrders) && is_array($workOrders) ? $workOrders : [];
if (empty($sourceRows) && isset($pdo) && ($pdo instanceof PDO)) {
    try {
        $stHist = $pdo->query("SELECT id, wo_number, title, description, service_domain, status, created_at FROM work_orders WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 100");
        if ($stHist) { $sourceRows = $stHist->fetchAll(PDO::FETCH_ASSOC); }
    } catch (Throwable $e) { $sourceRows = []; }
}
foreach ($sourceRows as $rowItem) {
    $blobText = (string) ($rowItem['title'] ?? '') . ' ' . (string) ($rowItem['description'] ?? '');
    $codeKey = '';
    if (preg_match('/(?:รหัสเครื่อง|ทะเบียน|Serial|code)\s*[:\-]?\s*([A-Za-z0-9\-_ก-ฮ]+)/iu', $blobText, $mCode)) {
        $codeKey = strtoupper(trim((string) $mCode[1]));
    } elseif (preg_match('/\b(0\d{2,}|[A-Za-z]{2,}-?\d{1,})\b/', $blobText, $mNum)) {
        $codeKey = strtoupper(trim((string) $mNum[1]));
    } else {
        $codeKey = 'UNSPECIFIED';
    }
    if ($machineFilterNorm !== '' && stripos($codeKey, $machineFilterNorm) === false && mb_stripos($blobText, $machineFilterRaw) === false) {
        continue;
    }
    if (!isset($machineHistoryGroups[$codeKey])) {
        $machineHistoryGroups[$codeKey] = [
            'code' => $codeKey,
            'count' => 0,
            'latest_status' => (string) ($rowItem['status'] ?? 'submitted'),
            'items' => [],
        ];
    }
    $machineHistoryGroups[$codeKey]['count']++;
    $machineHistoryGroups[$codeKey]['items'][] = $rowItem;
}
?>
<div class="card border-0 shadow-sm mt-4">
  <div class="card-header bg-white fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2 py-3">
    <span>ประวัติการซ่อมตามรหัสเครื่อง (รองรับรหัสที่กรอกเองแม้ยังไม่มีทะเบียนเครื่อง)</span>
    <form method="get" class="d-flex gap-2">
      <input type="text" name="machine_code" value="<?= h($machineFilterRaw) ?>" placeholder="เช่น 001, 002, POS-02" class="form-control form-control-sm">
      <button type="submit" class="btn btn-sm btn-primary text-nowrap">ค้นหาประวัติ</button>
      <a href="work_orders.php" class="btn btn-sm btn-outline-secondary text-nowrap">ล้าง</a>
    </form>
  </div>
  <div class="card-body">
    <?php if (empty($machineHistoryGroups)): ?>
      <div class="text-muted small py-2">ไม่พบประวัติการซ่อมตามรหัสเครื่องที่ค้นหา</div>
    <?php else: ?>
      <div class="row g-3">
        <?php foreach ($machineHistoryGroups as $grp): ?>
          <div class="col-md-6">
            <div class="border rounded p-3 h-100 bg-light-subtle">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <strong class="text-primary">รหัสอ้างอิง: <?= h((string) $grp['code']) ?></strong>
                <span class="badge bg-dark">ซ่อมแล้ว <?= (int) $grp['count'] ?> ครั้ง</span>
              </div>
              <ul class="list-unstyled small mb-0">
                <?php foreach ($grp['items'] as $it): ?>
                  <li class="py-1 border-top">
                    <span class="badge bg-secondary"><?= h((string) ($it['status'] ?? 'submitted')) ?></span>
                    <strong><?= h((string) ($it['wo_number'] ?? '')) ?></strong> - <?= h((string) ($it['title'] ?? '')) ?>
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
// --- RECENT_WO_FIX_END ---
"@

$sPos = $raw.IndexOf($startMark)
$ePos = $raw.IndexOf($endMark)
if ($sPos -ge 0 -and $ePos -gt $sPos) {
    $raw = $raw.Substring(0, $sPos) + $histBlock + $raw.Substring($ePos + $endMark.Length)
} else {
    $mainEnd = $raw.IndexOf("</main>")
    if ($mainEnd -ge 0) {
        $raw = $raw.Substring(0, $mainEnd) + "`n" + $histBlock + "`n" + $raw.Substring($mainEnd)
    } else {
        throw "Could not find </main> in work_orders.php"
    }
}

[System.IO.File]::WriteAllText($woFile, $raw, $utf8)
Write-Host "Added machine repair history section to work_orders.php" -ForegroundColor Green