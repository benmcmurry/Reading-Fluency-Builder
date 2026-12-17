<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__) . '/lib/lti.php';
if (PHP_SAPI !== 'cli') {
    $expected = fbv2_lti_config('worker_secret');
    $header = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $expected === '' || !hash_equals('Bearer ' . $expected, $header)) {
        http_response_code(403);
        exit;
    }
}
header('Content-Type: application/json; charset=utf-8');
echo json_encode(fbv2_lti_retry_grades(), JSON_UNESCAPED_SLASHES);
