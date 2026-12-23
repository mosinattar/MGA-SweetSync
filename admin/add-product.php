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

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('This request method is not supported.');
}

$admin = current_user();
if ($admin === null) {
    http_response_code(403);
    exit('You do not have permission to access this page.');
}

function admin_add_product_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_add_product_text_length($value)
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    $length = preg_match_all('/./us', $value, $matches);
    return $length === false ? strlen($value) : $length;
}

function admin_add_product_normalize_category_id($value)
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

function admin_add_product_normalize_price($value)
{
    if (
        !is_string($value)
        || strlen($value) > 11
        || !preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', $value, $matches)
    ) {
        return null;
    }

    $wholePart = ltrim($matches[1], '0');
    $wholePart = $wholePart === '' ? '0' : $wholePart;
    if (
        strlen($wholePart) > 8
        || (strlen($wholePart) === 8 && strcmp($wholePart, '99999999') > 0)
    ) {
        return null;
    }

    $fractionalPart = isset($matches[2]) ? str_pad($matches[2], 2, '0') : '00';
    return $wholePart . '.' . $fractionalPart;
}

function admin_add_product_slug_base($name)
{
    $transliterated = function_exists('iconv')
        ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name)
        : false;
    $source = is_string($transliterated) && $transliterated !== ''
        ? $transliterated
        : $name;
    $slug = strtolower($source);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim((string) $slug, '-');

    return $slug === '' ? 'product' : substr($slug, 0, 180);
}

function admin_add_product_unique_slug(PDO $pdo, $baseSlug)
{
    for ($suffixNumber = 1; $suffixNumber <= 10000; $suffixNumber++) {
        $suffix = $suffixNumber === 1 ? '' : '-' . $suffixNumber;
        $availableBaseLength = 180 - strlen($suffix);
        $candidateBase = rtrim(substr($baseSlug, 0, $availableBaseLength), '-');
        $candidate = ($candidateBase !== '' ? $candidateBase : 'product') . $suffix;

        $slugQuery = $pdo->prepare(
            'SELECT id
             FROM products
             WHERE slug = :slug
             LIMIT 1'
        );
        $slugQuery->execute(['slug' => $candidate]);

        if ($slugQuery->fetchColumn() === false) {
            return $candidate;
        }
    }

    throw new RuntimeException('Unable to generate an available product slug.');
}

function admin_add_product_is_duplicate_slug(PDOException $exception)
{
    $errorInfo = $exception->errorInfo;

    return isset($errorInfo[1], $errorInfo[2])
        && (int) $errorInfo[1] === 1062
        && strpos((string) $errorInfo[2], 'uq_products_slug') !== false;
}

function admin_add_product_remove_new_image($absolutePath)
{
    if (is_string($absolutePath) && $absolutePath !== '' && is_file($absolutePath)) {
        if (!@unlink($absolutePath)) {
            error_log('Admin product image cleanup failed for a newly uploaded image.');
        }
    }
}

