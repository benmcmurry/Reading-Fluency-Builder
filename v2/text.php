<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/view.php';
require_once __DIR__ . '/lib/chunks.php';
$user = fbv2_require_user();
$netid = $user['netid'];
$personal = isset($_GET['personal']) && $_GET['personal'] === '1';
$courseId = max(0, (int) ($_GET['course_id'] ?? 0));
if ($courseId && !fbv2_can_manage_course($courseId, $netid)) {
    http_response_code(403);
    exit('Course unavailable.');
}
$textId = max(0, (int) ($_GET['id'] ?? 0));
$text = null;
$version = null;
if ($textId) {
    $stmt = fbv2_db()->prepare('SELECT * FROM fbv2_texts WHERE id = ?');
    $stmt->bind_param('i', $textId);
    $stmt->execute();
    $text = $stmt->get_result()->fetch_assoc();
    if (!$text || $text['is_deleted'] || !hash_equals((string) $text['owner_netid'], $netid)) {
        http_response_code(403);
        exit('You cannot edit this passage.');
    }
    $personal = $text['kind'] === 'personal';
    $stmt = fbv2_db()->prepare('SELECT * FROM fbv2_text_versions WHERE text_id = ? ORDER BY version_num DESC LIMIT 1');
    $stmt->bind_param('i', $textId);
    $stmt->execute();
    $version = $stmt->get_result()->fetch_assoc();
} elseif (!$personal && !fbv2_can_author_text($netid)) {
    http_response_code(403);
    exit('Teacher approval is required to create course passages.');
}
$quiz = $version ? json_decode((string) ($version['quiz_json'] ?? '[]'), true) : [];
$vocab = $version ? json_decode((string) ($version['vocab_json'] ?? '[]'), true) : [];
$quiz = is_array($quiz) ? $quiz : [];
$vocab = is_array($vocab) ? $vocab : [];
$chunkLines = [];
if ($version) {
    $boundaries = json_decode((string) ($version['chunks_json'] ?? 'null'), true);
    $bodyWords = fbv2_chunk_words((string) $version['body']);
    if (is_array($boundaries) && fbv2_chunk_valid_boundaries($boundaries, count($bodyWords))) {
        $chunkLines = array_map('trim', fbv2_chunk_strings((string) $version['body'], $bodyWords, $boundaries));
    }
}
fbv2_view_header($textId ? 'Edit passage' : 'New passage', $user);
?>
<h1><?= $textId ? 'Edit passage' : ($personal ? 'Add personal text' : 'Create a passage') ?></h1>
<p class="fbv2-lede"><?= $personal ? 'Only you can see this text and its practice results.' : 'Write your passage, then add comprehension questions and vocabulary if needed.' ?></p>
<?php if ($courseId && $version && !$personal): ?><p><a class="btn-byu" href="assignment_new.php?course_id=<?= $courseId ?>&amp;select_version=<?= (int) $version['id'] ?>">Add this passage to the assignment</a></p><?php endif; ?>
<?php if ($textId): ?><p class="fbv2-notice">Saving changes creates a new version. Existing assignments keep the version students started with.</p><?php endif; ?>
<form id="text-form" action="actions.php" method="post" data-quiz='<?= fbv2_e(json_encode($quiz)) ?>' data-vocab='<?= fbv2_e(json_encode($vocab)) ?>'>
    <input type="hidden" name="csrf" value="<?= fbv2_e(fbv2_csrf_token()) ?>">
    <input type="hidden" name="action" value="<?= $textId ? 'update_text' : 'create_text' ?>">
    <input type="hidden" name="text_id" value="<?= $textId ?>">
    <?php if ($courseId): ?><input type="hidden" name="course_id" value="<?= $courseId ?>"><?php endif; ?>
    <input type="hidden" name="kind" value="<?= $personal ? 'personal' : 'teacher' ?>">
    <input type="hidden" name="quiz_json" id="quiz-json" value="[]">
    <input type="hidden" name="vocab_json" id="vocab-json" value="[]">
    <div class="fbv2-field"><label for="title">Title</label><input id="title" name="title" required maxlength="191" value="<?= fbv2_e($version['title'] ?? '') ?>"></div>
    <?php if (!$personal): ?><div class="fbv2-field"><label for="source">Source or attribution (optional)</label><input id="source" name="source" maxlength="500" value="<?= fbv2_e($version['source'] ?? '') ?>"></div><?php endif; ?>
    <div class="fbv2-field"><label for="body">Passage text</label><textarea id="body" name="body" required maxlength="50000" rows="18"><?= fbv2_e($version['body'] ?? '') ?></textarea><p class="fbv2-meta">Plain text, up to 50,000 characters.</p></div>
    <?php if (!$personal): ?>
    <section class="fbv2-card">
        <h2>Comprehension questions</h2>
        <p class="fbv2-meta">Add multiple-choice or true/false questions. Students can retry; their best result counts.</p>
        <div id="question-list"></div>
        <button class="btn-outline-byu" id="add-question" type="button">Add question</button>
    </section>
    <section class="fbv2-card" style="margin-top:1rem">
        <h2>Vocabulary</h2>
        <div id="vocab-list"></div>
        <button class="btn-outline-byu" id="add-vocab" type="button">Add word</button>
    </section>
    <?php endif; ?>
    <div class="fbv2-actions"><button class="btn-byu" type="submit">Save passage</button><a class="btn-outline-byu" href="<?= $courseId ? 'assignment_new.php?course_id=' . $courseId : 'texts.php' ?>">Cancel</a></div>
</form>
<?php if ($textId && $version): ?>
<section class="fbv2-card" id="chunk-editor" data-version-id="<?= (int) $version['id'] ?>">
    <h2>Reading chunks</h2>
    <p>Generate logical phrases, then adjust the boundaries before assigning this version.</p>
    <p class="fbv2-meta">Only the passage text is sent to the selected AI provider. The app saves the result so it is not sent again for every practice session.</p>
    <label class="fbv2-inline-check"><input id="chunk-consent" type="checkbox"> I understand that the passage text may be sent to an external AI service.</label>
    <div class="fbv2-actions"><button type="button" class="btn-outline-byu" id="generate-chunks">Generate chunks</button><button type="button" class="btn-byu" id="save-chunks">Save boundaries</button></div>
    <div class="fbv2-field"><label for="chunk-lines">One chunk per line</label><textarea id="chunk-lines" rows="12" aria-describedby="chunk-help"><?= fbv2_e(implode("\n", $chunkLines)) ?></textarea></div>
    <p id="chunk-help" class="fbv2-meta">Move line breaks to split or merge phrases. Keep every word in its original order.</p>
    <p id="chunk-status" role="status"></p>
</section>
<?php endif; ?>
<script>window.FBV2_CONFIG = {baseUrl: <?= json_encode(fbv2_base_url()) ?>, csrf: <?= json_encode(fbv2_csrf_token()) ?>};</script>
<script defer src="assets/editor.js"></script>
<?php fbv2_view_footer(); ?>
