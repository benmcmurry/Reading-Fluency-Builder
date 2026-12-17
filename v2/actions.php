<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/view.php';
$user = fbv2_require_user();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}
fbv2_check_csrf();
$netid = $user['netid'];
$action = (string) ($_POST['action'] ?? '');
$back = 'index.php';
try {
    switch ($action) {
        case 'create_course':
            $id = fbv2_create_course($netid, (string) ($_POST['title'] ?? ''), (string) ($_POST['description'] ?? ''));
            fbv2_flash('Course created. Share its join code with your students.');
            fbv2_go('course.php?id=' . $id);
        case 'join_course':
            $id = fbv2_join_course($netid, (string) ($_POST['join_code'] ?? ''));
            fbv2_flash('You joined the course.');
            fbv2_go('course.php?id=' . $id);
        case 'open_legacy':
            $versionId = fbv2_snapshot_legacy_passage((int) ($_POST['passage_id'] ?? 0), $netid);
            fbv2_go('practice.php?version_id=' . $versionId);
        case 'create_text':
        case 'update_text':
            $kind = (string) ($_POST['kind'] ?? 'teacher');
            $courseId = max(0, (int) ($_POST['course_id'] ?? 0));
            if ($courseId) fbv2_require($kind === 'teacher' && fbv2_can_manage_course($courseId, $netid), 'Course unavailable.');
            $quiz = json_decode((string) ($_POST['quiz_json'] ?? '[]'), true);
            $vocab = json_decode((string) ($_POST['vocab_json'] ?? '[]'), true);
            if (!is_array($quiz) || !is_array($vocab)) {
                throw new DomainException('Please review the questions and vocabulary.');
            }
            if ($kind === 'personal') {
                $quiz = [];
                $vocab = [];
            }
            if ($action === 'create_text') {
                $id = fbv2_create_text($netid, $kind, (string) ($_POST['title'] ?? ''), (string) ($_POST['body'] ?? ''), (string) ($_POST['source'] ?? ''), $quiz, $vocab);
            } else {
                $id = (int) ($_POST['text_id'] ?? 0);
                fbv2_update_text($id, $netid, (string) ($_POST['title'] ?? ''), (string) ($_POST['body'] ?? ''), (string) ($_POST['source'] ?? ''), $quiz, $vocab);
            }
            fbv2_flash('Passage saved.');
            fbv2_go('text.php?id=' . $id . ($courseId ? '&course_id=' . $courseId : ''));
        case 'delete_text':
            fbv2_delete_text((int) ($_POST['text_id'] ?? 0), $netid);
            fbv2_flash('Text removed from your library.');
            fbv2_go('texts.php');
        case 'share_text':
            fbv2_share_text((int) ($_POST['text_id'] ?? 0), $netid, trim((string) ($_POST['recipient_netid'] ?? '')));
            fbv2_flash('Passage shared with the selected teacher.');
            fbv2_go('texts.php');
        case 'add_coteacher':
            $courseId = (int) ($_POST['course_id'] ?? 0);
            $recipient = trim((string) ($_POST['netid'] ?? ''));
            fbv2_require(fbv2_can_manage_course($courseId, $netid) && fbv2_is_approved_teacher($recipient), 'Choose an approved teacher.');
            fbv2_require(fbv2_row('SELECT id FROM fbv2_lti_courses WHERE course_id = ?', [$courseId]) === null, 'Add Canvas co-teachers through Canvas.');
            fbv2_sql("INSERT INTO fbv2_course_memberships (course_id, netid, role, source) VALUES (?, ?, 'teacher', 'local') ON DUPLICATE KEY UPDATE role = IF(role = 'owner', role, 'teacher')", [$courseId, $recipient]);
            fbv2_flash('Co-teacher added.');
            fbv2_go('course.php?id=' . $courseId);
        case 'create_assignment':
            $courseId = (int) ($_POST['course_id'] ?? 0);
            $back = 'course.php?id=' . $courseId;
            fbv2_require(fbv2_can_manage_course($courseId, $netid));
            $rawItems = (array) ($_POST['items'] ?? []);
            $items = [];
            foreach ($rawItems as $key => $row) {
                if (!is_array($row) || empty($row['selected'])) {
                    continue;
                }
                $versionId = 0;
                if (str_starts_with((string) $key, 'legacy_')) {
                    $versionId = fbv2_snapshot_legacy_passage((int) substr((string) $key, 7), $netid);
                } elseif (str_starts_with((string) $key, 'version_')) {
                    $versionId = (int) substr((string) $key, 8);
                }
                $requirements = [];
                foreach ((array) ($row['requirements'] ?? []) as $required) {
                    $requirements[(string) $required] = true;
                }
                $items[] = ['text_version_id' => $versionId, 'requirements' => $requirements, 'wpm_target' => $row['wpm_target'] ?? null];
            }
            $due = trim((string) ($_POST['due_at'] ?? ''));
            $dueAt = null;
            if ($due !== '') {
                $localDue = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $due, new DateTimeZone('America/Denver'));
                fbv2_require($localDue !== false && $localDue->format('Y-m-d\TH:i') === $due, 'Enter a valid due date.');
                $dueAt = $localDue->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
            $id = fbv2_create_assignment($courseId, $netid, (string) ($_POST['title'] ?? ''), (string) ($_POST['instructions'] ?? ''), $dueAt, $items);
            fbv2_flash('Assignment created. To add it to Canvas, select it in the Canvas external-tool assignment picker.');
            fbv2_go('assignment.php?id=' . $id);
        case 'approve_teacher':
            fbv2_require(fbv2_is_admin($netid));
            $target = trim((string) ($_POST['netid'] ?? ''));
            fbv2_require((bool) preg_match('/^[A-Za-z0-9._-]{2,255}$/', $target), 'Enter a valid BYU NetID.');
            fbv2_sql('INSERT INTO fbv2_teacher_grants (netid, approved_by_netid) VALUES (?, ?) ON DUPLICATE KEY UPDATE approved_by_netid = VALUES(approved_by_netid)', [$target, $netid]);
            fbv2_flash('Teacher access approved.');
            fbv2_go('admin.php');
        case 'set_ai':
            fbv2_require(fbv2_is_admin($netid));
            $provider = (string) ($_POST['provider'] ?? 'openrouter');
            fbv2_require(in_array($provider, ['openrouter', 'openai'], true), 'Choose a valid provider.');
            fbv2_sql("INSERT INTO fbv2_settings (setting_key, setting_value) VALUES ('ai_provider', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [$provider]);
            fbv2_flash('AI provider updated. The OpenAI monthly cap remains $10.');
            fbv2_go('admin.php');
        default:
            throw new DomainException('Unknown action.');
    }
} catch (DomainException $e) {
    fbv2_flash($e->getMessage());
} catch (Throwable $e) {
    error_log('Fluency Builder v2 action failed: ' . get_class($e));
    fbv2_flash('Unable to save right now. Please try again.');
}
fbv2_go($back);
