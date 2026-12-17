<?php
declare(strict_types=1);

/* Canvas LTI 1.3 integration. Include after v2/bootstrap.php. */

function fbv2_lti_config(string $name): string
{
    $names = [
        'issuer' => 'FBV2_LTI_ISSUER', 'client_id' => 'FBV2_LTI_CLIENT_ID',
        'deployment_id' => 'FBV2_LTI_DEPLOYMENT_ID', 'auth_url' => 'FBV2_LTI_AUTH_URL',
        'token_url' => 'FBV2_LTI_TOKEN_URL', 'jwks_url' => 'FBV2_LTI_JWKS_URL',
        'private_key_path' => 'FBV2_LTI_PRIVATE_KEY_PATH', 'key_id' => 'FBV2_LTI_KEY_ID',
        'worker_secret' => 'FBV2_LTI_WORKER_SECRET',
    ];
    $value = getenv($names[$name] ?? '');
    return is_string($value) ? trim($value) : '';
}

function fbv2_lti_ready(): bool
{
    foreach (['issuer', 'client_id', 'deployment_id', 'auth_url', 'token_url', 'jwks_url', 'private_key_path', 'key_id'] as $key) {
        if (fbv2_lti_config($key) === '') return false;
    }
    return is_readable(fbv2_lti_config('private_key_path'));
}

function fbv2_lti_sql(string $sql, string $types = '', array $params = []): mysqli_stmt
{
    $statement = fbv2_db()->prepare($sql);
    if (!$statement) throw new RuntimeException('Database query could not be prepared.');
    if ($params) {
        $references = [];
        foreach ($params as $index => &$parameter) $references[$index] = &$parameter;
        if (!$statement->bind_param($types, ...$references)) throw new RuntimeException('Database parameters could not be bound.');
    }
    if (!$statement->execute()) throw new RuntimeException('Database query failed.');
    return $statement;
}

function fbv2_lti_one(string $sql, string $types = '', array $params = []): ?array
{
    $result = fbv2_lti_sql($sql, $types, $params)->get_result();
    $row = $result ? $result->fetch_assoc() : false;
    return is_array($row) ? $row : null;
}

function fbv2_lti_all(string $sql, string $types = '', array $params = []): array
{
    $result = fbv2_lti_sql($sql, $types, $params)->get_result();
    return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

function fbv2_lti_h(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fbv2_lti_error(string $message, int $status = 400): never
{
    http_response_code($status);
    if ((string) ($_POST['verify_platform'] ?? '') === '1') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['error' => $message], JSON_UNESCAPED_SLASHES);
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Canvas connection</title><main style="max-width:40rem;margin:3rem auto;font:1rem/1.5 system-ui;padding:1rem"><h1>Canvas connection</h1><p>' . fbv2_lti_h($message) . '</p></main></html>';
    exit;
}

function fbv2_lti_b64(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function fbv2_lti_unb64(string $data): string|false
{
    if (!preg_match('/^[A-Za-z0-9_-]*$/D', $data)) return false;
    return base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
}

function fbv2_lti_https_host(string $url): string
{
    $parts = parse_url($url);
    return is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        ? strtolower((string) ($parts['host'] ?? '')) : '';
}

function fbv2_lti_origin(string $url): string
{
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) return '';
    return 'https://' . strtolower((string) $parts['host']) . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
}

function fbv2_lti_storage_target($value): string
{
    $target = trim((string) $value);
    return preg_match('/^(?:_parent|[A-Za-z][A-Za-z0-9_-]{0,99})$/D', $target) ? $target : '';
}

function fbv2_lti_cookie_name(string $state): string
{
    return 'FBV2LTI_' . substr(hash('sha256', $state), 0, 24);
}

function fbv2_lti_binding_valid(?array $record, string $proof, string $column): bool
{
    $expected = is_array($record) ? (string) ($record[$column] ?? '') : '';
    return $expected !== '' && $proof !== '' && hash_equals($expected, hash('sha256', $proof));
}

function fbv2_lti_cookie(string $state, string $value, bool $clear = false): void
{
    if (headers_sent()) throw new RuntimeException('Canvas browser cookie could not be set.');
    $name = fbv2_lti_cookie_name($state);
    $suffix = '; Path=/fluencybuilder/v2/lti; Secure; HttpOnly; SameSite=None; Partitioned';
    if ($clear) {
        header('Set-Cookie: ' . $name . '=; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT' . $suffix, false);
    } else {
        header('Set-Cookie: ' . $name . '=' . rawurlencode($value) . '; Max-Age=600' . $suffix, false);
    }
}

function fbv2_lti_request_origin(bool $continuation): bool
{
    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($continuation) return $origin !== '' && hash_equals(fbv2_lti_origin(fbv2_base_url()), strtolower($origin));
    if ($origin === '' || $origin === 'null') return true; // Browser proof remains mandatory.
    $allowed = [fbv2_lti_origin(fbv2_lti_config('auth_url')), fbv2_lti_origin(fbv2_lti_config('token_url')), fbv2_lti_origin(fbv2_lti_config('issuer'))];
    return in_array(strtolower($origin), $allowed, true);
}

function fbv2_lti_handoff(array $config): never
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'");
    $json = json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Connecting to Canvas</title><main><h1>Connecting to Canvas</h1><p id="status" role="status">Checking your Canvas launch…</p></main><script id="fbv2-lti-config" type="application/json">' . $json . '</script><script src="' . fbv2_lti_h(rtrim(fbv2_base_url(), '/') . '/lti/platform-storage.js') . '" defer></script></html>';
    exit;
}

function fbv2_lti_redirect(string $url): never
{
    if ((string) ($_POST['verify_platform'] ?? '') === '1') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['redirect' => $url], JSON_UNESCAPED_SLASHES);
        exit;
    }
    header('Location: ' . $url, true, 303);
    exit;
}

function fbv2_lti_canvas_url(string $url): bool
{
    $host = fbv2_lti_https_host($url);
    return $host !== '' && $host === fbv2_lti_https_host(fbv2_lti_config('token_url'));
}

