#!/usr/bin/env bash
# ติดตั้ง infra-mcp-php บน Debian (LAMP) — รันด้วย sudo จากโฟลเดอร์โปรเจกต์
set -euo pipefail
DEST=/var/www/mcp-infra
apt-get update
apt-get install -y apache2 mariadb-server php php-curl php-mysql libapache2-mod-php
mkdir -p "$DEST" && cp -r public src bin sql logs config.example.php .htaccess "$DEST"/
[ -f "$DEST/config.php" ] || cp "$DEST/config.example.php" "$DEST/config.php"
TOKEN=$(php -r 'echo bin2hex(random_bytes(32));')
DBPASS=$(php -r 'echo bin2hex(random_bytes(12));')
sed -i -e "s/'change-me'/'$TOKEN'/" -e "s/'DB_PASS' => ''/'DB_PASS' => '$DBPASS'/" "$DEST/config.php"
chown -R root:www-data "$DEST"; chmod 640 "$DEST/config.php"; chown www-data "$DEST/logs"
mysql < sql/schema.sql
mysql -e "CREATE USER IF NOT EXISTS 'radius'@'localhost' IDENTIFIED BY '$DBPASS'; GRANT SELECT,INSERT,UPDATE,DELETE ON radius.* TO 'radius'@'localhost'; FLUSH PRIVILEGES;"
cp deploy/apache-debian.conf /etc/apache2/sites-available/mcp-infra.conf
a2enmod rewrite headers >/dev/null; a2ensite mcp-infra >/dev/null; systemctl reload apache2
echo "เสร็จแล้ว  URL: http://$(hostname -I | awk '{print $1}')/mcp/"
echo "MCP_TOKEN: $TOKEN   (แก้ค่า Proxmox/pfSense ใน $DEST/config.php)"
