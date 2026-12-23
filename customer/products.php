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

function product_catalog_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function product_catalog_image_src($imagePath)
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
$filterError = '';

if (isset($_GET['q'])) {
    if (!is_string($_GET['q'])) {
        $filterError = 'Enter a valid product search.';
    } else {
        $search = trim($_GET['q']);
    }
}

if (isset($_GET['category']) && $_GET['category'] !== '') {
    if (!is_string($_GET['category']) || !ctype_digit($_GET['category']) || (int) $_GET['category'] < 1) {
        $filterError = 'Choose a valid product category.';
    } else {
        $categoryId = (int) $_GET['category'];
    }
}

$categories = [];
$products = [];
$catalogError = '';
$hasFilters = $search !== '' || $categoryId !== null;

try {
    require_once __DIR__ . '/../config/database.php';

    $categoryQuery = $pdo->query(
        'SELECT id, name
         FROM categories
         WHERE is_active = 1
         ORDER BY name'
    );
    $categories = $categoryQuery->fetchAll();

    if ($filterError === '') {
        $conditions = ['p.is_active = 1', 'c.is_active = 1'];
        $parameters = [];

        if ($search !== '') {
            $conditions[] = 'p.name LIKE :search';
            $parameters['search'] = '%' . $search . '%';
        }

        if ($categoryId !== null) {
            $conditions[] = 'p.category_id = :category_id';
            $parameters['category_id'] = $categoryId;
        }

        $productQuery = $pdo->prepare(
            'SELECT p.id, p.name, p.description, p.price, p.image, c.name AS category_name
             FROM products AS p
             INNER JOIN categories AS c ON c.id = p.category_id
             WHERE ' . implode(' AND ', $conditions) . '
             ORDER BY p.name'
        );
        $productQuery->execute($parameters);
        $products = $productQuery->fetchAll();
    }
} catch (PDOException $exception) {
    error_log('Customer product catalog query failed: ' . $exception->getMessage());
    $catalogError = 'We could not load the product catalog right now. Please try again later.';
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
    <meta name="description" content="Browse the freshly baked treats in the MGA SweetSync product catalog.">
    <title>Our Treats | MGA SweetSync</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .catalog-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 9%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .catalog-page .container {
            width: min(1200px, calc(100% - 48px));
        }

        .catalog-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .catalog-navigation {
            min-height: 78px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .catalog-brand {
            display: inline-flex;
            flex: 0 0 auto;
            align-items: center;
            gap: 10px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.25rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
        }

        .catalog-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .catalog-nav-links {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: clamp(14px, 2vw, 27px);
            list-style: none;
        }

        .catalog-nav-links a {
            color: var(--cocoa);
            font-size: 0.75rem;
            font-weight: 700;
            letter-spacing: 0.07em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .catalog-nav-links a:hover,
        .catalog-nav-links a:focus-visible,
        .catalog-nav-links a[aria-current="page"] {
            color: var(--rose-dark);
        }

        .catalog-logout {
            min-height: 39px;
            padding: 8px 16px;
            border: 1px solid rgba(142, 70, 88, 0.28);
            border-radius: 999px;
            background: transparent;
            color: var(--rose-dark);
            cursor: pointer;
            font: inherit;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .catalog-logout:hover,
        .catalog-logout:focus-visible {
            background: var(--rose-dark);
            color: var(--white);
        }

        .catalog-main {
            padding-top: 54px;
            padding-bottom: 76px;
        }

        .catalog-intro {
            max-width: 720px;
            margin: 0 auto 32px;
            text-align: center;
        }

        .catalog-eyebrow {
            color: var(--rose-dark);
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.22em;
            text-transform: uppercase;
        }

        .catalog-intro h1 {
            margin: 8px 0 10px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2.5rem, 6vw, 4rem);
            font-weight: 400;
            letter-spacing: -0.035em;
            line-height: 1.08;
        }

        .catalog-intro p:last-child {
            color: var(--cocoa);
            font-size: 0.98rem;
        }

        .catalog-filters {
            display: grid;
            grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr) auto;
            align-items: end;
            gap: 14px;
            margin-bottom: 24px;
            padding: 20px;
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 18px;
            background: rgba(255, 254, 254, 0.86);
            box-shadow: 0 10px 28px rgba(106, 57, 68, 0.06);
        }

        .filter-field label {
            display: block;
            margin-bottom: 6px;
            color: var(--chocolate);
            font-size: 0.76rem;
            font-weight: 700;
        }

        .filter-field input,
        .filter-field select {
            width: 100%;
            min-width: 0;
            min-height: 46px;
            padding: 10px 12px;
            border: 1px solid #ead9d7;
            border-radius: 9px;
            outline: none;
            background: #fffdfb;
            color: var(--chocolate);
            font: inherit;
            font-size: 0.88rem;
        }

        .filter-field input:focus,
        .filter-field select:focus {
            border-color: var(--rose);
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.15);
        }

        .filter-actions {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .filter-submit {
            min-height: 46px;
            padding: 10px 21px;
            border: 0;
            border-radius: 999px;
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
            font: inherit;
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        .filter-submit:hover,
        .filter-submit:focus-visible {
            background: var(--rose-dark);
        }

        .filter-reset {
            color: var(--rose-dark);
            font-size: 0.78rem;
            font-weight: 700;
            text-decoration-thickness: 1px;
            text-underline-offset: 3px;
            white-space: nowrap;
        }

        .catalog-alert,
        .catalog-empty {
            margin: 24px 0;
            padding: 28px 22px;
            border: 1px solid rgba(142, 70, 88, 0.14);
            border-radius: 18px;
            background: rgba(255, 254, 254, 0.88);
            text-align: center;
        }

        .catalog-alert {
            border-color: #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .catalog-empty h2 {
            margin-bottom: 6px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.65rem;
            font-weight: 400;
        }

        .catalog-empty p {
            color: var(--cocoa);
        }

        .product-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr));
            align-items: stretch;
            gap: 22px;
        }

        .product-card {
            min-width: 0;
            overflow: hidden;
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 19px;
            background: var(--white);
            box-shadow: 0 14px 34px rgba(106, 57, 68, 0.08);
        }

        .product-image-frame {
            position: relative;
            height: 215px;
            overflow: hidden;
            background: linear-gradient(135deg, #fff4f1, var(--pink));
        }

        .product-image-frame img {
            width: 100%;
            height: 100%;
            display: block;
            object-fit: cover;
        }

        .product-details-image-link {
            width: 100%;
            height: 100%;
            display: block;
        }

        .product-image-fallback {
            width: 100%;
            height: 100%;
            display: grid;
            align-content: center;
            justify-items: center;
            gap: 7px;
            color: var(--rose-dark);
            text-align: center;
        }

        .product-image-fallback[hidden] {
            display: none;
        }

        .fallback-mark {
            font-family: var(--serif);
            font-size: 2.7rem;
            line-height: 1;
        }

        .fallback-label {
            font-size: 0.67rem;
            font-weight: 700;
            letter-spacing: 0.15em;
            text-transform: uppercase;
        }

        .product-card-content {
            display: flex;
            min-height: 242px;
            flex-direction: column;
            padding: 19px;
        }

        .product-category {
            color: var(--rose-dark);
            font-size: 0.66rem;
            font-weight: 700;
            letter-spacing: 0.16em;
            text-transform: uppercase;
        }

        .product-card h2 {
            margin: 5px 0 8px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.38rem;
            font-weight: 400;
            line-height: 1.2;
            overflow-wrap: anywhere;
        }

        .product-details-name-link {
            color: inherit;
            text-decoration: none;
        }

        .product-description {
            margin-bottom: 14px;
            color: var(--cocoa);
            font-size: 0.83rem;
        }

        .product-card-bottom {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-top: auto;
            padding-top: 13px;
            border-top: 1px solid rgba(142, 70, 88, 0.1);
        }

        .product-price {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.25rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .cart-add-form {
            flex: 0 0 auto;
        }

        .cart-add-button {
            padding: 7px 10px;
            border: 1px solid rgba(142, 70, 88, 0.18);
            border-radius: 999px;
            background: #fff8f5;
            color: var(--rose-dark);
            cursor: pointer;
            font: inherit;
            font-size: 0.64rem;
            font-weight: 700;
            line-height: 1.25;
            text-align: center;
            text-transform: uppercase;
        }

        .cart-add-button:hover,
        .cart-add-button:focus-visible {
            border-color: var(--rose-dark);
            background: var(--rose-dark);
            color: var(--white);
        }

        .catalog-footer {
            padding: 21px 0;
            border-top: 1px solid rgba(142, 70, 88, 0.12);
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 800px) {
            .catalog-navigation {
                flex-wrap: wrap;
                justify-content: space-between;
                gap: 14px;
            }

            .catalog-navigation nav {
                order: 3;
                width: 100%;
            }

            .catalog-nav-links {
                flex-wrap: wrap;
                justify-content: flex-start;
                gap: 12px 20px;
            }

            .catalog-filters {
                grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
            }

            .filter-actions {
                grid-column: 1 / -1;
            }
        }

        @media (max-width: 560px) {
            .catalog-page .container {
                width: min(1200px, calc(100% - 32px));
            }

            .catalog-navigation {
                gap: 12px;
            }

            .catalog-brand {
                gap: 7px;
                font-size: 1.1rem;
            }

            .catalog-logout {
                min-height: 36px;
                padding: 7px 11px;
                font-size: 0.65rem;
            }

            .catalog-nav-links {
                gap: 10px 16px;
            }

            .catalog-nav-links a {
                font-size: 0.68rem;
            }

            .catalog-main {
                padding-top: 38px;
                padding-bottom: 52px;
            }

            .catalog-intro {
                margin-bottom: 24px;
            }

            .catalog-intro p:last-child {
                font-size: 0.88rem;
            }

            .catalog-filters {
                grid-template-columns: minmax(0, 1fr);
                gap: 12px;
                padding: 16px;
            }

            .filter-actions {
                grid-column: auto;
            }

            .product-grid {
                grid-template-columns: minmax(0, 1fr);
                gap: 16px;
            }

            .product-image-frame {
                height: 205px;
            }

            .product-card-content {
                min-height: 0;
            }
        }
    </style>
</head>
<body>
    <div class="catalog-page">
        <header class="catalog-header">
            <div class="container catalog-navigation">
                <a class="catalog-brand" href="../index.php" aria-label="MGA SweetSync homepage">
                    <span class="catalog-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync</span>
                </a>

                <nav aria-label="Customer navigation">
                    <ul class="catalog-nav-links">
                        <li><a href="../index.php">Home</a></li>
                        <li><a href="dashboard.php">Dashboard</a></li>
                        <li><a href="products.php" aria-current="page">Products</a></li>
                        <li><a href="cart.php">My Cart</a></li>
                    </ul>
                </nav>

                <?php if ($logoutToken !== ''): ?>
                    <form method="post" action="../logout.php">
                        <input type="hidden" name="csrf_token" value="<?php echo product_catalog_escape($logoutToken); ?>">
                        <button class="catalog-logout" type="submit">Secure Logout</button>
                    </form>
                <?php else: ?>
                    <span class="catalog-logout" role="status">Sign in again to log out safely</span>
                <?php endif; ?>
            </div>
        </header>

        <main class="container catalog-main">
            <section class="catalog-intro" aria-labelledby="catalog-title">
                <p class="catalog-eyebrow">Made fresh, made with feeling</p>
                <h1 id="catalog-title">A little sweetness for you</h1>
                <p>Explore the cakes, pastries and freshly baked favourites from our bakery.</p>
            </section>

            <form class="catalog-filters" method="get" action="products.php" role="search">
                <div class="filter-field">
                    <label for="product-search">Search products</label>
                    <input
                        id="product-search"
                        name="q"
                        type="search"
                        maxlength="150"
                        placeholder="Try chocolate or cookies"
                        value="<?php echo product_catalog_escape($search); ?>"
                    >
                </div>
                <div class="filter-field">
                    <label for="category-filter">Category</label>
                    <select id="category-filter" name="category">
                        <option value="">All categories</option>
                        <?php foreach ($categories as $category): ?>
                            <option
                                value="<?php echo (int) $category['id']; ?>"
                                <?php echo $categoryId === (int) $category['id'] ? 'selected' : ''; ?>
                            >
                                <?php echo product_catalog_escape($category['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-actions">
                    <button class="filter-submit" type="submit">Find treats</button>
                    <?php if ($hasFilters): ?>
                        <a class="filter-reset" href="products.php">Clear</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if ($filterError !== ''): ?>
                <p class="catalog-alert" role="alert"><?php echo product_catalog_escape($filterError); ?></p>
            <?php elseif ($catalogError !== ''): ?>
                <p class="catalog-alert" role="alert"><?php echo product_catalog_escape($catalogError); ?></p>
            <?php elseif (!$products && $hasFilters): ?>
                <section class="catalog-empty" aria-live="polite">
                    <h2>No treats matched this time</h2>
                    <p>Try a different product name or category to find your SweetSync favourite.</p>
                </section>
            <?php elseif (!$products): ?>
                <section class="catalog-empty" aria-live="polite">
                    <h2>Our shelves are getting a little refresh</h2>
                    <p>There are no available treats in the catalog right now. Please check back soon.</p>
                </section>
            <?php else: ?>
                <section class="product-grid" aria-label="Available bakery products">
                    <?php foreach ($products as $product): ?>
                        <?php
                        $imageSource = product_catalog_image_src($product['image']);
                        $productName = product_catalog_escape($product['name']);
                        $productDetailsUrl = 'product-details.php?id=' . rawurlencode((string) $product['id']);
                        ?>
                        <article class="product-card">
                            <div class="product-image-frame">
                                <a class="product-details-image-link" href="<?php echo product_catalog_escape($productDetailsUrl); ?>">
                                    <?php if ($imageSource !== ''): ?>
                                        <img
                                            src="<?php echo product_catalog_escape($imageSource); ?>"
                                            alt="<?php echo $productName; ?>"
                                            loading="lazy"
                                            width="640"
                                            height="420"
                                        >
                                        <div class="product-image-fallback" hidden role="img" aria-label="Product image unavailable">
                                            <span class="fallback-mark" aria-hidden="true">&#10047;</span>
                                            <span class="fallback-label">Freshly baked</span>
                                        </div>
                                    <?php else: ?>
                                        <div class="product-image-fallback" role="img" aria-label="Product image unavailable">
                                            <span class="fallback-mark" aria-hidden="true">&#10047;</span>
                                            <span class="fallback-label">Freshly baked</span>
                                        </div>
                                    <?php endif; ?>
                                </a>
                            </div>
                            <div class="product-card-content">
                                <p class="product-category"><?php echo product_catalog_escape($product['category_name']); ?></p>
                                <h2><a class="product-details-name-link" href="<?php echo product_catalog_escape($productDetailsUrl); ?>"><?php echo $productName; ?></a></h2>
                                <?php if (isset($product['description']) && trim((string) $product['description']) !== ''): ?>
                                    <p class="product-description"><?php echo product_catalog_escape($product['description']); ?></p>
                                <?php endif; ?>
                                <div class="product-card-bottom">
                                    <p class="product-price">&#8377;<?php echo number_format((float) $product['price'], 2); ?></p>
                                    <form class="cart-add-form" method="post" action="add-to-cart.php">
                                        <input type="hidden" name="csrf_token" value="<?php echo product_catalog_escape($logoutToken); ?>">
                                        <input type="hidden" name="product_id" value="<?php echo product_catalog_escape($product['id']); ?>">
                                        <input type="hidden" name="quantity" value="1">
                                        <button class="cart-add-button" type="submit">Add to Cart</button>
                                    </form>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </section>
            <?php endif; ?>
        </main>

        <footer class="catalog-footer">
            <div class="container">
                <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
            </div>
        </footer>
    </div>
    <script>
        (function () {
            var productImages = document.querySelectorAll('.product-image-frame img');
            productImages.forEach(function (image) {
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