function fbv2_lti_http(string $method, string $url, array $headers = [], string $body = ''): array
{
    if (!fbv2_lti_canvas_url($url) && $url !== fbv2_lti_config('jwks_url')) throw new RuntimeException('Canvas service URL does not match the configured platform.');
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for Canvas LTI.');
    $handle = curl_init($url);
    if ($handle === false) throw new RuntimeException('Could not start Canvas request.');
    $responseHeaders = [];
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
            $responseHeaders[] = trim($line);
            return strlen($line);
        },
    ];
    if ($method !== 'GET') $options[CURLOPT_POSTFIELDS] = $body;
    curl_setopt_array($handle, $options);
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = $response === false ? curl_error($handle) : '';
    curl_close($handle);
    return ['status' => $status, 'body' => is_string($response) ? $response : '', 'error' => $error, 'headers' => $responseHeaders];
}

function fbv2_lti_der_length(int $length): string
{
    if ($length < 128) return chr($length);
    $out = '';
    while ($length > 0) { $out = chr($length & 255) . $out; $length >>= 8; }
    return chr(128 | strlen($out)) . $out;
}

function fbv2_lti_der_int(string $bytes): string
{
    $bytes = ltrim($bytes, "\0");
    if ($bytes === '' || (ord($bytes[0]) & 128)) $bytes = "\0" . $bytes;
    return "\x02" . fbv2_lti_der_length(strlen($bytes)) . $bytes;
}

function fbv2_lti_jwk_pem(array $jwk): ?string
{
    if (($jwk['kty'] ?? '') !== 'RSA' || !isset($jwk['n'], $jwk['e'])) return null;
    $modulus = fbv2_lti_unb64((string) $jwk['n']);
    $exponent = fbv2_lti_unb64((string) $jwk['e']);
    if ($modulus === false || $exponent === false || strlen($modulus) < 256) return null;
    $integers = fbv2_lti_der_int($modulus) . fbv2_lti_der_int($exponent);
    $rsa = "\x30" . fbv2_lti_der_length(strlen($integers)) . $integers;
    $algorithm = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\0";
    $bit = "\x03" . fbv2_lti_der_length(strlen($rsa) + 1) . "\0" . $rsa;
    $content = $algorithm . $bit;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode("\x30" . fbv2_lti_der_length(strlen($content)) . $content), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function fbv2_lti_sign(array $claims): string
{
    $private = file_get_contents(fbv2_lti_config('private_key_path'));
    if (!is_string($private) || $private === '') throw new RuntimeException('LTI private key is unavailable.');
    $header = fbv2_lti_b64((string) json_encode(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => fbv2_lti_config('key_id')]));
    $payload = fbv2_lti_b64((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
    if (!openssl_sign($header . '.' . $payload, $signature, $private, OPENSSL_ALGO_SHA256)) throw new RuntimeException('LTI signing failed.');
    return $header . '.' . $payload . '.' . fbv2_lti_b64($signature);
}

function fbv2_lti_claims(string $jwt, string $expectedNonce): array
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3 || strlen($jwt) > 100000) throw new RuntimeException('Invalid Canvas launch token.');
    $header = json_decode((string) fbv2_lti_unb64($parts[0]), true);
    $claims = json_decode((string) fbv2_lti_unb64($parts[1]), true);
    $signature = fbv2_lti_unb64($parts[2]);
    if (!is_array($header) || !is_array($claims) || !is_string($signature) || ($header['alg'] ?? '') !== 'RS256') throw new RuntimeException('Unsupported Canvas launch signature.');
    $response = fbv2_lti_http('GET', fbv2_lti_config('jwks_url'), ['Accept: application/json']);
    if ($response['status'] !== 200) throw new RuntimeException('Canvas signing keys are unavailable.');
    $set = json_decode($response['body'], true);
    $key = null;
    foreach (($set['keys'] ?? []) as $candidate) {
        if (is_array($candidate) && (string) ($candidate['kid'] ?? '') === (string) ($header['kid'] ?? '') && ($candidate['alg'] ?? 'RS256') === 'RS256') { $key = $candidate; break; }
    }
    $pem = $key ? fbv2_lti_jwk_pem($key) : null;
    if (!$pem || openssl_verify($parts[0] . '.' . $parts[1], $signature, $pem, OPENSSL_ALGO_SHA256) !== 1) throw new RuntimeException('Canvas launch signature could not be verified.');
    $aud = $claims['aud'] ?? [];
    $audiences = is_array($aud) ? $aud : [$aud];
    $now = time();
    $deployment = $claims['https://purl.imsglobal.org/spec/lti/claim/deployment_id'] ?? '';
    if (($claims['iss'] ?? '') !== fbv2_lti_config('issuer')
        || !in_array(fbv2_lti_config('client_id'), $audiences, true)
        || (count($audiences) > 1 && ($claims['azp'] ?? '') !== fbv2_lti_config('client_id'))
        || ($claims['nonce'] ?? '') !== $expectedNonce
        || $deployment !== fbv2_lti_config('deployment_id')
        || (int) ($claims['exp'] ?? 0) < $now - 60
        || (int) ($claims['iat'] ?? 0) > $now + 60
        || (int) ($claims['iat'] ?? 0) < $now - 600
        || ($claims['https://purl.imsglobal.org/spec/lti/claim/version'] ?? '') !== '1.3.0') {
        throw new RuntimeException('Canvas launch claims could not be verified.');
    }
    return $claims;
}

function fbv2_lti_netid(array $claims): string
{
    $custom = $claims['https://purl.imsglobal.org/spec/lti/claim/custom'] ?? [];
    $netid = is_array($custom) ? strtolower(trim((string) ($custom['fluencybuilder_netid'] ?? ''))) : '';
    if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,190}$/D', $netid)) throw new RuntimeException('Canvas did not provide a verified BYU Login ID. Ask the Canvas administrator to configure fluencybuilder_netid.');
    return $netid;
}

function fbv2_lti_role(array $claims): string
{
    $roles = $claims['https://purl.imsglobal.org/spec/lti/claim/roles'] ?? [];
    $normalized = [];
    foreach ((array) $roles as $role) {
        $role = trim((string) $role);
        if (!preg_match('~^(?:https?://purl\.imsglobal\.org/vocab/lis/v2/membership|urn:lti:role:ims/lis)[/#]~i', $role)) continue;
        $normalized[] = strtolower((string) preg_replace('/^.*[#\/]/', '', $role));
    }
    if (array_intersect($normalized, ['instructor', 'teachingassistant'])) return 'teacher';
    if (array_intersect($normalized, ['learner', 'student'])) return 'student';
    throw new RuntimeException('This Canvas course role is not supported.');
}

