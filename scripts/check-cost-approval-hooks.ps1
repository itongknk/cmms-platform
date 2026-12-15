param(
    [string]$Root = "H:\cmms-platform"
)

$woPath = Join-Path $Root "src\public\work_orders.php"
$lnPath = Join-Path $Root "src\public\includes\line_notify.php"

Write-Host "=== 1. Check work_orders.php hooks ===" -ForegroundColor Cyan
Select-String -Path $woPath -Pattern "isExecReadOnly|can_edit_work_order_row|total_cost|woDetailModal|openWorkOrderModal" |
    Select-Object -First 40 Path, LineNumber, Line | Format-Table -AutoSize

Write-Host "=== 2. Check line_notify.php functions ===" -ForegroundColor Cyan
Select-String -Path $lnPath -Pattern "^function |cmms_user_can_receive_line_notify|notify_user_by_id_line_flex" |
    Select-Object -First 30 Path, LineNumber, Line | Format-Table -AutoSize
