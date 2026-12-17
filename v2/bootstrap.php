<?php
declare(strict_types=1);

// Read the institution's first-party sign-in before opening the isolated v2 session.
require_once dirname(__DIR__, 2) . '/sharedAuth/broker.php';
$GLOBALS['fbv2_shared_identity'] = shared_auth_current_session_user();
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
$_SESSION = [];

session_name('FBV2SESSID');
$v2Cookie = (string) ($_COOKIE['FBV2SESSID'] ?? '');
session_id(preg_match('/^[A-Za-z0-9,-]{16,128}$/D', $v2Cookie) ? $v2Cookie : '');
ini_set('session.use_strict_mode', '1');
$https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
if (!$https && (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
    $https = true;
}
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/fluencybuilder/v2',
    'domain' => '',
    'secure' => $https,
    'httponly' => true,
    'samesite' => $https ? 'None' : 'Lax',
]);
session_start();
if ($https && !headers_sent()) {
    header_remove('Set-Cookie');
    header('Set-Cookie: ' . session_name() . '=' . rawurlencode(session_id())
        . '; Path=/fluencybuilder/v2; Secure; HttpOnly; SameSite=None; Partitioned', false);
}

function fbv2_env(string $key, string $default = ''): string
{
    $value = getenv($key);
    return $value === false || trim((string) $value) === '' ? $default : trim((string) $value);
}

function fbv2_db(): mysqli
{
    static $db = null;
    if ($db instanceof mysqli) {
        return $db;
    }
    $privateRoot = fbv2_env('APP_PRIVATE_ROOT', dirname(__DIR__, 3) . '/private-config');
    $path = rtrim($privateRoot, '/') . '/connectFiles/connect_fb.php';
    if (!is_readable($path)) {
        throw new RuntimeException('Fluency Builder database configuration is unavailable.');
    }
    require $path;
    if (!isset($fb_db) || !($fb_db instanceof mysqli)) {
        throw new RuntimeException('Fluency Builder database connection failed.');
    }
    $db = $fb_db;
    $db->set_charset('utf8mb4');
    return $db;
}

function fbv2_base_url(): string
{
    $configured = fbv2_env('FBV2_PUBLIC_BASE_URL');
    if ($configured !== '') {
        return rtrim($configured, '/');
    }
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $scheme = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
    return $scheme . '://' . $host . '/fluencybuilder/v2';
}

function fbv2_e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fbv2_identity_netid(): ?string
{
    $identity = $GLOBALS['fbv2_shared_identity'] ?? null;
    if (!is_array($identity)) {
        return null;
    }
    $provider = strtolower((string) ($identity['provider'] ?? ''));
    $email = strtolower((string) ($identity['emailAddress'] ?? ''));
    $byuProvider = in_array($provider, ['byu', 'okta', 'cas'], true);
    $byuGoogle = $provider === 'google' && (str_ends_with($email, '@byu.edu') || str_ends_with($email, '@student.byu.edu'));
    if (!$byuProvider && !$byuGoogle) {
        return null;
    }
    $netid = trim((string) ($identity['netid'] ?? ''));
    if ($byuGoogle && strcasecmp($netid, strtok($email, '@')) !== 0) {
        return null;
    }
    return preg_match('/^[A-Za-z0-9._-]{2,255}$/', $netid) ? $netid : null;
}

