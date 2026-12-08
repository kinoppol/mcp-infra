<?php
// ปลายทาง redirect_uri ของ SSO RVC-ONE (/auth/callback → ไฟล์นี้ ผ่าน .htaccess · ห้ามตั้งชื่อ callback.php เพราะ MultiViews)
// IdP POST กลับมาแบบ cross-site — cookie session (SameSite=Strict) จึงไม่ถูกส่งมา
// หน้านี้ไม่เปิด session: แค่ส่งฟิลด์ต่อไปยังหน้าจัดการจากเว็บเราเอง (same-site) เพื่อให้ตรวจ state กับ session ได้
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; form-action 'self' https:; frame-ancestors 'none'");
header('Cache-Control: no-store');

$target = '../admin/index.php?p=ssocallback';
// redirect_uri ที่ลงทะเบียนเป็น http แต่เว็บจริงใช้ https: ส่งต่อไปที่ https (cookie session ตั้งเป็น Secure ส่งทาง http ไม่ได้)
// ยกเว้น localhost / IP ที่มักไม่มี https
$https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$host = (string)($_SERVER['HTTP_HOST'] ?? '');
$bare = preg_replace('/:\d+$/', '', $host);
if (!$https && $bare !== '' && $bare !== 'localhost' && !filter_var(trim($bare, '[]'), FILTER_VALIDATE_IP) && preg_match('/^[A-Za-z0-9.-]+$/', $bare)) {
    $dir = rtrim(str_replace('\\', '/', dirname(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/auth/sso-callback.php')))), '/');
    $target = 'https://' . $bare . $dir . '/admin/index.php?p=ssocallback';
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    // GET: ผู้ใช้กดไม่อนุญาต (?error=access_denied) หรือข้อมูล POST หายระหว่างทาง
    $q = array_intersect_key($_GET, ['error' => 1, 'error_description' => 1]);
    if (!$q) $q = ['error' => 'no_post'];
    header('Location: ' . $target . '&' . http_build_query(array_map('strval', $q)), true, 303);
    exit;
}
$f = [];
foreach (['token_id', 'token_key', 'state'] as $k) $f[$k] = substr((string)($_POST[$k] ?? ''), 0, 512);
$h = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>กำลังเข้าสู่ระบบ…</title><link rel="stylesheet" href="../admin/assets/style.css"></head>
<body class="bare"><main><div class="narrow"><div class="card">
<form method="post" action="<?= $h($target) ?>" data-sso-relay>
<?php foreach ($f as $k => $v): ?><input type="hidden" name="<?= $h($k) ?>" value="<?= $h($v) ?>">
<?php endforeach; ?><input type="hidden" name="relay" value="1">
<p>กำลังเข้าสู่ระบบด้วย RVC-ONE…</p>
<button class="btn" type="submit">ดำเนินการต่อ</button>
</form></div></div></main>
<script src="../admin/assets/sso.js"></script>
</body></html>
