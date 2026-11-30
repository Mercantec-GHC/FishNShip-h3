<?php
use App\Routers\ApiRouter;
use App\Services\DatabaseService;

$api = new ApiRouter();

$db = DatabaseService::getInstance();

$api->addEndpoint('POST', '/login', function() use ($db) {


    echo json_encode(['notin' => 'ben']);
});

$api->addEndpoint('POST', '/register', function() use ($db) {

    echo json_encode(['notin' => 'ben']);
});