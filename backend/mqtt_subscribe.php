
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

    $orderId = $data['orderId'];
    $fishId = $data['fishId'];
    $status = $data['status'];

    echo "Order ID: " . $orderId . "\n";
    echo "Fish ID: " . $fishId . "\n";
    echo "Status: " . $status . "\n";

    // Send status to the API
    $url = "http://localhost/FishNShip-h3/api/orders/" . $orderId . "/status";

    $payload = json_encode([
        'status' => $status
    ]);

    $ch = curl_init($url);

    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json'
    ]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    $response = curl_exec($ch);

    if ($response === false) {
        echo "API error: " . curl_error($ch) . "\n";
    } else {
        echo "API response: " . $response . "\n";
    }

    curl_close($ch);

    echo "\n";

}, 0);

$mqtt->loop(true);
