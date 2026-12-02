Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$idxFile = Join-Path $PSScriptRoot "src\public\index.php"
if (-not (Test-Path $idxFile)) {
    $alt = Get-ChildItem -Path (Join-Path $PSScriptRoot "src") -Filter "index.php" -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($alt) { $idxFile = $alt.FullName } else { throw "index.php not found" }
}

$utf8 = [System.Text.UTF8Encoding]::new($false)
$raw = [System.IO.File]::ReadAllText($idxFile, $utf8)
$added = $false

if ($raw -notlike "*work_orders.php*") {
    $woBtn = '<a href="work_orders.php" class="btn btn-outline-light btn-sm ms-1">ใบแจ้งซ่อม</a>'
    $tokIdx = $raw.IndexOf("ตั้งค่าระบบและโทเคน")
    if ($tokIdx -ge 0) {
        $endTag = $raw.IndexOf("</a>", $tokIdx)
        if ($endTag -ge 0) {
            $raw = $raw.Substring(0, $endTag + 4) + "`n" + $woBtn + $raw.Substring($endTag + 4)
            $added = $true
        }
    }
}

if ($raw -notlike "*calendar.php*") {
    $calBtn = '<a href="calendar.php" class="btn btn-outline-info btn-sm ms-1">ปฏิทินงานส่วนกลาง</a>'
    $tokIdx2 = $raw.IndexOf("ตั้งค่าระบบและโทเคน")
    if ($tokIdx2 -ge 0) {
        $endTag2 = $raw.IndexOf("</a>", $tokIdx2)
        if ($endTag2 -ge 0) {
            $raw = $raw.Substring(0, $endTag2 + 4) + "`n" + $calBtn + $raw.Substring($endTag2 + 4)
            $added = $true
        }
    }
}

if ($added) {
    [System.IO.File]::WriteAllText($idxFile, $raw, $utf8)
    Write-Host "Updated navigation links in $idxFile" -ForegroundColor Green
} else {
    Write-Host "Navigation links already exist or anchor not found in $idxFile" -ForegroundColor Yellow
}