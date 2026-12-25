<?php
use Mcp\Admin\App;
$csrf = '<input type="hidden" name="_csrf" value="' . h($app->csrf()) . '">';
$isAdmin = $app->isAdmin();
$help = [
    'pfsense' => 'แพ็กเกจ REST API (pfrest) ไม่อยู่ใน Package Manager — ติดตั้งที่ Diagnostics › Command Prompt (หรือ SSH) ด้วยคำสั่ง pkg-static add https://github.com/pfrest/pfSense-pkg-RESTAPI/releases/latest/download/pfSense-<เวอร์ชัน>-pkg-RESTAPI.pkg (เวอร์ชันตามหน้า Dashboard เช่น 2.8.1 · ดูชื่อไฟล์ที่มีจริงในหน้า Releases) · หลังอัปเกรด pfSense ต้องติดตั้งใหม่ · จากนั้น System › REST API › Settings: ติ๊ก Enabled · Authentication Methods เลือก Key (Ctrl+คลิกเพื่อเลือกเพิ่มโดยไม่ยกเลิกตัวเดิม) · Allowed Interfaces เลือกขาที่เครื่อง MCP เข้ามา (ไม่เลือกเลย = ทุกขา) · Read Only ปิดไว้ถ้าจะใช้ tool ที่แก้ไขระบบ → Save → แท็บ Keys สร้าง key (ใช้ user สิทธิ์จำกัด) · แท็บ Access List จำกัด IP ที่เรียกได้ · URL ใส่แบบเดียวกับที่เปิดหน้าเว็บ pfSense (มีพอร์ตถ้าไม่ใช่ 443) ไม่ต้องใส่ /api/v2',
    'omada' => 'Controller 5.9 ขึ้นไป: เลือก Global View (มุมซ้ายบน ไม่ใช่หน้าของ site) › Settings › Platform Integration › Open API › Add New App → โหมด Client (Client Credentials), สิทธิ์เริ่มที่ Viewer, เลือก site ที่ให้เข้าถึง → คัดลอก Client ID, Client Secret แล้วกดไอคอนรูปตาเพื่อดู Omada ID และ Interface Access Address (ใช้เป็น URL) · URL บนแถบที่อยู่ตอนเปิดผ่าน omada cloud (…tplinkcloud.com/omada/…?token=…) ใช้ไม่ได้ · controller ที่ติดตั้งเอง/OC200 ใช้ที่อยู่ในวง LAN เช่น https://IP:8043 หรือ https://IP และเครื่องนี้ต้องเข้าถึงได้ · Cloud-Based Controller ใช้ URL northbound ที่แสดงในหน้านั้น',
    'mikrotik' => 'ใช้ได้กับ router และสวิตช์ CRS ที่รัน RouterOS (สวิตช์ SwOS ไม่มี API) · เลือกช่องทางจาก URL: RouterOS v6 ใช้ apis://IP (พอร์ต 8729) — เปิดที่ IP › Services › api-ssl และต้องมีใบรับรอง (System › Certificates สร้าง CA แล้ว sign ใบรับรองด้วย CA นั้น จากนั้นเลือกใน api-ssl) · ในวงภายในใช้ api://IP (พอร์ต 8728 ไม่เข้ารหัส) ได้ · RouterOS v7.1+ ใช้ https://IP (REST ผ่าน www-ssl) หรือ apis:// ก็ได้ · ใส่พอร์ตต่อท้ายถ้าไม่ใช่ค่าเริ่มต้น เช่น apis://IP:18729 · สร้าง user แยก: System › Users › Groups สร้าง group สิทธิ์ read, api (v7 เพิ่ม rest-api) และ write, reboot ถ้าจะให้แก้ไข/อัปเกรด → สร้าง user ในกลุ่มนั้น ใส่ Allowed Address เป็น IP ของเครื่อง MCP (ชื่อ user ตัวพิมพ์เล็ก/ใหญ่ต้องตรงกัน) · ใน IP › Services ตั้ง Available From ของ api/api-ssl/www-ssl เป็น IP ของเครื่อง MCP เท่านั้น ห้ามเปิดสู่อินเทอร์เน็ต',
    'cisco' => 'สวิตช์ Cisco Small Business Sx250/Sx350/Sx550 ผ่าน SSH ด้วย key (ไม่ใช้รหัสผ่าน) · สร้าง key บนเครื่องไหนก็ได้: ssh-keygen -t rsa -b 2048 -N "" -f cisco_sg_rsa (firmware 2.5 รับ RSA เท่านั้น) → วางไฟล์ cisco_sg_rsa (private key) ในช่องด้านล่าง ระบบเก็บเป็นไฟล์ใน logs/ สิทธิ์ 600 ไม่เก็บใน config.php · ฝั่งสวิตช์: สร้าง user (privilege 15), เปิด SSH แบบ password + public key + Automatic Login แล้วใส่ public key ของ user นั้น (หน้าเว็บสวิตช์ Display Mode: Advanced › Security › SSH Server › SSH User Authentication) — ขั้นตอนเต็มใน docs/cisco-sg.md',
    'unifi' => 'สร้าง Network API key: ในแอป UniFi Network กดไอคอนปลั๊ก (Integrations) ในแถบไอคอนซ้าย › Create New API Key (URL …/network/default/integrations) — key แสดงครั้งเดียว และมีสิทธิ์เท่ากับบัญชีที่สร้าง (ใช้บัญชี View Only ถ้าต้องการแค่อ่าน) · Network รุ่นเก่ากว่านี้อยู่ที่ Settings › Control Plane › Integrations · ถ้าไม่เห็นเมนู ให้ล็อกอินด้วยบัญชี Owner หรือ Super Admin · Path: UDM/UCG/Cloud Key Gen2+/UniFi OS Server เว้นว่าง (/proxy/network/integration) — ตรวจได้จากลิงก์ Documentation › Network API ในหน้า Integrations · Network Application ที่ติดตั้งเองบางรุ่นใช้ /integration · ใบรับรอง self-signed (Chrome ขึ้น Not secure) ไม่ต้องติ๊กตรวจ SSL · ถ้าเครื่องนี้อยู่วงเดียวกับ console ใช้ IP ภายใน ไม่ต้องเปิด console สู่อินเทอร์เน็ต',
];
$field = function (array $f, array $v) {
    [$k, $label, $kind, $ph, $req] = $f;
    $val = $v[$k] ?? '';
    if ($kind === 'keyfile') {
        $has = $val !== '' && is_file($val);
        $pub = $has ? \Mcp\Tools\CiscoSg::publicKey($val) : null;
        return '<label>' . h($label) . ($has ? ' <span class="muted small">(มี key แล้ว: ' . h(basename($val)) . ' — เว้นว่าง = ใช้ key เดิม)</span>' : '')
            . '<textarea name="' . $k . '" rows="6" spellcheck="false" autocomplete="off" style="font-family:var(--mono,monospace);font-size:.8rem" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----&#10;…&#10;-----END OPENSSH PRIVATE KEY-----"></textarea></label>'
            . ($pub ? '<p class="muted small">Public key ที่ต้องใส่ในสวิตช์ (SSH User Key Table, Key Type RSA):</p><pre class="small" style="white-space:pre-wrap;word-break:break-all;user-select:all">' . h($pub) . '</pre>' : '');
    }
    if ($kind === 'bool') return '<label class="check"><input type="checkbox" name="' . $k . '"' . (!empty($val) ? ' checked' : '') . '> ' . h($label) . ' <span class="muted small help">(ปิดไว้ถ้าใช้ใบรับรอง self-signed)</span></label>';
    if ($kind === 'secret') {
        $has = $val !== '';
        return '<label>' . h($label) . ($has ? ' <span class="muted small">(มีค่าแล้ว — เว้นว่าง = ใช้ค่าเดิม)</span>' : '') . '<input type="password" name="' . $k . '" autocomplete="new-password"' . ($req && !$has ? ' required' : '') . '></label>';
    }
    return '<label>' . h($label) . '<input name="' . $k . '" value="' . h($val) . '" placeholder="' . h($ph) . '"' . ($req ? ' required' : '') . '></label>';
};
$formType = $edit['type'] ?? ($add !== '' ? $add : '');
$types = array_values(array_unique(array_column($rows, 'label')));
sort($types);
$kinds = ['pfsense' => 'firewall', 'omada' => 'WiFi controller', 'unifi' => 'WiFi console', 'mikrotik' => 'router / สวิตช์', 'cisco' => 'สวิตช์ (SSH)'];
?>
<h1>อุปกรณ์เครือข่าย</h1>
<p class="help">อุปกรณ์ทุกชนิดในตารางเดียว — Claude เลือกเครื่องด้วยชื่อที่ตั้งไว้ (เช่น host="fw-hq", router="core") · secret เก็บใน config.php และไม่แสดงกลับ · เพิ่มแล้วกด <b>ทดสอบ</b>
  <?= $isAdmin ? '· คอลัมน์ ผู้ดูแล = ผู้ใช้ที่ได้รับมอบหมายเฉพาะเครื่อง (ตั้งที่หน้า ผู้ใช้งาน)' : '· แสดงเฉพาะเครื่องที่คุณได้รับมอบหมาย' ?></p>
