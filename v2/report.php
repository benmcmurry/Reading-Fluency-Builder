<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/view.php';
$user = fbv2_require_user();
$assignmentId = (int) ($_GET['id'] ?? 0);
$assignment = fbv2_assignment_detail($assignmentId);
if (!$assignment || !fbv2_can_manage_course((int) $assignment['course_id'], $user['netid'])) {
    http_response_code(403); exit('Report unavailable.');
}
$courseId = (int) $assignment['course_id'];
$report = fbv2_assignment_report($assignmentId);
$byNetid = [];
foreach ($report as $row) $byNetid[(string) $row['netid']] = $row;
$roster = fbv2_lti_roster($courseId);
$unlaunched = [];
foreach ($roster as $member) {
    if (!$member['active'] || $member['role'] !== 'student') continue;
    $linkedNetid = (string) ($member['netid'] ?? '');
    if ($linkedNetid === '' || !isset($byNetid[$linkedNetid])) {
        $unlaunched[] = $member;
    }
}
$grades = array_values(array_filter(fbv2_lti_grade_status($courseId), static fn($row) => (int) $row['assignment_id'] === $assignmentId));
fbv2_view_header('Progress report', $user);
?>
<p><a href="assignment.php?id=<?= $assignmentId ?>">← Assignment</a></p>
<h1>Progress: <?= fbv2_e($assignment['title']) ?></h1>
<p class="fbv2-lede">Timed WPM is a student-timed estimate. Scrolling and chunk reader speeds are selected practice targets.</p>
<div class="fbv2-table-wrap"><table class="fbv2-table"><thead><tr><th>Student</th><th>Progress</th><th>Assignment grade</th><th>Passage details</th></tr></thead><tbody>
<?php foreach ($report as $student): ?>
    <tr><td><?= fbv2_e($student['full_name'] ?: $student['netid']) ?><br><span class="fbv2-meta"><?= fbv2_e($student['netid']) ?></span></td>
        <td><?= (int) $student['progress']['completed_count'] ?>/<?= (int) $student['progress']['required_count'] ?> required</td>
        <td><?= $student['progress']['complete'] ? fbv2_e($student['progress']['grade_pct']) . '%' : 'Not complete' ?></td>
        <td><?php foreach ($student['passages'] as $passage): ?>
            <?php $timed = array_values(array_filter($passage['attempts'], static fn($a) => $a['activity'] === 'timer' && $a['wpm'] !== null)); $quizzes = array_values(array_filter($passage['attempts'], static fn($a) => $a['activity'] === 'quiz' && $a['score_pct'] !== null)); ?>
            <p><strong><?= fbv2_e($passage['title']) ?></strong><br><span class="fbv2-meta"><?= count($passage['attempts']) ?> activity attempt<?= count($passage['attempts']) === 1 ? '' : 's' ?><?php if ($timed): ?> · Timed WPM: <?= fbv2_e(implode(' → ', array_map(static fn($a) => (string) round((float) $a['wpm']), $timed))) ?><?php endif; ?><?php if ($quizzes): ?> · Best quiz: <?= fbv2_e(max(array_map(static fn($a) => (float) $a['score_pct'], $quizzes))) ?>%<?php endif; ?></span></p>
        <?php endforeach; ?></td></tr>
<?php endforeach; ?>
<?php foreach ($unlaunched as $member): ?>
    <tr><td><?= fbv2_e($member['display_name'] ?: 'Canvas student') ?></td><td>Not started</td><td>—</td><td class="fbv2-meta">Canvas roster; student has not opened Fluency Builder.</td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php if (!$report && !$unlaunched): ?><p>No students are enrolled yet.</p><?php endif; ?>
<?php if ($grades): ?>
<section class="fbv2-card" style="margin-top:1.5rem"><h2>Canvas grade delivery</h2><div class="fbv2-table-wrap"><table class="fbv2-table"><thead><tr><th>Student</th><th>Grade</th><th>Status</th><th>Last attempt</th></tr></thead><tbody>
<?php foreach ($grades as $grade): ?><tr><td><?= fbv2_e($grade['netid']) ?></td><td><?= fbv2_e($grade['grade_pct']) ?>%</td><td><?= fbv2_e($grade['status']) ?><?php if ($grade['last_error']): ?><br><span class="fbv2-meta"><?= fbv2_e($grade['last_error']) ?></span><?php endif; ?></td><td><?= fbv2_e($grade['last_attempt_at'] ?? '—') ?></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<?php endif; ?>
<?php fbv2_view_footer(); ?>
