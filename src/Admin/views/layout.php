<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf" content="<?= h($app->csrf()) ?>">
<title><?= h($title) ?> · MCP Manager</title>
<link rel="stylesheet" href="assets/style.css?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/style.css') ?>">
<script src="assets/app.js?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/app.js') ?>" defer></script>
</head>
<body>
<?php if ($isLoggedIn): ?>
<header class="top">
  <a class="brand" href="<?= h($app->url('dashboard')) ?>">⚙ MCP Manager</a>
  <nav>
    <a href="<?= h($app->url('dashboard')) ?>">แดชบอร์ด</a>
    <a href="<?= h($app->url('ai')) ?>">ผู้ช่วย AI</a>
    <a href="<?= h($app->url('aiproviders')) ?>">ผู้ให้บริการ AI</a>
    <a href="<?= h($app->url('servers')) ?>">เซิร์ฟเวอร์</a>
    <a href="<?= h($app->url('presets')) ?>">เทมเพลต</a>
    <a href="<?= h($app->url('proxmox')) ?>">Proxmox</a>
    <a href="<?= h($app->url('requirements')) ?>">ตรวจ Package</a>
    <a href="<?= h($app->url('mobile')) ?>">Claude มือถือ</a>
    <a href="<?= h($app->url('history')) ?>">ประวัติ</a>
    <a href="<?= h($app->url('account')) ?>"><?= h($_SESSION['user'] ?? '') ?></a>
    <a href="<?= h($app->url('logout')) ?>">ออก</a>
  </nav>
</header>
<?php endif; ?>
<main>
<?php if ($flash): ?><div class="flash <?= h($flash[0]) ?>"><?= h($flash[1]) ?></div><?php endif; ?>
<?= $content ?>
</main>
</body>
</html>
