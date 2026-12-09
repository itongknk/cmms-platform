<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/issue_dropdown.php';

require_login();

$pdo = function_exists('db') ? db() : ($GLOBALS['pdo'] ?? null);

if (!can('org.manage') && !can('identity.manage') && !can('audit.view')) {
    http_response_code(403);
    exit('Forbidden: ไม่มีสิทธิ์เข้าถึงหน้าจัดการรายการปัญหา');
}

$user = current_user();
$orgId = (string) ($user['organization_id'] ?? '');
$canEdit = can('org.manage') || can('identity.manage');
$flash = $_SESSION['issue_tpl_flash'] ?? null;
unset($_SESSION['issue_tpl_flash']);

$allowedPriorities = ['low', 'normal', 'high', 'critical'];

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    verify_csrf();

    if (!$canEdit) {
        $_SESSION['issue_tpl_flash'] = ['type' => 'danger', 'msg' => 'บัญชีของคุณมีสิทธิ์ดูได้อย่างเดียว ไม่มีสิทธิ์แก้ไขรายการปัญหา'];
        header('Location: issue_templates.php');
        exit;
    }

    $action = trim((string) ($_POST['action'] ?? ''));

    try {
        if ($action === 'create_template') {
            $categoryId = (int) ($_POST['category_id'] ?? 0);
            $title = trim((string) ($_POST['title'] ?? ''));
            $defaultPriority = strtolower(trim((string) ($_POST['default_priority'] ?? 'normal')));
            $sortOrder = (int) ($_POST['sort_order'] ?? 10);

            if ($categoryId <= 0 || $title === '') {
                throw new RuntimeException('กรุณาเลือกหมวดหมู่และกรอกชื่อรายการปัญหา');
            }
            if (!in_array($defaultPriority, $allowedPriorities, true)) {
                $defaultPriority = 'normal';
            }

            $chkCat = $pdo->prepare('SELECT id FROM issue_categories WHERE id = :id LIMIT 1');
            $chkCat->execute([':id' => $categoryId]);
            if (!$chkCat->fetchColumn()) {
                throw new RuntimeException('ไม่พบหมวดหมู่ปัญหาที่เลือก');
            }

            $stmt = $pdo->prepare('
                INSERT INTO issue_templates (category_id, title, default_priority, sort_order, is_active, created_at, updated_at)
                VALUES (:category_id, :title, :default_priority, :sort_order, TRUE, NOW(), NOW())
                ON CONFLICT (category_id, title) DO UPDATE
                SET default_priority = EXCLUDED.default_priority,
                    sort_order = EXCLUDED.sort_order,
                    is_active = TRUE,
                    updated_at = NOW()
                RETURNING id
            ');
            $stmt->execute([
                ':category_id' => $categoryId,
                ':title' => mb_substr($title, 0, 200),
                ':default_priority' => $defaultPriority,
                ':sort_order' => $sortOrder,
            ]);
            $newId = (int) $stmt->fetchColumn();

            if (function_exists('write_audit')) {
                write_audit($orgId, null, (string) ($user['id'] ?? ''), 'issue_template.upserted', 'issue_templates', (string) $newId, [
                    'category_id' => $categoryId,
                    'title' => $title,
                    'default_priority' => $defaultPriority,
                    'sort_order' => $sortOrder,
                ]);
            }

            $_SESSION['issue_tpl_flash'] = ['type' => 'success', 'msg' => 'บันทึกรายการปัญหาเรียบร้อยแล้ว'];
        } elseif ($action === 'update_template') {
            $id = (int) ($_POST['id'] ?? 0);
            $categoryId = (int) ($_POST['category_id'] ?? 0);
            $title = trim((string) ($_POST['title'] ?? ''));
            $defaultPriority = strtolower(trim((string) ($_POST['default_priority'] ?? 'normal')));
            $sortOrder = (int) ($_POST['sort_order'] ?? 0);
            $isActive = isset($_POST['is_active']) && (string) $_POST['is_active'] === '1';

            if ($id <= 0 || $categoryId <= 0 || $title === '') {
                throw new RuntimeException('ข้อมูลสำหรับแก้ไขรายการปัญหาไม่ครบถ้วน');
            }
            if (!in_array($defaultPriority, $allowedPriorities, true)) {
                $defaultPriority = 'normal';
            }

            $stmt = $pdo->prepare('
                UPDATE issue_templates
                SET category_id = :category_id,
                    title = :title,
                    default_priority = :default_priority,
                    sort_order = :sort_order,
                    is_active = :is_active,
                    updated_at = NOW()
                WHERE id = :id
            ');
            $stmt->execute([
                ':id' => $id,
                ':category_id' => $categoryId,
                ':title' => mb_substr($title, 0, 200),
                ':default_priority' => $defaultPriority,
                ':sort_order' => $sortOrder,
                ':is_active' => $isActive ? 't' : 'f',
            ]);

            if (function_exists('write_audit')) {
                write_audit($orgId, null, (string) ($user['id'] ?? ''), 'issue_template.updated', 'issue_templates', (string) $id, [
                    'category_id' => $categoryId,
                    'title' => $title,
                    'default_priority' => $defaultPriority,
                    'sort_order' => $sortOrder,
                    'is_active' => $isActive,
                ]);
            }

            $_SESSION['issue_tpl_flash'] = ['type' => 'success', 'msg' => 'อัปเดตรายการปัญหาเรียบร้อยแล้ว'];
        } elseif ($action === 'toggle_active') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) {
                throw new RuntimeException('ไม่พบรหัสรายการปัญหา');
            }

            $stmt = $pdo->prepare('
                UPDATE issue_templates
                SET is_active = NOT is_active,
                    updated_at = NOW()
                WHERE id = :id
                RETURNING is_active
            ');
            $stmt->execute([':id' => $id]);
            $updatedActive = $stmt->fetchColumn();
            if ($updatedActive === false) {
                throw new RuntimeException('ไม่พบรายการปัญหาที่ต้องการเปลี่ยนสถานะ');
            }

            if (function_exists('write_audit')) {
                write_audit($orgId, null, (string) ($user['id'] ?? ''), 'issue_template.toggled', 'issue_templates', (string) $id, [
                    'is_active' => (bool) $updatedActive,
                ]);
            }

            $_SESSION['issue_tpl_flash'] = ['type' => 'success', 'msg' => 'เปลี่ยนสถานะเปิด/ปิดรายการปัญหาเรียบร้อยแล้ว'];
        }
    } catch (Throwable $e) {
        $_SESSION['issue_tpl_flash'] = ['type' => 'danger', 'msg' => $e->getMessage()];
    }

    header('Location: issue_templates.php');
    exit;
}

