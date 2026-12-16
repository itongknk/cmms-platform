<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/tenant_provisioning.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$sessionUser = $_SESSION['cmms_user'] ?? null;
if (!is_array($sessionUser) || empty($sessionUser['id'])) {
    header('Location: /login.php');
    exit;
}

$actorUserId = (string)$sessionUser['id'];
$actorOrgId  = (string)($sessionUser['organization_id'] ?? '');

$uStmt = db()->prepare("SELECT id, is_platform_admin, status FROM public.users WHERE id = :id LIMIT 1");
$uStmt->execute([':id' => $actorUserId]);
$dbUser = $uStmt->fetch(PDO::FETCH_ASSOC);

$isPlatformAdmin = $dbUser && !empty($dbUser['is_platform_admin']) && (string)$dbUser['status'] === 'active';
if (!$isPlatformAdmin) {
    http_response_code(403);
    echo '<!doctype html><html lang="th"><head><meta charset="utf-8"><title>403 Forbidden</title></head><body style="font-family:sans-serif;padding:24px;"><h2>403 ไม่มีสิทธิ์เข้าถึง</h2><p>หน้านี้สงวนไว้สำหรับผู้ดูแลระบบกลาง (Platform / Super Admin) เท่านั้น</p><p><a href="/work_orders.php">กลับหน้าหลัก</a></p></body></html>';
    exit;
}

$flashSuccess = '';
$flashError   = '';
$approvalSummary = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action    = (string)($_POST['action'] ?? '');
    $requestId = (int)($_POST['request_id'] ?? 0);

    if ($requestId <= 0) {
        $flashError = 'รหัสคำขอไม่ถูกต้อง';
    } elseif ($action === 'approve') {
        try {
            $planCode = trim((string)($_POST['plan_code'] ?? 'starter')) ?: 'starter';
            if (!in_array($planCode, ['starter', 'growth', 'enterprise'], true)) {
                $planCode = 'starter';
            }
            $approvalSummary = cmms_approve_tenant_request($requestId, $actorUserId, $planCode, null, db());
            $flashSuccess = 'อนุมัติคำขอ #' . $requestId . ' และสร้าง Sub-data เรียบร้อยแล้ว (รหัสหน่วย: ' . $approvalSummary['organization']['code'] . ')';
        } catch (Throwable $e) {
            $flashError = 'ไม่สามารถอนุมัติคำขอได้: ' . $e->getMessage();
        }
    } elseif ($action === 'reject') {
        try {
            $reason = trim((string)($_POST['reject_reason'] ?? '')) ?: 'ไม่ผ่านเงื่อนไขการเปิดใช้งาน';
            $db = db();
            $db->beginTransaction();

            $chk = $db->prepare("SELECT id, status, line_user_id, org_name, trace_id FROM public.tenant_requests WHERE id = :id FOR UPDATE");
            $chk->execute([':id' => $requestId]);
            $row = $chk->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                throw new RuntimeException('ไม่พบคำขอ #' . $requestId);
            }
            if ($row['status'] !== 'pending') {
                throw new RuntimeException('คำขอนี้ถูกดำเนินการไปแล้ว (' . $row['status'] . ')');
            }

            $upd = $db->prepare(
                "UPDATE public.tenant_requests
                 SET status = 'rejected',
                     reviewed_at = NOW(),
                     reject_reason = :reason,
                     updated_at = NOW()
                 WHERE id = :id"
            );
            $upd->execute([':reason' => $reason, ':id' => $requestId]);

            cmms_prov_audit($db, $actorOrgId !== '' ? $actorOrgId : null, $actorUserId, 'tenant_request.rejected', 'tenant_requests', (string)$requestId, [], [
                'trace_id'      => $row['trace_id'],
                'reject_reason' => $reason,
            ]);

            $db->commit();
            $flashSuccess = 'ปฏิเสธคำขอ #' . $requestId . ' เรียบร้อยแล้ว';
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            $flashError = 'ไม่สามารถปฏิเสธคำขอได้: ' . $e->getMessage();
        }
    }
}

$statusFilter = (string)($_GET['status'] ?? 'pending');
if (!in_array($statusFilter, ['pending', 'approved', 'rejected', 'all'], true)) {
    $statusFilter = 'pending';
}

$orgStmt = db()->query("SELECT id, code, name, status, plan_code, is_active, onboarding_completed_at, created_at FROM public.organizations WHERE deleted_at IS NULL ORDER BY created_at ASC");
$organizations = $orgStmt ? $orgStmt->fetchAll(PDO::FETCH_ASSOC) : [];