function admin_add_product_store_image($upload, &$relativePath, &$absolutePath, &$errorMessage)
{
    $relativePath = null;
    $absolutePath = null;
    $errorMessage = '';

    if (!is_array($upload) || !isset($upload['error']) || !is_int($upload['error'])) {
        $errorMessage = 'The selected image upload is invalid.';
        return false;
    }

    if ($upload['error'] === UPLOAD_ERR_NO_FILE) {
        return true;
    }

    if ($upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['error'] === UPLOAD_ERR_FORM_SIZE) {
        $errorMessage = 'The product image must not exceed 2 MB.';
        return false;
    }

    if ($upload['error'] !== UPLOAD_ERR_OK) {
        $errorMessage = 'The product image could not be uploaded. Please choose it again.';
        return false;
    }

    if (
        !isset($upload['tmp_name'])
        || !is_string($upload['tmp_name'])
        || !is_uploaded_file($upload['tmp_name'])
    ) {
        $errorMessage = 'The selected image upload is invalid.';
        return false;
    }

    $actualSize = @filesize($upload['tmp_name']);
    if (!is_int($actualSize) || $actualSize < 1) {
        $errorMessage = 'The selected image file is empty or unreadable.';
        return false;
    }
    if ($actualSize > 2 * 1024 * 1024) {
        $errorMessage = 'The product image must not exceed 2 MB.';
        return false;
    }

    if (!function_exists('finfo_open') || !function_exists('finfo_file')) {
        $errorMessage = 'Image validation is unavailable right now. Please try again later.';
        return false;
    }

    $fileInfo = @finfo_open(FILEINFO_MIME_TYPE);
    if ($fileInfo === false) {
        $errorMessage = 'Image validation is unavailable right now. Please try again later.';
        return false;
    }

    $mimeType = @finfo_file($fileInfo, $upload['tmp_name']);
    finfo_close($fileInfo);
    $imageInfo = @getimagesize($upload['tmp_name']);

    $extensionsByMimeType = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (
        !is_string($mimeType)
        || !isset($extensionsByMimeType[$mimeType])
        || !is_array($imageInfo)
        || !isset($imageInfo['mime'])
        || $imageInfo['mime'] !== $mimeType
    ) {
        $errorMessage = 'Upload a valid JPEG, PNG, or WebP image.';
        return false;
    }

    $projectRoot = realpath(__DIR__ . '/..');
    if ($projectRoot === false) {
        $errorMessage = 'Image storage is unavailable right now. Please try again later.';
        return false;
    }

    $uploadsRoot = realpath($projectRoot . DIRECTORY_SEPARATOR . 'uploads');
    $projectPrefix = rtrim($projectRoot, '\\/') . DIRECTORY_SEPARATOR;
    if (
        $uploadsRoot === false
        || stripos($uploadsRoot, $projectPrefix) !== 0
        || !is_file($uploadsRoot . DIRECTORY_SEPARATOR . '.htaccess')
    ) {
        $errorMessage = 'Secure image storage is unavailable right now. Please contact an administrator.';
        return false;
    }

    $productDirectory = $uploadsRoot . DIRECTORY_SEPARATOR . 'products';
    if (is_link($productDirectory)) {
        $errorMessage = 'Image storage is unavailable right now. Please try again later.';
        return false;
    }
    if (!is_dir($productDirectory) && !@mkdir($productDirectory, 0750) && !is_dir($productDirectory)) {
        $errorMessage = 'Image storage is unavailable right now. Please try again later.';
        return false;
    }

    $resolvedProductDirectory = realpath($productDirectory);
    $uploadsPrefix = rtrim($uploadsRoot, '\\/') . DIRECTORY_SEPARATOR;
    if (
        $resolvedProductDirectory === false
        || stripos($resolvedProductDirectory, $uploadsPrefix) !== 0
        || !is_file($uploadsRoot . DIRECTORY_SEPARATOR . '.htaccess')
    ) {
        $errorMessage = 'Secure image storage is unavailable right now. Please contact an administrator.';
        return false;
    }

    $extension = $extensionsByMimeType[$mimeType];
    for ($attempt = 0; $attempt < 5; $attempt++) {
        try {
            $fileName = bin2hex(random_bytes(16)) . '.' . $extension;
        } catch (Exception $exception) {
            error_log('Unable to generate a random product image filename.');
            $errorMessage = 'A secure image filename could not be generated. Please try again.';
            return false;
        }

        $destination = $resolvedProductDirectory . DIRECTORY_SEPARATOR . $fileName;
        $output = @fopen($destination, 'xb');
        if ($output === false) {
            if (file_exists($destination)) {
                continue;
            }
            $errorMessage = 'The product image could not be stored. Please try again later.';
            return false;
        }
        $absolutePath = $destination;

        $input = @fopen($upload['tmp_name'], 'rb');
        if ($input === false) {
            fclose($output);
            admin_add_product_remove_new_image($absolutePath);
            $absolutePath = null;
            $errorMessage = 'The selected image could not be read. Please choose it again.';
            return false;
        }

        $copiedBytes = stream_copy_to_stream($input, $output, 2 * 1024 * 1024 + 1);
        fclose($input);
        fclose($output);

        if ($copiedBytes !== $actualSize || $copiedBytes > 2 * 1024 * 1024) {
            admin_add_product_remove_new_image($absolutePath);
            $absolutePath = null;
            $errorMessage = 'The product image could not be stored safely. Please try again.';
            return false;
        }

        $relativePath = 'uploads/products/' . $fileName;
        return true;
    }

    $errorMessage = 'A unique image filename could not be generated. Please try again.';
    return false;
}

