<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/view.php';
$user = fbv2_require_user();
if (!fbv2_is_admin($user['netid'])) { http_response_code(403); exit('Admin access required.'); }
$grants = fbv2_rows('SELECT netid, approved_by_netid, created_at FROM fbv2_teacher_grants ORDER BY created_at DESC LIMIT 100');
$provider = fbv2_row("SELECT setting_value FROM fbv2_settings WHERE setting_key = 'ai_provider'")['setting_value'] ?? 'openrouter';
$usage = fbv2_row("SELECT COALESCE(SUM(COALESCE(actual_usd, reservation_usd)),0) AS amount, COUNT(*) AS requests FROM fbv2_ai_usage WHERE provider = 'openai' AND created_at >= DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-01')") ?: ['amount' => 0, 'requests' => 0];
fbv2_view_header('Admin', $user);
?>
<h1>Fluency Builder administration</h1>
<div class="fbv2-grid">
    <section class="fbv2-card"><h2>Approve teacher</h2><form action="actions.php" method="post"><input type="hidden" name="csrf" value="<?= fbv2_e(fbv2_csrf_token()) ?>"><input type="hidden" name="action" value="approve_teacher"><div class="fbv2-field"><label for="teacher-netid">BYU NetID</label><input id="teacher-netid" name="netid" required></div><button class="btn-byu" type="submit">Approve</button></form></section>
    <section class="fbv2-card"><h2>AI chunking</h2><p>OpenRouter uses verified free models. OpenAI is limited to $10 each month; local chunking works when neither provider is available.</p><p><strong>OpenAI usage this month:</strong> $<?= fbv2_e(number_format((float) $usage['amount'], 2)) ?> of $10 · <?= (int) $usage['requests'] ?> requests</p><form action="actions.php" method="post"><input type="hidden" name="csrf" value="<?= fbv2_e(fbv2_csrf_token()) ?>"><input type="hidden" name="action" value="set_ai"><div class="fbv2-field"><label for="provider">Preferred provider</label><select id="provider" name="provider"><option value="openrouter" <?= $provider === 'openrouter' ? 'selected' : '' ?>>OpenRouter free first</option><option value="openai" <?= $provider === 'openai' ? 'selected' : '' ?>>OpenAI first</option></select></div><button class="btn-byu" type="submit">Save preference</button></form></section>
</div>
<section class="fbv2-card" style="margin-top:1.5rem"><h2>Approved teachers</h2><?php if (!$grants): ?><p>No additional teachers approved yet.</p><?php endif; ?><ul class="fbv2-list"><?php foreach ($grants as $grant): ?><li><?= fbv2_e($grant['netid']) ?> <span class="fbv2-meta">approved <?= fbv2_e($grant['created_at']) ?></span></li><?php endforeach; ?></ul></section>
<?php fbv2_view_footer(); ?>
