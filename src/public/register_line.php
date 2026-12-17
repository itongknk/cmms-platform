<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/line_notify.php';

$pendingLine = $_SESSION['pending_line_profile'] ?? null;
if (!is_array($pendingLine) || empty($pendingLine['line_user_id'])) {
    header('Location: /login.php');
    exit;
}

$lineUserId      = (string) $pendingLine['line_user_id'];
$lineDisplayName = (string) ($pendingLine['display_name'] ?? 'พนักงาน LINE');
$linePictureUrl  = (string) ($pendingLine['picture_url'] ?? '');

$orgId = '';
$orgName = '';
$scopedOrgId = trim((string) ($pendingLine['organization_id'] ?? ''));

if ($scopedOrgId !== '') {
    $scopedStmt = db()->prepare('SELECT id, name FROM organizations WHERE id::text = :oid AND deleted_at IS NULL LIMIT 1');
    $scopedStmt->execute(['oid' => $scopedOrgId]);
    $scopedRow = $scopedStmt->fetch();
    if ($scopedRow) {
        $orgId   = (string) ($scopedRow['id'] ?? '');
        $orgName = (string) ($scopedRow['name'] ?? '');
    }
}

if ($orgId === '') {
    $orgStmt = db()->query('SELECT id, name FROM organizations ORDER BY created_at ASC LIMIT 1');
    $orgRow  = $orgStmt ? $orgStmt->fetch() : null;
    $orgId   = (string) ($orgRow['id'] ?? '');
    $orgName = (string) ($orgRow['name'] ?? 'Main Enterprise Organization');
}

if ($orgId === '') {
    http_response_code(500);
    exit('???????????????????????????');
}

function get_table_columns(PDO $pdo, string $table): array
{
    $stmt = $pdo->prepare(
        "SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = :t"
    );
    $stmt->execute(['t' => $table]);
    return array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
}

function complete_line_session_login(PDO $pdo, string $userId, string $fallbackName, string $lineUserId): void
{
    $stmt = $pdo->prepare(
        'SELECT u.*, e.full_name, e.position_title, o.name AS organization_name
         FROM users u
         LEFT JOIN employees e ON e.id = u.employee_id
         LEFT JOIN organizations o ON o.id = u.organization_id
         WHERE u.id = :id AND u.deleted_at IS NULL
         LIMIT 1'
    );
    $stmt->execute(['id' => $userId]);
    $user = $stmt->fetch();
    if (!$user) {
        throw new RuntimeException('ไม่พบข้อมูลบัญชีผู้ใช้หลังบันทึก');
    }

    $roleStmt = $pdo->prepare(
        'SELECT r.code, r.name
         FROM user_roles ur
         JOIN roles r ON r.id = ur.role_id
         WHERE ur.user_id = :uid'
    );
    $roleStmt->execute(['uid' => $user['id']]);
    $roleRows = $roleStmt->fetchAll();

    $uCols = get_table_columns($pdo, 'users');
    if (isset($uCols['last_login_at'])) {
        $pdo->prepare('UPDATE users SET last_login_at = NOW(), updated_at = NOW() WHERE id = :id')
            ->execute(['id' => $user['id']]);
    }

    session_regenerate_id(true);
    $_SESSION['cmms_user'] = [
        'id'                => $user['id'],
        'organization_id'   => $user['organization_id'],
        'username'          => $user['username'],
        'full_name'         => ($user['full_name'] ?? '') ?: $fallbackName,
        'position_title'    => ($user['position_title'] ?? '') ?: 'พนักงานแจ้งซ่อม',
        'organization_name' => ($user['organization_name'] ?? '') ?: 'Enterprise Organization',
        'role_codes'        => array_column($roleRows, 'code'),
        'roles_label'       => $roleRows ? implode(', ', array_column($roleRows, 'name')) : 'Requester',
        'permissions'       => [],
        'has_all_branches'  => false,
        'branch_ids'        => [],
    ];

    $acl = refresh_user_acl((string) $user['id']);
    $_SESSION['cmms_user']['permissions']      = $acl['permissions'];
    $_SESSION['cmms_user']['has_all_branches'] = $acl['has_all_branches'];
    $_SESSION['cmms_user']['branch_ids']       = $acl['branch_ids'];

    write_audit(
        (string) $user['organization_id'],
        null,
        (string) $user['id'],
        'auth.login_line',
        'users',
        (string) $user['id'],
        [],
        ['line_user_id' => $lineUserId]
    );
}

