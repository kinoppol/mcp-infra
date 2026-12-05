<?php
declare(strict_types=1);
// หน้าจัดการ MCP Server (Web UI) — เปิดที่ /admin/
require __DIR__ . '/../../src/bootstrap.php';
(new Mcp\Admin\App(dirname(__DIR__, 2)))->run();
