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

function customer_checkout_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function customer_checkout_money($amount)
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

function customer_checkout_image_src($imagePath)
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

$addressFields = [
    'house_building' => ['label' => 'House/Building', 'max' => 120],
    'street_area' => ['label' => 'Street/Area', 'max' => 160],
    'city' => ['label' => 'City', 'max' => 100],
    'state' => ['label' => 'State', 'max' => 100],
    'pin_code' => ['label' => 'PIN code', 'max' => 6],
];
$address = isset($_SESSION['checkout_address']) && is_array($_SESSION['checkout_address'])
    ? $_SESSION['checkout_address']
    : array_fill_keys(array_keys($addressFields), '');
$errors = isset($_SESSION['checkout_errors']) && is_array($_SESSION['checkout_errors'])
    ? $_SESSION['checkout_errors']
    : [];
unset($_SESSION['checkout_address'], $_SESSION['checkout_errors']);
$checkoutCsrfToken = app_csrf_token();
if (
    !isset($_SESSION['checkout_submission_token'])
    || !is_string($_SESSION['checkout_submission_token'])
) {
    $_SESSION['checkout_submission_token'] = bin2hex(random_bytes(32));
}
$checkoutSubmissionToken = $_SESSION['checkout_submission_token'];

$customerRecord = null;
$cartItems = [];
$cartTotal = '0.00';
$cartReady = false;
$cartHasUnavailableItems = false;
$pageError = '';
$logoutToken = isset($_SESSION['login_csrf_token']) && is_string($_SESSION['login_csrf_token'])
    ? $_SESSION['login_csrf_token']
    : '';

