<?php
declare(strict_types=1);

function acts_local_session(): void
{
    /* Local demo only. Do not expose this entry point through an Internet-facing proxy. */
    if (!in_array(getenv('ACTS_ENV'), ['local','test'], true) ||
        !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('ACTSDEMO');
    session_set_cookie_params(['path'=>'/', 'httponly'=>true, 'samesite'=>'Strict',
        'secure'=> !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
    session_start();
}
