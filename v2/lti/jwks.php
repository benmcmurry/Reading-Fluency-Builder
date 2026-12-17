<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__) . '/lib/lti.php';
if (!fbv2_lti_ready()) {
    http_response_code(503);
    exit;
}
$private = file_get_contents(fbv2_lti_config('private_key_path'));
$key = $private ? openssl_pkey_get_private($private) : false;
$details = $key ? openssl_pkey_get_details($key) : false;
if (!is_array($details) || !isset($details['rsa']['n'], $details['rsa']['e'])) {
    http_response_code(503);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');
echo json_encode(['keys' => [[
    'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256',
    'kid' => fbv2_lti_config('key_id'),
    'n' => fbv2_lti_b64($details['rsa']['n']),
    'e' => fbv2_lti_b64($details['rsa']['e']),
]]], JSON_UNESCAPED_SLASHES);
