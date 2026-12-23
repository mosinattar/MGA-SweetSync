<?php
require_once __DIR__ . '/../includes/auth.php';

if (!app_start_session()) {
    http_response_code(500);
    exit('Unable to verify your session. Please try again.');
}

app_disable_protected_page_caching();

if (!is_authenticated()) {
    header('Location: ../login.php', true, 302);
    exit;
}

require_role(['customer']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('This request method is not supported.');
}

function customer_place_order_redirect()
{
    header('Location: checkout.php', true, 303);
    exit;
}

function customer_place_order_store_errors($address, $errors)
{
    $_SESSION['checkout_address'] = $address;
    $_SESSION['checkout_errors'] = $errors;
}

function customer_place_order_length($value)
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function customer_place_order_valid_phone($phone)
{
    return is_string($phone)
        && preg_match('/\A[0-9]{10}\z/', $phone)
        && !preg_match('/\A([0-9])\1{9}\z/', $phone)
        && preg_match('/\A[6-9][0-9]{9}\z/', $phone);
}

function customer_place_order_number()
{
    return 'MGA' . date('ymdHis') . strtoupper(bin2hex(random_bytes(7)));
}

$submittedCsrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
if (!app_validate_csrf_token($submittedCsrfToken)) {
    http_response_code(403);
    exit('Your order request could not be verified. Refresh checkout and try again.');
}

$submittedToken = isset($_POST['submission_token']) && is_string($_POST['submission_token'])
    ? $_POST['submission_token']
    : '';
$sessionSubmissionToken = isset($_SESSION['checkout_submission_token'])
    && is_string($_SESSION['checkout_submission_token'])
    ? $_SESSION['checkout_submission_token']
    : '';

if (
    $sessionSubmissionToken === ''
    || !hash_equals($sessionSubmissionToken, $submittedToken)
) {
    http_response_code(409);
    exit('This checkout form has already been used or has expired. Refresh checkout to continue.');
}

$addressFields = [
    'house_building' => ['label' => 'House/Building', 'max' => 120],
    'street_area' => ['label' => 'Street/Area', 'max' => 160],
    'city' => ['label' => 'City', 'max' => 100],
    'state' => ['label' => 'State', 'max' => 100],
    'pin_code' => ['label' => 'PIN code', 'max' => 6],
];
$address = [];
$errors = [];

foreach ($addressFields as $field => $rules) {
    if (!isset($_POST[$field]) || !is_string($_POST[$field])) {
        $address[$field] = '';
        $errors[] = $rules['label'] . ' is required.';
        continue;
    }

    $value = trim($_POST[$field]);
    $address[$field] = $value;
    if ($value === '') {
        $errors[] = $rules['label'] . ' is required.';
    } elseif (customer_place_order_length($value) > $rules['max']) {
        $errors[] = $rules['label'] . ' must be ' . $rules['max'] . ' characters or fewer.';
    }
}

if (
    isset($address['pin_code'])
    && $address['pin_code'] !== ''
    && !preg_match('/\A[0-9]{6}\z/', $address['pin_code'])
) {
    $errors[] = 'Enter a valid 6-digit PIN code.';
}

if (
    isset($address['house_building'], $address['street_area'])
    && customer_place_order_length($address['house_building'] . ', ' . $address['street_area']) > 255
) {
    $errors[] = 'The combined delivery address must be 255 characters or fewer.';
}

if ($errors) {
    customer_place_order_store_errors($address, $errors);
    customer_place_order_redirect();
}

$customer = current_user();
if ($customer === null) {
    http_response_code(403);
    exit('You do not have permission to place this order.');
}