$csrfToken = app_csrf_token();
if ($csrfToken === '') {
    http_response_code(500);
    exit('Unable to prepare a secure form. Please try again.');
}

$name = '';
$categoryInput = '';
$priceInput = '';
$description = '';
$status = '1';
$formError = '';
$pageError = '';
$activeCategories = [];
$uploadedImagePath = null;
$uploadedImageAbsolutePath = null;
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$csrfValid = true;

if ($isPost) {
    $submittedCsrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : '';
    if (!app_validate_csrf_token($submittedCsrfToken)) {
        http_response_code(403);
        $csrfValid = false;
        $formError = 'Your request could not be verified. Refresh the page and try again.';
    } else {
        $name = isset($_POST['name']) && is_string($_POST['name']) ? trim($_POST['name']) : '';
        $categoryInput = isset($_POST['category_id']) && is_string($_POST['category_id'])
            ? $_POST['category_id']
            : '';
        $priceInput = isset($_POST['price']) && is_string($_POST['price']) ? trim($_POST['price']) : '';
        $descriptionIsString = !isset($_POST['description']) || is_string($_POST['description']);
        $description = isset($_POST['description']) && is_string($_POST['description'])
            ? trim($_POST['description'])
            : '';
        $status = isset($_POST['is_active']) && is_string($_POST['is_active'])
            ? $_POST['is_active']
            : '';

        if ($name === '' || admin_add_product_text_length($name) > 150 || preg_match('//u', $name) !== 1) {
            $formError = 'Enter a valid product name of 150 characters or fewer.';
        }

        $categoryId = admin_add_product_normalize_category_id($categoryInput);
        if ($formError === '' && $categoryId === null) {
            $formError = 'Select a valid active product category.';
        } elseif ($categoryId !== null) {
            $categoryInput = $categoryId;
        }

        $normalizedPrice = admin_add_product_normalize_price($priceInput);
        if ($formError === '' && $normalizedPrice === null) {
            $formError = 'Enter a price from 0 to 99,999,999.99 with no more than two decimal places.';
        }

        if ($formError === '' && !$descriptionIsString) {
            $formError = 'Enter a valid product description.';
        } elseif (
            $formError === ''
            && (strlen($description) > 65535 || preg_match('//u', $description) !== 1)
        ) {
            $formError = 'Enter a valid description within the allowed length.';
        }

        if ($formError === '' && !in_array($status, ['0', '1'], true)) {
            $formError = 'Choose a valid product status.';
        }
    }
}

