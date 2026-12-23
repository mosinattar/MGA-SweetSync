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

function admin_orders_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$orderStatuses = [
    'pending',
    'confirmed',
    'preparing',
    'out_for_delivery',
    'delivered',
    'cancelled',
];
$paymentStatuses = [
    'pending',
    'paid',
    'failed',
    'refunded',
    'cancelled',
];
$search = isset($_GET['search']) && is_string($_GET['search'])
    ? trim($_GET['search'])
    : '';
$selectedOrderStatus = isset($_GET['order_status']) && is_string($_GET['order_status'])
    ? $_GET['order_status']
    : '';
$selectedPaymentStatus = isset($_GET['payment_status']) && is_string($_GET['payment_status'])
    ? $_GET['payment_status']
    : '';
$filterError = '';
$orders = [];
$ordersError = '';

if (strlen($search) > 100) {
    $filterError = 'Search text must be 100 characters or fewer.';
} elseif (
    $selectedOrderStatus !== ''
    && !in_array($selectedOrderStatus, $orderStatuses, true)
) {
    $filterError = 'Choose a valid order status.';
} elseif (
    $selectedPaymentStatus !== ''
    && !in_array($selectedPaymentStatus, $paymentStatuses, true)
) {
    $filterError = 'Choose a valid payment status.';
}

