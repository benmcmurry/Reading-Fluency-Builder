<?php
declare(strict_types=1);

/** The v2 domain uses the connection and authenticated account from bootstrap.php. */
function fbv2_sql(string $sql, array $params = []): mysqli_stmt
{
    $stmt = fbv2_db()->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Database query could not be prepared.');
    }
    if (!$stmt->execute($params)) {
        throw new RuntimeException('Database query failed.');
    }
    return $stmt;
}

function fbv2_rows(string $sql, array $params = []): array
{
    return fbv2_sql($sql, $params)->get_result()->fetch_all(MYSQLI_ASSOC);
}

function fbv2_row(string $sql, array $params = []): ?array
{
    $row = fbv2_sql($sql, $params)->get_result()->fetch_assoc();
    return $row ?: null;
}

function fbv2_word_count(string $body): int
{
    preg_match_all("/[\\p{L}\\p{N}]+(?:['’\\-][\\p{L}\\p{N}]+)*/u", $body, $matches);
    return count($matches[0]);
}

function fbv2_require(bool $allowed, string $message = 'Access denied.'): void
{
    if (!$allowed) {
        throw new DomainException($message);
    }
}

function fbv2_is_admin(string $netid): bool
{
    $row = fbv2_row('SELECT editor FROM Users WHERE netid = ?', [$netid]);
    return $row !== null && trim((string) $row['editor'], "\0 ") === '1';
}

function fbv2_is_approved_teacher(string $netid): bool
{
    if (fbv2_is_admin($netid)) {
        return true;
    }
    return fbv2_row('SELECT netid FROM fbv2_teacher_grants WHERE netid = ?', [$netid]) !== null;
}

function fbv2_can_author_text(string $netid): bool
{
    if (fbv2_is_approved_teacher($netid)) {
        return true;
    }
    return fbv2_row("SELECT m.id FROM fbv2_course_memberships m JOIN fbv2_lti_courses l ON l.course_id = m.course_id WHERE m.netid = ? AND m.source = 'canvas' AND m.role IN ('owner', 'teacher') LIMIT 1", [$netid]) !== null;
}

function fbv2_course_role(int $courseId, string $netid): ?string
{
    $row = fbv2_row('SELECT m.role, m.source, l.id AS canvas_link_id FROM fbv2_course_memberships m JOIN fbv2_courses c ON c.id = m.course_id LEFT JOIN fbv2_lti_courses l ON l.course_id = c.id WHERE m.course_id = ? AND m.netid = ? AND c.is_active = 1', [$courseId, $netid]);
    if ($row) {
        return $row['canvas_link_id'] && $row['source'] !== 'canvas' ? null : (string) $row['role'];
    }
    return null;
}

function fbv2_can_manage_course(int $courseId, string $netid): bool
{
    return in_array(fbv2_course_role($courseId, $netid), ['owner', 'teacher'], true);
}

function fbv2_can_access_course(int $courseId, string $netid): bool
{
    return fbv2_course_role($courseId, $netid) !== null;
}

function fbv2_new_join_code(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 8; ++$i) {
        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $code;
}

function fbv2_create_course(string $netid, string $title, string $description = ''): int
{
    fbv2_require(fbv2_is_approved_teacher($netid), 'Teacher approval is required.');
    $title = trim($title);
    fbv2_require($title !== '' && mb_strlen($title) <= 191, 'Enter a course title of 191 characters or fewer.');
    $db = fbv2_db();
    for ($i = 0; $i < 5; ++$i) {
        $code = fbv2_new_join_code();
        try {
            $db->begin_transaction();
            fbv2_sql('INSERT INTO fbv2_courses (owner_netid, title, description, join_code) VALUES (?, ?, ?, ?)', [$netid, $title, trim($description), $code]);
            $id = (int) $db->insert_id;
            fbv2_sql('INSERT INTO fbv2_course_memberships (course_id, netid, role, source) VALUES (?, ?, ?, ?)', [$id, $netid, 'owner', 'local']);
            $db->commit();
            return $id;
        } catch (mysqli_sql_exception $e) {
            $db->rollback();
            if ((int) $e->getCode() !== 1062) {
                throw $e;
            }
        }
    }
    throw new RuntimeException('Could not generate a unique course code.');
}