if ($statusFilter === 'all') {
    $listStmt = db()->query("SELECT * FROM public.tenant_requests ORDER BY id DESC LIMIT 100");
    $requests = $listStmt ? $listStmt->fetchAll(PDO::FETCH_ASSOC) : [];
} else {
    $listStmt = db()->prepare("SELECT * FROM public.tenant_requests WHERE status = :st ORDER BY id DESC LIMIT 100");
    $listStmt->execute([':st' => $statusFilter]);
    $requests = $listStmt->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Super Admin — จัดการคำขอเปิดหน่วยงาน (Sub-data)</title>
  <style>
    body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f8fafc;color:#0f172a;margin:0;padding:24px}
    .wrap{max-width:1080px;margin:0 auto}
    .top{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:18px}
    h1{font-size:22px;margin:0}
    .tabs{display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap}
    .tab{padding:7px 14px;border-radius:8px;text-decoration:none;font-size:14px;background:#e2e8f0;color:#1e293b;font-weight:600}
    .tab.active{background:#0f172a;color:#fff}
    .card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;box-shadow:0 2px 8px rgba(15,23,42,.04)}
    table{width:100%;border-collapse:collapse;font-size:14px}
    th,td{padding:10px 8px;border-bottom:1px solid #e2e8f0;text-align:left;vertical-align:top}
    th{background:#f1f5f9;font-weight:700}
    .ok{background:#dcfce7;color:#166534;padding:12px 14px;border-radius:8px;margin-bottom:14px}
    .err{background:#fee2e2;color:#991b1b;padding:12px 14px;border-radius:8px;margin-bottom:14px}
    .btn-ok{background:#15803d;color:#fff;border:0;border-radius:6px;padding:6px 12px;font-weight:600;cursor:pointer}
    .btn-no{background:#dc2626;color:#fff;border:0;border-radius:6px;padding:6px 12px;font-weight:600;cursor:pointer}
    select,input[type=text]{padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;font-size:13px}
    .row-actions{display:flex;flex-direction:column;gap:6px}
    .inline-form{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
  </style>
</head>
<body>
<div class="wrap">
  <div class="top">
    <div>
      <h1>คำขอเปิดหน่วยงานใหม่ (Tenant / Sub-data Requests)</h1>
      <div style="font-size:13px;color:#475569;">โหมดผู้ดูแลระบบกลาง (Platform Admin)</div>
    </div>
    <a href="/work_orders.php" style="text-decoration:none;color:#0f766e;font-weight:600;">← กลับหน้างาน</a>
  </div>

  <?php if ($flashSuccess !== ''): ?>
    <div class="ok"><?= htmlspecialchars($flashSuccess, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>
  <?php if ($flashError !== ''): ?>
    <div class="err"><?= htmlspecialchars($flashError, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>

  <?php if (is_array($approvalSummary)): ?>
    <div class="card" style="margin-bottom:16px;border-color:#86efac;background:#f0fdf4;">
      <strong>รายละเอียด Sub-data ที่สร้างใหม่:</strong>
      <div style="margin-top:8px;font-size:14px;">
        <div><strong>หน่วยงาน:</strong> <?= htmlspecialchars((string)$approvalSummary['organization']['name'], ENT_QUOTES, 'UTF-8') ?> (<code><?= htmlspecialchars((string)$approvalSummary['organization']['code'], ENT_QUOTES, 'UTF-8') ?></code>, แพ็กเกจ: <code><?= htmlspecialchars((string)$approvalSummary['organization']['plan_code'], ENT_QUOTES, 'UTF-8') ?></code>)</div>
        <div><strong>สาขาเริ่มต้น:</strong> <?= htmlspecialchars((string)$approvalSummary['branch']['name'], ENT_QUOTES, 'UTF-8') ?> (รหัส: <code><?= htmlspecialchars((string)$approvalSummary['branch']['code'], ENT_QUOTES, 'UTF-8') ?></code>)</div>
        <div><strong>บัญชีแอดมินหน่วย:</strong> <code><?= htmlspecialchars((string)$approvalSummary['admin_user']['username'], ENT_QUOTES, 'UTF-8') ?></code> (LINE: <code><?= htmlspecialchars((string)$approvalSummary['admin_user']['line_user_id'], ENT_QUOTES, 'UTF-8') ?></code>)</div>
        <div><strong>รายการปัญหาตั้งต้น (Seeded Templates):</strong> <?= (int)$approvalSummary['seeded_templates'] ?> รายการ | <strong>Trace ID:</strong> <code><?= htmlspecialchars((string)$approvalSummary['trace_id'], ENT_QUOTES, 'UTF-8') ?></code></div>
      </div>
    </div>
  <?php endif; ?>

  <div class="tabs">
    <?php foreach (['pending' => 'รออนุมัติ', 'approved' => 'อนุมัติแล้ว', 'rejected' => 'ปฏิเสธแล้ว', 'all' => 'ทั้งหมด'] as $stKey => $stLabel): ?>
      <a class="tab <?= $statusFilter === $stKey ? 'active' : '' ?>" href="/super_admin_requests.php?status=<?= urlencode($stKey) ?>"><?= htmlspecialchars($stLabel, ENT_QUOTES, 'UTF-8') ?></a>
    <?php endforeach; ?>
  </div>

  <div class="card">
    <table>
      <thead>
        <tr>
          <th>#</th>
          <th>หน่วยงาน & ประเภท</th>
          <th>ผู้ติดต่อ & LINE</th>
          <th>สถานะ & Trace ID</th>
          <th>การดำเนินการ</th>
        </tr>
      </thead>
      <tbody>
      <?php if (!$requests): ?>
        <tr><td colspan="5" style="text-align:center;color:#64748b;padding:24px;">ไม่มีคำขอในหมวดนี้</td></tr>
      <?php else: ?>
        <?php foreach ($requests as $r): ?>
          <tr>
            <td><?= (int)$r['id'] ?></td>
            <td>
              <strong><?= htmlspecialchars((string)$r['org_name'], ENT_QUOTES, 'UTF-8') ?></strong><br>
              <span style="font-size:12px;color:#475569;">ประเภท: <code><?= htmlspecialchars((string)$r['business_type'], ENT_QUOTES, 'UTF-8') ?></code></span>
            </td>
            <td>
              <?= htmlspecialchars((string)$r['contact_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars((string)$r['contact_phone'], ENT_QUOTES, 'UTF-8') ?>)<br>
              <span style="font-size:12px;color:#475569;">LINE: <?= htmlspecialchars((string)($r['line_display_name'] ?: '-'), ENT_QUOTES, 'UTF-8') ?> / <code><?= htmlspecialchars((string)$r['line_user_id'], ENT_QUOTES, 'UTF-8') ?></code></span>
            </td>
            <td>
              <strong><?= htmlspecialchars((string)$r['status'], ENT_QUOTES, 'UTF-8') ?></strong><br>
              <code style="font-size:11px;"><?= htmlspecialchars((string)$r['trace_id'], ENT_QUOTES, 'UTF-8') ?></code>
              <?php if (!empty($r['reject_reason'])): ?>
                <div style="font-size:12px;color:#b91c1c;margin-top:4px;">เหตุผล: <?= htmlspecialchars((string)$r['reject_reason'], ENT_QUOTES, 'UTF-8') ?></div>
              <?php endif; ?>
            </td>
            <td>
              <?php if ((string)$r['status'] === 'pending'): ?>
                <div class="row-actions">
                  <form method="post" class="inline-form">
                    <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                    <input type="hidden" name="action" value="approve">
                    <select name="plan_code">
                      <option value="starter">starter</option>
                      <option value="growth">growth</option>
                      <option value="enterprise">enterprise</option>
                    </select>
                    <button type="submit" class="btn-ok">อนุมัติเปิด Sub-data</button>
                  </form>
                  <form method="post" class="inline-form">
                    <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                    <input type="hidden" name="action" value="reject">
                    <input type="text" name="reject_reason" placeholder="เหตุผลที่ปฏิเสธ (ถ้ามี)" style="width:165px;">
                    <button type="submit" class="btn-no">ปฏิเสธ</button>
                  </form>
                </div>
              <?php else: ?>
                <span style="font-size:12px;color:#64748b;">ดำเนินการแล้ว</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  
  <div class="card" style="margin-top:20px;">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px;">
      <div>
        <h2 style="margin:0;font-size:18px;">รายการ Sub-data ในระบบ (Organizations)</h2>
        <div style="font-size:12px;color:#475569;">แยกขอบเขต Super Admin (คุมภาพรวม Sub-data) ออกจาก Admin Sub-data, ช่าง และกลุ่มผู้ใช้ทั่วไป/Sub-data</div>
      </div>
    </div>
    <table>
      <thead>
        <tr>
          <th>รหัส / ชื่อ Sub-data</th>
          <th>แพลน &amp; สถานะ</th>
          <th>Organization UUID</th>
          <th>จัดการผู้ใช้ในหน่วย</th>
        </tr>
      </thead>
      <tbody>
      <?php if (empty($organizations)): ?>
        <tr><td colspan="4" style="text-align:center;color:#64748b;padding:20px;">ยังไม่มีข้อมูล Sub-data</td></tr>
      <?php else: ?>
        <?php foreach ($organizations as $orgItem): ?>
          <tr>
            <td>
              <strong><?= htmlspecialchars((string)($orgItem['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong><br>
              <code><?= htmlspecialchars((string)($orgItem['code'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code>
            </td>
            <td>
              แพลน: <code><?= htmlspecialchars((string)($orgItem['plan_code'] ?? 'starter'), ENT_QUOTES, 'UTF-8') ?></code><br>
              สถานะ: <strong><?= htmlspecialchars((string)($orgItem['status'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong>
              (<?= !empty($orgItem['is_active']) ? 'ใช้งาน' : 'ปิดใช้งาน' ?>)
            </td>
            <td><code style="font-size:11px;"><?= htmlspecialchars((string)($orgItem['id'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code></td>
            <td>
              <a class="tab" href="/org_users.php?organization_id=<?= urlencode((string)($orgItem['id'] ?? '')) ?>">เปิดดู/จัดการผู้ใช้</a>
            </td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
</body>
</html>