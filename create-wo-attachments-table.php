<?php
$cfg = [];
if (file_exists('/var/www/html/.env')) {
    foreach (file('/var/www/html/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $cfg[trim($k)] = trim(trim($v), "\"'");
    }
}
$host = $cfg['DB_HOST'] ?? 'postgres';
$port = $cfg['DB_PORT'] ?? '5432';
$db   = $cfg['DB_DATABASE'] ?? 'cmmsdb';
$user = $cfg['DB_USERNAME'] ?? 'tong';
$pass = $cfg['DB_PASSWORD'] ?? '';

$pdo = new PDO("pgsql:host={$host};port={$port};dbname={$db}", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$sql = <<<SQL
CREATE TABLE IF NOT EXISTS work_order_attachments (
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
);

CREATE INDEX IF NOT EXISTS idx_wo_attachments_wo_id
    ON work_order_attachments(work_order_id, created_at ASC);

CREATE INDEX IF NOT EXISTS idx_wo_attachments_org_id
    ON work_order_attachments(organization_id);
SQL;

$pdo->exec($sql);
echo "CREATE_TABLE_OK\n";

$cols = $pdo->query("SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'work_order_attachments' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_ASSOC);
foreach ($cols as $c) {
    echo $c['column_name'] . " (" . $c['data_type'] . ")\n";
}
