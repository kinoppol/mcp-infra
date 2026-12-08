# ปุ่ม "อัปเดตระบบ" จาก git — คู่มือนำไปใช้ในโปรเจกต์อื่น

เอกสารนี้อธิบายวิธีสร้างหน้า **ระบบ › อัปเดตระบบ** (ปุ่ม `ตรวจอัปเดต` / `อัปเดตตอนนี้`) แบบเดียวกับใน mcp-infra
ให้ใช้กับเว็บ PHP อื่นที่ติดตั้งด้วย `git clone` ได้ พร้อมรายการ **สิทธิ์ทั้งหมดที่เซิร์ฟเวอร์ต้องมี** เพื่อให้ปุ่มทำงานปกติ

โค้ดต้นแบบในโปรเจกต์นี้:

| ไฟล์ | หน้าที่ |
|---|---|
| [src/Admin/SelfUpdate.php](../src/Admin/SelfUpdate.php) | ตรวจความพร้อม, ตรวจสิทธิ์ไฟล์, `git fetch` / `reset --hard`, วิเคราะห์ error |
| [src/Admin/Env.php](../src/Admin/Env.php) | `Env::run()` รันคำสั่งแบบ array ผ่าน `proc_open` (ไม่ผ่าน shell) พร้อม timeout |
| [src/Admin/App.php](../src/Admin/App.php) (`pageUpdate`, `pageUpdateCheck`, `pageUpdateRun`) | route, จำกัดเฉพาะ admin, รัน migration หลังอัปเดต, บันทึก log |
| [src/Admin/views/update.php](../src/Admin/views/update.php) | หน้าจอ, ฟอร์ม POST + CSRF, กล่องยืนยันก่อนอัปเดต |

---

## 1. หลักการทำงาน

```
[ตรวจอัปเดต]  POST ?p=updatecheck
   └─ unavailable()?  → permissionProblem()?  → git fetch --prune origin
      └─ git log HEAD..origin/main   → แสดงรายการ commit ที่ยังไม่มี

[อัปเดตตอนนี้]  POST ?p=updaterun  (มีกล่องยืนยัน)
   └─ unavailable()?  → permissionProblem()?  → git fetch --prune origin
      └─ git reset --hard origin/main
         └─ opcache_reset()  → รัน DB migration  → บันทึก audit log  → redirect กลับหน้าเดิม
```

ข้อตัดสินใจสำคัญ:

- **ใช้ `fetch` + `reset --hard` ไม่ใช้ `pull`** — ไม่มีวันติด merge conflict; ไฟล์ที่ถูกแก้บนเซิร์ฟเวอร์จะถูกทับ (หน้าจอแสดงรายการไฟล์ที่จะถูกทับก่อนกด)
- **ไฟล์ที่ห้ามถูกทับต้องอยู่ใน `.gitignore`** เช่น `config.php`, `logs/`, `uploads/`, `.env` — `reset --hard` ไม่แตะไฟล์ที่ git ไม่ได้ track
- **ไม่รับข้อความคำสั่งจากผู้ใช้เลย** — argv ของ git ถูกเขียนตายตัวในโค้ด และรันแบบ array (`proc_open([...])`) จึงไม่มี shell injection
- **PRG pattern** — ผลลัพธ์เก็บใน `$_SESSION` แล้ว redirect กลับ `GET ?p=update` (กด refresh ไม่รันซ้ำ)
- ปิดฟีเจอร์ได้ด้วย config `SELF_UPDATE => false`

---

## 2. สิทธิ์ที่ต้องมี (Checklist)

> สรุปสั้น: **บัญชีที่ PHP รันอยู่ (เช่น `www-data`) ต้องเป็นเจ้าของโฟลเดอร์โปรเจกต์ทั้งหมดรวม `.git/`, เรียก `git` ได้, ออกเน็ตไปหา remote ได้ และอ่าน repo ได้**

