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

function customer_product_details_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function customer_product_details_image_src($imagePath)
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

$productId = null;
$pageMessage = '';
$product = null;

if (!isset($_GET['id'])) {
    $pageMessage = 'This product link is missing its product ID. Browse the catalog to choose a treat.';
} elseif (
    !is_string($_GET['id'])
    || strlen($_GET['id']) > 20
    || !preg_match('/\A[0-9]+\z/', $_GET['id'])
) {
    $pageMessage = 'That product ID is not valid. Browse the catalog to find an available treat.';
} else {
    $normalizedId = ltrim($_GET['id'], '0');
    if (
        $normalizedId === ''
        || (strlen($normalizedId) === 20 && strcmp($normalizedId, '18446744073709551615') > 0)
    ) {
        $pageMessage = 'That product ID is not valid. Browse the catalog to find an available treat.';
    } else {
        $productId = $normalizedId;
    }
}

$catalogError = '';
if ($productId !== null) {
    try {
        require_once __DIR__ . '/../config/database.php';

        $productQuery = $pdo->prepare(
            'SELECT p.id, p.name, p.description, p.price, p.image, c.name AS category_name
             FROM products AS p
             INNER JOIN categories AS c ON c.id = p.category_id
             WHERE p.id = :product_id
               AND p.is_active = 1
               AND c.is_active = 1
             LIMIT 1'
        );
        $productQuery->execute(['product_id' => $productId]);
        $product = $productQuery->fetch();

        if (!$product) {
            $pageMessage = 'We could not find an available product with that ID. It may have been removed from the catalog.';
        }
    } catch (PDOException $exception) {
        error_log('Customer product details query failed: ' . $exception->getMessage());
        $catalogError = 'We could not load this product right now. Please try again later.';
    }
}

$logoutToken = isset($_SESSION['login_csrf_token']) && is_string($_SESSION['login_csrf_token'])
    ? $_SESSION['login_csrf_token']
    : '';
