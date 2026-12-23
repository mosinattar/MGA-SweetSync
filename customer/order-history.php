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

$customer = current_user();
if ($customer === null) {
    http_response_code(403);
    exit('You do not have permission to access this page.');
}

function customer_order_history_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$orders = [];
$ordersError = '';

try {
    require_once __DIR__ . '/../config/database.php';

    $ordersQuery = $pdo->prepare(
        'SELECT id, order_number, created_at, total_amount, order_status, payment_status
         FROM orders
         WHERE user_id = :user_id
         ORDER BY created_at DESC, id DESC'
    );
    $ordersQuery->execute(['user_id' => $customer['user_id']]);
    $orders = $ordersQuery->fetchAll();
} catch (PDOException $exception) {
    error_log('Customer order history query failed: ' . $exception->getMessage());
    $ordersError = 'We could not load your order history right now. Please try again later.';
}

$logoutToken = isset($_SESSION['login_csrf_token']) && is_string($_SESSION['login_csrf_token'])
    ? $_SESSION['login_csrf_token']
    : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Review your MGA SweetSync orders.">
    <title>Order History | MGA SweetSync</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .history-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .history-header {
            background: rgba(255, 250, 244, 0.94);
            border-bottom: 1px solid rgba(142, 70, 88, 0.1);
        }

        .history-nav {
            min-height: 78px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
        }

        .history-brand {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.3rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
        }

        .history-links {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: clamp(12px, 2vw, 26px);
            list-style: none;
        }

        .history-links a {
            color: var(--cocoa);
            font-size: 0.86rem;
            font-weight: 700;
            text-decoration: none;
        }

        .history-links a:hover,
        .history-links a:focus-visible {
            color: var(--rose-dark);
        }

        .history-logout {
            padding: 10px 15px;
            border: 0;
            border-radius: 999px;
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
            font: inherit;
            font-size: 0.78rem;
            font-weight: 700;
        }

        .history-main {
            padding-top: clamp(34px, 6vw, 66px);
            padding-bottom: 64px;
        }

        .history-heading {
            margin-bottom: 25px;
        }

        .history-eyebrow {
            margin-bottom: 6px;
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .history-heading h1 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 400;
            line-height: 1.1;
        }

        .history-heading p {
            margin-top: 9px;
            color: var(--cocoa);
        }

        .history-card {
            min-width: 0;
            padding: clamp(18px, 3vw, 30px);
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 20px;
            background: rgba(255, 254, 254, 0.94);
            box-shadow: var(--shadow);
        }

        .history-table-wrap {
            width: 100%;
            overflow-x: auto;
            overscroll-behavior-x: contain;
        }

        .history-table {
            width: 100%;
            min-width: 780px;
            border-collapse: collapse;
            text-align: left;
        }

        .history-table th {
            padding: 12px 13px;
            border-bottom: 1px solid var(--cream-deep);
            color: var(--rose-dark);
            font-size: 0.72rem;
            letter-spacing: 0.07em;
            text-transform: uppercase;
        }

        .history-table td {
            padding: 16px 13px;
            border-bottom: 1px solid rgba(244, 233, 220, 0.8);
            color: var(--cocoa);
            font-size: 0.88rem;
            vertical-align: middle;
        }

        .history-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .history-order-number {
            color: var(--chocolate);
            font-weight: 700;
            overflow-wrap: anywhere;
        }

        .history-status {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 999px;
            background: var(--pink);
            color: var(--rose-dark);
            font-size: 0.78rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .history-view-link {
            color: var(--rose-dark);
            font-weight: 700;
            text-underline-offset: 3px;
            white-space: nowrap;
        }

        .history-message {
            padding: 20px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 14px;
            background: var(--cream);
            color: var(--cocoa);
        }

        .history-empty strong {
            display: block;
            margin-bottom: 4px;
            color: var(--chocolate);
        }

        .history-empty a {
            display: inline-block;
            margin-top: 12px;
            color: var(--rose-dark);
            font-weight: 700;
            text-underline-offset: 3px;
        }

        @media (max-width: 680px) {
            .history-nav {
                align-items: flex-start;
                flex-direction: column;
                padding-top: 16px;
                padding-bottom: 16px;
            }

            .history-links {
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
                gap: 12px 18px;
            }

            .history-main {
                padding-top: 32px;
            }
        }
    </style>
</head>
<body>
    <div class="history-page">
        <header class="history-header">
            <nav class="container history-nav" aria-label="Customer navigation">
                <a class="history-brand" href="../index.php">MGA SweetSync</a>
                <ul class="history-links">
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="products.php">Products</a></li>
                    <li><a href="order-history.php" aria-current="page">Order History</a></li>
                    <li>
                        <?php if ($logoutToken !== ''): ?>
                            <form method="post" action="../logout.php">
                                <input type="hidden" name="csrf_token" value="<?php echo customer_order_history_escape($logoutToken); ?>">
                                <button class="history-logout" type="submit">Secure Logout</button>
                            </form>
                        <?php else: ?>
                            <span>Logout is unavailable; please sign in again.</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="container history-main">
            <header class="history-heading">
                <p class="history-eyebrow">Your SweetSync account</p>
                <h1>Order History</h1>
                <p>Review your past bakery orders and their current status.</p>
            </header>

            <section class="history-card" aria-label="Previous orders">
                <?php if ($ordersError !== ''): ?>
                    <p class="history-message" role="alert"><?php echo customer_order_history_escape($ordersError); ?></p>
                <?php elseif (!$orders): ?>
                    <div class="history-message history-empty">
                        <strong>No orders yet</strong>
                        <span>Your previous orders will appear here after you place one.</span>
                        <a href="products.php">Browse products</a>
                    </div>
                <?php else: ?>
                    <div class="history-table-wrap">
                        <table class="history-table">
                            <thead>
                                <tr>
                                    <th scope="col">Order Number</th>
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
                                    $orderDate = $createdAt === false ? 'Date unavailable' : date('M j, Y', $createdAt);
                                    $orderStatus = ucwords(str_replace('_', ' ', (string) $order['order_status']));
                                    $paymentStatus = ucwords(str_replace('_', ' ', (string) $order['payment_status']));
                                    $totalAmount = '₹' . number_format((float) $order['total_amount'], 2, '.', ',');
                                    ?>
                                    <tr>
                                        <th scope="row" class="history-order-number"><?php echo customer_order_history_escape($order['order_number']); ?></th>
                                        <td><?php echo customer_order_history_escape($orderDate); ?></td>
                                        <td><?php echo customer_order_history_escape($totalAmount); ?></td>
                                        <td><span class="history-status"><?php echo customer_order_history_escape($orderStatus); ?></span></td>
                                        <td><span class="history-status"><?php echo customer_order_history_escape($paymentStatus); ?></span></td>
                                        <td><a class="history-view-link" href="order-confirmation.php?id=<?php echo rawurlencode((string) $order['id']); ?>">View Order</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </main>
    </div>
</body>
</html>
