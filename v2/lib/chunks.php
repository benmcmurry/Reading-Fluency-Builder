<?php
declare(strict_types=1);

/**
 * Chunk boundaries are one-based word indexes. The displayed strings are
 * sliced from the original bytes, so AI output can never change the reading.
 */
function fbv2_chunk_words(string $text): array
{
    $matched = preg_match_all('/\S+/u', $text, $matches, PREG_OFFSET_CAPTURE);
    if ($matched === false) {
        throw new InvalidArgumentException('Reading text must be valid UTF-8.');
    }
    return $matches[0] ?? [];
}

function fbv2_chunk_valid_boundaries(array $boundaries, int $wordCount, int $maxSize = 20): bool
{
    if ($wordCount === 0) {
        return $boundaries === [];
    }
    if ($boundaries === [] || count($boundaries) > $wordCount) {
        return false;
    }
    $previous = 0;
    foreach ($boundaries as $boundary) {
        if (!is_int($boundary) || $boundary <= $previous || $boundary > $wordCount || $boundary - $previous > $maxSize) {
            return false;
        }
        $previous = $boundary;
    }
    return $previous === $wordCount;
}

function fbv2_chunk_strings(string $text, array $words, array $boundaries): array
{
    $chunks = [];
    $cursor = 0;
    foreach ($boundaries as $boundary) {
        $end = $boundary < count($words) ? (int) $words[$boundary][1] : strlen($text);
        $chunks[] = substr($text, $cursor, $end - $cursor);
        $cursor = $end;
    }
    if (implode('', $chunks) !== $text) {
        throw new RuntimeException('Chunk boundaries did not preserve the passage.');
    }
    return $chunks;
}

function fbv2_chunk_local_boundaries(array $words): array
{
    $boundaries = [];
    $start = 0;
    foreach ($words as $index => $word) {
        $position = $index + 1;
        $length = $position - $start;
        $token = (string) $word[0];
        $punctuation = preg_match('/[,;:.!?][\p{Pf}\p{Pe}"\x{2019}]*$/u', $token) === 1;
        $sentenceEnd = preg_match('/[.!?][\p{Pf}\p{Pe}"\x{2019}]*$/u', $token) === 1;
        $shortDiscourse = $length >= 2 && $length <= 3 && $punctuation;
        if (($sentenceEnd && $length >= 2) || ($punctuation && $length >= 4) || $shortDiscourse || $length >= 9) {
            $boundaries[] = $position;
            $start = $position;
        }
    }
    if ($words !== [] && ($boundaries === [] || end($boundaries) !== count($words))) {
        $boundaries[] = count($words);
    }
    return $boundaries;
}

function fbv2_chunk_env(string $key, string $default = ''): string
{
    if (function_exists('fbv2_env')) {
        return (string) fbv2_env($key, $default);
    }
    $value = getenv($key);
    return $value === false ? $default : trim((string) $value);
}

function fbv2_chunk_setting(string $key, string $default): string
{
    try {
        $db = fbv2_db();
        $query = $db->prepare('SELECT setting_value FROM fbv2_settings WHERE setting_key = ? LIMIT 1');
        $query->bind_param('s', $key);
        $query->execute();
        $row = $query->get_result()->fetch_assoc();
        return is_array($row) && isset($row['setting_value']) ? (string) $row['setting_value'] : $default;
    } catch (mysqli_sql_exception $error) {
        return $default;
    }
}

/** @return array{status:int,body:array|null} */
function fbv2_chunk_http(string $url, ?array $payload = null, array $headers = []): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'body' => null];
    }
    $handle = curl_init($url);
    if ($handle === false) {
        return ['status' => 0, 'body' => null];
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
    ];
    if ($payload !== null) {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $encoded;
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }
    curl_setopt_array($handle, $options);
    $raw = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    $body = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'body' => is_array($body) ? $body : null];
}