$saveAttempted = false;
try {
    require_once __DIR__ . '/../config/database.php';

    $categoriesQuery = $pdo->prepare(
        'SELECT id, name
         FROM categories
         WHERE is_active = :is_active
         ORDER BY name, id'
    );
    $categoriesQuery->execute(['is_active' => 1]);
    $activeCategories = $categoriesQuery->fetchAll();

    if ($isPost && $csrfValid && $formError === '') {
        $categoryIdIsActive = false;
        foreach ($activeCategories as $category) {
            if ((string) $category['id'] === $categoryId) {
                $categoryIdIsActive = true;
                break;
            }
        }
        if (!$categoryIdIsActive) {
            $formError = 'Select a category that is currently active.';
        }
    }

    if ($isPost && $csrfValid && $formError === '') {
        $imageUploadError = '';
        if (isset($_FILES['image'])) {
            $imageStored = admin_add_product_store_image(
                $_FILES['image'],
                $uploadedImagePath,
                $uploadedImageAbsolutePath,
                $imageUploadError
            );
            if (!$imageStored) {
                $formError = $imageUploadError;
            }
        }
    }

    if ($isPost && $csrfValid && $formError === '') {
        $saveAttempted = true;
        $pdo->beginTransaction();

        $activeCategoryQuery = $pdo->prepare(
            'SELECT id
             FROM categories
             WHERE id = :category_id
               AND is_active = :is_active
             LIMIT 1
             FOR UPDATE'
        );
        $activeCategoryQuery->execute([
            'category_id' => $categoryId,
            'is_active' => 1,
        ]);

        if ($activeCategoryQuery->fetchColumn() === false) {
            $pdo->rollBack();
            admin_add_product_remove_new_image($uploadedImageAbsolutePath);
            $uploadedImageAbsolutePath = null;
            $uploadedImagePath = null;
            $formError = 'That category is no longer active. Choose another active category.';
        } else {
            $baseSlug = admin_add_product_slug_base($name);
            $inserted = false;
            for ($attempt = 0; $attempt < 5 && !$inserted; $attempt++) {
                $slug = admin_add_product_unique_slug($pdo, $baseSlug);
                try {
                    $insertProduct = $pdo->prepare(
                        'INSERT INTO products (
                            category_id, name, slug, description, price, image, is_active
                         ) VALUES (
                            :category_id, :name, :slug, :description, :price, :image, :is_active
                         )'
                    );
                    $insertProduct->execute([
                        'category_id' => $categoryId,
                        'name' => $name,
                        'slug' => $slug,
                        'description' => $description === '' ? null : $description,
                        'price' => $normalizedPrice,
                        'image' => $uploadedImagePath,
                        'is_active' => (int) $status,
                    ]);
                    $inserted = true;
                } catch (PDOException $exception) {
                    if (!admin_add_product_is_duplicate_slug($exception) || $attempt === 4) {
                        throw $exception;
                    }
                }
            }

            if (!$inserted) {
                throw new RuntimeException('Unable to generate an available product slug.');
            }

            $pdo->commit();
            $uploadedImageAbsolutePath = null;
            $_SESSION['admin_products_notice'] = [
                'type' => 'success',
                'message' => 'Product added successfully.',
            ];
            header('Location: products.php', true, 303);
            exit;
        }
    }
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    admin_add_product_remove_new_image($uploadedImageAbsolutePath);
    $uploadedImageAbsolutePath = null;
    $uploadedImagePath = null;
    error_log('Admin product creation database operation failed: ' . $exception->getMessage());

    if (admin_add_product_is_duplicate_slug($exception)) {
        $formError = 'A unique product slug could not be created. Try a slightly different product name.';
    } elseif ($saveAttempted) {
        $formError = 'We could not save this product right now. Please try again later.';
    } else {
        $pageError = 'We could not load active categories right now. Please try again later.';
    }
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    admin_add_product_remove_new_image($uploadedImageAbsolutePath);
    $uploadedImageAbsolutePath = null;
    $uploadedImagePath = null;
    error_log('Admin product creation failed: ' . $exception->getMessage());
    $formError = 'A unique product slug could not be created. Try a slightly different product name.';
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
    <meta name="description" content="Add a product to the MGA SweetSync catalog.">
    <title>Add Product | MGA SweetSync Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .admin-add-product-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .admin-add-product-container {
            width: min(960px, calc(100% - 48px));
            margin: 0 auto;
        }

        .admin-add-product-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .admin-add-product-nav {
            min-height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .admin-add-product-brand {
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

        .admin-add-product-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .admin-add-product-nav-links {
            display: flex;
            align-items: center;
            gap: clamp(12px, 2vw, 24px);
            list-style: none;
        }

        .admin-add-product-nav-links a {
            color: var(--cocoa);
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.045em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .admin-add-product-nav-links a:hover,
        .admin-add-product-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .admin-add-product-logout {
            min-height: 39px;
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

        .admin-add-product-main {
            padding-top: clamp(32px, 5vw, 58px);
            padding-bottom: 58px;
        }

        .admin-add-product-heading {
            margin-bottom: 24px;
        }

        .admin-add-product-eyebrow {
            margin-bottom: 6px;
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .admin-add-product-heading h1 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 400;
            line-height: 1.1;
        }

        .admin-add-product-heading p:last-child {
            margin-top: 8px;
            color: var(--cocoa);
        }

        .admin-add-product-card {
            padding: clamp(20px, 4vw, 34px);
            border: 1px solid rgba(142, 70, 88, 0.09);
            border-radius: 18px;
            background: rgba(255, 254, 254, 0.94);
            box-shadow: var(--shadow);
        }

        .admin-add-product-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .admin-add-product-field {
            min-width: 0;
        }

        .admin-add-product-field-wide {
            grid-column: 1 / -1;
        }

        .admin-add-product-field label {
            display: block;
            margin-bottom: 7px;
            color: var(--chocolate);
            font-size: 0.78rem;
            font-weight: 700;
        }

        .admin-add-product-field input,
        .admin-add-product-field select,
        .admin-add-product-field textarea {
            width: 100%;
            min-height: 45px;
            padding: 10px 12px;
            border: 1px solid #ead9d7;
            border-radius: 9px;
            background: #fffdfb;
            color: var(--chocolate);
            font: inherit;
            font-size: 0.87rem;
        }

        .admin-add-product-field textarea {
            min-height: 120px;
            resize: vertical;
        }

        .admin-add-product-field input:focus,
        .admin-add-product-field select:focus,
        .admin-add-product-field textarea:focus {
            border-color: var(--rose);
            outline: none;
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.12);
        }

        .admin-add-product-help {
            margin-top: 6px;
            color: var(--cocoa);
            font-size: 0.74rem;
        }

        .admin-add-product-message {
            margin-bottom: 18px;
            padding: 14px 16px;
            border: 1px solid #e8bbc3;
            border-radius: 12px;
            background: #fff3f4;
            color: #752f40;
            font-size: 0.87rem;
            overflow-wrap: anywhere;
        }

        .admin-add-product-notice {
            margin-bottom: 18px;
            padding: 14px 16px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 12px;
            background: var(--cream);
            color: var(--cocoa);
            font-size: 0.87rem;
        }

        .admin-add-product-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 12px;
            margin-top: 22px;
        }

        .admin-add-product-save,
        .admin-add-product-cancel {
            min-height: 43px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 18px;
            border-radius: 999px;
            font: inherit;
            font-size: 0.76rem;
            font-weight: 700;
            text-decoration: none;
        }

        .admin-add-product-save {
            border: 0;
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
        }

        .admin-add-product-save:hover,
        .admin-add-product-save:focus-visible {
            background: var(--rose-dark);
        }

        .admin-add-product-save:disabled {
            cursor: not-allowed;
            opacity: 0.6;
        }

        .admin-add-product-cancel {
            border: 1px solid rgba(142, 70, 88, 0.25);
            background: transparent;
            color: var(--rose-dark);
        }

        .admin-add-product-footer {
            padding-bottom: 28px;
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 760px) {
            .admin-add-product-nav {
                align-items: flex-start;
                flex-direction: column;
            }

            .admin-add-product-nav-links {
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
            }
        }

        @media (max-width: 560px) {
            .admin-add-product-container {
                width: min(100% - 28px, 960px);
            }

            .admin-add-product-grid {
                grid-template-columns: minmax(0, 1fr);
            }

            .admin-add-product-field-wide {
                grid-column: auto;
            }
        }
    </style>
</head>
<body>
    <div class="admin-add-product-page">
        <header class="admin-add-product-header">
            <nav class="admin-add-product-container admin-add-product-nav" aria-label="Admin navigation">
                <a class="admin-add-product-brand" href="dashboard.php" aria-label="MGA SweetSync admin dashboard">
                    <span class="admin-add-product-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync Admin</span>
                </a>
                <ul class="admin-add-product-nav-links">
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="products.php">Products</a></li>
                    <li>
                        <?php if ($logoutToken !== ''): ?>
                            <form method="post" action="../logout.php">
                                <input type="hidden" name="csrf_token" value="<?php echo admin_add_product_escape($logoutToken); ?>">
                                <button class="admin-add-product-logout" type="submit">Secure Logout</button>
                            </form>
                        <?php else: ?>
                            <span class="admin-add-product-notice">Logout is unavailable; please sign in again.</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="admin-add-product-container admin-add-product-main">
            <header class="admin-add-product-heading">
                <p class="admin-add-product-eyebrow">Bakery administration</p>
                <h1>Add New Product</h1>
                <p>Welcome, <?php echo admin_add_product_escape($adminName); ?>. Add a treat to your catalog.</p>
            </header>

            <?php if ($pageError !== ''): ?>
                <p class="admin-add-product-message" role="alert"><?php echo admin_add_product_escape($pageError); ?></p>
            <?php elseif ($formError !== ''): ?>
                <p class="admin-add-product-message" role="alert"><?php echo admin_add_product_escape($formError); ?></p>
            <?php endif; ?>

            <?php if ($pageError === ''): ?>
                <section class="admin-add-product-card" aria-label="New product details">
                    <?php if (!$activeCategories): ?>
                        <p class="admin-add-product-notice" role="status">There are no active categories. Activate or create a category before adding a product.</p>
                    <?php endif; ?>
                    <form method="post" action="add-product.php" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?php echo admin_add_product_escape($csrfToken); ?>">
                        <div class="admin-add-product-grid">
                            <div class="admin-add-product-field">
                                <label for="product-name">Product Name</label>
                                <input
                                    id="product-name"
                                    name="name"
                                    type="text"
                                    maxlength="150"
                                    required
                                    value="<?php echo admin_add_product_escape($name); ?>"
                                >
                            </div>
                            <div class="admin-add-product-field">
                                <label for="product-category">Category</label>
                                <select id="product-category" name="category_id" required>
                                    <option value="">Select an active category</option>
                                    <?php foreach ($activeCategories as $category): ?>
                                        <option
                                            value="<?php echo admin_add_product_escape($category['id']); ?>"
                                            <?php echo $categoryInput === (string) $category['id'] ? 'selected' : ''; ?>
                                        ><?php echo admin_add_product_escape($category['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="admin-add-product-field">
                                <label for="product-price">Price (INR)</label>
                                <input
                                    id="product-price"
                                    name="price"
                                    type="number"
                                    min="0"
                                    max="99999999.99"
                                    step="0.01"
                                    inputmode="decimal"
                                    required
                                    value="<?php echo admin_add_product_escape($priceInput); ?>"
                                >
                                <p class="admin-add-product-help">Enter up to two decimal places; maximum &#8377;99,999,999.99.</p>
                            </div>
                            <div class="admin-add-product-field">
                                <label for="product-status">Status</label>
                                <select id="product-status" name="is_active" required>
                                    <option value="1"<?php echo $status === '1' ? ' selected' : ''; ?>>Active</option>
                                    <option value="0"<?php echo $status === '0' ? ' selected' : ''; ?>>Inactive</option>
                                </select>
                            </div>
                            <div class="admin-add-product-field admin-add-product-field-wide">
                                <label for="product-description">Description (optional)</label>
                                <textarea id="product-description" name="description" maxlength="65535"><?php echo admin_add_product_escape($description); ?></textarea>
                            </div>
                            <div class="admin-add-product-field admin-add-product-field-wide">
                                <label for="product-image">Product Image (optional)</label>
                                <input
                                    id="product-image"
                                    name="image"
                                    type="file"
                                    accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                                >
                                <p class="admin-add-product-help">JPEG, PNG, or WebP only. Maximum file size: 2 MB.</p>
                            </div>
                        </div>
                        <div class="admin-add-product-actions">
                            <button class="admin-add-product-save" type="submit"<?php echo !$activeCategories ? ' disabled' : ''; ?>>Save Product</button>
                            <a class="admin-add-product-cancel" href="products.php">Cancel</a>
                        </div>
                    </form>
                </section>
            <?php endif; ?>
        </main>

        <footer class="admin-add-product-container admin-add-product-footer">
            <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
        </footer>
    </div>
</body>
</html>
