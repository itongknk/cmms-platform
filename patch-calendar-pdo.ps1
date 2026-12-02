Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$calFile = Join-Path $PSScriptRoot "src\public\calendar.php"
$raw = [System.IO.File]::ReadAllText($calFile, [System.Text.UTF8Encoding]::new($false))

$oldBlock = @'
if (!($pdo instanceof PDO)) {
    $host = getenv("DB_HOST") ?: "postgres";
    $port = getenv("DB_PORT") ?: "5432";
    $db   = getenv("DB_NAME") ?: "cmmsdb";
    $user = getenv("DB_USER") ?: "tong";
    $pass = getenv("DB_PASS") ?: "";
    $dsn  = "pgsql:host={$host};port={$port};dbname={$db}";
    $pdo  = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}
'@

$newBlock = @'
if (!($pdo instanceof PDO)) {
    foreach ([__DIR__ . "/../../.env", "/var/www/html/.env"] as $ef) {
        if (is_file($ef)) {
            foreach (file($ef, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $ln) {
                $ln = trim($ln);
                if ($ln === "" || str_starts_with($ln, "#") || !str_contains($ln, "=")) { continue; }
                [$ek, $ev] = explode("=", $ln, 2);
                $ek = trim($ek);
                $ev = trim($ev, " \t\n\r\0\x0B\"'");
                if (getenv($ek) === false || getenv($ek) === "") { putenv("{$ek}={$ev}"); $_ENV[$ek] = $ev; $_SERVER[$ek] = $ev; }
            }
        }
    }
    $pickEnv = static function (array $keys, string $fb = ""): string {
        foreach ($keys as $k) {
            $v = getenv($k);
            if ($v !== false && $v !== "") { return (string) $v; }
            if (isset($_ENV[$k]) && $_ENV[$k] !== "") { return (string) $_ENV[$k]; }
            if (isset($_SERVER[$k]) && $_SERVER[$k] !== "") { return (string) $_SERVER[$k]; }
        }
        return $fb;
    };
    $host = $pickEnv(["DB_HOST", "POSTGRES_HOST"], "postgres");
    $port = $pickEnv(["DB_PORT", "POSTGRES_PORT"], "5432");
    $db   = $pickEnv(["DB_NAME", "POSTGRES_DB"], "cmmsdb");
    $user = $pickEnv(["DB_USER", "POSTGRES_USER"], "tong");
    $pass = $pickEnv(["DB_PASS", "DB_PASSWORD", "POSTGRES_PASSWORD"], "");
    $dsn  = "pgsql:host={$host};port={$port};dbname={$db}";
    $pdo  = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}
'@

if ($raw.Contains($oldBlock)) {
    $raw = $raw.Replace($oldBlock, $newBlock)
    [System.IO.File]::WriteAllText($calFile, $raw, [System.Text.UTF8Encoding]::new($false))
    Write-Host "Patched PDO block in calendar.php successfully." -ForegroundColor Green
} else {
    Write-Host "Target PDO block not matched verbatim; please check calendar.php." -ForegroundColor Yellow
}