<?php
declare(strict_types=1);

namespace Mcp\Admin;

use Mcp\Config;

/**
 * แคตตาล็อกคำสั่งติดตั้ง/ตั้งค่าที่ "กำหนดไว้ล่วงหน้า" เท่านั้น
 * (ปุ่ม Run รับแค่ id ไม่รับข้อความคำสั่งจากผู้ใช้ จึงไม่เปิดช่อง command injection)
 */
final class Commands
{
    /** @return array<string,array{id:string,title:string,desc:string,cmd:?string,note:string,root:bool,runnable:bool}> */
    public static function all(): array
    {
        $os = Env::os();
        $win = $os === 'windows';
        $deb = $os === 'debian';
        $mac = $os === 'mac';
        $ini = php_ini_loaded_file() ?: '';
        $d = [];
        $add = function (string $id, string $title, string $desc, ?string $cmd, bool $root = false, bool $runnable = false, string $note = '') use (&$d): void {
            $d[$id] = compact('id', 'title', 'desc', 'cmd', 'note', 'root', 'runnable');
        };

        // ---------- PHP ----------
        if ($deb) {
            $repo = Env::isUbuntu()
                ? 'sudo apt-get update && sudo apt-get install -y software-properties-common && sudo add-apt-repository -y ppa:ondrej/php && sudo apt-get update'
                : 'sudo apt-get update && sudo apt-get install -y ca-certificates curl lsb-release && sudo curl -sSLo /tmp/debsuryorg-archive-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb && sudo dpkg -i /tmp/debsuryorg-archive-keyring.deb && sudo sh -c \'echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" > /etc/apt/sources.list.d/php.list\' && sudo apt-get update';
            $add('php_repo', 'เพิ่ม repository ของ PHP 8.4', 'Debian/Ubuntu ทั่วไปยังไม่มี PHP 8.4 ใน repo หลัก ใช้ของ Ondřej Surý', $repo, true, true);
            $add('php_install', 'ติดตั้ง PHP 8.4 + extension ที่จำเป็น', 'php8.4 พร้อม pdo_mysql, curl, mbstring, xml และ mod_php ของ Apache',
                'sudo apt-get install -y php8.4 php8.4-cli php8.4-mysql php8.4-curl php8.4-mbstring php8.4-xml php8.4-zip libapache2-mod-php8.4 && sudo a2dismod -f mpm_event >/dev/null 2>&1; sudo a2enmod mpm_prefork php8.4 rewrite headers && sudo systemctl restart apache2',
                true, true);
            $add('php_ext', 'ติดตั้ง PHP extension ที่ขาด', 'pdo_mysql, curl, mbstring, xml, zip สำหรับ PHP 8.4',
                'sudo apt-get install -y php8.4-mysql php8.4-curl php8.4-mbstring php8.4-xml php8.4-zip && sudo systemctl restart apache2', true, true);
        } elseif ($win) {
            $add('php_install', 'อัปเกรด PHP เป็น 8.4', 'ดาวน์โหลด XAMPP รุ่น PHP 8.4 หรือแตกไฟล์ PHP 8.4 (Thread Safe) แล้วชี้ Apache ไปใช้',
                null, false, false, 'ดาวน์โหลด XAMPP (PHP 8.4) ที่ https://www.apachefriends.org/download.html แล้วสำรอง htdocs/mysql\\data ก่อนติดตั้งทับ');
            $iniQ = str_replace("'", "''", $ini);
            $add('php_ext', 'เปิด extension ใน php.ini', 'ถอดเครื่องหมาย ; หน้า curl, pdo_mysql, mbstring, openssl, mysqli (สำรอง php.ini.bak ให้) แล้วต้อง Restart Apache',
                $ini === '' ? null : "Copy-Item -LiteralPath '$iniQ' -Destination '$iniQ.bak' -Force; (Get-Content -LiteralPath '$iniQ') -replace '^\\s*;\\s*(extension\\s*=\\s*(curl|pdo_mysql|mbstring|openssl|mysqli|zip))\\s*\$', '\$1' | Set-Content -LiteralPath '$iniQ' -Encoding ASCII; 'แก้ php.ini แล้ว — Restart Apache ใน XAMPP Control Panel'",
                false, $ini !== '' && is_writable($ini), $ini === '' ? 'ไม่พบ php.ini ที่โหลดอยู่' : ($ini . (is_writable($ini) ? '' : ' (เว็บเซิร์ฟเวอร์เขียนไฟล์นี้ไม่ได้ — คัดลอกไปรันใน PowerShell แบบ Administrator)')));
        } else {
            $add('php_install', 'ติดตั้ง PHP 8.4', 'ใช้ package manager ของระบบ', $mac ? 'brew install php@8.4' : null, false, false, 'ติดตั้ง php 8.4 พร้อม pdo_mysql curl mbstring ด้วย package manager ของ distro');
            $add('php_ext', 'ติดตั้ง PHP extension', 'pdo_mysql, curl, mbstring', null, false, false, 'ติดตั้งผ่าน package manager ของ distro');
        }

        // ---------- MariaDB ----------
        if ($deb) {
            $add('mariadb_install', 'ติดตั้ง MariaDB Server', 'mariadb-server 10.x+ และเปิดให้ทำงานตอนบูต',
                'sudo apt-get install -y mariadb-server mariadb-client && sudo systemctl enable --now mariadb', true, true);
            $add('mariadb_start', 'เริ่มบริการ MariaDB', 'ถ้าติดตั้งแล้วแต่ยังไม่ทำงาน', 'sudo systemctl enable --now mariadb', true, true);
        } elseif ($win) {
            $xampp = dirname(PHP_BINARY, 2);
            $start = $xampp . '\\mysql_start.bat';
            $add('mariadb_install', 'ติดตั้ง MariaDB', 'XAMPP มี MariaDB มาให้แล้ว ถ้าไม่ได้ใช้ XAMPP ให้ติดตั้งด้วย winget (เปิด PowerShell แบบ Administrator)',
                'winget install -e --id MariaDB.Server');
            $add('mariadb_start', 'เริ่ม MariaDB', 'เปิดโมดูล MySQL ใน XAMPP Control Panel (กด Start แถว MySQL)',
                is_file($start) ? "& '" . str_replace("'", "''", $start) . "'" : null, false, false, 'หรือกด Start แถว MySQL ใน XAMPP Control Panel');
        } else {
            $add('mariadb_install', 'ติดตั้ง MariaDB', 'mariadb-server 10+', $mac ? 'brew install mariadb && brew services start mariadb' : null, false, false, 'ติดตั้ง mariadb-server ด้วย package manager ของ distro');
            $add('mariadb_start', 'เริ่ม MariaDB', 'systemctl enable --now mariadb', null, false, false);
        }

        // ---------- เครื่องมือเสริมสำหรับ MCP Server ----------
        $tool = function (string $id, string $title, string $desc, string $debCmd, string $winCmd, ?string $macCmd) use ($add, $deb, $win, $mac): void {
            $cmd = $deb ? $debCmd : ($win ? $winCmd : ($mac ? $macCmd : null));
            $add($id, $title, $desc, $cmd, $deb, $deb, $win ? 'เปิด PowerShell แบบ Administrator แล้ววางคำสั่ง (เปิดเทอร์มินัลใหม่หลังติดตั้งเพื่อให้ PATH อัปเดต)' : '');
        };
        $tool('node_install', 'ติดตั้ง Node.js + npm', 'ใช้รัน MCP Server แบบ npx เช่น @modelcontextprotocol/server-*',
            'sudo apt-get install -y nodejs npm', 'winget install -e --id OpenJS.NodeJS.LTS', 'brew install node');
        $tool('uv_install', 'ติดตั้ง uv (uvx)', 'ใช้รัน MCP Server ภาษา Python เช่น mcp-server-fetch, mcp-server-git',
            'sudo apt-get install -y pipx && sudo env PIPX_HOME=/opt/pipx PIPX_BIN_DIR=/usr/local/bin pipx install uv', 'winget install -e --id astral-sh.uv', 'brew install uv');
        $tool('git_install', 'ติดตั้ง Git', 'บาง MCP Server ต้องใช้ git', 'sudo apt-get install -y git', 'winget install -e --id Git.Git', 'brew install git');

        // ---------- Apache ----------
        if ($deb) {
            $add('apache_modules', 'เปิด Apache modules (rewrite, headers)', 'จำเป็นสำหรับ .htaccess ของระบบนี้', 'sudo a2enmod rewrite headers && sudo systemctl reload apache2', true, true);
            $add('apache_restart', 'Restart Apache', 'โหลด php.ini / config ใหม่', 'sudo systemctl restart apache2', true, true);
            $pub = dirname(__DIR__, 2) . '/public';
            $add('apache_override', 'เปิด .htaccess และส่ง Authorization ให้ PHP', "เพิ่มบล็อกนี้นอก <VirtualHost> (เช่นใน /etc/apache2/sites-enabled/000-default.conf) แล้ว reload: <Directory $pub> AllowOverride All / CGIPassAuth On </Directory>",
                "printf '<Directory $pub>\\n    AllowOverride All\\n    CGIPassAuth On\\n</Directory>\\n' | sudo tee /etc/apache2/conf-available/mcp-infra-public.conf && sudo a2enconf mcp-infra-public && sudo systemctl reload apache2", true, true);
            // path ตามที่ Apache เห็น (SCRIPT_FILENAME — กรณีโฟลเดอร์เป็น symlink) และ path จริง
            $roots = array_unique(array_filter([dirname(__DIR__, 2), isset($_SERVER['SCRIPT_FILENAME']) && str_ends_with((string)$_SERVER['SCRIPT_FILENAME'], '/public/admin/index.php') ? dirname((string)$_SERVER['SCRIPT_FILENAME'], 3) : '']));
            $rx = count($roots) > 1 ? '(' . implode('|', array_map(fn($r) => preg_quote($r, '#'), $roots)) . ')' : preg_quote(reset($roots), '#');
            $add('apache_deny_private', 'ปิดโฟลเดอร์นอก public/ จากภายนอก', "ห้ามเข้าถึง logs/ src/ sql/ deploy/ ทางเว็บ (กุญแจเข้ารหัส, log, โค้ด) — ไม่แตะสิทธิ์ของ public/",
                "printf '<DirectoryMatch \"^" . $rx . "/(logs|src|sql|deploy|tests|vendor)(/|$)\">\\n    Require all denied\\n</DirectoryMatch>\\n' | sudo tee /etc/apache2/conf-available/mcp-infra-private.conf && sudo a2enconf mcp-infra-private && sudo apache2ctl configtest && sudo systemctl reload apache2", true, true);
            $add('apache_dotfiles', 'ยกเว้น /.well-known/ จากกฎซ่อนไฟล์จุด', 'security.conf: RedirectMatch 404 "/\." → "/\.(?!well-known/)"',
                'sudo sed -i \'s|^\(RedirectMatch 404 "/[\\\\]\.\)"$|\1(?!well-known/)"|\' /etc/apache2/conf-available/security.conf && sudo systemctl reload apache2', true, true);
            $add('deploy_full', 'ติดตั้งทั้งชุดบน Debian (สคริปต์เดิม)', 'ติดตั้ง apache2, mariadb, php และสร้าง token/DB ให้', 'sudo ./deploy/install-debian.sh');
        } else {
            $add('apache_modules', 'เปิด mod_rewrite / mod_headers', 'แก้ httpd.conf: ถอด # หน้า LoadModule rewrite_module และ headers_module', null, false, false,
                $win ? 'ไฟล์: ' . dirname(PHP_BINARY, 2) . '\\apache\\conf\\httpd.conf' : '');
            $add('apache_restart', 'Restart Apache', 'โหลด php.ini / config ใหม่', null, false, false, $win ? 'กด Stop แล้ว Start แถว Apache ใน XAMPP Control Panel' : '');
        }

        return $d;
    }

    public static function get(string $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    /** อนุญาตให้ "รันบนเซิร์ฟเวอร์" ได้หรือไม่: auto = เฉพาะเครื่องที่เรียกจาก localhost */
    public static function runAllowed(Config $c): bool
    {
        $v = $c->get('ALLOW_RUN', 'auto');
        if ($v === true || $v === '1' || strtolower((string)$v) === 'true') return true;
        if ($v === false || $v === '0' || strtolower((string)$v) === 'false' || $v === '') return false;
        return Env::isLoopback();
    }
}
