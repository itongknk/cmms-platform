<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

require_login();

if (!can('audit.view') && !can('org.manage')) {
    http_response_code(403);
    exit('Forbidden: คุณไม่มีสิทธิ์เข้าถึงหน้าตั้งค่าระบบและโทเคน');
}

$user = current_user();
$orgId = trim((string) ($user['organization_id'] ?? ''));
$isPlatformAdmin = !empty($user['is_platform_admin']) || !empty($_SESSION['is_platform_admin']);
if ($isPlatformAdmin) {
    $reqOrgId = trim((string) ($_POST['target_org_id'] ?? $_GET['org_id'] ?? $_GET['organization_id'] ?? ''));
    if ($reqOrgId !== '' && preg_match('/^[0-9a-fA-F-]{36}$/', $reqOrgId)) {
        try {
            $chkOrg = db()->prepare('SELECT id FROM public.organizations WHERE id::text = :id LIMIT 1');
            $chkOrg->execute([':id' => $reqOrgId]);
            $foundOrg = $chkOrg->fetchColumn();
            if (is_string($foundOrg) && $foundOrg !== '') {
                $orgId = $foundOrg;
            }
        } catch (Throwable $e) {
            error_log('settings.php org lookup error: ' . $e->getMessage());
        }
    }
}
$canEdit = can('org.manage') || can('identity.manage');
$flash = null;

