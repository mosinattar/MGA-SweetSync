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

require_role(['admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('This request method is not supported.');
}

function admin_update_order_status_redirect($orderId, $type, $message)
{
    $_SESSION['admin_order_status_notice'] = [
        'type' => $type,
        'message' => $message,
    ];

    $location = 'order-details.php';
    if ($orderId !== null) {
        $location .= '?id=' . rawurlencode($orderId);
    }

    header('Location: ' . $location, true, 303);
    exit;
}

function admin_update_order_status_normalize_id($value)
{
    if (!is_string($value) || strlen($value) > 20 || !preg_match('/\A[0-9]+\z/', $value)) {
        return null;
    }

    $normalized = ltrim($value, '0');
    if (
        $normalized === ''
        || (strlen($normalized) === 20 && strcmp($normalized, '18446744073709551615') > 0)
    ) {
        return null;
    }

    return $normalized;
}

$orderId = admin_update_order_status_normalize_id(
    isset($_POST['order_id']) ? $_POST['order_id'] : null
);
$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';

if (!app_validate_csrf_token($submittedToken)) {
    admin_update_order_status_redirect(
        $orderId,
        'error',
        'Your request could not be verified. Refresh the order page and try again.'
    );
}

if ($orderId === null) {
    admin_update_order_status_redirect(
        null,
        'error',
        'The order ID is invalid. Please select an order and try again.'
    );
}

$allowedStatuses = [
    'pending',
    'confirmed',
    'preparing',
    'out_for_delivery',
    'delivered',
    'cancelled',
];
$newStatus = isset($_POST['order_status']) && is_string($_POST['order_status'])
    ? $_POST['order_status']
    : '';

if (!in_array($newStatus, $allowedStatuses, true)) {
    admin_update_order_status_redirect(
        $orderId,
        'error',
        'Choose a valid order status.'
    );
}

try {
    require_once __DIR__ . '/../config/database.php';
    $pdo->beginTransaction();

    $orderQuery = $pdo->prepare(
        'SELECT id
         FROM orders
         WHERE id = :order_id
         LIMIT 1
         FOR UPDATE'
    );
    $orderQuery->execute(['order_id' => $orderId]);
    $existingOrder = $orderQuery->fetchColumn();

    if ($existingOrder === false) {
        $pdo->rollBack();
        admin_update_order_status_redirect(
            $orderId,
            'error',
            'That order could not be found. No status was changed.'
        );
    }

    $updateOrder = $pdo->prepare(
        'UPDATE orders
         SET order_status = :order_status
         WHERE id = :order_id'
    );
    $updateOrder->execute([
        'order_status' => $newStatus,
        'order_id' => $orderId,
    ]);
    $pdo->commit();

    admin_update_order_status_redirect(
        $orderId,
        'success',
        'The order status was updated successfully.'
    );
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Admin order status update failed.');
    admin_update_order_status_redirect(
        $orderId,
        'error',
        'We could not update the order status right now. Please try again later.'
    );
}
