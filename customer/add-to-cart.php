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

function customer_add_cart_flash($type, $message)
{
    $_SESSION['cart_notice'] = [
        'type' => $type,
        'message' => $message,
    ];
}

function customer_add_cart_redirect()
{
    header('Location: cart.php', true, 303);
    exit;
}

function customer_add_cart_positive_decimal($value, $maximum)
{
    if (!is_string($value) || $value === '' || strlen($value) > strlen($maximum) || !preg_match('/\A[0-9]+\z/', $value)) {
        return null;
    }

    $normalized = ltrim($value, '0');
    if (
        $normalized === ''
        || strlen($normalized) > strlen($maximum)
        || (strlen($normalized) === strlen($maximum) && strcmp($normalized, $maximum) > 0)
    ) {
        return null;
    }

    return $normalized;
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
$sessionToken = isset($_SESSION['login_csrf_token']) && is_string($_SESSION['login_csrf_token'])
    ? $_SESSION['login_csrf_token']
    : '';

if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    http_response_code(403);
    exit('Your request could not be verified. Refresh the page and try again.');
}

$productId = isset($_POST['product_id'])
    ? customer_add_cart_positive_decimal($_POST['product_id'], '18446744073709551615')
    : null;
$quantityInput = isset($_POST['quantity']) ? $_POST['quantity'] : '1';
$quantity = customer_add_cart_positive_decimal($quantityInput, '4294967295');

if ($productId === null || $quantity === null) {
    customer_add_cart_flash('error', 'Choose a valid product and quantity before adding it to your cart.');
    customer_add_cart_redirect();
}

$customer = current_user();
try {
    require_once __DIR__ . '/../config/database.php';
    $pdo->beginTransaction();

    $productQuery = $pdo->prepare(
        'SELECT id
         FROM products
         WHERE id = :product_id
           AND is_active = 1
         LIMIT 1
         FOR UPDATE'
    );
    $productQuery->execute(['product_id' => $productId]);

    if (!$productQuery->fetch()) {
        $pdo->rollBack();
        customer_add_cart_flash('error', 'That product is unavailable and was not added to your cart.');
        customer_add_cart_redirect();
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
        $createCartQuery = $pdo->prepare('INSERT INTO cart (user_id) VALUES (:user_id)');
        $createCartQuery->execute(['user_id' => $customer['user_id']]);
        $cartId = (string) $pdo->lastInsertId();
    } else {
        $cartId = (string) $cart['id'];
    }

    $itemQuery = $pdo->prepare(
        'SELECT id, quantity
         FROM cart_items
         WHERE cart_id = :cart_id
           AND product_id = :product_id
         LIMIT 1
         FOR UPDATE'
    );
    $itemQuery->execute([
        'cart_id' => $cartId,
        'product_id' => $productId,
    ]);
    $cartItem = $itemQuery->fetch();
    $requestedQuantity = (int) $quantity;

    if ($cartItem) {
        $newQuantity = (int) $cartItem['quantity'] + $requestedQuantity;
        if ($newQuantity > 4294967295) {
            $pdo->rollBack();
            customer_add_cart_flash('error', 'The requested quantity exceeds the allowed limit.');
            customer_add_cart_redirect();
        }

        $updateQuery = $pdo->prepare(
            'UPDATE cart_items
             SET quantity = :quantity
             WHERE id = :item_id
               AND cart_id = :cart_id'
        );
        $updateQuery->execute([
            'quantity' => $newQuantity,
            'item_id' => $cartItem['id'],
            'cart_id' => $cartId,
        ]);
    } else {
        $insertQuery = $pdo->prepare(
            'INSERT INTO cart_items (cart_id, product_id, quantity)
             VALUES (:cart_id, :product_id, :quantity)'
        );
        $insertQuery->execute([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => $requestedQuantity,
        ]);
    }

    $touchCartQuery = $pdo->prepare('UPDATE cart SET updated_at = CURRENT_TIMESTAMP WHERE id = :cart_id');
    $touchCartQuery->execute(['cart_id' => $cartId]);
    $pdo->commit();

    customer_add_cart_flash('success', 'The treat was added to your cart.');
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Add-to-cart operation failed: ' . $exception->getMessage());
    customer_add_cart_flash('error', 'We could not update your cart right now. Please try again.');
}

customer_add_cart_redirect();
