<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/daily_summary.php';

require_login();
if (
    !(function_exists('can') && (can('org.manage') || can('audit.view')))
    && empty($_SESSION['is_platform_admin'])
    && empty((is_array($_SESSION['cmms_user'] ?? null) ? $_SESSION['cmms_user']['is_platform_admin'] : false))
) {
    http_response_code(403);
    exit('Forbidden: ?????????????????????????????????????????????');
}

$dsUser = function_exists('current_user') && is_array(current_user())
    ? current_user()
    : (is_array($_SESSION['cmms_user'] ?? null) ? $_SESSION['cmms_user'] : []);
$dsIsPlatformAdmin = !empty($dsUser['is_platform_admin']) || !empty($_SESSION['is_platform_admin']);
$dsActorOrgId = trim((string) ($dsUser['organization_id'] ?? $_SESSION['organization_id'] ?? $_SESSION['org_id'] ?? ''));
$dsReqOrgId = trim((string) ($_POST['target_org_id'] ?? $_GET['org_id'] ?? $_GET['organization_id'] ?? ''));
$dsEffectiveOrgId = ($dsIsPlatformAdmin && $dsReqOrgId !== '' && preg_match('/^[0-9a-fA-F-]{36}$/', $dsReqOrgId))
    ? $dsReqOrgId
    : $dsActorOrgId;

if ($dsEffectiveOrgId === '' && !$dsIsPlatformAdmin) {
    http_response_code(403);
    exit('Forbidden: ???????????????????????????? (Sub-data)');
}

