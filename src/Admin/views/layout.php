<?php
require_once __DIR__ . '/_icons.php';
$cur = (string)($_GET['p'] ?? 'dashboard');
$alias = ['server' => 'servers', 'serverform' => 'servers', 'account' => 'account'];
$cur = $alias[$cur] ?? $cur;
// เมนูหลัก 6 หมวด — หน้าย่อยในหมวดเดียวกันแสดงเป็นแท็บบนหัวหน้า (key แรก = หน้าที่เปิดเมื่อกดเมนู)
$nav = [
    'dashboard' => ['ภาพรวม',      ['dashboard' => 'แดชบอร์ด', 'history' => 'ประวัติการทำงาน']],
    'ai'        => ['ผู้ช่วย AI',    ['ai' => 'สนทนา', 'aiproviders' => 'ผู้ให้บริการ / โมเดล']],
    'network'   => ['เครือข่าย',     ['network' => 'อุปกรณ์เครือข่าย', 'topology' => 'ผังเครือข่าย', 'floorplan' => 'ผังติดตั้ง AP', 'guestpass' => 'แขก WiFi']],
    'proxmox'   => ['Proxmox',     ['proxmox' => 'เครื่อง Proxmox']],
    'servers'   => ['MCP Server',  ['servers' => 'เซิร์ฟเวอร์', 'tools' => 'เปิด/ปิด tool', 'presets' => 'เทมเพลต', 'mobile' => 'เชื่อม Claude มือถือ']],
    'users'     => ['ระบบ',        ['users' => 'ผู้ใช้งาน', 'requirements' => 'ตรวจ Package', 'database' => 'ฐานข้อมูล', 'update' => 'อัปเดตระบบ', 'account' => 'บัญชีของฉัน']],
];
if ($isLoggedIn && !$app->isAdmin()) {   // ซ่อนหน้าที่เฉพาะ admin
    $adminOnly = array_flip(['presets', 'users', 'requirements', 'database', 'update', 'proxmox', 'guestpass']);
    if (($app->me()['role'] ?? '') !== 'operator') $adminOnly['servers'] = 0;   // ผู้ปฏิบัติงานเห็น MCP Server ที่ได้รับมอบหมาย
    foreach ($nav as $k => [$lbl, $items]) {
        $items = array_diff_key($items, $adminOnly);
        unset($nav[$k]);
        if ($items && array_keys($items) !== ['account']) $nav[array_key_first($items)] = [$lbl, $items];   // "บัญชีของฉัน" อย่างเดียว → ใช้ลิงก์ที่การ์ดผู้ใช้แทน
    }
}
if ($isLoggedIn && \Mcp\Access::isGuest($app->me())) {   // ผู้เยี่ยมชม: สถานะอุปกรณ์ + ผังเครือข่ายเท่านั้น
    $nav = ['dashboard' => ['ภาพรวม', ['dashboard' => 'สถานะอุปกรณ์']], 'topology' => ['ผังเครือข่าย', ['topology' => 'ผังเครือข่าย']]];
}
$section = null; $crumb = '';
foreach ($nav as $k => [$lbl, $items]) if (isset($items[$cur])) { $section = $k; $crumb = $lbl; }
if ($crumb === $title) $crumb = '';   // ไม่ให้ซ้ำ เช่น "ผู้ช่วย AI / ผู้ช่วย AI"
$theme = in_array($_COOKIE['theme'] ?? '', ['light', 'dark'], true) ? $_COOKIE['theme'] : 'system';   // สว่าง / มืด / ตามระบบ
$v = fn(string $f) => @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/' . $f);
$me = $isLoggedIn ? $app->me() : null;
$uname = (string)($_SESSION['user'] ?? '');
$initial = mb_strtoupper(mb_substr(($me['display_name'] ?? '') ?: $uname, 0, 1)) ?: '?';
?>
<!doctype html>
<html lang="th"<?= $theme !== 'system' ? ' data-theme="' . $theme . '"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,interactive-widget=resizes-content">
<meta name="csrf" content="<?= h($app->csrf()) ?>">
<title><?= h($title) ?> · MCP Manager</title>
<link rel="icon" type="image/svg+xml" href="assets/favicon.svg?v=<?= $v('favicon.svg') ?>">
<link rel="stylesheet" href="assets/style.css?v=<?= $v('style.css') ?>">
<script src="assets/app.js?v=<?= $v('app.js') ?>" defer></script>
</head>
<body class="<?= $isLoggedIn ? 'shell' . (($_COOKIE['nav'] ?? '') === 'rail' ? ' nav-rail' : '') : 'bare' ?>">
<?php if ($isLoggedIn): ?>
<aside class="side" id="sidenav">
  <a class="brand" href="<?= h($app->url('dashboard')) ?>"><span class="mark" aria-hidden="true"></span><span>MCP <b>Manager</b></span></a>
  <nav>
  <?php foreach ($nav as $k => [$lbl, $items]): ?>
    <a href="<?= h($app->url($k)) ?>" title="<?= h($lbl) ?>"<?= $section === $k ? ' class="on" aria-current="page"' : '' ?>><?= icon($k === 'users' ? 'settings' : $k) ?><span><?= h($lbl) ?></span></a>
  <?php endforeach; ?>
  </nav>
  <div class="sidefoot">
    <a class="me" href="<?= h(\Mcp\Access::isGuest($me) ? $app->url('dashboard') : $app->url('account')) ?>" title="<?= \Mcp\Access::isGuest($me) ? h($me['display_name'] ?? '') : 'บัญชีของฉัน' ?>"<?= $cur === 'account' ? ' aria-current="page"' : '' ?>>
      <span class="avatar-sm" aria-hidden="true"><?= h($initial) ?></span>
      <span class="who"><b><?= h($uname) ?></b><?php if ($me): ?><span><?= h(\Mcp\Access::ROLES[$me['role']] ?? $me['role']) ?></span><?php endif; ?></span>
    </a>
    <a class="iconlink" href="<?= h($app->url('logout')) ?>" title="ออกจากระบบ" aria-label="ออกจากระบบ"><?= icon('logout') ?></a>
  </div>
