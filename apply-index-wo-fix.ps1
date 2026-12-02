Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$idxPath = Join-Path $PSScriptRoot "src\public\index.php"
$utf8 = New-Object System.Text.UTF8Encoding($false)
$raw = [System.IO.File]::ReadAllText($idxPath, $utf8)

$startTag = "// --- RECENT_WO_FIX_START ---"
$endTag   = "// --- RECENT_WO_FIX_END ---"

$sPos = $raw.IndexOf($startTag)
$ePos = $raw.IndexOf($endTag)

$cleanPhp = @"
<?php
$startTag
if (empty(`$recentWorkOrders) && isset(`$pdo) && (`$pdo instanceof PDO)) {
    try {
        `$sqlRecentFixed = 'SELECT id, wo_number, title, COALESCE(service_domain::text, ''general'') AS service_domain, COALESCE(status::text, ''submitted'') AS status, created_at FROM work_orders WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 6';
        `$stRecentFixed = `$pdo->query(`$sqlRecentFixed);
        if (`$stRecentFixed) {
            `$recentWorkOrders = `$stRecentFixed->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable `$e) {
    }
}
$endTag
?>
"@

if ($sPos -ge 0 -and $ePos -gt $sPos) {
    $blockStart = $raw.LastIndexOf("<?php", $sPos)
    $blockEnd   = $raw.IndexOf("?>", $ePos)
    if ($blockStart -ge 0 -and $blockEnd -gt $blockStart) {
        $raw = $raw.Substring(0, $blockStart) + $cleanPhp + $raw.Substring($blockEnd + 2)
    } else {
        $innerPhp = $cleanPhp.Replace("<?php`n", "").Replace("`n?>", "")
        $raw = $raw.Substring(0, $sPos) + $innerPhp + $raw.Substring($ePos + $endTag.Length)
    }
} else {
    $anchor = '<?php if (!`$recentWorkOrders): ?>'
    $aPos = $raw.IndexOf($anchor)
    if ($aPos -lt 0) {
        throw "Anchor if (!`$recentWorkOrders) not found in index.php"
    }
    $raw = $raw.Substring(0, $aPos) + $cleanPhp + "`n" + $raw.Substring($aPos)
}

[System.IO.File]::WriteAllText($idxPath, $raw, $utf8)
Write-Host "Updated recentWorkOrders block cleanly in $idxPath" -ForegroundColor Green