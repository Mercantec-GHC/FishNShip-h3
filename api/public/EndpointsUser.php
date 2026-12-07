<?php

require_once __DIR__ . '/../../backend/mqtt_publish.php';

use App\Services\DatabaseService;
use App\Services\UserService;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

/** @var DatabaseService $db */
/** @var \App\Routers\ApiRouter $api */

$api->addEndpoint('GET', '/status', function () {
    echo json_encode([
        "success" => true,
        "message" => "API is online",
        "api" => "online",
        "database" => DatabaseService::isOnline() ? "online" : "offline",
    ]);
});

$api->addEndpoint('POST', '/login', function () use ($db) {

    $data = json_decode(file_get_contents('php://input'), true);

    $username = $data['username'] ?? '';
    $password = $data['password'] ?? '';

    if ($username == "" || $password == "") {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Username or password is empty'
        ]);
        return;
    }

    $result = $db->run(
        'SELECT * FROM fish_users WHERE username = ?',
        [$username]
    )->fetch();

    $hashed_password = $result->password ?? null;

    if ($hashed_password && password_verify($password, $hashed_password)) {
        $userId = $result->userId;

        echo json_encode([
            'success' => true,
            'message' => 'Logged in successfully',
            'username' => $username,
            'userId' => $userId
        ]);
        return;
    }

    http_response_code(401);

    echo json_encode([
        'success' => false,
        'message' => 'Invalid username or password'
    ]);
});

$api->addEndpoint('POST', '/register', function () use ($db) {

    $data = json_decode(file_get_contents('php://input'), true);

    $username = $data['username'] ?? '';
    $email = $data['email'] ?? '';
    $password = $data['password'] ?? '';
    $cpassword = $data['cpassword'] ?? '';

    if ($username == "" || $email == "" || $password == "" || $cpassword == "") {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Missing information'
        ]);
        return;
    }

    $stmt = $db->run(
        'SELECT * FROM fish_users WHERE username = ?',
        [$username]
    );

    if ($stmt->fetch()) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Username already exists'
        ]);
        return;
    }

    $stmt = $db->run(
        'SELECT * FROM fish_users WHERE email = ?',
        [$email]
    );

    if ($stmt->fetch()) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Email already exists'
        ]);
        return;
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Invalid email address'
        ]);
        return;
    }

    if ($password != $cpassword) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Passwords do not match'
        ]);
        return;
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    $user = new UserService($username, $email, $hash);

    $db->run(
        'INSERT INTO fish_users (username, email, password) VALUES (?, ?, ?)',
        [
            $user->username,
            $user->email,
            $user->password
        ]
    );

    $result = $db->run(
        'SELECT * FROM fish_users WHERE username = ?',
        [$user->username]
    )->fetch();

    echo json_encode([
        'success' => true,
        'message' => 'Account created successfully',
        'userId' => $result->userId,
        'username' => $result->username
    ]);
});

$api->addEndpoint('POST', '/order', function () use ($db) {

    $data = json_decode(file_get_contents('php://input'), true);

    $userId = $data['userId'] ?? '';
    $fishes = $data['fishes'] ?? [];

    try {
        // Create the order
        $db->run(
            'INSERT INTO fish_orders (userId) VALUES (?)',
            [$userId]
        );

        $orderId = (int) $db->lastInsertId();

        // Collect fish IDs
        $fishIds = [];

        foreach ($fishes as $fish) {

            $fishId = (int) $fish['id'];
            $quantity = (int) $fish['quantity'];

            // Save fish in the database
            $db->run(
                'INSERT INTO fish_order_products (orderId, fishId, amount) VALUES (?, ?, ?)',
                [
                    $orderId,
                    $fishId,
                    $quantity
                ]
            );

            // Repeat fish ID according to quantity
            for ($i = 0; $i < $quantity; $i++) {
                $fishIds[] = $fishId;
            }
        }

    } catch (\Throwable $error) {

        http_response_code(500);

        echo json_encode([
            'success' => false,
            'message' => 'Could not create order'
        ]);

        return;
    }

    // Send order to warehouse through MQTT
    try {

        publishWarehouseOrder($orderId, $fishIds);

        $warehouseSent = true;

    } catch (\Throwable $error) {

        $warehouseSent = false;
    }

    if ($warehouseSent) {
        //send mail with php mailer
        $mailSent = false;

        $customer = $db->run('SELECT username, email FROM fish_users WHERE userId = ?', [$userId])->fetch();

        $items = $db->run(
            'SELECT fish.name, fish.price, fish_order_products.amount AS quantity
            FROM fish_order_products
            JOIN fish ON fish.id = fish_order_products.fishId
            WHERE fish_order_products.orderId = ?',
            [$orderId]
        )->fetchAll();

        $escape = static fn($value) => htmlspecialchars(
            (string) $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );

        $itemsRows = '';
        $orderTotal = 0;

        foreach ($items as $item) {
            $quantity = (int) $item->quantity;
            $lineTotal = (float) $item->price * $quantity;
            $orderTotal += $lineTotal;

            $itemsRows .= '
            <tr>
                <td style="padding:12px 0; border-bottom:1px solid #dce7ef;">
                    <strong>' . $escape($item->name) . '</strong><br>
                    <span>Quantity: ' . $quantity . '</span>
                </td>
                <td align="right" style="padding:12px 0; border-bottom:1px solid #dce7ef;">
                    €' . number_format($lineTotal, 2) . '
                </td>
            </tr>';
        }

        $template = file_get_contents(__DIR__ . '/mails/orderPlacedMail.html');

        if ($customer && $template !== false) {
            $emailBody = strtr($template, [
                '{{customer_name}}' => $escape($customer->username),
                '{{order_number}}' => $escape($orderId),
                '{{order_date}}' => date('Y-m-d'),
                '{{items_rows}}' => $itemsRows,
                '{{order_total}}' => '€' . number_format($orderTotal, 2),
            ]);
        }

        $mail = new PHPMailer();

        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = 'fishnship.fish@gmail.com';
        $mail->Password = $_ENV['FISHNSHIP_GMAIL_APP_PASSWORD'] ?? '';
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;

        $mail->setFrom('fishnship.fish@gmail.com', "Fish 'n Ship");
        $mail->addAddress($customer->email, $customer->username);
        $mail->Subject = 'Your order has been placed';
        $mail->isHTML(true);
        $mail->Body = $emailBody;
        $mail->AltBody = 'Your order #' . $orderId . ' has been placed. '
            . 'Total: €' . number_format($orderTotal, 2);

        $mailSent = $mail->send();

        if (!$mailSent) {
            error_log('PHPMailer error: ' . $mail->ErrorInfo);
        }
    } else {
        error_log('Could not load the customer or order email template.');
    }

    echo json_encode([
        'success' => true,
        'orderId' => $orderId,
        'userId' => $userId,
        'fishes' => $fishes,
        'warehouseSent' => $warehouseSent,
        'mailSent' => $mailSent
    ]);
});
