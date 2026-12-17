<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/view.php';
$user = fbv2_require_user();
$netid = $user['netid'];
$texts = fbv2_texts_for_user($netid);
fbv2_view_header('My texts', $user);
?>
<h1>My texts</h1>
<p class="fbv2-lede">Your personal passages stay private. Teacher passages are available to colleagues only when you share them.</p>
<div class="fbv2-actions"><a class="btn-byu" href="text.php?personal=1">Add personal text</a><?php if (fbv2_can_author_text($netid)): ?><a class="btn-outline-byu" href="text.php">Create teacher passage</a><?php endif; ?></div>
<?php if (!$texts): ?><p>You have no saved texts yet.</p><?php endif; ?>
<div class="fbv2-grid">
<?php foreach ($texts as $text): ?>
    <?php $owned = (string) ($text['owner_netid'] ?? '') === $netid; ?>
    <section class="fbv2-card">
        <h2><?= fbv2_e($text['title']) ?></h2>
        <p class="fbv2-meta"><?= $text['kind'] === 'personal' ? 'Private practice' : ($owned ? 'Teacher passage' : 'Shared by a colleague') ?> · <?= (int) $text['word_count'] ?> words</p>
        <div class="fbv2-actions"><a class="btn-byu" href="practice.php?version_id=<?= (int) $text['version_id'] ?>">Practice</a><?php if ($owned): ?><a class="btn-outline-byu" href="text.php?id=<?= (int) $text['id'] ?>">Edit</a><?php endif; ?></div>
        <?php if ($owned && $text['kind'] === 'teacher'): ?>
        <form action="actions.php" method="post">
            <input type="hidden" name="csrf" value="<?= fbv2_e(fbv2_csrf_token()) ?>"><input type="hidden" name="action" value="share_text"><input type="hidden" name="text_id" value="<?= (int) $text['id'] ?>">
            <div class="fbv2-field"><label for="share-<?= (int) $text['id'] ?>">Share with approved teacher’s BYU NetID</label><input id="share-<?= (int) $text['id'] ?>" name="recipient_netid" required></div>
            <button type="submit" class="btn-outline-byu">Share passage</button>
        </form>
        <?php endif; ?>
        <?php if ($owned): ?>
        <form action="actions.php" method="post" onsubmit="return confirm('Remove this text from your library? Existing assignments will keep their saved version.');">
            <input type="hidden" name="csrf" value="<?= fbv2_e(fbv2_csrf_token()) ?>"><input type="hidden" name="action" value="delete_text"><input type="hidden" name="text_id" value="<?= (int) $text['id'] ?>">
            <button class="btn-danger-byu" type="submit">Remove</button>
        </form>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</div>
<?php fbv2_view_footer(); ?>
