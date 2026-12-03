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

echo "=== ASSETS ===\n";
foreach ($pdo->query("SELECT id, asset_code, name, status, created_at FROM assets WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 15") as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}

$hasVehicles = (bool)$pdo->query("SELECT to_regclass('public.vehicles')")->fetchColumn();
if ($hasVehicles) {
    echo "=== VEHICLES ===\n";
    foreach ($pdo->query("SELECT id, vehicle_code, license_plate, status, created_at FROM vehicles WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 15") as $r) {
        echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

echo "=== WORK ORDERS ===\n";
foreach ($pdo->query("SELECT id, wo_number, title, asset_id, vehicle_id, status, created_at FROM work_orders WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 15") as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
