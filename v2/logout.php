<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
$hadSharedIdentity = fbv2_identity_netid() !== null;
$_SESSION = [];
session_destroy();
if (!headers_sent()) {
    setcookie('FBV2SESSID', '', ['expires' => time() - 3600, 'path' => '/fluencybuilder/v2', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => !empty($_SERVER['HTTPS']) ? 'None' : 'Lax']);
}
if ($hadSharedIdentity) {
    shared_auth_redirect(shared_auth_logout_url(fbv2_base_url() . '/index.php', 'fluencybuilder'));
}
fbv2_go('index.php');
