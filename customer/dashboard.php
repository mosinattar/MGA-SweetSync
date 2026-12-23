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

function dashboard_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$orderCount = null;
$recentOrders = [];
$ordersError = '';

try {
    require_once __DIR__ . '/../config/database.php';

    $orderCountQuery = $pdo->prepare(
        'SELECT COUNT(*) FROM orders WHERE user_id = :user_id'
    );
    $orderCountQuery->execute(['user_id' => $customer['user_id']]);
    $orderCount = (int) $orderCountQuery->fetchColumn();

    $recentOrdersQuery = $pdo->prepare(
        'SELECT order_number, total_amount, order_status, created_at
         FROM orders
         WHERE user_id = :user_id
         ORDER BY created_at DESC
         LIMIT 5'
    );
    $recentOrdersQuery->execute(['user_id' => $customer['user_id']]);
    $recentOrders = $recentOrdersQuery->fetchAll();
} catch (PDOException $exception) {
    error_log('Customer dashboard order query failed: ' . $exception->getMessage());
    $ordersError = 'We could not load your order information right now. Please try again later.';
}

$logoutToken = isset($_SESSION['login_csrf_token']) && is_string($_SESSION['login_csrf_token'])
    ? $_SESSION['login_csrf_token']
    : '';
$customerName = $customer['name'] !== '' ? $customer['name'] : 'SweetSync customer';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Your MGA SweetSync customer dashboard.">
    <title>My Dashboard | MGA SweetSync</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .dashboard-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .dashboard-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .dashboard-nav {
            min-height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .dashboard-brand {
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

        .dashboard-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .dashboard-nav-links {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 22px;
            list-style: none;
        }

        .dashboard-nav-links a {
            color: var(--cocoa);
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.055em;
            text-decoration: none;
            text-transform: uppercase;
            transition: color 180ms ease;
        }

        .dashboard-nav-links a:hover,
        .dashboard-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .dashboard-logout {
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
            transition: background 180ms ease, color 180ms ease;
        }

        .dashboard-logout:hover,
        .dashboard-logout:focus-visible {
            background: var(--rose-dark);
            color: var(--white);
        }

        .dashboard-main {
            padding-top: 52px;
            padding-bottom: 72px;
        }

        .dashboard-welcome {
            position: relative;
            overflow: hidden;
            display: flex;
            min-height: 245px;
            align-items: center;
            justify-content: space-between;
            gap: 30px;
            padding: clamp(30px, 5vw, 58px);
            border: 1px solid rgba(142, 70, 88, 0.08);
            border-radius: 26px;
            background:
                radial-gradient(circle at 85% 50%, rgba(255, 255, 255, 0.72), transparent 25%),
                linear-gradient(120deg, #fff5f2, var(--pink));
            box-shadow: 0 17px 42px rgba(106, 57, 68, 0.08);
        }

        .dashboard-welcome::after {
            position: absolute;
            top: -105px;
            right: 7%;
            width: 255px;
            height: 255px;
            border: 1px solid rgba(189, 109, 128, 0.18);
            border-radius: 50%;
            content: "";
            pointer-events: none;
        }

        .welcome-copy {
            position: relative;
            z-index: 1;
            max-width: 670px;
        }

        .dashboard-eyebrow {
            color: var(--rose-dark);
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.22em;
            text-transform: uppercase;
        }

        .welcome-copy h1 {
            margin: 8px 0 10px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2.35rem, 5vw, 4rem);
            font-weight: 400;
            letter-spacing: -0.035em;
            line-height: 1.05;
            overflow-wrap: anywhere;
        }

        .welcome-copy p:last-child {
            color: var(--cocoa);
            font-size: 0.98rem;
        }

        .welcome-flower {
            position: relative;
            z-index: 1;
            width: 112px;
            height: 112px;
            flex: 0 0 112px;
            display: grid;
            place-items: center;
            border: 1px solid rgba(142, 70, 88, 0.14);
            border-radius: 50%;
            background: rgba(255, 254, 254, 0.75);
            color: var(--rose);
            font-size: 3.2rem;
        }

        .dashboard-overview {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
            margin-top: 25px;
        }

        .overview-card,
        .dashboard-panel,
        .shortcut-card {
            border: 1px solid rgba(142, 70, 88, 0.09);
            border-radius: 19px;
            background: var(--white);
            box-shadow: 0 11px 30px rgba(106, 57, 68, 0.055);
        }

        .overview-card {
            min-height: 125px;
            padding: 22px 24px;
        }

        .overview-label {
            color: var(--cocoa);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.1em;
            text-transform: uppercase;
        }

        .overview-number {
            display: block;
            margin-top: 4px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 2rem;
            line-height: 1.2;
        }

        .dashboard-content-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.55fr) minmax(240px, 0.85fr);
            align-items: start;
            gap: 22px;
            margin-top: 25px;
        }

        .dashboard-panel {
            min-width: 0;
            padding: clamp(22px, 3vw, 32px);
        }

        .panel-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 18px;
            margin-bottom: 20px;
        }

        .panel-heading h2,
        .shortcuts-heading {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.75rem;
            font-weight: 400;
            line-height: 1.15;
        }

        .panel-heading p {
            margin-top: 5px;
            color: var(--cocoa);
            font-size: 0.85rem;
        }

        .future-link {
            display: inline-flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 2px;
            color: var(--rose-dark);
            font-size: 0.78rem;
            font-weight: 700;
            text-align: right;
            text-decoration: none;
            white-space: nowrap;
        }

        .future-link small,
        .shortcut-link small {
            color: var(--rose);
            font-size: 0.64rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }

        .orders-table-wrap {
            overflow-x: auto;
        }

        .orders-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .orders-table th {
            padding: 11px 10px;
            border-bottom: 1px solid var(--cream-deep);
            color: var(--cocoa);
            font-size: 0.68rem;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        .orders-table td {
            padding: 15px 10px;
            border-bottom: 1px solid rgba(244, 233, 220, 0.75);
            color: var(--chocolate);
            font-size: 0.83rem;
            white-space: nowrap;
        }

        .orders-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .order-status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 999px;
            background: #fae9ed;
            color: var(--rose-dark);
            font-size: 0.7rem;
            font-weight: 700;
        }

        .empty-orders,
        .orders-error {
            padding: 24px 18px;
            border-radius: 14px;
            background: #fff8f5;
            color: var(--cocoa);
            text-align: center;
        }

        .empty-orders strong {
            display: block;
            margin-bottom: 5px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.3rem;
            font-weight: 400;
        }

        .empty-orders a {
            display: inline-block;
            margin-top: 14px;
            color: var(--rose-dark);
            font-size: 0.82rem;
            font-weight: 700;
            text-decoration-thickness: 1px;
            text-underline-offset: 3px;
        }

        .orders-error {
            border: 1px solid #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .shortcuts-heading {
            margin-bottom: 15px;
        }

        .shortcuts-list {
            display: grid;
            gap: 11px;
        }

        .shortcut-link {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 15px 16px;
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 13px;
            color: var(--chocolate);
            font-size: 0.86rem;
            font-weight: 700;
            text-decoration: none;
            transition: border-color 180ms ease, background 180ms ease, transform 180ms ease;
        }

        .shortcut-link:hover,
        .shortcut-link:focus-visible {
            border-color: rgba(142, 70, 88, 0.28);
            background: #fff8f5;
            transform: translateY(-2px);
        }

        .shortcut-link span {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .shortcut-arrow {
            color: var(--rose);
            font-size: 1.1rem;
        }

        .dashboard-footer {
            padding: 0 0 28px;
            color: var(--cocoa);
            font-size: 0.76rem;
            text-align: center;
        }

        @media (max-width: 850px) {
            .dashboard-nav-links {
                gap: 14px;
            }

            .dashboard-content-grid {
                grid-template-columns: 1fr;
            }

            .shortcuts-list {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .dashboard-nav {
                align-items: flex-start;
                flex-direction: column;
                gap: 12px;
            }

            .dashboard-nav-links {
                width: 100%;
                flex-wrap: wrap;
                justify-content: space-between;
                gap: 10px;
            }

            .dashboard-nav-links a {
                font-size: 0.67rem;
            }

            .dashboard-main {
                padding-top: 26px;
                padding-bottom: 44px;
            }

            .dashboard-welcome {
                min-height: 0;
                align-items: flex-start;
                padding: 28px 22px;
            }

            .welcome-flower {
                width: 58px;
                height: 58px;
                flex-basis: 58px;
                font-size: 1.8rem;
            }

            .welcome-copy p:last-child {
                font-size: 0.88rem;
            }

            .dashboard-overview {
                grid-template-columns: 1fr;
                gap: 12px;
                margin-top: 15px;
            }

            .overview-card {
                min-height: 98px;
                padding: 17px 20px;
            }

            .dashboard-content-grid {
                gap: 15px;
                margin-top: 15px;
            }

            .panel-heading {
                flex-direction: column;
                gap: 9px;
            }

            .future-link {
                align-items: flex-start;
                text-align: left;
            }

            .shortcuts-list {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <div class="dashboard-page">
        <header class="dashboard-header">
            <nav class="container dashboard-nav" aria-label="Customer navigation">
                <a class="dashboard-brand" href="../index.php" aria-label="MGA SweetSync homepage">
                    <span class="dashboard-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync</span>
                </a>
                <ul class="dashboard-nav-links">
                    <li><a href="../index.php">Home</a></li>
                    <li><a href="../index.php#products">Products</a></li>
                    <li>
                        <?php if ($logoutToken !== ''): ?>
                            <form method="post" action="../logout.php">
                                <input type="hidden" name="csrf_token" value="<?php echo dashboard_escape($logoutToken); ?>">
                                <button class="dashboard-logout" type="submit">Secure Logout</button>
                            </form>
                        <?php else: ?>
                            <span class="orders-error">Logout is unavailable; please sign in again.</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="container dashboard-main">
            <section class="dashboard-welcome" aria-labelledby="dashboard-title">
                <div class="welcome-copy">
                    <p class="dashboard-eyebrow">Your SweetSync space</p>
                    <h1 id="dashboard-title">Welcome back, <?php echo dashboard_escape($customerName); ?>.</h1>
                    <p>Here’s a little overview of your bakery moments and account shortcuts.</p>
                </div>
                <div class="welcome-flower" aria-hidden="true">&#10047;</div>
            </section>

            <section class="dashboard-overview" aria-label="Account overview">
                <article class="overview-card">
                    <span class="overview-label">Total orders</span>
                    <strong class="overview-number"><?php echo $orderCount === null ? '&mdash;' : (int) $orderCount; ?></strong>
                </article>
                <article class="overview-card">
                    <span class="overview-label">Account type</span>
                    <strong class="overview-number">Customer</strong>
                </article>
                <article class="overview-card">
                    <span class="overview-label">Your bakery</span>
                    <strong class="overview-number">SweetSync</strong>
                </article>
            </section>

            <div class="dashboard-content-grid">
                <section class="dashboard-panel" aria-labelledby="recent-orders-title">
                    <div class="panel-heading">
                        <div>
                            <h2 id="recent-orders-title">Recent orders</h2>
                            <p>Your latest order activity will appear here.</p>
                        </div>
                        <a class="future-link" href="order-history.php">
                            <span>Order History</span>
                            <small>View all orders</small>
                        </a>
                    </div>

                    <?php if ($ordersError !== ''): ?>
                        <p class="orders-error" role="alert"><?php echo dashboard_escape($ordersError); ?></p>
                    <?php elseif ($orderCount === 0): ?>
                        <div class="empty-orders">
                            <strong>No orders yet</strong>
                            <span>Your first sweet order will show up here.</span>
                            <a href="../index.php#products">Browse our products</a>
                        </div>
                    <?php elseif ($recentOrders): ?>
                        <div class="orders-table-wrap">
                            <table class="orders-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Order</th>
                                        <th scope="col">Date</th>
                                        <th scope="col">Total</th>
                                        <th scope="col">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($recentOrders as $order): ?>
                                        <?php
                                        $createdAt = strtotime((string) $order['created_at']);
                                        $orderDate = $createdAt === false ? 'Date unavailable' : date('M j, Y', $createdAt);
                                        $orderStatus = ucwords(str_replace('_', ' ', (string) $order['order_status']));
                                        ?>
                                        <tr>
                                            <td><?php echo dashboard_escape($order['order_number']); ?></td>
                                            <td><?php echo dashboard_escape($orderDate); ?></td>
                                            <td><?php echo dashboard_escape('₹' . number_format((float) $order['total_amount'], 2)); ?></td>
                                            <td><span class="order-status"><?php echo dashboard_escape($orderStatus); ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <p class="orders-error">Your order count is available, but recent order details could not be loaded.</p>
                    <?php endif; ?>
                </section>

                <aside class="dashboard-panel" aria-labelledby="shortcuts-title">
                    <h2 class="shortcuts-heading" id="shortcuts-title">Quick links</h2>
                    <div class="shortcuts-list">
                        <a class="shortcut-link" href="products.php">
                            <span>Browse Products</span>
                            <span class="shortcut-arrow" aria-hidden="true">&rarr;</span>
                        </a>
                        <a class="shortcut-link" href="order-history.php">
                            <span>Order History</span>
                            <span class="shortcut-arrow" aria-hidden="true">&rarr;</span>
                        </a>
                        <a class="shortcut-link" href="profile.php">
                            <span>My Profile</span>
                            <span class="shortcut-arrow" aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </aside>
            </div>
        </main>

        <footer class="container dashboard-footer">
            <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
        </footer>
    </div>
</body>
</html>