function fbv2_lti_login(): never
{
    if (!fbv2_lti_ready()) fbv2_lti_error('Canvas integration is not configured.', 503);
    $issuer = trim((string) ($_REQUEST['iss'] ?? ''));
    $client = trim((string) ($_REQUEST['client_id'] ?? ''));
    $target = trim((string) ($_REQUEST['target_link_uri'] ?? ''));
    $hint = trim((string) ($_REQUEST['login_hint'] ?? ''));
    $messageHint = trim((string) ($_REQUEST['lti_message_hint'] ?? ''));
    $rawStorageTarget = $_REQUEST['lti_storage_target'] ?? null;
    $storageTarget = $rawStorageTarget === null ? '' : fbv2_lti_storage_target($rawStorageTarget);
    if ($rawStorageTarget !== null && $storageTarget === '') fbv2_lti_error('Canvas storage target is invalid.');
    $base = rtrim(fbv2_base_url(), '/');
    $path = parse_url($target, PHP_URL_PATH);
    $basePath = parse_url($base . '/lti/launch.php', PHP_URL_PATH);
    if ($issuer !== fbv2_lti_config('issuer') || ($client !== '' && $client !== fbv2_lti_config('client_id'))
        || fbv2_lti_https_host($target) !== fbv2_lti_https_host($base)
        || $path !== $basePath || $hint === '') {
        fbv2_lti_error('Canvas login request is not valid.', 400);
    }
    $state = fbv2_lti_b64(random_bytes(32));
    $nonce = fbv2_lti_b64(random_bytes(32));
    $cookieProof = fbv2_lti_b64(random_bytes(32));
    $platformProof = $storageTarget !== '' ? fbv2_lti_b64(random_bytes(32)) : '';
    fbv2_lti_sql('INSERT INTO fbv2_lti_states (state_hash, nonce, target_uri, expires_at, cookie_binding_hash, platform_binding_hash, storage_target) VALUES (?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE), ?, ?, ?)', 'ssssss', [hash('sha256', $state), $nonce, $target, hash('sha256', $cookieProof), $platformProof !== '' ? hash('sha256', $platformProof) : null, $storageTarget ?: null]);
    fbv2_lti_cookie($state, $cookieProof);
    $query = http_build_query([
        'scope' => 'openid', 'response_type' => 'id_token', 'response_mode' => 'form_post',
        'prompt' => 'none', 'client_id' => fbv2_lti_config('client_id'),
        'redirect_uri' => $base . '/lti/launch.php', 'login_hint' => $hint,
        'lti_message_hint' => $messageHint, 'state' => $state, 'nonce' => $nonce,
    ], '', '&', PHP_QUERY_RFC3986);
    $auth = fbv2_lti_config('auth_url');
    if (fbv2_lti_https_host($auth) === '') fbv2_lti_error('Canvas authorization URL must use HTTPS.', 503);
    $authorizationUrl = $auth . (str_contains($auth, '?') ? '&' : '?') . $query;
    if ($storageTarget !== '') {
        fbv2_lti_handoff([
            'mode' => 'put', 'target' => $storageTarget,
            'origin' => fbv2_lti_origin($auth),
            'key' => 'fbv2_lti_state_' . $state,
            'value' => $platformProof,
            'authorizationUrl' => $authorizationUrl,
        ]);
    }
    header('Location: ' . $authorizationUrl, true, 302);
    exit;
}

function fbv2_lti_user(array $claims): string
{
    if (strtolower(trim((string) ($claims['name'] ?? ''))) === 'test student') throw new RuntimeException('Use a real enrolled staging student to test Canvas grades.');
    $netid = fbv2_lti_netid($claims);
    $subject = trim((string) ($claims['sub'] ?? ''));
    if ($subject === '') throw new RuntimeException('Canvas did not provide a user identity.');
    $issuer = fbv2_lti_config('issuer');
    $deployment = fbv2_lti_config('deployment_id');
    $linked = fbv2_lti_one('SELECT netid FROM fbv2_lti_users WHERE issuer = ? AND deployment_id = ? AND subject = ?', 'sss', [$issuer, $deployment, $subject]);
    $other = fbv2_lti_one('SELECT subject FROM fbv2_lti_users WHERE issuer = ? AND deployment_id = ? AND netid = ?', 'sss', [$issuer, $deployment, $netid]);
    if (($linked && $linked['netid'] !== $netid) || ($other && $other['subject'] !== $subject)) throw new RuntimeException('Canvas Login ID conflicts with an existing account link. Ask an administrator to review it.');
    if (!$linked) fbv2_lti_sql('INSERT INTO fbv2_lti_users (issuer, deployment_id, subject, netid) VALUES (?, ?, ?, ?)', 'ssss', [$issuer, $deployment, $subject, $netid]);
    $name = trim((string) ($claims['name'] ?? $netid));
    $given = trim((string) ($claims['given_name'] ?? ''));
    $family = trim((string) ($claims['family_name'] ?? ''));
    $email = trim((string) ($claims['email'] ?? ''));
    fbv2_lti_sql('INSERT INTO Users (netid, full_name, given_name, family_name, email) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), given_name = VALUES(given_name), family_name = VALUES(family_name), email = VALUES(email)', 'sssss', [$netid, $name, $given, $family, $email]);
    session_regenerate_id(true);
    if (fbv2_lti_https_host(fbv2_base_url()) !== '' && !headers_sent()) {
        header_remove('Set-Cookie');
        header('Set-Cookie: ' . session_name() . '=' . rawurlencode(session_id())
            . '; Path=/fluencybuilder/v2; Secure; HttpOnly; SameSite=None; Partitioned', false);
    }
    $_SESSION['fbv2_netid'] = $netid;
    $_SESSION['fbv2_name'] = $name;
    return $netid;
}

function fbv2_lti_course_link(array $claims): ?array
{
    $context = $claims['https://purl.imsglobal.org/spec/lti/claim/context'] ?? [];
    $contextId = is_array($context) ? trim((string) ($context['id'] ?? '')) : '';
    if ($contextId === '') throw new RuntimeException('Canvas did not provide a course context.');
    return fbv2_lti_one('SELECT * FROM fbv2_lti_courses WHERE issuer = ? AND deployment_id = ? AND context_id = ?', 'sss', [fbv2_lti_config('issuer'), fbv2_lti_config('deployment_id'), $contextId]);
}

