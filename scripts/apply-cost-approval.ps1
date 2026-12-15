param(
    [string]$Root = "H:\cmms-platform"
)

$woPath = Join-Path $Root "src\public\work_orders.php"
$lnPath = Join-Path $Root "src\public\includes\line_notify.php"
$outDir = Join-Path $Root "scripts\out"

if (-not (Test-Path $woPath)) { throw "Not found: $woPath" }
if (-not (Test-Path $lnPath)) { throw "Not found: $lnPath" }

$stamp = Get-Date -Format "yyyyMMdd_HHmmss"
Copy-Item $woPath "$woPath.bak_$stamp" -Force
Copy-Item $lnPath "$lnPath.bak_$stamp" -Force
Write-Host "Backed up files with stamp $stamp" -ForegroundColor Yellow

# 1. Append cost approval notify helpers to line_notify.php if not already present
$lnContent = Get-Content $lnPath -Raw -Encoding UTF8
if ($lnContent -notmatch "function notify_cost_approval_requested") {
    $lnSnippetPath = Join-Path $outDir "cost_approval_line_notify.php"
    if (Test-Path $lnSnippetPath) {
        $lnSnippet = (Get-Content $lnSnippetPath -Raw -Encoding UTF8) -replace '^\s*<\?php\s*', ''
        $lnUpdated = $lnContent.TrimEnd() + "`r`n`r`n" + $lnSnippet.Trim() + "`r`n"
        Set-Content -Path $lnPath -Value $lnUpdated -Encoding UTF8
        Write-Host "Merged cost approval helpers into line_notify.php" -ForegroundColor Green
    }
}

# 2. Update work_orders.php modal payloads & JS helpers
$woLines = Get-Content $woPath -Encoding UTF8
$woText = $woLines -join "`r`n"

$payloadFields = @(
    "                'total_cost'           => (float) (\$wo['total_cost'] ?? \$wo['repair_cost'] ?? \$wo['actual_cost'] ?? \$wo['cost'] ?? 0),",
    "                'can_approve_cost'     => function_exists('can_approve_work_order_cost_row') ? can_approve_work_order_cost_row(\$wo, (bool) (\$canApproveWorkOrderCost ?? false), (bool) (\$hasAllBranches ?? false), (array) (\$allowedBranchIds ?? [])) : false,",
    "                'cost_approval_status' => (string) (\$costApprovalMetaByWoId[(string) (\$wo['id'] ?? '')]['status'] ?? ''),",
    "                'cost_approval_note'   => (string) (\$costApprovalMetaByWoId[(string) (\$wo['id'] ?? '')]['note'] ?? ''),"
) -join "`r`n"

if ($woText -notmatch "'can_approve_cost'") {
    $woText = [regex]::Replace(
        $woText,
        "('attachments'\s*=>\s*\$woAtts,\s*\r?\n\s*\];)",
        $payloadFields + "`r`n" + '$1'
    )
    Write-Host "Added cost approval fields to modalPayload blocks" -ForegroundColor Green
}

$jsSnippetPath = Join-Path $outDir "cost_approval_modal_focus.php"
if (-not (Test-Path $jsSnippetPath)) {
    $jsSnippetPath = Join-Path $outDir "cost_approval_modal_focus.js"
}

if ((Test-Path $jsSnippetPath) -and ($woText -notmatch "function renderCostApprovalBox")) {
    $jsCode = Get-Content $jsSnippetPath -Raw -Encoding UTF8
    $woText = $woText.Replace(
        "function openWorkOrderModal(data) {",
        "function openWorkOrderModal(data) {`r`n      if (typeof renderCostApprovalBox === 'function') { renderCostApprovalBox(data); }"
    )
    $woText = [regex]::Replace(
        $woText,
        "(\r?\n\s*const params = new URLSearchParams\(window\.location\.search\);)",
        "`r`n" + $jsCode.Trim() + '$1',
        1
    )
    Write-Host "Merged renderCostApprovalBox and modal focus helper into work_orders.php" -ForegroundColor Green
}

Set-Content -Path $woPath -Value $woText -Encoding UTF8

Write-Host "=== Running php -l ===" -ForegroundColor Cyan
php -l $lnPath
php -l $woPath