### 2.1 สิทธิ์ในแอป (ฝั่งผู้ใช้เว็บ)

| # | ต้องมี | เหตุผล | ใน mcp-infra |
|---|---|---|---|
| A1 | ล็อกอินแล้ว + **บทบาท admin เท่านั้น** | ปุ่มนี้เปลี่ยนโค้ดที่รันบนเซิร์ฟเวอร์ = สิทธิ์สูงสุด | `ADMIN_ONLY` ใน `App.php` และซ่อนเมนูใน `layout.php` |
| A2 | **POST + CSRF token** | กันเว็บอื่นหลอกให้ admin กดอัปเดต | `<input name="_csrf">` ทุกฟอร์ม |
| A3 | กล่องยืนยันก่อนอัปเดต | การทับไฟล์ย้อนคืนไม่ได้ | `data-confirm-click="..."` |
| A4 | บันทึก audit log (ใคร/เมื่อไร/ผล/output git) | ตรวจย้อนหลัง | `store()->log(..., 'self_update', ...)` |

### 2.2 PHP

| # | ต้องมี | ตรวจ / แก้ |
|---|---|---|
| P1 | `proc_open` ไม่ถูกปิด | `php -r 'var_dump(function_exists("proc_open"));'` และดูว่า `disable_functions` ใน php.ini (ของ **FPM/Apache** ไม่ใช่ CLI) ไม่มี `proc_open` |
| P2 | `posix` extension (แนะนำ) | ใช้ระบุชื่อบัญชีเว็บและเช็คเจ้าของไฟล์ — `apt-get install php-posix` (ปกติมากับ php-common) |
| P3 | เวลารันพอ | โค้ดตั้ง `set_time_limit(300)`; ต้องตั้ง `request_terminate_timeout` ของ php-fpm และ `proxy_read_timeout`/`fastcgi_read_timeout` ของ nginx ≥ 300s ไม่งั้นได้ 504 ทั้งที่ git ยังทำงาน |
| P4 | `open_basedir` (ถ้าตั้งไว้) ครอบคลุมโฟลเดอร์โปรเจกต์และ `sys_get_temp_dir()` | `Env::run` เขียน output ลงไฟล์ชั่วคราว |
| P5 | OPcache รีเซ็ตได้ | เรียก `opcache_reset()` หลังอัปเดต ไม่งั้นโค้ดเก่ายังค้างในหน่วยความจำ (หรือตั้ง `opcache.validate_timestamps=1`) |

### 2.3 ระบบปฏิบัติการ / ไฟล์

| # | ต้องมี | ตรวจ / แก้ |
|---|---|---|
| F1 | ติดตั้งโปรเจกต์ด้วย `git clone` (มี `.git/`) | `ls -la /var/www/app/.git` |
| F2 | มีคำสั่ง `git` ใน PATH ของบัญชีเว็บ | `sudo -u www-data git --version` — ไม่มีให้ `apt-get install -y git` |
| F3 | **บัญชีเว็บเป็นเจ้าของทุกไฟล์/โฟลเดอร์ในโปรเจกต์ รวม `.git/`** | สาเหตุอันดับ 1 ที่ปุ่มพัง: เคยรัน `git pull` ด้วย root → เกิดไฟล์ของ root เช่น `.git/FETCH_HEAD`, `.git/ORIG_HEAD`, object ใหม่ ๆ แก้ครั้งเดียว: `chown -R www-data:www-data /var/www/app` แล้วต่อไปใช้ `sudo -u www-data git -C /var/www/app pull` เท่านั้น |
| F4 | โฟลเดอร์รากของโปรเจกต์เขียนได้ | `reset --hard` ต้องสร้าง/ลบไฟล์ใหม่ได้ |
| F5 | `safe.directory` | git ≥ 2.35.2 ปฏิเสธ repo ที่เจ้าของไม่ตรงกับผู้รัน — โค้ดส่ง `-c safe.directory=<root>` ทุกครั้งแล้ว ไม่ต้องแก้ `/etc/gitconfig` |
| F6 | `HOME` ที่เขียนได้ | `www-data` มัก HOME=`/var/www` ซึ่งเขียนไม่ได้ → git เตือน/อ่าน credential ไม่ได้ โค้ดตั้ง `HOME` เป็น `logs/` ถ้าไม่มีค่า |
| F7 | SELinux (RHEL/Rocky/Alma) | `setsebool -P httpd_can_network_connect 1` และ `chcon -R -t httpd_sys_rw_content_t /var/www/app` ไม่งั้น git ถูกบล็อกเงียบ ๆ |
| F8 | systemd hardening ของ php-fpm/apache | ถ้า unit มี `PrivateNetwork=yes`, `ProtectSystem=strict`, `ReadOnlyPaths=`, `IPAddressDeny=` ต้องยกเว้นโฟลเดอร์โปรเจกต์และอนุญาตเครือข่ายออก |