<?php if ($isAdmin && !$writable): ?><div class="flash err">เว็บเซิร์ฟเวอร์เขียน config.php ไม่ได้ — บันทึกจากหน้านี้จะไม่สำเร็จ</div><?php endif; ?>

<?php if ($isAdmin && $formType !== '' && isset(App::NET[$formType])):
    [$label, , $param, $fields] = App::NET[$formType];
    $isEdit = (bool)$edit; $v = $isEdit ? $edit['v'] : []; ?>
<form method="post" action="<?= h($app->url('netsave')) ?>" class="card" id="devform">
  <?= $csrf ?><input type="hidden" name="type" value="<?= h($formType) ?>"><input type="hidden" name="orig" value="<?= h($isEdit ? $edit['name'] : '') ?>">
  <div class="addhead"><b><?= $isEdit ? 'แก้ไข ' . h($label) . ' ' . h($edit['name']) : 'เพิ่ม ' . h($label) ?></b><a class="x" href="<?= h($app->url('network')) ?>" aria-label="ปิด">×</a></div>
  <p class="help"><?= h($help[$formType]) ?></p>
  <div class="grid">
    <label>ชื่อเรียก (<?= h($param) ?>)<input name="name" value="<?= h($isEdit ? $edit['name'] : '') ?>" required pattern="[A-Za-z0-9_\-]{1,32}" placeholder="เช่น hq, branch1"></label>
    <?php foreach ($fields as $f) if ($f[2] !== 'bool' && $f[2] !== 'keyfile') echo $field($f, $v); ?>
  </div>
  <?php foreach ($fields as $f) if ($f[2] === 'keyfile') echo $field($f, $v); ?>
  <?php foreach ($fields as $f) if ($f[2] === 'bool') echo $field($f, $v); ?>
  <div class="btns"><button class="btn">บันทึก</button><a class="btn sec" href="<?= h($app->url('network')) ?>">ยกเลิก</a></div>
