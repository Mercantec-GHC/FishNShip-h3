
<?php

require __DIR__ . '/vendor/autoload.php';

use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\ConnectionSettings;

$server = '138.199.155.78';
$port = 1883;
$clientId = 'fishnship-php-receiver';

$mqtt = new MqttClient($server, $port, $clientId);

$settings = (new ConnectionSettings())
    ->setConnectTimeout(5);

$mqtt->connect($settings, true);

echo "Connected! Waiting for messages...\n";

// Subscribe to the test topic
$mqtt->subscribe('fishnship/test', function ($topic, $message) {
    echo "Topic: $topic\n";
    echo "Message: $message\n";
}, 0);

// Listen for incoming messages
$mqtt->loop(true);

$mqtt->disconnect();
