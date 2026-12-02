Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$calFile = Join-Path $PSScriptRoot "src\public\calendar.php"
$all = [System.IO.File]::ReadAllLines($calFile, [System.Text.UTF8Encoding]::new($false))

$s = -1; $e = -1
for ($i = 0; $i -lt $all.Count; $i++) {
    if ($all[$i] -like "*if (!(`$pdo instanceof PDO))*") { $s = $i; break }
}
for ($j = $s; $j -lt $all.Count; $j++) {
    if ($all[$j].Trim() -eq "}") { $e = $j; break }
}
if ($s -lt 0 -or $e -lt $s) { throw "PDO block not found" }

$newLines = @(
    "if (!(\$pdo instanceof PDO)) {",
    "    foreach ([__DIR__ . \"/../../.env\", \"/var/www/html/.env\"] as \$ef) {",
    "        if (is_file(\$ef)) {",
    "            foreach (file(\$ef, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as \$ln) {",
    "                \$ln = trim(\$ln);",
    "                if (\$ln === \"\" || str_starts_with(\$ln, \"#\") || !str_contains(\$ln, \"=\")) { continue; }",
    "                [\$ek, \$ev] = explode(\"=\", \$ln, 2);",
    "                \$ek = trim(\$ek);",
    "                \$ev = trim(\$ev, \" \t\n\r\0\x0B\"\"'\");",
    "                putenv(\"{\$ek}=\$ev\"); \$_ENV[\$ek] = \$ev; \$_SERVER[\$ek] = \$ev;",
    "            }",
    "        }",
    "    }",
    "    \$pick = static function (array \$ks, string \$d = \"\"): string {",
    "        foreach (\$ks as \$k) {",
    "            foreach ([getenv(\$k), \$_ENV[\$k] ?? null, \$_SERVER[\$k] ?? null] as \$cand) {",
    "                if (is_string(\$cand) && \$cand !== \"\") { return \$cand; }",
    "            }",
    "        }",
    "        return \$d;",
    "    };",
    "    \$host = \$pick([\"DB_HOST\", \"POSTGRES_HOST\"], \"postgres\");",
    "    " + '$port = $pick(["DB_PORT", "POSTGRES_PORT"], "5432");',
    "    " + '$db   = $pick(["DB_NAME", "POSTGRES_DB"], "cmmsdb");',
    "    " + '$user = $pick(["DB_USER", "POSTGRES_USER"], "tong");',
    "    " + '$pass = $pick(["DB_PASS", "DB_PASSWORD", "POSTGRES_PASSWORD"], "");',
    "    " + '$dsn  = "pgsql:host={$host};port={$port};dbname={$db}";',
    "    " + '$pdo  = new PDO($dsn, $user, $pass, [',
    "        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,",
    "        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,",
    "    ]);",
    "}"
)

$out = @($all[0..($s-1)]) + $newLines + @($all[($e+1)..($all.Count-1)])
[System.IO.File]::WriteAllLines($calFile, $out, [System.Text.UTF8Encoding]::new($false))
Write-Host "Updated calendar.php successfully." -ForegroundColor Green