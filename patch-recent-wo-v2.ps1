Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$idxFile = Join-Path $PSScriptRoot "src\public\index.php"
$utf8 = [System.Text.UTF8Encoding]::new($false)
$raw = [System.IO.File]::ReadAllText($idxFile, $utf8)

$startMark = "// --- RECENT_WO_FALLBACK_START ---"
$endMark   = "// --- RECENT_WO_FALLBACK_END ---"

$block = @(
    $startMark,
    "if (empty(\$recentWorkOrders) && isset(\$pdo) && (\$pdo instanceof PDO)) {",
    "    try {",
    "        \$stR = \$pdo->query(\"SELECT id, wo_number, title, COALESCE(service_domain::text, 'general') AS service_domain, COALESCE(status::text, 'submitted') AS status, created_at FROM work_orders WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 5\");",
    "        if (\$stR) { \$recentWorkOrders = \$stR->fetchAll(PDO::FETCH_ASSOC); }",
    "    } catch (Throwable \$e) { }",
    "}",
    $endMark
) -join "`n"

$loopToken = "foreach (`$recentWorkOrders as `$wo)"
$pos = $raw.IndexOf($loopToken)
if ($pos -ge 0) {
    if ($raw.IndexOf($startMark) -lt 0) {
        $raw = $raw.Substring(0, $pos) + $block + "`n" + $raw.Substring($pos)
        [System.IO.File]::WriteAllText($idxFile, $raw, $utf8)
        Write-Host "Patched recentWorkOrders fallback successfully." -ForegroundColor Green
    } else {
        Write-Host "recentWorkOrders fallback already exists." -ForegroundColor Yellow
    }
} else {
    Write-Host "Loop anchor not found in index.php." -ForegroundColor Yellow
}