function fbv2_chunk_free_router_model(string $apiKey): ?string
{
    static $selected = null;
    static $checked = false;
    if ($checked) {
        return $selected;
    }
    $checked = true;
    $response = fbv2_chunk_http('https://openrouter.ai/api/v1/models', null, ['Authorization: Bearer ' . $apiKey]);
    if ($response['status'] !== 200 || !isset($response['body']['data']) || !is_array($response['body']['data'])) {
        return null;
    }
    $requested = fbv2_chunk_env('FBV2_OPENROUTER_FREE_MODEL');
    $candidates = [];
    foreach ($response['body']['data'] as $model) {
        if (!is_array($model)) {
            continue;
        }
        $id = (string) ($model['id'] ?? '');
        $pricing = $model['pricing'] ?? [];
        $params = $model['supported_parameters'] ?? [];
        $outputModes = $model['architecture']['output_modalities'] ?? ['text'];
        if ($id === '' || !str_ends_with($id, ':free') || !is_array($pricing)
            || (float) ($pricing['prompt'] ?? 1) !== 0.0
            || (float) ($pricing['completion'] ?? 1) !== 0.0
            || !is_array($params)
            || !is_array($outputModes) || !in_array('text', $outputModes, true)
            || (!in_array('structured_outputs', $params, true) && !in_array('response_format', $params, true))) {
            continue;
        }
        if ($requested !== '' && $id !== $requested) {
            continue;
        }
        $candidates[] = ['id' => $id, 'context' => (int) ($model['context_length'] ?? 0)];
    }
    usort($candidates, static function (array $a, array $b): int {
        return ($b['context'] <=> $a['context']) ?: strcmp($a['id'], $b['id']);
    });
    $selected = $candidates[0]['id'] ?? null;
    return $selected;
}

/**
 * Reserve a conservative maximum before calling OpenAI. A named MySQL lock
 * serializes concurrent reservations; unconfirmed calls retain their reserve.
 */
function fbv2_chunk_reserve_openai(string $model): ?int
{
    $db = fbv2_db();
    $month = gmdate('Y-m');
    $lockName = 'fbv2-ai-budget-' . $month;
    $lock = $db->prepare('SELECT GET_LOCK(?, 5) AS acquired');
    $lock->bind_param('s', $lockName);
    $lock->execute();
    $acquired = (int) ($lock->get_result()->fetch_assoc()['acquired'] ?? 0);
    if ($acquired !== 1) {
        return null;
    }
    try {
        $start = $month . '-01 00:00:00';
        $next = (new DateTimeImmutable($start, new DateTimeZone('UTC')))
            ->modify('first day of next month')
            ->format('Y-m-d H:i:s');
        $query = $db->prepare("SELECT COALESCE(SUM(COALESCE(actual_usd, reservation_usd)), 0) AS used_usd FROM fbv2_ai_usage WHERE provider = 'openai' AND created_at >= ? AND created_at < ?");
        $query->bind_param('ss', $start, $next);
        $query->execute();
        $used = (float) ($query->get_result()->fetch_assoc()['used_usd'] ?? 0);
        $cap = max(0.0, (float) fbv2_chunk_setting('ai_openai_monthly_cap_usd', fbv2_chunk_env('FBV2_OPENAI_MONTHLY_CAP_USD', '10')));
        $reserve = 0.05;
        if ($used + $reserve > $cap + 0.000001) {
            return null;
        }
        $insert = $db->prepare("INSERT INTO fbv2_ai_usage (provider, model, reservation_usd, actual_usd, status, created_at) VALUES ('openai', ?, ?, NULL, 'reserved', UTC_TIMESTAMP())");
        $insert->bind_param('sd', $model, $reserve);
        $insert->execute();
        return (int) $db->insert_id;
    } finally {
        $release = $db->prepare('SELECT RELEASE_LOCK(?)');
        $release->bind_param('s', $lockName);
        $release->execute();
    }
}

