Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$srcRoot = Join-Path $PSScriptRoot "src"
if (-not (Test-Path $srcRoot)) { throw "Not found: $srcRoot" }

$matches = Get-ChildItem -Path $srcRoot -Recurse -File -Include "*.php","*.sql" | Select-String -Pattern "changed_by_user_id"
if ($matches) {
    $files = $matches | Select-Object -ExpandProperty Path -Unique
    foreach ($f in $files) {
        $raw = [System.IO.File]::ReadAllText($f, [System.Text.UTF8Encoding]::new($false))
        $updated = $raw -replace "changed_by_user_id", "changed_by"
        if ($updated -ne $raw) {
            [System.IO.File]::WriteAllText($f, $updated, [System.Text.UTF8Encoding]::new($false))
            Write-Host "Fixed changed_by_user_id in: $f" -ForegroundColor Green
        }
    }
} else {
    Write-Host "No occurrences of changed_by_user_id found under src." -ForegroundColor Yellow
}

$woFile = Join-Path $PSScriptRoot "src\public\work_orders.php"
if (Test-Path $woFile) {
    $woContent = [System.IO.File]::ReadAllText($woFile, [System.Text.UTF8Encoding]::new($false))
    $sMark = "/* WO_EXTRA_POST_MERGE_START */"
    $eMark = "/* WO_EXTRA_POST_MERGE_END */"
    $helperLines = @(
        $sMark,
        "if (strtoupper((string) (\$_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {",
        "    \$extraPhone = trim((string) (\$_POST['contact_phone'] ?? ''));",
        "    \$extraAddress = trim((string) (\$_POST['address'] ?? ''));",
        "    \$extraImpact = trim((string) (\$_POST['impact_level'] ?? ''));",
        "    \$extraOccurred = trim((string) (\$_POST['occurred_at'] ?? ''));",
        "    \$extraLines = [];",
        "    if (\$extraPhone !== '') { \$extraLines[] = 'เบอร์ติดต่อกลับ: ' . \$extraPhone; }",
        "    if (\$extraAddress !== '') { \$extraLines[] = 'ที่อยู่/สถานที่: ' . \$extraAddress; }",
        "    if (\$extraImpact !== '') { \$extraLines[] = 'ผลกระทบ: ' . \$extraImpact; }",
        "    if (\$extraOccurred !== '') { \$extraLines[] = 'เวลาที่เริ่มพบปัญหา: ' . str_replace('T', ' ', \$extraOccurred); }",
        "    if (!empty(\$extraLines)) {",
        "        \$extraBlock = \"\n\n[ข้อมูลเพิ่มเติม]\n\" . implode(\"\n\", \$extraLines);",
        "        foreach (['description', 'detail', 'details', 'notes'] as \$fieldKey) {",
        "            if (isset(\$_POST[\$fieldKey]) && is_string(\$_POST[\$fieldKey])) {",
        "                if (strpos(\$_POST[\$fieldKey], '[ข้อมูลเพิ่มเติม]') === false) {",
        "                    \$_POST[\$fieldKey] = trim(\$_POST[\$fieldKey]) . \$extraBlock;",
        "                }",
        "            }",
        "        }",
        "        if (!isset(\$_POST['description'])) { \$_POST['description'] = ltrim(\$extraBlock); }",
        "    }",
        "}",
        $eMark
    )
    $postHelper = ($helperLines -join "`n")
    $pattern = [regex]::Escape($sMark) + "[\s\S]*?" + [regex]::Escape($eMark)
    if ($woContent -match $pattern) {
        $woContent = [regex]::Replace($woContent, $pattern, [System.Text.RegularExpressions.MatchEvaluator]{ param($m) $postHelper })
    } elseif ($woContent -match "(?m)^<\?php\b") {
        $woContent = [regex]::Replace($woContent, "(?m)^<\?php\b[^\r\n]*(\r?\n)", [System.Text.RegularExpressions.MatchEvaluator]{ param($m) ($m.Value + "`n" + $postHelper + "`n") }, 1)
    }
    [System.IO.File]::WriteAllText($woFile, $woContent, [System.Text.UTF8Encoding]::new($false))
    Write-Host "Updated POST extra fields handler in: $woFile" -ForegroundColor Green
}