### 2.4 เครือข่าย / remote

| # | ต้องมี | ตรวจ / แก้ |
|---|---|---|
| N1 | DNS แปลงชื่อ remote ได้ **ในนามบัญชีเว็บ** | `sudo -u www-data getent hosts github.com` · `/etc/resolv.conf`, `/etc/nsswitch.conf`, `/etc/hosts` ต้องอ่านได้ (644) |
| N2 | ออกพอร์ต 443 (HTTPS) หรือ 22 (SSH) ได้ | ไฟร์วอลล์ขาออก / proxy (ถ้าต้องผ่าน proxy ให้ตั้ง `http.proxy` ใน repo config) |
| N3 | **สิทธิ์อ่าน repo** | repo สาธารณะ: ไม่ต้องทำอะไร · repo ส่วนตัว: ใช้ **deploy key แบบ read-only** ที่เป็นของบัญชีเว็บ (`/var/www/.ssh/id_ed25519`, owner `www-data`, chmod 600) หรือ fine-grained token แบบ read-only ใน credential helper — **ห้ามใช้ token ที่ push ได้** |
| N4 | ห้าม git ถามรหัสผ่าน | โค้ดตั้ง `GIT_TERMINAL_PROMPT=0` → ถ้าไม่มีสิทธิ์จะ error ทันทีแทนที่จะค้างจน timeout |
| N5 | known_hosts (กรณี SSH) | `sudo -u www-data ssh -T git@github.com` ครั้งแรกเพื่อบันทึก host key |
| N6 | branch มี upstream | `git branch -u origin/main` — ถ้าไม่มี โค้ด fallback เป็น `origin/main` |

### 2.5 ฐานข้อมูล (ถ้ารัน migration ต่อทันที)

| # | ต้องมี |
|---|---|
| D1 | ผู้ใช้ DB ของแอปมีสิทธิ์ `CREATE`, `ALTER`, `INDEX`, `DROP` (เฉพาะ schema ของแอป) เพื่อรัน migration |
| D2 | ถ้าไม่อยากให้เว็บมีสิทธิ์ DDL ให้ตัดขั้น migration ออก แล้วรัน migration ด้วยมือ |

---

## 3. สคริปต์ตรวจความพร้อมบนเซิร์ฟเวอร์

รันในนาม root เปลี่ยน `APP` และ `WEB` ให้ตรง:

```bash
APP=/var/www/app
WEB=www-data

echo "== git";            sudo -u $WEB git --version
echo "== .git";           test -d $APP/.git && echo OK || echo "ไม่พบ .git"
echo "== ไฟล์ที่ไม่ใช่ของ $WEB"; find $APP -not -user $WEB -not -path "$APP/logs/*" | head
echo "== proc_open (FPM)"; php-fpm8.2 -i 2>/dev/null | grep -i disable_functions   # หรือดูจากหน้า phpinfo()
echo "== DNS";            sudo -u $WEB getent hosts github.com
echo "== fetch";          sudo -u $WEB env GIT_TERMINAL_PROMPT=0 git -c safe.directory=$APP -C $APP fetch --dry-run origin && echo OK
echo "== upstream";       sudo -u $WEB git -c safe.directory=$APP -C $APP rev-parse --abbrev-ref '@{u}'
```

