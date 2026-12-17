<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/view.php';
$user = fbv2_require_user();
$courseId = (int) ($_GET['course_id'] ?? 0);
$selectVersion = max(0, (int) ($_GET['select_version'] ?? 0));
$course = fbv2_row('SELECT * FROM fbv2_courses WHERE id = ? AND is_active = 1', [$courseId]);
if (!$course || !fbv2_can_manage_course($courseId, $user['netid'])) {
    http_response_code(403);
    exit('Course unavailable.');
}
$texts = array_values(array_filter(fbv2_texts_for_user($user['netid']), static fn($t) => $t['kind'] === 'teacher'));
$legacy = fbv2_legacy_passages();
fbv2_view_header('Create assignment', $user);
?>
<h1>Create an assignment</h1>
<p class="fbv2-lede">Choose up to 25 passages for <?= fbv2_e($course['title']) ?>. Each passage can require different activities.</p>
<p><a class="btn-outline-byu" id="create-passage-link" href="text.php?course_id=<?= $courseId ?>">Write a new passage, quiz, and vocabulary list</a></p>
<form action="actions.php" method="post" id="assignment-form">
    <input type="hidden" name="csrf" value="<?= fbv2_e(fbv2_csrf_token()) ?>"><input type="hidden" name="action" value="create_assignment"><input type="hidden" name="course_id" value="<?= $courseId ?>">
    <div class="fbv2-field"><label for="title">Assignment title</label><input id="title" name="title" required maxlength="255"></div>
    <div class="fbv2-field"><label for="instructions">Instructions (optional)</label><textarea id="instructions" name="instructions" rows="3"></textarea></div>
    <div class="fbv2-field"><label for="due-at">Due date (optional)</label><input id="due-at" type="datetime-local" name="due_at"><span class="fbv2-meta">Shown as late after this date; students may still practice.</span></div>
    <div class="fbv2-field"><label for="passage-search">Find a passage</label><input type="search" id="passage-search" placeholder="Filter by title"></div>
    <?php
    $renderItem = static function (string $key, string $title, string $meta): void {
        ?>
        <div class="fbv2-activity fbv2-pick-item" data-search="<?= fbv2_e(mb_strtolower($title . ' ' . $meta)) ?>">
            <label class="fbv2-inline-check"><input type="checkbox" class="fbv2-select-passage" name="items[<?= fbv2_e($key) ?>][selected]" value="1"><strong><?= fbv2_e($title) ?></strong></label><span class="fbv2-meta"><?= fbv2_e($meta) ?></span>
            <div class="fbv2-requirements" hidden>
                <p class="fbv2-meta">Required activities</p>
                <?php foreach (['reading' => 'Read full text', 'scroller' => 'Scrolled reading', 'timer' => 'Timed reading', 'quiz' => 'Comprehension quiz', 'vocab' => 'Study vocabulary', 'chunks' => 'Chunk reader'] as $value => $label): ?>
                    <label class="fbv2-inline-check"><input type="checkbox" name="items[<?= fbv2_e($key) ?>][requirements][]" value="<?= $value ?>" <?= in_array($value, ['reading', 'timer'], true) ? 'checked' : '' ?>><?= fbv2_e($label) ?></label>
                <?php endforeach; ?>
                <div class="fbv2-field"><label>Target WPM (optional, not graded)<input class="fbv2-small" type="number" min="50" max="1000" name="items[<?= fbv2_e($key) ?>][wpm_target]"></label></div>
            </div>
        </div>
        <?php
    };
    ?>
    <details open><summary><strong>Teacher passages (<?= count($texts) ?>)</strong></summary>
        <?php if (!$texts): ?><p>Create a teacher passage to add your own text.</p><?php endif; ?>
        <?php foreach ($texts as $text): $renderItem('version_' . (int) $text['version_id'], (string) $text['title'], (int) $text['word_count'] . ' words'); endforeach; ?>
    </details>
    <details><summary><strong>Existing library (<?= count($legacy) ?>)</strong></summary>
        <?php foreach ($legacy as $passage): $renderItem('legacy_' . (int) $passage['passage_id'], (string) $passage['title'], (string) ($passage['library_id'] ?? 'Library')); endforeach; ?>
    </details>
    <div class="fbv2-actions"><button class="btn-byu" type="submit">Create assignment</button><a class="btn-outline-byu" href="course.php?id=<?= $courseId ?>">Cancel</a></div>
</form>
<script>
const draftKey = 'fbv2-assignment-draft-<?= $courseId ?>';
const assignmentForm = document.getElementById('assignment-form');
document.getElementById('create-passage-link').addEventListener('click', () => {
    const fields = [...assignmentForm.querySelectorAll('input,textarea')].filter(field => field.name && field.name !== 'csrf');
    const draft = {values: {}, checks: {}};
    fields.forEach(field => { if (field.type === 'checkbox') draft.checks[field.name] = field.checked; else draft.values[field.name] = field.value; });
    sessionStorage.setItem(draftKey, JSON.stringify(draft));
});
try {
    const draft = JSON.parse(sessionStorage.getItem(draftKey) || 'null');
    if (draft) {
        [...assignmentForm.querySelectorAll('input,textarea')].forEach(field => {
            if (field.type === 'checkbox' && Object.hasOwn(draft.checks, field.name)) field.checked = draft.checks[field.name];
            else if (field.name && Object.hasOwn(draft.values, field.name)) field.value = draft.values[field.name];
        });
        sessionStorage.removeItem(draftKey);
    }
} catch (_) { sessionStorage.removeItem(draftKey); }
<?php if ($selectVersion): ?>
const newPassage = assignmentForm.querySelector('[name="items[version_<?= $selectVersion ?>][selected]"]');
if (newPassage) { newPassage.checked = true; newPassage.closest('details').open = true; newPassage.scrollIntoView({block:'center'}); }
<?php endif; ?>
document.querySelectorAll('.fbv2-select-passage').forEach(input=>input.addEventListener('change',()=>{input.closest('.fbv2-pick-item').querySelector('.fbv2-requirements').hidden=!input.checked;}));
document.querySelectorAll('.fbv2-select-passage').forEach(input=>{input.closest('.fbv2-pick-item').querySelector('.fbv2-requirements').hidden=!input.checked;});
document.getElementById('passage-search').addEventListener('input',event=>{const query=event.target.value.trim().toLowerCase();document.querySelectorAll('.fbv2-pick-item').forEach(item=>{item.hidden=!item.dataset.search.includes(query);});});
document.getElementById('assignment-form').addEventListener('submit',event=>{const checked=document.querySelectorAll('.fbv2-select-passage:checked');if(!checked.length||checked.length>25){event.preventDefault();alert('Choose 1 to 25 passages.');}});
</script>
<?php fbv2_view_footer(); ?>
