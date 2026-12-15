<?php

require_once __DIR__ . '/../../backend/mqtt_publish.php';

use App\Services\DatabaseService;
use App\Services\EmailService;
use App\Services\UserService;

/** @var DatabaseService $db */
/** @var \App\Routers\ApiRouter $api */

$api->addEndpoint('GET', '/ship', function () use ($db) {

    // Get the latest order and customer information
    $result = $db->run(
        'SELECT
            fish_orders.orderId,
            fish_orders.language,
            fish_users.username,
            fish_users.email
        FROM fish_orders
        INNER JOIN fish_users
            ON fish_orders.userId = fish_users.userId
        ORDER BY fish_orders.orderId DESC
        LIMIT 1'
    )->fetch();

    if (!$result) {
        http_response_code(404);

        echo json_encode([
            'success' => false,
            'message' => 'No orders found'
        ]);

        return;
    }

    try {
        $emailService = new EmailService();
        $mailSent = $emailService->sendOrderShipped(
            $result->email,
            $result->username,
            (string) $result->orderId,
            $result->language ?? 'en'
        );

        if (!$mailSent) {
            throw new \RuntimeException('PHPMailer could not send the shipping email');
        }

        echo json_encode([
            'success' => true,
            'message' => 'Shipping email sent successfully',
            'orderId' => $result->orderId,
            'email' => $result->email
        ]);
    } catch (\Throwable $error) {

        http_response_code(500);

        echo json_encode([
            'success' => false,
            'message' => 'Could not send shipping email',
            'error' => $error->getMessage()
        ]);
    }
}, "Test endpoint to send the shipping email");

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
}, "Logs the user in with given credentials");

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
}, "Creates an account with the given credentials");

$api->addEndpoint('POST', '/order', function () use ($db) {

    $data = json_decode(file_get_contents('php://input'), true);

    $userId = $data['userId'] ?? '';
    $fishes = $data['fishes'] ?? [];
    $language = strtolower(substr((string) ($data['language'] ?? 'en'), 0, 2));
    if (!in_array($language, ['en', 'nl', 'da'], true)) {
        $language = 'en';
    }

    try {
        // Create the order
        $db->run(
            'INSERT INTO fish_orders (userId, language) VALUES (?, ?)',
            [$userId, $language]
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
            'SELECT fish.name, fish.name_nl, fish.name_da, fish.price, fish_order_products.amount AS quantity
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
            $itemName = $language === 'nl'
                ? ($item->name_nl ?: $item->name)
                : ($language === 'da' ? ($item->name_da ?: $item->name) : $item->name);
            $lineTotal = (float) $item->price * $quantity;
            if ($language === 'da') {
                // Match the storefront's current EUR-to-DKK conversion.
                $lineTotal *= 7.44;
            }
            $orderTotal += $lineTotal;
            $quantityLabel = [
                'en' => 'Quantity',
                'nl' => 'Aantal',
                'da' => 'Antal',
            ][$language];
            $formattedLineTotal = $language === 'da'
                ? number_format($lineTotal, 2, ',', '.') . ' kr.'
                : '€' . number_format($lineTotal, 2);

            $itemsRows .= '
            <tr>
                <td style="padding:12px 0; border-bottom:1px solid #dce7ef;">
                    <strong>' . $escape($itemName) . '</strong><br>
                    <span>' . $quantityLabel . ': ' . $quantity . '</span>
                </td>
                <td align="right" style="padding:12px 0; border-bottom:1px solid #dce7ef;">
                    ' . $formattedLineTotal . '
                </td>
            </tr>';
        }

        if ($customer) {
            try {
                $emailService = new EmailService();
                $mailSent = $emailService->sendOrderPlaced(
                    $customer->email,
                    $customer->username,
                    (string) $orderId,
                    date('Y-m-d'),
                    $itemsRows,
                    $language === 'da'
                        ? number_format($orderTotal, 2, ',', '.') . ' kr.'
                        : '€' . number_format($orderTotal, 2),
                    $language
                );
            } catch (\Throwable $error) {
                error_log('Could not send order confirmation email: ' . $error->getMessage());
            }
        } else {
            error_log('Could not load the customer for the order confirmation email.');
        }

        if (!$mailSent) {
            error_log('PHPMailer could not send order confirmation email.');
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
}, "Puts the order in the database and sends an order conformation email");