<?php

require __DIR__ . '/mqtt_publish.php';

publishWarehouseCommand([
    'action' => 'test',
    'message' => 'Hello from FishNShip PHP'
]);

echo "Test message published!";