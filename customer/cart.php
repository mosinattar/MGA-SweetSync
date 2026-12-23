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

function customer_cart_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function customer_cart_image_src($imagePath)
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

$cartNotice = isset($_SESSION['cart_notice']) && is_array($_SESSION['cart_notice'])
    ? $_SESSION['cart_notice']
    : null;
unset($_SESSION['cart_notice']);

$logoutToken = isset($_SESSION['login_csrf_token']) && is_string($_SESSION['login_csrf_token'])
    ? $_SESSION['login_csrf_token']
    : '';
$cartError = '';
$cartItems = [];
$cartTotal = '0.00';
$hasCart = false;

try {
    require_once __DIR__ . '/../config/database.php';

    $cartQuery = $pdo->prepare(
        'SELECT id
         FROM cart
         WHERE user_id = :user_id
         LIMIT 1'
    );
    $cartQuery->execute(['user_id' => $customer['user_id']]);
    $cart = $cartQuery->fetch();

    if ($cart) {
        $hasCart = true;
        $cartId = (string) $cart['id'];

        $itemsQuery = $pdo->prepare(
            'SELECT ci.id AS cart_item_id, ci.product_id, ci.quantity,
                    p.name AS product_name, p.price, p.image, p.is_active,
                    CASE WHEN p.id IS NOT NULL AND p.is_active = 1
                         THEN p.price * ci.quantity
                         ELSE NULL
                    END AS subtotal
             FROM cart_items AS ci
             LEFT JOIN products AS p ON p.id = ci.product_id
             WHERE ci.cart_id = :cart_id
             ORDER BY ci.created_at ASC, ci.id ASC'
        );
        $itemsQuery->execute(['cart_id' => $cartId]);
        $cartItems = $itemsQuery->fetchAll();

        $totalQuery = $pdo->prepare(
            'SELECT COALESCE(
                SUM(CASE WHEN p.id IS NOT NULL AND p.is_active = 1
                         THEN p.price * ci.quantity
                         ELSE 0
                    END),
                0.00
             )
             FROM cart_items AS ci
             LEFT JOIN products AS p ON p.id = ci.product_id
             WHERE ci.cart_id = :cart_id'
        );
        $totalQuery->execute(['cart_id' => $cartId]);
        $cartTotal = (string) $totalQuery->fetchColumn();
    }
} catch (PDOException $exception) {
    error_log('Customer cart query failed: ' . $exception->getMessage());
    $cartError = 'We could not load your cart right now. Please try again later.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Review the treats in your MGA SweetSync shopping cart.">
    <title>My Cart | MGA SweetSync</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .cart-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 91% 9%, rgba(247, 220, 226, 0.6), transparent 25%),
                var(--cream);
        }

        .cart-page .container {
            width: min(1120px, calc(100% - 48px));
        }

        .cart-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .cart-navigation {
            min-height: 78px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .cart-brand {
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

        .cart-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .cart-nav-links {
            display: flex;
            align-items: center;
            gap: clamp(14px, 2vw, 27px);
            list-style: none;
        }

        .cart-nav-links a {
            color: var(--cocoa);
            font-size: 0.75rem;
            font-weight: 700;
            letter-spacing: 0.07em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .cart-nav-links a:hover,
        .cart-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .cart-logout {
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

        .cart-logout:hover,
        .cart-logout:focus-visible {
            background: var(--rose-dark);
            color: var(--white);
        }

        .cart-main {
            padding-top: 48px;
            padding-bottom: 72px;
        }

        .cart-heading {
            margin-bottom: 26px;
        }

        .cart-eyebrow {
            color: var(--rose-dark);
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.2em;
            text-transform: uppercase;
        }

        .cart-heading h1 {
            margin: 6px 0 5px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2.35rem, 5vw, 3.5rem);
            font-weight: 400;
            letter-spacing: -0.035em;
        }

        .cart-heading p:last-child {
            color: var(--cocoa);
            font-size: 0.92rem;
        }

        .cart-notice,
        .cart-error,
        .cart-empty {
            margin-bottom: 20px;
            padding: 16px 18px;
            border: 1px solid rgba(142, 70, 88, 0.14);
            border-radius: 13px;
            background: rgba(255, 254, 254, 0.9);
            color: var(--cocoa);
        }

        .cart-notice.success {
            border-color: #c8dfc7;
            background: #f2faf1;
            color: #315d34;
        }

        .cart-notice.error,
        .cart-error {
            border-color: #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .cart-empty {
            padding: 44px 24px;
            text-align: center;
        }

        .cart-empty h2 {
            margin-bottom: 6px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.8rem;
            font-weight: 400;
        }

        .cart-empty p {
            margin-bottom: 20px;
            color: var(--cocoa);
        }

        .cart-primary-link,
        .cart-secondary-link {
            display: inline-flex;
            min-height: 43px;
            align-items: center;
            justify-content: center;
            padding: 10px 18px;
            border: 1px solid var(--chocolate);
            border-radius: 999px;
            background: var(--chocolate);
            color: var(--white);
            font-size: 0.75rem;
            font-weight: 700;
            text-decoration: none;
        }

        .cart-secondary-link {
            border-color: rgba(142, 70, 88, 0.25);
            background: transparent;
            color: var(--rose-dark);
        }

        .cart-primary-link:hover,
        .cart-primary-link:focus-visible {
            border-color: var(--rose-dark);
            background: var(--rose-dark);
        }

        .cart-items {
            display: grid;
            gap: 14px;
        }

        .cart-item {
            display: grid;
            grid-template-columns: 128px minmax(0, 1fr) auto;
            align-items: center;
            gap: 20px;
            padding: 16px;
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 17px;
            background: var(--white);
            box-shadow: 0 9px 24px rgba(106, 57, 68, 0.05);
        }

        .cart-item-image {
            position: relative;
            width: 128px;
            height: 112px;
            overflow: hidden;
            border-radius: 12px;
            background: linear-gradient(135deg, #fff4f1, var(--pink));
        }

        .cart-item-image img {
            width: 100%;
            height: 100%;
            display: block;
            object-fit: cover;
        }

        .cart-image-fallback {
            width: 100%;
            height: 100%;
            display: grid;
            align-content: center;
            justify-items: center;
            gap: 3px;
            color: var(--rose-dark);
            text-align: center;
        }

        .cart-image-fallback[hidden] {
            display: none;
        }

        .cart-image-mark {
            font-family: var(--serif);
            font-size: 2rem;
            line-height: 1;
        }

        .cart-image-label {
            font-size: 0.55rem;
            font-weight: 700;
            letter-spacing: 0.1em;
            text-transform: uppercase;
        }

        .cart-item-name {
            margin-bottom: 4px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.3rem;
            font-weight: 400;
            overflow-wrap: anywhere;
        }

        .sr-only {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            white-space: nowrap;
            border: 0;
        }

        .cart-item-unavailable {
            display: inline-block;
            margin-bottom: 7px;
            color: #8a4c24;
            font-size: 0.72rem;
            font-weight: 700;
        }

        .cart-unit-price,
        .cart-subtotal {
            color: var(--cocoa);
            font-size: 0.82rem;
        }

        .cart-subtotal strong {
            color: var(--chocolate);
        }

        .cart-item-actions {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 9px;
        }

        .cart-update-form {
            display: flex;
            align-items: center;
            gap: 7px;
        }

        .cart-quantity {
            width: 78px;
            min-height: 38px;
            padding: 7px 8px;
            border: 1px solid #ead9d7;
            border-radius: 8px;
            background: #fffdfb;
            color: var(--chocolate);
            font: inherit;
            font-size: 0.82rem;
        }

        .cart-small-button,
        .cart-remove-button {
            min-height: 37px;
            padding: 8px 12px;
            border: 1px solid rgba(142, 70, 88, 0.25);
            border-radius: 999px;
            background: transparent;
            color: var(--rose-dark);
            cursor: pointer;
            font: inherit;
            font-size: 0.68rem;
            font-weight: 700;
        }

        .cart-small-button:hover,
        .cart-remove-button:hover,
        .cart-small-button:focus-visible,
        .cart-remove-button:focus-visible {
            background: var(--rose-dark);
            color: var(--white);
        }

        .cart-remove-button {
            min-height: 31px;
            padding: 6px 11px;
            border-color: transparent;
        }

        .cart-summary {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            margin-top: 21px;
            padding: 22px;
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 17px;
            background: rgba(255, 254, 254, 0.9);
        }

        .cart-summary-label {
            color: var(--cocoa);
            font-size: 0.82rem;
        }

        .cart-summary-total {
            display: block;
            margin-top: 2px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.8rem;
            font-weight: 700;
        }

        .cart-summary-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: flex-end;
            gap: 10px;
        }

        .cart-checkout {
            min-height: 43px;
            padding: 10px 18px;
            border: 0;
            border-radius: 999px;
            background: #cdbdb7;
            color: #fff;
            cursor: not-allowed;
            font: inherit;
            font-size: 0.75rem;
            font-weight: 700;
        }

        .cart-footer {
            padding: 21px 0;
            border-top: 1px solid rgba(142, 70, 88, 0.12);
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 820px) {
            .cart-navigation {
                flex-wrap: wrap;
                justify-content: space-between;
                gap: 14px;
            }

            .cart-navigation nav {
                order: 3;
                width: 100%;
            }

            .cart-nav-links {
                flex-wrap: wrap;
                gap: 10px 18px;
            }

            .cart-item {
                grid-template-columns: 105px minmax(0, 1fr);
                gap: 14px;
            }

            .cart-item-image {
                width: 105px;
                height: 100px;
            }

            .cart-item-actions {
                grid-column: 1 / -1;
                flex-direction: row;
                align-items: center;
                justify-content: flex-end;
            }
        }

        @media (max-width: 560px) {
            .cart-page .container {
                width: min(1120px, calc(100% - 32px));
            }

            .cart-navigation {
                gap: 12px;
            }

            .cart-brand {
                gap: 7px;
                font-size: 1.1rem;
            }

            .cart-logout {
                min-height: 36px;
                padding: 7px 11px;
                font-size: 0.65rem;
            }

            .cart-nav-links a {
                font-size: 0.68rem;
            }

            .cart-main {
                padding-top: 34px;
                padding-bottom: 48px;
            }

            .cart-item {
                grid-template-columns: 78px minmax(0, 1fr);
                gap: 11px;
                padding: 12px;
            }

            .cart-item-image {
                width: 78px;
                height: 82px;
            }

            .cart-item-name {
                font-size: 1.08rem;
            }

            .cart-item-actions {
                flex-wrap: wrap;
                justify-content: space-between;
            }

            .cart-summary {
                align-items: flex-start;
                flex-direction: column;
                padding: 17px;
            }

            .cart-summary-actions {
                width: 100%;
                justify-content: flex-start;
            }
        }
    </style>
</head>
<body>
    <div class="cart-page">
        <header class="cart-header">
            <div class="container cart-navigation">
                <a class="cart-brand" href="../index.php" aria-label="MGA SweetSync homepage">
                    <span class="cart-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync</span>
                </a>
                <nav aria-label="Customer navigation">
                    <ul class="cart-nav-links">
                        <li><a href="products.php">Continue Shopping</a></li>
                        <li><a href="dashboard.php">Dashboard</a></li>
                        <li><a href="cart.php" aria-current="page">My Cart</a></li>
                    </ul>
                </nav>
                <?php if ($logoutToken !== ''): ?>
                    <form method="post" action="../logout.php">
                        <input type="hidden" name="csrf_token" value="<?php echo customer_cart_escape($logoutToken); ?>">
                        <button class="cart-logout" type="submit">Secure Logout</button>
                    </form>
                <?php else: ?>
                    <span class="cart-logout" role="status">Sign in again to log out safely</span>
                <?php endif; ?>
            </div>
        </header>

        <main class="container cart-main">
            <section class="cart-heading" aria-labelledby="cart-title">
                <p class="cart-eyebrow">Your SweetSync selection</p>
                <h1 id="cart-title">My Shopping Cart</h1>
                <p>Review your bakery favourites before checkout.</p>
            </section>

            <?php if ($cartNotice && isset($cartNotice['message'])): ?>
                <?php
                $noticeType = isset($cartNotice['type']) && $cartNotice['type'] === 'success'
                    ? 'success'
                    : 'error';
                ?>
                <p class="cart-notice <?php echo $noticeType; ?>" role="status">
                    <?php echo customer_cart_escape($cartNotice['message']); ?>
                </p>
            <?php endif; ?>

            <?php if ($cartError !== ''): ?>
                <p class="cart-error" role="alert"><?php echo customer_cart_escape($cartError); ?></p>
            <?php elseif (!$hasCart || !$cartItems): ?>
                <section class="cart-empty" aria-live="polite">
                    <h2>Your cart is waiting for something sweet</h2>
                    <p>Browse our freshly baked treats and add a favourite to get started.</p>
                    <a class="cart-primary-link" href="products.php">Continue Shopping</a>
                </section>
            <?php else: ?>
                <section class="cart-items" aria-label="Items in your shopping cart">
                    <?php foreach ($cartItems as $item): ?>
                        <?php
                        $isAvailable = $item['product_name'] !== null && (int) $item['is_active'] === 1;
                        $imageSource = $isAvailable ? customer_cart_image_src($item['image']) : '';
                        ?>
                        <article class="cart-item">
                            <div class="cart-item-image">
                                <?php if ($imageSource !== ''): ?>
                                    <img
                                        src="<?php echo customer_cart_escape($imageSource); ?>"
                                        alt="<?php echo customer_cart_escape($item['product_name']); ?>"
                                        loading="lazy"
                                        width="256"
                                        height="224"
                                    >
                                    <div class="cart-image-fallback" hidden role="img" aria-label="Product image unavailable">
                                        <span class="cart-image-mark" aria-hidden="true">&#10047;</span>
                                        <span class="cart-image-label">Freshly baked</span>
                                    </div>
                                <?php else: ?>
                                    <div class="cart-image-fallback" role="img" aria-label="Product image unavailable">
                                        <span class="cart-image-mark" aria-hidden="true">&#10047;</span>
                                        <span class="cart-image-label">Freshly baked</span>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="cart-item-info">
                                <h2 class="cart-item-name">
                                    <?php echo $isAvailable ? customer_cart_escape($item['product_name']) : 'Unavailable product'; ?>
                                </h2>
                                <?php if ($isAvailable): ?>
                                    <p class="cart-unit-price">Unit price: &#8377;<?php echo number_format((float) $item['price'], 2); ?></p>
                                    <p class="cart-subtotal">Item subtotal: <strong>&#8377;<?php echo number_format((float) $item['subtotal'], 2); ?></strong></p>
                                <?php else: ?>
                                    <p class="cart-item-unavailable">This treat is no longer available. Remove it to continue.</p>
                                    <p class="cart-subtotal">Item subtotal: <strong>&mdash;</strong></p>
                                <?php endif; ?>
                            </div>

                            <div class="cart-item-actions">
                                <?php if ($isAvailable): ?>
                                    <form class="cart-update-form" method="post" action="update-cart.php">
                                        <input type="hidden" name="csrf_token" value="<?php echo customer_cart_escape($logoutToken); ?>">
                                        <input type="hidden" name="cart_item_id" value="<?php echo (int) $item['cart_item_id']; ?>">
                                        <label class="sr-only" for="quantity-<?php echo (int) $item['cart_item_id']; ?>">Quantity for <?php echo customer_cart_escape($item['product_name']); ?></label>
                                        <input
                                            class="cart-quantity"
                                            id="quantity-<?php echo (int) $item['cart_item_id']; ?>"
                                            name="quantity"
                                            type="number"
                                            min="1"
                                            max="4294967295"
                                            step="1"
                                            required
                                            value="<?php echo (int) $item['quantity']; ?>"
                                        >
                                        <button class="cart-small-button" type="submit">Update</button>
                                    </form>
                                <?php else: ?>
                                    <span class="cart-item-unavailable">Qty: <?php echo (int) $item['quantity']; ?></span>
                                <?php endif; ?>

                                <form method="post" action="remove-from-cart.php">
                                    <input type="hidden" name="csrf_token" value="<?php echo customer_cart_escape($logoutToken); ?>">
                                    <input type="hidden" name="cart_item_id" value="<?php echo (int) $item['cart_item_id']; ?>">
                                    <button class="cart-remove-button" type="submit">Remove</button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </section>

                <section class="cart-summary" aria-label="Cart summary">
                    <div>
                        <p class="cart-summary-label">Cart total</p>
                        <strong class="cart-summary-total">&#8377;<?php echo number_format((float) $cartTotal, 2); ?></strong>
                    </div>
                    <div class="cart-summary-actions">
                        <a class="cart-secondary-link" href="products.php">Continue Shopping</a>
                        <button class="cart-checkout" type="button" disabled aria-disabled="true">Proceed to Checkout — Coming Soon</button>
                    </div>
                </section>
            <?php endif; ?>
        </main>

        <footer class="cart-footer">
            <div class="container">
                <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
            </div>
        </footer>
    </div>
    <script>
        (function () {
            document.querySelectorAll('.cart-item-image img').forEach(function (image) {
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