function fbv2_lti_membership(int $courseId, string $netid, string $role): void
{
    fbv2_lti_sql('INSERT INTO fbv2_course_memberships (course_id, netid, role, source) VALUES (?, ?, ?, "canvas") ON DUPLICATE KEY UPDATE source = "canvas", role = IF(VALUES(role) = "student", "student", IF(role = "owner", "owner", "teacher"))', 'iss', [$courseId, $netid, $role]);
}

function fbv2_lti_finish_launch(array $claims, string $netid, string $role, array $link): never
{
    $courseId = (int) $link['course_id'];
    fbv2_lti_membership($courseId, $netid, $role);
    $type = (string) ($claims['https://purl.imsglobal.org/spec/lti/claim/message_type'] ?? '');
    $nrps = $claims['https://purl.imsglobal.org/spec/lti-nrps/claim/namesroleservice'] ?? [];
    $nrpsUrl = is_array($nrps) ? trim((string) ($nrps['context_memberships_url'] ?? '')) : '';
    if ($nrpsUrl !== '' && fbv2_lti_canvas_url($nrpsUrl)) {
        fbv2_lti_sql('UPDATE fbv2_lti_courses SET nrps_url = ? WHERE id = ?', 'si', [$nrpsUrl, (int) $link['id']]);
        if ($role === 'teacher' && (!$link['last_roster_sync_at'] || strtotime((string) $link['last_roster_sync_at']) < time() - 3600)) {
            try {
                fbv2_lti_sync_roster($courseId);
            } catch (Throwable $error) {
                fbv2_lti_sql('UPDATE fbv2_lti_courses SET last_roster_error = ? WHERE id = ?', 'si', [$error->getMessage(), (int) $link['id']]);
            }
        }
    }
    $_SESSION['fbv2_lti'] = [
        'course_id' => $courseId, 'context_id' => $link['context_id'],
        'issuer' => fbv2_lti_config('issuer'), 'deployment_id' => fbv2_lti_config('deployment_id'),
        'subject' => (string) $claims['sub'], 'role' => $role, 'issued_at' => time(),
    ];
    $_SESSION['fbv2_lti_authenticated'] = true;
    if ($type === 'LtiDeepLinkingRequest') {
        if ($role !== 'teacher') throw new RuntimeException('Only Canvas teachers can select assignments.');
        $settings = $claims['https://purl.imsglobal.org/spec/lti-dl/claim/deep_linking_settings'] ?? [];
        $return = is_array($settings) ? trim((string) ($settings['deep_link_return_url'] ?? '')) : '';
        if (!fbv2_lti_canvas_url($return)) throw new RuntimeException('Canvas did not provide a valid deep-link return URL.');
        $_SESSION['fbv2_lti_deep_link'] = [
            'course_id' => $courseId, 'return_url' => $return,
            'data' => $settings['data'] ?? null, 'issued_at' => time(),
        ];
        fbv2_lti_redirect(rtrim(fbv2_base_url(), '/') . '/lti/deep-link.php');
    }
    if ($type !== 'LtiResourceLinkRequest') throw new RuntimeException('Unsupported Canvas launch type.');
    $target = (string) ($claims['https://purl.imsglobal.org/spec/lti/claim/target_link_uri'] ?? '');
    $query = parse_url($target, PHP_URL_QUERY);
    $args = [];
    if (is_string($query)) parse_str($query, $args);
    $custom = $claims['https://purl.imsglobal.org/spec/lti/claim/custom'] ?? [];
    $customAssignmentId = is_array($custom) ? ($custom['assignment_id'] ?? null) : null;
    $assignmentId = filter_var($customAssignmentId ?? $args['assignment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$assignmentId) {
        fbv2_lti_redirect(rtrim(fbv2_base_url(), '/') . '/course.php?id=' . $courseId);
    }
    $assignment = fbv2_lti_one('SELECT id FROM fbv2_assignments WHERE id = ? AND course_id = ? AND status = "published"', 'ii', [$assignmentId, $courseId]);
    if (!$assignment) throw new RuntimeException('This assignment is no longer available in the Canvas-linked course.');
    $resource = $claims['https://purl.imsglobal.org/spec/lti/claim/resource_link'] ?? [];
    $resourceId = is_array($resource) ? trim((string) ($resource['id'] ?? '')) : '';
    if ($resourceId === '') throw new RuntimeException('Canvas did not provide an assignment resource link.');
    $ags = $claims['https://purl.imsglobal.org/spec/lti-ags/claim/endpoint'] ?? [];
    $lineitem = is_array($ags) ? trim((string) ($ags['lineitem'] ?? '')) : '';
    if ($lineitem !== '' && !fbv2_lti_canvas_url($lineitem)) throw new RuntimeException('Canvas grade URL is not trusted.');
    $scopes = is_array($ags) ? ($ags['scope'] ?? []) : [];
    if (!is_array($scopes)) $scopes = preg_split('/\s+/', trim((string) $scopes)) ?: [];
    $gradeReady = $lineitem !== '' && in_array('https://purl.imsglobal.org/spec/lti-ags/scope/score', $scopes, true);
    if (!$gradeReady && $role === 'student') throw new RuntimeException('This Canvas assignment is missing grade access. Ask your teacher to check the Fluency Builder LTI grade scope and assignment settings.');
    if (!$gradeReady) $_SESSION['fbv2_lti_warning'] = 'Canvas grade access is not ready for this assignment. Check the LTI grade scope and Canvas assignment settings before students begin.';
    $custom = $claims['https://purl.imsglobal.org/spec/lti/claim/custom'] ?? [];
    $canvasAssignmentId = is_array($custom) ? trim((string) ($custom['com_instructure_assignment_id'] ?? '')) : '';
    $existing = fbv2_lti_one('SELECT assignment_id FROM fbv2_lti_assignments WHERE course_id = ? AND resource_link_id = ?', 'is', [$courseId, $resourceId]);
    if ($existing && (int) $existing['assignment_id'] !== (int) $assignmentId) throw new RuntimeException('This Canvas assignment is linked to a different Fluency Builder assignment.');
    fbv2_lti_sql('INSERT INTO fbv2_lti_assignments (course_id, assignment_id, resource_link_id, lineitem_url, canvas_assignment_id) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE lineitem_url = VALUES(lineitem_url), canvas_assignment_id = VALUES(canvas_assignment_id)', 'iisss', [$courseId, $assignmentId, $resourceId, $gradeReady ? $lineitem : null, $canvasAssignmentId ?: null]);
    if ($role === 'student' && function_exists('fbv2_assignment_grade')) {
        $grade = fbv2_assignment_grade((int) $assignmentId, $netid);
        if (!empty($grade['complete']) && is_numeric($grade['grade_pct'] ?? null)) fbv2_lti_queue_grade((int) $assignmentId, $netid, (float) $grade['grade_pct']);
    }
    fbv2_lti_redirect(rtrim(fbv2_base_url(), '/') . '/assignment.php?id=' . $assignmentId);
}

function fbv2_lti_launch(): never
{
    if (!fbv2_lti_ready()) fbv2_lti_error('Canvas integration is not configured.', 503);
    $continuation = (string) ($_POST['verify_platform'] ?? '') === '1';
    if (!fbv2_lti_request_origin($continuation)) fbv2_lti_error('Canvas launch came from an unexpected browser origin.', 403);
    $state = trim((string) ($_POST['state'] ?? ''));
    $jwt = trim((string) ($_POST['id_token'] ?? ''));
    if ($state === '' || $jwt === '') fbv2_lti_error('Canvas launch is missing its login response.');
    $record = fbv2_lti_one('SELECT * FROM fbv2_lti_states WHERE state_hash = ? AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP()', 's', [hash('sha256', $state)]);
    if (!$record) fbv2_lti_error('Canvas login expired or was already used. Reopen the assignment from Canvas.', 403);
    $storageTarget = (string) ($record['storage_target'] ?? '');
    $launchTarget = $_POST['lti_storage_target'] ?? null;
    if ($launchTarget !== null && $storageTarget !== '' && $launchTarget !== $storageTarget) fbv2_lti_error('Canvas storage context changed during login.', 403);
    $cookieName = fbv2_lti_cookie_name($state);
    $cookieValid = fbv2_lti_binding_valid($record, (string) ($_COOKIE[$cookieName] ?? ''), 'cookie_binding_hash');
    $platformValid = $continuation && fbv2_lti_binding_valid($record, (string) ($_POST['binding_proof'] ?? ''), 'platform_binding_hash');
    if ($continuation && !$platformValid) fbv2_lti_error('Canvas browser storage did not match this launch.', 403);
    if (!$cookieValid && !$platformValid) {
        if ($storageTarget === '') fbv2_lti_error('This Canvas launch did not return its secure browser cookie. Reopen it from Canvas.', 403);
        fbv2_lti_handoff([
            'mode' => 'get', 'target' => $storageTarget,
            'origin' => fbv2_lti_origin(fbv2_lti_config('auth_url')),
            'key' => 'fbv2_lti_state_' . $state,
            'state' => $state, 'idToken' => $jwt,
            'verifyUrl' => rtrim(fbv2_base_url(), '/') . '/lti/launch.php',
        ]);
    }
    try {
        $claims = fbv2_lti_claims($jwt, (string) $record['nonce']);
        $target = (string) ($claims['https://purl.imsglobal.org/spec/lti/claim/target_link_uri'] ?? '');
        if (!hash_equals((string) $record['target_uri'], $target)) throw new RuntimeException('Canvas launch target changed during login.');
        $update = fbv2_lti_sql('UPDATE fbv2_lti_states SET consumed_at = UTC_TIMESTAMP() WHERE state_hash = ? AND consumed_at IS NULL', 's', [hash('sha256', $state)]);
        if ($update->affected_rows !== 1) throw new RuntimeException('Canvas login was already used.');
        fbv2_lti_cookie($state, '', true);
        $role = fbv2_lti_role($claims);
        $netid = fbv2_lti_user($claims);
        $link = fbv2_lti_course_link($claims);
        if (!$link) {
            if ($role !== 'teacher') throw new RuntimeException('A teacher must connect this Canvas course first.');
            $_SESSION['fbv2_lti_pending'] = ['claims' => $claims, 'netid' => $netid, 'role' => $role, 'issued_at' => time()];
            fbv2_lti_redirect(rtrim(fbv2_base_url(), '/') . '/lti/link-course.php');
        }
        fbv2_lti_finish_launch($claims, $netid, $role, $link);
    } catch (Throwable $error) {
        fbv2_lti_error($error instanceof mysqli_sql_exception ? 'Canvas connection could not be completed. Reopen it from Canvas.' : $error->getMessage(), 403);
    }
}

function fbv2_lti_link_course(): never
{
    $pending = $_SESSION['fbv2_lti_pending'] ?? null;
    if (!is_array($pending) || (int) ($pending['issued_at'] ?? 0) < time() - 900
        || ($pending['role'] ?? '') !== 'teacher'
        || ($pending['netid'] ?? '') !== ($_SESSION['fbv2_netid'] ?? '')) {
        fbv2_lti_error('Reopen Fluency Builder from Canvas to connect this course.', 403);
    }
    $claims = $pending['claims'];
    $context = $claims['https://purl.imsglobal.org/spec/lti/claim/context'] ?? [];
    $contextId = trim((string) ($context['id'] ?? ''));
    $title = trim((string) ($context['title'] ?? $context['label'] ?? 'Canvas course'));
    $netid = (string) $pending['netid'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = (string) ($_POST['csrf'] ?? '');
        if (!hash_equals((string) ($_SESSION['fbv2_lti_link_csrf'] ?? ''), $token)) fbv2_lti_error('Course link form expired.', 403);
        $selected = (string) ($_POST['course_id'] ?? '');
        $db = fbv2_db();
        try {
            $db->begin_transaction();
            $existing = fbv2_lti_course_link($claims);
            if ($existing) throw new RuntimeException('Canvas course was linked in another session. Reopen it from Canvas.');
            if ($selected === 'new') {
                $code = strtoupper(substr(bin2hex(random_bytes(6)), 0, 12));
                fbv2_lti_sql('INSERT INTO fbv2_courses (owner_netid, title, description, join_code) VALUES (?, ?, "Canvas-linked course", ?)', 'sss', [$netid, mb_substr($title, 0, 191), $code]);
                $courseId = (int) $db->insert_id;
            } else {
                $courseId = filter_var($selected, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$courseId || !fbv2_lti_one('SELECT c.id FROM fbv2_courses c INNER JOIN fbv2_course_memberships m ON m.course_id = c.id AND m.netid = ? AND m.role IN ("owner", "teacher") LEFT JOIN fbv2_lti_courses l ON l.course_id = c.id WHERE c.id = ? AND c.is_active = 1 AND l.id IS NULL', 'si', [$netid, $courseId])) throw new RuntimeException('Choose an available course you teach.');
            }
            $nrps = $claims['https://purl.imsglobal.org/spec/lti-nrps/claim/namesroleservice'] ?? [];
            $nrpsUrl = is_array($nrps) ? trim((string) ($nrps['context_memberships_url'] ?? '')) : '';
            if ($nrpsUrl !== '' && !fbv2_lti_canvas_url($nrpsUrl)) $nrpsUrl = '';
            fbv2_lti_sql('INSERT INTO fbv2_lti_courses (course_id, issuer, deployment_id, context_id, title, nrps_url) VALUES (?, ?, ?, ?, ?, ?)', 'isssss', [$courseId, fbv2_lti_config('issuer'), fbv2_lti_config('deployment_id'), $contextId, mb_substr($title, 0, 255), $nrpsUrl ?: null]);
            fbv2_lti_membership($courseId, $netid, 'teacher');
            $db->commit();
            unset($_SESSION['fbv2_lti_pending'], $_SESSION['fbv2_lti_link_csrf']);
            $link = fbv2_lti_course_link($claims);
            if (!$link) throw new RuntimeException('Course link could not be loaded.');
            fbv2_lti_finish_launch($claims, $netid, 'teacher', $link);
        } catch (Throwable $error) {
            try { $db->rollback(); } catch (Throwable) {}
            fbv2_lti_error($error instanceof mysqli_sql_exception ? 'The course could not be connected. Reopen it from Canvas and try again.' : $error->getMessage(), 409);
        }
    }
    $_SESSION['fbv2_lti_link_csrf'] = fbv2_lti_b64(random_bytes(24));
    $courses = fbv2_lti_all('SELECT c.id, c.title FROM fbv2_courses c INNER JOIN fbv2_course_memberships m ON m.course_id = c.id AND m.netid = ? AND m.role IN ("owner", "teacher") LEFT JOIN fbv2_lti_courses l ON l.course_id = c.id WHERE c.is_active = 1 AND l.id IS NULL ORDER BY c.title', 's', [$netid]);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Connect Canvas course</title><link rel="stylesheet" href="/shared-ui/theme.css"><main style="max-width:42rem;margin:3rem auto;padding:1rem"><h1>Connect ' . fbv2_lti_h($title) . '</h1><p>Choose an existing Fluency Builder course or create a new one for this Canvas course.</p><form method="post"><input type="hidden" name="csrf" value="' . fbv2_lti_h($_SESSION['fbv2_lti_link_csrf']) . '"><label for="course_id">Fluency Builder course</label><select id="course_id" name="course_id" required><option value="new">Create a new course</option>';
    foreach ($courses as $course) echo '<option value="' . (int) $course['id'] . '">' . fbv2_lti_h((string) $course['title']) . '</option>';
    echo '</select><p><button class="btn-byu" type="submit">Connect course</button></p></form></main></html>';
    exit;
}

function fbv2_lti_deep_link(): never
{
    $context = $_SESSION['fbv2_lti_deep_link'] ?? null;
    $user = (string) (fbv2_user()['netid'] ?? '');
    $courseId = is_array($context) ? (int) ($context['course_id'] ?? 0) : 0;
    if (!$courseId || (int) ($context['issued_at'] ?? 0) < time() - 900 || $user === '') fbv2_lti_error('Open the assignment picker again from Canvas.', 403);
    if (!fbv2_lti_one('SELECT id FROM fbv2_course_memberships WHERE course_id = ? AND netid = ? AND role IN ("owner", "teacher")', 'is', [$courseId, $user])) fbv2_lti_error('Only a course teacher may select assignments.', 403);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals((string) ($_SESSION['fbv2_lti_deep_csrf'] ?? ''), (string) ($_POST['csrf'] ?? ''))) fbv2_lti_error('Assignment selection expired.', 403);
        $id = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $assignment = $id ? fbv2_lti_one('SELECT id, title FROM fbv2_assignments WHERE id = ? AND course_id = ? AND status = "published"', 'ii', [$id, $courseId]) : null;
        if (!$assignment) fbv2_lti_error('Choose a published assignment in this course.', 400);
        $now = time();
        $content = [
            'type' => 'ltiResourceLink', 'title' => (string) $assignment['title'],
            'url' => rtrim(fbv2_base_url(), '/') . '/lti/launch.php?assignment_id=' . $id,
            'custom' => ['assignment_id' => (string) $id],
            'https://canvas.instructure.com/lti/preserveExistingAssignmentName' => true,
        ];
        $claims = [
            'iss' => fbv2_lti_config('client_id'), 'aud' => fbv2_lti_config('issuer'),
            'iat' => $now, 'exp' => $now + 300, 'nonce' => fbv2_lti_b64(random_bytes(16)),
            'https://purl.imsglobal.org/spec/lti/claim/deployment_id' => fbv2_lti_config('deployment_id'),
            'https://purl.imsglobal.org/spec/lti/claim/message_type' => 'LtiDeepLinkingResponse',
            'https://purl.imsglobal.org/spec/lti/claim/version' => '1.3.0',
            'https://purl.imsglobal.org/spec/lti-dl/claim/content_items' => [$content],
        ];
        if ($context['data'] !== null) $claims['https://purl.imsglobal.org/spec/lti-dl/claim/data'] = $context['data'];
        $jwt = fbv2_lti_sign($claims);
        $return = (string) $context['return_url'];
        unset($_SESSION['fbv2_lti_deep_link'], $_SESSION['fbv2_lti_deep_csrf']);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Return to Canvas</title><form id="return" method="post" action="' . fbv2_lti_h($return) . '"><input type="hidden" name="JWT" value="' . fbv2_lti_h($jwt) . '"><button type="submit">Return assignment to Canvas</button></form><script>document.getElementById("return").submit();</script></html>';
        exit;
    }
    $_SESSION['fbv2_lti_deep_csrf'] = fbv2_lti_b64(random_bytes(24));
    $assignments = fbv2_lti_all('SELECT id, title FROM fbv2_assignments WHERE course_id = ? AND status = "published" ORDER BY created_at DESC', 'i', [$courseId]);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Choose assignment</title><link rel="stylesheet" href="/shared-ui/theme.css"><main style="max-width:42rem;margin:3rem auto;padding:1rem"><h1>Choose a Fluency Builder assignment</h1><p>Canvas will keep its own points and due date. One bundle returns one grade.</p><form method="post"><input type="hidden" name="csrf" value="' . fbv2_lti_h($_SESSION['fbv2_lti_deep_csrf']) . '"><label for="assignment_id">Assignment</label><select id="assignment_id" name="assignment_id" required>';
    foreach ($assignments as $assignment) echo '<option value="' . (int) $assignment['id'] . '">' . fbv2_lti_h((string) $assignment['title']) . '</option>';
    echo '</select><p><button class="btn-byu" type="submit"' . (!$assignments ? ' disabled' : '') . '>Use in Canvas</button></p></form></main></html>';
    exit;
}

