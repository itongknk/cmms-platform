Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$woPath = Join-Path $PSScriptRoot "src\public\work_orders.php"
$utf8 = New-Object System.Text.UTF8Encoding($false)
$raw = [System.IO.File]::ReadAllText($woPath, $utf8)

$startLogic = "// --- USER_MACHINE_REGISTRY_LOGIC_START ---"
$endLogic   = "// --- USER_MACHINE_REGISTRY_LOGIC_END ---"

$logicPhp = @(
        $startLogic,
        '$saveMachineReg = !empty($_POST[''save_machine_to_registry'']);',
        '$manualMachineRaw = trim((string) ($_POST[''manual_machine_info''] ?? ''''));',
        '$manualLocationRaw = trim((string) ($_POST[''manual_location_info''] ?? ''''));',
        'if ($saveMachineReg && $manualMachineRaw !== '''' && isset($pdo) && ($pdo instanceof PDO)) {',
        '    $normCode = strtoupper(preg_replace(''/\s+/'', '''' , preg_replace(''/[^A-Za-z0-9\-_ก-ฮ]+/u'', '''' , $manualMachineRaw)));',
        '    if ($normCode === '''') { $normCode = ''MCH-'' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4)); }',
        '    $normCode = substr($normCode, 0, 60);',
        '    $machineTitle = substr($manualMachineRaw, 0, 180);',
        '    if ($serviceDomain === ''fleet'' && table_exists_wo($pdo, ''vehicles'')) {',
        '        $stV = $pdo->prepare("SELECT id FROM vehicles WHERE organization_id = :org AND UPPER(vehicle_code) = UPPER(:code) AND deleted_at IS NULL LIMIT 1");',
        '        $stV->execute([''org'' => $orgId, ''code'' => $normCode]);',
        '        $foundVid = $stV->fetchColumn();',
        '        if ($foundVid) {',
        '            $vehicleId = (string) $foundVid;',
        '        } else {',
        '            $insV = $pdo->prepare("INSERT INTO vehicles (organization_id, branch_id, vehicle_code, license_plate, province, vehicle_type, brand, model, status) VALUES (:org, :br, :code, :plate, :prov, :vtype, :brand, :model, ''available'') RETURNING id");',
        '            $insV->execute([''org'' => $orgId, ''br'' => $branchId, ''code'' => $normCode, ''plate'' => $machineTitle, ''prov'' => ''General'', ''vtype'' => ''fleet'', ''brand'' => $machineTitle, ''model'' => $machineTitle]);',
        '            $vehicleId = (string) $insV->fetchColumn();',
        '        }',
        '    } elseif (table_exists_wo($pdo, ''assets'')) {',
        '        $stA = $pdo->prepare("SELECT id FROM assets WHERE organization_id = :org AND UPPER(asset_code) = UPPER(:code) AND deleted_at IS NULL LIMIT 1");',
        '        $stA->execute([''org'' => $orgId, ''code'' => $normCode]);',
        '        $foundAid = $stA->fetchColumn();',
        '        if ($foundAid) {',
        '            $assetId = (string) $foundAid;',
        '        } else {',
        '            $stLoc = $pdo->prepare("SELECT id FROM locations WHERE branch_id = :br AND deleted_at IS NULL ORDER BY created_at ASC LIMIT 1");',
        '            $stLoc->execute([''br'' => $branchId]);',
        '            $locId = $stLoc->fetchColumn();',
        '            $catCode = in_array($serviceDomain, [''it'',''facility'',''machinery''], true) ? strtoupper(substr($serviceDomain, 0, 3)) . ''-01'' : ''GEN-01'';',
        '            $stCat = $pdo->prepare("SELECT id FROM asset_categories WHERE organization_id = :org AND code = :ccode AND deleted_at IS NULL LIMIT 1");',
        '            $stCat->execute([''org'' => $orgId, ''ccode'' => $catCode]);',
        '            $catId = $stCat->fetchColumn();',
        '            if (!$catId) {',
        '                $catId = $pdo->query("SELECT id FROM asset_categories WHERE deleted_at IS NULL ORDER BY created_at ASC LIMIT 1")->fetchColumn();',
        '            }',
        '            if ($locId && $catId) {',
        '                $notesText = $manualLocationRaw !== '''' ? ''Location: '' . $manualLocationRaw : ''Created from work order'';',
        '                $insA = $pdo->prepare("INSERT INTO assets (organization_id, branch_id, location_id, category_id, asset_code, name, notes, status) VALUES (:org, :br, :loc, :cat, :code, :name, :notes, ''active'') RETURNING id");',
        '                $insA->execute([''org'' => $orgId, ''br'' => $branchId, ''loc'' => $locId, ''cat'' => $catId, ''code'' => $normCode, ''name'' => $machineTitle, ''notes'' => $notesText]);',
        '                $assetId = (string) $insA->fetchColumn();',
        '            }',
        '        }',
        '    }',
        '}',
        $endLogic
    ) -join "`n"

$b64Logic = [Convert]::ToBase64String($utf8.GetBytes($logicPhp))
$decodedLogic = $utf8.GetString([Convert]::FromBase64String($b64Logic))

$insToken = '$pdo->beginTransaction();'
$iPos = $raw.IndexOf($insToken)
if ($iPos -ge 0) {
    if ($raw.IndexOf($startLogic) -lt 0) {
        $raw = $raw.Substring(0, $iPos) + $decodedLogic + "`n" + $raw.Substring($iPos)
    }
}

$startUi = "<!-- USER_MACHINE_REGISTRY_UI_START -->"
$endUi   = "<!-- USER_MACHINE_REGISTRY_UI_END -->"
$chkLabel = [string]::new([char[]]@(0x0E1A,0x0E31,0x0E19,0x0E17,0x0E36,0x0E01,0x0E40,0x0E04,0x0E23,0x0E37,0x0E48,0x0E2D,0x0E07,0x0E19,0x0E35,0x0E49,0x0E40,0x0E02,0x0E49,0x0E32,0x0E23,0x0E30,0x0E1A,0x0E1A,0x0E14,0x0E49,0x0E27,0x0E22))
$uiHtml = $startUi + '<div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="save_machine_to_registry" value="1" id="saveMachineToRegistry"><label class="form-check-label small fw-semibold" for="saveMachineToRegistry">' + $chkLabel + '</label></div>' + $endUi

$descMarker = 'name="description"' 
$dPos = $raw.IndexOf('name="description"')
if ($dPos -ge 0 -and $raw.IndexOf($startUi) -lt 0) {
    $divStart = $raw.LastIndexOf("<div", $dPos)
    if ($divStart -ge 0) {
        $raw = $raw.Substring(0, $divStart) + $uiHtml + "`n" + $raw.Substring($divStart)
    }
}

[System.IO.File]::WriteAllText($woPath, $raw, $utf8)
Write-Host "Enabled user machine registry in work_orders.php" -ForegroundColor Green