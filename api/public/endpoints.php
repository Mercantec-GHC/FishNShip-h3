<?php
use App\Services\DatabaseService;

/** @var DatabaseService $db */
/** @var \App\Routers\ApiRouter $api */

$api->addEndpoint('GET', '/', function () use ($api) {
    header("Content-Type: text/html; charset=UTF-8");

    require __DIR__ . '/../admin/index.php';
});

$api->addEndpoint('GET', '/status', function () {
    echo json_encode([
        "success" => true,
        "api" => "online",
        "database" => DatabaseService::isOnline() ? "online" : "offline",
    ]);
}, 'Get the status of the api and database');

$api->addEndpoint('GET', '/fish', function()  use ($db) {

    // Get all fish
    $items = $db->run('SELECT id, name, price, soldOut FROM fish')->fetchAll();
    
    if (empty($items)) {
        http_response_code(404);
        echo json_encode(['error' => 'No items found']);
        return;
    }
    
    echo json_encode(['fish' => $items]);
}, 'Gets all fishes from database');


$api->addEndpoint('GET', '/fish/{id}', function($params) use ($db) {
    $item = $db->run('SELECT id, name, price, soldOut FROM fish WHERE id = ?',[$params['id']])->fetch();

    if (!$item) {
        http_response_code(404);
        echo json_encode(['error' => 'Item not found']);
        return;
    }

    echo json_encode(['fish' => $item]);
}, 'Gets fish by id from database');


$api->addEndpoint('GET', '/orders', function() use ($db) {
    $orders = $db->run('SELECT orderId, userId, status status FROM fish_orders')->fetchAll();

    if(empty($orders)) {
        http_response_code(404);
        echo json_encode(['error' => 'No items found']);
        return;
    }

    foreach($orders as $order) {
        $products = $db->run('SELECT id, orderId, fishId, amount FROM fish_order_products WHERE orderId = ?',[$order->orderId])->fetchAll();

        $order->products = $products;
    }

    echo json_encode($orders);
});


$api->addEndpoint('GET', '/orders/{orderId}', function($params) use ($db) {
    $order = $db->run('SELECT orderId, userId, status status FROM fish_orders WHERE orderId = ?',[$params['orderId']])->fetch();

    if(!$order) {
        http_response_code(404);
        echo json_encode(['error' => 'item not found']);
        return;
    }

    $products = $db->run('SELECT id, orderId, fishId, amount FROM fish_order_products WHERE orderId = ?',[$params['orderId']])->fetchAll();

    $order->products = $products;

    echo json_encode($order);
});