$keys = [
    'line_channel_secret'       => ['label' => 'LINE Messaging API Channel Secret', 'secret' => true,  'env_fallback' => 'LINE_CHANNEL_SECRET'],
    'line_channel_access_token' => ['label' => 'LINE Messaging API Channel Access Token', 'secret' => true,  'env_fallback' => 'LINE_CHANNEL_ACCESS_TOKEN'],
    'line_login_channel_id'     => ['label' => 'LINE Login Channel ID', 'secret' => false, 'env_fallback' => 'LINE_LOGIN_CHANNEL_ID'],
    'line_login_channel_secret' => ['label' => 'LINE Login Channel Secret', 'secret' => true,  'env_fallback' => 'LINE_LOGIN_CHANNEL_SECRET'],
    'line_liff_id'              => ['label' => 'LINE LIFF ID', 'secret' => false, 'env_fallback' => 'LINE_LIFF_ID'],
    'external_api_token'        => ['label' => 'External / Integration Bearer Token', 'secret' => true,  'env_fallback' => 'EXTERNAL_API_TOKEN'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if (!$canEdit) {
        $flash = ['type' => 'danger', 'msg' => 'บัญชีของคุณมีสิทธิ์ดูได้อย่างเดียว ไม่สามารถแก้ไขการตั้งค่าได้'];
    } else {
        try {
            $action = (string) ($_POST['action'] ?? 'save_tokens');

            if ($action === 'generate_api_token') {
                $newToken = 'cmms_' . bin2hex(random_bytes(24));
                set_setting($orgId, 'external_api_token', $newToken, (string) $user['id']);
                write_audit($orgId, null, (string) $user['id'], 'settings.token_regenerated', 'system_settings', null, [], [
                    'setting_key' => 'external_api_token',
                ]);
                $flash = ['type' => 'success', 'msg' => 'สร้าง External Bearer Token ชุดใหม่เรียบร้อยแล้ว (คัดลอกเก็บไว้ทันที): ' . $newToken];
            } else {
                $updatedKeys = [];
                foreach ($keys as $k => $meta) {
                    $inputVal = trim((string) ($_POST[$k] ?? ''));
                    $clearFlag = !empty($_POST['clear_' . $k]);

                    if ($clearFlag) {
                        set_setting($orgId, $k, '', (string) $user['id']);
                        $updatedKeys[] = $k . ' (cleared)';
                    } elseif ($inputVal !== '') {
                        set_setting($orgId, $k, $inputVal, (string) $user['id']);
                        $updatedKeys[] = $k;
                    }
                }

                if (!empty($updatedKeys)) {
                    write_audit($orgId, null, (string) $user['id'], 'settings.updated', 'system_settings', null, [], [
                        'updated_keys' => $updatedKeys,
                    ]);
                    $flash = ['type' => 'success', 'msg' => 'บันทึกการตั้งค่าเรียบร้อยแล้ว (' . implode(', ', $updatedKeys) . ')'];
                } else {
                    $flash = ['type' => 'info', 'msg' => 'ไม่มีการเปลี่ยนแปลงค่าโทเคนหรือการตั้งค่า'];
                }
            }
        } catch (Throwable $e) {
            $flash = ['type' => 'danger', 'msg' => 'บันทึกไม่สำเร็จ: ' . $e->getMessage()];
        }
    }
}

$currentValues = [];
foreach ($keys as $k => $meta) {
    $dbVal = get_setting($orgId, $k, '');
    $envVal = env_val((string) $meta['env_fallback'], '');
    $effective = $dbVal !== '' ? $dbVal : $envVal;
    $source = $dbVal !== '' ? 'Database' : ($envVal !== '' ? '.env' : 'Not Set');

    $currentValues[$k] = [
        'effective' => $effective,
        'source' => $source,
    ];
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ตั้งค่าระบบและโทเคน | Enterprise CMMS</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-light">
  <?php require __DIR__ . '/includes/nav.php'; ?>

  <main class="container-fluid px-4 pb-5">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h4 class="fw-bold mb-0"><i class="fa-solid fa-key me-2 text-primary"></i>ตั้งค่าระบบและโทเคน (Tokens & LINE Config)</h4>
    </div>

    <?php if ($flash): ?>
      <div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
        <?= h($flash['msg']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <div class="row g-4">
      <div class="col-lg-8">
        <div class="card border-0 shadow-sm">
          <div class="card-header bg-white fw-bold py-3">
            <i class="fa-solid fa-sliders me-1 text-primary"></i> กำหนดค่าโทเคนและการเชื่อมต่อ LINE
          </div>
          <div class="card-body">
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action" value="save_tokens">

              <?php foreach ($keys as $k => $meta): ?>
                <?php
                $cur = $currentValues[$k];
                $displayStatus = $meta['secret'] ? mask_secret($cur['effective']) : ($cur['effective'] !== '' ? $cur['effective'] : 'ยังไม่ได้ตั้งค่า');
                ?>
                <div class="mb-4 pb-3 border-bottom">
                  <div class="d-flex justify-content-between align-items-center mb-1">
                    <label for="f_<?= h($k) ?>" class="form-label fw-semibold mb-0"><?= h($meta['label']) ?></label>
                    <span class="badge bg-secondary-subtle text-dark border">แหล่งข้อมูล: <?= h($cur['source']) ?></span>
                  </div>
                  <div class="small text-muted mb-2">สถานะปัจจุบัน: <code><?= h($displayStatus) ?></code></div>

                  <input
                    type="<?= $meta['secret'] ? 'password' : 'text' ?>"
                    id="f_<?= h($k) ?>"
                    name="<?= h($k) ?>"
                    class="form-control"
                    placeholder="<?= $meta['secret'] ? 'กรอกค่าใหม่เฉพาะเมื่อต้องการเปลี่ยนหรือเพิ่ม' : 'กรอกค่า ' . h($meta['label']) ?>"
                    <?= $canEdit ? '' : 'disabled' ?>
                  >

                  <?php if ($canEdit && $cur['effective'] !== ''): ?>
                    <div class="form-check mt-2">
                      <input class="form-check-input" type="checkbox" id="clr_<?= h($k) ?>" name="clear_<?= h($k) ?>" value="1">
                      <label class="form-check-label small text-danger" for="clr_<?= h($k) ?>">
                        ล้างค่า <?= h($meta['label']) ?> ออกจากฐานข้อมูล
                      </label>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>

              <?php if ($canEdit): ?>
                <button type="submit" class="btn btn-primary">
                  <i class="fa-solid fa-floppy-disk me-1"></i> บันทึกการตั้งค่า
                </button>
              <?php endif; ?>
            </form>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="card border-0 shadow-sm">
          <div class="card-header bg-white fw-bold py-3">
            <i class="fa-solid fa-shield-halved me-1 text-success"></i> สร้าง External Bearer Token
          </div>
          <div class="card-body">
            <p class="small text-muted">
              ใช้สำหรับเชื่อมต่อ API หรือระบบอัตโนมัติจากภายนอกเข้ามายังระบบ CMMS โดยระบบจะแสดงโทเคนเต็มเฉพาะตอนสร้างเสร็จครั้งแรกเท่านั้น
            </p>
            <?php if ($canEdit): ?>
              <form method="post" onsubmit="return confirm('ยืนยันการสร้าง External Bearer Token ใหม่? โทเคนเดิมที่ใช้อยู่จะถูกแทนที่');">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="generate_api_token">
                <button type="submit" class="btn btn-outline-success w-100">
                  <i class="fa-solid fa-rotate me-1"></i> สุ่มสร้าง Bearer Token ใหม่
                </button>
              </form>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
<?php
if (file_exists(__DIR__ . '/includes/google_drive_sync.php')) {
    require_once __DIR__ . '/includes/google_drive_sync.php';
}
$driveRoles = (array) ($_SESSION['user_roles'] ?? []);
$driveCanSystem = cmms_drive_authorize(db(), (array) $user, 'config_system', (string) $orgId, null, $driveRoles)['allowed'] ?? false;
$driveScopeInfo = cmms_drive_resolve_branch_scopes(db(), (string) ($user['id'] ?? ''), (string) $orgId, $driveRoles);
$driveCanBranch = ($driveCanSystem || !empty($driveScopeInfo['has_all']) || !empty($driveScopeInfo['branch_ids']));
// [CMMS_DRIVE_FORM_HYDRATE]
$__drivePdo = db();
$__driveBranches = [];
try {
    if (!empty($driveScopeInfo['has_all']) || $driveCanSystem) {
        $bStmt = $__drivePdo->prepare("SELECT id, name FROM branches WHERE organization_id = :oid ORDER BY name ASC");
        $bStmt->execute([':oid' => (string) $orgId]);
        $__driveBranches = $bStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } elseif (!empty($driveScopeInfo['branch_ids']) && is_array($driveScopeInfo['branch_ids'])) {
        $bIds = array_values(array_unique(array_filter(array_map('strval', $driveScopeInfo['branch_ids']))));
        if (!empty($bIds)) {
            $ph = [];
            $params = [':oid' => (string) $orgId];
            foreach ($bIds as $i => $bid) {
                $k = ':b' . $i;
                $ph[] = $k . '::uuid';
                $params[$k] = $bid;
            }
            $bStmt = $__drivePdo->prepare("SELECT id, name FROM branches WHERE organization_id = :oid AND id IN (" . implode(',', $ph) . ") ORDER BY name ASC");
            $bStmt->execute($params);
            $__driveBranches = $bStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
    }
} catch (Throwable $__bErr) {
    $__driveBranches = [];
}

$__selectedDriveBranch = trim((string) ($_POST['target_branch_id'] ?? $_GET['drive_branch_id'] ?? ''));
if ($__selectedDriveBranch === '' && !$driveCanSystem && empty($driveScopeInfo['has_all']) && !empty($__driveBranches)) {
    $__selectedDriveBranch = (string) ($__driveBranches[0]['id'] ?? '');
}

$__curDriveCfg = null;
try {
    if (function_exists('cmms_drive_resolve_target_config')) {
        $__curDriveCfg = cmms_drive_resolve_target_config($__drivePdo, (string) $orgId, $__selectedDriveBranch !== '' ? $__selectedDriveBranch : null);
    }
    if ($__curDriveCfg === null) {
        $cStmt = $__drivePdo->prepare("SELECT * FROM google_drive_configs WHERE organization_id = :oid ORDER BY updated_at DESC NULLS LAST LIMIT 1");
        $cStmt->execute([':oid' => (string) $orgId]);
        $rowCfg = $cStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($rowCfg)) {
            $__curDriveCfg = $rowCfg;
        }
    }
} catch (Throwable $__cErr) {
    $__curDriveCfg = null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'save_google_drive_config') {
    verify_csrf();
    $reqBranch = trim((string) ($_POST['target_branch_id'] ?? ''));
    $saveRes = cmms_drive_save_config(
        db(),
        (array) $user,
        (string) $orgId,
        $reqBranch !== '' ? $reqBranch : null,
        [
            'is_enabled' => !empty($_POST['drive_is_enabled']),
            'auth_mode' => (string) ($_POST['drive_auth_mode'] ?? 'service_account'),
            'root_folder_id' => (string) ($_POST['drive_root_folder_id'] ?? ''),
            'target_folder_id' => (string) ($_POST['drive_target_folder_id'] ?? ''),
            'credential_encrypted' => (string) ($_POST['drive_credential_encrypted'] ?? ''),
        ],
        $driveRoles
    );
    if (!empty($saveRes['ok'])) {
        $flash = ['type' => 'success', 'msg' => 'บันทึกการตั้งค่า Google Drive เรียบร้อยแล้ว'];
    } else {
        $flash = ['type' => 'danger', 'msg' => 'ไม่สามารถบันทึกการตั้งค่า Google Drive ได้ (' . ($saveRes['error'] ?? 'forbidden') . ')'];
    }
}
?>
<?php if ($driveCanSystem || $driveCanBranch): ?>
  <div class="row g-4 mt-1">
    <div class="col-12">
      <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-bold py-3">
          <i class="fa-brands fa-google-drive me-1 text-primary"></i> การเชื่อมต่อ Google Drive
        </div>
        <div class="card-body">
          <form method="post" class="row g-3">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_google_drive_config">
            <?php if ($driveCanSystem): ?>
              <input type="hidden" name="target_org_id" value="<?= h((string) $orgId) ?>">
            <?php endif; ?>
            <?php
              $__curEnabled = !empty($__curDriveCfg['is_enabled']);
              $__curAuthMode = (string) ($__curDriveCfg['auth_mode'] ?? 'service_account');
              $__curRootFolder = (string) ($__curDriveCfg['root_folder_id'] ?? '');
              $__curTargetFolder = (string) ($__curDriveCfg['target_folder_id'] ?? '');
              $__hasSavedCred = !empty($__curDriveCfg['credential_encrypted']);
            ?>
            <div class="col-12">
              <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 small text-muted bg-light border rounded px-3 py-2">
                <div>
                  สถานะคอนฟิกปัจจุบัน:
                  <?php if (is_array($__curDriveCfg)): ?>
                    <span class="badge <?= $__curEnabled ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-secondary-subtle text-secondary border border-secondary-subtle' ?>">
                      <?= $__curEnabled ? 'เปิดใช้งาน (Enabled)' : 'ปิดใช้งาน (Disabled)' ?>
                    </span>
                    <span class="ms-2">โหมด: <strong><?= h($__curAuthMode) ?></strong></span>
                    <?php if ($__hasSavedCred): ?>
                      <span class="ms-2 text-success"><i class="fa-solid fa-key me-1"></i>มีข้อมูลรับรองบันทึกไว้แล้ว</span>
                    <?php endif; ?>
                  <?php else: ?>
                    <span class="badge bg-warning-subtle text-dark border border-warning-subtle">ยังไม่มีคอนฟิกในระบบ (0 rows)</span>
                  <?php endif; ?>
                </div>
                <div>
                  ขอบเขตสิทธิ์:
                  <strong><?= $driveCanSystem ? 'ระดับองค์กร / ผู้ดูแลระบบ' : (!empty($driveScopeInfo['has_all']) ? 'ทุกสาขาในองค์กร' : 'เฉพาะสาขาตามสิทธิ์ (' . count($__driveBranches) . ' สาขา)') ?></strong>
                </div>
              </div>
            </div>
            <div class="col-md-4">
              <div class="form-check form-switch mt-2">
                <input class="form-check-input" type="checkbox" id="drive_is_enabled" name="drive_is_enabled" value="1" <?= $__curEnabled ? 'checked' : '' ?> <?= !$driveCanSystem ? 'disabled' : '' ?>>
                <label class="form-check-label" for="drive_is_enabled">เปิดใช้งาน Google Drive (สิทธิผู้ดูแลระบบ)</label>
              </div>
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold">โหมดการเชื่อมต่อ (ผู้ดูแลระบบ)</label>
              <select name="drive_auth_mode" class="form-select form-select-sm" <?= !$driveCanSystem ? 'disabled' : '' ?>>
                <option value="service_account" <?= $__curAuthMode === 'service_account' ? 'selected' : '' ?>>Service Account</option>
                <option value="oauth" <?= $__curAuthMode === 'oauth' ? 'selected' : '' ?>>OAuth</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold">ขอบเขตสาขาเป้าหมาย (ตามสิทธิ์)</label>
              <select name="target_branch_id" class="form-select form-select-sm" <?= empty($__driveBranches) && !$driveCanSystem ? 'disabled' : '' ?>>
                <?php if ($driveCanSystem || !empty($driveScopeInfo['has_all'])): ?>
                  <option value="" <?= $__selectedDriveBranch === '' ? 'selected' : '' ?>>ทุกสาขา / ค่าเริ่มต้นระดับองค์กร</option>
                <?php endif; ?>
                <?php foreach ($__driveBranches as $__br): ?>
                  <?php $__bid = (string) ($__br['id'] ?? ''); ?>
                  <option value="<?= h($__bid) ?>" <?= $__selectedDriveBranch === $__bid ? 'selected' : '' ?>>
                    <?= h((string) ($__br['name'] ?? $__bid)) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold">รหัสโฟลเดอร์สาขา/หน่วย</label>
              <input type="text" name="drive_target_folder_id" class="form-control form-control-sm" value="<?= h($__curTargetFolder) ?>" placeholder="ระบุโฟลเดอร์สาขาที่ได้รับสิทธิ์">
            </div>
            <?php if ($driveCanSystem): ?>
              <div class="col-md-6">
                <label class="form-label small fw-semibold">รหัสโฟลเดอร์หลักระดับองค์กร</label>
                <input type="text" name="drive_root_folder_id" class="form-control form-control-sm" value="<?= h($__curRootFolder) ?>">
              </div>
              <div class="col-md-12">
                <label class="form-label small fw-semibold">ข้อมูลรับรอง (Credential JSON / Refresh Token / Access Token)</label>
                <input type="password" name="drive_credential_encrypted" class="form-control form-control-sm" autocomplete="off" placeholder="<?= $__hasSavedCred ? 'เว้นว่างไว้หากใช้ข้อมูลรับรองเดิมที่บันทึกแล้ว' : 'วาง JSON หรือ Token สำหรับเชื่อมต่อ Google Drive' ?>">
              </div>
            <?php endif; ?>
            <div class="col-12">
              <button type="submit" class="btn btn-outline-primary btn-sm">บันทึกการตั้งค่า Google Drive</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </div>
<?php endif; ?>
  </main>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>