</form>
<?php endif; ?>

<div class="dt-bar">
  <input type="search" placeholder="ค้นหาชื่อ, URL, ผู้ดูแล…" data-dt-search="devices" aria-label="ค้นหาอุปกรณ์">
  <select data-dt-filter="devices" data-col="0" aria-label="กรองตามชนิด">
    <option value="">ทุกชนิด</option>
    <?php foreach ($types as $t): ?><option><?= h($t) ?></option><?php endforeach; ?>
  </select>
  <button type="button" class="btn sm sec" data-dt-testall="devices">ทดสอบที่แสดงทั้งหมด</button>
  <?php if ($isAdmin): ?>
  <details class="menu">
    <summary class="btn sm">+ เพิ่มอุปกรณ์</summary>
    <div class="menu-list">
      <a href="<?= h($app->url('proxmox')) ?>">Proxmox VE <span class="muted small">เครื่อง / cluster</span></a>
      <?php foreach (App::NET as $t => [$label]): ?>
        <a href="<?= h($app->url('network', ['add' => $t])) ?>#devform"><?= h($label) ?> <span class="muted small"><?= h($kinds[$t] ?? '') ?></span></a>
      <?php endforeach; ?>
      <a href="#cloud">UniFi Site Manager <span class="muted small">cloud API key</span></a>
    </div>
  </details>
  <?php endif; ?>
