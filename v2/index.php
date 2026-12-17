<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/view.php';
$user = fbv2_require_user();
$netid = $user['netid'];
$courses = fbv2_courses_for_user($netid);
$teacher = fbv2_is_approved_teacher($netid);
$personalAttempts = fbv2_rows("SELECT a.activity, a.wpm, a.target_wpm, a.score_pct, a.completed_at, v.title, v.id AS version_id FROM fbv2_attempts a JOIN fbv2_text_versions v ON v.id = a.text_version_id JOIN fbv2_texts t ON t.id = v.text_id WHERE a.netid = ? AND a.assignment_id IS NULL AND t.kind = 'personal' ORDER BY a.id DESC LIMIT 12", [$netid]);
$legacyHistory = fbv2_legacy_history($netid, 12);
fbv2_view_header('Dashboard', $user);
?>
<h1>Your reading dashboard</h1>
<p class="fbv2-lede">Continue an assignment, join a course, or practice with a passage of your own.</p>
<div class="fbv2-grid">
    <section class="fbv2-card">
        <h2>Your courses</h2>
        <?php if (!$courses): ?>
            <p>You have not joined a course yet.</p>
        <?php else: ?>
            <ul class="fbv2-list">
                <?php foreach ($courses as $course): ?>
                    <li><a href="course.php?id=<?= (int) $course['id'] ?>"><?= fbv2_e($course['title']) ?></a>
                        <span class="fbv2-meta"><?= fbv2_e($course['role'] ?? $course['role_in_course'] ?? '') ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <section class="fbv2-card">
        <h2>Join a course</h2>
        <p>Enter the code your teacher gave you.</p>
        <form action="actions.php" method="post">
            <input type="hidden" name="csrf" value="<?= fbv2_e(fbv2_csrf_token()) ?>">
            <input type="hidden" name="action" value="join_course">
            <div class="fbv2-field"><label for="join-code">Course code</label><input id="join-code" name="join_code" required maxlength="32" autocomplete="off"></div>
            <button class="btn-byu" type="submit">Join course</button>
        </form>
    </section>
    <section class="fbv2-card">
        <h2>Personal practice</h2>
        <p>Paste a passage, save it privately, and use the reading tools at your own pace.</p>
        <div class="fbv2-actions"><a class="btn-byu" href="text.php?personal=1">Add your text</a><a class="btn-outline-byu" href="texts.php">My texts</a></div>
    </section>
</div>
<?php if ($teacher): ?>
<section class="fbv2-card" style="margin-top:1rem">
    <h2>Create a course</h2>
    <p>Students can join with a code. You can link the course to Canvas later.</p>
    <form action="actions.php" method="post">
        <input type="hidden" name="csrf" value="<?= fbv2_e(fbv2_csrf_token()) ?>">
        <input type="hidden" name="action" value="create_course">
        <div class="fbv2-field"><label for="course-title">Course name</label><input id="course-title" name="title" required maxlength="191" placeholder="Foundations Reading"></div>
        <div class="fbv2-field"><label for="course-description">Description (optional)</label><textarea id="course-description" name="description" rows="2"></textarea></div>
        <button class="btn-byu" type="submit">Create course</button>
    </form>
</section>
<?php endif; ?>
<div class="fbv2-grid" style="margin-top:1.5rem">
    <section class="fbv2-card">
        <h2>Recent personal practice</h2>
        <?php if (!$personalAttempts): ?><p>Your private practice will appear here.</p><?php endif; ?>
        <ul class="fbv2-list"><?php foreach ($personalAttempts as $attempt): ?><li><a href="practice.php?version_id=<?= (int) $attempt['version_id'] ?>"><?= fbv2_e($attempt['title']) ?></a> · <?= fbv2_e($attempt['activity']) ?><?php if ($attempt['wpm']): ?> · estimated <?= (int) round((float) $attempt['wpm']) ?> WPM<?php elseif ($attempt['score_pct']): ?> · <?= fbv2_e($attempt['score_pct']) ?>%<?php endif; ?><br><span class="fbv2-meta"><?= fbv2_e($attempt['completed_at']) ?> UTC</span></li><?php endforeach; ?></ul>
    </section>
    <section class="fbv2-card">
        <h2>Earlier Fluency Builder history</h2>
        <p class="fbv2-meta">These records come from the original site. They do not complete new assignments.</p>
        <?php if (!$legacyHistory): ?><p>No earlier practice records found.</p><?php endif; ?>
        <ul class="fbv2-list"><?php foreach ($legacyHistory as $entry): ?><li><?= fbv2_e($entry['title'] ?: 'Passage ' . $entry['passage_id']) ?><?php if ($entry['timed_reading_wpm']): ?> · timed <?= (int) $entry['timed_reading_wpm'] ?> WPM<?php endif; ?><?php if ($entry['comprehension_quiz']): ?> · quiz <?= fbv2_e($entry['comprehension_quiz']) ?><?php endif; ?><br><span class="fbv2-meta"><?= fbv2_e($entry['date_modified']) ?> UTC</span></li><?php endforeach; ?></ul>
    </section>
</div>
<?php fbv2_view_footer(); ?>
