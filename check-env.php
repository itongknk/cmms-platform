<?php
foreach (['/var/www/html/.env', '/var/www/html/config/.env', '/var/www/html/src/.env'] as $f) {
    if (file_exists($f)) { echo "ENV_FILE: $f\n"; }
}
foreach (glob('/var/www/html/src/config/*.php') ?: [] as $cfg) {
    echo "CFG: $cfg\n";
}
foreach ($_SERVER + $_ENV as $k => $v) {
    if (preg_match('/(DB|PG|POSTGRES)/i', (string)$k)) {
        echo $k . '=' . (stripos((string)$k, 'PASS') !== false ? '***' : $v) . "\n";
    }
}