function fbv2_chunk_finish_openai(int $usageId, ?array $usage, bool $valid): void
{
    $db = fbv2_db();
    $actual = null;
    if (is_array($usage)) {
        $input = max(0, (int) ($usage['prompt_tokens'] ?? 0));
        $output = max(0, (int) ($usage['completion_tokens'] ?? 0));
        if ($input > 0 || $output > 0) {
            $inputRate = max(0.0, (float) fbv2_chunk_env('FBV2_OPENAI_INPUT_USD_PER_M', '0.40'));
            $outputRate = max(0.0, (float) fbv2_chunk_env('FBV2_OPENAI_OUTPUT_USD_PER_M', '1.60'));
            $actual = max(0.000001, 1.5 * (($input * $inputRate + $output * $outputRate) / 1000000));
        }
    }
    $status = $valid ? 'completed' : 'failed';
    $update = $db->prepare('UPDATE fbv2_ai_usage SET actual_usd = ?, status = ? WHERE id = ?');
    $update->bind_param('dsi', $actual, $status, $usageId);
    $update->execute();
}

/** @return array{boundaries:array<int>|null,provider:string,model:string} */
function fbv2_chunk_ai_boundaries(string $text, int $wordCount): array
{
    $schema = [
        'name' => 'reading_chunks',
        'strict' => true,
        'schema' => [
            'type' => 'object',
            'properties' => ['boundaries' => ['type' => 'array', 'items' => ['type' => 'integer']]],
            'required' => ['boundaries'],
            'additionalProperties' => false,
        ],
    ];
    $messages = [
        ['role' => 'system', 'content' => 'Divide English reading text into natural grammatical and semantic phrases. Keep discourse phrases such as "For example," together. Return only one-based word indexes after which each chunk ends. Use roughly 2 to 10 words per chunk, rarely more than 16. Do not omit words. The final boundary must equal the word count.'],
        ['role' => 'user', 'content' => "Word count: {$wordCount}\nText:\n{$text}"],
    ];
    $payload = [
        'messages' => $messages,
        'temperature' => 0,
        'max_tokens' => 1500,
        'response_format' => ['type' => 'json_schema', 'json_schema' => $schema],
    ];
    $preferred = fbv2_chunk_setting('ai_provider', 'openrouter');
    $routerKey = fbv2_chunk_env('FBV2_OPENROUTER_API_KEY', fbv2_chunk_env('OPENROUTER_API_KEY'));
    if ($routerKey !== '' && $preferred !== 'openai') {
        $routerModel = fbv2_chunk_free_router_model($routerKey);
        if ($routerModel !== null) {
            $routerPayload = $payload;
            $routerPayload['model'] = $routerModel;
            $routerPayload['provider'] = ['require_parameters' => true];
            $result = fbv2_chunk_http('https://openrouter.ai/api/v1/chat/completions', $routerPayload, ['Authorization: Bearer ' . $routerKey]);
            $boundaries = fbv2_chunk_decode_boundaries($result, $wordCount);
            if ($boundaries !== null) {
                return ['boundaries' => $boundaries, 'provider' => 'openrouter', 'model' => $routerModel];
            }
        }
    }
    $openaiKey = fbv2_chunk_env('FBV2_OPENAI_API_KEY', fbv2_chunk_env('OPENAI_API_KEY'));
    if ($openaiKey !== '') {
        $model = fbv2_chunk_env('FBV2_OPENAI_MODEL', 'gpt-4.1-mini');
        $usageId = fbv2_chunk_reserve_openai($model);
        if ($usageId !== null) {
            $openaiPayload = $payload;
            $openaiPayload['model'] = $model;
            $result = fbv2_chunk_http('https://api.openai.com/v1/chat/completions', $openaiPayload, ['Authorization: Bearer ' . $openaiKey]);
            $boundaries = fbv2_chunk_decode_boundaries($result, $wordCount);
            fbv2_chunk_finish_openai($usageId, $result['body']['usage'] ?? null, $boundaries !== null);
            if ($boundaries !== null) {
                return ['boundaries' => $boundaries, 'provider' => 'openai', 'model' => $model];
            }
        }
    }
    return ['boundaries' => null, 'provider' => 'local', 'model' => 'rules-v1'];
}

