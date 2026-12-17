<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$privateRoot = getenv('APP_PRIVATE_ROOT') ?: dirname(__DIR__, 4) . '/private-config';
require rtrim($privateRoot, '/') . '/connectFiles/connect_fb.php';
if (!isset($fb_db) || !$fb_db instanceof mysqli) {
    throw new RuntimeException('Local test database connection unavailable.');
}
$db = $fb_db;
$name = 'fbv2_smoke_' . bin2hex(random_bytes(5));
$db->query('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db($name);
function fbv2_db(): mysqli { return $GLOBALS['db']; }
function fbv2_env(string $name, string $default = ''): string { return (string) (getenv($name) ?: $default); }
require dirname(__DIR__) . '/lib/domain.php';
require dirname(__DIR__) . '/lib/chunks.php';

function applySql(mysqli $db, string $path): void
{
    $sql = file_get_contents($path);
    if ($sql === false) throw new RuntimeException('Migration missing.');
    $db->multi_query($sql);
    do { $result = $db->store_result(); if ($result) $result->free(); }
    while ($db->more_results() && $db->next_result());
    if ($db->errno) throw new RuntimeException($db->error);
}
function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('Smoke test failed: ' . $message);
}

try {
    $db->query('CREATE TABLE Users (netid VARCHAR(255) PRIMARY KEY, full_name TEXT, email TEXT, editor BINARY(1)) ENGINE=InnoDB');
    $db->query('CREATE TABLE Passages (passage_id INT UNSIGNED PRIMARY KEY, title TINYTEXT, passage_text TEXT, source TINYTEXT, vocabulary TEXT, author TINYTEXT, length INT, lexile INT, library_id TEXT) ENGINE=InnoDB');
    $db->query('CREATE TABLE Questions (question_id INT UNSIGNED PRIMARY KEY, passage_id INT, question_text TEXT, correct_answer TINYTEXT, distractor_1 TINYTEXT, distractor_2 TINYTEXT, distractor_3 TINYTEXT, question_order INT) ENGINE=InnoDB');
    $db->query('CREATE TABLE Vocabulary (vocab_id INT UNSIGNED PRIMARY KEY, passage_id INT, word TEXT, definition TEXT, example TEXT) ENGINE=InnoDB');
    $db->query('CREATE TABLE History (id INT UNSIGNED PRIMARY KEY, netid VARCHAR(255), passage_id INT, timed_reading_wpm INT, timed_reading_time TEXT, scrolled_reading INT, comprehension_quiz TEXT, date_modified DATETIME) ENGINE=InnoDB');
    foreach (['teacher', 'student', 'other'] as $netid) fbv2_sql('INSERT INTO Users (netid, full_name, editor) VALUES (?, ?, ?)', [$netid, ucfirst($netid), '0']);
    applySql($db, dirname(__DIR__) . '/migrations/001_core.sql');
    applySql($db, dirname(__DIR__) . '/migrations/020_lti.sql');
    fbv2_sql('INSERT INTO fbv2_teacher_grants (netid, approved_by_netid) VALUES (?, ?)', ['teacher', 'teacher']);
    $course = fbv2_create_course('teacher', 'Foundations Reading');
    $courseData = fbv2_row('SELECT join_code FROM fbv2_courses WHERE id = ?', [$course]);
    check($course > 0 && fbv2_join_course('student', (string) $courseData['join_code']) === $course, 'course enrollment');
    $quiz = [['question' => 'Where is the friend from?', 'options' => ['China', 'Peru'], 'correct_index' => 0]];
    $text = fbv2_create_text('teacher', 'teacher', 'A friend', 'For example, I have a friend who is from China.', '', $quiz, [['word' => 'friend', 'definition' => 'A person you know', 'example' => '']]);
    $version = fbv2_row('SELECT id FROM fbv2_text_versions WHERE text_id = ?', [$text]);
    $assignment = fbv2_create_assignment($course, 'teacher', 'Three activities', '', null, [[
        'text_version_id' => (int) $version['id'], 'requirements' => ['reading' => true, 'timer' => true, 'quiz' => true], 'wpm_target' => 180,
    ]]);
    $detail = fbv2_assignment_detail($assignment);
    $item = (int) $detail['items'][0]['id'];
    check(!fbv2_assignment_grade($assignment, 'student')['complete'], 'incomplete assignment');
    fbv2_record_attempt('student', $assignment, $item, (int) $version['id'], 'reading', ['finished' => true]);
    fbv2_record_attempt('student', $assignment, $item, (int) $version['id'], 'timer', ['finished' => true, 'duration_ms' => 30000]);
    $quizAttempt = fbv2_record_attempt('student', $assignment, $item, (int) $version['id'], 'quiz', ['answers' => [1]]);
    check((float) fbv2_row('SELECT score_pct FROM fbv2_attempts WHERE id = ?', [$quizAttempt])['score_pct'] === 0.0, 'server quiz scoring');
    $quizAttempt = fbv2_record_attempt('student', $assignment, $item, (int) $version['id'], 'quiz', ['answers' => [0]]);
    check(fbv2_assignment_grade($assignment, 'student')['grade_pct'] === 100.0, 'best-attempt grade');
    $version2 = fbv2_update_text($text, 'teacher', 'A friend', 'A changed passage.', '', $quiz, []);
    check($version2 !== (int) $version['id'] && fbv2_assignment_detail($assignment)['items'][0]['text_version_id'] == $version['id'], 'assignment version frozen');
    $personal = fbv2_create_text('student', 'personal', 'Private', 'My own short passage.');
    $personalVersion = fbv2_row('SELECT id FROM fbv2_text_versions WHERE text_id = ?', [$personal]);
    check(!fbv2_can_view_version((int) $personalVersion['id'], 'teacher'), 'personal text privacy');
    $body = 'For example, I have a friend who is from China.';
    $result = fbv2_chunks_for_text($body, 'smoke:' . $name, false);
    check(implode('', $result['chunks']) === $body, 'exact text chunk coverage');
    echo "Fluency Builder v2 smoke passed.\n";
} finally {
    $db->select_db('information_schema');
    $db->query('DROP DATABASE `' . $name . '`');
}
