<?php
use Mcp\Admin\App;
$csrf = '<input type="hidden" name="_csrf" value="' . h($app->csrf()) . '">';
$help = [
    'pfsense' => 'แพ็กเกจ REST API (pfrest) ไม่อยู่ใน Package Manager — ติดตั้งที่ Diagnostics › Command Prompt (หรือ SSH) ด้วยคำสั่ง pkg-static add https://github.com/pfrest/pfSense-pkg-RESTAPI/releases/latest/download/pfSense-<เวอร์ชัน>-pkg-RESTAPI.pkg (เวอร์ชันตามหน้า Dashboard เช่น 2.8.1 · ดูชื่อไฟล์ที่มีจริงในหน้า Releases) · หลังอัปเกรด pfSense ต้องติดตั้งใหม่ · จากนั้น System › REST API › Settings: ติ๊ก Enabled · Authentication Methods เลือก Key (Ctrl+คลิกเพื่อเลือกเพิ่มโดยไม่ยกเลิกตัวเดิม) · Allowed Interfaces เลือกขาที่เครื่อง MCP เข้ามา (ไม่เลือกเลย = ทุกขา) · Read Only ปิดไว้ถ้าจะใช้ tool ที่แก้ไขระบบ → Save → แท็บ Keys สร้าง key (ใช้ user สิทธิ์จำกัด) · แท็บ Access List จำกัด IP ที่เรียกได้ · URL ใส่แบบเดียวกับที่เปิดหน้าเว็บ pfSense (มีพอร์ตถ้าไม่ใช่ 443) ไม่ต้องใส่ /api/v2',
    'omada' => 'Controller 5.9 ขึ้นไป: Settings › Platform Integration › Open API › Add New App → โหมด Client Credentials, สิทธิ์เริ่มที่ Viewer → คัดลอก Client ID, Client Secret, Omada ID และ Interface Access Address (ใช้เป็น URL) · Cloud-Based Controller ใช้ URL northbound ที่แสดงในหน้านั้น',
    'unifi' => 'สร้าง Network API key: ในแอป UniFi Network กดไอคอนปลั๊ก (Integrations) ในแถบไอคอนซ้าย › Create New API Key (URL …/network/default/integrations) — key แสดงครั้งเดียว และมีสิทธิ์เท่ากับบัญชีที่สร้าง (ใช้บัญชี View Only ถ้าต้องการแค่อ่าน) · Network รุ่นเก่ากว่านี้อยู่ที่ Settings › Control Plane › Integrations · ถ้าไม่เห็นเมนู ให้ล็อกอินด้วยบัญชี Owner หรือ Super Admin · Path: UDM/UCG/Cloud Key Gen2+/UniFi OS Server เว้นว่าง (/proxy/network/integration) — ตรวจได้จากลิงก์ Documentation › Network API ในหน้า Integrations · Network Application ที่ติดตั้งเองบางรุ่นใช้ /integration · ใบรับรอง self-signed (Chrome ขึ้น Not secure) ไม่ต้องติ๊กตรวจ SSL · ถ้าเครื่องนี้อยู่วงเดียวกับ console ใช้ IP ภายใน ไม่ต้องเปิด console สู่อินเทอร์เน็ต',
];
$field = function (array $f, array $v) {
    [$k, $label, $kind, $ph, $req] = $f;
    $val = $v[$k] ?? '';
    if ($kind === 'bool') return '<label class="check"><input type="checkbox" name="' . $k . '"' . (!empty($val) ? ' checked' : '') . '> ' . h($label) . ' <span class="muted small help">(ปิดไว้ถ้าใช้ใบรับรอง self-signed)</span></label>';
    if ($kind === 'secret') {
        $has = $val !== '';
        return '<label>' . h($label) . ($has ? ' <span class="muted small">(มีค่าแล้ว — เว้นว่าง = ใช้ค่าเดิม)</span>' : '') . '<input type="password" name="' . $k . '" autocomplete="new-password"' . ($req && !$has ? ' required' : '') . '></label>';
    }
    return '<label>' . h($label) . '<input name="' . $k . '" value="' . h($val) . '" placeholder="' . h($ph) . '"' . ($req ? ' required' : '') . '></label>';
};
?>
<h1>อุปกรณ์เครือข่าย</h1>
<p class="help">เพิ่มได้หลายเครื่องต่อชนิด — Claude เลือกเครื่องด้วยชื่อที่ตั้งไว้ (เช่น host="fw-hq") · secret เก็บใน config.php และไม่แสดงกลับ · เพิ่มแล้วกด <b>ทดสอบ</b></p>
<?php if (!$writable): ?><div class="flash err">เว็บเซิร์ฟเวอร์เขียน config.php ไม่ได้ — บันทึกจากหน้านี้จะไม่สำเร็จ</div><?php endif; ?>

<?php foreach (App::NET as $t => [$label, $key, $param, $fields]):
    $list = $lists[$t]; $leg = $legacy[$t];
    $isEdit = $edit && $edit['type'] === $t;
    $showForm = $isEdit || $add === $t; ?>
