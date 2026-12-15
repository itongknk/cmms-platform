<?php
// Context helper snippet for $canApproveWorkOrderCost and $costApprovalMetaByWoId before rendering work order rows
if (!function_exists('can_approve_work_order_cost_row')) {
    function can_approve_work_order_cost_row(array $woRow, bool $canApproveAll, bool $hasAllBranches, array $allowedBranchIds): bool {
        if (!$canApproveAll) { return false; }
        if ($hasAllBranches) { return true; }
        $bId = trim((string) ($woRow['branch_id'] ?? ''));
        if ($bId === '') { return false; }
        return in_array($bId, $allowedBranchIds, true);
    }
}

$costApprovalMetaByWoId = [];
if (!empty($woIds) && isset($pdo) && $pdo instanceof PDO) {
    $placeholders = implode(',', array_fill(0, count($woIds), '?'));
    $logSql = "SELECT work_order_id, comment, created_at FROM work_order_status_logs WHERE work_order_id::text IN ({$placeholders}) AND (comment LIKE '[cost_approved]%' OR comment LIKE '[cost_revision_requested]%' OR comment LIKE '[cost_approval_requested]%') ORDER BY created_at DESC";
    $logStmt = $pdo->prepare($logSql);
    $logStmt->execute(array_values($woIds));
    while ($lr = $logStmt->fetch(PDO::FETCH_ASSOC)) {
        $widKey = (string) ($lr['work_order_id'] ?? '');
        if ($widKey === '' || isset($costApprovalMetaByWoId[$widKey])) { continue; }
        $cmt = (string) ($lr['comment'] ?? '');
        $statusVal = '';
        if (str_starts_with($cmt, '[cost_approved]')) { $statusVal = 'approved'; }
        elseif (str_starts_with($cmt, '[cost_revision_requested]')) { $statusVal = 'revision_requested'; }
        elseif (str_starts_with($cmt, '[cost_approval_requested]')) { $statusVal = 'pending'; }
        $noteVal = '';
        $dashPos = strpos($cmt, ' — ');
        if ($dashPos !== false) { $noteVal = trim(substr($cmt, $dashPos + strlen(' — '))); }
        $costApprovalMetaByWoId[$widKey] = ['status' => $statusVal, 'note' => $noteVal];
    }
}