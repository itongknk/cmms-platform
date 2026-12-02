<?php
function detect_request_scheme(): string {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return 'https';
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return 'https';
    }
    if (!empty($_SERVER['HTTP_CF_VISITOR']) && strpos((string)$_SERVER['HTTP_CF_VISITOR'], '"https"') !== false) {
        return 'https';
    }
    if (!empty($_SERVER['HTTP_HOST']) && str_ends_with(strtolower((string)$_SERVER['HTTP_HOST']), '.trycloudflare.com')) {
        return 'https';
    }
    return 'http';
}