function fbv2_chunk_decode_boundaries(array $result, int $wordCount): ?array
{
    if ($result['status'] < 200 || $result['status'] >= 300) {
        return null;
    }
    $content = $result['body']['choices'][0]['message']['content'] ?? null;
    if (!is_string($content)) {
        return null;
    }
    $decoded = json_decode($content, true);
    $boundaries = is_array($decoded) ? ($decoded['boundaries'] ?? null) : null;
    return is_array($boundaries) && fbv2_chunk_valid_boundaries($boundaries, $wordCount) ? $boundaries : null;
}

/**
 * @return array{chunks:array<int,string>,boundaries:array<int,int>,provider:string,model:string,cached:bool}
 */
function fbv2_chunks_for_text(string $text, string $cacheKey, bool $allowExternal = false): array
{
    $words = fbv2_chunk_words($text);
    $total = count($words);
    if ($total === 0) {
        return ['chunks' => [], 'boundaries' => [], 'provider' => 'local', 'model' => 'rules-v1', 'cached' => false];
    }
    if ($total > 5000) {
        $allowExternal = false;
    }
    $versionId = preg_match('/^(?:version|text-version):(\d+)$/', $cacheKey, $match) === 1 ? (int) $match[1] : null;
    $cacheKey = substr(hash('sha256', $cacheKey), 0, 64);
    $textHash = hash('sha256', $text);
    $db = fbv2_db();
    $lookup = $db->prepare('SELECT boundaries_json, provider, model FROM fbv2_chunk_cache WHERE cache_key = ? AND text_hash = ? LIMIT 1');
    $lookup->bind_param('ss', $cacheKey, $textHash);
    $lookup->execute();
    $cached = $lookup->get_result()->fetch_assoc();
    if (is_array($cached)) {
        $boundaries = json_decode((string) $cached['boundaries_json'], true);
        if (is_array($boundaries) && fbv2_chunk_valid_boundaries($boundaries, $total)) {
            return [
                'chunks' => fbv2_chunk_strings($text, $words, $boundaries),
                'boundaries' => $boundaries,
                'provider' => (string) $cached['provider'],
                'model' => (string) $cached['model'],
                'cached' => true,
            ];
        }
    }
    $boundaries = [];
    $providers = [];
    $models = [];
    for ($start = 0; $start < $total; $start += 600) {
        $slice = array_slice($words, $start, 600);
        $last = $start + count($slice);
        $fromByte = (int) $words[$start][1];
        $toByte = $last < $total ? (int) $words[$last][1] : strlen($text);
        $blockText = substr($text, $fromByte, $toByte - $fromByte);
        $candidate = ['boundaries' => null, 'provider' => 'local', 'model' => 'rules-v1'];
        if ($allowExternal && strlen($blockText) <= 12000) {
            $candidate = fbv2_chunk_ai_boundaries($blockText, count($slice));
        }
        $local = $candidate['boundaries'] ?? fbv2_chunk_local_boundaries($slice);
        foreach ($local as $boundary) {
            $boundaries[] = $start + $boundary;
        }
        $providers[$candidate['provider']] = true;
        $models[$candidate['model']] = true;
    }
    if (!fbv2_chunk_valid_boundaries($boundaries, $total)) {
        $boundaries = fbv2_chunk_local_boundaries($words);
        $providers = ['local' => true];
        $models = ['rules-v1' => true];
    }
    $provider = implode('+', array_keys($providers));
    $model = implode('+', array_keys($models));
    $encoded = json_encode($boundaries, JSON_THROW_ON_ERROR);
    $save = $db->prepare('INSERT INTO fbv2_chunk_cache (cache_key, text_version_id, text_hash, boundaries_json, provider, model, created_at) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE text_version_id = VALUES(text_version_id), text_hash = VALUES(text_hash), boundaries_json = VALUES(boundaries_json), provider = VALUES(provider), model = VALUES(model), created_at = UTC_TIMESTAMP()');
    $save->bind_param('sissss', $cacheKey, $versionId, $textHash, $encoded, $provider, $model);
    $save->execute();
    return [
        'chunks' => fbv2_chunk_strings($text, $words, $boundaries),
        'boundaries' => $boundaries,
        'provider' => $provider,
        'model' => $model,
        'cached' => false,
    ];
}
