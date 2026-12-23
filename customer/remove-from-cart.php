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

function customer_remove_cart_flash($type, $message)
{
    $_SESSION['cart_notice'] = [
        'type' => $type,
        'message' => $message,
    ];
}

function customer_remove_cart_redirect()
{
    header('Location: cart.php', true, 303);
    exit;
}

function customer_remove_cart_positive_decimal($value, $maximum)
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

$cartItemId = isset($_POST['cart_item_id'])
    ? customer_remove_cart_positive_decimal($_POST['cart_item_id'], '18446744073709551615')
    : null;

if ($cartItemId === null) {
    customer_remove_cart_flash('error', 'Choose a valid cart item to remove.');
    customer_remove_cart_redirect();
}

$customer = current_user();
try {
    require_once __DIR__ . '/../config/database.php';
    $pdo->beginTransaction();

    $itemQuery = $pdo->prepare(
        'SELECT c.id AS cart_id, ci.id AS cart_item_id
         FROM cart AS c
         INNER JOIN cart_items AS ci ON ci.cart_id = c.id
         WHERE c.user_id = :user_id
           AND ci.id = :cart_item_id
         LIMIT 1
         FOR UPDATE'
    );
    $itemQuery->execute([
        'user_id' => $customer['user_id'],
        'cart_item_id' => $cartItemId,
    ]);
    $cartItem = $itemQuery->fetch();

    if (!$cartItem) {
        $pdo->rollBack();
        customer_remove_cart_flash('error', 'That cart item could not be found in your cart.');
        customer_remove_cart_redirect();
    }

    $deleteQuery = $pdo->prepare(
        'DELETE FROM cart_items
         WHERE id = :cart_item_id
           AND cart_id = :cart_id'
    );
    $deleteQuery->execute([
        'cart_item_id' => $cartItem['cart_item_id'],
        'cart_id' => $cartItem['cart_id'],
    ]);

    $touchCartQuery = $pdo->prepare('UPDATE cart SET updated_at = CURRENT_TIMESTAMP WHERE id = :cart_id');
    $touchCartQuery->execute(['cart_id' => $cartItem['cart_id']]);
    $pdo->commit();

    customer_remove_cart_flash('success', 'The item was removed from your cart.');
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Cart item removal failed: ' . $exception->getMessage());
    customer_remove_cart_flash('error', 'We could not update your cart right now. Please try again.');
}

customer_remove_cart_redirect();
