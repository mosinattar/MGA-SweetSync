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

function admin_products_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_products_text_length($value)
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    $length = preg_match_all('/./us', $value, $matches);
    return $length === false ? strlen($value) : $length;
}

function admin_products_normalize_category_id($value)
{
    if (!is_string($value) || strlen($value) > 10 || !preg_match('/\A[0-9]+\z/', $value)) {
        return null;
    }

    $normalized = ltrim($value, '0');
    if (
        $normalized === ''
        || (strlen($normalized) === 10 && strcmp($normalized, '4294967295') > 0)
    ) {
        return null;
    }

    return $normalized;
}

function admin_products_image_src($imagePath)
{
    if (!is_string($imagePath) || trim($imagePath) === '') {
        return '';
    }

    $relativePath = str_replace('\\', '/', trim($imagePath));
    if (
        preg_match('/[\x00-\x1F\x7F]/', $relativePath)
        || $relativePath[0] === '/'
        || preg_match('/^[a-z][a-z0-9+.-]*:/i', $relativePath)
    ) {
        return '';
    }

    $pathSegments = explode('/', $relativePath);
    foreach ($pathSegments as $pathSegment) {
        if ($pathSegment === '' || $pathSegment === '.' || $pathSegment === '..') {
            return '';
        }
    }

    $projectRoot = realpath(__DIR__ . '/..');
    if ($projectRoot === false) {
        return '';
    }

    $resolvedPath = realpath(
        $projectRoot . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $relativePath)
    );
    $allowedRoot = rtrim($projectRoot, '\\/') . DIRECTORY_SEPARATOR;

    if (
        $resolvedPath === false
        || !is_file($resolvedPath)
        || stripos($resolvedPath, $allowedRoot) !== 0
    ) {
        return '';
    }

    return '../' . implode('/', array_map('rawurlencode', $pathSegments));
}

$search = '';
$categoryId = null;
$statusFilter = '';
$filterError = '';

if (isset($_GET['q'])) {
    if (!is_string($_GET['q'])) {
        $filterError = 'Enter a valid product name search.';
    } else {
        $search = trim($_GET['q']);
        if (admin_products_text_length($search) > 150 || preg_match('//u', $search) !== 1) {
            $filterError = 'Product name searches must be 150 characters or fewer.';
            $search = '';
        }
    }
}

if (isset($_GET['category_id']) && $_GET['category_id'] !== '') {
    $categoryId = admin_products_normalize_category_id($_GET['category_id']);
    if ($categoryId === null) {
        $filterError = 'Choose a valid product category.';
    }
}

if (isset($_GET['status']) && $_GET['status'] !== '') {
    if (!is_string($_GET['status']) || !in_array($_GET['status'], ['active', 'inactive'], true)) {
        $filterError = 'Choose a valid product status.';
    } else {
        $statusFilter = $_GET['status'];
    }
}

$categories = [];
$products = [];
$pageError = '';

try {
    require_once __DIR__ . '/../config/database.php';

    $categoriesQuery = $pdo->prepare(
        'SELECT id, name
         FROM categories
         ORDER BY name, id'
    );
    $categoriesQuery->execute();
    $categories = $categoriesQuery->fetchAll();

    if ($categoryId !== null) {
        $categoryExists = false;
        foreach ($categories as $category) {
            if ((string) $category['id'] === $categoryId) {
                $categoryExists = true;
                break;
            }
        }
        if (!$categoryExists) {
            $filterError = 'Choose a valid product category.';
        }
    }

    if ($filterError === '') {
        $conditions = [];
        $parameters = [];

        if ($search !== '') {
            $conditions[] = 'p.name LIKE :product_name';
            $parameters['product_name'] = '%' . $search . '%';
        }

        if ($categoryId !== null) {
            $conditions[] = 'p.category_id = :category_id';
            $parameters['category_id'] = $categoryId;
        }

        if ($statusFilter !== '') {
            $conditions[] = 'p.is_active = :is_active';
            $parameters['is_active'] = $statusFilter === 'active' ? 1 : 0;
        }

        $whereClause = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $productsQuery = $pdo->prepare(
            'SELECT p.id, p.name, p.price, p.image, p.is_active, p.created_at,
                    c.name AS category_name
             FROM products AS p
             INNER JOIN categories AS c ON c.id = p.category_id
             ' . $whereClause . '
             ORDER BY p.created_at DESC, p.id DESC'
        );
        $productsQuery->execute($parameters);
        $products = $productsQuery->fetchAll();
    }
} catch (PDOException $exception) {
    error_log('Admin product listing query failed: ' . $exception->getMessage());
    $categories = [];
    $products = [];
    $pageError = 'We could not load products right now. Please try again later.';
}

