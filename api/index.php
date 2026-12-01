<?php
require_once __DIR__ . '/vendor/autoload.php';

header("Access-Control-Allow-Origin: http://localhost:5173");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

header("Content-Type: application/json");

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->safeLoad();

use App\Routers\ApiRouter;
use App\Services\DatabaseService;

$api = new ApiRouter();
$db = DatabaseService::getInstance();

// Load endpoints
require_once __DIR__ . '/public/Endpoints.php';
require_once __DIR__ . '/public/EndpointsUser.php';

// Handle request
$api->handleRequest();