function fbv2_lti_token(string $scope): string
{
    $url = fbv2_lti_config('token_url');
    if (!fbv2_lti_canvas_url($url)) throw new RuntimeException('Canvas token URL is invalid.');
    $now = time();
    $assertion = fbv2_lti_sign([
        'iss' => fbv2_lti_config('client_id'), 'sub' => fbv2_lti_config('client_id'),
        'aud' => $url, 'iat' => $now, 'exp' => $now + 300,
        'jti' => fbv2_lti_b64(random_bytes(24)),
    ]);
    $body = http_build_query([
        'grant_type' => 'client_credentials',
        'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
        'client_assertion' => $assertion,
        'scope' => $scope,
    ], '', '&', PHP_QUERY_RFC3986);
    $response = fbv2_lti_http('POST', $url, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $body);
    $decoded = json_decode($response['body'], true);
    $token = is_array($decoded) ? trim((string) ($decoded['access_token'] ?? '')) : '';
    if ($response['status'] !== 200 || $token === '') throw new RuntimeException('Canvas service authorization failed (HTTP ' . $response['status'] . ').');
    return $token;
}

function fbv2_lti_queue_grade(int $assignmentId, string $netid, float $percent): void
{
    $percent = max(0.0, min(100.0, $percent));
    $links = fbv2_lti_all('SELECT a.id, a.lineitem_url, c.issuer, c.deployment_id FROM fbv2_lti_assignments a INNER JOIN fbv2_lti_courses c ON c.course_id = a.course_id WHERE a.assignment_id = ? AND a.lineitem_url IS NOT NULL AND a.lineitem_url <> ""', 'i', [$assignmentId]);
    foreach ($links as $link) {
        $identity = fbv2_lti_one('SELECT subject FROM fbv2_lti_users WHERE issuer = ? AND deployment_id = ? AND netid = ?', 'sss', [$link['issuer'], $link['deployment_id'], $netid]);
        if (!$identity) continue;
        $subject = (string) $identity['subject'];
        $existing = fbv2_lti_one('SELECT id, grade_pct, status FROM fbv2_lti_grade_queue WHERE assignment_link_id = ? AND subject = ?', 'is', [(int) $link['id'], $subject]);
        if ($existing && (float) $existing['grade_pct'] >= $percent && $existing['status'] === 'sent') continue;
        if ($existing) {
            fbv2_lti_sql('UPDATE fbv2_lti_grade_queue SET grade_pct = GREATEST(grade_pct, ?), status = "pending", attempts = 0, last_error = NULL WHERE id = ?', 'di', [$percent, (int) $existing['id']]);
            $queueId = (int) $existing['id'];
        } else {
            fbv2_lti_sql('INSERT INTO fbv2_lti_grade_queue (assignment_link_id, subject, netid, grade_pct) VALUES (?, ?, ?, ?)', 'issd', [(int) $link['id'], $subject, $netid, $percent]);
            $queueId = (int) fbv2_db()->insert_id;
        }
        try { fbv2_lti_send_grade($queueId); } catch (Throwable) { /* Queue retains the failure for retry. */ }
    }
}

