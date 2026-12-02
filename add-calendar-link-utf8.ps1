Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$woFile = Join-Path $PSScriptRoot "src\public\work_orders.php"
if (-not (Test-Path $woFile)) {
    $alt = Get-ChildItem -Path (Join-Path $PSScriptRoot "src") -Filter "work_orders.php" -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($alt) { $woFile = $alt.FullName } else { throw "work_orders.php not found" }
}

$utf8 = [System.Text.UTF8Encoding]::new($false)
$raw = [System.IO.File]::ReadAllText($woFile, $utf8)
$calLinkHtml = '<a href="calendar.php" class="btn btn-outline-primary btn-sm">ปฏิทินงานส่วนกลาง</a>'

if ($raw -notlike "*calendar.php*") {
    $idxLine = $raw.IndexOf("ตั้งค่ากลุ่ม LINE ทีมช่าง")
    if ($idxLine -ge 0) {
        $aStart = $raw.LastIndexOf("<a", $idxLine)
        if ($aStart -ge 0) {
            $raw = $raw.Substring(0, $aStart) + $calLinkHtml + "`n" + $raw.Substring($aStart)
        } else {
            $raw = $raw.Substring(0, $idxLine) + $calLinkHtml + "`n" + $raw.Substring($idxLine)
        }
    } elseif ($raw.IndexOf("</nav>") -ge 0) {
        $navIdx = $raw.IndexOf("</nav>")
        $raw = $raw.Substring(0, $navIdx) + "  " + $calLinkHtml + "`n" + $raw.Substring($navIdx)
    } else {
        $raw = $raw + "`n<div class=""container-fluid py-2 px-4 d-flex justify-content-end"">$calLinkHtml</div>"
    }
    [System.IO.File]::WriteAllText($woFile, $raw, $utf8)
    Write-Host "Added calendar.php link to $woFile" -ForegroundColor Green
} else {
    Write-Host "calendar.php link already exists in $woFile" -ForegroundColor Yellow
}