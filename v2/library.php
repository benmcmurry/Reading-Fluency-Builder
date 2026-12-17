<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/view.php';
$user = fbv2_require_user();
$passages = fbv2_legacy_passages();
fbv2_view_header('Reading library', $user);
?>
<h1>Reading library</h1>
<p class="fbv2-lede">Practice with a passage from the existing Fluency Builder library.</p>
<div class="fbv2-field"><label for="library-search">Find a passage</label><input id="library-search" type="search" placeholder="Search by title or library"></div>
<div class="fbv2-grid" id="library-results">
<?php foreach ($passages as $passage): ?>
    <section class="fbv2-card fbv2-library-item" data-search="<?= fbv2_e(mb_strtolower((string) $passage['title'] . ' ' . (string) ($passage['library_id'] ?? ''))) ?>">
        <h2><?= fbv2_e($passage['title']) ?></h2>
        <p class="fbv2-meta"><?= fbv2_e($passage['library_id'] ?? 'Library') ?><?php if ($passage['lexile'] !== null): ?> · Lexile <?= (int) $passage['lexile'] ?>L<?php endif; ?></p>
        <form action="actions.php" method="post"><input type="hidden" name="csrf" value="<?= fbv2_e(fbv2_csrf_token()) ?>"><input type="hidden" name="action" value="open_legacy"><input type="hidden" name="passage_id" value="<?= (int) $passage['passage_id'] ?>"><button class="btn-byu" type="submit">Practice</button></form>
    </section>
<?php endforeach; ?>
</div>
<script>document.getElementById('library-search').addEventListener('input',event=>{const q=event.target.value.trim().toLowerCase();document.querySelectorAll('.fbv2-library-item').forEach(card=>card.hidden=!card.dataset.search.includes(q));});</script>
<?php fbv2_view_footer(); ?>