$catStmt = $pdo->query('SELECT id, name, service_domain, sort_order, is_active FROM issue_categories ORDER BY sort_order ASC, id ASC');
$categories = $catStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$tplStmt = $pdo->query('
    SELECT t.id, t.category_id, t.title, t.default_priority, t.sort_order, t.is_active,
           c.name AS category_name, c.service_domain
    FROM issue_templates t
    JOIN issue_categories c ON c.id = t.category_id
    ORDER BY c.sort_order ASC, t.sort_order ASC, t.id ASC
');
$templates = $tplStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>จัดการรายการปัญหา (Issue Dropdown)</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<?php require __DIR__ . '/includes/nav.php'; ?>

<div class="container py-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
      <h1 class="h4 mb-1">จัดการรายการปัญหาใน Dropdown</h1>
      <div class="text-muted small">เพิ่ม แก้ไข และเปิด-ปิดใช้งานรายการปัญหาสำหรับหน้าแจ้งซ่อม โดยไม่กระทบประวัติใบงานเดิม</div>
    </div>
    <a href="settings.php" class="btn btn-outline-secondary btn-sm">กลับหน้าตั้งค่าระบบ</a>
  </div>

  <?php if (is_array($flash) && !empty($flash['msg'])): ?>
    <div class="alert alert-<?= h((string) ($flash['type'] ?? 'info')) ?> alert-dismissible fade show" role="alert">
      <?= h((string) $flash['msg']) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>

  <?php if ($canEdit): ?>
    <div class="card shadow-sm mb-4">
      <div class="card-header bg-white fw-semibold">เพิ่มรายการปัญหาใหม่</div>
      <div class="card-body">
        <form method="post" class="row g-3">
          <?php if (function_exists('csrf_field')) { csrf_field(); } ?>
          <input type="hidden" name="action" value="create_template">

          <div class="col-12 col-md-3">
            <label class="form-label">หมวดหมู่</label>
            <select name="category_id" class="form-select" required>
              <option value="">-- เลือกหมวดหมู่ --</option>
              <?php foreach ($categories as $cat): ?>
                <option value="<?= (int) $cat['id'] ?>">
                  <?= h((string) $cat['name']) ?> (<?= h((string) ($cat['service_domain'] ?? 'all')) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="col-12 col-md-4">
            <label class="form-label">ชื่อรายการปัญหา</label>
            <input type="text" name="title" class="form-control" maxlength="200" required placeholder="เช่น เครื่องสำรองไฟ (UPS) ร้องเตือน">
          </div>

          <div class="col-6 col-md-2">
            <label class="form-label">ความเร่งด่วนเริ่มต้น</label>
            <select name="default_priority" class="form-select">
              <?php foreach ($allowedPriorities as $prio): ?>
                <option value="<?= h($prio) ?>" <?= $prio === 'normal' ? 'selected' : '' ?>><?= h(strtoupper($prio)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="col-6 col-md-1">
            <label class="form-label">ลำดับ</label>
            <input type="number" name="sort_order" class="form-control" value="10">
          </div>

          <div class="col-12 col-md-2 d-flex align-items-end">
            <button type="submit" class="btn btn-primary w-100">เพิ่มรายการ</button>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>

  <div class="card shadow-sm">
    <div class="card-header bg-white fw-semibold">รายการปัญหาทั้งหมด (<?= count($templates) ?> รายการ)</div>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead class="table-light">
          <tr>
            <th style="width:70px;">ID</th>
            <th>หมวดหมู่</th>
            <th>ชื่อรายการปัญหา</th>
            <th style="width:140px;">ความเร่งด่วน</th>
            <th style="width:95px;">ลำดับ</th>
            <th style="width:120px;">สถานะ</th>
            <?php if ($canEdit): ?>
              <th style="width:220px;">จัดการ</th>
            <?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($templates as $tpl): ?>
            <?php $isActive = filter_var($tpl['is_active'], FILTER_VALIDATE_BOOLEAN); ?>
            <tr>
              <td><?= (int) $tpl['id'] ?></td>
              <td><?= h((string) $tpl['category_name']) ?></td>
              <td class="fw-semibold"><?= h((string) $tpl['title']) ?></td>
              <td><span class="badge text-bg-secondary"><?= h(strtoupper((string) $tpl['default_priority'])) ?></span></td>
              <td><?= (int) $tpl['sort_order'] ?></td>
              <td>
                <?php if ($isActive): ?>
                  <span class="badge text-bg-success">เปิดใช้งาน</span>
                <?php else: ?>
                  <span class="badge text-bg-danger">ปิดใช้งาน</span>
                <?php endif; ?>
              </td>
              <?php if ($canEdit): ?>
                <td>
                  <div class="d-flex gap-1 flex-wrap">
                    <button
                      type="button"
                      class="btn btn-sm btn-outline-primary"
                      data-bs-toggle="modal"
                      data-bs-target="#editTplModal"
                      data-id="<?= (int) $tpl['id'] ?>"
                      data-category-id="<?= (int) $tpl['category_id'] ?>"
                      data-title="<?= h((string) $tpl['title']) ?>"
                      data-priority="<?= h((string) $tpl['default_priority']) ?>"
                      data-sort-order="<?= (int) $tpl['sort_order'] ?>"
                      data-active="<?= $isActive ? '1' : '0' ?>"
                    >แก้ไข</button>

                    <form method="post" class="d-inline">
                      <?php if (function_exists('csrf_field')) { csrf_field(); } ?>
                      <input type="hidden" name="action" value="toggle_active">
                      <input type="hidden" name="id" value="<?= (int) $tpl['id'] ?>">
                      <button type="submit" class="btn btn-sm <?= $isActive ? 'btn-outline-warning' : 'btn-outline-success' ?>">
                        <?= $isActive ? 'ปิดใช้งาน' : 'เปิดใช้งาน' ?>
                      </button>
                    </form>
                  </div>
                </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php if ($canEdit): ?>
<div class="modal fade" id="editTplModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?php if (function_exists('csrf_field')) { csrf_field(); } ?>
      <input type="hidden" name="action" value="update_template">
      <input type="hidden" name="id" id="editTplId">

      <div class="modal-header">
        <h5 class="modal-title">แก้ไขรายการปัญหา</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body row g-3">
        <div class="col-12">
          <label class="form-label">หมวดหมู่</label>
          <select name="category_id" id="editTplCategory" class="form-select" required>
            <?php foreach ($categories as $cat): ?>
              <option value="<?= (int) $cat['id'] ?>"><?= h((string) $cat['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-12">
          <label class="form-label">ชื่อรายการปัญหา</label>
          <input type="text" name="title" id="editTplTitle" class="form-control" maxlength="200" required>
        </div>
        <div class="col-6">
          <label class="form-label">ความเร่งด่วนเริ่มต้น</label>
          <select name="default_priority" id="editTplPriority" class="form-select">
            <?php foreach ($allowedPriorities as $prio): ?>
              <option value="<?= h($prio) ?>"><?= h(strtoupper($prio)) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-6">
          <label class="form-label">ลำดับ</label>
          <input type="number" name="sort_order" id="editTplSort" class="form-control">
        </div>
        <div class="col-12">
          <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" role="switch" id="editTplActive" name="is_active" value="1">
            <label class="form-check-label" for="editTplActive">เปิดใช้งานรายการนี้ใน Dropdown</label>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">ยกเลิก</button>
        <button type="submit" class="btn btn-primary">บันทึกการแก้ไข</button>
      </div>
    </form>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
  const modalEl = document.getElementById('editTplModal');
  if (!modalEl) return;
  modalEl.addEventListener('show.bs.modal', function (event) {
    const btn = event.relatedTarget;
    if (!btn) return;
    document.getElementById('editTplId').value = btn.getAttribute('data-id') || '';
    document.getElementById('editTplCategory').value = btn.getAttribute('data-category-id') || '';
    document.getElementById('editTplTitle').value = btn.getAttribute('data-title') || '';
    document.getElementById('editTplPriority').value = btn.getAttribute('data-priority') || 'normal';
    document.getElementById('editTplSort').value = btn.getAttribute('data-sort-order') || '0';
    document.getElementById('editTplActive').checked = btn.getAttribute('data-active') === '1';
  });
})();
</script>
<?php endif; ?>
</body>
</html>