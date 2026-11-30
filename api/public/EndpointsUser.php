<?php
use App\Services\DatabaseService;

/** @var DatabaseService $db */
/** @var \App\Routers\ApiRouter $api */

$api->addEndpoint('GET', '/status', function () {
    echo json_encode([
        "api" => "online",
        "database" => DatabaseService::isOnline() ? "online" : "offline",
    ]);
});

$api->addEndpoint('POST', '/login', function() use ($db) {

    $data = json_decode(file_get_contents('php://input'), true);

    $username = $data['username'];
    $password = $data['password'];

    echo json_encode(['username' => $username]);
});

$api->addEndpoint('POST', '/register', function() use ($db) {

    $data = json_decode(file_get_contents('php://input'), true);

    $username = $data['username'];
    $password = $data['password'];
    $cpassword = $data['cpassword'];

    if ($password != $cpassword) {
        echo json_encode(['ERROR' => 'Passwords do not match']);
        return;
    }

    echo json_encode(['SUCCESS' => 'Signup Successfull']);
});