// ตรวจสอบเผื่อว่าบัญชี LINE นี้ถูกผูกไว้แล้ว
$checkExisting = db()->prepare(
    'SELECT id FROM users WHERE organization_id = :org AND line_user_id = :lid AND deleted_at IS NULL LIMIT 1'
);
$checkExisting->execute(['org' => $orgId, 'lid' => $lineUserId]);
if ($existingUserId = $checkExisting->fetchColumn()) {
    unset($_SESSION['pending_line_profile']);
    /* REGISTER_LINE_ADMIN_NOTIFY_START */
                try {
                    if (function_exists('notify_admins_new_line_registration')) {
                        $branchIdNotify = trim((string)($formData['branch_id'] ?? ''));
                        $branchNameNotify = $branchIdNotify !== '' ? $branchIdNotify : 'ยังไม่ระบุสาขา';
                        if ($branchIdNotify !== '' && isset($pdo) && $pdo instanceof PDO) {
                            $stBr = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(name), ''), NULLIF(TRIM(code), ''), id::text) AS label FROM branches WHERE id = :bid LIMIT 1");
                            $stBr->execute([':bid' => $branchIdNotify]);
                            $bRow = $stBr->fetch(PDO::FETCH_ASSOC);
                            if (!empty($bRow['label'])) {
                                $branchNameNotify = (string)$bRow['label'];
                            }
                        }
                        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
                        $loginUrlNotify = $host !== '' ? ($scheme . '://' . $host . '/org_users.php') : '';
                        notify_admins_new_line_registration(
                            (string)$orgId,
                            $branchIdNotify !== '' ? $branchIdNotify : null,
                            (string)($formData['full_name'] ?? ''),
                            (string)($empCode ?? '-'),
                            (string)$branchNameNotify,
                            $loginUrlNotify
                        );
                    }
                } catch (Throwable $notifyErr) {
                    error_log('register_line admin LINE notify skipped: ' . $notifyErr->getMessage());
                }
    /* REGISTER_LINE_ADMIN_NOTIFY_END */

    complete_line_session_login(db(), (string) $existingUserId, $lineDisplayName, $lineUserId);
    header('Location: /work_orders.php');
    exit;
}

$branchesStmt = db()->prepare(
    'SELECT id, code, name FROM branches WHERE organization_id = :org AND deleted_at IS NULL ORDER BY code ASC'
);
$branchesStmt->execute(['org' => $orgId]);
$branches = $branchesStmt->fetchAll();

// ดึงแผนก (ถ้ามีตาราง departments)
$departments = [];
$deptCols = get_table_columns(db(), 'departments');
if ($deptCols) {
    $dSql = 'SELECT id, name FROM departments WHERE organization_id = :org';
    if (isset($deptCols['deleted_at'])) {
        $dSql .= ' AND deleted_at IS NULL';
    }
    $dSql .= ' ORDER BY name ASC';
    $dStmt = db()->prepare($dSql);
    $dStmt->execute(['org' => $orgId]);
    $departments = $dStmt->fetchAll();
}