function fbv2_join_course(string $netid, string $joinCode): int
{
    $code = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $joinCode));
    $course = fbv2_row('SELECT id FROM fbv2_courses WHERE join_code = ? AND is_active = 1', [$code]);
    fbv2_require($course !== null, 'Course code not found.');
    $courseId = (int) $course['id'];
    $linked = fbv2_row('SELECT course_id FROM fbv2_lti_courses WHERE course_id = ?', [$courseId]);
    fbv2_require($linked === null, 'Join this course through Canvas.');
    fbv2_sql('INSERT INTO fbv2_course_memberships (course_id, netid, role, source) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id', [$courseId, $netid, 'student', 'local']);
    return $courseId;
}

function fbv2_courses_for_user(string $netid): array
{
    return fbv2_rows("SELECT c.*, m.role FROM fbv2_courses c JOIN fbv2_course_memberships m ON m.course_id = c.id LEFT JOIN fbv2_lti_courses l ON l.course_id = c.id WHERE m.netid = ? AND c.is_active = 1 AND (l.id IS NULL OR m.source = 'canvas') ORDER BY c.updated_at DESC, c.id DESC", [$netid]);
}

function fbv2_course_students(int $courseId, string $teacherNetid): array
{
    fbv2_require(fbv2_can_manage_course($courseId, $teacherNetid));
    return fbv2_rows("SELECT m.netid, m.joined_at, u.full_name, u.email FROM fbv2_course_memberships m LEFT JOIN Users u ON u.netid = m.netid LEFT JOIN fbv2_lti_courses l ON l.course_id = m.course_id WHERE m.course_id = ? AND m.role = 'student' AND (l.id IS NULL OR m.source = 'canvas') ORDER BY u.full_name, m.netid", [$courseId]);
}

function fbv2_validate_quiz(array $quiz): array
{
    fbv2_require(count($quiz) <= 50, 'A passage can have at most 50 questions.');
    $clean = [];
    foreach ($quiz as $question) {
        fbv2_require(is_array($question), 'Invalid question.');
        $stem = trim((string) ($question['question'] ?? ''));
        $options = array_map(static fn($v) => trim((string) $v), (array) ($question['options'] ?? []));
        $rawCorrect = $question['correct_index'] ?? null;
        $correct = filter_var($rawCorrect, FILTER_VALIDATE_INT);
        fbv2_require($stem !== '' && count($options) >= 2 && count($options) <= 4 && !in_array('', $options, true) && $rawCorrect !== null && $correct !== false && $correct >= 0 && $correct < count($options), 'Invalid quiz question or answer.');
        $clean[] = ['question' => $stem, 'options' => array_values($options), 'correct_index' => $correct];
    }
    return $clean;
}

function fbv2_validate_vocab(array $vocab): array
{
    fbv2_require(count($vocab) <= 100, 'A passage can have at most 100 vocabulary entries.');
    $clean = [];
    foreach ($vocab as $entry) {
        fbv2_require(is_array($entry), 'Invalid vocabulary entry.');
        $word = trim((string) ($entry['word'] ?? ''));
        $definition = trim((string) ($entry['definition'] ?? ''));
        fbv2_require($word !== '' && $definition !== '', 'Each vocabulary entry needs a word and definition.');
        $clean[] = ['word' => $word, 'definition' => $definition, 'example' => trim((string) ($entry['example'] ?? ''))];
    }
    return $clean;
}

function fbv2_validate_body(string $body): string
{
    $body = str_replace(["\r\n", "\r"], "\n", trim($body));
    fbv2_require($body !== '' && mb_strlen($body) <= 50000, 'Text must contain 1 to 50,000 characters.');
    return $body;
}