$logoutToken = isset($_SESSION['login_csrf_token']) && is_string($_SESSION['login_csrf_token'])
    ? $_SESSION['login_csrf_token']
    : '';
$adminName = $admin['name'] !== '' ? $admin['name'] : 'Administrator';
$hasFilters = $search !== '' || $categoryId !== null || $statusFilter !== '';
$notice = isset($_SESSION['admin_products_notice']) && is_array($_SESSION['admin_products_notice'])
    ? $_SESSION['admin_products_notice']
    : null;
unset($_SESSION['admin_products_notice']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Manage the MGA SweetSync product catalog.">
    <title>Products | MGA SweetSync Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .admin-products-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .admin-products-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .admin-products-container {
            width: min(1240px, calc(100% - 48px));
            margin: 0 auto;
        }

        .admin-products-nav {
            min-height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .admin-products-brand {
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

        .admin-products-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .admin-products-nav-links {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: clamp(12px, 2vw, 24px);
            list-style: none;
        }

        .admin-products-nav-links a {
            color: var(--cocoa);
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.045em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .admin-products-nav-links a:hover,
        .admin-products-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .admin-products-logout {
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

        .admin-products-main {
            padding-top: clamp(32px, 5vw, 58px);
            padding-bottom: 56px;
        }

        .admin-products-heading {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 18px;
            margin-bottom: 24px;
        }

        .admin-products-eyebrow {
            margin-bottom: 6px;
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .admin-products-heading h1 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 400;
            line-height: 1.1;
        }

        .admin-products-heading p:last-child {
            margin-top: 8px;
            color: var(--cocoa);
        }

        .admin-products-add-button {
            min-height: 42px;
            display: inline-flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 10px 16px;
            border: 0;
            border-radius: 999px;
            background: var(--chocolate);
            color: var(--white);
            font: inherit;
            font-size: 0.76rem;
            font-weight: 700;
            white-space: nowrap;
            text-align: center;
            text-decoration: none;
            transition: background 0.2s ease;
        }

        .admin-products-add-button:hover,
        .admin-products-add-button:focus-visible {
            background: var(--rose-dark);
        }

        .admin-products-add-button span {
            display: block;
            margin-top: 2px;
            font-size: 0.58rem;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .admin-products-add-button:disabled,
        .admin-products-edit-button:disabled {
            cursor: not-allowed;
        }

        .admin-products-card {
            min-width: 0;
            padding: clamp(18px, 3vw, 28px);
            border: 1px solid rgba(142, 70, 88, 0.09);
            border-radius: 18px;
            background: rgba(255, 254, 254, 0.94);
            box-shadow: var(--shadow);
        }

        .admin-products-card h2 {
            margin-bottom: 16px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.55rem;
            font-weight: 400;
        }

        .admin-products-filters {
            display: grid;
            grid-template-columns: repeat(3, minmax(150px, 1fr)) auto;
            align-items: end;
            gap: 12px;
            margin-bottom: 20px;
        }

        .admin-products-filter-field {
            min-width: 0;
        }

        .admin-products-filter-field label {
            display: block;
            margin-bottom: 6px;
            color: var(--chocolate);
            font-size: 0.75rem;
            font-weight: 700;
        }

        .admin-products-filter-field input,
        .admin-products-filter-field select {
            width: 100%;
            min-height: 42px;
            padding: 9px 11px;
            border: 1px solid #ead9d7;
            border-radius: 9px;
            background: #fffdfb;
            color: var(--chocolate);
            font: inherit;
            font-size: 0.84rem;
        }

        .admin-products-filter-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
        }

        .admin-products-filter-submit {
            min-height: 42px;
            padding: 9px 15px;
            border: 0;
            border-radius: 999px;
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
            font: inherit;
            font-size: 0.74rem;
            font-weight: 700;
        }

        .admin-products-clear {
            color: var(--rose-dark);
            font-size: 0.76rem;
            font-weight: 700;
            text-decoration: none;
        }

        .admin-products-message {
            margin-bottom: 18px;
            padding: 14px 16px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 12px;
            background: var(--cream);
            color: var(--cocoa);
            font-size: 0.87rem;
            overflow-wrap: anywhere;
        }

        .admin-products-error {
            border-color: #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .admin-products-success {
            border-color: #c8dfc7;
            background: #f2faf1;
            color: #315d34;
        }

        .admin-products-table-wrap {
            width: 100%;
            overflow-x: auto;
            overscroll-behavior-x: contain;
        }

        .admin-products-table {
            width: 100%;
            min-width: 960px;
            border-collapse: collapse;
            text-align: left;
        }

        .admin-products-table th {
            padding: 11px 12px;
            border-bottom: 1px solid var(--cream-deep);
            color: var(--rose-dark);
            font-size: 0.68rem;
            letter-spacing: 0.055em;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .admin-products-table td {
            padding: 13px 12px;
            border-bottom: 1px solid rgba(244, 233, 220, 0.8);
            color: var(--cocoa);
            font-size: 0.82rem;
            vertical-align: middle;
        }

        .admin-products-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .admin-product-image {
            width: 68px;
            height: 62px;
            display: block;
            border-radius: 10px;
            background: var(--cream);
            object-fit: cover;
        }

        .admin-product-image-fallback {
            width: 68px;
            height: 62px;
            display: grid;
            place-items: center;
            border: 1px solid var(--cream-deep);
            border-radius: 10px;
            background: var(--pink);
            color: var(--rose-dark);
            font-size: 0.65rem;
            font-weight: 700;
            text-align: center;
        }

        .admin-product-image-fallback[hidden] {
            display: none;
        }

        .admin-product-name {
            min-width: 160px;
            color: var(--chocolate);
            font-weight: 700;
            overflow-wrap: anywhere;
        }

        .admin-product-price {
            white-space: nowrap;
        }

        .admin-product-status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 999px;
            background: var(--pink);
            color: var(--rose-dark);
            font-size: 0.73rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .admin-product-status-inactive {
            background: var(--cream-deep);
            color: var(--cocoa);
        }

        .admin-product-actions {
            min-width: 145px;
        }

        .admin-products-edit-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 36px;
            padding: 7px 12px;
            border: 1px solid var(--cream-deep);
            border-radius: 999px;
            background: var(--cream);
            color: var(--cocoa);
            cursor: pointer;
            font: inherit;
            font-size: 0.72rem;
            font-weight: 700;
            text-decoration: none;
        }

        .admin-products-edit-button:hover,
        .admin-products-edit-button:focus-visible {
            border-color: var(--rose);
            color: var(--rose-dark);
        }

        .admin-products-footer {
            padding-top: 0;
            padding-bottom: 28px;
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 900px) {
            .admin-products-nav {
                align-items: flex-start;
                flex-direction: column;
            }

            .admin-products-nav-links {
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
            }

            .admin-products-filters {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .admin-products-container {
                width: min(100% - 28px, 1240px);
            }

            .admin-products-heading {
                align-items: flex-start;
                flex-direction: column;
            }

            .admin-products-filters {
                grid-template-columns: minmax(0, 1fr);
            }

            .admin-products-filter-actions {
                padding-top: 2px;
            }
        }
    </style>
</head>
<body>
    <div class="admin-products-page">
        <header class="admin-products-header">
            <nav class="admin-products-container admin-products-nav" aria-label="Admin navigation">
                <a class="admin-products-brand" href="dashboard.php" aria-label="MGA SweetSync admin dashboard">
                    <span class="admin-products-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync Admin</span>
                </a>
                <ul class="admin-products-nav-links">
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="orders.php">Manage Orders</a></li>
                    <li><a href="customers.php">Customers</a></li>
                    <li><a href="categories.php">Categories</a></li>
                    <li><a href="products.php" aria-current="page">Products</a></li>
                    <li>
                        <?php if ($logoutToken !== ''): ?>
                            <form method="post" action="../logout.php">
                                <input type="hidden" name="csrf_token" value="<?php echo admin_products_escape($logoutToken); ?>">
                                <button class="admin-products-logout" type="submit">Secure Logout</button>
                            </form>
                        <?php else: ?>
                            <span class="admin-products-message">Logout is unavailable; please sign in again.</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="admin-products-container admin-products-main">
            <header class="admin-products-heading">
                <div>
                    <p class="admin-products-eyebrow">Bakery administration</p>
                    <h1>Product Management</h1>
                    <p>Welcome, <?php echo admin_products_escape($adminName); ?>. Review your product catalog.</p>
                </div>
                <a class="admin-products-add-button" href="add-product.php">Add New Product</a>
            </header>

            <?php if ($notice && isset($notice['message']) && is_string($notice['message'])): ?>
                <p class="admin-products-message <?php echo isset($notice['type']) && $notice['type'] === 'success' ? 'admin-products-success' : 'admin-products-error'; ?>" role="<?php echo isset($notice['type']) && $notice['type'] === 'success' ? 'status' : 'alert'; ?>"><?php echo admin_products_escape($notice['message']); ?></p>
            <?php endif; ?>

            <?php if ($pageError !== ''): ?>
                <p class="admin-products-message admin-products-error" role="alert"><?php echo admin_products_escape($pageError); ?></p>
            <?php else: ?>
                <section class="admin-products-card" aria-labelledby="products-list-title">
                    <h2 id="products-list-title">Products</h2>
                    <form class="admin-products-filters" method="get" action="products.php" role="search">
                        <div class="admin-products-filter-field">
                            <label for="product-search">Search by product name</label>
                            <input
                                id="product-search"
                                name="q"
                                type="search"
                                maxlength="150"
                                value="<?php echo admin_products_escape($search); ?>"
                                placeholder="Search products"
                            >
                        </div>
                        <div class="admin-products-filter-field">
                            <label for="category-filter">Category</label>
                            <select id="category-filter" name="category_id">
                                <option value="">All categories</option>
                                <?php foreach ($categories as $category): ?>
                                    <option
                                        value="<?php echo admin_products_escape($category['id']); ?>"
                                        <?php echo $categoryId === (string) $category['id'] ? 'selected' : ''; ?>
                                    ><?php echo admin_products_escape($category['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="admin-products-filter-field">
                            <label for="status-filter">Status</label>
                            <select id="status-filter" name="status">
                                <option value="">All statuses</option>
                                <option value="active"<?php echo $statusFilter === 'active' ? ' selected' : ''; ?>>Active</option>
                                <option value="inactive"<?php echo $statusFilter === 'inactive' ? ' selected' : ''; ?>>Inactive</option>
                            </select>
                        </div>
                        <div class="admin-products-filter-actions">
                            <button class="admin-products-filter-submit" type="submit">Apply Filters</button>
                            <a class="admin-products-clear" href="products.php">Clear filters</a>
                        </div>
                    </form>

                    <?php if ($filterError !== ''): ?>
                        <p class="admin-products-message admin-products-error" role="alert"><?php echo admin_products_escape($filterError); ?></p>
                    <?php elseif (!$products): ?>
                        <p class="admin-products-message" role="status">
                            <?php echo $hasFilters ? 'No products match your filters.' : 'No products have been added yet.'; ?>
                        </p>
                    <?php else: ?>
                        <div class="admin-products-table-wrap">
                            <table class="admin-products-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Product ID</th>
                                        <th scope="col">Image</th>
                                        <th scope="col">Product Name</th>
                                        <th scope="col">Category</th>
                                        <th scope="col">Price</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Created</th>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($products as $product): ?>
                                        <?php
                                        $imageSource = admin_products_image_src($product['image']);
                                        $isActive = (int) $product['is_active'] === 1;
                                        $createdAt = strtotime((string) $product['created_at']);
                                        $createdDate = $createdAt === false ? 'Date unavailable' : date('M j, Y', $createdAt);
                                        ?>
                                        <tr>
                                            <td><?php echo admin_products_escape($product['id']); ?></td>
                                            <td>
                                                <?php if ($imageSource !== ''): ?>
                                                    <img
                                                        class="admin-product-image"
                                                        src="<?php echo admin_products_escape($imageSource); ?>"
                                                        alt="<?php echo admin_products_escape($product['name']); ?>"
                                                        loading="lazy"
                                                        width="68"
                                                        height="62"
                                                    >
                                                    <span class="admin-product-image-fallback" hidden role="img" aria-label="Product image unavailable">Image unavailable</span>
                                                <?php else: ?>
                                                    <span class="admin-product-image-fallback" role="img" aria-label="Product image unavailable">Image unavailable</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="admin-product-name"><?php echo admin_products_escape($product['name']); ?></td>
                                            <td><?php echo admin_products_escape($product['category_name']); ?></td>
                                            <td class="admin-product-price">&#8377;<?php echo number_format((float) $product['price'], 2); ?></td>
                                            <td>
                                                <span class="admin-product-status<?php echo $isActive ? '' : ' admin-product-status-inactive'; ?>">
                                                    <?php echo $isActive ? 'Active' : 'Inactive'; ?>
                                                </span>
                                            </td>
                                            <td><?php echo admin_products_escape($createdDate); ?></td>
                                            <td class="admin-product-actions">
                                                <a class="admin-products-edit-button" href="edit-product.php?id=<?php echo rawurlencode((string) $product['id']); ?>" aria-label="Edit <?php echo admin_products_escape($product['name']); ?>">
                                                    Edit Product
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <p class="admin-products-footer">Product editing will be available in the next step.</p>
        </main>

        <footer class="admin-products-container admin-products-footer">
            <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
        </footer>
    </div>
    <script>
        (function () {
            document.querySelectorAll('.admin-product-image').forEach(function (image) {
                image.addEventListener('error', function () {
                    image.hidden = true;
                    var fallback = image.nextElementSibling;
                    if (fallback) {
                        fallback.hidden = false;
                    }
                });
            });
        }());
    </script>
</body>
</html>
