param(
    [string]$Root = "H:\cmms-platform"
)

$outDir = Join-Path $Root "scripts\out"
New-Item -ItemType Directory -Force -Path $outDir | Out-Null

$lines = @(
    '<?php',
    '// Handler for decide_cost_approval in work_orders.php (separate from $isExecReadOnly)',
    'if ($action === ''decide_cost_approval'') {',
    '    $woId = trim((string) ($_POST[''wo_id''] ?? ''''));',
    '    $decision = strtolower(trim((string) ($_POST[''decision''] ?? '''')));',
    '    $approvalNote = trim((string) ($_POST[''approval_note''] ?? ''''));',
    '',
    '    if ($woId === '''') { throw new RuntimeException(''ไม่พบรหัสใบแจ้งซ่อม''); }',
    '    if (!in_array($decision, [''approve'', ''revise''], true)) { throw new RuntimeException(''ตัวเลือกการพิจารณาค่าใช้จ่ายไม่ถูกต้อง''); }',
    '    if ($decision === ''revise'' && $approvalNote === '''') { throw new RuntimeException(''กรุณาระบุเหตุผลหรือสิ่งที่ต้องการให้ทบทวน''); }',
    '',
    '    $curStmt = $pdo->prepare(''SELECT * FROM work_orders WHERE id::text = :id AND organization_id::text = :org AND deleted_at IS NULL LIMIT 1'');',
    '    $curStmt->execute([''id'' => $woId, ''org'' => $orgId]);',
    '    $woRow = $curStmt->fetch(PDO::FETCH_ASSOC);',
    '    if (!$woRow) { throw new RuntimeException(''ไม่พบใบแจ้งซ่อม''); }',
    '    if (!can_approve_work_order_cost_row($woRow, $canApproveWorkOrderCost, $hasAllBranches, $allowedBranchIds)) {',
    '        throw new RuntimeException(''ไม่มีสิทธิ์อนุมัติค่าใช้จ่ายของใบแจ้งซ่อมนี้หรืออยู่นอกขอบเขตสาขาที่ได้รับสิทธิ์'');',
    '    }',
    '',
    '    $currentCost = 0.0;',
    '    foreach ([''total_cost'', ''repair_cost'', ''actual_cost'', ''cost''] as $cCol) {',
    '        if (isset($woRow[$cCol]) && is_numeric($woRow[$cCol])) {',
    '            $currentCost = round((float) $woRow[$cCol], 2);',
    '            break;',
    '        }',
    '    }',
    '    if ($currentCost <= 0) { throw new RuntimeException(''ใบแจ้งซ่อมนี้ยังไม่มีรายการค่าใช้จ่ายที่ต้องพิจารณา''); }',
    '',
    '    $curStatus = strtolower(trim((string) ($woRow[''status''] ?? ''submitted'')));',
    '    $actorId = trim((string) ($userId ?? $user[''id''] ?? ''''));',
    '    $decisionTag = ($decision === ''approve'') ? ''cost_approved'' : ''cost_revision_requested'';',
    '    $decisionLabel = ($decision === ''approve'') ? ''อนุมัติค่าใช้จ่ายแล้ว'' : ''ขอทบทวนค่าใช้จ่าย'';',
    '    $logNote = "[{$decisionTag}] {$decisionLabel} (" . number_format($currentCost, 2) . " บาท)" . ($approvalNote !== '''' ? " — {$approvalNote}" : '''');',
    '',
    '    $pdo->beginTransaction();',
    '    try {',
    '        $pdo->prepare(''UPDATE work_orders SET updated_at = NOW() WHERE id::text = :id'')->execute([''id'' => (string) $woRow[''id'']]);',
    '        if (table_exists_wo($pdo, ''work_order_status_logs'')) {',
    '            $logCols = get_columns_wo($pdo, ''work_order_status_logs'');',
    '            if (isset($logCols[''to_status''])) {',
    '                $insLogSql = ''INSERT INTO work_order_status_logs (work_order_id, from_status, to_status, changed_by, comment'';',
    '                $insLogVals = ''VALUES (:wo_id, :from_st, :to_st, :uid, :note'';',
    '                $logParams = [''wo_id'' => (string) $woRow[''id''], ''from_st'' => $curStatus, ''to_st'' => $curStatus, ''uid'' => $actorId !== '''' ? $actorId : null, ''note'' => $logNote];',
    '                if (isset($logCols[''total_cost''])) {',
    '                    $insLogSql .= '', total_cost'';',
    '                    $insLogVals .= '', :log_cost'';',
    '                    $logParams[''log_cost''] = $currentCost;',
    '                }',
    '                $insLogSql .= '') '' . $insLogVals . '')'';',
    '                $pdo->prepare($insLogSql)->execute($logParams);',
    '            }',
    '        }',
    '        $pdo->commit();',
    '    } catch (Throwable $e) {',
    '        if ($pdo->inTransaction()) { $pdo->rollBack(); }',
    '        throw $e;',
    '    }',
    '',
    '    write_audit($orgId, (string) ($woRow[''branch_id''] ?? ''''), $actorId !== '''' ? $actorId : null, $decision === ''approve'' ? ''work_order.cost_approved'' : ''work_order.cost_revision_requested'', ''work_orders'', (string) $woRow[''id''], [''cost_decision_state'' => ''pending'', ''total_cost'' => $currentCost], array_filter([''cost_decision_state'' => $decision === ''approve'' ? ''approved'' : ''revision_requested'', ''total_cost'' => $currentCost, ''approval_note'' => $approvalNote !== '''' ? $approvalNote : null], static fn($v) => $v !== null));',
    '}'
)

$targetFile = Join-Path $outDir "decide_cost_approval_handler.php"
Set-Content -Path $targetFile -Value ($lines -join "`r`n") -Encoding UTF8
Write-Host "Wrote $targetFile" -ForegroundColor Green
