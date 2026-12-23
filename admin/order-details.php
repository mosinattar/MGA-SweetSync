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

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('This request method is not supported.');
}

$admin = current_user();
if ($admin === null) {
    http_response_code(403);
    exit('You do not have permission to access this page.');
}

function admin_order_details_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_order_details_money($amount)
{
    $value = is_scalar($amount) ? (string) $amount : '';
    if (!preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', $value)) {
        return '0.00';
    }

    $parts = explode('.', $value, 2);
    $whole = ltrim($parts[0], '0');
    if ($whole === '') {
        $whole = '0';
    }
    $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
    $fraction = isset($parts[1]) ? str_pad($parts[1], 2, '0') : '00';

    return $whole . '.' . $fraction;
}

$order = null;
$orderItems = [];
$payments = [];
$pageError = '';
$orderId = null;
$csrfToken = app_csrf_token();
$statusNotice = isset($_SESSION['admin_order_status_notice'])
    && is_array($_SESSION['admin_order_status_notice'])
    ? $_SESSION['admin_order_status_notice']
    : null;
unset($_SESSION['admin_order_status_notice']);

if (
    !isset($_GET['id'])
    || !is_string($_GET['id'])
    || strlen($_GET['id']) > 20
    || !preg_match('/\A[0-9]+\z/', $_GET['id'])
) {
    http_response_code(404);
    $pageError = 'We could not find that order.';
} else {
    $normalizedId = ltrim($_GET['id'], '0');
    if (
        $normalizedId === ''
        || (strlen($normalizedId) === 20 && strcmp($normalizedId, '18446744073709551615') > 0)
    ) {
        http_response_code(404);
        $pageError = 'We could not find that order.';
    } else {
        $orderId = $normalizedId;
    }
}

