<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/line_notify.php';

require_login();

if (!can('org.manage') && !can('audit.view')) {
    http_response_code(403);
    exit('Forbidden: คุณไม่มีสิทธิ์จัดการกลุ่ม LINE');
}

$user = current_user();
$orgId = (string) $user['organization_id'];
$userId = (string) $user['id'];
$flash = null;
$generatedCode = null;
$generatedMeta = null;

$woTypeLabels = [
    'all'        => 'ทุกประเภทงาน (All)',
    'corrective' => 'ซ่อมแก้ไข / แจ้งซ่อม (Corrective)',
    'preventive' => 'บำรุงรักษาตามรอบ (Preventive)',
    'inspection' => 'ตรวจเช็ก / ประเมินสภาพ (Inspection)',
    'request'    => 'คำร้องทั่วไป / ติดตั้ง (Request)',
];
$domainLabels = [
    'all'       => 'ทุกสายงาน (รับแจ้งเตือนทั้งหมด)',
    'it'        => 'IT & ระบบ POS',
    'facility'  => 'Facility / อาคารสถานที่',
    'machinery' => 'Machinery / เครื่องจักร',
    'fleet'     => 'Fleet / ยานพาหนะ',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'generate_link_code') {
            $branchId = trim((string) ($_POST['branch_id'] ?? ''));
            $serviceDomain = trim((string) ($_POST['service_domain'] ?? 'all'));
            $label = trim((string) ($_POST['label'] ?? ''));

            if (!isset($domainLabels[$serviceDomain])) {
                $serviceDomain = 'all';
            }

            $code = 'LINK-' . strtoupper(bin2hex(random_bytes(3)));
            $redisKey = 'cmms:line_link:' . $code;
            $meta = [
                'organization_id' => $orgId,
                'branch_id'       => $branchId !== '' ? $branchId : null,
                'service_domain'  => $serviceDomain,
                'label'           => $label,
                'user_id'         => $userId,
                'created_at'      => date('c'),
            ];

            $res = redis_command(['SETEX', $redisKey, '900', json_encode($meta, JSON_UNESCAPED_UNICODE)]);
            if (empty($res['ok'])) {
                throw new RuntimeException('ไม่สามารถสร้างรหัสชั่วคราวบน Redis ได้: ' . ($res['message'] ?? ''));
            }

            $generatedCode = $code;
            $generatedMeta = $meta;
            $flash = ['type' => 'success', 'msg' => "สร้างรหัสผูกกลุ่ม {$code} เรียบร้อยแล้ว (ใช้งานได้ภายใน 15 นาที)"];
        } elseif ($action === 'test_push') {
            $channelId = trim((string) ($_POST['channel_id'] ?? ''));
            $st = db()->prepare('SELECT line_target_id, channel_name, service_domain FROM line_channels WHERE id = :id AND organization_id = :org');
            $st->execute(['id' => $channelId, 'org' => $orgId]);
            $chRow = $st->fetch();
            if (!$chRow) {
                throw new RuntimeException('ไม่พบข้อมูลกลุ่ม LINE');
            }

            $domainLabel = $domainLabels[$chRow['service_domain']] ?? $chRow['service_domain'];
            $msg = "🔔 ทดสอบการแจ้งเตือนจาก Enterprise CMMS\nกลุ่ม: {$chRow['channel_name']}\nสายงาน: {$domainLabel}\nเวลา: " . date('d/m/Y H:i:s');
            $traceId = function_exists('cmms_trace_id') ? cmms_trace_id() : ('trc_' . bin2hex(random_bytes(6)));

            if (function_exists('cmms_send_flex_with_log')) {
                $sendRes = cmms_send_flex_with_log($orgId, (string) $chRow['line_target_id'], $msg, [
                    'trace_id'     => $traceId,
                    'event_type'   => 'line_group_test_push',
                    'entity_type'  => 'line_channels',
                    'entity_id'    => $channelId,
                    'target_type'  => 'group',
                    'channel_name' => (string) ($chRow['channel_name'] ?? ''),
                ], '#0d6efd');
            } else {
                $sendRes = line_push_message($orgId, (string) $chRow['line_target_id'], [
                    ['type' => 'text', 'text' => $msg],
                ]);
            }

            if (!$sendRes['ok']) {
                throw new RuntimeException('ส่งไม่สำเร็จ (HTTP ' . $sendRes['http'] . '): ' . ($sendRes['error'] ?: $sendRes['response']));
            }
            $flash = ['type' => 'success', 'msg' => "ส่งข้อความทดสอบไปยังกลุ่ม '{$chRow['channel_name']}' เรียบร้อยแล้ว"];
        } elseif ($action === 'toggle_channel') {
            $channelId = trim((string) ($_POST['channel_id'] ?? ''));
            db()->prepare('UPDATE line_channels SET is_active = NOT is_active, updated_at = NOW() WHERE id = :id AND organization_id = :org')
                ->execute(['id' => $channelId, 'org' => $orgId]);
            $flash = ['type' => 'success', 'msg' => 'อัปเดตสถานะกลุ่ม LINE เรียบร้อยแล้ว'];
        } elseif ($action === 'delete_channel') {
            $channelId = trim((string) ($_POST['channel_id'] ?? ''));
            db()->prepare('DELETE FROM line_channels WHERE id = :id AND organization_id = :org')
                ->execute(['id' => $channelId, 'org' => $orgId]);
            $flash = ['type' => 'success', 'msg' => 'ลบการผูกกลุ่ม LINE เรียบร้อยแล้ว'];
        }
    } catch (Throwable $e) {
        $flash = ['type' => 'danger', 'msg' => $e->getMessage()];
    }
}