$error = null;
$formData = [
    'full_name'     => $lineDisplayName,
    'employee_code' => '',
    'phone'         => '',
    'branch_id'     => $branches[0]['id'] ?? '',
    'department_id' => $departments[0]['id'] ?? '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $formData['full_name']     = trim((string) ($_POST['full_name'] ?? ''));
    $formData['employee_code'] = trim((string) ($_POST['employee_code'] ?? ''));
    $formData['phone']         = trim((string) ($_POST['phone'] ?? ''));
    $formData['branch_id']     = trim((string) ($_POST['branch_id'] ?? ''));
    $formData['department_id'] = trim((string) ($_POST['department_id'] ?? ''));

    try {
        if ($formData['full_name'] === '') {
            throw new RuntimeException('กรุณากรอกชื่อ-นามสกุล');
        }
        if ($formData['branch_id'] === '') {
            throw new RuntimeException('กรุณาเลือกสาขาที่ประจำอยู่');
        }

        $bCheck = db()->prepare(
            'SELECT id FROM branches WHERE id = :bid AND organization_id = :org AND deleted_at IS NULL LIMIT 1'
        );
        $bCheck->execute(['bid' => $formData['branch_id'], 'org' => $orgId]);
        if (!$bCheck->fetchColumn()) {
            throw new RuntimeException('สาขาที่เลือกไม่ถูกต้อง');
        }

        $pdo = db();
        $pdo->beginTransaction();

        // 1. สร้างข้อมูลในตาราง employees
        $empCode = $formData['employee_code'] !== ''
            ? $formData['employee_code']
            : ('LINE-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(2))));

        // ป้องกัน employee_code ซ้ำในองค์กร
        $dupEmp = $pdo->prepare('SELECT 1 FROM employees WHERE organization_id = :org AND employee_code = :code LIMIT 1');
        $dupEmp->execute(['org' => $orgId, 'code' => $empCode]);
        if ($dupEmp->fetchColumn()) {
            if ($formData['employee_code'] !== '') {
                throw new RuntimeException("รหัสพนักงาน {$empCode} มีอยู่ในระบบแล้ว");
            }
            $empCode .= '-' . random_int(10, 99);
        }

        $deptId = $formData['department_id'] !== '' ? $formData['department_id'] : null;
        $phoneVal = $formData['phone'] !== '' ? $formData['phone'] : null;

        $insEmp = $pdo->prepare(
            'INSERT INTO employees (
                organization_id, branch_id, department_id, employee_code, full_name, phone, position_title, is_active
             ) VALUES (
                :org_id, :branch_id, :dept_id, :emp_code, :full_name, :phone, :pos, TRUE
             ) RETURNING id'
        );
        $insEmp->execute([
            'org_id'    => $orgId,
            'branch_id' => $formData['branch_id'],
            'dept_id'   => $deptId,
            'emp_code'  => $empCode,
            'full_name' => $formData['full_name'],
            'phone'     => $phoneVal,
            'pos'       => 'พนักงานแจ้งซ่อม',
        ]);
        $employeeId = (string) $insEmp->fetchColumn();

        // 2. สร้างบัญชีในตาราง users แบบตรวจคอลัมน์จริงในฐานข้อมูล
        $uCols = get_table_columns($pdo, 'users');
        $baseUser = 'line_' . preg_replace('/[^a-zA-Z0-9_]/', '', substr($lineUserId, -10));
        if (strlen($baseUser) < 6) {
            $baseUser = 'line_' . bin2hex(random_bytes(4));
        }
        $username = $baseUser;
        $uStmt = $pdo->prepare('SELECT 1 FROM users WHERE username = :u LIMIT 1');
        $uStmt->execute(['u' => $username]);
        if ($uStmt->fetchColumn()) {
            $username = $baseUser . '_' . random_int(10, 99);
        }

        $insertFields = [
            'organization_id' => $orgId,
            'employee_id'     => $employeeId,
            'username'        => $username,
            'password_hash'   => password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT),
            'line_user_id'    => $lineUserId,
        ];
        if (isset($uCols['status'])) {
            $insertFields['status'] = 'active';
        }
        if (isset($uCols['is_active'])) {
            $insertFields['is_active'] = true;
        }
        if (isset($uCols['line_display_name'])) {
            $insertFields['line_display_name'] = $lineDisplayName;
        }
        if (isset($uCols['line_picture_url']) && $linePictureUrl !== '') {
            $insertFields['line_picture_url'] = $linePictureUrl;
        }

        $colNames = array_keys($insertFields);
        $placeholders = array_map(static fn(string $c): string => ':' . $c, $colNames);

        $insUserSql = sprintf(
            'INSERT INTO users (%s) VALUES (%s) RETURNING id',
            implode(', ', $colNames),
            implode(', ', $placeholders)
        );
        $insUser = $pdo->prepare($insUserSql);
        $insUser->execute($insertFields);
        $newUserId = (string) $insUser->fetchColumn();

        // 3. ผูก Role เริ่มต้นเป็น requester
        $roleStmt = $pdo->prepare(
            "SELECT id FROM roles WHERE organization_id = :org AND LOWER(code) = 'requester' LIMIT 1"
        );
        $roleStmt->execute(['org' => $orgId]);
        $requesterRoleId = $roleStmt->fetchColumn();
        if ($requesterRoleId) {
            $pdo->prepare(
                'INSERT INTO user_roles (user_id, role_id) VALUES (:uid, :rid) ON CONFLICT DO NOTHING'
            )->execute([
                'uid' => $newUserId,
                'rid' => (string) $requesterRoleId,
            ]);
        }

        // 4. กำหนดขอบเขตสาขา (user_branch_scopes)
            $scopeCols = get_table_columns($pdo, 'user_branch_scopes');
            if ($scopeCols) {
                $hasOrgCol = isset($scopeCols['organization_id']);
                $hasScopeTypeCol = isset($scopeCols['scope_type']);
                if ($hasOrgCol && $hasScopeTypeCol) {
                    $pdo->prepare(
                        "INSERT INTO user_branch_scopes (organization_id, user_id, branch_id, scope_type)
                         VALUES (:oid, :uid, :bid, 'branch') ON CONFLICT DO NOTHING"
                    )->execute([
                        'oid' => $orgId,
                        'uid' => $newUserId,
                        'bid' => $formData['branch_id'],
                    ]);
                } elseif ($hasOrgCol) {
                    $pdo->prepare(
                        "INSERT INTO user_branch_scopes (organization_id, user_id, branch_id)
                         VALUES (:oid, :uid, :bid) ON CONFLICT DO NOTHING"
                    )->execute([
                        'oid' => $orgId,
                        'uid' => $newUserId,
                        'bid' => $formData['branch_id'],
                    ]);
                } elseif ($hasScopeTypeCol) {
                    $pdo->prepare(
                        "INSERT INTO user_branch_scopes (user_id, branch_id, scope_type)
                         VALUES (:uid, :bid, 'branch') ON CONFLICT DO NOTHING"
                    )->execute([
                        'uid' => $newUserId,
                        'bid' => $formData['branch_id'],
                    ]);
                } else {
                    $pdo->prepare(
                        "INSERT INTO user_branch_scopes (user_id, branch_id)
                         VALUES (:uid, :bid) ON CONFLICT DO NOTHING"
                    )->execute([
                        'uid' => $newUserId,
                        'bid' => $formData['branch_id'],
                    ]);
                }
            }

            $pdo->commit();

            /* REGISTER_LINE_NEW_USER_NOTIFY_START */
            try {
                if (function_exists('notify_admins_new_line_registration')) {
                    $branchIdNewNotify = trim((string)($formData['branch_id'] ?? ''));
                    $branchNameNewNotify = $branchIdNewNotify !== '' ? $branchIdNewNotify : 'ยังไม่ระบุสาขา';
                    if ($branchIdNewNotify !== '' && isset($pdo) && $pdo instanceof PDO) {
                        $stBrNew = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(name), ''), NULLIF(TRIM(code), ''), id::text) AS label FROM branches WHERE id = :bid LIMIT 1");
                        $stBrNew->execute([':bid' => $branchIdNewNotify]);
                        $bRowNew = $stBrNew->fetch(PDO::FETCH_ASSOC);
                        if (!empty($bRowNew['label'])) {
                            $branchNameNewNotify = (string)$bRowNew['label'];
                        }
                    }
                    $schemeNew = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $hostNew = (string)($_SERVER['HTTP_HOST'] ?? '');
                    $loginUrlNewNotify = $hostNew !== '' ? ($schemeNew . '://' . $hostNew . '/org_users.php') : '';
                    notify_admins_new_line_registration(
                        (string)$orgId,
                        $branchIdNewNotify !== '' ? $branchIdNewNotify : null,
                        (string)($formData['full_name'] ?? ''),
                        (string)($empCode ?? '-'),
                        (string)$branchNameNewNotify,
                        $loginUrlNewNotify
                    );
                }
            } catch (Throwable $newNotifyErr) {
                error_log('register_line new user LINE notify skipped: ' . $newNotifyErr->getMessage());
            }
            /* REGISTER_LINE_NEW_USER_NOTIFY_END */

        unset($_SESSION['pending_line_profile']);
        write_audit($orgId, $formData['branch_id'], $newUserId, 'user.self_register_line', 'users', $newUserId, [], [
            'full_name'     => $formData['full_name'],
            'employee_code' => $empCode,
            'branch_id'     => $formData['branch_id'],
            'line_user_id'  => $lineUserId,
        ]);

        complete_line_session_login($pdo, $newUserId, $formData['full_name'], $lineUserId);
        header('Location: /work_orders.php');
        exit;
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        $error = $e->getMessage();
    }
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ลงทะเบียนพนักงานผ่าน LINE | Enterprise CMMS</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-light d-flex align-items-center min-vh-100 py-4">
  <div class="container" style="max-width: 500px;">
    <div class="card border-0 shadow-sm rounded-4">
      <div class="card-body p-4">
        <div class="text-center mb-4">
          <?php if ($linePictureUrl !== ''): ?>
            <img src="<?= h($linePictureUrl) ?>" alt="LINE Avatar" class="rounded-circle mb-2 border" width="68" height="68">
          <?php else: ?>
            <div class="rounded-circle bg-success bg-opacity-10 text-success d-inline-flex align-items-center justify-content-center mb-2" style="width: 68px; height: 68px;">
              <i class="fa-brands fa-line fa-2x"></i>
            </div>
          <?php endif; ?>
          <h5 class="fw-bold mb-1">ลงทะเบียนเข้าใช้งานครั้งแรก</h5>
          <div class="small text-muted">องค์กร: <?= h($orgName) ?> • บัญชี LINE: <strong><?= h($lineDisplayName) ?></strong></div>
        </div>

        <?php if ($error): ?>
          <div class="alert alert-danger small"><?= h($error) ?></div>
        <?php endif; ?>

        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">

          <div class="mb-3">
            <label class="form-label fw-semibold">ชื่อ-นามสกุล *</label>
            <input type="text" name="full_name" class="form-control" value="<?= h($formData['full_name']) ?>" required>
          </div>

          <div class="mb-3">
            <label class="form-label fw-semibold">สาขาที่ประจำอยู่ *</label>
            <select name="branch_id" class="form-select" required>
              <?php foreach ($branches as $b): ?>
                <option value="<?= h((string) $b['id']) ?>" <?= $formData['branch_id'] === (string) $b['id'] ? 'selected' : '' ?>>
                  <?= h((string) $b['code']) ?> - <?= h((string) $b['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <?php if ($departments): ?>
            <div class="mb-3">
              <label class="form-label fw-semibold">แผนก / ฝ่าย</label>
              <select name="department_id" class="form-select">
                <option value="">-- ไม่ระบุแผนก --</option>
                <?php foreach ($departments as $d): ?>
                  <option value="<?= h((string) $d['id']) ?>" <?= $formData['department_id'] === (string) $d['id'] ? 'selected' : '' ?>>
                    <?= h((string) $d['name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          <?php endif; ?>

          <div class="row g-2 mb-3">
            <div class="col-sm-6">
              <label class="form-label fw-semibold">รหัสพนักงาน (ถ้ามี)</label>
              <input type="text" name="employee_code" class="form-control" value="<?= h($formData['employee_code']) ?>" placeholder="เว้นว่าง = สร้างอัตโนมัติ">
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-semibold">เบอร์โทรศัพท์ (ถ้ามี)</label>
              <input type="text" name="phone" class="form-control" value="<?= h($formData['phone']) ?>" placeholder="08x-xxx-xxxx">
            </div>
          </div>

          <button type="submit" class="btn btn-success w-100 py-2 fw-semibold">
            <i class="fa-solid fa-user-check me-1"></i> ยืนยันลงทะเบียนและเริ่มใช้งาน
          </button>
        </form>

        <div class="text-center mt-3">
          <a href="/login.php" class="small text-muted text-decoration-none">กลับไปหน้าเข้าสู่ระบบ</a>
        </div>
      </div>
    </div>
  </div>
</body>
</html>