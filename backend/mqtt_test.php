
<?php

require __DIR__ . '/vendor/autoload.php';

use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\ConnectionSettings;

$server = '138.199.155.78';
$port = 1883;
$clientId = 'fishnship-php';

$mqtt = new MqttClient($server, $port, $clientId);

$settings = (new ConnectionSettings())
    ->setConnectTimeout(5);

$mqtt->connect($settings, true);

echo "Connected to MQTT broker!\n";

// Publish a test message
$topic = 'fishnship/test';
$message = 'Hello from PHP!';

$mqtt->publish($topic, $message, 0);

echo "Message sent: $message\n";

$mqtt->disconnect();