$imageSource = $product ? customer_product_details_image_src($product['image']) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Product details from the MGA SweetSync bakery catalog.">
    <title><?php echo $product ? customer_product_details_escape($product['name']) . ' | ' : ''; ?>MGA SweetSync</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .product-details-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 91% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .product-details-page .container {
            width: min(1200px, calc(100% - 48px));
        }

        .details-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .details-navigation {
            min-height: 78px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .details-brand {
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

        .details-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .details-nav-links {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: clamp(14px, 2vw, 27px);
            list-style: none;
        }

        .details-nav-links a {
            color: var(--cocoa);
            font-size: 0.75rem;
            font-weight: 700;
            letter-spacing: 0.07em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .details-nav-links a:hover,
        .details-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .details-logout {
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

        .details-logout:hover,
        .details-logout:focus-visible {
            background: var(--rose-dark);
            color: var(--white);
        }

        .details-main {
            padding-top: 48px;
            padding-bottom: 72px;
        }

        .details-back-link {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 23px;
            color: var(--rose-dark);
            font-size: 0.82rem;
            font-weight: 700;
            text-decoration-thickness: 1px;
            text-underline-offset: 4px;
        }

        .details-card {
            display: grid;
            grid-template-columns: minmax(0, 0.95fr) minmax(0, 1.05fr);
            overflow: hidden;
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 25px;
            background: var(--white);
            box-shadow: 0 18px 45px rgba(106, 57, 68, 0.09);
        }

        .details-image-frame {
            position: relative;
            min-height: 480px;
            overflow: hidden;
            background:
                radial-gradient(circle at 50% 40%, rgba(255, 255, 255, 0.82), transparent 44%),
                linear-gradient(135deg, #fff4f1, var(--pink));
        }

        .details-image-frame img {
            width: 100%;
            height: 100%;
            position: absolute;
            inset: 0;
            display: block;
            object-fit: cover;
        }

        .details-image-fallback {
            position: absolute;
            inset: 0;
            display: grid;
            align-content: center;
            justify-items: center;
            gap: 10px;
            color: var(--rose-dark);
            text-align: center;
        }

        .details-image-fallback[hidden] {
            display: none;
        }

        .details-fallback-mark {
            font-family: var(--serif);
            font-size: clamp(4rem, 9vw, 7rem);
            line-height: 1;
        }

        .details-fallback-label {
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.18em;
            text-transform: uppercase;
        }

        .details-copy {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            justify-content: center;
            padding: clamp(27px, 5vw, 58px);
        }

        .details-eyebrow {
            color: var(--rose-dark);
            font-size: 0.69rem;
            font-weight: 700;
            letter-spacing: 0.2em;
            text-transform: uppercase;
        }

        .details-copy h1 {
            margin: 10px 0 12px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2.2rem, 4.5vw, 3.55rem);
            font-weight: 400;
            letter-spacing: -0.035em;
            line-height: 1.08;
            overflow-wrap: anywhere;
        }

        .details-category {
            margin-bottom: 18px;
            padding: 6px 12px;
            border: 1px solid rgba(142, 70, 88, 0.18);
            border-radius: 999px;
            background: #fff8f5;
            color: var(--rose-dark);
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        .details-price {
            margin-bottom: 19px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(1.7rem, 3.3vw, 2.25rem);
            font-weight: 700;
        }

        .details-description {
            max-width: 580px;
            color: var(--cocoa);
            font-size: 0.94rem;
            line-height: 1.85;
            overflow-wrap: anywhere;
            white-space: pre-line;
        }

        .details-cart-note {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-top: 0;
            padding: 11px 16px;
            border: 1px solid rgba(142, 70, 88, 0.18);
            border-radius: 999px;
            background: #fff8f5;
            color: var(--rose-dark);
            cursor: pointer;
            font: inherit;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }

        .details-add-form {
            margin-top: 27px;
        }

        .details-cart-note:hover,
        .details-cart-note:focus-visible {
            border-color: var(--rose-dark);
            background: var(--rose-dark);
            color: var(--white);
        }

        .details-message {
            max-width: 730px;
            margin: 30px auto;
            padding: 36px 25px;
            border: 1px solid rgba(142, 70, 88, 0.13);
            border-radius: 20px;
            background: rgba(255, 254, 254, 0.9);
            text-align: center;
        }

        .details-message h1 {
            margin-bottom: 9px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(1.8rem, 4vw, 2.5rem);
            font-weight: 400;
        }

        .details-message p {
            color: var(--cocoa);
        }

        .details-message.error {
            border-color: #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .details-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 12px;
            margin-top: 22px;
        }

        .details-action-link {
            display: inline-flex;
            min-height: 43px;
            align-items: center;
            justify-content: center;
            padding: 10px 17px;
            border: 1px solid rgba(142, 70, 88, 0.25);
            border-radius: 999px;
            color: var(--rose-dark);
            font-size: 0.76rem;
            font-weight: 700;
            text-decoration: none;
        }

        .details-action-link.primary {
            border-color: var(--chocolate);
            background: var(--chocolate);
            color: var(--white);
        }

        .details-action-link:hover,
        .details-action-link:focus-visible {
            border-color: var(--rose-dark);
            background: var(--rose-dark);
            color: var(--white);
        }

        .details-footer {
            padding: 21px 0;
            border-top: 1px solid rgba(142, 70, 88, 0.12);
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 820px) {
            .details-navigation {
                flex-wrap: wrap;
                justify-content: space-between;
                gap: 14px;
            }

            .details-navigation nav {
                order: 3;
                width: 100%;
            }

            .details-nav-links {
                flex-wrap: wrap;
                justify-content: flex-start;
                gap: 12px 20px;
            }

            .details-card {
                grid-template-columns: minmax(0, 1fr);
            }

            .details-image-frame {
                min-height: 380px;
            }

            .details-copy {
                padding: 34px;
            }
        }

        @media (max-width: 560px) {
            .product-details-page .container {
                width: min(1200px, calc(100% - 32px));
            }

            .details-navigation {
                gap: 12px;
            }

            .details-brand {
                gap: 7px;
                font-size: 1.1rem;
            }

            .details-logout {
                min-height: 36px;
                padding: 7px 11px;
                font-size: 0.65rem;
            }

            .details-nav-links {
                gap: 10px 16px;
            }

            .details-nav-links a {
                font-size: 0.68rem;
            }

            .details-main {
                padding-top: 30px;
                padding-bottom: 48px;
            }

            .details-image-frame {
                min-height: 265px;
            }

            .details-copy {
                padding: 25px 21px;
            }

            .details-copy h1 {
                font-size: clamp(2rem, 9vw, 2.8rem);
            }

            .details-description {
                font-size: 0.88rem;
            }

            .details-add-form {
                margin-top: 20px;
            }

            .details-message {
                padding: 28px 17px;
            }
        }
    </style>
</head>
<body>
    <div class="product-details-page">
        <header class="details-header">
            <div class="container details-navigation">
                <a class="details-brand" href="../index.php" aria-label="MGA SweetSync homepage">
                    <span class="details-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync</span>
                </a>

                <nav aria-label="Customer navigation">
                    <ul class="details-nav-links">
                        <li><a href="products.php">Products</a></li>
                        <li><a href="dashboard.php">Dashboard</a></li>
                        <li><a href="cart.php">My Cart</a></li>
                    </ul>
                </nav>

                <?php if ($logoutToken !== ''): ?>
                    <form method="post" action="../logout.php">
                        <input type="hidden" name="csrf_token" value="<?php echo customer_product_details_escape($logoutToken); ?>">
                        <button class="details-logout" type="submit">Secure Logout</button>
                    </form>
                <?php else: ?>
                    <span class="details-logout" role="status">Sign in again to log out safely</span>
                <?php endif; ?>
            </div>
        </header>

        <main class="container details-main">
            <a class="details-back-link" href="products.php">
                <span aria-hidden="true">&larr;</span> Back to Products
            </a>

            <?php if ($catalogError !== ''): ?>
                <section class="details-message error" role="alert">
                    <h1>Product details unavailable</h1>
                    <p><?php echo customer_product_details_escape($catalogError); ?></p>
                    <div class="details-actions">
                        <a class="details-action-link primary" href="products.php">Browse Products</a>
                        <a class="details-action-link" href="dashboard.php">Dashboard</a>
                    </div>
                </section>
            <?php elseif (!$product): ?>
                <section class="details-message" role="status">
                    <h1>Treat not found</h1>
                    <p><?php echo customer_product_details_escape($pageMessage); ?></p>
                    <div class="details-actions">
                        <a class="details-action-link primary" href="products.php">Browse Products</a>
                        <a class="details-action-link" href="dashboard.php">Dashboard</a>
                    </div>
                </section>
            <?php else: ?>
                <article class="details-card">
                    <div class="details-image-frame">
                        <?php if ($imageSource !== ''): ?>
                            <img
                                src="<?php echo customer_product_details_escape($imageSource); ?>"
                                alt="<?php echo customer_product_details_escape($product['name']); ?>"
                                loading="eager"
                                width="900"
                                height="900"
                            >
                            <div class="details-image-fallback" hidden role="img" aria-label="Product image unavailable">
                                <span class="details-fallback-mark" aria-hidden="true">&#10047;</span>
                                <span class="details-fallback-label">Freshly baked</span>
                            </div>
                        <?php else: ?>
                            <div class="details-image-fallback" role="img" aria-label="Product image unavailable">
                                <span class="details-fallback-mark" aria-hidden="true">&#10047;</span>
                                <span class="details-fallback-label">Freshly baked</span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="details-copy">
                        <p class="details-eyebrow">Made fresh, made with feeling</p>
                        <h1><?php echo customer_product_details_escape($product['name']); ?></h1>
                        <p class="details-category"><?php echo customer_product_details_escape($product['category_name']); ?></p>
                        <p class="details-price">&#8377;<?php echo number_format((float) $product['price'], 2); ?></p>
                        <?php if (isset($product['description']) && trim((string) $product['description']) !== ''): ?>
                            <p class="details-description"><?php echo customer_product_details_escape($product['description']); ?></p>
                        <?php else: ?>
                            <p class="details-description">A freshly baked MGA SweetSync favourite, prepared with care.</p>
                        <?php endif; ?>
                        <form class="details-add-form" method="post" action="add-to-cart.php">
                            <input type="hidden" name="csrf_token" value="<?php echo customer_product_details_escape($logoutToken); ?>">
                            <input type="hidden" name="product_id" value="<?php echo customer_product_details_escape($product['id']); ?>">
                            <input type="hidden" name="quantity" value="1">
                            <button class="details-cart-note" type="submit">
                                <span aria-hidden="true">&#10047;</span>
                                Add to Cart
                            </button>
                        </form>
                    </div>
                </article>
            <?php endif; ?>
        </main>

        <footer class="details-footer">
            <div class="container">
                <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
            </div>
        </footer>
    </div>
    <script>
        (function () {
            var productImage = document.querySelector('.details-image-frame img');
            if (!productImage) {
                return;
            }

            productImage.addEventListener('error', function () {
                productImage.hidden = true;
                var fallback = productImage.nextElementSibling;
                if (fallback) {
                    fallback.hidden = false;
                }
            });
        }());
    </script>
</body>
</html>