$pdo = dsGetPdo();
$flash = null;
$error = null;
$previewOutput = null;

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host   = $_SERVER['HTTP_HOST'] ?? 'localhost:8080';
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/daily_summary_settings.php'), '/');
$defaultBaseUrl = $scheme . '://' . $host . $scriptDir;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'save_schedule') {
            $id            = (int)($_POST['id'] ?? 0);
            $code          = trim((string)($_POST['code'] ?? ''));
            $name          = trim((string)($_POST['name'] ?? ''));
            $slot          = (string)($_POST['slot'] ?? 'morning');
            $sendTime      = trim((string)($_POST['send_time'] ?? '08:30'));
            if (strlen($sendTime) === 5) {
                $sendTime .= ':00';
            }
            $timezone      = trim((string)($_POST['timezone'] ?? 'Asia/Bangkok')) ?: 'Asia/Bangkok';
            $dayMode       = (string)($_POST['day_mode'] ?? 'all_days');
            $targetChannel = trim((string)($_POST['target_channel'] ?? 'line_group')) ?: 'line_group';
            $targetRef     = trim((string)($_POST['target_ref'] ?? ''));
            $scopeType     = (string)($_POST['scope_type'] ?? 'all');
            $scopeValueRaw = trim((string)($_POST['scope_value'] ?? ''));
            $scopeValue    = ($scopeType === 'all' || $scopeValueRaw === '') ? null : $scopeValueRaw;
            $highlightLimit = max(1, min(30, (int)($_POST['highlight_limit'] ?? 5)));
            $orgId         = $dsEffectiveOrgId;
            $skipIfEmpty   = !empty($_POST['skip_if_empty']);
            $isEnabled     = !empty($_POST['is_enabled']);

            if ($code === '' || $name === '' || $targetRef === '') {
                throw new RuntimeException('กรุณากรอก Code, ชื่อรอบ และ Target Ref ให้ครบถ้วน');
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE public.daily_summary_schedules
                    SET code = :code,
                        name = :name,
                        slot = :slot,
                        send_time = :send_time::time,
                        timezone = :timezone,
                        day_mode = :day_mode,
                        target_channel = :target_channel,
                        target_ref = :target_ref,
                        scope_type = :scope_type,
                        scope_value = :scope_value,
                        highlight_limit = :highlight_limit,
                        skip_if_empty = :skip_if_empty,
                        is_enabled = :is_enabled,
                        updated_at = NOW()
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':id'              => $id,
                    ':code'            => $code,
                    ':name'            => $name,
                    ':slot'            => $slot,
                    ':send_time'       => $sendTime,
                    ':timezone'        => $timezone,
                    ':day_mode'        => $dayMode,
                    ':target_channel'  => $targetChannel,
                    ':target_ref'      => $targetRef,
                    ':scope_type'      => $scopeType,
                    ':scope_value'     => $scopeValue,
                    ':highlight_limit' => $highlightLimit,
                    ':skip_if_empty'   => $skipIfEmpty ? 't' : 'f',
                    ':is_enabled'      => $isEnabled ? 't' : 'f',
                ]);
                $flash = "บันทึกการแก้ไขรอบ '{$name}' เรียบร้อยแล้ว";
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO public.daily_summary_schedules
                        (code, name, slot, send_time, timezone, day_mode, target_channel, target_ref, scope_type, scope_value, highlight_limit, skip_if_empty, is_enabled)
                    VALUES
                        (:code, :name, :slot, :send_time::time, :timezone, :day_mode, :target_channel, :target_ref, :scope_type, :scope_value, :highlight_limit, :skip_if_empty, :is_enabled)
                ");
                $stmt->execute([
                    ':code'            => $code,
                    ':name'            => $name,
                    ':slot'            => $slot,
                    ':send_time'       => $sendTime,
                    ':timezone'        => $timezone,
                    ':day_mode'        => $dayMode,
                    ':target_channel'  => $targetChannel,
                    ':target_ref'      => $targetRef,
                    ':scope_type'      => $scopeType,
                    ':scope_value'     => $scopeValue,
                    ':highlight_limit' => $highlightLimit,
                    ':skip_if_empty'   => $skipIfEmpty ? 't' : 'f',
                    ':is_enabled'      => $isEnabled ? 't' : 'f',
                ]);
                $flash = "เพิ่มรอบสรุป '{$name}' เรียบร้อยแล้ว";
            }
        } elseif ($action === 'toggle_enabled') {
            $id = (int)($_POST['id'] ?? 0);
            $pdo->prepare("
                UPDATE public.daily_summary_schedules
                SET is_enabled = NOT is_enabled, updated_at = NOW()
                WHERE id = :id
            ")->execute([':id' => $id]);
            $flash = 'อัปเดตสถานะเปิด-ปิดรอบ เรียบร้อยแล้ว';
        } elseif ($action === 'preview_or_test') {
            $id   = (int)($_POST['id'] ?? 0);
            $mode = (string)($_POST['test_mode'] ?? 'dry_run'); // dry_run | manual_test
            $stmt = $pdo->prepare('SELECT * FROM public.daily_summary_schedules WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $id]);
            $sched = $stmt->fetch();
            if (!$sched) {
                throw new RuntimeException('ไม่พบรอบที่เลือก');
            }
            if ($mode === 'manual_test') {
                $res = dsRunSchedule($pdo, $sched, 'manual_test', false, $defaultBaseUrl);
                $previewOutput = $res;
                $flash = 'ทดสอบส่ง (manual_test) เสร็จสิ้น - สถานะ: ' . ($res['status'] ?? '-');
            } else {
                $res = dsRunSchedule($pdo, $sched, 'manual_test', true, $defaultBaseUrl);
                $previewOutput = $res;
                $flash = 'สร้างพรีวิวข้อความเรียบร้อย (ยังไม่ส่งออกและไม่บันทึก log)';
            }
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
$schedStmt = $pdo->prepare("SELECT * FROM public.daily_summary_schedules WHERE (:org_id = '' OR organization_id::text = :org_id) ORDER BY send_time ASC, id ASC");
$schedStmt->execute([':org_id' => $dsEffectiveOrgId]);
$schedules = $schedStmt->fetchAll();
$logs = $pdo->query("
    SELECT l.*, s.code AS schedule_code, s.name AS schedule_name
    FROM public.daily_summary_logs l
    LEFT JOIN public.daily_summary_schedules s ON s.id = l.schedule_id
    ORDER BY l.id DESC
    LIMIT 25
")->fetchAll();

$editRow = null;
if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    foreach ($schedules as $s) {
        if ((int)$s['id'] === $editId) {
            $editRow = $s;
            break;
        }
    }
}
if (!function_exists('h')) {
    function h(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
  <div><title>ตั้งค่าออโต้สรุปงานรายวัน</title>
<style>
  body { font-family: system-ui, -apple-system, sans-serif; margin: 16px; background: #f6f7f9; color: #1f2937; }
  .wrap { max-width: 1120px; margin: 0 auto; }
  .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; padding: 16px; margin-bottom: 16px; }
  .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; }
  label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 4px; }
  input, select, textarea { width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 14px; }
  .btn { display: inline-block; padding: 7px 12px; border-radius: 6px; border: 1px solid #2563eb; background: #2563eb; color: #fff; font-size: 13px; cursor: pointer; text-decoration: none; }
  .btn-sec { background: #fff; color: #1f2937; border-color: #cbd5e1; }
  .btn-warn { background: #d97706; border-color: #d97706; color: #fff; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th, td { border-bottom: 1px solid #e5e7eb; padding: 8px; text-align: left; vertical-align: top; }
  .badge { padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; display: inline-block; }
  .on { background: #dcfce7; color: #166534; }
  .off { background: #f3f4f6; color: #4b5563; }
  pre { background: #111827; color: #f9fafb; padding: 12px; border-radius: 8px; overflow-x: auto; font-size: 12px; white-space: pre-wrap; }
  .alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 10px 12px; border-radius: 8px; margin-bottom: 12px; }
  .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 10px 12px; border-radius: 8px; margin-bottom: 12px; }
  .row-actions form { display: inline-block; margin-right: 4px; margin-bottom: 4px; }
</style>
</head></div>
  
</div>
<body>
<div class="wrap">
  <h2>ตั้งค่าออโต้สรุปงานรายวัน (Daily Summary Notification)</h2>
<div style="margin:8px 0 14px;"><a href="/index.php" class="btn btn-sec">กลับหน้าหลัก</a></div>

  <?php if ($flash !== null): ?><div class="alert-ok"><?= h($flash) ?></div><?php endif; ?>
  <?php if ($error !== null): ?><div class="alert-err"><?= h($error) ?></div><?php endif; ?>

  <?php if (is_array($previewOutput)): ?>
  <div class="card">
    <h3>ผลลัพธ์พรีวิว / ทดสอบส่ง</h3>
    <pre><?= h(json_encode($previewOutput, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '') ?></pre>
  </div>
  <?php endif; ?>

  <div class="card">
    <h3><?= $editRow ? 'แก้ไขรอบสรุป #' . (int)$editRow['id'] : 'สร้างรอบสรุปใหม่' ?></h3>
    <form method="post">
      <input type="hidden" name="action" value="save_schedule">
      <input type="hidden" name="id" value="<?= (int)($editRow['id'] ?? 0) ?>">
      <div class="grid">
        <div>
          <label>Code (ไม่ซ้ำกัน)</label>
          <input type="text" name="code" required value="<?= h((string)($editRow['code'] ?? '')) ?>" placeholder="เช่น daily_morning_all">
        </div>
        <div>
          <label>ชื่อรอบสรุป</label>
          <input type="text" name="name" required value="<?= h((string)($editRow['name'] ?? '')) ?>" placeholder="เช่น สรุปงานเช้าภาพรวม">
        </div>
        <div>
          <label>ช่วงเวลา (slot)</label>
          <select name="slot">
            <?php foreach (['morning' => 'เช้า', 'evening' => 'เย็น', 'custom' => 'กำหนดเอง'] as $k => $lbl): ?>
              <option value="<?= $k ?>" <?= (($editRow['slot'] ?? 'morning') === $k) ? 'selected' : '' ?>><?= $lbl ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label>เวลาส่ง (HH:MM)</label>
          <input type="time" name="send_time" required value="<?= h(substr((string)($editRow['send_time'] ?? '08:30:00'), 0, 5)) ?>">
        </div>
        <div>
          <label>เขตเวลา (Timezone)</label>
          <input type="text" name="timezone" value="<?= h((string)($editRow['timezone'] ?? 'Asia/Bangkok')) ?>">
        </div>
        <div>
          <label>โหมดวัน (day_mode)</label>
          <select name="day_mode">
            <option value="all_days" <?= (($editRow['day_mode'] ?? 'all_days') === 'all_days') ? 'selected' : '' ?>>ทุกวัน (all_days)</option>
            <option value="weekdays_only" <?= (($editRow['day_mode'] ?? '') === 'weekdays_only') ? 'selected' : '' ?>>จันทร์-ศุกร์ (weekdays_only)</option>
          </select>
        </div>
        <div>
          <label>ช่องทาง (target_channel)</label>
          <input type="text" name="target_channel" value="<?= h((string)($editRow['target_channel'] ?? 'line_group')) ?>">
        </div>
        <div>
          <label>ปลายทาง (target_ref / Group ID)</label>
          <input type="text" name="target_ref" required value="<?= h((string)($editRow['target_ref'] ?? '')) ?>" placeholder="LINE Group ID หรือรหัสกลุ่ม">
        </div>
        <div>
          <label>ขอบเขตข้อมูล (scope_type)</label>
          <select name="scope_type">
            <?php foreach (['all' => 'ทั้งหมด (all)', 'service_domain' => 'หมวดงาน (service_domain)', 'branch' => 'สาขา UUID (branch)', 'assignee' => 'ผู้รับผิดชอบ UUID (assignee)'] as $k => $lbl): ?>
              <option value="<?= $k ?>" <?= (($editRow['scope_type'] ?? 'all') === $k) ? 'selected' : '' ?>><?= $lbl ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label>ค่าขอบเขต (scope_value)</label>
          <input type="text" name="scope_value" value="<?= h((string)($editRow['scope_value'] ?? '')) ?>" placeholder="เช่น it, facility หรือ UUID">
        </div>
        <div>
          <label>จำนวนไฮไลต์สูงสุด (1-30)</label>
          <input type="number" min="1" max="30" name="highlight_limit" value="<?= (int)($editRow['highlight_limit'] ?? 5) ?>">
        </div>
        <div>
          <label>ตัวเลือกเพิ่มเติม</label>
          <div style="padding-top:6px;">
            <label style="display:inline-flex;align-items:center;gap:6px;font-weight:400;margin-right:12px;">
              <input type="checkbox" name="skip_if_empty" value="1" style="width:auto;" <?= !empty($editRow['skip_if_empty']) ? 'checked' : '' ?>>
              ข้ามหากไม่มีความเคลื่อนไหว
            </label>
            <label style="display:inline-flex;align-items:center;gap:6px;font-weight:400;">
              <input type="checkbox" name="is_enabled" value="1" style="width:auto;" <?= !empty($editRow['is_enabled']) ? 'checked' : '' ?>>
              เปิดใช้งาน
            </label>
          </div>
        </div>
      </div>
      <div style="margin-top:14px;">
        <button type="submit" class="btn"><?= $editRow ? 'บันทึกการแก้ไข' : 'บันทึกรอบสรุป' ?></button>
        <?php if ($editRow): ?>
          <a href="daily_summary_settings.php" class="btn btn-sec">ยกเลิกแก้ไข</a>
                    <a href="/index.php" class="btn btn-sec">กลับหน้าหลัก</a>
        <?php endif; ?>
      </div>
    </form>
  </div>

  <div class="card">
    <h3>รายการรอบสรุปทั้งหมด</h3>
    <table>
      <thead>
        <tr>
          <th>ID / Code</th>
          <th>ชื่อรอบ</th>
          <th>เวลา / วัน</th>
          <th>ขอบเขต</th>
          <th>ปลายทาง</th>
          <th>สถานะ</th>
          <th>จัดการ / ทดสอบ</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($schedules as $s): ?>
        <tr>
          <td>#<?= (int)$s['id'] ?><br><code><?= h((string)$s['code']) ?></code></td>
          <td><?= h((string)$s['name']) ?><br><small>ไฮไลต์: <?= (int)$s['highlight_limit'] ?><?= !empty($s['skip_if_empty']) ? ' · skip_empty' : '' ?></small></td>
          <td><?= h(substr((string)$s['send_time'], 0, 5)) ?> (<?= h((string)$s['timezone']) ?>)<br><small><?= h((string)$s['day_mode']) ?></small></td>
          <td><?= h((string)$s['scope_type']) ?><?= ($s['scope_value'] ?? '') !== '' ? ': <code>' . h((string)$s['scope_value']) . '</code>' : '' ?></td>
          <td><code><?= h((string)$s['target_ref']) ?></code></td>
          <td><span class="badge <?= !empty($s['is_enabled']) ? 'on' : 'off' ?>"><?= !empty($s['is_enabled']) ? 'ENABLED' : 'DISABLED' ?></span></td>
          <td class="row-actions">
            <a href="?edit=<?= (int)$s['id'] ?>" class="btn btn-sec">แก้ไข</a>
            <form method="post">
              <input type="hidden" name="action" value="toggle_enabled">
              <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
              <button type="submit" class="btn btn-sec"><?= !empty($s['is_enabled']) ? 'ปิด' : 'เปิด' ?></button>
            </form>
            <form method="post">
              <input type="hidden" name="action" value="preview_or_test">
              <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
              <input type="hidden" name="test_mode" value="dry_run">
              <button type="submit" class="btn btn-sec">พรีวิว</button>
            </form>
            <form method="post">
              <input type="hidden" name="action" value="preview_or_test">
              <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
              <input type="hidden" name="test_mode" value="manual_test">
              <button type="submit" class="btn btn-warn">ทดสอบส่ง</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="card">
    <h3>ประวัติการส่งล่าสุด (25 รายการ)</h3>
    <table>
      <thead>
        <tr>
          <th>ID</th>
          <th>รอบ</th>
          <th>วันที่</th>
          <th>ประเภท</th>
          <th>สถานะ</th>
          <th>ครั้งที่</th>
          <th>ข้อความ / ข้อผิดพลาด</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($logs as $l): ?>
        <tr>
          <td>#<?= (int)$l['id'] ?></td>
          <td><?= h((string)($l['schedule_name'] ?? ('#' . $l['schedule_id']))) ?></td>
          <td><?= h((string)$l['summary_date']) ?></td>
          <td><code><?= h((string)$l['trigger_type']) ?></code></td>
          <td><code><?= h((string)$l['status']) ?></code></td>
          <td><?= (int)$l['attempt_count'] ?></td>
          <td><pre style="margin:0;padding:8px;"><?= h((string)($l['error_message'] ?: $l['message_preview'] ?: '')) ?></pre></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
</body>
</html>
