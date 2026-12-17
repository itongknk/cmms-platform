<?php
declare(strict_types=1);

/**
 * Helper สำหรับจัดการไฟล์แนบของใบแจ้งซ่อม (Work Orders)
 */

function cmms_attachment_allowed_mimes(): array
{
    return [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];
}

function cmms_attachment_max_bytes(): int
{
    return 10 * 1024 * 1024; // 10 MB ต่อไฟล์
}

function cmms_attachment_upload_dir(): string
{
    // เก็บภายใต้ public/uploads/work_orders เพื่อให้เปิดดู/ดาวน์โหลดผ่านเว็บได้ง่าย
    // (หากต้องการความปลอดภัยสูงขึ้น สามารถเปลี่ยนไปเก็บนอก document root แล้วทำ download endpoint แทนได้)
    return dirname(__DIR__) . '/uploads/work_orders';
}

function cmms_ensure_attachments_table(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS work_order_attachments (
            id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
            organization_id UUID NOT NULL,
            work_order_id UUID NOT NULL REFERENCES work_orders(id) ON DELETE CASCADE,
            uploaded_by UUID NULL,
            stage VARCHAR(32) NOT NULL DEFAULT 'report',
            original_name VARCHAR(255) NOT NULL,
            stored_name VARCHAR(255) NOT NULL,
            file_path TEXT NOT NULL,
            mime_type VARCHAR(120) NOT NULL,
            file_size BIGINT NOT NULL DEFAULT 0,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )"
    );
    $pdo->exec(
        "CREATE INDEX IF NOT EXISTS idx_wo_attachments_wo_id
         ON work_order_attachments(work_order_id, created_at ASC)"
    );
    $checked = true;
}

function cmms_normalize_files_array(array $fileInput): array
{
    if (!isset($fileInput['name'])) {
        return [];
    }

    $items = [];
    if (is_array($fileInput['name'])) {
        $count = count($fileInput['name']);
        for ($i = 0; $i < $count; $i++) {
            $err = (int) ($fileInput['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $items[] = [
                'name'     => (string) ($fileInput['name'][$i] ?? ''),
                'type'     => (string) ($fileInput['type'][$i] ?? ''),
                'tmp_name' => (string) ($fileInput['tmp_name'][$i] ?? ''),
                'error'    => $err,
                'size'     => (int) ($fileInput['size'][$i] ?? 0),
            ];
        }
    } else {
        $err = (int) ($fileInput['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_NO_FILE) {
            $items[] = [
                'name'     => (string) ($fileInput['name'] ?? ''),
                'type'     => (string) ($fileInput['type'] ?? ''),
                'tmp_name' => (string) ($fileInput['tmp_name'] ?? ''),
                'error'    => $err,
                'size'     => (int) ($fileInput['size'] ?? 0),
            ];
        }
    }

    return $items;
}

/**
 * บันทึกไฟล์แนบหลายไฟล์ลงดิสก์และตาราง work_order_attachments
 * คืนรายการไฟล์ที่บันทึกสำเร็จ
 */
function cmms_save_work_order_attachments(
    PDO $pdo,
    string $orgId,
    string $workOrderId,
    ?string $uploadedBy,
    array $fileInput,
    string $stage = 'report',
    int $maxFiles = 5
): array {
    cmms_ensure_attachments_table($pdo);

    $files = cmms_normalize_files_array($fileInput);
    if (!$files) {
        return [];
    }

    if (count($files) > $maxFiles) {
        throw new RuntimeException("แนบไฟล์ได้สูงสุด {$maxFiles} ไฟล์ต่อครั้ง");
    }

    $allowedMimes = cmms_attachment_allowed_mimes();
    $maxBytes     = cmms_attachment_max_bytes();
    $baseDir      = cmms_attachment_upload_dir() . '/' . date('Y/m');

    if (!is_dir($baseDir) && !mkdir($baseDir, 0775, true) && !is_dir($baseDir)) {
        throw new RuntimeException('ไม่สามารถสร้างโฟลเดอร์สำหรับเก็บไฟล์แนบได้');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $saved = [];

    $ins = $pdo->prepare(
        'INSERT INTO work_order_attachments (
            organization_id, work_order_id, uploaded_by, stage,
            original_name, stored_name, file_path, mime_type, file_size
        ) VALUES (
            :org_id, :wo_id, :uid, :stage,
            :orig_name, :stored_name, :file_path, :mime_type, :file_size
        ) RETURNING id, original_name, mime_type, file_size, stage, created_at'
    );

    foreach ($files as $f) {
        if ($f['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('อัปโหลดไฟล์ไม่สำเร็จ (รหัสข้อผิดพลาด: ' . $f['error'] . ')');
        }
        if ($f['size'] <= 0 || $f['size'] > $maxBytes) {
            throw new RuntimeException('ขนาดไฟล์ต้องไม่เกิน 10 MB: ' . $f['name']);
        }
        if ($f['tmp_name'] === '' || !is_uploaded_file($f['tmp_name'])) {
            throw new RuntimeException('ไม่พบไฟล์ชั่วคราวที่อัปโหลด: ' . $f['name']);
        }

        $detectedMime = (string) ($finfo->file($f['tmp_name']) ?: '');
        if (!isset($allowedMimes[$detectedMime])) {
            throw new RuntimeException('รองรับเฉพาะไฟล์รูปภาพ (JPG, PNG, WEBP) และ PDF เท่านั้น: ' . $f['name']);
        }

        $ext        = $allowedMimes[$detectedMime];
        $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
        $fullPath   = $baseDir . '/' . $storedName;

        if (!move_uploaded_file($f['tmp_name'], $fullPath)) {
            throw new RuntimeException('ไม่สามารถย้ายไฟล์ไปยังที่เก็บถาวรได้: ' . $f['name']);
        }

        $publicUrl = '/uploads/work_orders/' . date('Y/m') . '/' . $storedName;
        $cleanOrig = basename((string) $f['name']);

        $ins->execute([
            'org_id'      => $orgId,
            'wo_id'       => $workOrderId,
            'uid'         => ($uploadedBy !== null && $uploadedBy !== '') ? $uploadedBy : null,
            'stage'       => $stage,
            'orig_name'   => $cleanOrig !== '' ? $cleanOrig : $storedName,
            'stored_name' => $storedName,
            'file_path'   => $publicUrl,
            'mime_type'   => $detectedMime,
            'file_size'   => $f['size'],
        ]);

        $row = $ins->fetch(PDO::FETCH_ASSOC) ?: [];
        $row['url'] = $publicUrl;
        $saved[] = $row;
    }

    return $saved;
}

/**
 * ดึงรายการไฟล์แนบทั้งหมดของใบงานที่ระบุ
 */
function cmms_get_work_order_attachments(PDO $pdo, string $orgId, string $workOrderId): array
{
    cmms_ensure_attachments_table($pdo);

    $stmt = $pdo->prepare(
        "SELECT a.id, a.work_order_id, a.stage, a.original_name, a.file_path AS url,
                a.mime_type, a.file_size, a.created_at,
                a.drive_sync_status, a.drive_file_id, a.drive_last_error, a.drive_synced_at,
                COALESCE(e.full_name, u.username, 'ผู้ใช้งาน') AS uploaded_by_name
         FROM work_order_attachments a
         LEFT JOIN users u ON u.id = a.uploaded_by
         LEFT JOIN employees e ON e.id = u.employee_id
         WHERE a.organization_id = :org AND a.work_order_id = :wo
         ORDER BY a.created_at ASC"
    );
    $stmt->execute(['org' => $orgId, 'wo' => $workOrderId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