</div>

<div class="tablewrap"><table class="datatable" data-datatable="devices">
  <thead><tr>
    <th data-sort>ชนิด</th><th data-sort>ชื่อ</th><th data-sort>URL</th>
    <?php if ($isAdmin): ?><th data-sort>ผู้ดูแล</th><?php endif; ?>
    <th>สถานะ</th><th></th>
  </tr></thead>
  <tbody>
  <?php foreach ($rows as $r):
      $test = $r['type'] === 'pve' ? 'data-pve-test="' . h($r['name']) . '"' : 'data-net-test="' . h($r['type']) . '" data-name="' . h($r['name']) . '"'; ?>
    <tr>
      <td><span class="tag"><?= h($r['label']) ?></span></td>
      <td><b><?= h($r['name']) ?></b><?= $r['legacy'] ? '<br><span class="muted small">จากค่าเดิมใน config.php</span>' : '' ?></td>
      <td class="mono small" title="<?= h($r['url']) ?>"><?= h($r['url']) ?></td>
      <?php if ($isAdmin): ?><td class="small"><?= $r['owners'] ? h(implode(', ', $r['owners'])) : '<span class="muted">—</span>' ?></td><?php endif; ?>
      <td class="status"><span class="muted small msg"></span></td>
      <td class="actions">
        <button type="button" class="btn sm sec" <?= $test ?>>ทดสอบ</button>
        <?php if ($isAdmin && !$r['legacy']): ?>
          <?php if ($r['type'] === 'pve'): ?>
            <a class="btn sm sec" href="<?= h($app->url('proxmox', ['edit' => $r['name']])) ?>">แก้ไข</a>
            <form method="post" action="<?= h($app->url('proxmoxdelete')) ?>" class="inline" data-confirm="ลบเครื่อง Proxmox <?= h($r['name']) ?> ?">
              <?= $csrf ?><input type="hidden" name="name" value="<?= h($r['name']) ?>"><button class="btn sm danger">ลบ</button></form>
          <?php elseif ($r['type'] === 'unifi-cloud'): ?>
            <a class="btn sm sec" href="#cloud">แก้ไข</a>
          <?php else: ?>
            <a class="btn sm sec" href="<?= h($app->url('network', ['type' => $r['type'], 'edit' => $r['name']])) ?>#devform">แก้ไข</a>
            <form method="post" action="<?= h($app->url('netdelete')) ?>" class="inline" data-confirm="ลบ <?= h($r['label'] . ' ' . $r['name']) ?> ?">
              <?= $csrf ?><input type="hidden" name="type" value="<?= h($r['type']) ?>"><input type="hidden" name="name" value="<?= h($r['name']) ?>">
              <button class="btn sm danger">ลบ</button></form>
          <?php endif; ?>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<div class="dt-foot" data-dt-foot="devices">
  <span class="muted small" data-dt-info></span>
  <span class="dt-pager">
    <select data-dt-size aria-label="จำนวนต่อหน้า"><option>10</option><option selected>25</option><option>50</option><option value="0">ทั้งหมด</option></select>
    <button type="button" class="btn sm sec" data-dt-prev>‹ ก่อนหน้า</button>
    <button type="button" class="btn sm sec" data-dt-next>ถัดไป ›</button>
  </span>
</div>
<?php if (!$rows): ?><p class="muted"><?= $isAdmin ? 'ยังไม่มีอุปกรณ์ — กด + เพิ่มอุปกรณ์' : 'ยังไม่ได้รับมอบหมายอุปกรณ์ — ติดต่อผู้ดูแลระบบ' ?></p><?php endif; ?>

