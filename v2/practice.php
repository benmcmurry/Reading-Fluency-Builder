<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/view.php';
require_once __DIR__ . '/lib/chunks.php';
$user = fbv2_require_user();
$netid = $user['netid'];
$assignmentId = isset($_GET['assignment_id']) ? (int) $_GET['assignment_id'] : null;
$itemId = isset($_GET['item_id']) ? (int) $_GET['item_id'] : null;
$versionId = (int) ($_GET['version_id'] ?? 0);
$requirements = [];
$wpmTarget = null;
$back = 'texts.php';
if ($assignmentId !== null) {
    $assignment = fbv2_assignment_detail($assignmentId);
    if (!$assignment || !fbv2_can_access_course((int) $assignment['course_id'], $netid)) {
        http_response_code(404); exit('Assignment unavailable.');
    }
    $item = null;
    foreach ($assignment['items'] as $candidate) {
        if ((int) $candidate['id'] === $itemId) { $item = $candidate; break; }
    }
    if (!$item) { http_response_code(404); exit('Passage unavailable.'); }
    $versionId = (int) $item['text_version_id'];
    $requirements = (array) $item['requirements_json'];
    $wpmTarget = $item['wpm_target'] ? (int) $item['wpm_target'] : null;
    $back = 'assignment.php?id=' . $assignmentId;
}
$version = fbv2_text_version($versionId);
if (!$version || !fbv2_can_view_version($versionId, $netid)) {
    http_response_code(404); exit('Passage unavailable.');
}
$quiz = (array) ($version['quiz_json'] ?? []);
$vocab = (array) ($version['vocab_json'] ?? []);
$body = (string) $version['body'];
$words = fbv2_chunk_words($body);
$saved = $version['chunks_json'];
$initialChunks = is_array($saved) && fbv2_chunk_valid_boundaries($saved, count($words)) ? fbv2_chunk_strings($body, $words, $saved) : null;
$attempts = fbv2_rows('SELECT activity, duration_ms, wpm, target_wpm, score_pct, completed_at FROM fbv2_attempts WHERE text_version_id = ? AND netid = ? AND ((assignment_id IS NULL AND ? IS NULL) OR assignment_id = ?) ORDER BY id DESC LIMIT 20', [$versionId, $netid, $assignmentId, $assignmentId]);
fbv2_view_header((string) $version['title'], $user);
?>
<p><a href="<?= fbv2_e($back) ?>">← Back</a></p>
<h1><?= fbv2_e($version['title']) ?></h1>
<p class="fbv2-lede"><?= (int) $version['word_count'] ?> words<?php if ($wpmTarget): ?> · Teacher target: <?= $wpmTarget ?> WPM (not graded)<?php endif; ?></p>
<?php if ($requirements): ?><p class="fbv2-notice"><strong>Required for this assignment:</strong> <?= fbv2_e(implode(', ', $requirements)) ?></p><?php endif; ?>
<nav class="fbv2-tabs" aria-label="Reading activities">
    <?php foreach (['reading' => 'Reading', 'scroller' => 'Scrolled reading', 'timer' => 'Timed reading', 'chunks' => 'Chunk reader', 'quiz' => 'Quiz', 'vocab' => 'Vocabulary'] as $key => $label): ?>
        <button class="btn-outline-byu" type="button" data-tab-button="<?= $key ?>" aria-selected="<?= $key === 'reading' ? 'true' : 'false' ?>" <?= ($key === 'quiz' && !$quiz) || ($key === 'vocab' && !$vocab) ? 'hidden' : '' ?>><?= fbv2_e($label) ?><?= in_array($key, $requirements, true) ? ' *' : '' ?></button>
    <?php endforeach; ?>
</nav>
<p id="activity-status" role="status" aria-live="polite"></p>
<section class="fbv2-tab" data-tab="reading">
    <article class="fbv2-reading"><?= fbv2_e($body) ?></article>
    <div class="fbv2-actions"><button type="button" class="btn-byu" id="finish-reading">I read the passage</button></div>
</section>
<section class="fbv2-tab" data-tab="scroller" hidden>
    <p>Choose a target pace. The selected speed is a practice setting, not a measured reading result.</p>
    <div class="fbv2-scroll-window" id="scroll-window"><div class="fbv2-scroll-body fbv2-reading" id="scroll-body"><?= fbv2_e($body) ?></div></div>
    <div class="fbv2-field"><label for="scroll-wpm">Target pace (WPM)</label><input class="fbv2-small" id="scroll-wpm" type="number" min="50" max="1000" value="<?= $wpmTarget ?: 250 ?>"></div>
    <div class="fbv2-actions"><button type="button" class="btn-byu" id="start-scroll">Start scrolling</button><button type="button" class="btn-outline-byu" id="reset-scroll">Reset</button></div>
