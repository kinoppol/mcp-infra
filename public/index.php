<?php
declare(strict_types=1);
ini_set('display_errors', '0');

// เปิดจากเบราว์เซอร์ (GET + text/html) → ไปหน้าจัดการ แทนการตอบ JSON
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')) {
    $base = rtrim(str_replace(chr(92), '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
    header('Location: ' . $base . '/admin/index.php', true, 302);
    exit;
}

require __DIR__ . '/../src/bootstrap.php';

use Mcp\{Config, HttpTransport};

(new HttpTransport(Config::load(dirname(__DIR__))))->handle();
