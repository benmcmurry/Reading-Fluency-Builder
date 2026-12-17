<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/shared-ui/layout.php';

function fbv2_flash(string $message): void
{
    $_SESSION['fbv2_flash'] = $message;
}

function fbv2_view_header(string $title, array $user, string $active = ''): void
{
    $displayName = (string) ($user['name'] ?? $user['netid'] ?? 'Student');
    $netid = (string) ($user['netid'] ?? '');
    $teacher = $netid !== '' && fbv2_can_author_text($netid);
    $admin = $netid !== '' && fbv2_is_admin($netid);
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= fbv2_e($title) ?> · Fluency Builder</title>
    <link rel="stylesheet" href="../../shared-ui/theme.css">
    <link rel="stylesheet" href="<?= fbv2_e(fbv2_base_url()) ?>/assets/style.css">
    <script defer src="<?= fbv2_e(shared_ui_asset_url('ui.js')) ?>"></script>
</head>
<body>
<?php
    $menu = [];
    if ($teacher) {
        $menu[] = ['label' => 'Create passage', 'href' => fbv2_base_url() . '/text.php'];
    }
    if ($admin) {
        $menu[] = ['label' => 'Admin', 'href' => fbv2_base_url() . '/admin.php'];
    }
    shared_ui_render_header([
        'brand_href' => fbv2_base_url() . '/index.php',
        'brand_label' => 'Fluency Builder',
        'brand_image' => shared_ui_asset_url('assets/img/elc.png'),
        'brand_image_alt' => 'English Language Center',
        'brand_title' => 'Fluency Builder',
        'nav_items' => [
            ['label' => 'Dashboard', 'href' => fbv2_base_url() . '/index.php'],
            ['label' => 'Library', 'href' => fbv2_base_url() . '/library.php'],
            ['label' => 'My texts', 'href' => fbv2_base_url() . '/texts.php'],
        ],
        'user' => ['name' => $displayName],
        'display_name' => $displayName,
        'auth_href' => fbv2_base_url() . '/index.php',
        'logout_href' => fbv2_base_url() . '/logout.php',
        'sign_in_label' => 'Log in',
        'sign_out_label' => 'Logout',
        'menu_items' => $menu,
    ]);
    $flash = $_SESSION['fbv2_flash'] ?? null;
    unset($_SESSION['fbv2_flash']);
    ?>
<main class="fbv2-main" id="main">
<?php if ($flash): ?><p class="fbv2-notice" role="status"><?= fbv2_e($flash) ?></p><?php endif; ?>
<?php
}

function fbv2_view_footer(): void
{
    ?></main><?php
    shared_ui_render_footer([
        'columns' => [
            ['title' => 'Fluency Builder', 'items' => [
                ['label' => 'Dashboard', 'href' => fbv2_base_url() . '/index.php'],
                ['label' => 'Reading library', 'href' => fbv2_base_url() . '/library.php'],
            ]],
            ['title' => 'Support', 'items' => [
                ['label' => 'English Language Center', 'href' => 'https://elc.byu.edu'],
            ]],
        ],
        'note' => 'Reading practice for the BYU English Language Center.',
    ]);
    ?></body></html><?php
}
