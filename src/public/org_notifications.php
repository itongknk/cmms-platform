<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/line_notify.php';

require_login();

if (!can('org.manage') && !can('identity.manage')) {
    http_response_code(403);
    exit('Forbidden: ????????????????????????????????????????????????? LINE ????????');
}

$user = current_user();
$sessionOrgId = trim((string) ($user['organization_id'] ?? ''));
$isPlatformAdmin = !empty($user['is_platform_admin']);
$actorId = trim((string) ($user['id'] ?? '')) ?: null;

$pdo = db();

$orgs = [];
if ($isPlatformAdmin) {
    $orgStmt = $pdo->query("SELECT id, code, name FROM organizations ORDER BY name ASC, code ASC");
    $orgs = $orgStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

$requestedOrg = trim((string) ($_POST['target_org_id'] ?? $_GET['org_id'] ?? ''));
$targetOrgId = $sessionOrgId;

if ($isPlatformAdmin && $requestedOrg !== '' && preg_match('/^[0-9a-fA-F-]{36}$/', $requestedOrg)) {
    $chkOrg = $pdo->prepare("SELECT id FROM organizations WHERE id = :id LIMIT 1");
    $chkOrg->execute([':id' => $requestedOrg]);
    $foundOrg = $chkOrg->fetchColumn();
    if (is_string($foundOrg) && $foundOrg !== '') {
        $targetOrgId = $foundOrg;
    }
}

if ($targetOrgId === '') {
    http_response_code(400);
    exit('??????????????????????? (organization_id) ????????????');
}

$orgInfoStmt = $pdo->prepare("SELECT id, code, name FROM organizations WHERE id = :id LIMIT 1");
$orgInfoStmt->execute([':id' => $targetOrgId]);
$currentOrg = $orgInfoStmt->fetch(PDO::FETCH_ASSOC) ?: ['id' => $targetOrgId, 'code' => '', 'name' => $targetOrgId];

$flash = null;
if (!empty($_SESSION['org_notifications_flash']) && is_array($_SESSION['org_notifications_flash'])) {
    $flash = $_SESSION['org_notifications_flash'];
    unset($_SESSION['org_notifications_flash']);
}

function redirect_org_notifications(string $type, string $msg, string $orgId, bool $isPlatformAdmin): never
{
    $_SESSION['org_notifications_flash'] = ['type' => $type, 'msg' => $msg];
    $qs = ($isPlatformAdmin && $orgId !== '') ? ('?org_id=' . urlencode($orgId)) : '';
    header('Location: /org_notifications.php' . $qs, true, 303);
    exit;
}

function cmms_notif_csrf_token(): string
{
    if (empty($_SESSION['cmms_csrf_token']) || !is_string($_SESSION['cmms_csrf_token'])) {
        $_SESSION['cmms_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['cmms_csrf_token'];
}

function cmms_notif_verify_csrf(): bool
{
    $posted = (string) ($_POST['csrf_token'] ?? '');
    $expected = (string) ($_SESSION['cmms_csrf_token'] ?? '');
    return $posted !== '' && $expected !== '' && hash_equals($expected, $posted);
}

$secretKeys = [
    'line_channel_access_token' => 'LINE Channel Access Token',
    'line_channel_secret'       => 'LINE Channel Secret',
    'line_login_channel_id'     => 'LINE Login Channel ID',
    'line_login_channel_secret' => 'LINE Login Channel Secret',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cmms_notif_verify_csrf()) {
        redirect_org_notifications('error', '??????????????????????????? ????????????????????', $targetOrgId, $isPlatformAdmin);
    }

    $action = trim((string) ($_POST['action'] ?? ''));

    if ($action === 'save_tokens') {
        $updatedKeys = [];
        foreach (array_keys($secretKeys) as $key) {
            if (!array_key_exists($key, $_POST)) {
                continue;
            }
            $newVal = trim((string) $_POST[$key]);
            if ($newVal !== '') {
                set_setting($targetOrgId, $key, $newVal, $actorId, null);
                $updatedKeys[] = $key;
            }
        }

        if ($updatedKeys) {
            if (function_exists('audit_log')) {
                audit_log('line_settings.update', 'organization', $targetOrgId, ['updated_keys' => $updatedKeys], $actorId);
            }
            redirect_org_notifications('success', '?????????????????????/????????????? LINE ?????????????????????', $targetOrgId, $isPlatformAdmin);
        }
        redirect_org_notifications('info', '?????????????????????????? (??????????????????????????????????)', $targetOrgId, $isPlatformAdmin);
    }

    if ($action === 'save_channel') {
        $channelId = trim((string) ($_POST['channel_id'] ?? ''));
        $channelName = trim((string) ($_POST['channel_name'] ?? ''));
        $lineTargetId = trim((string) ($_POST['line_target_id'] ?? ''));
        $serviceDomain = strtolower(trim((string) ($_POST['service_domain'] ?? 'all')));
        $channelType = strtolower(trim((string) ($_POST['channel_type'] ?? 'group')));
        $rawBranchId = trim((string) ($_POST['branch_id'] ?? ''));
        $isActive = !empty($_POST['is_active']);

        if ($serviceDomain === '') {
            $serviceDomain = 'all';
        }
        if (!in_array($channelType, ['group', 'room', 'user'], true)) {
            $channelType = 'group';
        }
        if ($channelName === '') {
            $channelName = '?????????????? LINE';
        }

        if ($lineTargetId === '') {
            redirect_org_notifications('error', '????????? LINE Target ID (Group ID / User ID)', $targetOrgId, $isPlatformAdmin);
        }

        $validatedBranchId = null;
        if ($rawBranchId !== '' && preg_match('/^[0-9a-fA-F-]{36}$/', $rawBranchId)) {
            $bStmt = $pdo->prepare("SELECT id FROM branches WHERE id = :bid AND organization_id = :org_id LIMIT 1");
            $bStmt->execute([':bid' => $rawBranchId, ':org_id' => $targetOrgId]);
            $foundBranch = $bStmt->fetchColumn();
            if (is_string($foundBranch) && $foundBranch !== '') {
                $validatedBranchId = $foundBranch;
            }
        }

        try {
            if ($channelId !== '' && preg_match('/^[0-9a-fA-F-]{36}$/', $channelId)) {
                $upd = $pdo->prepare(
                    "UPDATE line_channels
                     SET branch_id = :branch_id,
                         service_domain = :domain,
                         channel_type = :ctype,
                         line_target_id = :target_id,
                         channel_name = :cname,
                         is_active = :active,
                         linked_by = COALESCE(linked_by, :actor_id),
                         updated_at = NOW()
                     WHERE id = :id AND organization_id = :org_id"
                );
                $upd->execute([
                    ':branch_id' => $validatedBranchId,
                    ':domain'    => $serviceDomain,
                    ':ctype'     => $channelType,
                    ':target_id' => $lineTargetId,
                    ':cname'     => $channelName,
                    ':active'    => $isActive ? 't' : 'f',
                    ':actor_id'  => $actorId,
                    ':id'        => $channelId,
                    ':org_id'    => $targetOrgId,
                ]);
            } else {
                $dupStmt = $pdo->prepare(
                    "SELECT id FROM line_channels
                     WHERE organization_id = :org_id AND line_target_id = :target_id AND service_domain = :domain
                     LIMIT 1"
                );
                $dupStmt->execute([
                    ':org_id'    => $targetOrgId,
                    ':target_id' => $lineTargetId,
                    ':domain'    => $serviceDomain,
                ]);
                $existingId = $dupStmt->fetchColumn();

                if (is_string($existingId) && $existingId !== '') {
                    $upd = $pdo->prepare(
                        "UPDATE line_channels
                         SET branch_id = :branch_id,
                             channel_type = :ctype,
                             channel_name = :cname,
                             is_active = :active,
                             linked_by = :actor_id,
                             updated_at = NOW()
                         WHERE id = :id AND organization_id = :org_id"
                    );
                    $upd->execute([
                        ':branch_id' => $validatedBranchId,
                        ':ctype'     => $channelType,
                        ':cname'     => $channelName,
                        ':active'    => $isActive ? 't' : 'f',
                        ':actor_id'  => $actorId,
                        ':id'        => $existingId,
                        ':org_id'    => $targetOrgId,
                    ]);
                } else {
                    $ins = $pdo->prepare(
                        "INSERT INTO line_channels
                         (organization_id, branch_id, service_domain, channel_type, line_target_id, channel_name, is_active, linked_by)
                         VALUES (:org_id, :branch_id, :domain, :ctype, :target_id, :cname, :active, :actor_id)"
                    );
                    $ins->execute([
                        ':org_id'    => $targetOrgId,
                        ':branch_id' => $validatedBranchId,
                        ':domain'    => $serviceDomain,
                        ':ctype'     => $channelType,
                        ':target_id' => $lineTargetId,
                        ':cname'     => $channelName,
                        ':active'    => $isActive ? 't' : 'f',
                        ':actor_id'  => $actorId,
                    ]);
                }
            }
            redirect_org_notifications('success', '??????????????????? LINE ?????????????????????', $targetOrgId, $isPlatformAdmin);
        } catch (Throwable $e) {
            redirect_org_notifications('error', '?????????????????????? LINE ???: ' . $e->getMessage(), $targetOrgId, $isPlatformAdmin);
        }
    }

    if ($action === 'toggle_channel') {
        $channelId = trim((string) ($_POST['channel_id'] ?? ''));
        $nextActive = !empty($_POST['next_active']);
        if ($channelId !== '' && preg_match('/^[0-9a-fA-F-]{36}$/', $channelId)) {
            $upd = $pdo->prepare(
                "UPDATE line_channels
                 SET is_active = :active, updated_at = NOW()
                 WHERE id = :id AND organization_id = :org_id"
            );
            $upd->execute([
                ':active' => $nextActive ? 't' : 'f',
                ':id'     => $channelId,
                ':org_id' => $targetOrgId,
            ]);
            redirect_org_notifications('success', '?????????????????? LINE ?????????????', $targetOrgId, $isPlatformAdmin);
        }
        redirect_org_notifications('error', '????????????????????????????????????', $targetOrgId, $isPlatformAdmin);
    }

    if ($action === 'send_test') {
        $testTarget = trim((string) ($_POST['test_target_id'] ?? ''));
        if ($testTarget === '') {
            redirect_org_notifications('error', '????????????????????????? LINE ????????????????????????????', $targetOrgId, $isPlatformAdmin);
        }

        $orgLabel = trim((string) ($currentOrg['name'] ?? '')) ?: $targetOrgId;
        $msgText = "????????????????? LINE ???????????\n?????: {$orgLabel}\n????: " . date('Y-m-d H:i:s');
        $res = line_push_message($targetOrgId, $testTarget, [
            ['type' => 'text', 'text' => $msgText],
        ]);

        if (!empty($res['ok'])) {
            redirect_org_notifications('success', '????????????????????? (HTTP ' . (int) ($res['http'] ?? 200) . ')', $targetOrgId, $isPlatformAdmin);
        }
        $errDetail = trim((string) ($res['error'] ?? '')) ?: ('HTTP ' . (int) ($res['http'] ?? 0));
        redirect_org_notifications('error', '????????????????????????: ' . $errDetail, $targetOrgId, $isPlatformAdmin);
    }
}

$branchesStmt = $pdo->prepare("SELECT id, name FROM branches WHERE organization_id = :org_id ORDER BY name ASC");
$branchesStmt->execute([':org_id' => $targetOrgId]);
$branches = $branchesStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$channelsStmt = $pdo->prepare(
    "SELECT lc.id, lc.branch_id, lc.service_domain, lc.channel_type, lc.line_target_id, lc.channel_name, lc.is_active, lc.updated_at, b.name AS branch_name
     FROM line_channels lc
     LEFT JOIN branches b ON b.id = lc.branch_id AND b.organization_id = lc.organization_id
     WHERE lc.organization_id = :org_id
     ORDER BY lc.is_active DESC, lc.channel_name ASC"
);
$channelsStmt->execute([':org_id' => $targetOrgId]);
$channels = $channelsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$settingStatus = [];
foreach (array_keys($secretKeys) as $k) {
    $val = trim(get_setting($targetOrgId, $k, ''));
    $settingStatus[$k] = [
        'configured' => ($val !== ''),
        'masked'     => ($val !== '') ? (mb_substr($val, 0, 4) . '????????' . mb_substr($val, -4)) : '?????????????',
    ];
}

$csrf = cmms_notif_csrf_token();
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="utf-8">
  <title>???????????????????????? LINE ? <?= h((string) ($currentOrg['name'] ?? $targetOrgId)) ?></title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; margin: 24px; background: #f8fafc; color: #0f172a; }
    .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 18px; margin-bottom: 18px; }
    .row { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; }
    label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 4px; }
    input, select, button { padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; }
    button { background: #0f172a; color: #fff; cursor: pointer; border: none; }
    button.secondary { background: #475569; }
    table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th, td { border: 1px solid #e2e8f0; padding: 8px 10px; text-align: left; font-size: 13px; }
    th { background: #f1f5f9; }
    .badge-ok { color: #166534; background: #dcfce7; padding: 2px 8px; border-radius: 999px; font-size: 12px; }
    .badge-no { color: #991b1b; background: #fee2e2; padding: 2px 8px; border-radius: 999px; font-size: 12px; }
    .flash { padding: 10px 14px; border-radius: 8px; margin-bottom: 16px; font-weight: 600; }
    .flash-success { background: #dcfce7; color: #166534; }
    .flash-error { background: #fee2e2; color: #991b1b; }
    .flash-info { background: #e0f2fe; color: #075985; }
  </style>
</head>
<body>
  <div class="row" style="justify-content:space-between; margin-bottom:14px;">
    <div>
      <h2 style="margin:0;">???????????????????????? LINE ??????????? (Sub-data)</h2>
      <div style="font-size:13px; color:#475569; margin-top:4px;">
        ?????????????: <strong><?= h((string) ($currentOrg['name'] ?? '')) ?></strong>
        (????: <?= h((string) ($currentOrg['code'] ?? '')) ?> | ID: <code><?= h($targetOrgId) ?></code>)
      </div>
    </div>
    <div>
      <a href="/org_users.php">??????????????????????????</a>
    </div>
  </div>

  <?php if ($isPlatformAdmin && $orgs): ?>
    <div class="card">
      <form method="get" action="/org_notifications.php" class="row">
        <label for="org_id" style="margin:0;">?????????? (Super Admin):</label>
        <select id="org_id" name="org_id">
          <?php foreach ($orgs as $o): ?>
            <?php $oid = (string) ($o['id'] ?? ''); ?>
            <option value="<?= h($oid) ?>" <?= $oid === $targetOrgId ? 'selected' : '' ?>>
              <?= h((string) ($o['name'] ?? '')) ?> (<?= h((string) ($o['code'] ?? '')) ?>)
            </option>
          <?php endforeach; ?>
        </select>
        <button type="submit">?????????????????</button>
      </form>
    </div>
  <?php endif; ?>

  <?php if ($flash): ?>
    <div class="flash flash-<?= h((string) ($flash['type'] ?? 'info')) ?>">
      <?= h((string) ($flash['msg'] ?? '')) ?>
    </div>
  <?php endif; ?>

  <div class="card">
    <h3 style="margin-top:0;">1. ????????????????????? LINE ??????????? (system_settings)</h3>
    <form method="post" action="/org_notifications.php">
      <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
      <input type="hidden" name="target_org_id" value="<?= h($targetOrgId) ?>">
      <input type="hidden" name="action" value="save_tokens">
      <table>
        <thead>
          <tr>
            <th>?????????????</th>
            <th>?????????????</th>
            <th>??????????? (??????????????????????)</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($secretKeys as $k => $label): ?>
            <tr>
              <td><strong><?= h($label) ?></strong><br><code><?= h($k) ?></code></td>
              <td>
                <?php if ($settingStatus[$k]['configured']): ?>
                  <span class="badge-ok">???????????</span> <code><?= h($settingStatus[$k]['masked']) ?></code>
                <?php else: ?>
                  <span class="badge-no">?????????????</span>
                <?php endif; ?>
              </td>
              <td><input type="password" name="<?= h($k) ?>" style="width:100%; max-width:420px;" autocomplete="off" placeholder="???????????????/?????????????????????"></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <div style="margin-top:12px;">
        <button type="submit">?????????????????????????????</button>
      </div>
    </form>
  </div>

  <div class="card">
    <h3 style="margin-top:0;">2. ??????????????????????/????????????????????????? (line_channels)</h3>
    <form method="post" action="/org_notifications.php" class="row">
      <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
      <input type="hidden" name="target_org_id" value="<?= h($targetOrgId) ?>">
      <input type="hidden" name="action" value="save_channel">
      <div>
        <label for="channel_name">???????????/?????</label>
        <input id="channel_name" type="text" name="channel_name" placeholder="???? ????????????? IT" required>
      </div>
      <div>
        <label for="line_target_id">LINE Target ID</label>
        <input id="line_target_id" type="text" name="line_target_id" placeholder="C... ???? U..." required>
      </div>
      <div>
        <label for="channel_type">??????</label>
        <select id="channel_type" name="channel_type">
          <option value="group">group</option>
          <option value="room">room</option>
          <option value="user">user</option>
        </select>
      </div>
      <div>
        <label for="service_domain">?????? (service_domain)</label>
        <input id="service_domain" type="text" name="service_domain" value="all">
      </div>
      <div>
        <label for="branch_id">???? (???????????????)</label>
        <select id="branch_id" name="branch_id">
          <option value="">??????????????</option>
          <?php foreach ($branches as $br): ?>
            <option value="<?= h((string) ($br['id'] ?? '')) ?>"><?= h((string) ($br['name'] ?? '')) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div style="padding-top:18px;">
        <label style="display:inline-flex; gap:6px; align-items:center; margin:0;">
          <input type="checkbox" name="is_active" value="1" checked> ??????????
        </label>
      </div>
      <div style="padding-top:18px;">
        <button type="submit">?????????????</button>
      </div>
    </form>

    <table>
      <thead>
        <tr>
          <th>???????????</th>
          <th>LINE Target ID</th>
          <th>??????</th>
          <th>??????</th>
          <th>????</th>
          <th>?????</th>
          <th>??????</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$channels): ?>
          <tr><td colspan="7">??????????????? LINE ?????????????????</td></tr>
        <?php else: ?>
          <?php foreach ($channels as $ch): ?>
            <?php $active = !empty($ch['is_active']); ?>
            <tr>
              <td><?= h((string) ($ch['channel_name'] ?? '')) ?></td>
              <td><code><?= h((string) ($ch['line_target_id'] ?? '')) ?></code></td>
              <td><?= h((string) ($ch['channel_type'] ?? '')) ?></td>
              <td><?= h((string) ($ch['service_domain'] ?? '')) ?></td>
              <td><?= h((string) ($ch['branch_name'] ?? '??????????????')) ?></td>
              <td>
                <?php if ($active): ?>
                  <span class="badge-ok">??????????</span>
                <?php else: ?>
                  <span class="badge-no">?????????</span>
                <?php endif; ?>
              </td>
              <td>
                <form method="post" action="/org_notifications.php" style="display:inline;">
                  <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                  <input type="hidden" name="target_org_id" value="<?= h($targetOrgId) ?>">
                  <input type="hidden" name="action" value="toggle_channel">
                  <input type="hidden" name="channel_id" value="<?= h((string) ($ch['id'] ?? '')) ?>">
                  <input type="hidden" name="next_active" value="<?= $active ? '0' : '1' ?>">
                  <button type="submit" class="secondary"><?= $active ? '?????????' : '??????????' ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <div class="card">
    <h3 style="margin-top:0;">3. ????????????????????????????</h3>
    <form method="post" action="/org_notifications.php" class="row">
      <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
      <input type="hidden" name="target_org_id" value="<?= h($targetOrgId) ?>">
      <input type="hidden" name="action" value="send_test">
      <div>
        <label for="test_target_id">???????????????????????????? Target ID</label>
        <input id="test_target_id" list="org_line_targets" type="text" name="test_target_id" placeholder="????????????? C.../U..." style="min-width:280px;" required>
        <datalist id="org_line_targets">
          <?php foreach ($channels as $ch): ?>
            <option value="<?= h((string) ($ch['line_target_id'] ?? '')) ?>"><?= h((string) ($ch['channel_name'] ?? '')) ?></option>
          <?php endforeach; ?>
        </datalist>
      </div>
      <div style="padding-top:18px;">
        <button type="submit">??????????????????????????</button>
      </div>
    </form>
  </div>
</body>
</html>