function fbv2_lti_send_grade(int $queueId): bool
{
    $row = fbv2_lti_one('SELECT q.*, a.lineitem_url FROM fbv2_lti_grade_queue q INNER JOIN fbv2_lti_assignments a ON a.id = q.assignment_link_id WHERE q.id = ?', 'i', [$queueId]);
    if (!$row || !$row['lineitem_url'] || !fbv2_lti_canvas_url((string) $row['lineitem_url'])) return false;
    $lineitem = rtrim((string) $row['lineitem_url'], '/');
    $url = $lineitem . '/scores';
    $error = '';
    $status = 0;
    try {
        $token = fbv2_lti_token('https://purl.imsglobal.org/spec/lti-ags/scope/score');
        $body = (string) json_encode([
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'scoreGiven' => (float) $row['grade_pct'],
            'scoreMaximum' => 100,
            'activityProgress' => 'Completed',
            'gradingProgress' => 'FullyGraded',
            'userId' => (string) $row['subject'],
        ], JSON_UNESCAPED_SLASHES);
        $response = fbv2_lti_http('POST', $url, [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/vnd.ims.lis.v1.score+json',
            'Accept: application/json',
        ], $body);
        $status = (int) $response['status'];
        if ($status < 200 || $status >= 300) $error = $response['error'] ?: 'Canvas rejected the grade (HTTP ' . $status . ').';
    } catch (Throwable $failure) {
        $error = $failure->getMessage();
    }
    $delivered = $error === '';
    $updated = fbv2_lti_sql('UPDATE fbv2_lti_grade_queue SET status = ?, attempts = attempts + 1, last_http_status = ?, last_error = ?, last_attempt_at = UTC_TIMESTAMP(), sent_at = CASE WHEN ? = "sent" THEN UTC_TIMESTAMP() ELSE sent_at END WHERE id = ? AND grade_pct = ?', 'sissid', [$delivered ? 'sent' : 'failed', $status ?: null, $error ?: null, $delivered ? 'sent' : 'failed', $queueId, (float) $row['grade_pct']]);
    if ($updated->affected_rows === 0) return false; // A newer best grade is waiting.
    return $delivered;
}

