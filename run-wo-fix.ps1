Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$srcDir = Join-Path $PSScriptRoot "src"
if (-not (Test-Path $srcDir)) {
    throw "Missing src directory: $srcDir"
}

$found = Get-ChildItem -Path $srcDir -Recurse -File -Include "*.php","*.sql" |
    Select-String -Pattern "changed_by_user_id"

if ($found) {
    $targets = $found | Select-Object -ExpandProperty Path -Unique
    foreach ($file in $targets) {
        $text = [System.IO.File]::ReadAllText($file, [System.Text.UTF8Encoding]::new($false))
        $next = $text.Replace("changed_by_user_id", "changed_by")
        if ($next -ne $text) {
            [System.IO.File]::WriteAllText($file, $next, [System.Text.UTF8Encoding]::new($false))
            Write-Host "Updated column name in: $file" -ForegroundColor Green
        }
    }
} else {
    Write-Host "No changed_by_user_id found." -ForegroundColor Yellow
}

$helperPhp = Join-Path $PSScriptRoot "src\public\includes\wo_extra_fields.php"
$helperDir = Split-Path -Parent $helperPhp
if (-not (Test-Path $helperDir)) {
    New-Item -ItemType Directory -Path $helperDir -Force | Out-Null
}

$phpLines = @(
    '<?php',
    'declare(strict_types=1);',
    '',
    'if (strtoupper((string) ($_SERVER[''REQUEST_METHOD''] ?? ''GET'')) === ''POST'') {',
    '    $extraPhone = trim((string) ($_POST[''contact_phone''] ?? ''''));',
    '    $extraAddress = trim((string) ($_POST[''address''] ?? ''''));',
    '    $extraImpact = trim((string) ($_POST[''impact_level''] ?? ''''));',
    '    $extraOccurred = trim((string) ($_POST[''occurred_at''] ?? ''''));',
    '',
    '    $extraLines = [];',
    '    if ($extraPhone !== '''') {',
    '        $extraLines[] = "Contact Phone: " . $extraPhone;',
    '    }',
    '    if ($extraAddress !== '''') {',
    '        $extraLines[] = "Address / Location: " . $extraAddress;',
    '    }',
    '    if ($extraImpact !== '''') {',
    '        $extraLines[] = "Impact Level: " . $extraImpact;',
    '    }',
    '    if ($extraOccurred !== '''') {',
    '        $extraLines[] = "Occurred At: " . str_replace(''T'', '' '', $extraOccurred);',
    '    }',
    '',
    '    if (!empty($extraLines)) {',
    '        $extraBlock = "\n\n[Additional Info]\n" . implode("\n", $extraLines);',
    '        foreach ([''description'', ''detail'', ''details'', ''notes''] as $k) {',
    '            if (isset($_POST[$k]) && is_string($_POST[$k])) {',
    '                if (strpos($_POST[$k], ''[Additional Info]'') === false) {',
    '                    $_POST[$k] = trim($_POST[$k]) . $extraBlock;',
    '                }',
    '            }',
    '        }',
    '        if (!isset($_POST[''description''])) {',
    '            $_POST[''description''] = ltrim($extraBlock);',
    '        }',
    '    }',
    '}'
)

[System.IO.File]::WriteAllText($helperPhp, ($phpLines -join "`n"), [System.Text.UTF8Encoding]::new($false))

$woPath = Join-Path $PSScriptRoot "src\public\work_orders.php"
$woText = [System.IO.File]::ReadAllText($woPath, [System.Text.UTF8Encoding]::new($false))
$reqLine = "require_once __DIR__ . '/includes/wo_extra_fields.php';"

if (-not $woText.Contains($reqLine)) {
    $idx = $woText.IndexOf("<?php")
    if ($idx -ge 0) {
        $lineEnd = $woText.IndexOf("`n", $idx)
        if ($lineEnd -ge 0) {
            $woText = $woText.Insert($lineEnd + 1, $reqLine + "`n")
            [System.IO.File]::WriteAllText($woPath, $woText, [System.Text.UTF8Encoding]::new($false))
            Write-Host "Included wo_extra_fields.php in work_orders.php" -ForegroundColor Green
        }
    }
}