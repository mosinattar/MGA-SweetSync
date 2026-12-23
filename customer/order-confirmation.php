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

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('This request method is not supported.');
}

function customer_order_confirmation_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function customer_order_confirmation_money($amount)
{
    $value = is_scalar($amount) ? (string) $amount : '0.00';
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

$orderId = null;
$pageError = '';
$order = null;
$orderItems = [];

if (
    !isset($_GET['id'])
    || !is_string($_GET['id'])
    || strlen($_GET['id']) > 20
    || !preg_match('/\A[0-9]+\z/', $_GET['id'])
) {
    http_response_code(404);
    $pageError = 'We could not find that order confirmation.';
} else {
    $normalizedId = ltrim($_GET['id'], '0');
    if (
        $normalizedId === ''
        || (strlen($normalizedId) === 20 && strcmp($normalizedId, '18446744073709551615') > 0)
    ) {
        http_response_code(404);
        $pageError = 'We could not find that order confirmation.';
    } else {
        $orderId = $normalizedId;
    }
}

if ($orderId !== null) {
    try {
        require_once __DIR__ . '/../config/database.php';

        $orderQuery = $pdo->prepare(
            'SELECT id, order_number, subtotal, delivery_charge, total_amount,
                    delivery_name, delivery_phone, delivery_address,
                    delivery_city, delivery_state, delivery_pincode,
                    order_status, payment_status, created_at
             FROM orders
             WHERE id = :order_id
               AND user_id = :user_id
             LIMIT 1'
        );
        $orderQuery->execute([
            'order_id' => $orderId,
            'user_id' => $customer['user_id'],
        ]);
        $order = $orderQuery->fetch();

        if ($order) {
            $itemsQuery = $pdo->prepare(
                'SELECT product_name, price, quantity, subtotal
                 FROM order_items
                 WHERE order_id = :order_id
                 ORDER BY id'
            );
            $itemsQuery->execute(['order_id' => $order['id']]);
            $orderItems = $itemsQuery->fetchAll();
        } else {
            http_response_code(404);
            $pageError = 'We could not find that order confirmation.';
        }
    } catch (PDOException $exception) {
        error_log('Customer order confirmation query failed: ' . $exception->getMessage());
        http_response_code(500);
        $pageError = 'We could not load your order confirmation right now. Please try again later.';
    }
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
    <meta name="description" content="Your MGA SweetSync order confirmation and receipt.">
    <title>Order Confirmation | MGA SweetSync</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .confirmation-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 9%, rgba(247, 220, 226, 0.58), transparent 25%),
                var(--cream);
        }

        .confirmation-page .container {
            width: min(940px, calc(100% - 48px));
        }

        .confirmation-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .confirmation-navigation {
            min-height: 78px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .confirmation-brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.25rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
        }

        .confirmation-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .confirmation-nav-links {
            display: flex;
            align-items: center;
            gap: clamp(14px, 2vw, 25px);
            list-style: none;
        }

        .confirmation-nav-links a {
            color: var(--cocoa);
            font-size: 0.73rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .confirmation-nav-links a:hover,
        .confirmation-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .confirmation-logout {
            min-height: 38px;
            padding: 8px 14px;
            border: 1px solid rgba(142, 70, 88, 0.28);
            border-radius: 999px;
            background: transparent;
            color: var(--rose-dark);
            cursor: pointer;
            font: inherit;
            font-size: 0.68rem;
            font-weight: 700;
            text-transform: uppercase;
        }

        .confirmation-main {
            padding-top: 46px;
            padding-bottom: 70px;
        }

        .confirmation-card,
        .confirmation-error {
            padding: clamp(23px, 5vw, 44px);
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 21px;
            background: rgba(255, 254, 254, 0.94);
            box-shadow: 0 15px 38px rgba(106, 57, 68, 0.07);
        }

        .confirmation-intro {
            margin-bottom: 25px;
            text-align: center;
        }

        .confirmation-mark {
            width: 54px;
            height: 54px;
            display: grid;
            place-items: center;
            margin: 0 auto 13px;
            border-radius: 50%;
            background: #f2faf1;
            color: #47764a;
            font-size: 1.6rem;
        }

        .confirmation-eyebrow {
            color: var(--rose-dark);
            font-size: 0.69rem;
            font-weight: 700;
            letter-spacing: 0.2em;
            text-transform: uppercase;
        }

        .confirmation-intro h1,
        .confirmation-error h1 {
            margin: 7px 0 8px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 400;
            line-height: 1.12;
        }

        .confirmation-intro p:last-child,
        .confirmation-error p {
            color: var(--cocoa);
            font-size: 0.9rem;
        }

        .order-number {
            display: inline-block;
            margin-top: 12px;
            padding: 8px 13px;
            border: 1px solid rgba(142, 70, 88, 0.17);
            border-radius: 999px;
            background: #fff8f5;
            color: var(--rose-dark);
            font-size: 0.8rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            overflow-wrap: anywhere;
        }

        .order-state {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 23px;
        }

        .order-state-card {
            padding: 13px 15px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 12px;
            background: #fff8f5;
        }

        .order-state-card span,
        .order-section-label {
            display: block;
            color: var(--rose-dark);
            font-size: 0.65rem;
            font-weight: 700;
            letter-spacing: 0.12em;
            text-transform: uppercase;
        }

        .order-state-card strong {
            display: block;
            margin-top: 3px;
            color: var(--chocolate);
            font-size: 0.9rem;
            text-transform: capitalize;
        }

        .order-section {
            margin-top: 22px;
        }

        .order-section h2 {
            margin-bottom: 11px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.45rem;
            font-weight: 400;
        }

        .order-lines {
            display: grid;
            gap: 10px;
        }

        .order-line {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: start;
            gap: 14px;
            padding-bottom: 10px;
            border-bottom: 1px solid rgba(142, 70, 88, 0.1);
        }

        .order-line h3 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.03rem;
            font-weight: 400;
            overflow-wrap: anywhere;
        }

        .order-line p,
        .order-line-total {
            color: var(--cocoa);
            font-size: 0.78rem;
        }

        .order-line-total {
            color: var(--chocolate);
            font-weight: 700;
            white-space: nowrap;
        }

        .order-address {
            padding: 14px 16px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 12px;
            background: #fff8f5;
            color: var(--cocoa);
            font-size: 0.85rem;
            overflow-wrap: anywhere;
        }

        .order-totals {
            display: grid;
            gap: 8px;
            margin-top: 17px;
            padding-top: 15px;
            border-top: 1px solid rgba(142, 70, 88, 0.16);
        }

        .order-total-row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            color: var(--cocoa);
            font-size: 0.85rem;
        }

        .order-total-row.grand {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.28rem;
            font-weight: 700;
        }

        .confirmation-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 11px;
            margin-top: 27px;
        }

        .confirmation-link {
            display: inline-flex;
            min-height: 43px;
            align-items: center;
            justify-content: center;
            padding: 10px 17px;
            border: 1px solid rgba(142, 70, 88, 0.24);
            border-radius: 999px;
            color: var(--rose-dark);
            font-size: 0.75rem;
            font-weight: 700;
            text-decoration: none;
        }

        .confirmation-link.primary {
            border-color: var(--chocolate);
            background: var(--chocolate);
            color: var(--white);
        }

        .confirmation-link:hover,
        .confirmation-link:focus-visible {
            border-color: var(--rose-dark);
            background: var(--rose-dark);
            color: var(--white);
        }

        .confirmation-error {
            text-align: center;
        }

        .confirmation-footer {
            padding: 21px 0;
            border-top: 1px solid rgba(142, 70, 88, 0.12);
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 700px) {
            .confirmation-navigation {
                flex-wrap: wrap;
                gap: 13px;
            }

            .confirmation-navigation nav {
                order: 3;
                width: 100%;
            }

            .confirmation-nav-links {
                flex-wrap: wrap;
                gap: 9px 16px;
            }
        }

        @media (max-width: 520px) {
            .confirmation-page .container {
                width: min(940px, calc(100% - 32px));
            }

            .confirmation-brand {
                gap: 7px;
                font-size: 1.08rem;
            }

            .confirmation-main {
                padding-top: 30px;
                padding-bottom: 48px;
            }

            .confirmation-card,
            .confirmation-error {
                padding: 21px 17px;
            }

            .order-state {
                grid-template-columns: minmax(0, 1fr);
            }

            .confirmation-actions {
                flex-direction: column;
            }

            .confirmation-link {
                width: 100%;
            }
        }
    </style>
