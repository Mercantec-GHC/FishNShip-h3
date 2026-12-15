<?php
// #     #
// ##   ##
// ### ###  -+++-
//  #0#0#--+++++++--
//   ###-+++++++++++-\
//   <=> -++    -++   \
//        -+     -+    |
//        ++     ++    +
//       ##     ##
require_once __DIR__ . '/vendor/autoload.php';

header("Access-Control-Allow-Origin: http://localhost:5173");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json");

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->safeLoad();

use App\Routers\ApiRouter;
use App\Services\DatabaseService;
use App\Services\MigrationService;

$api = new ApiRouter();
$migration = new MigrationService();

$pending = $migration->pending();

// Load the correct endpoints
if($pending) {
    require_once __DIR__ . '/public/EndpointsMigration.php';
} else {
    $db = DatabaseService::getInstance();

    require_once __DIR__ . '/public/Endpoints.php';
    require_once __DIR__ . '/public/EndpointsUser.php';
}

// Handle request
$api->handleRequest($pending);