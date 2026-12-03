Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$repoRoot = "H:\cmms-platform"
$publicDir = Join-Path $repoRoot "src\public"
$backupDir = Join-Path $repoRoot (".backups\roles-ux-" + (Get-Date -Format "yyyyMMdd-HHmmss"))
New-Item -ItemType Directory -Path $backupDir -Force | Out-Null

function Save-Utf8($path, $text) {
    [System.IO.File]::WriteAllText($path, $text, (New-Object System.Text.UTF8Encoding($false)))
}

function Backup-File($file) {
    if (Test-Path $file) {
        $rel = $file.Substring($publicDir.Length).TrimStart("\")
        $dest = Join-Path $backupDir $rel
        New-Item -ItemType Directory -Path (Split-Path $dest -Parent) -Force | Out-Null
        Copy-Item $file $dest -Force
    }
}

foreach ($name in @("register_line.php", "line_login_callback.php", "login.php")) {
    $f = Join-Path $publicDir $name
    if (Test-Path $f) {
        Backup-File $f
        $txt = [System.IO.File]::ReadAllText($f, [System.Text.Encoding]::UTF8)
        $txt = $txt -replace "header\('Location:\s*/index\.php'\);", "header('Location: /work_orders.php');"
        Save-Utf8 $f $txt
        Write-Host "Updated redirect: $name" -ForegroundColor Cyan
    }
}

$idxFile = Join-Path $publicDir "index.php"
if (Test-Path $idxFile) {
    Backup-File $idxFile
    $txt = [System.IO.File]::ReadAllText($idxFile, [System.Text.Encoding]::UTF8)
    if ($txt -notmatch '\$roleAudienceMode\s*=') {
        $hdr = "<?php`n`$__u = function_exists('current_user') ? (current_user() ?? []) : (`$_SESSION['cmms_user'] ?? []);`n`$__roles = array_map('strtolower', (array)(`$__u['role_codes'] ?? []));`n`$__perms = (array)(`$__u['permissions'] ?? []);`n`$isAdminOrIt = in_array('org.manage', `$__perms, true) || in_array('identity.manage', `$__perms, true) || in_array('audit.view', `$__perms, true) || count(array_intersect(`$__roles, ['admin','super_admin','system_admin','it_admin'])) > 0;`n`$isExecutive = !`$isAdminOrIt && count(array_intersect(`$__roles, ['executive','director','manager','viewer'])) > 0;`n`$roleAudienceMode = `$isAdminOrIt ? 'it_admin' : (`$isExecutive ? 'executive' : 'requester');`n?>`n"
        $txt = $hdr + $txt
        Save-Utf8 $idxFile $txt
    }
    Write-Host "Updated 3-role view state: index.php" -ForegroundColor Cyan
}

$woFile = Join-Path $publicDir "work_orders.php"
if (Test-Path $woFile) {
    Backup-File $woFile
    $txt = [System.IO.File]::ReadAllText($woFile, [System.Text.Encoding]::UTF8)
    if ($txt -notmatch "wo-mobile-ux-bar") {
        $bar = '<div id="wo-mobile-ux-bar" class="d-md-none d-flex gap-2 mb-3 sticky-top bg-light py-2" style="z-index:20"><button type="button" class="btn btn-outline-primary btn-sm flex-fill fw-semibold" id="btnWoTabCreate" onclick="woSwitchMobileSection(''create'')"><i class="fa-solid fa-plus-circle me-1"></i> แจ้งซ่อมใหม่</button><button type="button" class="btn btn-primary btn-sm flex-fill fw-semibold" id="btnWoTabList" onclick="woSwitchMobileSection(''list'')"><i class="fa-solid fa-list-check me-1"></i> รายการใบแจ้งซ่อม</button></div><script>function woSwitchMobileSection(m){if(window.innerWidth>=768)return;var c=document.querySelector(''[data-wo-section="create"],#createWorkOrderCard,.wo-create-section'');var l=document.querySelector(''[data-wo-section="list"],#workOrderListCard,.wo-list-section'');if(c&&l){c.classList.toggle(''d-none'',m!==''create'');l.classList.toggle(''d-none'',m!==''list'');}var bc=document.getElementById(''btnWoTabCreate'');var bl=document.getElementById(''btnWoTabList'');if(bc&&bl){bc.className=''btn btn-sm flex-fill fw-semibold ''+(m===''create''?''btn-primary'':''btn-outline-primary'');bl.className=''btn btn-sm flex-fill fw-semibold ''+(m===''list''?''btn-primary'':''btn-outline-primary'');}}document.addEventListener(''DOMContentLoaded'',function(){if(window.innerWidth<768)woSwitchMobileSection(''list'');});</script>'
        if ($txt -match "<body[^>]*>") {
            $txt = $txt -replace "(<body[^>]*>)", "`$1`n$bar"
        } else {
            $txt = $bar + "`n" + $txt
        }
        Save-Utf8 $woFile $txt
    }
    Write-Host "Updated mobile UX switcher: work_orders.php" -ForegroundColor Cyan
}

foreach ($pf in @("register_line.php", "line_login_callback.php", "login.php", "index.php", "work_orders.php")) {
    docker exec cmms_app php -l "/var/www/html/public/$pf"
    if ($LASTEXITCODE -ne 0) { throw "Syntax error in $pf" }
}
Write-Host "Done! Backup at: $backupDir" -ForegroundColor Green
