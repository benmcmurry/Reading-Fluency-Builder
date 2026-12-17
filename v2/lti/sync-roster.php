<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__) . '/lib/lti.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fbv2_lti_error('Use the course report to refresh the roster.', 405);
$netid = (string) (fbv2_user()['netid'] ?? '');
$courseId = filter_var($_POST['course_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$courseId || $netid === '' || !hash_equals(fbv2_lti_csrf(), (string) ($_POST['csrf'] ?? ''))
    || !fbv2_lti_one('SELECT id FROM fbv2_course_memberships WHERE course_id = ? AND netid = ? AND role IN ("owner", "teacher")', 'is', [$courseId, $netid])) {
    fbv2_lti_error('You cannot refresh this course roster.', 403);
}
try {
    $result = fbv2_lti_sync_roster((int) $courseId);
    header('Location: ' . rtrim(fbv2_base_url(), '/') . '/course.php?id=' . $courseId . '&roster=' . (int) $result['count'], true, 303);
} catch (Throwable $error) {
    $message = $error instanceof mysqli_sql_exception ? 'Roster refresh failed. Try again later.' : $error->getMessage();
    fbv2_lti_sql('UPDATE fbv2_lti_courses SET last_roster_error = ? WHERE course_id = ?', 'si', [$message, $courseId]);
    fbv2_lti_error($message, 503);
}
exit;