$branchesStmt = db()->prepare('SELECT id, code, name FROM branches WHERE organization_id = :org AND deleted_at IS NULL ORDER BY code ASC');
$branchesStmt->execute(['org' => $orgId]);
$branchList = $branchesStmt->fetchAll();

$channelsStmt = db()->prepare(
    'SELECT lc.*, b.code AS branch_code, b.name AS branch_name
     FROM line_channels lc
     LEFT JOIN branches b ON b.id = lc.branch_id
     WHERE lc.organization_id = :org
     ORDER BY lc.created_at DESC'
);
$channelsStmt->execute(['org' => $orgId]);
$channelList = $channelsStmt->fetchAll();
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ผูกกลุ่ม LINE ทีมช่าง | Enterprise CMMS</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-light">
  <?php require __DIR__ . '/includes/nav.php'; ?>

  <main class="container-fluid px-4 pb-5">
    <div class="mb-3">
      <h4 class="fw-bold mb-0"><i class="fa-brands fa-line text-success me-2"></i>ผูกกลุ่ม LINE ทีมช่างและสาขา</h4>
      <div class="small text-muted">สร้างรหัสจับคู่ 15 นาที แล้วนำบอตเข้ากลุ่ม LINE พิมพ์คำสั่ง <code>/link LINK-XXXXXX</code> เพื่อรับแจ้งเตือนงานซ่อมอัตโนมัติ</div>
    </div>

    <?php if ($flash): ?>
      <div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
        <?= h($flash['msg']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <div class="row g-4">
      <div class="col-lg-4">
        <div class="card border-0 shadow-sm">
          <div class="card-header bg-white fw-bold py-3">
            <i class="fa-solid fa-key text-primary me-1"></i> สร้างรหัสผูกกลุ่มใหม่
          </div>
          <div class="card-body">
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action" value="generate_link_code">

              <div class="mb-3">
                <label class="form-label fw-semibold">ขอบเขตสาขาของกลุ่ม *</label>
                <select name="branch_id" class="form-select">
                  <option value="">ทุกสาขา (ส่วนกลาง / ทีมช่างส่วนกลาง)</option>
                  <?php foreach ($branchList as $b): ?>
                    <option value="<?= h($b['id']) ?>"><?= h($b['code']) ?> - <?= h($b['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="mb-3">
                <label class="form-label fw-semibold">สายงานช่างที่รับแจ้งเตือน *</label>
                <select name="service_domain" class="form-select">
                  <?php foreach ($domainLabels as $k => $v): ?>
                    <option value="<?= h($k) ?>"><?= h($v) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="mb-3">
                <label class="form-label fw-semibold">ชื่อเรียกกลุ่มในระบบ (ไม่บังคับ)</label>
                <input type="text" name="label" class="form-control" placeholder="เว้นว่าง = ดึงชื่อกลุ่มจาก LINE อัตโนมัติ">
              </div>

              <button type="submit" class="btn btn-success w-100">
                <i class="fa-solid fa-wand-magic-sparkles me-1"></i> สร้างรหัสผูกกลุ่ม (15 นาที)
              </button>
            </form>

            <?php if ($generatedCode): ?>
              <div class="alert alert-info mt-3 mb-0">
                <div class="small fw-bold mb-1">คัดลอกคำสั่งนี้ไปวางในกลุ่ม LINE:</div>
                <div class="p-2 bg-white border rounded font-monospace fs-5 text-center user-select-all">
                  /link <?= h($generatedCode) ?>
                </div>
                <div class="small text-muted mt-2">
                  * อย่าลืมเชิญ LINE Official Account เข้ากลุ่ม และตั้งค่า Webhook URL เป็น <code>https://&lt;โดเมนของคุณ&gt;/line_webhook.php</code> ใน LINE Developers Console
                </div>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="col-lg-8">
        <div class="card border-0 shadow-sm">
          <div class="card-header bg-white fw-bold py-3">
            กลุ่ม LINE ที่ผูกไว้ทั้งหมด (<?= count($channelList) ?>)
          </div>
          <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th>ชื่อกลุ่ม</th>
                  <th>สาขา</th>
                  <th>สายงานช่าง</th>
                  <th>สถานะ</th>
                  <th class="text-end">จัดการ</th>
                </tr>
              </thead>
              <tbody>
                <?php if (!$channelList): ?>
                  <tr>
                    <td colspan="5" class="text-center text-muted py-4">ยังไม่มีกลุ่ม LINE ที่ผูกไว้ — กดสร้างรหัสด้านซ้ายแล้วพิมพ์ <code>/link</code> ในกลุ่ม LINE ได้เลย</td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($channelList as $ch): ?>
                    <tr>
                      <td>
                        <div class="fw-semibold"><?= h((string) $ch['channel_name']) ?></div>
                        <div class="small text-muted font-monospace"><?= h((string) $ch['line_target_id']) ?></div>
                      </td>
                      <td class="small">
                        <?= !empty($ch['branch_code']) ? h($ch['branch_code'] . ' - ' . $ch['branch_name']) : '<span class="badge bg-info-subtle text-dark">ทุกสาขา (ส่วนกลาง)</span>' ?>
                      </td>
                      <td class="small"><?= h($domainLabels[$ch['service_domain']] ?? $ch['service_domain']) ?></td>
                      <td>
                        <span class="badge bg-<?= $ch['is_active'] ? 'success' : 'secondary' ?>">
                          <?= $ch['is_active'] ? 'เปิดรับแจ้งเตือน' : 'ปิดชั่วคราว' ?>
                        </span>
                      </td>
                      <td class="text-end">
                        <form method="post" class="d-inline">
                          <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                          <input type="hidden" name="action" value="test_push">
                          <input type="hidden" name="channel_id" value="<?= h((string) $ch['id']) ?>">
                          <button type="submit" class="btn btn-sm btn-outline-success" title="ส่งข้อความทดสอบ">
                            <i class="fa-solid fa-paper-plane"></i> ทดสอบ
                          </button>
                        </form>
                        <form method="post" class="d-inline">
                          <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                          <input type="hidden" name="action" value="toggle_channel">
                          <input type="hidden" name="channel_id" value="<?= h((string) $ch['id']) ?>">
                          <button type="submit" class="btn btn-sm btn-outline-secondary">สลับสถานะ</button>
                        </form>
                        <form method="post" class="d-inline" onsubmit="return confirm('ยืนยันลบการผูกกลุ่มนี้?');">
                          <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                          <input type="hidden" name="action" value="delete_channel">
                          <input type="hidden" name="channel_id" value="<?= h((string) $ch['id']) ?>">
                          <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fa-solid fa-trash"></i></button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </main>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>