</section>
<section class="fbv2-tab" data-tab="timer" hidden>
    <p>Press Start, read the full passage, then press “I finished reading.” The result is an estimate based on your own timing.</p>
    <div class="fbv2-actions"><button class="btn-byu" type="button" id="timer-start">Start</button><button class="btn-byu" type="button" id="timer-stop" hidden>I finished reading</button><strong id="timer-clock" role="timer">0:00</strong></div>
    <article class="fbv2-reading"><?= fbv2_e($body) ?></article>
</section>
<section class="fbv2-tab" data-tab="chunks" hidden>
    <p>Read one meaningful phrase at a time. Choose an automatic pace or advance manually.</p>
    <?php if ($initialChunks === null): ?><p class="fbv2-meta">To prepare chunks with AI, acknowledge that the passage text may be sent to an external provider. You can choose local preparation instead.</p><label class="fbv2-inline-check"><input id="allow-ai" type="checkbox"> Allow external AI for this passage</label><?php endif; ?>
    <div class="fbv2-actions"><button type="button" class="btn-byu" id="prepare-chunks" <?= $initialChunks !== null ? 'hidden' : '' ?>>Prepare chunks</button></div>
    <div id="chunk-reader"></div>
</section>
<?php if ($quiz): ?>
<section class="fbv2-tab" data-tab="quiz" hidden>
    <p>Submit your answers to see your score. You may try again; the best score counts.</p>
    <form id="quiz-form">
    <?php foreach ($quiz as $i => $question): ?>
        <fieldset class="fbv2-question"><legend><?= (int) ($i + 1) ?>. <?= fbv2_e($question['question'] ?? '') ?></legend>
            <div class="fbv2-options">
            <?php foreach ((array) ($question['options'] ?? []) as $j => $option): ?>
                <label><input type="radio" name="question_<?= (int) $i ?>" value="<?= (int) $j ?>" required> <?= fbv2_e($option) ?></label>
            <?php endforeach; ?>
            </div>
        </fieldset>
    <?php endforeach; ?>
    <button class="btn-byu" type="submit">Submit quiz</button>
    </form>
</section>
<?php endif; ?>
<?php if ($vocab): ?>
<section class="fbv2-tab" data-tab="vocab" hidden>
    <h2>Vocabulary study</h2>
    <?php foreach ($vocab as $entry): ?><div class="fbv2-activity"><strong><?= fbv2_e($entry['word'] ?? '') ?></strong> — <?= fbv2_e($entry['definition'] ?? '') ?><?php if (!empty($entry['example'])): ?><p><em><?= fbv2_e($entry['example']) ?></em></p><?php endif; ?></div><?php endforeach; ?>
    <button class="btn-byu" type="button" id="finish-vocab">I studied these words</button>
</section>
<?php endif; ?>
<?php if ($attempts): ?>
<section class="fbv2-card" style="margin-top:2rem"><h2>Recent practice</h2><div class="fbv2-table-wrap"><table class="fbv2-table"><thead><tr><th>Activity</th><th>Result</th><th>Date</th></tr></thead><tbody>
<?php foreach ($attempts as $attempt): ?><tr><td><?= fbv2_e($attempt['activity']) ?></td><td><?php if ($attempt['activity'] === 'timer'): ?>Estimated <?= fbv2_e(round((float) $attempt['wpm'])) ?> WPM<?php elseif ($attempt['activity'] === 'quiz'): ?><?= fbv2_e($attempt['score_pct']) ?>%<?php elseif ($attempt['target_wpm']): ?>Target <?= (int) $attempt['target_wpm'] ?> WPM<?php else: ?>Completed<?php endif; ?></td><td><?= fbv2_e($attempt['completed_at']) ?> UTC</td></tr><?php endforeach; ?>
</tbody></table></div></section>
<?php endif; ?>
<script>window.FBV2_PRACTICE = <?= json_encode(['baseUrl' => fbv2_base_url(), 'csrf' => fbv2_csrf_token(), 'versionId' => $versionId, 'assignmentId' => $assignmentId, 'itemId' => $itemId, 'wordCount' => (int) $version['word_count'], 'text' => $body, 'initialChunks' => $initialChunks, 'quizCount' => count($quiz)], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<link rel="stylesheet" href="assets/reader.css"><script defer src="assets/reader.js"></script><script defer src="assets/practice.js"></script>
<?php fbv2_view_footer(); ?>
