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
    $items = $db->run('SELECT id, name, name_nl, name_da, price, soldOut FROM fish')->fetchAll();
    
    if (empty($items)) {
        http_response_code(404);
        echo json_encode(['error' => 'No items found']);
        return;
    }
    
    echo json_encode(['fish' => $items]);
}, 'Gets all fishes from database');


$api->addEndpoint('GET', '/fish/{id}', function($params) use ($db) {
    $item = $db->run('SELECT id, name, name_nl, name_da, price, soldOut FROM fish WHERE id = ?',[$params['id']])->fetch();

    if (!$item) {
        http_response_code(404);
        echo json_encode(['error' => 'Item not found']);
        return;
    }

    echo json_encode(['fish' => $item]);
}, 'Gets fish by id from database');


$api->addEndpoint('GET', '/orders', function() use ($db) {
    $orders = $db->run('SELECT orderId, userId, status FROM fish_orders')->fetchAll();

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
    $order = $db->run('SELECT orderId, userId, status FROM fish_orders WHERE orderId = ?',[$params['orderId']])->fetch();

    if(!$order) {
        http_response_code(404);
        echo json_encode(['error' => 'item not found']);
        return;
    }

    $products = $db->run('SELECT id, orderId, fishId, amount FROM fish_order_products WHERE orderId = ?',[$params['orderId']])->fetchAll();

    $order->products = $products;

    echo json_encode($order);
});


$api->addEndpoint('POST', '/orders/{orderId}/status', function($params) use ($db) {
    $data = json_decode(file_get_contents('php://input'), true);
    $status = $data['status'];

    $statusOptions = ['pending','processing','completed','cancelled'];

    if (!in_array($status, $statusOptions)) {
        http_response_code(404);
        echo json_encode(['error' => 'not an eligible status']);
        return;
    }

    $existingOrder = $db->run('SELECT orderId FROM fish_orders WHERE orderId = ?',[$params['orderId']])->fetch();

    if (!$existingOrder) {
        http_response_code(404);
        echo json_encode(['error' => 'order not found']);
        return;
    }

    try {
        $db->run('UPDATE fish_orders SET status = ? WHERE orderId = ?',[$status, $params['orderId']]);

        echo json_encode(['success' => 'updated status']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => 'failed to update status']);
    }
});