ทุกบรรทัดผ่าน = ปุ่มจะทำงาน ถ้า "ไฟล์ที่ไม่ใช่ของ www-data" มีผลลัพธ์ ให้ `chown -R $WEB:$WEB $APP`

---

## 4. ขั้นตอนนำไปใส่โปรเจกต์อื่น

### 4.1 คลาสรันคำสั่ง (ไม่ผ่าน shell)

```php
function runCmd(array $argv, int $timeout, string $cwd, array $env = []): array
{
    $tmp  = tempnam(sys_get_temp_dir(), 'upd');
    $proc = proc_open($argv, [0 => ['pipe', 'r'], 1 => ['file', $tmp, 'w'], 2 => ['redirect', 1]],
                      $pipes, $cwd, array_merge(getenv(), $env));
    if (!is_resource($proc)) return ['code' => -1, 'out' => 'start failed', 'timeout' => false];
    fclose($pipes[0]);
    $deadline = microtime(true) + $timeout; $exit = -1; $timedOut = false;
    while (true) {
        $st = proc_get_status($proc);
        if (!$st['running']) { $exit = (int)$st['exitcode']; break; }
        if (microtime(true) > $deadline) { $timedOut = true; proc_terminate($proc); break; }
        usleep(50000);
    }
    proc_close($proc);
    $out = (string)file_get_contents($tmp); unlink($tmp);
    return ['code' => $timedOut ? -1 : $exit, 'out' => $out, 'timeout' => $timedOut];
}
```

> ส่ง `$argv` เป็น **array** เสมอ (PHP ≥ 7.4) — PHP จะ exec ตรงโดยไม่ผ่าน `/bin/sh`

### 4.2 ตัวเรียก git

```php
private function git(array $args, int $timeout): array
{
    return runCmd(
        ['git', '-c', 'safe.directory=' . $this->root, '-c', 'core.quotepath=off', ...$args],
        $timeout, $this->root,
        ['GIT_TERMINAL_PROMPT' => '0', 'HOME' => getenv('HOME') ?: $this->root . '/logs', 'LC_ALL' => 'C']
    );
}
```

`LC_ALL=C` ทำให้ข้อความ error เป็นภาษาอังกฤษเสมอ จึงจับ pattern ได้ (`Could not resolve host`, `Permission denied` ฯลฯ)

### 4.3 ขั้นตอนหลัก

คัดลอกเมธอดจาก [SelfUpdate.php](../src/Admin/SelfUpdate.php) ได้ตรง ๆ:

1. `unavailable()` — ปิดใน config? / มี `.git`? / `proc_open` ใช้ได้? / มี git? → ถ้าไม่ผ่าน **ไม่แสดงปุ่ม** แสดงคำสั่งให้อัปเดตเองแทน
2. `permissionProblem()` — ไล่ทุกไฟล์ (ยกเว้น `logs/`, `node_modules/`) บน Linux เทียบ `fileowner()` กับ `posix_geteuid()` แล้วคืนคำสั่ง `chown` ที่ถูกต้อง แสดงเป็นคำเตือนบนหน้าและกันไม่ให้ fetch
3. `status()` — `git log -1`, `rev-parse --abbrev-ref HEAD`, `status --porcelain --untracked-files=no` (ไฟล์ที่จะถูกทับ) — **ไม่ใช้เครือข่าย** จึงโหลดหน้าได้เร็ว
4. `check()` — `fetch` แล้ว `git log HEAD..@{u}`
5. `update()` — `fetch` → `reset --hard @{u}` → `opcache_reset()`
6. `fetch()` — ลองซ้ำ 3 ครั้ง (เว้น 2 วิ) เฉพาะกรณี DNS ล้ม แล้วแปล error เป็นคำแนะนำ (DNS / ไม่มีสิทธิ์อ่าน repo / สิทธิ์ไฟล์)

