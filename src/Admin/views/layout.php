<?php
$cur = (string)($_GET['p'] ?? 'dashboard');
$alias = ['server' => 'servers', 'serverform' => 'servers', 'account' => 'account'];
$cur = $alias[$cur] ?? $cur;
$nav = [
    'ภาพรวม'         => ['dashboard' => 'แดชบอร์ด', 'history' => 'ประวัติการทำงาน'],
    'ผู้ช่วย AI'      => ['ai' => 'สนทนา', 'aiproviders' => 'ผู้ให้บริการ / โมเดล'],
    'MCP Server'     => ['servers' => 'รายการเซิร์ฟเวอร์', 'presets' => 'เทมเพลต', 'mobile' => 'เชื่อม Claude มือถือ'],
    'โครงสร้างพื้นฐาน' => ['proxmox' => 'เครื่อง Proxmox', 'network' => 'อุปกรณ์เครือข่าย', 'tools' => 'เปิด/ปิด tool'],
    'ระบบ'           => ['requirements' => 'ตรวจ Package', 'account' => 'บัญชีผู้ใช้'],
];
$v = fn(string $f) => @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/' . $f);
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf" content="<?= h($app->csrf()) ?>">
<title><?= h($title) ?> · MCP Manager</title>
<link rel="icon" type="image/svg+xml" href="assets/favicon.svg?v=<?= $v('favicon.svg') ?>">
<link rel="stylesheet" href="assets/style.css?v=<?= $v('style.css') ?>">
<script src="assets/app.js?v=<?= $v('app.js') ?>" defer></script>
</head>
<body class="<?= $isLoggedIn ? 'shell' : 'bare' ?>">
<?php if ($isLoggedIn): ?>
<aside class="side">
  <a class="brand" href="<?= h($app->url('dashboard')) ?>"><span class="mark">▚</span> MCP<b>Manager</b></a>
  <nav>
  <?php foreach ($nav as $group => $items): ?>
    <div class="navgroup">
      <span class="navlabel"><?= h($group) ?></span>
      <?php foreach ($items as $k => $label): ?>
        <a href="<?= h($app->url($k)) ?>" class="<?= $cur === $k ? 'on' : '' ?>"><?= h($label) ?></a>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
  </nav>
  <div class="sidefoot">
    <span class="who"><?= h($_SESSION['user'] ?? '') ?></span>
    <a href="<?= h($app->url('logout')) ?>">ออกจากระบบ</a>
  </div>
</aside>
<?php endif; ?>
<main>
<?php if ($isLoggedIn): ?>
  <div class="topline"><button type="button" class="helptoggle" data-help-toggle aria-pressed="false" title="แสดง/ซ่อนคำอธิบายในหน้านี้">? คำอธิบาย</button></div>
<?php endif; ?>
<?php if ($flash): ?><div class="flash <?= h($flash[0]) ?>"><?= h($flash[1]) ?></div><?php endif; ?>
<?= $content ?>
</main>
</body>
</html>