</head>
<body>
    <div class="confirmation-page">
        <header class="confirmation-header">
            <div class="container confirmation-navigation">
                <a class="confirmation-brand" href="../index.php" aria-label="MGA SweetSync homepage">
                    <span class="confirmation-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync</span>
                </a>
                <nav aria-label="Customer navigation">
                    <ul class="confirmation-nav-links">
                        <li><a href="dashboard.php">Dashboard</a></li>
                        <li><a href="products.php">Products</a></li>
                    </ul>
                </nav>
                <?php if ($logoutToken !== ''): ?>
                    <form method="post" action="../logout.php">
                        <input type="hidden" name="csrf_token" value="<?php echo customer_order_confirmation_escape($logoutToken); ?>">
                        <button class="confirmation-logout" type="submit">Secure Logout</button>
                    </form>
                <?php endif; ?>
            </div>
        </header>

        <main class="container confirmation-main">
            <?php if (!$order): ?>
                <section class="confirmation-error" role="status">
                    <h1>Order confirmation unavailable</h1>
                    <p><?php echo customer_order_confirmation_escape($pageError); ?></p>
                    <div class="confirmation-actions">
                        <a class="confirmation-link primary" href="dashboard.php">Return to Dashboard</a>
                        <a class="confirmation-link" href="products.php">Browse Products</a>
                    </div>
                </section>
            <?php else: ?>
                <article class="confirmation-card">
                    <header class="confirmation-intro">
                        <span class="confirmation-mark" aria-hidden="true">&#10003;</span>
                        <p class="confirmation-eyebrow">Thank you for choosing us</p>
                        <h1>Your order is placed</h1>
                        <p>Your order is recorded as pending. Payment is not collected in this step.</p>
                        <p class="order-number">Order number: <?php echo customer_order_confirmation_escape($order['order_number']); ?></p>
                    </header>

                    <section class="order-state" aria-label="Order and payment status">
                        <div class="order-state-card">
                            <span>Order status</span>
                            <strong><?php echo customer_order_confirmation_escape(str_replace('_', ' ', $order['order_status'])); ?></strong>
                        </div>
                        <div class="order-state-card">
                            <span>Payment status</span>
                            <strong><?php echo customer_order_confirmation_escape($order['payment_status']); ?></strong>
                        </div>
                    </section>

                    <section class="order-section" aria-labelledby="ordered-items-title">
                        <h2 id="ordered-items-title">Purchased treats</h2>
                        <div class="order-lines">
                            <?php foreach ($orderItems as $item): ?>
                                <article class="order-line">
                                    <div>
                                        <h3><?php echo customer_order_confirmation_escape($item['product_name']); ?></h3>
                                        <p><?php echo (int) $item['quantity']; ?> &times; &#8377;<?php echo customer_order_confirmation_money($item['price']); ?></p>
                                    </div>
                                    <p class="order-line-total">&#8377;<?php echo customer_order_confirmation_money($item['subtotal']); ?></p>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <section class="order-section" aria-labelledby="delivery-address-title">
                        <h2 id="delivery-address-title">Delivery address</h2>
                        <address class="order-address">
                            <strong><?php echo customer_order_confirmation_escape($order['delivery_name']); ?></strong><br>
                            <?php echo customer_order_confirmation_escape($order['delivery_phone']); ?><br>
                            <?php echo customer_order_confirmation_escape($order['delivery_address']); ?><br>
                            <?php echo customer_order_confirmation_escape($order['delivery_city']); ?>,
                            <?php echo customer_order_confirmation_escape($order['delivery_state']); ?>
                            <?php echo customer_order_confirmation_escape($order['delivery_pincode']); ?>
                        </address>
                    </section>

                    <div class="order-totals" aria-label="Order totals">
                        <p class="order-total-row">
                            <span>Subtotal</span>
                            <span>&#8377;<?php echo customer_order_confirmation_money($order['subtotal']); ?></span>
                        </p>
                        <p class="order-total-row">
                            <span>Delivery charge</span>
                            <span>&#8377;<?php echo customer_order_confirmation_money($order['delivery_charge']); ?></span>
                        </p>
                        <p class="order-total-row grand">
                            <span>Total</span>
                            <span>&#8377;<?php echo customer_order_confirmation_money($order['total_amount']); ?></span>
                        </p>
                    </div>

                    <div class="confirmation-actions">
                        <a class="confirmation-link primary" href="dashboard.php">Go to Dashboard</a>
                        <a class="confirmation-link" href="products.php">Continue Shopping</a>
                    </div>
                </article>
            <?php endif; ?>
        </main>

        <footer class="confirmation-footer">
            <div class="container">
                <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
            </div>
        </footer>
    </div>
</body>
</html>
