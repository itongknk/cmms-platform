Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$idxFile = Join-Path $PSScriptRoot "src\public\index.php"
$utf8 = [System.Text.UTF8Encoding]::new($false)
$raw = [System.IO.File]::ReadAllText($idxFile, $utf8)

$marker = '// --- RECENT_WO_FALLBACK_START ---'
if ($raw -notlike "*$marker*") {
    $anchor = '$recentWorkOrders = [];'
    $idx = $raw.IndexOf($anchor)
    if ($idx -ge 0) {
        $target = 'if (!$recentWorkOrders)' 
        $tPos = $raw.IndexOf("if (!`$recentWorkOrders)")
        if ($tPos -lt 0) { $tPos = $raw.IndexOf("if (!`$recentWorkOrders") }
        $loopMarker = "foreach (`$recentWorkOrders as `$wo)"
        $lPos = $raw.IndexOf($loopMarker)
        if ($lPos -ge 0) {
            $fallbackCode = @"
$marker
if (empty(`$recentWorkOrders) && isset(`$pdo) && (`$pdo instanceof PDO)) {
    try {
        `$stRecent = `$pdo->query("SELECT id, wo_number, title, COALESCE(service_domain::text, 'general') AS service_domain, COALESCE(status::text, 'submitted') AS status, created_at FROM work_orders WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 5");
        if (`$stRecent) { `$recentWorkOrders = `$stRecent->fetchAll(PDO::FETCH_ASSOC); }
    } catch (Throwable `$e) { /* keep empty */ }
}
// --- RECENT_WO_FALLBACK_END ---
"@
            $raw = $raw.Substring(0, $lPos) + $fallbackCode + "`n" + $raw.Substring($lPos)
            [System.IO.File]::WriteAllText($idxFile, $raw, $utf8)
            Write-Host "Injected fallback loader for $recentWorkOrders in index.php" -ForegroundColor Green
        } else {
            Write-Host "Could not find foreach ($recentWorkOrders as $wo) in index.php" -ForegroundColor Yellow
        }
    }
} else {
    Write-Host "Fallback already present in index.php" -ForegroundColor Yellow
}