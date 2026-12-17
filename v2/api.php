<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/chunks.php';
require_once __DIR__ . '/lib/lti.php';
$user = fbv2_require_user();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fbv2_json(['error' => 'Method not allowed.'], 405);
}
try {
    fbv2_check_csrf();
    $input = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($input)) {
        fbv2_json(['error' => 'Invalid request.'], 400);
    }
    $netid = $user['netid'];
    $action = (string) ($input['action'] ?? '');
    if ($action === 'attempt') {
        $assignmentId = isset($input['assignment_id']) ? (int) $input['assignment_id'] : null;
        $itemId = isset($input['item_id']) ? (int) $input['item_id'] : null;
        $versionId = (int) ($input['version_id'] ?? 0);
        $activity = (string) ($input['activity'] ?? '');
        $attemptId = fbv2_record_attempt($netid, $assignmentId, $itemId, $versionId, $activity, $input);
        $attempt = fbv2_row('SELECT activity, duration_ms, wpm, target_wpm, score_pct, quiz_correct, quiz_total, completed_at FROM fbv2_attempts WHERE id = ?', [$attemptId]);
        $progress = null;
        if ($assignmentId !== null) {
            $progress = fbv2_assignment_grade($assignmentId, $netid);
            if ($progress['complete']) {
                fbv2_lti_queue_grade($assignmentId, $netid, (float) $progress['grade_pct']);
            }
        }
        fbv2_json(['ok' => true, 'attempt' => $attempt, 'progress' => $progress]);
    }
    if ($action === 'chunks') {
        $versionId = (int) ($input['version_id'] ?? 0);
        $version = fbv2_text_version($versionId);
        fbv2_require($version && fbv2_can_view_version($versionId, $netid), 'Passage unavailable.');
        $body = (string) $version['body'];
        $words = fbv2_chunk_words($body);
        $saved = $version['chunks_json'];
        if (empty($input['regenerate']) && is_array($saved) && fbv2_chunk_valid_boundaries($saved, count($words))) {
            fbv2_json(['chunks' => fbv2_chunk_strings($body, $words, $saved), 'provider' => 'teacher-reviewed', 'cached' => true]);
        }
        if (!empty($input['regenerate'])) {
            fbv2_require($version['owner_netid'] === $netid, 'Only the owner can regenerate chunks.');
            $hash = hash('sha256', 'version:' . $versionId);
            fbv2_sql('DELETE FROM fbv2_chunk_cache WHERE cache_key = ?', [$hash]);
        }
        $consent = !empty($input['consent']);
        if ($consent) {
            $hash = hash('sha256', 'version:' . $versionId);
            fbv2_sql("DELETE FROM fbv2_chunk_cache WHERE cache_key = ? AND provider = 'local'", [$hash]);
        }
        $result = fbv2_chunks_for_text($body, 'version:' . $versionId, $consent);
        fbv2_json(['chunks' => $result['chunks'], 'provider' => $result['provider'], 'cached' => $result['cached']]);
    }
    if ($action === 'save_chunks') {
        $versionId = (int) ($input['version_id'] ?? 0);
        $version = fbv2_text_version($versionId);
        fbv2_require($version && $version['owner_netid'] === $netid && $version['kind'] === 'teacher', 'Only the passage owner can edit assigned chunks.');
        $chunks = $input['chunks'] ?? null;
        fbv2_require(is_array($chunks) && $chunks !== [] && count($chunks) <= 10000, 'Enter one or more chunks.');
        $original = array_map(static fn($match) => (string) $match[0], fbv2_chunk_words((string) $version['body']));
        $submitted = [];
        $boundaries = [];
        foreach ($chunks as $chunk) {
            fbv2_require(is_string($chunk) && trim($chunk) !== '', 'Remove empty chunks.');
            foreach (fbv2_chunk_words($chunk) as $word) {
                $submitted[] = (string) $word[0];
            }
            $boundaries[] = count($submitted);
        }
        fbv2_require($submitted === $original && fbv2_chunk_valid_boundaries($boundaries, count($original)), 'Keep every word and punctuation mark in its original order, with no more than 20 words per chunk.');
        $inUse = fbv2_row('SELECT id FROM fbv2_assignment_items WHERE text_version_id = ? LIMIT 1', [$versionId]);
        if ($inUse) {
            $versionId = fbv2_insert_version((int) $version['text_id'], $netid, (string) $version['title'], (string) $version['body'], (string) ($version['source'] ?? ''), (array) $version['quiz_json'], (array) $version['vocab_json']);
        }
        fbv2_sql('UPDATE fbv2_text_versions SET chunks_json = ? WHERE id = ?', [json_encode($boundaries, JSON_THROW_ON_ERROR), $versionId]);
        fbv2_json(['ok' => true, 'version_id' => $versionId]);
    }
    fbv2_json(['error' => 'Unknown action.'], 400);
} catch (DomainException | InvalidArgumentException $e) {
    fbv2_json(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('Fluency Builder v2 API failure: ' . get_class($e));
    fbv2_json(['error' => 'Unable to complete that request right now.'], 500);
}
