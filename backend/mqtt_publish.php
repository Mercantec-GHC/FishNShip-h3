
<?php

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/mqtt_topics.php';

use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\ConnectionSettings;

function publishWarehouseOrder(int $orderId, array $fishIds): void
{
    $mqtt = new MqttClient(
        '138.199.155.78',
        1883,
        'fishnship-publisher'
    );

    $settings = (new ConnectionSettings())
        ->setConnectTimeout(5);

    $mqtt->connect($settings, true);

    $payload = json_encode([
        'orderId' => $orderId,
        'fishId' => $fishIds
    ]);

    $mqtt->publish(TOPIC_ORDER, $payload, 0);

    $mqtt->disconnect();
}