if ($filterError !== '') {
    http_response_code(400);
} else {
    try {
        require_once __DIR__ . '/../config/database.php';

        $conditions = [];
        $parameters = [];

        if ($search !== '') {
            $conditions[] = '(o.order_number LIKE :order_number_search OR u.name LIKE :customer_name_search)';
            $searchPattern = '%' . $search . '%';
            $parameters['order_number_search'] = $searchPattern;
            $parameters['customer_name_search'] = $searchPattern;
        }

        if ($selectedOrderStatus !== '') {
            $conditions[] = 'o.order_status = :order_status';
            $parameters['order_status'] = $selectedOrderStatus;
        }

        if ($selectedPaymentStatus !== '') {
            $conditions[] = 'o.payment_status = :payment_status';
            $parameters['payment_status'] = $selectedPaymentStatus;
        }

        $whereClause = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $ordersQuery = $pdo->prepare(
            "SELECT o.id,
                    o.order_number,
                    COALESCE(NULLIF(u.name, ''), 'Unknown customer') AS customer_name,
                    COALESCE(u.email, '') AS customer_email,
                    o.created_at,
                    o.total_amount,
                    o.order_status,
                    o.payment_status
             FROM orders AS o
             LEFT JOIN users AS u ON u.id = o.user_id
             {$whereClause}
             ORDER BY o.created_at DESC, o.id DESC"
        );
        $ordersQuery->execute($parameters);
        $orders = $ordersQuery->fetchAll();
    } catch (PDOException $exception) {
        error_log('Admin order listing query failed: ' . $exception->getMessage());
        $ordersError = 'We could not load orders right now. Please try again later.';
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
    <meta name="description" content="View and filter MGA SweetSync customer orders.">
    <title>Manage Orders | MGA SweetSync Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .admin-orders-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .admin-orders-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .admin-orders-nav {
            min-height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .admin-orders-brand {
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

        .admin-orders-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .admin-orders-nav-links {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: clamp(12px, 2vw, 24px);
            list-style: none;
        }

        .admin-orders-nav-links a {
            color: var(--cocoa);
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.045em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .admin-orders-nav-links a:hover,
        .admin-orders-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .admin-orders-logout {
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

        .admin-orders-main {
            padding-top: clamp(34px, 6vw, 66px);
            padding-bottom: 56px;
        }

        .admin-orders-heading {
            margin-bottom: 24px;
        }

        .admin-orders-eyebrow {
            margin-bottom: 6px;
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .admin-orders-heading h1 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 400;
            line-height: 1.1;
        }

        .admin-orders-heading p:last-child {
            margin-top: 9px;
            color: var(--cocoa);
        }

        .admin-orders-card {
            min-width: 0;
            padding: clamp(18px, 3vw, 28px);
            border: 1px solid rgba(142, 70, 88, 0.09);
            border-radius: 18px;
            background: rgba(255, 254, 254, 0.94);
            box-shadow: var(--shadow);
        }

        .admin-order-filters {
            display: grid;
            grid-template-columns: minmax(190px, 1.6fr) repeat(2, minmax(160px, 1fr)) auto auto;
            align-items: end;
            gap: 12px;
            margin-bottom: 22px;
        }

        .admin-filter-field label {
            display: block;
            margin-bottom: 6px;
            color: var(--chocolate);
            font-size: 0.75rem;
            font-weight: 700;
        }

        .admin-filter-field input,
        .admin-filter-field select {
            width: 100%;
            min-height: 44px;
            padding: 9px 11px;
            border: 1px solid #ead9d7;
            border-radius: 9px;
            background: #fffdfb;
            color: var(--chocolate);
            font: inherit;
            font-size: 0.85rem;
        }

        .admin-filter-field input:focus,
        .admin-filter-field select:focus {
            border-color: var(--rose);
            outline: none;
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.12);
        }

        .admin-filter-button,
        .admin-clear-button {
            min-height: 44px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 9px 15px;
            border: 0;
            border-radius: 999px;
            font: inherit;
            font-size: 0.76rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
        }

        .admin-filter-button {
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
        }

        .admin-filter-button:hover,
        .admin-filter-button:focus-visible {
            background: var(--rose-dark);
        }

        .admin-clear-button {
            border: 1px solid rgba(142, 70, 88, 0.24);
            background: transparent;
            color: var(--rose-dark);
        }

        .admin-orders-table-wrap {
            width: 100%;
            overflow-x: auto;
            overscroll-behavior-x: contain;
        }

        .admin-orders-table {
            width: 100%;
            min-width: 1000px;
            border-collapse: collapse;
            text-align: left;
        }

        .admin-orders-table th {
            padding: 11px 12px;
            border-bottom: 1px solid var(--cream-deep);
            color: var(--rose-dark);
            font-size: 0.68rem;
            letter-spacing: 0.055em;
            text-transform: uppercase;
        }

        .admin-orders-table td {
            padding: 14px 12px;
            border-bottom: 1px solid rgba(244, 233, 220, 0.8);
            color: var(--cocoa);
            font-size: 0.82rem;
            vertical-align: middle;
        }

        .admin-orders-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .admin-order-number {
            color: var(--chocolate);
            font-weight: 700;
            overflow-wrap: anywhere;
        }

        .admin-order-status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 999px;
            background: var(--pink);
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .admin-view-disabled {
            color: var(--cocoa);
            font-size: 0.76rem;
            white-space: nowrap;
        }

        .admin-orders-message {
            padding: 17px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 12px;
            background: var(--cream);
            color: var(--cocoa);
        }

        .admin-orders-error {
            margin-bottom: 18px;
            border-color: #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .admin-orders-footer {
            padding-top: 0;
            padding-bottom: 28px;
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 980px) {
            .admin-order-filters {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 680px) {
            .admin-orders-nav {
                align-items: flex-start;
                flex-direction: column;
            }

            .admin-orders-nav-links {
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
            }

            .admin-orders-main {
                padding-top: 30px;
            }

            .admin-order-filters {
                grid-template-columns: 1fr;
            }

            .admin-filter-button,
            .admin-clear-button {
                width: 100%;
            }
        }
    </style>
</head>
<body>
    <div class="admin-orders-page">
        <header class="admin-orders-header">
            <nav class="container admin-orders-nav" aria-label="Admin navigation">
                <a class="admin-orders-brand" href="dashboard.php" aria-label="MGA SweetSync admin dashboard">
                    <span class="admin-orders-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync Admin</span>
                </a>
                <ul class="admin-orders-nav-links">
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="orders.php" aria-current="page">Manage Orders</a></li>
                    <li>
                        <?php if ($logoutToken !== ''): ?>
                            <form method="post" action="../logout.php">
                                <input type="hidden" name="csrf_token" value="<?php echo admin_orders_escape($logoutToken); ?>">
                                <button class="admin-orders-logout" type="submit">Secure Logout</button>
                            </form>
                        <?php else: ?>
                            <span class="admin-orders-message">Logout is unavailable; please sign in again.</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="container admin-orders-main">
            <header class="admin-orders-heading">
                <p class="admin-orders-eyebrow">Bakery administration</p>
                <h1>Manage Orders</h1>
                <p>Welcome, <?php echo admin_orders_escape($adminName); ?>. Review and filter customer orders.</p>
            </header>

            <section class="admin-orders-card" aria-label="Customer orders">
                <form class="admin-order-filters" method="get" action="orders.php">
                    <div class="admin-filter-field">
                        <label for="search">Order number or customer name</label>
                        <input id="search" name="search" type="search" maxlength="100" value="<?php echo admin_orders_escape($search); ?>" placeholder="Search orders">
                    </div>
                    <div class="admin-filter-field">
                        <label for="order-status">Order status</label>
                        <select id="order-status" name="order_status">
                            <option value="">All order statuses</option>
                            <?php foreach ($orderStatuses as $status): ?>
                                <option value="<?php echo admin_orders_escape($status); ?>"<?php echo $selectedOrderStatus === $status ? ' selected' : ''; ?>>
                                    <?php echo admin_orders_escape(ucwords(str_replace('_', ' ', $status))); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="admin-filter-field">
                        <label for="payment-status">Payment status</label>
                        <select id="payment-status" name="payment_status">
                            <option value="">All payment statuses</option>
                            <?php foreach ($paymentStatuses as $status): ?>
                                <option value="<?php echo admin_orders_escape($status); ?>"<?php echo $selectedPaymentStatus === $status ? ' selected' : ''; ?>>
                                    <?php echo admin_orders_escape(ucfirst($status)); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button class="admin-filter-button" type="submit">Apply Filters</button>
                    <a class="admin-clear-button" href="orders.php">Clear Filters</a>
                </form>

                <?php if ($filterError !== ''): ?>
                    <p class="admin-orders-message admin-orders-error" role="alert"><?php echo admin_orders_escape($filterError); ?></p>
                <?php elseif ($ordersError !== ''): ?>
                    <p class="admin-orders-message admin-orders-error" role="alert"><?php echo admin_orders_escape($ordersError); ?></p>
                <?php elseif (!$orders): ?>
                    <p class="admin-orders-message" role="status">No orders match your filters.</p>
                <?php else: ?>
                    <div class="admin-orders-table-wrap">
                        <table class="admin-orders-table">
                            <thead>
                                <tr>
                                    <th scope="col">Order Number</th>
                                    <th scope="col">Customer Name</th>
                                    <th scope="col">Customer Email</th>
                                    <th scope="col">Order Date</th>
                                    <th scope="col">Total Amount</th>
                                    <th scope="col">Order Status</th>
                                    <th scope="col">Payment Status</th>
                                    <th scope="col">Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($orders as $order): ?>
                                    <?php
                                    $createdAt = strtotime((string) $order['created_at']);
                                    $orderDate = $createdAt === false ? 'Date unavailable' : date('M j, Y g:i A', $createdAt);
                                    $orderStatus = ucwords(str_replace('_', ' ', (string) $order['order_status']));
                                    $paymentStatus = ucwords(str_replace('_', ' ', (string) $order['payment_status']));
                                    $totalAmount = '₹' . number_format((float) $order['total_amount'], 2, '.', ',');
                                    ?>
                                    <tr>
                                        <th scope="row" class="admin-order-number"><?php echo admin_orders_escape($order['order_number']); ?></th>
                                        <td><?php echo admin_orders_escape($order['customer_name']); ?></td>
                                        <td><?php echo admin_orders_escape($order['customer_email']); ?></td>
                                        <td><?php echo admin_orders_escape($orderDate); ?></td>
                                        <td><?php echo admin_orders_escape($totalAmount); ?></td>
                                        <td><span class="admin-order-status"><?php echo admin_orders_escape($orderStatus); ?></span></td>
                                        <td><span class="admin-order-status"><?php echo admin_orders_escape($paymentStatus); ?></span></td>
                                        <td><a class="admin-view-disabled" href="order-details.php?id=<?php echo rawurlencode((string) $order['id']); ?>">View Details</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </main>

        <footer class="container admin-orders-footer">
            <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
        </footer>
    </div>
</body>
</html>