try {
    require_once __DIR__ . '/../config/database.php';
    $pdo->beginTransaction();

    $customerQuery = $pdo->prepare(
        'SELECT id, name, phone
         FROM users
         WHERE id = :user_id
           AND role = :role
         LIMIT 1
         FOR UPDATE'
    );
    $customerQuery->execute([
        'user_id' => $customer['user_id'],
        'role' => 'customer',
    ]);
    $customerRecord = $customerQuery->fetch();

    if (!$customerRecord) {
        $pdo->rollBack();
        http_response_code(403);
        exit('You do not have permission to place this order.');
    }

    if (!customer_place_order_valid_phone($customerRecord['phone'])) {
        $pdo->rollBack();
        customer_place_order_store_errors($address, [
            'Your account must have a valid 10-digit Indian mobile number before placing an order.',
        ]);
        customer_place_order_redirect();
    }

    if (customer_place_order_length($customerRecord['name']) > 100) {
        $pdo->rollBack();
        customer_place_order_store_errors($address, [
            'Your account name is too long to place this order. Please contact the bakery for help.',
        ]);
        customer_place_order_redirect();
    }

    $cartQuery = $pdo->prepare(
        'SELECT id
         FROM cart
         WHERE user_id = :user_id
         LIMIT 1
         FOR UPDATE'
    );
    $cartQuery->execute(['user_id' => $customer['user_id']]);
    $cart = $cartQuery->fetch();

    if (!$cart) {
        $pdo->rollBack();
        customer_place_order_store_errors($address, ['Your cart is empty. Add a treat before placing an order.']);
        customer_place_order_redirect();
    }

    $cartId = (string) $cart['id'];
    $itemsQuery = $pdo->prepare(
        'SELECT ci.id AS cart_item_id, ci.product_id, ci.quantity,
                p.id AS available_product_id, p.name AS product_name,
                p.price, p.is_active,
                CAST(p.price * ci.quantity AS DECIMAL(10,2)) AS line_subtotal
         FROM cart_items AS ci
         LEFT JOIN products AS p ON p.id = ci.product_id
         WHERE ci.cart_id = :cart_id
         ORDER BY ci.id
         FOR UPDATE'
    );
    $itemsQuery->execute(['cart_id' => $cartId]);
    $cartItems = $itemsQuery->fetchAll();

    if (!$cartItems) {
        $pdo->rollBack();
        customer_place_order_store_errors($address, ['Your cart is empty. Add a treat before placing an order.']);
        customer_place_order_redirect();
    }

    foreach ($cartItems as $item) {
        if (
            $item['available_product_id'] === null
            || (int) $item['is_active'] !== 1
            || !is_string($item['product_name'])
            || customer_place_order_length($item['product_name']) > 150
            || !preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', (string) $item['price'])
            || (float) $item['price'] < 0
            || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $item['quantity'])
            || !preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', (string) $item['line_subtotal'])
        ) {
            $pdo->rollBack();
            customer_place_order_store_errors($address, [
                'Your cart contains an unavailable or invalid product. Return to your cart and try again.',
            ]);
            customer_place_order_redirect();
        }
    }

    $subtotalQuery = $pdo->prepare(
        'SELECT CAST(SUM(p.price * ci.quantity) AS DECIMAL(10,2))
         FROM cart_items AS ci
         INNER JOIN products AS p ON p.id = ci.product_id
         WHERE ci.cart_id = :cart_id
           AND p.is_active = 1'
    );
    $subtotalQuery->execute(['cart_id' => $cartId]);
    $subtotal = (string) $subtotalQuery->fetchColumn();

    if (!preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', $subtotal)) {
        throw new RuntimeException('Cart subtotal is outside the supported order amount range.');
    }

    // Checkout has no delivery charge configured; preserve the existing zero-charge behavior.
    $deliveryCharge = '0.00';
    $totalAmount = $subtotal;
    $deliveryAddress = $address['house_building'] . ', ' . $address['street_area'];
    $orderId = null;
    $orderCreated = false;

    for ($attempt = 0; $attempt < 5; $attempt++) {
        try {
            $orderInsert = $pdo->prepare(
                'INSERT INTO orders (
                    user_id, order_number, subtotal, delivery_charge, total_amount,
                    delivery_name, delivery_phone, delivery_address, delivery_city,
                    delivery_state, delivery_pincode, order_status, payment_status
                 ) VALUES (
                    :user_id, :order_number, :subtotal, :delivery_charge, :total_amount,
                    :delivery_name, :delivery_phone, :delivery_address, :delivery_city,
                    :delivery_state, :delivery_pincode, :order_status, :payment_status
                 )'
            );
            $orderInsert->execute([
                'user_id' => $customer['user_id'],
                'order_number' => customer_place_order_number(),
                'subtotal' => $subtotal,
                'delivery_charge' => $deliveryCharge,
                'total_amount' => $totalAmount,
                'delivery_name' => $customerRecord['name'],
                'delivery_phone' => $customerRecord['phone'],
                'delivery_address' => $deliveryAddress,
                'delivery_city' => $address['city'],
                'delivery_state' => $address['state'],
                'delivery_pincode' => $address['pin_code'],
                'order_status' => 'pending',
                'payment_status' => 'pending',
            ]);
            $orderId = (string) $pdo->lastInsertId();
            $orderCreated = true;
            break;
        } catch (PDOException $exception) {
            $errorInfo = $exception->errorInfo;
            $isOrderNumberCollision = isset($errorInfo[1], $errorInfo[2])
                && (int) $errorInfo[1] === 1062
                && strpos($errorInfo[2], 'order_number') !== false;
            if (!$isOrderNumberCollision) {
                throw $exception;
            }
        }
    }

    if (!$orderCreated || $orderId === null) {
        throw new RuntimeException('Unable to generate a unique order number.');
    }

    $itemInsert = $pdo->prepare(
        'INSERT INTO order_items (
            order_id, product_id, product_name, price, quantity, subtotal
         ) VALUES (
            :order_id, :product_id, :product_name, :price, :quantity, :subtotal
         )'
    );

    foreach ($cartItems as $item) {
        $itemInsert->execute([
            'order_id' => $orderId,
            'product_id' => $item['product_id'],
            'product_name' => $item['product_name'],
            'price' => $item['price'],
            'quantity' => $item['quantity'],
            'subtotal' => $item['line_subtotal'],
        ]);
    }

    $clearCartQuery = $pdo->prepare('DELETE FROM cart_items WHERE cart_id = :cart_id');
    $clearCartQuery->execute(['cart_id' => $cartId]);
    $pdo->commit();

    unset($_SESSION['checkout_submission_token'], $_SESSION['checkout_address'], $_SESSION['checkout_errors']);
    header('Location: order-confirmation.php?id=' . rawurlencode($orderId), true, 303);
    exit;
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Customer place-order operation failed: ' . $exception->getMessage());
    customer_place_order_store_errors($address, [
        'We could not place your order right now. Your cart has not been cleared. Please try again.',
    ]);
    customer_place_order_redirect();
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Customer place-order validation failed: ' . $exception->getMessage());
    customer_place_order_store_errors($address, [
        'We could not place your order because its total exceeds the supported amount. Your cart has not been cleared.',
    ]);
    customer_place_order_redirect();
}
