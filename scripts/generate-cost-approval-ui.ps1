param(
    [string]$Root = "H:\cmms-platform"
)

$outDir = Join-Path $Root "scripts\out"
New-Item -ItemType Directory -Force -Path $outDir | Out-Null

$lines = @(
    '<?php',
    '// 1) หลังบันทึกค่าซ่อมและ commit/audit สำเร็จ (ต่อจากจุดบันทึก total_cost ใน work_orders.php)',
    '// หากช่างเลือกโหมด cost_request_mode === ''request_approval'' และ $hasCostInput && $parsedCost > 0:',
    'if (isset($_POST[''cost_request_mode'']) && (string) $_POST[''cost_request_mode''] === ''request_approval'' && $hasCostInput && $parsedCost > 0) {',
    '    if (function_exists(''notify_cost_approval_requested'')) {',
    '        $scheme = (!empty($_SERVER[''HTTPS'']) && strtolower((string) $_SERVER[''HTTPS'']) !== ''off'') ? ''https'' : ''http'';',
    '        $host = trim((string) ($_SERVER[''HTTP_HOST''] ?? ''localhost''));',
    '        $detailUrl = $scheme . ''://'' . $host . ''/work_orders.php?wo_id='' . rawurlencode((string) $woRow[''id'']) . ''&focus_approval=1'';',
    '        $woForNotify = $woRow;',
    '        $woForNotify[''total_cost''] = $parsedCost;',
    '        notify_cost_approval_requested($orgId, $woForNotify, $detailUrl, $actorName ?? '''');',
    '    }',
    '}',
    '?>',
    '',
    '<!-- 2) ปุ่มส่งขออนุมัติวางคู่กับปุ่มบันทึกใน statusForm_<id> (แสดงเมื่อกรอกยอดค่าใช้จ่ายและไม่อยู่ในโหมดอ่านอย่างเดียวของงานซ่อม) -->',
    '<!-- <button type="submit" name="cost_request_mode" value="request_approval" class="btn btn-sm btn-outline-warning">บันทึกและส่งขออนุมัติค่าใช้จ่าย</button> -->',
    '',
    '<!-- 3) กล่องพิจารณาค่าใช้จ่ายภายใน #woDetailModal (อิงสิทธิ์อนุมัติแยกจาก $isExecReadOnly) -->',
    '<div id="woCostApprovalBox" class="border rounded-3 p-3 mt-3 bg-light d-none">',
    '  <div class="d-flex justify-content-between align-items-center mb-2">',
    '    <strong class="small text-dark">การพิจารณาอนุมัติค่าใช้จ่าย</strong>',
    '    <span id="woCostApprovalBadge" class="badge text-bg-secondary">-</span>',
    '  </div>',
    '  <div class="small text-muted mb-2" id="woCostApprovalSummary">ยอดค่าใช้จ่าย: -</div>',
    '  <div class="small mb-2 d-none" id="woCostApprovalLastNoteWrap">',
    '    <span class="text-muted">หมายเหตุล่าสุด:</span> <span id="woCostApprovalLastNote"></span>',
    '  </div>',
    '  <form method="post" id="woCostApprovalForm" class="d-none">',
    '    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) ($csrfToken ?? $_SESSION[''csrf_token''] ?? ''''), ENT_QUOTES, ''UTF-8'') ?>">',
    '    <input type="hidden" name="action" value="decide_cost_approval">',
    '    <input type="hidden" name="wo_id" id="woCostApprovalWoId" value="">',
    '    <input type="hidden" name="decision" id="woCostApprovalDecision" value="">',
    '    <div class="mb-2">',
    '      <label for="woCostApprovalNote" class="form-label small mb-1">หมายเหตุผู้บริหาร (บังคับเมื่อขอทบทวน)</label>',
    '      <textarea name="approval_note" id="woCostApprovalNote" rows="2" class="form-control form-control-sm" placeholder="ระบุเหตุผลหรือสิ่งที่ต้องการให้ช่างทบทวน..."></textarea>',
    '    </div>',
    '    <div class="d-flex gap-2">',
    '      <button type="submit" class="btn btn-sm btn-success" onclick="document.getElementById(''woCostApprovalDecision'').value=''approve'';">อนุมัติค่าใช้จ่าย</button>',
    '      <button type="submit" class="btn btn-sm btn-outline-danger" onclick="document.getElementById(''woCostApprovalDecision'').value=''revise'';">ขอทบทวน</button>',
    '    </div>',
    '  </form>',
    '</div>'
)

$targetFile = Join-Path $outDir "cost_approval_ui.php"
Set-Content -Path $targetFile -Value ($lines -join "`r`n") -Encoding UTF8
php -l $targetFile
