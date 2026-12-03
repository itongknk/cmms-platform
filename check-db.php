<?php
$env = $_ENV + getenv();
$host = $env['DB_HOST'] ?? $env['POSTGRES_HOST'] ?? 'postgres';
$port = $env['DB_PORT'] ?? $env['POSTGRES_PORT'] ?? '5432';
$db   = $env['DB_NAME'] ?? $env['POSTGRES_DB'] ?? 'cmmsdb';
$user = $env['DB_USER'] ?? $env['POSTGRES_USER'] ?? 'postgres';
$pass = $env['DB_PASS'] ?? $env['POSTGRES_PASSWORD'] ?? '';

if ($pass === '' && file_exists('/var/www/html/.env')) {
    foreach (file('/var/www/html/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v, " \t\n\r\0\x0B\"'");
        if ($k === 'DB_HOST' && $v !== '') $host = $v;
        if ($k === 'DB_PORT' && $v !== '') $port = $v;
        if ($k === 'DB_NAME' && $v !== '') $db = $v;
        if ($k === 'DB_USER' && $v !== '') $user = $v;
        if ($k === 'DB_PASS' && $v !== '') $pass = $v;
        if ($k === 'POSTGRES_HOST' && $v !== '') $host = $v;
        if ($k === 'POSTGRES_PORT' && $v !== '') $port = $v;
        if ($k === 'POSTGRES_DB' && $v !== '') $db = $v;
        if ($k === 'POSTGRES_USER' && $v !== '') $user = $v;
        if ($k === 'POSTGRES_PASSWORD' && $v !== '') $pass = $v;
    }
}

$pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $db), $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

echo "=== ASSETS ===\n";
foreach ($pdo->query("SELECT id, asset_code, name, status FROM assets WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 10") as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
echo "=== WORK ORDERS ===\n";
foreach ($pdo->query("SELECT id, wo_number, title, asset_id, vehicle_id, status FROM work_orders WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 10") as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