if ($orderId !== null) {
    try {
        require_once __DIR__ . '/../config/database.php';

        $orderQuery = $pdo->prepare(
            'SELECT o.id, o.order_number, o.subtotal, o.delivery_charge, o.total_amount,
                    o.delivery_name, o.delivery_phone, o.delivery_address,
                    o.delivery_city, o.delivery_state, o.delivery_pincode,
                    o.order_status, o.payment_status, o.created_at,
                    COALESCE(NULLIF(u.name, \'\'), \'Unknown customer\') AS customer_name,
                    COALESCE(u.email, \'\') AS customer_email,
                    COALESCE(u.phone, \'\') AS customer_phone
             FROM orders AS o
             LEFT JOIN users AS u ON u.id = o.user_id
             WHERE o.id = :order_id
             LIMIT 1'
        );
        $orderQuery->execute(['order_id' => $orderId]);
        $order = $orderQuery->fetch();

        if (!$order) {
            http_response_code(404);
            $pageError = 'We could not find that order.';
        } else {
            $itemsQuery = $pdo->prepare(
                'SELECT product_name, price, quantity, subtotal
                 FROM order_items
                 WHERE order_id = :order_id
                 ORDER BY id'
            );
            $itemsQuery->execute(['order_id' => $order['id']]);
            $orderItems = $itemsQuery->fetchAll();

            $paymentsQuery = $pdo->prepare(
                'SELECT payment_gateway, amount, payment_status, created_at
                 FROM payments
                 WHERE order_id = :order_id
                 ORDER BY created_at DESC, id DESC'
            );
            $paymentsQuery->execute(['order_id' => $order['id']]);
            $payments = $paymentsQuery->fetchAll();
        }
    } catch (PDOException $exception) {
        error_log('Admin order details query failed: ' . $exception->getMessage());
        http_response_code(500);
        $pageError = 'We could not load order details right now. Please try again later.';
    }
}

$logoutToken = isset($_SESSION['login_csrf_token']) && is_string($_SESSION['login_csrf_token'])
    ? $_SESSION['login_csrf_token']
    : '';
$adminName = $admin['name'] !== '' ? $admin['name'] : 'Administrator';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="MGA SweetSync admin order details.">
    <title>Order Details | MGA SweetSync Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .admin-detail-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .admin-detail-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .admin-detail-nav {
            min-height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .admin-detail-brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.24rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
        }

        .admin-detail-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .admin-detail-nav-links {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: clamp(12px, 2vw, 24px);
            list-style: none;
        }

        .admin-detail-nav-links a {
            color: var(--cocoa);
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.045em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .admin-detail-nav-links a:hover,
        .admin-detail-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .admin-detail-logout {
            display: inline-flex;
            min-height: 39px;
            align-items: center;
            justify-content: center;
            padding: 8px 17px;
            border: 1px solid rgba(142, 70, 88, 0.25);
            border-radius: 999px;
            background: transparent;
            color: var(--rose-dark);
            cursor: pointer;
            font: inherit;
            font-size: 0.73rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .admin-detail-main {
            padding-top: clamp(32px, 5vw, 58px);
            padding-bottom: 58px;
        }

        .admin-detail-heading {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 24px;
        }

        .admin-detail-eyebrow {
            margin-bottom: 6px;
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .admin-detail-heading h1 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 400;
            line-height: 1.1;
            overflow-wrap: anywhere;
        }

        .admin-detail-heading p:last-child {
            margin-top: 8px;
            color: var(--cocoa);
        }

        .admin-back-link {
            display: inline-flex;
            min-height: 42px;
            align-items: center;
            justify-content: center;
            padding: 9px 15px;
            border: 1px solid rgba(142, 70, 88, 0.24);
            border-radius: 999px;
            color: var(--rose-dark);
            font-size: 0.8rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
        }

        .admin-detail-message,
        .admin-detail-card {
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 18px;
            background: rgba(255, 254, 254, 0.95);
            box-shadow: var(--shadow);
        }

        .admin-detail-message {
            padding: 20px;
            color: var(--cocoa);
        }

        .admin-detail-error {
            border-color: #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .admin-detail-success {
            margin-bottom: 18px;
            border-color: #c8dfc7;
            background: #f2faf1;
            color: #315d34;
        }

        .admin-detail-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .admin-detail-card {
            min-width: 0;
            padding: clamp(19px, 3vw, 27px);
        }

        .admin-detail-card h2 {
            margin-bottom: 16px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.45rem;
            font-weight: 400;
        }

        .admin-detail-list {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 15px 20px;
        }

        .admin-detail-list div {
            min-width: 0;
        }

        .admin-detail-list .admin-detail-wide {
            grid-column: 1 / -1;
        }

        .admin-detail-list dt {
            margin-bottom: 4px;
            color: var(--rose-dark);
            font-size: 0.69rem;
            font-weight: 700;
            letter-spacing: 0.07em;
            text-transform: uppercase;
        }

        .admin-detail-list dd {
            color: var(--cocoa);
            font-size: 0.88rem;
            overflow-wrap: anywhere;
        }

        .admin-detail-status {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 999px;
            background: var(--pink);
            color: var(--rose-dark);
            font-size: 0.77rem;
            font-weight: 700;
        }

        .admin-detail-items,
        .admin-detail-payments {
            grid-column: 1 / -1;
        }

        .admin-detail-table-wrap {
            width: 100%;
            overflow-x: auto;
            overscroll-behavior-x: contain;
        }

        .admin-detail-table {
            width: 100%;
            min-width: 620px;
            border-collapse: collapse;
            text-align: left;
        }

        .admin-detail-table th {
            padding: 11px 12px;
            border-bottom: 1px solid var(--cream-deep);
            color: var(--rose-dark);
            font-size: 0.69rem;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .admin-detail-table td {
            padding: 13px 12px;
            border-bottom: 1px solid rgba(244, 233, 220, 0.8);
            color: var(--cocoa);
            font-size: 0.84rem;
            vertical-align: top;
        }

        .admin-detail-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .admin-detail-total {
            display: flex;
            justify-content: space-between;
            gap: 18px;
            padding-top: 13px;
            color: var(--cocoa);
            font-size: 0.88rem;
        }

        .admin-detail-total strong {
            color: var(--chocolate);
            text-align: right;
        }

        .admin-detail-grand-total {
            margin-top: 10px;
            padding-top: 15px;
            border-top: 1px solid var(--cream-deep);
            font-size: 1rem;
        }

        .admin-status-form {
            margin-top: 22px;
            padding-top: 19px;
            border-top: 1px solid var(--cream-deep);
        }

        .admin-status-form label {
            display: block;
            margin-bottom: 8px;
            color: var(--chocolate);
            font-size: 0.76rem;
            font-weight: 700;
        }

        .admin-status-form-controls {
            display: flex;
            align-items: stretch;
            gap: 10px;
        }

        .admin-status-form select {
            min-width: 0;
            min-height: 44px;
            flex: 1;
            padding: 9px 11px;
            border: 1px solid #ead9d7;
            border-radius: 9px;
            background: #fffdfb;
            color: var(--chocolate);
            font: inherit;
            font-size: 0.85rem;
        }

        .admin-status-form select:focus {
            border-color: var(--rose);
            outline: none;
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.12);
        }

        .admin-status-form button {
            min-height: 44px;
            padding: 9px 15px;
            border: 0;
            border-radius: 999px;
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
            font: inherit;
            font-size: 0.75rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .admin-status-form button:hover,
        .admin-status-form button:focus-visible {
            background: var(--rose-dark);
        }

        .admin-detail-empty {
            padding: 14px;
            border-radius: 11px;
            background: var(--cream);
            color: var(--cocoa);
            font-size: 0.86rem;
        }

        .admin-detail-footer {
            padding-top: 0;
            padding-bottom: 28px;
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 820px) {
            .admin-detail-nav {
                align-items: flex-start;
                flex-direction: column;
            }

            .admin-detail-nav-links {
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
            }

            .admin-detail-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 560px) {
            .admin-detail-main {
                padding-top: 28px;
            }

            .admin-detail-heading {
                align-items: flex-start;
                flex-direction: column;
            }

            .admin-detail-card {
                padding: 18px 15px;
            }

            .admin-detail-list {
                grid-template-columns: 1fr;
            }

            .admin-detail-list .admin-detail-wide {
                grid-column: auto;
            }

            .admin-status-form-controls {
                flex-direction: column;
            }
        }
    </style>
</head>
<body>
    <div class="admin-detail-page">
        <header class="admin-detail-header">
            <nav class="container admin-detail-nav" aria-label="Admin navigation">
                <a class="admin-detail-brand" href="dashboard.php" aria-label="MGA SweetSync admin dashboard">
                    <span class="admin-detail-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync Admin</span>
                </a>
                <ul class="admin-detail-nav-links">
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="orders.php">Manage Orders</a></li>
                    <li>
                        <?php if ($logoutToken !== ''): ?>
                            <form method="post" action="../logout.php">
                                <input type="hidden" name="csrf_token" value="<?php echo admin_order_details_escape($logoutToken); ?>">
                                <button class="admin-detail-logout" type="submit">Secure Logout</button>
                            </form>
                        <?php else: ?>
                            <span>Logout is unavailable; please sign in again.</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="container admin-detail-main">
            <?php if ($pageError !== ''): ?>
                <header class="admin-detail-heading">
                    <div>
                        <p class="admin-detail-eyebrow">Bakery administration</p>
                        <h1>Order Details</h1>
                    </div>
                    <a class="admin-back-link" href="orders.php">Back to Orders</a>
                </header>
                <?php if ($statusNotice && isset($statusNotice['message']) && is_string($statusNotice['message'])): ?>
                    <p class="admin-detail-message <?php echo isset($statusNotice['type']) && $statusNotice['type'] === 'success' ? 'admin-detail-success' : 'admin-detail-error'; ?>" role="<?php echo isset($statusNotice['type']) && $statusNotice['type'] === 'success' ? 'status' : 'alert'; ?>"><?php echo admin_order_details_escape($statusNotice['message']); ?></p>
                <?php endif; ?>
                <p class="admin-detail-message admin-detail-error" role="alert"><?php echo admin_order_details_escape($pageError); ?></p>
            <?php else: ?>
                <?php
                $createdAt = strtotime((string) $order['created_at']);
                $orderDate = $createdAt === false ? 'Date unavailable' : date('M j, Y g:i A', $createdAt);
                ?>
                <header class="admin-detail-heading">
                    <div>
                        <p class="admin-detail-eyebrow">Bakery administration</p>
                        <h1>Order <?php echo admin_order_details_escape($order['order_number']); ?></h1>
                        <p>Welcome, <?php echo admin_order_details_escape($adminName); ?>. Review this order’s recorded details.</p>
                    </div>
                    <a class="admin-back-link" href="orders.php">Back to Orders</a>
                </header>
                <?php if ($statusNotice && isset($statusNotice['message']) && is_string($statusNotice['message'])): ?>
                    <p class="admin-detail-message <?php echo isset($statusNotice['type']) && $statusNotice['type'] === 'success' ? 'admin-detail-success' : 'admin-detail-error'; ?>" role="<?php echo isset($statusNotice['type']) && $statusNotice['type'] === 'success' ? 'status' : 'alert'; ?>"><?php echo admin_order_details_escape($statusNotice['message']); ?></p>
                <?php endif; ?>

                <div class="admin-detail-grid">
                    <section class="admin-detail-card" aria-labelledby="order-summary-title">
                        <h2 id="order-summary-title">Order Summary</h2>
                        <dl class="admin-detail-list">
                            <div>
                                <dt>Order Number</dt>
                                <dd><?php echo admin_order_details_escape($order['order_number']); ?></dd>
                            </div>
                            <div>
                                <dt>Order Date</dt>
                                <dd><?php echo admin_order_details_escape($orderDate); ?></dd>
                            </div>
                            <div>
                                <dt>Order Status</dt>
                                <dd><span class="admin-detail-status"><?php echo admin_order_details_escape(ucwords(str_replace('_', ' ', (string) $order['order_status']))); ?></span></dd>
                            </div>
                            <div>
                                <dt>Payment Status</dt>
                                <dd><span class="admin-detail-status"><?php echo admin_order_details_escape(ucwords(str_replace('_', ' ', (string) $order['payment_status']))); ?></span></dd>
                            </div>
                        </dl>
                        <div class="admin-detail-total">
                            <span>Subtotal</span>
                            <strong>₹<?php echo admin_order_details_escape(admin_order_details_money($order['subtotal'])); ?></strong>
                        </div>
                        <div class="admin-detail-total">
                            <span>Delivery Charge</span>
                            <strong>₹<?php echo admin_order_details_escape(admin_order_details_money($order['delivery_charge'])); ?></strong>
                        </div>
                        <div class="admin-detail-total admin-detail-grand-total">
                            <span>Total Amount</span>
                            <strong>₹<?php echo admin_order_details_escape(admin_order_details_money($order['total_amount'])); ?></strong>
                        </div>
                        <?php if ($csrfToken !== ''): ?>
                            <form class="admin-status-form" method="post" action="update-order-status.php">
                                <input type="hidden" name="csrf_token" value="<?php echo admin_order_details_escape($csrfToken); ?>">
                                <input type="hidden" name="order_id" value="<?php echo admin_order_details_escape($order['id']); ?>">
                                <label for="order-status">Update Order Status</label>
                                <div class="admin-status-form-controls">
                                    <select id="order-status" name="order_status" required>
                                        <?php foreach (['pending', 'confirmed', 'preparing', 'out_for_delivery', 'delivered', 'cancelled'] as $status): ?>
                                            <option value="<?php echo admin_order_details_escape($status); ?>"<?php echo $order['order_status'] === $status ? ' selected' : ''; ?>>
                                                <?php echo admin_order_details_escape(ucwords(str_replace('_', ' ', $status))); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit">Save Status</button>
                                </div>
                            </form>
                        <?php else: ?>
                            <p class="admin-detail-empty">Status updates are unavailable because a secure form could not be prepared.</p>
                        <?php endif; ?>
                    </section>

                    <section class="admin-detail-card" aria-labelledby="customer-details-title">
                        <h2 id="customer-details-title">Customer &amp; Delivery</h2>
                        <dl class="admin-detail-list">
                            <div>
                                <dt>Customer Name</dt>
                                <dd><?php echo admin_order_details_escape($order['customer_name']); ?></dd>
                            </div>
                            <div>
                                <dt>Customer Email</dt>
                                <dd><?php echo admin_order_details_escape($order['customer_email'] !== '' ? $order['customer_email'] : 'Unavailable'); ?></dd>
                            </div>
                            <div>
                                <dt>Account Mobile</dt>
                                <dd><?php echo admin_order_details_escape($order['customer_phone'] !== '' ? $order['customer_phone'] : 'Not provided'); ?></dd>
                            </div>
                            <div>
                                <dt>Delivery Name</dt>
                                <dd><?php echo admin_order_details_escape($order['delivery_name']); ?></dd>
                            </div>
                            <div>
                                <dt>Delivery Phone</dt>
                                <dd><?php echo admin_order_details_escape($order['delivery_phone']); ?></dd>
                            </div>
                            <div class="admin-detail-wide">
                                <dt>Delivery Address</dt>
                                <dd>
                                    <?php echo admin_order_details_escape($order['delivery_address']); ?>,
                                    <?php echo admin_order_details_escape($order['delivery_city']); ?>,
                                    <?php echo admin_order_details_escape($order['delivery_state']); ?>
                                    <?php echo admin_order_details_escape($order['delivery_pincode']); ?>
                                </dd>
                            </div>
                        </dl>
                    </section>

                    <section class="admin-detail-card admin-detail-items" aria-labelledby="items-title">
                        <h2 id="items-title">Ordered Products</h2>
                        <?php if (!$orderItems): ?>
                            <p class="admin-detail-empty">No item details are available for this order.</p>
                        <?php else: ?>
                            <div class="admin-detail-table-wrap">
                                <table class="admin-detail-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Product</th>
                                            <th scope="col">Unit Price</th>
                                            <th scope="col">Quantity</th>
                                            <th scope="col">Subtotal</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($orderItems as $item): ?>
                                            <tr>
                                                <td><?php echo admin_order_details_escape($item['product_name']); ?></td>
                                                <td>₹<?php echo admin_order_details_escape(admin_order_details_money($item['price'])); ?></td>
                                                <td><?php echo (int) $item['quantity']; ?></td>
                                                <td>₹<?php echo admin_order_details_escape(admin_order_details_money($item['subtotal'])); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>

                    <section class="admin-detail-card admin-detail-payments" aria-labelledby="payments-title">
                        <h2 id="payments-title">Payment Records</h2>
                        <?php if (!$payments): ?>
                            <p class="admin-detail-empty">No payment records are available for this order.</p>
                        <?php else: ?>
                            <div class="admin-detail-table-wrap">
                                <table class="admin-detail-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Gateway</th>
                                            <th scope="col">Amount</th>
                                            <th scope="col">Payment Status</th>
                                            <th scope="col">Recorded On</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($payments as $payment): ?>
                                            <?php
                                            $paymentCreatedAt = strtotime((string) $payment['created_at']);
                                            $paymentDate = $paymentCreatedAt === false
                                                ? 'Date unavailable'
                                                : date('M j, Y g:i A', $paymentCreatedAt);
                                            ?>
                                            <tr>
                                                <td><?php echo admin_order_details_escape($payment['payment_gateway']); ?></td>
                                                <td>₹<?php echo admin_order_details_escape(admin_order_details_money($payment['amount'])); ?></td>
                                                <td><span class="admin-detail-status"><?php echo admin_order_details_escape(ucfirst((string) $payment['payment_status'])); ?></span></td>
                                                <td><?php echo admin_order_details_escape($paymentDate); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                </div>
            <?php endif; ?>
        </main>

        <footer class="container admin-detail-footer">
            <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
        </footer>
    </div>
</body>
</html>