function fbv2_insert_version(int $textId, string $netid, string $title, string $body, string $source, array $quiz, array $vocab): int
{
    $title = trim($title);
    fbv2_require($title !== '' && mb_strlen($title) <= 255, 'Enter a title of 255 characters or fewer.');
    $source = trim($source);
    fbv2_require(mb_strlen($source) <= 255, 'Source must be 255 characters or fewer.');
    $body = fbv2_validate_body($body);
    $quiz = fbv2_validate_quiz($quiz);
    $vocab = fbv2_validate_vocab($vocab);
    $db = fbv2_db();
    $db->begin_transaction();
    try {
        $text = fbv2_row('SELECT id FROM fbv2_texts WHERE id = ? FOR UPDATE', [$textId]);
        fbv2_require($text !== null, 'Text not found.');
        $row = fbv2_row('SELECT COALESCE(MAX(version_num), 0) AS n FROM fbv2_text_versions WHERE text_id = ?', [$textId]);
        $version = (int) ($row['n'] ?? 0) + 1;
        fbv2_sql('INSERT INTO fbv2_text_versions (text_id, version_num, title, source, body, word_count, quiz_json, vocab_json, created_by_netid) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $textId, $version, $title, $source, $body, fbv2_word_count($body), json_encode($quiz, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), json_encode($vocab, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $netid,
        ]);
        $id = (int) $db->insert_id;
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function fbv2_create_text(string $ownerNetid, string $kind, string $title, string $body, string $source = '', array $quiz = [], array $vocab = []): int
{
    fbv2_require(in_array($kind, ['teacher', 'personal'], true), 'Invalid text type.');
    if ($kind === 'teacher') {
        fbv2_require(fbv2_can_author_text($ownerNetid), 'Teacher approval or a Canvas instructor role is required.');
    }
    $db = fbv2_db();
    fbv2_sql('INSERT INTO fbv2_texts (owner_netid, kind) VALUES (?, ?)', [$ownerNetid, $kind]);
    $textId = (int) $db->insert_id;
    try {
        fbv2_insert_version($textId, $ownerNetid, $title, $body, $source, $quiz, $vocab);
        return $textId;
    } catch (Throwable $e) {
        fbv2_sql('DELETE FROM fbv2_texts WHERE id = ?', [$textId]);
        throw $e;
    }
}

function fbv2_update_text(int $textId, string $netid, string $title, string $body, string $source, array $quiz, array $vocab): int
{
    $text = fbv2_row('SELECT owner_netid, kind, is_deleted FROM fbv2_texts WHERE id = ?', [$textId]);
    fbv2_require($text && !$text['is_deleted'] && $text['kind'] !== 'legacy' && hash_equals((string) $text['owner_netid'], $netid), 'Only the owner can edit this text.');
    return fbv2_insert_version($textId, $netid, $title, $body, $source, $quiz, $vocab);
}

function fbv2_delete_text(int $textId, string $netid): void
{
    $text = fbv2_row('SELECT owner_netid, kind FROM fbv2_texts WHERE id = ?', [$textId]);
    fbv2_require($text && $text['kind'] !== 'legacy' && hash_equals((string) $text['owner_netid'], $netid), 'Only the owner can delete this text.');
    fbv2_sql('UPDATE fbv2_texts SET is_deleted = 1 WHERE id = ?', [$textId]);
}

function fbv2_share_text(int $textId, string $ownerNetid, string $recipientNetid): void
{
    $text = fbv2_row('SELECT owner_netid, kind FROM fbv2_texts WHERE id = ? AND is_deleted = 0', [$textId]);
    fbv2_require($text && $text['kind'] === 'teacher' && hash_equals((string) $text['owner_netid'], $ownerNetid), 'Only the owner can share this passage.');
    fbv2_require(fbv2_can_author_text($recipientNetid), 'Recipient must be an approved teacher.');
    fbv2_sql('INSERT INTO fbv2_text_shares (text_id, recipient_netid, shared_by_netid) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE shared_by_netid = VALUES(shared_by_netid)', [$textId, $recipientNetid, $ownerNetid]);
}

function fbv2_texts_for_user(string $netid): array
{
    return fbv2_rows("SELECT t.*, v.id AS version_id, v.title, v.source, v.word_count, v.created_at AS version_created_at FROM fbv2_texts t JOIN fbv2_text_versions v ON v.text_id = t.id AND v.version_num = (SELECT MAX(v2.version_num) FROM fbv2_text_versions v2 WHERE v2.text_id = t.id) LEFT JOIN fbv2_text_shares s ON s.text_id = t.id AND s.recipient_netid = ? WHERE t.is_deleted = 0 AND ((t.owner_netid = ?) OR (t.kind = 'teacher' AND s.recipient_netid IS NOT NULL)) ORDER BY v.created_at DESC", [$netid, $netid]);
}

function fbv2_text_version(int $versionId): ?array
{
    $row = fbv2_row('SELECT v.*, t.kind, t.owner_netid, t.legacy_passage_id, t.is_deleted FROM fbv2_text_versions v JOIN fbv2_texts t ON t.id = v.text_id WHERE v.id = ?', [$versionId]);
    if (!$row) {
        return null;
    }
    foreach (['quiz_json', 'vocab_json', 'chunks_json'] as $name) {
        $row[$name] = $row[$name] !== null ? json_decode((string) $row[$name], true) : null;
    }
    return $row;
}

function fbv2_can_view_version(int $versionId, string $netid): bool
{
    $v = fbv2_text_version($versionId);
    if (!$v) {
        return false;
    }
    if ($v['kind'] === 'legacy') {
        return true;
    }
    if ($v['owner_netid'] === $netid && !$v['is_deleted']) {
        return true;
    }
    if ($v['kind'] === 'teacher') {
        if (!$v['is_deleted'] && fbv2_row('SELECT text_id FROM fbv2_text_shares WHERE text_id = ? AND recipient_netid = ?', [(int) $v['text_id'], $netid])) {
            return true;
        }
        return fbv2_row("SELECT i.id FROM fbv2_assignment_items i JOIN fbv2_assignments a ON a.id = i.assignment_id JOIN fbv2_course_memberships m ON m.course_id = a.course_id LEFT JOIN fbv2_lti_courses l ON l.course_id = a.course_id WHERE i.text_version_id = ? AND m.netid = ? AND a.status = ? AND (l.id IS NULL OR m.source = 'canvas') LIMIT 1", [$versionId, $netid, 'published']) !== null;
    }
    return false;
}

function fbv2_plain_legacy_html(string $html): string
{
    $html = preg_replace('/<\s*(script|style)\b[^>]*>.*?<\s*\/\1\s*>/is', '', $html);
    $html = preg_replace('/<\s*br\b[^>]*>/i', "\n", $html);
    $html = preg_replace('/<\s*\/(p|div|h[1-6]|li)\s*>/i', "\n\n", $html);
    $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plain = preg_replace('/[\t ]+/', ' ', $plain);
    $plain = preg_replace('/\n{3,}/', "\n\n", $plain);
    return trim($plain);
}

function fbv2_legacy_passages(): array
{
    return fbv2_rows('SELECT passage_id, title, author, source, length, lexile, library_id FROM Passages WHERE passage_text IS NOT NULL AND passage_text <> ? ORDER BY title', ['']);
}

function fbv2_snapshot_legacy_passage(int $passageId, string $netid): int
{
    $legacy = fbv2_row('SELECT passage_id, title, passage_text, source, vocabulary FROM Passages WHERE passage_id = ?', [$passageId]);
    fbv2_require($legacy !== null, 'Passage not found.');
    $body = fbv2_plain_legacy_html((string) $legacy['passage_text']);
    $title = trim((string) ($legacy['title'] ?: 'Untitled passage'));
    $source = trim((string) ($legacy['source'] ?? ''));
    $questions = fbv2_rows('SELECT question_id, question_text, correct_answer, distractor_1, distractor_2, distractor_3 FROM Questions WHERE passage_id = ? ORDER BY question_order, question_id', [$passageId]);
    $quiz = [];
    foreach ($questions as $q) {
        $raw = [(string) $q['correct_answer'], (string) $q['distractor_1'], (string) $q['distractor_2'], (string) $q['distractor_3']];
        $answers = [];
        foreach ($raw as $position => $answer) {
            if (trim($answer) !== '') {
                $answers[] = ['text' => trim($answer), 'correct' => $position === 0, 'sort' => hash('sha256', $passageId . ':' . $q['question_id'] . ':' . $position)];
            }
        }
        if (count($answers) >= 2 && trim((string) $q['question_text']) !== '') {
            usort($answers, static fn($a, $b) => strcmp($a['sort'], $b['sort']));
            $correctIndex = array_search(true, array_column($answers, 'correct'), true);
            $quiz[] = ['question' => trim((string) $q['question_text']), 'options' => array_column($answers, 'text'), 'correct_index' => $correctIndex];
        }
    }
    $vocabRows = fbv2_rows('SELECT word, definition, example FROM Vocabulary WHERE passage_id = ? ORDER BY vocab_id', [$passageId]);
    $vocab = [];
    foreach ($vocabRows as $v) {
        if (trim((string) $v['word']) !== '' && trim((string) $v['definition']) !== '') {
            $vocab[] = ['word' => (string) $v['word'], 'definition' => (string) $v['definition'], 'example' => (string) ($v['example'] ?? '')];
        }
    }
    if (!$vocab && trim((string) $legacy['vocabulary']) !== '') {
        $vocab = [['word' => 'Vocabulary notes', 'definition' => fbv2_plain_legacy_html((string) $legacy['vocabulary']), 'example' => '']];
    }
    $db = fbv2_db();
    $db->begin_transaction();
    try {
        fbv2_sql('INSERT INTO fbv2_texts (kind, legacy_passage_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)', ['legacy', $passageId]);
        $textId = (int) $db->insert_id;
        $existing = fbv2_row('SELECT id FROM fbv2_text_versions WHERE text_id = ? AND body = ? AND title = ? AND source = ? AND quiz_json = ? AND vocab_json = ? ORDER BY version_num DESC LIMIT 1', [$textId, $body, $title, $source, json_encode($quiz, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), json_encode($vocab, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        if ($existing) {
            $db->commit();
            return (int) $existing['id'];
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
    return fbv2_insert_version($textId, $netid, $title, $body, $source, $quiz, $vocab);
}

function fbv2_create_assignment(int $courseId, string $teacherNetid, string $title, string $instructions, ?string $dueAt, array $items): int
{
    fbv2_require(fbv2_can_manage_course($courseId, $teacherNetid), 'Only course teachers can create assignments.');
    $title = trim($title);
    fbv2_require($title !== '' && mb_strlen($title) <= 255, 'Enter an assignment title.');
    fbv2_require(count($items) >= 1 && count($items) <= 25, 'Choose 1 to 25 passages.');
    if ($dueAt !== null && $dueAt !== '') {
        fbv2_require((bool) preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $dueAt), 'Invalid due date.');
    } else {
        $dueAt = null;
    }
    $cleanItems = [];
    foreach ($items as $item) {
        fbv2_require(is_array($item), 'Invalid assignment passage.');
        $versionId = (int) ($item['text_version_id'] ?? 0);
        $version = fbv2_text_version($versionId);
        fbv2_require($version && !$version['is_deleted'] && fbv2_can_view_version($versionId, $teacherNetid) && $version['kind'] !== 'personal', 'Passage is unavailable to this teacher.');
        $raw = (array) ($item['requirements'] ?? []);
        $requirements = [];
        foreach (['reading', 'scroller', 'timer', 'quiz', 'vocab', 'chunks'] as $activity) {
            if (!empty($raw[$activity]) || in_array($activity, $raw, true)) {
                $requirements[] = $activity;
            }
        }
        fbv2_require($requirements !== [], 'Require at least one activity per passage.');
        fbv2_require(!in_array('quiz', $requirements, true) || count($version['quiz_json'] ?? []) > 0, 'Add quiz questions before requiring a quiz.');
        fbv2_require(!in_array('vocab', $requirements, true) || count($version['vocab_json'] ?? []) > 0, 'Add vocabulary before requiring vocabulary study.');
        $target = isset($item['wpm_target']) && $item['wpm_target'] !== '' ? (int) $item['wpm_target'] : null;
        fbv2_require($target === null || ($target >= 50 && $target <= 1000), 'Target WPM must be between 50 and 1000.');
        $cleanItems[] = [$versionId, $requirements, $target];
    }
    $db = fbv2_db();
    $db->begin_transaction();
    try {
        fbv2_sql('INSERT INTO fbv2_assignments (course_id, created_by_netid, title, instructions, due_at) VALUES (?, ?, ?, ?, ?)', [$courseId, $teacherNetid, $title, trim($instructions), $dueAt]);
        $assignmentId = (int) $db->insert_id;
        foreach ($cleanItems as $position => [$versionId, $requirements, $target]) {
            fbv2_sql('INSERT INTO fbv2_assignment_items (assignment_id, text_version_id, position, requirements_json, wpm_target) VALUES (?, ?, ?, ?, ?)', [$assignmentId, $versionId, $position + 1, json_encode($requirements, JSON_THROW_ON_ERROR), $target]);
        }
        $db->commit();
        return $assignmentId;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function fbv2_assignments_for_course(int $courseId): array
{
    return fbv2_rows("SELECT a.*, COUNT(i.id) AS passage_count FROM fbv2_assignments a LEFT JOIN fbv2_assignment_items i ON i.assignment_id = a.id WHERE a.course_id = ? AND a.status = 'published' GROUP BY a.id ORDER BY a.created_at DESC", [$courseId]);
}

function fbv2_assignment_detail(int $assignmentId): ?array
{
    $assignment = fbv2_row('SELECT * FROM fbv2_assignments WHERE id = ?', [$assignmentId]);
    if (!$assignment) {
        return null;
    }
    $assignment['items'] = fbv2_rows('SELECT i.*, v.title, v.body, v.word_count, v.quiz_json, v.vocab_json, v.chunks_json FROM fbv2_assignment_items i JOIN fbv2_text_versions v ON v.id = i.text_version_id WHERE i.assignment_id = ? ORDER BY i.position', [$assignmentId]);
    foreach ($assignment['items'] as &$item) {
        foreach (['requirements_json', 'quiz_json', 'vocab_json', 'chunks_json'] as $field) {
            $item[$field] = $item[$field] !== null ? json_decode((string) $item[$field], true) : null;
        }
    }
    unset($item);
    return $assignment;
}

function fbv2_record_attempt(string $netid, ?int $assignmentId, ?int $itemId, int $textVersionId, string $activity, array $data = []): int
{
    fbv2_require(in_array($activity, ['reading', 'scroller', 'timer', 'quiz', 'vocab', 'chunks'], true), 'Unknown activity.');
    $version = fbv2_text_version($textVersionId);
    fbv2_require($version && fbv2_can_view_version($textVersionId, $netid), 'Passage unavailable.');
    if ($assignmentId !== null) {
        $assignment = fbv2_row("SELECT course_id FROM fbv2_assignments WHERE id = ? AND status = 'published'", [$assignmentId]);
        fbv2_require($assignment && fbv2_can_access_course((int) $assignment['course_id'], $netid), 'Assignment unavailable.');
        $item = fbv2_row('SELECT id FROM fbv2_assignment_items WHERE id = ? AND assignment_id = ? AND text_version_id = ?', [$itemId, $assignmentId, $textVersionId]);
        fbv2_require($item !== null, 'Passage does not belong to this assignment.');
    } else {
        fbv2_require($itemId === null, 'Assignment item requires an assignment.');
    }
    $duration = isset($data['duration_ms']) ? (int) $data['duration_ms'] : null;
    $target = isset($data['target_wpm']) ? (int) $data['target_wpm'] : null;
    $wpm = null;
    $score = null;
    $correct = null;
    $total = null;
    $answers = null;
    if ($activity === 'timer') {
        fbv2_require($duration !== null && $duration >= 1000 && $duration <= 21600000 && !empty($data['finished']), 'Finish reading before saving a timed result.');
        $wpm = round(((int) $version['word_count']) * 60000 / $duration, 2);
    } elseif (in_array($activity, ['scroller', 'chunks'], true)) {
        if ($activity === 'chunks' && !empty($data['manual'])) {
            $target = null;
        } else {
            fbv2_require($target !== null && $target >= 50 && $target <= 1000, 'Choose a valid target speed.');
        }
        fbv2_require(!empty($data['finished']), 'Finish the activity before saving it.');
    } elseif ($activity === 'quiz') {
        $quiz = (array) ($version['quiz_json'] ?? []);
        fbv2_require($quiz !== [], 'This passage has no quiz.');
        $answers = $data['answers'] ?? [];
        fbv2_require(is_array($answers), 'Invalid quiz submission.');
        $correct = 0;
        $total = count($quiz);
        foreach ($quiz as $index => $question) {
            $selected = $answers[$index] ?? null;
            if (is_numeric($selected) && (int) $selected === (int) $question['correct_index']) {
                ++$correct;
            }
        }
        $score = round(100 * $correct / $total, 2);
    } else {
        fbv2_require(!empty($data['finished']), 'Mark the activity complete before saving it.');
    }
    $requestKey = isset($data['request_key']) ? trim((string) $data['request_key']) : null;
    if ($requestKey === '') {
        $requestKey = null;
    }
    fbv2_require($requestKey === null || strlen($requestKey) <= 64, 'Invalid request key.');
    if ($requestKey !== null) {
        $prior = fbv2_row('SELECT id FROM fbv2_attempts WHERE netid = ? AND request_key = ?', [$netid, $requestKey]);
        if ($prior) {
            return (int) $prior['id'];
        }
    }
    fbv2_sql('INSERT INTO fbv2_attempts (assignment_id, item_id, text_version_id, netid, activity, duration_ms, wpm, target_wpm, score_pct, quiz_correct, quiz_total, answers_json, request_key) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)', [
        $assignmentId, $itemId, $textVersionId, $netid, $activity, $duration, $wpm, $target, $score, $correct, $total, $answers !== null ? json_encode($answers, JSON_THROW_ON_ERROR) : null, $requestKey,
    ]);
    return (int) fbv2_db()->insert_id;
}

function fbv2_assignment_grade(int $assignmentId, string $netid): array
{
    $assignment = fbv2_assignment_detail($assignmentId);
    if (!$assignment) {
        return ['complete' => false, 'grade_pct' => null, 'completed_count' => 0, 'required_count' => 0];
    }
    $requiredCount = 0;
    $completedCount = 0;
    $quizScores = [];
    foreach ($assignment['items'] as $item) {
        foreach ((array) $item['requirements_json'] as $activity) {
            ++$requiredCount;
            $row = fbv2_row('SELECT MAX(score_pct) AS best_score, COUNT(*) AS attempts FROM fbv2_attempts WHERE item_id = ? AND netid = ? AND activity = ?', [(int) $item['id'], $netid, $activity]);
            if ((int) ($row['attempts'] ?? 0) > 0) {
                ++$completedCount;
                if ($activity === 'quiz') {
                    $quizScores[] = (float) $row['best_score'];
                }
            }
        }
    }
    $complete = $requiredCount > 0 && $completedCount === $requiredCount;
    $grade = $complete ? ($quizScores ? round(array_sum($quizScores) / count($quizScores), 2) : 100.0) : null;
    return ['complete' => $complete, 'grade_pct' => $grade, 'completed_count' => $completedCount, 'required_count' => $requiredCount];
}

function fbv2_assignment_report(int $assignmentId): array
{
    $assignment = fbv2_assignment_detail($assignmentId);
    fbv2_require($assignment !== null, 'Assignment not found.');
    $students = fbv2_rows("SELECT m.netid, u.full_name FROM fbv2_course_memberships m LEFT JOIN Users u ON u.netid = m.netid LEFT JOIN fbv2_lti_courses l ON l.course_id = m.course_id WHERE m.course_id = ? AND m.role = 'student' AND (l.id IS NULL OR m.source = 'canvas') ORDER BY u.full_name, m.netid", [(int) $assignment['course_id']]);
    foreach ($students as &$student) {
        $student['progress'] = fbv2_assignment_grade($assignmentId, (string) $student['netid']);
        $student['passages'] = [];
        foreach ($assignment['items'] as $item) {
            $attempts = fbv2_rows('SELECT activity, duration_ms, wpm, target_wpm, score_pct, completed_at FROM fbv2_attempts WHERE item_id = ? AND netid = ? ORDER BY completed_at, id', [(int) $item['id'], (string) $student['netid']]);
            $student['passages'][] = ['title' => $item['title'], 'requirements' => $item['requirements_json'], 'attempts' => $attempts];
        }
    }
    unset($student);
    return $students;
}

function fbv2_legacy_history(string $netid, int $limit = 100): array
{
    $limit = max(1, min($limit, 500));
    return fbv2_rows("SELECT h.id, h.passage_id, p.title, h.timed_reading_wpm, h.timed_reading_time, h.scrolled_reading, h.comprehension_quiz, h.date_modified FROM History h LEFT JOIN Passages p ON p.passage_id = h.passage_id WHERE h.netid = ? ORDER BY h.date_modified DESC, h.id DESC LIMIT {$limit}", [$netid]);
}