<h2 id="<?= $t ?>"><?= h($label) ?></h2>
<?php if ($list || $leg): ?>
<div class="tablewrap"><table>
  <thead><tr><th>ชื่อ (<?= h($param) ?>)</th><th>URL</th><th>สถานะ</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($leg as $n => $hh): ?>
    <tr><td><b><?= h($n) ?></b><br><span class="muted small">จากค่าเดิมใน config.php</span></td><td class="mono"><?= h($hh['url']) ?></td>
      <td class="status"><span class="muted small msg"></span></td>
      <td class="actions"><button type="button" class="btn sm sec" data-net-test="<?= h($t) ?>" data-name="<?= h($n) ?>">ทดสอบ</button></td></tr>
  <?php endforeach; ?>
  <?php foreach ($list as $n => $hh): ?>
    <tr><td><b><?= h($n) ?></b></td><td class="mono"><?= h($hh['url'] ?? '') ?></td>
      <td class="status"><span class="muted small msg"></span></td>
      <td class="actions">
        <button type="button" class="btn sm sec" data-net-test="<?= h($t) ?>" data-name="<?= h($n) ?>">ทดสอบ</button>
        <a class="btn sm sec" href="<?= h($app->url('network', ['type' => $t, 'edit' => $n])) ?>#<?= $t ?>">แก้ไข</a>
        <form method="post" action="<?= h($app->url('netdelete')) ?>" class="inline" data-confirm="ลบ <?= h($label . ' ' . $n) ?> ?">
          <?= $csrf ?><input type="hidden" name="type" value="<?= h($t) ?>"><input type="hidden" name="name" value="<?= h($n) ?>">
          <button class="btn sm danger">ลบ</button></form>
      </td></tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>

<?php if ($showForm): $v = $isEdit ? $edit['v'] : []; ?>
<form method="post" action="<?= h($app->url('netsave')) ?>" class="card">
  <?= $csrf ?><input type="hidden" name="type" value="<?= h($t) ?>"><input type="hidden" name="orig" value="<?= h($isEdit ? $edit['name'] : '') ?>">
  <b><?= $isEdit ? 'แก้ไข ' . h($edit['name']) : 'เพิ่ม ' . h($label) ?></b>
  <p class="help"><?= h($help[$t]) ?></p>
  <div class="grid">
    <label>ชื่อเรียก (<?= h($param) ?>)<input name="name" value="<?= h($isEdit ? $edit['name'] : '') ?>" required pattern="[A-Za-z0-9_\-]{1,32}" placeholder="เช่น hq, branch1"></label>
    <?php foreach ($fields as $f) if ($f[2] !== 'bool') echo $field($f, $v); ?>
  </div>
  <?php foreach ($fields as $f) if ($f[2] === 'bool') echo $field($f, $v); ?>
  <div class="btns"><button class="btn">บันทึก</button><a class="btn sec" href="<?= h($app->url('network')) ?>">ยกเลิก</a></div>
</form>
<?php else: ?>
  <div class="btns"><a class="btn sm<?= $list || $leg ? ' sec' : '' ?>" href="<?= h($app->url('network', ['add' => $t])) ?>#<?= $t ?>">+ เพิ่ม <?= h($label) ?></a></div>
<?php endif; ?>

<?php if ($t === 'unifi'): ?>
<div class="card">
  <div class="bar"><span><b>UniFi Site Manager (cloud)</b> <span class="muted small">ภาพรวมทุก console ในบัญชี UI · อ่านอย่างเดียว</span></span>
    <span class="status"><?php if ($cloudKey !== ''): ?><span class="badge online">ตั้งแล้ว</span> <button type="button" class="btn sm sec" data-net-test="unifi-cloud" data-name="cloud">ทดสอบ</button><?php else: ?><span class="badge">ยังไม่ได้ตั้ง</span><?php endif; ?>
      <span class="muted small msg"></span></span></div>
  <p class="help">ใช้ได้เมื่อ console เปิด Remote Access (Settings › Control Plane › Console) — ล็อกอิน unifi.ui.com ด้วยบัญชีที่ผูก console › เมนู API › Create API Key แล้วคัดลอกทันที (แสดงครั้งเดียว) · เรียกผ่าน api.ui.com จึงไม่ต้องเปิดพอร์ต console · อ่านอย่างเดียว: tool unifi_cloud_overview / unifi_cloud_sites — ดู client หรือรีสตาร์ท AP ต้องใช้ Network API key ด้านบน</p>
  <form method="post" action="<?= h($app->url('netcloudkey')) ?>" class="btns">
    <?= $csrf ?>
    <input type="password" name="key" autocomplete="new-password" placeholder="<?= $cloudKey !== '' ? 'ใส่ key ใหม่เพื่อแทนที่' : 'Site Manager API key' ?>" style="max-width:340px">
    <button class="btn sm">บันทึก key</button>
    <?php if ($cloudKey !== ''): ?><button class="btn sm danger" name="clear" value="1" formnovalidate data-confirm-click="ลบ Site Manager key?">ลบ key</button><?php endif; ?>
  </form>
</div>
<?php endif; ?>
<?php endforeach; ?>