function fbv2_user(): array
{
    $lti = $_SESSION['fbv2_lti'] ?? null;
    $sessionNetid = trim((string) ($_SESSION['fbv2_netid'] ?? ''));
    $freshLti = !empty($_SESSION['fbv2_lti_authenticated'])
        && is_array($lti)
        && isset($lti['issued_at'], $lti['subject'], $lti['course_id'], $lti['issuer'], $lti['deployment_id'])
        && (int) $lti['issued_at'] > time() - 12 * 3600
        && trim((string) $lti['subject']) !== ''
        && (int) $lti['course_id'] > 0;
    if ($freshLti && $sessionNetid !== '') {
        $linked = fbv2_db()->prepare('SELECT netid FROM fbv2_lti_users WHERE issuer = ? AND deployment_id = ? AND subject = ? AND netid = ? LIMIT 1');
        $issuer = (string) $lti['issuer'];
        $deployment = (string) $lti['deployment_id'];
        $subject = (string) $lti['subject'];
        $linked->bind_param('ssss', $issuer, $deployment, $subject, $sessionNetid);
        $linked->execute();
        $freshLti = (bool) $linked->get_result()->fetch_assoc();
    }
    $netid = $freshLti ? $sessionNetid : fbv2_identity_netid();
    if ($netid !== null && !$freshLti) {
        if (($sessionNetid === '' || !hash_equals($sessionNetid, $netid)) && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            if (!headers_sent() && ((!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443)) {
                header_remove('Set-Cookie');
                header('Set-Cookie: ' . session_name() . '=' . rawurlencode(session_id())
                    . '; Path=/fluencybuilder/v2; Secure; HttpOnly; SameSite=None; Partitioned', false);
            }
        }
        $_SESSION['fbv2_netid'] = $netid;
        unset($_SESSION['fbv2_lti'], $_SESSION['fbv2_lti_authenticated']);
    }
    if ($netid === null) {
        unset($_SESSION['fbv2_netid'], $_SESSION['fbv2_name'], $_SESSION['fbv2_lti'], $_SESSION['fbv2_lti_authenticated']);
    }
    $netid = trim((string) ($netid ?? ''));
    if ($netid === '') {
        return [];
    }
    $identity = $GLOBALS['fbv2_shared_identity'] ?? null;
    if (is_array($identity) && fbv2_identity_netid() === $netid) {
        $name = trim((string) ($identity['name'] ?? $netid));
        $email = trim((string) ($identity['emailAddress'] ?? ''));
        $stmt = fbv2_db()->prepare('INSERT INTO Users (netid, full_name, given_name, family_name, email) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), email = VALUES(email)');
        $given = trim((string) ($identity['attributes']['givenName'] ?? ''));
        $family = trim((string) ($identity['attributes']['surname'] ?? ''));
        $stmt->bind_param('sssss', $netid, $name, $given, $family, $email);
        $stmt->execute();
        $_SESSION['fbv2_name'] = $name;
    }
    return ['netid' => $netid, 'name' => (string) ($_SESSION['fbv2_name'] ?? $netid)];
}

function fbv2_require_user(): array
{
    $user = fbv2_user();
    if ($user) {
        return $user;
    }
    if (is_array($GLOBALS['fbv2_shared_identity'] ?? null)) {
        http_response_code(403);
        exit('Use a BYU account to open Fluency Builder.');
    }
    $requestPath = (string) ($_SERVER['REQUEST_URI'] ?? '/fluencybuilder/v2/index.php');
    $returnTo = str_starts_with($requestPath, '/fluencybuilder/v2/')
        ? preg_replace('/[\r\n]/', '', fbv2_base_url() . substr($requestPath, strlen('/fluencybuilder/v2')))
        : fbv2_base_url() . '/index.php';
    shared_auth_redirect(shared_auth_login_url($returnTo, 'fluencybuilder'));
}

function fbv2_csrf_token(): string
{
    if (!isset($_SESSION['fbv2_csrf'])) {
        $_SESSION['fbv2_csrf'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['fbv2_csrf'];
}

function fbv2_check_csrf(): void
{
    $supplied = (string) ($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($supplied === '' || !hash_equals(fbv2_csrf_token(), $supplied)) {
        http_response_code(419);
        throw new RuntimeException('Your session expired. Refresh the page and try again.');
    }
}

function fbv2_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fbv2_go(string $path): never
{
    header('Location: ' . fbv2_base_url() . '/' . ltrim($path, '/'));
    exit;
}

require_once __DIR__ . '/lib/domain.php';
require_once __DIR__ . '/lib/lti.php';
