<?php
require_once __DIR__ . '/vendor/autoload.php';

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