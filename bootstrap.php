<?php
function fluencybuilder_request_scheme(): string
{
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        $values = explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO']);
        return strtolower(trim($values[0])) === 'https' ? 'https' : 'http';
    }

    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTOCOL'])) {
        $values = explode(',', $_SERVER['HTTP_X_FORWARDED_PROTOCOL']);
        return strtolower(trim($values[0])) === 'https' ? 'https' : 'http';
    }

    if (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_SSL']) === 'on') {
        return 'https';
    }

    if (!empty($_SERVER['HTTPS']) && strcasecmp((string) $_SERVER['HTTPS'], 'off') !== 0) {
        return 'https';
    }

    return 'https';
}

function fluencybuilder_session_cookie_secure(): bool
{
    // Forwarded headers are client-controlled unless a trusted proxy strips them.
    $https = strtolower(trim((string) ($_SERVER['HTTPS'] ?? '')));
    if (($https !== '' && $https !== 'off' && $https !== '0')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }

    if (PHP_SAPI === 'cli' && !isset($_SERVER['REQUEST_METHOD'])) {
        return false;
    }

    $peer = strtolower(trim((string) ($_SERVER['REMOTE_ADDR'] ?? '')));
    $authority = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
    $host = parse_url('http://' . $authority, PHP_URL_HOST);

    return !in_array($peer, array('127.0.0.1', '::1'), true)
        || !is_string($host)
        || !in_array(strtolower($host), array('localhost', '127.0.0.1', '::1'), true);
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params(array(
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => fluencybuilder_session_cookie_secure(),
        'httponly' => true,
        'samesite' => 'Lax',
    ));
    session_start();
}
