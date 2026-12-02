Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$woFile = Join-Path $PSScriptRoot "src\public\work_orders.php"
$raw = [System.IO.File]::ReadAllText($woFile, [System.Text.UTF8Encoding]::new($false))

$reqLine = "require_once __DIR__ . '/includes/wo_extra_fields.php';"
$strictStmt = "declare(strict_types=1);"

# ?? require_once ??? declare(strict_types=1); ??????????????????????????????????
$raw = $raw -replace "(?m)^\s*require_once\s+__DIR__\s*\.\s*'/includes/wo_extra_fields\.php'\s*;\s*\r?\n?", ""
$raw = $raw -replace "(?m)^\s*declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;\s*\r?\n?", ""

# ??? declare(strict_types=1); ???????????????????? <?php ??????? require_once
if ($raw -match "(?m)^<\?php\b[^\r\n]*(\r?\n)") {
    $raw = [regex]::Replace(
        $raw,
        "(?m)^<\?php\b[^\r\n]*(\r?\n)",
        [System.Text.RegularExpressions.MatchEvaluator]{ param($m) ($m.Value + $strictStmt + "`n" + $reqLine + "`n") },
        1
    )
}

[System.IO.File]::WriteAllText($woFile, $raw, [System.Text.UTF8Encoding]::new($false))
Write-Host "Fixed top statements order in work_orders.php" -ForegroundColor Green