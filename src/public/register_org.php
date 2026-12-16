<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/tenant_provisioning.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$pendingLine = $_SESSION['pending_line_profile'] ?? $_SESSION['pending_line_bind'] ?? null;
$lineUserId  = trim((string)($pendingLine['line_user_id'] ?? ''));
$lineName    = trim((string)($pendingLine['display_name'] ?? ''));
$linePicture = trim((string)($pendingLine['picture_url'] ?? ''));

$errorMsg = '';
$submittedReq = null;
$alreadyPending = false;

// หากมี LINE User ID แล้ว ให้ตรวจว่ามีคำขอสถานะ pending อยู่ก่อนหรือไม่
if ($lineUserId !== '') {
    try {
        $chk = db()->prepare(
            "SELECT id, trace_id, org_name, business_type, contact_name, contact_phone, status, created_at
             FROM public.tenant_requests
             WHERE line_user_id = :luid AND status = 'pending'
             ORDER BY id DESC LIMIT 1"
        );
        $chk->execute([':luid' => $lineUserId]);
        $pendingRow = $chk->fetch(PDO::FETCH_ASSOC);
        if ($pendingRow) {
            $submittedReq = $pendingRow;
            $alreadyPending = true;
        }
    } catch (Throwable $e) {
        $errorMsg = 'ไม่สามารถตรวจสอบสถานะคำขอได้ในขณะนี้';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$alreadyPending) {
    if ($lineUserId === '') {
        $errorMsg = 'กรุณาเข้าสู่ระบบด้วย LINE ก่อนสมัครเปิดหน่วยงานใหม่';
    } else {
        try {
            $res = cmms_submit_tenant_request([
                'line_user_id'      => $lineUserId,
                'line_display_name' => $lineName,
                'line_picture_url'  => $linePicture,
                'org_name'          => $_POST['org_name'] ?? '',
                'business_type'     => $_POST['business_type'] ?? 'general',
                'contact_name'      => $_POST['contact_name'] ?? '',
                'contact_phone'     => $_POST['contact_phone'] ?? '',
            ]);
            $submittedReq   = $res['request'];
            $alreadyPending = (bool)$res['already_pending'];
        } catch (Throwable $e) {
            $errorMsg = $e->getMessage();
        }
    }
}

$businessTypes = [
    'general'     => 'งานซ่อมบำรุง / บริการทั่วไป',
    'property'    => 'อาคาร / ที่พักอาศัย / คอมเพล็กซ์',
    'factory'     => 'โรงงาน / เครื่องจักร / การผลิต',
    'it_office'   => 'สำนักงาน / ระบบไอทีและอุปกรณ์',
];
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>สมัครเปิดหน่วยงานใหม่ (Sub-data)</title>
  <style>
    body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f4f6f9;color:#1f2937;margin:0;padding:24px}
    .card{max-width:560px;margin:0 auto;background:#fff;border-radius:12px;padding:24px;box-shadow:0 4px 16px rgba(0,0,0,.06)}
    h1{font-size:20px;margin:0 0 8px}
    p.sub{color:#4b5563;font-size:14px;margin:0 0 20px}
    .badge{display:inline-block;background:#eef2ff;color:#3730a3;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600;margin-bottom:14px}
    .field{margin-bottom:14px}
    label{display:block;font-size:14px;font-weight:600;margin-bottom:6px}
    input,select{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #d1d5db;border-radius:8px;font-size:14px}
    .btn{display:inline-block;background:#0f766e;color:#fff;border:0;border-radius:8px;padding:11px 18px;font-size:14px;font-weight:600;cursor:pointer;text-decoration:none}
    .btn-secondary{background:#e5e7eb;color:#111827}
    .alert-err{background:#fef2f2;color:#991b1b;border:1px solid #fecaca;padding:12px;border-radius:8px;margin-bottom:14px;font-size:14px}
    .status-box{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;padding:16px;border-radius:10px}
    .warn-box{background:#fffbeb;border:1px solid #fde68a;color:#92400e;padding:14px;border-radius:10px;margin-bottom:14px;font-size:14px}
    .actions{display:flex;gap:10px;margin-top:16px;flex-wrap:wrap}
  </style>
</head>
<body>
<div class="card">
  <span class="badge">เส้นทางที่ 2: เปิดพื้นที่ใช้งานใหม่ (Sub-data)</span>
  <h1>สมัครเปิดใช้งานระบบแยกของหน่วยงาน</h1>
  <p class="sub">สำหรับผู้ดูแลหรือคีย์แมนที่ต้องการสร้างพื้นที่ข้อมูลแยกของหน่วยงานตัวเอง เมื่ออนุมัติแล้วระบบจะสร้างสาขาหลัก บัญชีแอดมินหน่วย และรายการตั้งต้นให้อัตโนมัติ</p>

  <?php if ($errorMsg !== ''): ?>
    <div class="alert-err"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>

  <?php if ($submittedReq): ?>
    <div class="status-box">
      <strong><?= $alreadyPending ? 'คุณมีคำขอที่อยู่ระหว่างรอตรวจสอบอยู่แล้ว' : 'ส่งคำขอเปิดหน่วยงานเรียบร้อยแล้ว' ?></strong>
      <div style="margin-top:8px;font-size:14px;">
        <div><strong>ชื่อหน่วยงาน:</strong> <?= htmlspecialchars((string)$submittedReq['org_name'], ENT_QUOTES, 'UTF-8') ?></div>
        <div><strong>สถานะปัจจุบัน:</strong> รอการอนุมัติจากผู้ดูแลระบบกลาง (pending)</div>
        <div><strong>เลขอ้างอิง (Trace ID):</strong> <code><?= htmlspecialchars((string)$submittedReq['trace_id'], ENT_QUOTES, 'UTF-8') ?></code></div>
      </div>
    </div>
    <div class="actions">
      <a class="btn btn-secondary" href="/login.php">กลับหน้าเข้าสู่ระบบ</a>
    </div>
  <?php elseif ($lineUserId === ''): ?>
    <div class="warn-box">
      ยังไม่พบข้อมูลบัญชี LINE ในเซสชันปัจจุบัน กรุณาเข้าสู่ระบบด้วย LINE ก่อนเพื่อผูกบัญชีผู้ดูแลหลักของหน่วยงาน
    </div>
    <div class="actions">
      <a class="btn" href="/login.php">ไปหน้าเข้าสู่ระบบผ่าน LINE</a>
    </div>
  <?php else: ?>
    <div class="warn-box">
      <strong>บัญชี LINE ที่จะใช้เป็นแอดมินหน่วย:</strong>
      <?= htmlspecialchars($lineName !== '' ? $lineName : $lineUserId, ENT_QUOTES, 'UTF-8') ?>
    </div>

    <form method="post" action="/register_org.php">
      <div class="field">
        <label for="org_name">ชื่อหน่วยงาน / กิจการ *</label>
        <input id="org_name" name="org_name" type="text" required placeholder="เช่น บจก. ตัวอย่างเซอร์วิส หรือ หอพักสุขใจ" value="<?= htmlspecialchars((string)($_POST['org_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
      </div>

      <div class="field">
        <label for="business_type">ลักษณะงานหลักของหน่วยงาน *</label>
        <select id="business_type" name="business_type">
          <?php $selType = (string)($_POST['business_type'] ?? 'general'); ?>
          <?php foreach ($businessTypes as $val => $label): ?>
            <option value="<?= htmlspecialchars($val, ENT_QUOTES, 'UTF-8') ?>" <?= $selType === $val ? 'selected' : '' ?>>
              <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="field">
        <label for="contact_name">ชื่อผู้ติดต่อ / คีย์แมนหลัก *</label>
        <input id="contact_name" name="contact_name" type="text" required placeholder="ระบุชื่อ-นามสกุลผู้ประสานงาน" value="<?= htmlspecialchars((string)($_POST['contact_name'] ?? $lineName), ENT_QUOTES, 'UTF-8') ?>">
      </div>

      <div class="field">
        <label for="contact_phone">เบอร์โทรศัพท์ติดต่อ *</label>
        <input id="contact_phone" name="contact_phone" type="tel" required placeholder="เช่น 08x-xxx-xxxx" value="<?= htmlspecialchars((string)($_POST['contact_phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
      </div>

      <div class="actions">
        <button type="submit" class="btn">ส่งคำขอเปิดหน่วยงาน</button>
        <a class="btn btn-secondary" href="/login.php">ยกเลิก / สมัครเข้าหน่วยเดิม</a>
      </div>
    </form>
  <?php endif; ?>
</div>
</body>
</html>