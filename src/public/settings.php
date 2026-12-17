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
  </main>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>