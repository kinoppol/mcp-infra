<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require __DIR__ . '/../src/bootstrap.php';

use Mcp\{Config, HttpTransport};

(new HttpTransport(Config::load(dirname(__DIR__))))->handle();
