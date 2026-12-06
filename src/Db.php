<?php
namespace Mcp;

final class Db
{
    private static ?\PDO $pdo = null;

    public static function pdo(Config $c): \PDO
    {
        if ($c->get('RADIUS_DENIED')) throw new \RuntimeException('คุณไม่ได้รับมอบหมายให้ดูแล FreeRADIUS — ติดต่อผู้ดูแลระบบ');
        return self::$pdo ??= new \PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c->get('DB_HOST'), $c->get('DB_PORT'), $c->get('DB_NAME')),
            $c->get('DB_USER'), $c->get('DB_PASS'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC, \PDO::ATTR_TIMEOUT => 5]
        );
    }
}
