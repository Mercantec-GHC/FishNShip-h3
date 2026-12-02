<?php

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/mqtt_topics.php';

use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\ConnectionSettings;

$mqtt = new MqttClient(
    '138.199.155.78',
    1883,
    'fishnship-status-01'
);

$settings = (new ConnectionSettings())
    ->setConnectTimeout(5);

$mqtt->connect($settings, true);

echo "Listening for warehouse status...\n";

$mqtt->subscribe(TOPIC_STATUS, function ($topic, $message) {

    $data = json_decode($message, true);

    if ($data === null) {
        echo "Invalid JSON received\n";
        return;
    }

    echo "Order ID: " . $data['orderId'] . "\n";

    echo "Fish ID: " . $data['fishId'] . "\n";

    echo "Status: " . $data['status'] . "\n\n";

}, 0);

$mqtt->loop(true);