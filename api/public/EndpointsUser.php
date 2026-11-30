<?php
use App\Services\DatabaseService;

/** @var DatabaseService $db */
/** @var \App\Routers\ApiRouter $api */

$api->addEndpoint('POST', '/login', function() use ($db) {

    echo json_encode(['notin' => 'ben']);

});

$api->addEndpoint('POST', '/register', function() use ($db) {

    echo json_encode(['notin' => 'ben']);

});