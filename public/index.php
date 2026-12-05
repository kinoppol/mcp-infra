<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require __DIR__ . '/../src/bootstrap.php';

use Mcp\{Config, HttpTransport, Server};

$config = Config::load(dirname(__DIR__));
$server = new Server($config);
(new HttpTransport($config, $server))->handle();
