<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/view.php';
$user = fbv2_require_user();
$courseId = (int) ($_GET['id'] ?? 0);
$course = fbv2_row('SELECT * FROM fbv2_courses WHERE id = ? AND is_active = 1', [$courseId]);
if (!$course || !fbv2_can_access_course($courseId, $user['netid'])) {
    http_response_code(404);
    exit('Course not found.');
}
$teacher = fbv2_can_manage_course($courseId, $user['netid']);
$assignments = fbv2_assignments_for_course($courseId);
$linked = fbv2_row('SELECT id FROM fbv2_lti_courses WHERE course_id = ?', [$courseId]);
fbv2_view_header((string) $course['title'], $user);
?>
<h1><?= fbv2_e($course['title']) ?></h1>
<p class="fbv2-lede"><?= fbv2_e($course['description'] ?? '') ?></p>
<?php if ($teacher): ?>
<section class="fbv2-card">
    <h2>Course tools</h2>
    <?php if ($linked): ?><p>Connected to Canvas. Students join through Canvas.</p><?php else: ?><p>Student join code: <strong><?= fbv2_e($course['join_code']) ?></strong></p><?php endif; ?>
    <?php if ($linked): ?><form action="lti/sync-roster.php" method="post"><input type="hidden" name="course_id" value="<?= $courseId ?>"><input type="hidden" name="csrf" value="<?= fbv2_e(fbv2_lti_csrf()) ?>"><button class="btn-outline-byu" type="submit">Refresh Canvas roster</button></form><?php endif; ?>
    <div class="fbv2-actions"><a class="btn-byu" href="assignment_new.php?course_id=<?= $courseId ?>">Create assignment</a><a class="btn-outline-byu" href="text.php">Create passage</a></div>
    <?php if (!$linked): ?><form action="actions.php" method="post">
        <input type="hidden" name="csrf" value="<?= fbv2_e(fbv2_csrf_token()) ?>"><input type="hidden" name="action" value="add_coteacher"><input type="hidden" name="course_id" value="<?= $courseId ?>">
        <div class="fbv2-field"><label for="co-netid">Add an approved co-teacher by BYU NetID</label><input id="co-netid" name="netid" required></div>
        <button type="submit" class="btn-outline-byu">Add co-teacher</button>
    </form><?php else: ?><p class="fbv2-meta">Manage co-teachers in Canvas.</p><?php endif; ?>
</section>
<?php endif; ?>
<section style="margin-top:1.5rem">
    <h2>Assignments</h2>
    <?php if (!$assignments): ?><p>No assignments have been posted yet.</p><?php endif; ?>
    <div class="fbv2-grid">
    <?php foreach ($assignments as $assignment): ?>
        <article class="fbv2-card"><h3><a href="assignment.php?id=<?= (int) $assignment['id'] ?>"><?= fbv2_e($assignment['title']) ?></a></h3>
        <p class="fbv2-meta"><?= (int) $assignment['passage_count'] ?> passage<?= (int) $assignment['passage_count'] === 1 ? '' : 's' ?><?php if ($assignment['due_at']): ?> · Due <?= fbv2_e((new DateTimeImmutable((string) $assignment['due_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Denver'))->format('M j, Y g:i a T')) ?><?php endif; ?></p>
        <div class="fbv2-actions"><a class="btn-outline-byu" href="assignment.php?id=<?= (int) $assignment['id'] ?>">Open assignment</a><?php if ($teacher): ?><a href="report.php?id=<?= (int) $assignment['id'] ?>">View progress</a><?php endif; ?></div></article>
    <?php endforeach; ?>
    </div>
</section>
<?php fbv2_view_footer(); ?>