<?php if ($isAdmin): ?>
<div class="card" id="cloud">
  <div class="bar"><span><b>UniFi Site Manager (cloud)</b> <span class="muted small">ภาพรวมทุก console ในบัญชี UI · อ่านอย่างเดียว</span></span>
    <span><?= $cloudKey !== '' ? '<span class="badge online">ตั้งแล้ว</span>' : '<span class="badge">ยังไม่ได้ตั้ง</span>' ?></span></div>
  <details class="addform">
  <summary class="btn sm sec"><?= $cloudKey !== '' ? 'เปลี่ยน / ลบ key' : '+ ตั้งค่า API key' ?></summary>
  <div>
  <p class="help">ใช้ได้เมื่อ console เปิด Remote Access (Settings › Control Plane › Console) — ล็อกอิน unifi.ui.com ด้วยบัญชีที่ผูก console › เมนู API › Create API Key แล้วคัดลอกทันที (แสดงครั้งเดียว) · เรียกผ่าน api.ui.com จึงไม่ต้องเปิดพอร์ต console · อ่านอย่างเดียว: tool unifi_cloud_overview / unifi_cloud_sites — ดู client หรือรีสตาร์ท AP ต้องใช้ Network API key ของ console</p>
  <form method="post" action="<?= h($app->url('netcloudkey')) ?>" class="btns">
    <?= $csrf ?>
    <input type="password" name="key" autocomplete="new-password" placeholder="<?= $cloudKey !== '' ? 'ใส่ key ใหม่เพื่อแทนที่' : 'Site Manager API key' ?>" style="max-width:340px">
    <button class="btn sm">บันทึก key</button>
    <?php if ($cloudKey !== ''): ?><button class="btn sm danger" name="clear" value="1" formnovalidate data-confirm-click="ลบ Site Manager key?">ลบ key</button><?php endif; ?>
    <button type="button" class="btn sm sec" data-addform-close>ยกเลิก</button>
  </form>
  </div>
  </details>
</div>
<?php endif; ?>
<?php if ($isAdmin): ?>
<div class="card" id="backup">
  <div class="bar"><span><b>ส่งออก / นำเข้าการเชื่อมต่ออุปกรณ์</b> <span class="muted small">ไฟล์ .zip รวม Proxmox, pfSense, MikroTik, Omada, UniFi และ Site Manager key</span></span></div>
  <div class="btns">
  <details class="addform" id="bk-exp">
  <summary class="btn sm">⬇ ส่งออก .zip</summary>
  <div>
  <p class="help">ไฟล์มี secret (token / รหัสผ่าน / API key) — ควรตั้งรหัสผ่านเพื่อเข้ารหัส AES-256 และเก็บไฟล์ในที่ปลอดภัย</p>
  <form method="post" action="<?= h($app->url('netexport')) ?>" class="btns">
    <?= $csrf ?>
    <input type="password" name="password" autocomplete="new-password" placeholder="รหัสผ่าน zip (แนะนำ)" style="max-width:240px">
    <button class="btn sm">ดาวน์โหลด</button>
    <button type="button" class="btn sm sec" data-addform-close>ยกเลิก</button>
  </form>
  </div>
  </details>
  <details class="addform" id="bk-imp">
  <summary class="btn sm sec">⬆ นำเข้า .zip</summary>
  <div>
  <form method="post" action="<?= h($app->url('netimport')) ?>" enctype="multipart/form-data" class="btns" data-confirm="นำเข้าการเชื่อมต่ออุปกรณ์จากไฟล์นี้?">
    <?= $csrf ?>
    <input type="file" name="file" accept=".zip,application/zip" required>
    <input type="password" name="password" autocomplete="off" placeholder="รหัสผ่าน (ถ้ามี)" style="max-width:180px">
    <select name="mode" style="max-width:200px"><option value="merge">ผสานกับของเดิม</option><option value="replace">แทนที่ทั้งหมด</option></select>
    <label class="check"><input type="checkbox" name="overwrite"> เขียนทับชื่อที่ซ้ำ</label>
    <button class="btn sm">นำเข้า</button>
    <button type="button" class="btn sm sec" data-addform-close>ยกเลิก</button>
  </form>
  </div>
  </details>
  </div>
</div>
<?php endif; ?>

