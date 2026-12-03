Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$woPath = Join-Path $PSScriptRoot "src\public\work_orders.php"
$utf8 = New-Object System.Text.UTF8Encoding($false)
$raw = [System.IO.File]::ReadAllText($woPath, $utf8)

# ลบแท็ก <a> ที่ชี้ไป calendar.php ของเดิมออกก่อน (กันซ้ำหรือตัวหนังสือเพี้ยน)
$raw = [regex]::Replace($raw, '<a[^>]*href="[^"]*calendar\.php"[^>]*>.*?</a>\s*', '', 'Singleline')

# สร้างปุ่มปฏิทินงานส่วนกลางด้วย Unicode code point โดยตรง (ไม่เพี้ยนแน่นอน)
$btnText = [string]::new([char[]]@(0x0E1B,0x0E0E,0x0E34,0x0E17,0x0E34,0x0E19,0x0E07,0x0E32,0x0E19,0x0E2A,0x0E48,0x0E27,0x0E19,0x0E01,0x0E25,0x0E32,0x0E07))
$calBtn = '<a href="calendar.php" class="btn btn-outline-primary btn-sm me-2">' + $btnText + '</a>'

$lineBtnText = [string]::new([char[]]@(0x0E15,0x0E31,0x0E49,0x0E07,0x0E04,0x0E48,0x0E32,0x0E01,0x0E25,0x0E38,0x0E48,0x0E21,0x0E44,0x0E25,0x0E19,0x0E4C))
$pos = $raw.IndexOf($lineBtnText)
if ($pos -ge 0) {
    $aStart = $raw.LastIndexOf("<a", $pos)
    if ($aStart -ge 0) {
        $raw = $raw.Substring(0, $aStart) + $calBtn + "`n" + $raw.Substring($aStart)
    }
} else {
    $raw = $raw + "`n" + $calBtn
}

[System.IO.File]::WriteAllText($woPath, $raw, $utf8)
Write-Host "Updated calendar.php button cleanly in work_orders.php" -ForegroundColor Green