function fbv2_lti_retry_grades(int $limit = 20): array
{
    $limit = max(1, min(100, $limit));
    $rows = fbv2_lti_all('SELECT id FROM fbv2_lti_grade_queue WHERE status IN ("pending", "failed") AND attempts < 8 AND (last_attempt_at IS NULL OR last_attempt_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)) ORDER BY updated_at ASC LIMIT ' . $limit);
    $success = 0;
    foreach ($rows as $row) if (fbv2_lti_send_grade((int) $row['id'])) $success++;
    return ['tried' => count($rows), 'sent' => $success];
}

function fbv2_lti_grade_status(int $courseId): array
{
    return fbv2_lti_all('SELECT q.netid, q.grade_pct, q.status, q.attempts, q.last_error, q.last_attempt_at, q.sent_at, a.assignment_id FROM fbv2_lti_grade_queue q INNER JOIN fbv2_lti_assignments a ON a.id = q.assignment_link_id WHERE a.course_id = ? ORDER BY q.updated_at DESC LIMIT 200', 'i', [$courseId]);
}

function fbv2_lti_membership_changes(array $linkedMembers, array $members): array
{
    $remove = [];
    $roles = [];
    foreach ($linkedMembers as $linkedMember) {
        $subject = (string) $linkedMember['subject'];
        $id = (int) $linkedMember['id'];
        if (!isset($members[$subject])) {
            $remove[] = $id;
        } elseif ((string) $linkedMember['role'] !== (string) $members[$subject]['role']) {
            $roles[$id] = (string) $members[$subject]['role'];
        }
    }
    return ['remove' => $remove, 'roles' => $roles];
}