### 4.4 Controller + View

- route 3 ตัว: `update` (GET แสดงหน้า), `updatecheck` (POST), `updaterun` (POST) — ทั้งหมดอยู่ในรายการ admin-only
- ตรวจ CSRF ก่อนเข้า handler ที่เป็น POST
- `@set_time_limit(180/300)` ใน handler
- หลังอัปเดตสำเร็จ: รัน migration (ถ้ามี) → บันทึก log → เก็บผลใน session → redirect
- หน้าจอ: แสดงรุ่นปัจจุบัน, `branch → upstream`, รายการไฟล์ที่จะถูกทับ, คำเตือนสิทธิ์, ผลล่าสุด (พร้อม `<details>` output ของ git), ประวัติการอัปเดต

### 4.5 `.gitignore` ขั้นต่ำ

```gitignore
/config.php
/.env
/logs/
/uploads/
```

---

## 5. อาการ → สาเหตุ → วิธีแก้

| ข้อความ | สาเหตุ | แก้ |
|---|---|---|
| `proc_open ถูกปิดใน php.ini` | `disable_functions` | เอา `proc_open` ออกจาก php.ini ของ FPM แล้ว restart php-fpm |
| `ไม่พบคำสั่ง git` | ไม่ได้ติดตั้ง / PATH ของ FPM ไม่มี | `apt-get install -y git` หรือตั้ง `env[PATH]` ใน pool ของ FPM |
| `www-data เขียนไฟล์ของระบบได้ไม่ครบ (เช่น .git/FETCH_HEAD)` | เคยรัน git ด้วย root | `chown -R www-data:www-data /var/www/app` |
| `fatal: detected dubious ownership` | git ใหม่ + เจ้าของไม่ตรง | ส่ง `-c safe.directory=` (มีแล้ว) หรือแก้เจ้าของไฟล์ |
| `Could not resolve host` | DNS / resolv.conf อ่านไม่ได้ / FPM ถูกกันเครือข่าย | ดูคำแนะนำที่หน้าเว็บแสดง; ทดสอบ `sudo -u www-data getent hosts <host>` |
| `could not read Username` / `Permission denied (publickey)` | repo ส่วนตัว ไม่มี credential ของบัญชีเว็บ | ตั้ง deploy key read-only ให้ `www-data` |
| หน้าเว็บ 504 แต่ภายหลังอัปเดตสำเร็จ | timeout ของ nginx/FPM สั้นกว่า git | เพิ่ม `fastcgi_read_timeout 300s;` และ `request_terminate_timeout = 300` |
| อัปเดตแล้วแต่หน้ายังเป็นโค้ดเก่า | OPcache | `opcache_reset()` (มีแล้ว) หรือ restart php-fpm; ถ้ามีหลาย FPM pool ต้องรีเซ็ตทุก pool |

---

## 6. ข้อควรระวังด้านความปลอดภัย

- ปุ่มนี้เท่ากับ **"ใครคุม remote repo ได้ ก็รันโค้ดบนเซิร์ฟเวอร์ได้"** — ป้องกัน branch `main` ด้วย branch protection และจำกัดคนที่ push ได้
- credential ฝั่งเซิร์ฟเวอร์ต้องเป็น **read-only** เท่านั้น
- ให้บัญชีเว็บเป็นเจ้าของโค้ด = ช่องโหว่ในแอปสามารถแก้ไฟล์ PHP ได้ ถ้ารับความเสี่ยงนี้ไม่ได้ ให้ตั้ง `SELF_UPDATE => false` แล้วอัปเดตผ่าน deploy pipeline / `sudo -u deploy git pull` แทน
- ห้ามรับ branch/remote/argument จากผู้ใช้มาประกอบคำสั่ง git