try {
    require_once __DIR__ . '/../config/database.php';

    $customerQuery = $pdo->prepare(
        'SELECT name, email, phone
         FROM users
         WHERE id = :user_id
           AND role = :role
         LIMIT 1'
    );
    $customerQuery->execute([
        'user_id' => $customer['user_id'],
        'role' => 'customer',
    ]);
    $customerRecord = $customerQuery->fetch();

    if (!$customerRecord) {
        http_response_code(403);
        exit('You do not have permission to access this page.');
    }

    $cartQuery = $pdo->prepare(
        'SELECT id
         FROM cart
         WHERE user_id = :user_id
         LIMIT 1'
    );
    $cartQuery->execute(['user_id' => $customer['user_id']]);
    $cart = $cartQuery->fetch();

    if ($cart) {
        $itemsQuery = $pdo->prepare(
            'SELECT ci.id AS cart_item_id, ci.product_id, ci.quantity,
                    p.id AS available_product_id, p.name AS product_name,
                    p.price, p.image, p.is_active,
                    CASE WHEN p.id IS NOT NULL AND p.is_active = 1 AND p.price >= 0
                         THEN CAST(p.price * ci.quantity AS DECIMAL(30,2))
                         ELSE NULL
                    END AS subtotal
             FROM cart_items AS ci
             LEFT JOIN products AS p ON p.id = ci.product_id
             WHERE ci.cart_id = :cart_id
             ORDER BY ci.created_at ASC, ci.id ASC'
        );
        $itemsQuery->execute(['cart_id' => (string) $cart['id']]);
        $cartItems = $itemsQuery->fetchAll();

        $cartReady = count($cartItems) > 0;
        foreach ($cartItems as $item) {
            if (
                $item['available_product_id'] === null
                || (int) $item['is_active'] !== 1
                || (float) $item['price'] < 0
                || (int) $item['quantity'] < 1
            ) {
                $cartReady = false;
                $cartHasUnavailableItems = true;
            }
        }

        if ($cartItems) {
            $totalQuery = $pdo->prepare(
                'SELECT COALESCE(
                    SUM(
                        CASE WHEN p.id IS NOT NULL AND p.is_active = 1 AND p.price >= 0
                             THEN p.price * ci.quantity
                             ELSE 0
                        END
                    ),
                    0.00
                 )
                 FROM cart_items AS ci
                 LEFT JOIN products AS p ON p.id = ci.product_id
                 WHERE ci.cart_id = :cart_id'
            );
            $totalQuery->execute(['cart_id' => (string) $cart['id']]);
            $cartTotal = (string) $totalQuery->fetchColumn();
        }
    }
} catch (PDOException $exception) {
    error_log('Customer checkout query failed: ' . $exception->getMessage());
    $pageError = 'We could not load your checkout details right now. Please try again later.';
    $cartReady = false;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Review your MGA SweetSync cart and delivery details.">
    <title>Checkout | MGA SweetSync</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .checkout-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 9%, rgba(247, 220, 226, 0.58), transparent 25%),
                var(--cream);
        }

        .checkout-page .container {
            width: min(1120px, calc(100% - 48px));
        }

        .checkout-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .checkout-navigation {
            min-height: 78px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .checkout-brand {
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

        .checkout-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .checkout-nav-links {
            display: flex;
            align-items: center;
            gap: clamp(14px, 2vw, 27px);
            list-style: none;
        }

        .checkout-nav-links a {
            color: var(--cocoa);
            font-size: 0.75rem;
            font-weight: 700;
            letter-spacing: 0.07em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .checkout-nav-links a:hover,
        .checkout-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .checkout-logout {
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

        .checkout-logout:hover,
        .checkout-logout:focus-visible {
            background: var(--rose-dark);
            color: var(--white);
        }

        .checkout-main {
            padding-top: 43px;
            padding-bottom: 70px;
        }

        .checkout-heading {
            margin-bottom: 25px;
        }

        .checkout-eyebrow {
            color: var(--rose-dark);
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.2em;
            text-transform: uppercase;
        }

        .checkout-heading h1 {
            margin: 6px 0 5px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2.35rem, 5vw, 3.5rem);
            font-weight: 400;
            letter-spacing: -0.035em;
        }

        .checkout-heading p:last-child {
            color: var(--cocoa);
            font-size: 0.92rem;
        }

        .checkout-notice,
        .checkout-errors,
        .checkout-blocked {
            margin-bottom: 20px;
            padding: 15px 18px;
            border: 1px solid #e8bbc3;
            border-radius: 13px;
            background: #fff3f4;
            color: #752f40;
        }

        .checkout-notice.success {
            border-color: #c8dfc7;
            background: #f2faf1;
            color: #315d34;
        }

        .checkout-errors ul {
            margin-left: 20px;
        }

        .checkout-layout {
            display: grid;
            grid-template-columns: minmax(0, 1.12fr) minmax(300px, 0.88fr);
            align-items: start;
            gap: 22px;
        }

        .checkout-panel {
            min-width: 0;
            padding: clamp(19px, 3vw, 28px);
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 18px;
            background: rgba(255, 254, 254, 0.93);
            box-shadow: 0 11px 30px rgba(106, 57, 68, 0.06);
        }

        .checkout-panel h2 {
            margin-bottom: 15px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.6rem;
            font-weight: 400;
        }

        .customer-summary {
            display: grid;
            gap: 11px;
            margin-bottom: 25px;
            padding: 15px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 12px;
            background: #fff8f5;
        }

        .customer-detail {
            min-width: 0;
        }

        .customer-detail dt {
            color: var(--rose-dark);
            font-size: 0.66rem;
            font-weight: 700;
            letter-spacing: 0.12em;
            text-transform: uppercase;
        }

        .customer-detail dd {
            color: var(--chocolate);
            font-size: 0.88rem;
            overflow-wrap: anywhere;
        }

        .address-fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }

        .address-field {
            min-width: 0;
        }

        .address-field.full-width {
            grid-column: 1 / -1;
        }

        .address-field label {
            display: block;
            margin-bottom: 6px;
            color: var(--chocolate);
            font-size: 0.76rem;
            font-weight: 700;
        }

        .address-field input {
            width: 100%;
            min-height: 45px;
            padding: 10px 12px;
            border: 1px solid #ead9d7;
            border-radius: 9px;
            outline: none;
            background: #fffdfb;
            color: var(--chocolate);
            font: inherit;
            font-size: 0.87rem;
        }

        .address-field input:focus {
            border-color: var(--rose);
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.15);
        }

        .checkout-items {
            display: grid;
            gap: 14px;
        }

        .checkout-item {
            display: grid;
            grid-template-columns: 76px minmax(0, 1fr);
            gap: 12px;
            padding-bottom: 14px;
            border-bottom: 1px solid rgba(142, 70, 88, 0.1);
        }

        .checkout-item:last-child {
            padding-bottom: 0;
            border-bottom: 0;
        }

        .checkout-item-image {
            position: relative;
            width: 76px;
            height: 76px;
            overflow: hidden;
            border-radius: 10px;
            background: linear-gradient(135deg, #fff4f1, var(--pink));
        }

        .checkout-item-image img {
            width: 100%;
            height: 100%;
            display: block;
            object-fit: cover;
        }

        .checkout-image-fallback {
            width: 100%;
            height: 100%;
            display: grid;
            align-content: center;
            justify-items: center;
            color: var(--rose-dark);
            font-family: var(--serif);
            font-size: 1.8rem;
        }

        .checkout-image-fallback[hidden] {
            display: none;
        }

        .checkout-item-info h3 {
            margin-bottom: 3px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.05rem;
            font-weight: 400;
            overflow-wrap: anywhere;
        }

        .checkout-item-info p {
            color: var(--cocoa);
            font-size: 0.76rem;
        }

        .checkout-item-subtotal {
            margin-top: 4px;
            color: var(--chocolate) !important;
            font-weight: 700;
        }

        .checkout-grand-total {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 18px;
            padding-top: 15px;
            border-top: 1px solid rgba(142, 70, 88, 0.16);
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.28rem;
            font-weight: 700;
        }

        .checkout-empty {
            padding: 22px 16px;
            border: 1px solid rgba(142, 70, 88, 0.13);
            border-radius: 12px;
            background: #fff8f5;
            color: var(--cocoa);
            text-align: center;
        }

        .checkout-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 20px;
        }

        .checkout-button,
        .checkout-link {
            display: inline-flex;
            min-height: 44px;
            align-items: center;
            justify-content: center;
            padding: 10px 17px;
            border: 1px solid var(--chocolate);
            border-radius: 999px;
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
            font: inherit;
            font-size: 0.74rem;
            font-weight: 700;
            text-decoration: none;
        }

        .checkout-button:disabled {
            border-color: #cdbdb7;
            background: #cdbdb7;
            cursor: not-allowed;
        }

        .checkout-link {
            border-color: rgba(142, 70, 88, 0.25);
            background: transparent;
            color: var(--rose-dark);
        }

        .checkout-button:not(:disabled):hover,
        .checkout-button:not(:disabled):focus-visible {
            border-color: var(--rose-dark);
            background: var(--rose-dark);
        }

        .checkout-link:hover,
        .checkout-link:focus-visible {
            border-color: var(--rose-dark);
            background: var(--rose-dark);
            color: var(--white);
        }

        .checkout-footnote {
            margin-top: 13px;
            color: var(--cocoa);
            font-size: 0.74rem;
        }

        .checkout-footer {
            padding: 21px 0;
            border-top: 1px solid rgba(142, 70, 88, 0.12);
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 850px) {
            .checkout-layout {
                grid-template-columns: minmax(0, 1fr);
            }
        }

        @media (max-width: 700px) {
            .checkout-navigation {
                flex-wrap: wrap;
                justify-content: space-between;
                gap: 13px;
            }

            .checkout-navigation nav {
                order: 3;
                width: 100%;
            }

            .checkout-nav-links {
                flex-wrap: wrap;
                gap: 10px 17px;
            }

            .checkout-nav-links a {
                font-size: 0.69rem;
            }
        }

        @media (max-width: 560px) {
            .checkout-page .container {
                width: min(1120px, calc(100% - 32px));
            }

            .checkout-navigation {
                gap: 11px;
            }

            .checkout-brand {
                gap: 7px;
                font-size: 1.08rem;
            }

            .checkout-logout {
                min-height: 36px;
                padding: 7px 10px;
                font-size: 0.64rem;
            }

            .checkout-main {
                padding-top: 32px;
                padding-bottom: 48px;
            }

            .checkout-panel {
                padding: 17px;
            }

            .address-fields {
                grid-template-columns: minmax(0, 1fr);
                gap: 12px;
            }

            .address-field.full-width {
                grid-column: auto;
            }

            .checkout-actions {
                flex-direction: column;
                align-items: stretch;
            }

            .checkout-button,
            .checkout-link {
                width: 100%;
            }
        }
    </style>
</head>
<body>
    <div class="checkout-page">
        <header class="checkout-header">
            <div class="container checkout-navigation">
                <a class="checkout-brand" href="../index.php" aria-label="MGA SweetSync homepage">
                    <span class="checkout-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync</span>
                </a>
                <nav aria-label="Customer navigation">
                    <ul class="checkout-nav-links">
                        <li><a href="cart.php">My Cart</a></li>
                        <li><a href="products.php">Products</a></li>
                        <li><a href="dashboard.php">Dashboard</a></li>
                    </ul>
                </nav>
                <?php if ($logoutToken !== ''): ?>
                    <form method="post" action="../logout.php">
                        <input type="hidden" name="csrf_token" value="<?php echo customer_checkout_escape($logoutToken); ?>">
                        <button class="checkout-logout" type="submit">Secure Logout</button>
                    </form>
                <?php else: ?>
                    <span class="checkout-logout" role="status">Sign in again to log out safely</span>
                <?php endif; ?>
            </div>
        </header>

        <main class="container checkout-main">
            <section class="checkout-heading" aria-labelledby="checkout-title">
                <p class="checkout-eyebrow">One step closer to something sweet</p>
                <h1 id="checkout-title">Delivery Details</h1>
                <p>Review your treats and enter where you would like them delivered.</p>
            </section>

            <?php if ($errors): ?>
                <div class="checkout-errors" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo customer_checkout_escape($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($pageError !== ''): ?>
                <p class="checkout-blocked" role="alert"><?php echo customer_checkout_escape($pageError); ?></p>
            <?php endif; ?>

            <?php if ($cartHasUnavailableItems && $pageError === ''): ?>
                <p class="checkout-blocked" role="alert">
                    Your cart contains an unavailable or invalid product. Return to your cart to remove it before continuing.
                </p>
            <?php elseif (!$cartReady && $pageError === ''): ?>
                <p class="checkout-blocked" role="status">
                    Your cart is empty. Add an available treat before continuing to checkout.
                </p>
            <?php endif; ?>

            <div class="checkout-layout">
                <section class="checkout-panel" aria-labelledby="delivery-title">
                    <h2 id="delivery-title">Customer &amp; Delivery</h2>
                    <?php if ($customerRecord): ?>
                        <dl class="customer-summary">
                            <div class="customer-detail">
                                <dt>Name</dt>
                                <dd><?php echo customer_checkout_escape($customerRecord['name']); ?></dd>
                            </div>
                            <div class="customer-detail">
                                <dt>Email</dt>
                                <dd><?php echo customer_checkout_escape($customerRecord['email']); ?></dd>
                            </div>
                            <div class="customer-detail">
                                <dt>Mobile number</dt>
                                <dd><?php echo $customerRecord['phone'] !== null && $customerRecord['phone'] !== ''
                                    ? customer_checkout_escape($customerRecord['phone'])
                                    : 'Not provided'; ?></dd>
                            </div>
                        </dl>
                    <?php endif; ?>

                    <form method="post" action="place-order.php" novalidate>
                        <input type="hidden" name="csrf_token" value="<?php echo customer_checkout_escape($checkoutCsrfToken); ?>">
                        <input type="hidden" name="submission_token" value="<?php echo customer_checkout_escape($checkoutSubmissionToken); ?>">
                        <div class="address-fields">
                            <div class="address-field full-width">
                                <label for="house-building">House/Building</label>
                                <input id="house-building" name="house_building" type="text" maxlength="120" autocomplete="address-line1" required value="<?php echo customer_checkout_escape($address['house_building']); ?>">
                            </div>
                            <div class="address-field full-width">
                                <label for="street-area">Street/Area</label>
                                <input id="street-area" name="street_area" type="text" maxlength="160" autocomplete="address-line2" required value="<?php echo customer_checkout_escape($address['street_area']); ?>">
                            </div>
                            <div class="address-field">
                                <label for="city">City</label>
                                <input id="city" name="city" type="text" maxlength="100" autocomplete="address-level2" required value="<?php echo customer_checkout_escape($address['city']); ?>">
                            </div>
                            <div class="address-field">
                                <label for="state">State</label>
                                <input id="state" name="state" type="text" maxlength="100" autocomplete="address-level1" required value="<?php echo customer_checkout_escape($address['state']); ?>">
                            </div>
                            <div class="address-field">
                                <label for="pin-code">PIN code</label>
                                <input id="pin-code" name="pin_code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="postal-code" required value="<?php echo customer_checkout_escape($address['pin_code']); ?>">
                            </div>
                        </div>
                        <div class="checkout-actions">
                            <button class="checkout-button" type="submit" <?php echo !$cartReady || $pageError !== '' || $checkoutCsrfToken === '' ? 'disabled' : ''; ?>>
                                Place Order
                            </button>
                            <a class="checkout-link" href="cart.php">Return to Cart</a>
                            <a class="checkout-link" href="products.php">Continue Shopping</a>
                        </div>
                        <p class="checkout-footnote">Payment is not collected in this step. Your order will be saved as pending.</p>
                    </form>
                </section>

                <aside class="checkout-panel" aria-labelledby="order-summary-title">
                    <h2 id="order-summary-title">Your Order Summary</h2>
                    <?php if ($cartItems): ?>
                        <div class="checkout-items">
                            <?php foreach ($cartItems as $item): ?>
                                <?php
                                $itemIsValid = $item['available_product_id'] !== null
                                    && (int) $item['is_active'] === 1
                                    && (float) $item['price'] >= 0
                                    && (int) $item['quantity'] > 0;
                                $imageSource = $itemIsValid ? customer_checkout_image_src($item['image']) : '';
                                ?>
                                <article class="checkout-item">
                                    <div class="checkout-item-image">
                                        <?php if ($imageSource !== ''): ?>
                                            <img src="<?php echo customer_checkout_escape($imageSource); ?>" alt="<?php echo customer_checkout_escape($item['product_name']); ?>" loading="lazy" width="152" height="152">
                                            <span class="checkout-image-fallback" hidden aria-hidden="true">&#10047;</span>
                                        <?php else: ?>
                                            <span class="checkout-image-fallback" role="img" aria-label="Product image unavailable">&#10047;</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="checkout-item-info">
                                        <h3><?php echo $itemIsValid ? customer_checkout_escape($item['product_name']) : 'Unavailable product'; ?></h3>
                                        <?php if ($itemIsValid): ?>
                                            <p>Unit price: &#8377;<?php echo customer_checkout_money($item['price']); ?></p>
                                            <p>Quantity: <?php echo (int) $item['quantity']; ?></p>
                                            <p class="checkout-item-subtotal">Subtotal: &#8377;<?php echo customer_checkout_money($item['subtotal']); ?></p>
                                        <?php else: ?>
                                            <p>This item is unavailable. Remove it from your cart to continue.</p>
                                        <?php endif; ?>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                        <p class="checkout-grand-total">
                            <span>Grand total</span>
                            <span>&#8377;<?php echo customer_checkout_money($cartTotal); ?></span>
                        </p>
                    <?php else: ?>
                        <p class="checkout-empty">Your cart is empty. Add available products to see your order summary.</p>
                    <?php endif; ?>
                </aside>
            </div>
        </main>

        <footer class="checkout-footer">
            <div class="container">
                <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
            </div>
        </footer>
    </div>
    <script>
        (function () {
            document.querySelectorAll('.checkout-item-image img').forEach(function (image) {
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
