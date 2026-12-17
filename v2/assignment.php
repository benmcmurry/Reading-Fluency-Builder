<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/view.php';
$user = fbv2_require_user();
$assignmentId = (int) ($_GET['id'] ?? 0);
$assignment = fbv2_assignment_detail($assignmentId);
if (!$assignment || !fbv2_can_access_course((int) $assignment['course_id'], $user['netid'])) {
    http_response_code(404);
    exit('Assignment not found.');
}
$grade = fbv2_assignment_grade($assignmentId, $user['netid']);
$teacher = fbv2_can_manage_course((int) $assignment['course_id'], $user['netid']);
$ltiWarning = $_SESSION['fbv2_lti_warning'] ?? null;
unset($_SESSION['fbv2_lti_warning']);
fbv2_view_header((string) $assignment['title'], $user);
?>
<?php if ($ltiWarning): ?><p class="fbv2-notice" role="status"><?= fbv2_e($ltiWarning) ?></p><?php endif; ?>
<p><a href="course.php?id=<?= (int) $assignment['course_id'] ?>">← Course</a></p>
<h1><?= fbv2_e($assignment['title']) ?></h1>
<p class="fbv2-lede"><?= nl2br(fbv2_e($assignment['instructions'] ?? '')) ?></p>
<p class="fbv2-notice"><strong>Progress:</strong> <?= (int) $grade['completed_count'] ?> of <?= (int) $grade['required_count'] ?> required activities complete. <?php if ($grade['complete']): ?>Assignment grade: <?= fbv2_e($grade['grade_pct']) ?>%.<?php else: ?>Complete the required activities to earn a grade.<?php endif; ?></p>
<?php if ($teacher): ?><p><a href="report.php?id=<?= $assignmentId ?>">View student progress report</a></p><?php endif; ?>
<div class="fbv2-grid">
<?php foreach ($assignment['items'] as $item): ?>
    <?php $req = (array) $item['requirements_json']; ?>
    <article class="fbv2-card">
        <p class="fbv2-meta">Passage <?= (int) $item['position'] ?></p>
        <h2><?= fbv2_e($item['title']) ?></h2>
        <p><?= (int) $item['word_count'] ?> words<?php if ($item['wpm_target']): ?> · Target <?= (int) $item['wpm_target'] ?> WPM<?php endif; ?></p>
        <p class="fbv2-meta">Required: <?= fbv2_e(implode(', ', $req)) ?></p>
        <a class="btn-byu" href="practice.php?assignment_id=<?= $assignmentId ?>&item_id=<?= (int) $item['id'] ?>">Practice this passage</a>
    </article>
<?php endforeach; ?>
</div>
<?php fbv2_view_footer(); ?>
