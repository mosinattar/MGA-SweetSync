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

function admin_customers_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$customers = [];
$pageError = '';

try {
    require_once __DIR__ . '/../config/database.php';

    $customersQuery = $pdo->prepare(
        'SELECT id, name, email, phone, created_at
         FROM users
         WHERE role = :role
         ORDER BY created_at DESC, id DESC'
    );
    $customersQuery->execute(['role' => 'customer']);
    $customers = $customersQuery->fetchAll();
} catch (PDOException $exception) {
    error_log('Admin customer listing query failed: ' . $exception->getMessage());
    $pageError = 'We could not load customer information right now. Please try again later.';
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
    <meta name="description" content="View MGA SweetSync customer accounts.">
    <title>Customers | MGA SweetSync Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .admin-customers-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .admin-customers-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .admin-customers-nav {
            min-height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .admin-customers-brand {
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

        .admin-customers-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .admin-customers-nav-links {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: clamp(12px, 2vw, 24px);
            list-style: none;
        }

        .admin-customers-nav-links a {
            color: var(--cocoa);
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.045em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .admin-customers-nav-links a:hover,
        .admin-customers-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .admin-customers-logout {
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

        .admin-customers-main {
            padding-top: clamp(34px, 6vw, 66px);
            padding-bottom: 56px;
        }

        .admin-customers-heading {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 18px;
            margin-bottom: 24px;
        }

        .admin-customers-eyebrow {
            margin-bottom: 6px;
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .admin-customers-heading h1 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 400;
            line-height: 1.1;
        }

        .admin-customers-heading p:last-child {
            margin-top: 8px;
            color: var(--cocoa);
        }

        .admin-customers-back {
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

        .admin-customers-card {
            min-width: 0;
            padding: clamp(18px, 3vw, 28px);
            border: 1px solid rgba(142, 70, 88, 0.09);
            border-radius: 18px;
            background: rgba(255, 254, 254, 0.94);
            box-shadow: var(--shadow);
        }

        .admin-customers-search {
            display: flex;
            align-items: end;
            gap: 12px;
            margin-bottom: 22px;
        }

        .admin-customers-search-field {
            min-width: 0;
            flex: 1;
        }

        .admin-customers-search label {
            display: block;
            margin-bottom: 6px;
            color: var(--chocolate);
            font-size: 0.75rem;
            font-weight: 700;
        }

        .admin-customers-search input {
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

        .admin-customers-search input:focus {
            border-color: var(--rose);
            outline: none;
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.12);
        }

        .admin-customers-search button,
        .admin-customers-clear {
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

        .admin-customers-search button {
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
        }

        .admin-customers-search button:hover,
        .admin-customers-search button:focus-visible {
            background: var(--rose-dark);
        }

        .admin-customers-search .admin-customers-clear {
            border: 1px solid rgba(142, 70, 88, 0.24);
            background: transparent;
            color: var(--rose-dark);
            cursor: pointer;
        }

        .admin-customers-clear {
            border: 1px solid rgba(142, 70, 88, 0.24);
            background: transparent;
            color: var(--rose-dark);
        }

        .admin-customers-table-wrap {
            width: 100%;
            overflow-x: auto;
            overscroll-behavior-x: contain;
        }

        .admin-customers-table {
            width: 100%;
            min-width: 780px;
            border-collapse: collapse;
            text-align: left;
        }

        .admin-customers-table th {
            padding: 11px 12px;
            border-bottom: 1px solid var(--cream-deep);
            color: var(--rose-dark);
            font-size: 0.69rem;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .admin-customers-table td {
            padding: 14px 12px;
            border-bottom: 1px solid rgba(244, 233, 220, 0.8);
            color: var(--cocoa);
            font-size: 0.84rem;
            vertical-align: middle;
        }

        .admin-customers-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .admin-customers-name {
            color: var(--chocolate);
            font-weight: 700;
        }

        .admin-customers-message {
            padding: 17px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 12px;
            background: var(--cream);
            color: var(--cocoa);
        }

        .admin-customers-error {
            margin-bottom: 18px;
            border-color: #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .admin-customers-footer {
            padding-top: 0;
            padding-bottom: 28px;
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 760px) {
            .admin-customers-nav {
                align-items: flex-start;
                flex-direction: column;
            }

            .admin-customers-nav-links {
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
            }

            .admin-customers-heading {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        @media (max-width: 560px) {
            .admin-customers-main {
                padding-top: 30px;
            }

            .admin-customers-card {
                padding: 17px 14px;
            }

            .admin-customers-search {
                align-items: stretch;
                flex-direction: column;
            }

            .admin-customers-search button,
            .admin-customers-clear {
                width: 100%;
            }
        }
    </style>
</head>
<body>
    <div class="admin-customers-page">
        <header class="admin-customers-header">
            <nav class="container admin-customers-nav" aria-label="Admin navigation">
                <a class="admin-customers-brand" href="dashboard.php" aria-label="MGA SweetSync admin dashboard">
                    <span class="admin-customers-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync Admin</span>
                </a>
                <ul class="admin-customers-nav-links">
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="orders.php">Manage Orders</a></li>
                    <li><a href="customers.php" aria-current="page">Customers</a></li>
                    <li>
                        <?php if ($logoutToken !== ''): ?>
                            <form method="post" action="../logout.php">
                                <input type="hidden" name="csrf_token" value="<?php echo admin_customers_escape($logoutToken); ?>">
                                <button class="admin-customers-logout" type="submit">Secure Logout</button>
                            </form>
                        <?php else: ?>
                            <span class="admin-customers-message">Logout is unavailable; please sign in again.</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="container admin-customers-main">
            <header class="admin-customers-heading">
                <div>
                    <p class="admin-customers-eyebrow">Bakery administration</p>
                    <h1>Customers</h1>
                    <p>Welcome, <?php echo admin_customers_escape($adminName); ?>. Search customer accounts.</p>
                </div>
                <a class="admin-customers-back" href="dashboard.php">Back to Dashboard</a>
            </header>

            <section class="admin-customers-card" aria-label="Customer accounts">
                <div class="admin-customers-search" role="search">
                    <div class="admin-customers-search-field">
                        <label for="search">Search by name, email, or mobile number</label>
                        <input id="search" name="search" type="search" maxlength="100" placeholder="Search customers" autocomplete="off">
                    </div>
                    <button class="admin-customers-clear" id="clear-search" type="button">Clear</button>
                </div>

                <?php if ($pageError !== ''): ?>
                    <p class="admin-customers-message admin-customers-error" role="alert"><?php echo admin_customers_escape($pageError); ?></p>
                <?php else: ?>
                    <div class="admin-customers-table-wrap">
                        <table class="admin-customers-table">
                            <thead>
                                <tr>
                                    <th scope="col">Customer ID</th>
                                    <th scope="col">Name</th>
                                    <th scope="col">Email</th>
                                    <th scope="col">Mobile Number</th>
                                    <th scope="col">Registration Date</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($customers as $customer): ?>
                                    <?php
                                    $createdAt = strtotime((string) $customer['created_at']);
                                    $registrationDate = $createdAt === false
                                        ? 'Date unavailable'
                                        : date('M j, Y', $createdAt);
                                    ?>
                                    <tr>
                                        <td><?php echo (int) $customer['id']; ?></td>
                                        <td class="admin-customers-name"><?php echo admin_customers_escape($customer['name']); ?></td>
                                        <td><?php echo admin_customers_escape($customer['email']); ?></td>
                                        <td><?php echo admin_customers_escape($customer['phone'] !== null && $customer['phone'] !== '' ? $customer['phone'] : 'Not provided'); ?></td>
                                        <td><?php echo admin_customers_escape($registrationDate); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="admin-customers-message" id="no-matching-customers" role="status" aria-live="polite"<?php echo $customers ? ' hidden' : ''; ?>>No matching customers found.</p>
                <?php endif; ?>
            </section>
        </main>

        <footer class="container admin-customers-footer">
            <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
        </footer>
    </div>
    <?php if ($pageError === ''): ?>
        <script>
            (function () {
                var searchInput = document.getElementById('search');
                var clearButton = document.getElementById('clear-search');
                var table = document.querySelector('.admin-customers-table');
                var noResults = document.getElementById('no-matching-customers');

                function filterCustomers() {
                    var query = searchInput.value.trim().toLocaleLowerCase();
                    var rows = table.querySelectorAll('tbody tr');
                    var visibleCount = 0;

                    Array.prototype.forEach.call(rows, function (row) {
                        var searchableText = [
                            row.cells[1].textContent,
                            row.cells[2].textContent,
                            row.cells[3].textContent
                        ].join(' ').toLocaleLowerCase();
                        var matches = searchableText.indexOf(query) !== -1;

                        row.hidden = !matches;
                        if (matches) {
                            visibleCount += 1;
                        }
                    });

                    noResults.hidden = visibleCount !== 0;
                }

                searchInput.addEventListener('input', filterCustomers);
                clearButton.addEventListener('click', function () {
                    searchInput.value = '';
                    filterCustomers();
                    searchInput.focus();
                });
            }());
        </script>
    <?php endif; ?>
</body>
</html>
