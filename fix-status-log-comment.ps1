Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$srcDir = Join-Path $PSScriptRoot "src"
if (-not (Test-Path $srcDir)) {
    throw "Missing src directory: $srcDir"
}

$files = Get-ChildItem -Path $srcDir -Recurse -File -Include "*.php","*.sql"
foreach ($f in $files) {
    $raw = [System.IO.File]::ReadAllText($f.FullName, [System.Text.UTF8Encoding]::new($false))
    if ($raw -match "work_order_status_logs" -and $raw -match "\bnote\b") {
        $next = [regex]::Replace($raw, "(?m)(.*work_order_status_logs.*\b)note(\b.*)", '$1comment$2')
        $next = [regex]::Replace($next, "(?<=work_order_status_logs\s*\([^\r\n]*?)\bnote\b", "comment")
        if ($next -ne $raw) {
            [System.IO.File]::WriteAllText($f.FullName, $next, [System.Text.UTF8Encoding]::new($false))
            Write-Host "Updated note -> comment in: $($f.FullName)" -ForegroundColor Green
        }
    }
}