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

function admin_dashboard_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$totalOrders = null;
$pendingOrders = null;
$totalCustomers = null;
$recentOrders = [];
$dashboardError = '';

try {
    require_once __DIR__ . '/../config/database.php';

    $totalOrdersQuery = $pdo->prepare('SELECT COUNT(*) FROM orders');
    $totalOrdersQuery->execute();
    $totalOrders = (int) $totalOrdersQuery->fetchColumn();

    $pendingOrdersQuery = $pdo->prepare(
        'SELECT COUNT(*)
         FROM orders
         WHERE order_status = :status'
    );
    $pendingOrdersQuery->execute(['status' => 'pending']);
    $pendingOrders = (int) $pendingOrdersQuery->fetchColumn();

    $totalCustomersQuery = $pdo->prepare(
        'SELECT COUNT(*)
         FROM users
         WHERE role = :role'
    );
    $totalCustomersQuery->execute(['role' => 'customer']);
    $totalCustomers = (int) $totalCustomersQuery->fetchColumn();

    $recentOrdersQuery = $pdo->prepare(
        "SELECT o.order_number,
                COALESCE(NULLIF(u.name, ''), 'Unknown customer') AS customer_name,
                o.created_at,
                o.total_amount,
                o.order_status,
                o.payment_status
         FROM orders AS o
         LEFT JOIN users AS u ON u.id = o.user_id
         ORDER BY o.created_at DESC, o.id DESC
         LIMIT 5"
    );
    $recentOrdersQuery->execute();
    $recentOrders = $recentOrdersQuery->fetchAll();
} catch (PDOException $exception) {
    error_log('Admin dashboard database query failed: ' . $exception->getMessage());
    $totalOrders = null;
    $pendingOrders = null;
    $totalCustomers = null;
    $recentOrders = [];
    $dashboardError = 'We could not load dashboard information right now. Please try again later.';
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
    <meta name="description" content="MGA SweetSync administration dashboard.">
    <title>Admin Dashboard | MGA SweetSync</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .admin-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .admin-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .admin-nav {
            min-height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .admin-brand {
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

        .admin-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .admin-nav-links {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: clamp(12px, 2vw, 24px);
            list-style: none;
        }

        .admin-nav-links a,
        .admin-nav-disabled {
            color: var(--cocoa);
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.045em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .admin-nav-links a:hover,
        .admin-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .admin-nav-disabled small {
            display: block;
            color: var(--rose-dark);
            font-size: 0.62rem;
            letter-spacing: 0.04em;
        }

        .admin-logout {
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

        .admin-main {
            padding-top: clamp(34px, 6vw, 66px);
            padding-bottom: 54px;
        }

        .admin-welcome {
            margin-bottom: 28px;
        }

        .admin-eyebrow {
            margin-bottom: 6px;
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .admin-welcome h1 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 400;
            line-height: 1.1;
        }

        .admin-welcome p:last-child {
            margin-top: 9px;
            color: var(--cocoa);
        }

        .admin-stats {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 25px;
        }

        .admin-stat,
        .admin-panel,
        .admin-coming-soon {
            min-width: 0;
            border: 1px solid rgba(142, 70, 88, 0.09);
            border-radius: 18px;
            background: rgba(255, 254, 254, 0.94);
            box-shadow: var(--shadow);
        }

        .admin-stat {
            padding: 22px 24px;
        }

        .admin-stat-label {
            display: block;
            margin-bottom: 8px;
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.09em;
            text-transform: uppercase;
        }

        .admin-stat-value {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 4vw, 2.7rem);
            line-height: 1;
        }

        .admin-panel {
            padding: clamp(20px, 3vw, 30px);
        }

        .admin-panel-heading {
            margin-bottom: 19px;
        }

        .admin-panel-heading h2 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.65rem;
            font-weight: 400;
        }

        .admin-panel-heading p {
            margin-top: 4px;
            color: var(--cocoa);
            font-size: 0.87rem;
        }

        .admin-table-wrap {
            width: 100%;
            overflow-x: auto;
            overscroll-behavior-x: contain;
        }

        .admin-orders-table {
            width: 100%;
            min-width: 850px;
            border-collapse: collapse;
            text-align: left;
        }

        .admin-orders-table th {
            padding: 11px 12px;
            border-bottom: 1px solid var(--cream-deep);
            color: var(--rose-dark);
            font-size: 0.69rem;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .admin-orders-table td {
            padding: 14px 12px;
            border-bottom: 1px solid rgba(244, 233, 220, 0.8);
            color: var(--cocoa);
            font-size: 0.84rem;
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

        .admin-status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 999px;
            background: var(--pink);
            color: var(--rose-dark);
            font-size: 0.74rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .admin-message {
            padding: 17px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 12px;
            background: var(--cream);
            color: var(--cocoa);
        }

        .admin-error {
            margin-bottom: 20px;
            border-color: #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .admin-coming-soon {
            margin-top: 20px;
            padding: 17px 20px;
            color: var(--cocoa);
            font-size: 0.88rem;
        }

        .admin-coming-soon strong {
            color: var(--chocolate);
        }

        .admin-footer {
            padding-top: 0;
            padding-bottom: 28px;
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 850px) {
            .admin-nav {
                align-items: flex-start;
                flex-direction: column;
            }

            .admin-nav-links {
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
            }

            .admin-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 560px) {
            .admin-main {
                padding-top: 30px;
            }

            .admin-stats {
                grid-template-columns: 1fr;
                gap: 12px;
            }

            .admin-stat {
                padding: 19px 21px;
            }

            .admin-panel {
                padding: 18px 14px;
            }
        }
    </style>
</head>
<body>
    <div class="admin-page">
        <header class="admin-header">
            <nav class="container admin-nav" aria-label="Admin navigation">
                <a class="admin-brand" href="dashboard.php" aria-label="MGA SweetSync admin dashboard">
                    <span class="admin-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync Admin</span>
                </a>
                <ul class="admin-nav-links">
                    <li><a href="dashboard.php" aria-current="page">Dashboard</a></li>
                    <li><a href="#manage-orders" aria-disabled="true">Manage Orders <small>Coming Soon</small></a></li>
                    <li>
                        <?php if ($logoutToken !== ''): ?>
                            <form method="post" action="../logout.php">
                                <input type="hidden" name="csrf_token" value="<?php echo admin_dashboard_escape($logoutToken); ?>">
                                <button class="admin-logout" type="submit">Secure Logout</button>
                            </form>
                        <?php else: ?>
                            <span class="admin-message">Logout is unavailable; please sign in again.</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="container admin-main">
            <section class="admin-welcome" aria-labelledby="admin-title">
                <p class="admin-eyebrow">Bakery administration</p>
                <h1 id="admin-title">Welcome, <?php echo admin_dashboard_escape($adminName); ?>.</h1>
                <p>Here is the latest overview of MGA SweetSync orders and customers.</p>
            </section>

            <?php if ($dashboardError !== ''): ?>
                <p class="admin-message admin-error" role="alert"><?php echo admin_dashboard_escape($dashboardError); ?></p>
            <?php endif; ?>

            <section class="admin-stats" aria-label="Business statistics">
                <article class="admin-stat">
                    <span class="admin-stat-label">Total Orders</span>
                    <strong class="admin-stat-value"><?php echo $totalOrders === null ? '&mdash;' : (int) $totalOrders; ?></strong>
                </article>
                <article class="admin-stat">
                    <span class="admin-stat-label">Pending Orders</span>
                    <strong class="admin-stat-value"><?php echo $pendingOrders === null ? '&mdash;' : (int) $pendingOrders; ?></strong>
                </article>
                <article class="admin-stat">
                    <span class="admin-stat-label">Total Customers</span>
                    <strong class="admin-stat-value"><?php echo $totalCustomers === null ? '&mdash;' : (int) $totalCustomers; ?></strong>
                </article>
            </section>

            <section class="admin-panel" aria-labelledby="recent-orders-title">
                <div class="admin-panel-heading">
                    <h2 id="recent-orders-title">Recent Orders</h2>
                    <p>The five most recently placed orders.</p>
                </div>

                <?php if ($dashboardError !== ''): ?>
                    <p class="admin-message" role="status">Recent order information is unavailable.</p>
                <?php elseif (!$recentOrders): ?>
                    <p class="admin-message">There are no orders to display yet.</p>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-orders-table">
                            <thead>
                                <tr>
                                    <th scope="col">Order Number</th>
                                    <th scope="col">Customer Name</th>
                                    <th scope="col">Order Date</th>
                                    <th scope="col">Total Amount</th>
                                    <th scope="col">Order Status</th>
                                    <th scope="col">Payment Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentOrders as $order): ?>
                                    <?php
                                    $createdAt = strtotime((string) $order['created_at']);
                                    $orderDate = $createdAt === false ? 'Date unavailable' : date('M j, Y g:i A', $createdAt);
                                    $orderStatus = ucwords(str_replace('_', ' ', (string) $order['order_status']));
                                    $paymentStatus = ucwords(str_replace('_', ' ', (string) $order['payment_status']));
                                    $totalAmount = '₹' . number_format((float) $order['total_amount'], 2, '.', ',');
                                    ?>
                                    <tr>
                                        <th scope="row" class="admin-order-number"><?php echo admin_dashboard_escape($order['order_number']); ?></th>
                                        <td><?php echo admin_dashboard_escape($order['customer_name']); ?></td>
                                        <td><?php echo admin_dashboard_escape($orderDate); ?></td>
                                        <td><?php echo admin_dashboard_escape($totalAmount); ?></td>
                                        <td><span class="admin-status"><?php echo admin_dashboard_escape($orderStatus); ?></span></td>
                                        <td><span class="admin-status"><?php echo admin_dashboard_escape($paymentStatus); ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <section class="admin-coming-soon" id="manage-orders" aria-label="Order management status">
                <strong>Manage Orders:</strong> Order management tools are coming soon.
            </section>
        </main>

        <footer class="container admin-footer">
            <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
        </footer>
    </div>
</body>
</html>
