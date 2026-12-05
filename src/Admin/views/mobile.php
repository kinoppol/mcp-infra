<h1>เชื่อม Claude (เว็บ / Android / iOS)</h1>
<div class="card help">
  <p>แอป Claude บนมือถือ<b>ไม่สามารถ</b>รัน MCP แบบ stdio หรือใส่ Bearer token เองได้ ต้องเพิ่มเป็น <b>Custom Connector</b> (Remote MCP)
  โดยตั้งค่าครั้งเดียวที่ claude.ai แล้วจะซิงก์ลงแอปมือถือของบัญชีเดียวกัน ระบบนี้รองรับ OAuth 2.1 (PKCE + Dynamic Client Registration) ให้แล้ว
  — ผู้ใช้ล็อกอินด้วยบัญชีผู้ดูแลของระบบนี้ตอนเชื่อมต่อ</p>
</div>

<h2>URL สำหรับ Connector</h2>
<div class="cmd">
  <pre class="code"><?= h($base) ?>/</pre>
  <div class="btns"><button type="button" class="btn sm" data-copy>คัดลอก URL</button></div>
</div>

<h2>ตรวจความพร้อม</h2>
<?php foreach ($checks as [$id, $ok, $label, $hint]): ?>
  <div class="req <?= $ok ? 'ok' : 'fail' ?>"><div class="req-h"><span class="ico"><?= $ok ? '✔' : '✖' ?></span><b><?= h($label) ?></b>
    <?php if (!$ok && $hint): ?><span class="muted"><?= h($hint) ?></span><?php endif; ?></div></div>
<?php endforeach; ?>

<h2>ขั้นตอน</h2>
<ol class="howto">
  <li>ทำให้ URL ข้างบนเข้าถึงได้จากอินเทอร์เน็ตด้วย HTTPS (ตัวอย่างด้านล่าง) แล้วตั้ง <code>PUBLIC_URL</code> ใน config.php ให้ตรงกับ URL สาธารณะ</li>
  <li>เปิด <b>claude.ai → Settings → Connectors → Add custom connector</b> ใส่ชื่อและ URL ด้านบน แล้วกด Add (ต้องเป็นแผนที่รองรับ Custom Connector)</li>
  <li>กด Connect → หน้าล็อกอินของระบบนี้จะเด้งขึ้น → ใส่บัญชีผู้ดูแล → กด "อนุญาต"</li>
  <li>เปิดแอป Claude บน Android/iOS (บัญชีเดียวกัน) → เปิดสวิตช์ connector นี้ในแชต</li>
</ol>

<h2>เปิดออกอินเทอร์เน็ตแบบปลอดภัย (Cloudflare Tunnel)</h2>
<div class="cmd">
  <div class="cmd-h"><b>ทดลองชั่วคราว</b><span class="muted"> — จะได้ URL https://xxxx.trycloudflare.com (ต่อท้าย path ของโปรเจกต์ เช่น /mcp-infra/public/)</span></div>
  <pre class="code">cloudflared tunnel --url http://localhost:80</pre>
  <div class="btns"><button type="button" class="btn sm" data-copy>คัดลอก</button></div>
</div>
<div class="card warn">
  <b>ข้อควรระวัง</b>
  <ul>
    <li>MCP ตัวนี้สั่งงาน Proxmox/pfSense/RADIUS ได้ — เปิดสาธารณะเฉพาะ path ของ MCP endpoint (ไม่ต้องเปิด <code>/admin</code> ออกนอก) และตั้ง <code>READ_ONLY</code> ถ้าต้องการอ่านอย่างเดียว</li>
    <li>ถ้าใช้ Apache บน Debian ให้แก้ <code>Require ip</code> ใน vhost ให้เข้าถึงจากภายนอกได้ และเพิ่ม <code>Alias /.well-known</code> ตามไฟล์ deploy/apache-debian.conf</li>
    <li>การเชื่อมจาก Claude เป็นการเรียกจากคลาวด์ของ Anthropic ไม่ใช่จากมือถือโดยตรง จึงต้องเข้าถึงได้จากภายนอกแม้มือถืออยู่ในวง LAN เดียวกัน</li>
    <li><?= $publicSet ? 'PUBLIC_URL ตั้งไว้แล้ว' : 'ยังไม่ได้ตั้ง PUBLIC_URL — ระบบเดาจาก Host ของคำขอปัจจุบัน ซึ่งอาจผิดเมื่ออยู่หลัง proxy' ?></li>
  </ul>
</div>
