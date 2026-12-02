Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$woFile = Join-Path $PSScriptRoot "src\public\work_orders.php"
if (-not (Test-Path $woFile)) {
    $alt = Get-ChildItem -Path (Join-Path $PSScriptRoot "src") -Filter "work_orders.php" -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($alt) { $woFile = $alt.FullName } else { throw "work_orders.php not found" }
}

$raw = [System.IO.File]::ReadAllText($woFile, [System.Text.UTF8Encoding]::new($false))
$calLinkHtml = '<a href="calendar.php" class="btn btn-outline-primary btn-sm">?????????????????</a>'

if ($raw -notlike "*calendar.php*") {
    if ($raw -match "???????????? LINE ???????") {
        $raw = [regex]::Replace($raw, '(<a[^>]*>.*????????????? LINE ???????.*?</a>)', "$calLinkHtml`n$1", 1)
    } elseif ($raw -match "</nav>") {
        $raw = [regex]::Replace($raw, "</nav>", "  $calLinkHtml`n</nav>", 1)
    } else {
        $raw = [regex]::Replace($raw, "(<body[^>]*>)", "$1`n<div class=""container-fluid pt-3 px-4 d-flex justify-content-end"">$calLinkHtml</div>", 1)
    }
    [System.IO.File]::WriteAllText($woFile, $raw, [System.Text.UTF8Encoding]::new($false))
    Write-Host "Added calendar.php link to $woFile" -ForegroundColor Green
} else {
    Write-Host "calendar.php link already exists in $woFile" -ForegroundColor Yellow
}