function fbv2_lti_sync_roster(int $courseId): array
{
    $link = fbv2_lti_one('SELECT * FROM fbv2_lti_courses WHERE course_id = ?', 'i', [$courseId]);
    if (!$link || !fbv2_lti_canvas_url((string) ($link['nrps_url'] ?? ''))) throw new RuntimeException('Canvas roster service is unavailable for this course.');
    $token = fbv2_lti_token('https://purl.imsglobal.org/spec/lti-nrps/scope/contextmembership.readonly');
    $url = (string) $link['nrps_url'];
    $visited = [];
    $members = [];
    while ($url !== '' && count($visited) < 20) {
        if (!fbv2_lti_canvas_url($url) || isset($visited[$url])) throw new RuntimeException('Canvas roster pagination is invalid.');
        $visited[$url] = true;
        $response = fbv2_lti_http('GET', $url, ['Authorization: Bearer ' . $token, 'Accept: application/vnd.ims.lti-nrps.v2.membershipcontainer+json']);
        if ($response['status'] !== 200) throw new RuntimeException('Canvas roster request failed (HTTP ' . $response['status'] . ').');
        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded) || !is_array($decoded['members'] ?? null)) throw new RuntimeException('Canvas roster response was invalid.');
        foreach ($decoded['members'] as $member) {
            if (!is_array($member)) continue;
            $subject = trim((string) ($member['user_id'] ?? ''));
            if ($subject === '') continue;
            try {
                $role = fbv2_lti_role(['https://purl.imsglobal.org/spec/lti/claim/roles' => $member['roles'] ?? []]);
            } catch (RuntimeException) {
                continue; // Canvas may also list observers and designers.
            }
            $members[$subject] = [
                'subject' => $subject, 'role' => $role,
                'display_name' => mb_substr(trim((string) ($member['name'] ?? '')), 0, 255),
                'email' => mb_substr(trim((string) ($member['email'] ?? '')), 0, 255),
            ];
        }
        if (count($members) > 5000) throw new RuntimeException('Canvas roster is larger than the supported sync limit.');
        $next = '';
        foreach ($response['headers'] as $line) {
            if (stripos($line, 'Link:') !== 0) continue;
            if (preg_match('/<([^>]+)>;\s*rel="?next"?/i', substr($line, 5), $match)) { $next = $match[1]; break; }
        }
        $url = $next;
    }
    if ($url !== '') throw new RuntimeException('Canvas roster has too many pages.');
    $db = fbv2_db();
    $db->begin_transaction();
    try {
        fbv2_lti_sql('UPDATE fbv2_lti_roster SET active = 0 WHERE course_id = ?', 'i', [$courseId]);
        foreach ($members as $member) {
            fbv2_lti_sql('INSERT INTO fbv2_lti_roster (course_id, subject, role, display_name, email, active, last_seen_at) VALUES (?, ?, ?, ?, ?, 1, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE role = VALUES(role), display_name = VALUES(display_name), email = VALUES(email), active = 1, last_seen_at = UTC_TIMESTAMP()', 'issss', [$courseId, $member['subject'], $member['role'], $member['display_name'] ?: null, $member['email'] ?: null]);
        }
        // Revocation happens only after every NRPS page has been fetched and
        // parsed. Local owner/co-teacher memberships are never removed here.
        $linkedMembers = fbv2_lti_all('SELECT m.id, m.role, u.subject FROM fbv2_course_memberships m INNER JOIN fbv2_lti_users u ON u.netid = m.netid AND u.issuer = ? AND u.deployment_id = ? WHERE m.course_id = ? AND m.source = "canvas"', 'ssi', [(string) $link['issuer'], (string) $link['deployment_id'], $courseId]);
        $changes = fbv2_lti_membership_changes($linkedMembers, $members);
        foreach ($changes['remove'] as $membershipId) fbv2_lti_sql('DELETE FROM fbv2_course_memberships WHERE id = ? AND source = "canvas"', 'i', [$membershipId]);
        foreach ($changes['roles'] as $membershipId => $newRole) fbv2_lti_sql('UPDATE fbv2_course_memberships SET role = ? WHERE id = ? AND source = "canvas"', 'si', [$newRole, $membershipId]);
        fbv2_lti_sql('UPDATE fbv2_lti_courses SET last_roster_sync_at = UTC_TIMESTAMP(), last_roster_error = NULL WHERE course_id = ?', 'i', [$courseId]);
        $db->commit();
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
    return ['count' => count($members), 'synced_at' => gmdate('c')];
}

function fbv2_lti_roster(int $courseId): array
{
    return fbv2_lti_all('SELECT r.subject, r.role, r.display_name, r.email, r.active, u.netid FROM fbv2_lti_roster r LEFT JOIN fbv2_lti_courses c ON c.course_id = r.course_id LEFT JOIN fbv2_lti_users u ON u.issuer = c.issuer AND u.deployment_id = c.deployment_id AND u.subject = r.subject WHERE r.course_id = ? ORDER BY r.role, r.display_name', 'i', [$courseId]);
}

function fbv2_lti_csrf(): string
{
    if (!isset($_SESSION['fbv2_lti_csrf'])) $_SESSION['fbv2_lti_csrf'] = fbv2_lti_b64(random_bytes(24));
    return (string) $_SESSION['fbv2_lti_csrf'];
}