</aside>
<div class="scrim" data-nav-close></div>
<?php endif; ?>
<main>
  <div class="topline">
    <?php if ($isLoggedIn): ?>
      <button type="button" class="iconbtn navtoggle" data-nav-toggle aria-controls="sidenav" aria-expanded="<?= ($_COOKIE['nav'] ?? '') === 'rail' ? 'false' : 'true' ?>" aria-label="ย่อ/ขยายเมนู" title="ย่อ/ขยายเมนู"><?= icon('menu') ?></button>
      <span class="crumb"><?= h($crumb) ?><?php if ($crumb !== ''): ?><span class="sep">/</span><?php endif; ?><b><?= h($title) ?></b></span>
    <?php endif; ?>
    <span class="topactions">
      <?php if ($isLoggedIn): ?>
      <details class="menu alerts" data-alerts>
        <summary class="alertbtn" aria-label="การแจ้งเตือน" title="ปัญหาที่ยังค้างอยู่"><?= icon('bell') ?><span class="alertbadge" data-alerts-count hidden></span></summary>
        <div class="menu-list alertpanel" role="region" aria-label="ปัญหาที่ยังค้างอยู่">
          <div class="alerthead"><b>ปัญหาที่ยังค้างอยู่</b><button type="button" class="btn sm sec" data-alerts-refresh>ตรวจใหม่</button></div>
          <div class="alertlist" data-alerts-list><p class="muted small alertempty">กำลังตรวจ…</p></div>
        </div>
      </details>
      <?php endif; ?>
      <?php if ($isLoggedIn): ?><button type="button" class="helptoggle" data-help-toggle aria-pressed="false" title="แสดง/ซ่อนคำอธิบายในหน้านี้"><?= icon('help') ?><span>คำอธิบาย</span></button><?php endif; ?>
      <span class="themeswitch" role="group" aria-label="โหมดแสดงผล">
        <?php foreach (['light' => 'สว่าง', 'dark' => 'มืด', 'system' => 'ตามระบบ'] as $m => $lbl): ?>
          <button type="button" data-theme-set="<?= $m ?>" aria-pressed="<?= $theme === $m ? 'true' : 'false' ?>" title="<?= $lbl ?>" aria-label="<?= $lbl ?>"><?= icon($m) ?></button>
        <?php endforeach; ?>
      </span>
    </span>
  </div>
<?php if ($section !== null && count($nav[$section][1]) > 1): ?>
  <nav class="subtabs" aria-label="<?= h($nav[$section][0]) ?>">
    <?php foreach ($nav[$section][1] as $k => $label): ?>
      <a href="<?= h($app->url($k)) ?>"<?= $cur === $k ? ' class="on" aria-current="page"' : '' ?>><?= h($label) ?></a>
    <?php endforeach; ?>
  </nav>
<?php endif; ?>
<?php if ($flash): ?><div class="flash <?= h($flash[0]) ?>"><?= h($flash[1]) ?></div><?php endif; ?>
<?= $content ?>
</main>
</body>
</html>
