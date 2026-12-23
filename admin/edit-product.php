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

function admin_edit_product_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_edit_product_text_length($value)
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    $length = preg_match_all('/./us', $value, $matches);
    return $length === false ? strlen($value) : $length;
}

function admin_edit_product_normalize_id($value)
{
    if (!is_string($value) || strlen($value) > 20 || !preg_match('/\A[0-9]+\z/', $value)) {
        return null;
    }

    $normalized = ltrim($value, '0');
    if (
        $normalized === ''
        || (strlen($normalized) === 20 && strcmp($normalized, '18446744073709551615') > 0)
    ) {
        return null;
    }

    return $normalized;
}

function admin_edit_product_normalize_category_id($value)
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

function admin_edit_product_normalize_price($value)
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
    if (strlen($wholePart) > 8) {
        return null;
    }

    $fractionalPart = isset($matches[2]) ? str_pad($matches[2], 2, '0') : '00';
    return $wholePart . '.' . $fractionalPart;
}

function admin_edit_product_slug_base($name)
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

function admin_edit_product_unique_slug(PDO $pdo, $baseSlug, $productId)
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
               AND id <> :product_id
             LIMIT 1
             FOR UPDATE'
        );
        $slugQuery->execute([
            'slug' => $candidate,
            'product_id' => $productId,
        ]);

        if ($slugQuery->fetchColumn() === false) {
            return $candidate;
        }
    }

    throw new RuntimeException('Unable to generate an available product slug.');
}

function admin_edit_product_is_duplicate_slug(PDOException $exception)
{
    $errorInfo = $exception->errorInfo;

    return isset($errorInfo[1], $errorInfo[2])
        && (int) $errorInfo[1] === 1062
        && strpos((string) $errorInfo[2], 'uq_products_slug') !== false;
}

function admin_edit_product_resolve_image_src($imagePath)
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

    $segments = explode('/', $relativePath);
    foreach ($segments as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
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

    return '../' . implode('/', array_map('rawurlencode', $segments));
}

function admin_edit_product_managed_image_path($imagePath)
{
    if (
        !is_string($imagePath)
        || !preg_match('/\Auploads\/products\/[a-f0-9]{32}\.(?:jpg|png|webp)\z/i', $imagePath)
    ) {
        return null;
    }

    $projectRoot = realpath(__DIR__ . '/..');
    if ($projectRoot === false) {
        return null;
    }

    $uploadsRoot = realpath($projectRoot . DIRECTORY_SEPARATOR . 'uploads');
    if ($uploadsRoot === false || is_link($projectRoot . DIRECTORY_SEPARATOR . 'uploads')) {
        return null;
    }

    $productDirectoryPath = $uploadsRoot . DIRECTORY_SEPARATOR . 'products';
    if (is_link($productDirectoryPath)) {
        return null;
    }

    $productDirectory = realpath($productDirectoryPath);
    if ($productDirectory === false) {
        return null;
    }

    $uploadsPrefix = rtrim($uploadsRoot, '\\/') . DIRECTORY_SEPARATOR;
    if (stripos($productDirectory, $uploadsPrefix) !== 0) {
        return null;
    }

    $fileName = substr($imagePath, strlen('uploads/products/'));
    $absolutePath = $productDirectory . DIRECTORY_SEPARATOR . $fileName;
    if (is_link($absolutePath)) {
        return null;
    }

    $resolvedFile = realpath($absolutePath);
    if (
        $resolvedFile === false
        || !is_file($resolvedFile)
        || strcasecmp(dirname($resolvedFile), $productDirectory) !== 0
    ) {
        return null;
    }

    return $resolvedFile;
}

function admin_edit_product_delete_old_image_if_unused(PDO $pdo, $imagePath, $productId)
{
    $absolutePath = admin_edit_product_managed_image_path($imagePath);
    if ($absolutePath === null) {
        return;
    }

    $referenceQuery = $pdo->prepare(
        'SELECT COUNT(*)
         FROM products
         WHERE image = :image
           AND id <> :product_id'
    );
    $referenceQuery->execute([
        'image' => $imagePath,
        'product_id' => $productId,
    ]);

    if ((int) $referenceQuery->fetchColumn() === 0 && !@unlink($absolutePath)) {
        error_log('Admin product old image cleanup failed.');
    }
}

function admin_edit_product_store_image($upload, &$relativePath, &$absolutePath, &$errorMessage)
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

    $uploadsPath = $projectRoot . DIRECTORY_SEPARATOR . 'uploads';
    if (is_link($uploadsPath)) {
        $errorMessage = 'Image storage is unavailable right now. Please try again later.';
        return false;
    }

    $uploadsRoot = realpath($uploadsPath);
    $projectPrefix = rtrim($projectRoot, '\\/') . DIRECTORY_SEPARATOR;
    if (
        $uploadsRoot === false
        || stripos($uploadsRoot, $projectPrefix) !== 0
        || !is_file($uploadsRoot . DIRECTORY_SEPARATOR . '.htaccess')
    ) {
        $errorMessage = 'Secure image storage is unavailable right now. Please contact an administrator.';
        return false;
    }

    $productDirectoryPath = $uploadsRoot . DIRECTORY_SEPARATOR . 'products';
    if (is_link($productDirectoryPath)) {
        $errorMessage = 'Image storage is unavailable right now. Please try again later.';
        return false;
    }
    if (
        !is_dir($productDirectoryPath)
        && !@mkdir($productDirectoryPath, 0750)
        && !is_dir($productDirectoryPath)
    ) {
        $errorMessage = 'Image storage is unavailable right now. Please try again later.';
        return false;
    }

    $productDirectory = realpath($productDirectoryPath);
    $uploadsPrefix = rtrim($uploadsRoot, '\\/') . DIRECTORY_SEPARATOR;
    if (
        $productDirectory === false
        || stripos($productDirectory, $uploadsPrefix) !== 0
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
            error_log('Unable to generate a random replacement product image filename.');
            $errorMessage = 'A secure image filename could not be generated. Please try again.';
            return false;
        }

        $destination = $productDirectory . DIRECTORY_SEPARATOR . $fileName;
        $output = @fopen($destination, 'xb');
        if ($output === false) {
            if (file_exists($destination)) {
                continue;
            }
            $errorMessage = 'The replacement image could not be stored. Please try again later.';
            return false;
        }
        $absolutePath = $destination;

        $input = @fopen($upload['tmp_name'], 'rb');
        if ($input === false) {
            fclose($output);
            if (!@unlink($absolutePath)) {
                error_log('Admin product temporary image cleanup failed.');
            }
            $absolutePath = null;
            $errorMessage = 'The selected image could not be read. Please choose it again.';
            return false;
        }

        $copiedBytes = stream_copy_to_stream($input, $output, 2 * 1024 * 1024 + 1);
        fclose($input);
        fclose($output);

        if ($copiedBytes !== $actualSize || $copiedBytes > 2 * 1024 * 1024) {
            if (!@unlink($absolutePath)) {
                error_log('Admin product temporary image cleanup failed.');
            }
            $absolutePath = null;
            $errorMessage = 'The replacement image could not be stored safely. Please try again.';
            return false;
        }

        $relativePath = 'uploads/products/' . $fileName;
        return true;
    }

    $errorMessage = 'A unique replacement image filename could not be generated. Please try again.';
    return false;
}

function admin_edit_product_remove_new_image($absolutePath)
{
    if (is_string($absolutePath) && $absolutePath !== '' && is_file($absolutePath)) {
        if (!@unlink($absolutePath)) {
            error_log('Admin product replacement image cleanup failed.');
        }
    }
}

$productId = isset($_GET['id']) ? admin_edit_product_normalize_id($_GET['id']) : null;
$pageError = '';
$formError = '';
$notFound = false;

if ($productId === null) {
    http_response_code(404);
    $pageError = 'This product could not be found. Return to the product list and choose a valid product.';
    $notFound = true;
}

$csrfToken = app_csrf_token();
if ($csrfToken === '') {
    http_response_code(500);
    exit('Unable to prepare a secure form. Please try again.');
}

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$csrfValid = true;
$submittedProductId = null;

if ($isPost && !$notFound) {
    $submittedCsrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : '';
    if (!app_validate_csrf_token($submittedCsrfToken)) {
        http_response_code(403);
        $csrfValid = false;
        $formError = 'Your request could not be verified. Refresh the page and try again.';
    } else {
        $submittedProductId = isset($_POST['product_id'])
            ? admin_edit_product_normalize_id($_POST['product_id'])
            : null;
        if ($submittedProductId === null || $submittedProductId !== $productId) {
            http_response_code(400);
            $csrfValid = false;
            $formError = 'The product request is invalid. Reload the product and try again.';
        }
    }
}

$product = null;
$categories = [];
$newImagePath = null;
$newImageAbsolutePath = null;
$name = '';
$categoryInput = '';
$priceInput = '';
$description = '';
$status = '1';
$normalizedPrice = null;
$saveAttempted = false;

if (!$notFound) {
    try {
        require_once __DIR__ . '/../config/database.php';

        $productQuery = $pdo->prepare(
            'SELECT p.id, p.category_id, p.name, p.slug, p.description, p.price,
                    p.image, p.is_active, p.created_at, p.updated_at,
                    c.name AS category_name, c.is_active AS category_is_active
             FROM products AS p
             INNER JOIN categories AS c ON c.id = p.category_id
             WHERE p.id = :product_id
             LIMIT 1'
        );
        $productQuery->execute(['product_id' => $productId]);
        $product = $productQuery->fetch();

        if (!$product) {
            http_response_code(404);
            $notFound = true;
            $pageError = 'This product could not be found. Return to the product list and choose a valid product.';
        } else {
            $categoriesQuery = $pdo->prepare(
                'SELECT id, name
                 FROM categories
                 WHERE is_active = :is_active
                 ORDER BY name, id'
            );
            $categoriesQuery->execute(['is_active' => 1]);
            $categories = $categoriesQuery->fetchAll();

            $name = $product['name'];
            $categoryInput = (string) $product['category_id'];
            $priceInput = (string) $product['price'];
            $description = $product['description'] === null ? '' : $product['description'];
            $status = (int) $product['is_active'] === 1 ? '1' : '0';

            if ($isPost && $csrfValid) {
                $name = isset($_POST['name']) && is_string($_POST['name']) ? trim($_POST['name']) : '';
                $categoryValue = isset($_POST['category_id']) && is_string($_POST['category_id'])
                    ? $_POST['category_id']
                    : '';
                $categoryId = admin_edit_product_normalize_category_id($categoryValue);
                $categoryInput = $categoryId === null ? $categoryValue : $categoryId;
                $priceInput = isset($_POST['price']) && is_string($_POST['price'])
                    ? trim($_POST['price'])
                    : '';
                $descriptionIsString = !isset($_POST['description']) || is_string($_POST['description']);
                $description = isset($_POST['description']) && is_string($_POST['description'])
                    ? trim($_POST['description'])
                    : '';
                $status = isset($_POST['is_active']) && is_string($_POST['is_active'])
                    ? $_POST['is_active']
                    : '';

                if (
                    $name === ''
                    || admin_edit_product_text_length($name) > 150
                    || preg_match('//u', $name) !== 1
                ) {
                    $formError = 'Enter a valid product name of 150 characters or fewer.';
                }

                if ($formError === '' && $categoryId === null) {
                    $formError = 'Select a valid product category.';
                }

                $normalizedPrice = admin_edit_product_normalize_price($priceInput);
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

                if ($formError === '') {
                    $imageError = '';
                    $upload = isset($_FILES['image']) ? $_FILES['image'] : [
                        'error' => UPLOAD_ERR_NO_FILE,
                    ];
                    $imageStored = admin_edit_product_store_image(
                        $upload,
                        $newImagePath,
                        $newImageAbsolutePath,
                        $imageError
                    );
                    if (!$imageStored) {
                        $formError = $imageError;
                    }
                }

                if ($formError === '') {
                    $saveAttempted = true;
                    $pdo->beginTransaction();

                    $lockedProductQuery = $pdo->prepare(
                        'SELECT id, category_id, name, slug, image
                         FROM products
                         WHERE id = :product_id
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $lockedProductQuery->execute(['product_id' => $productId]);
                    $lockedProduct = $lockedProductQuery->fetch();

                    if (!$lockedProduct) {
                        $pdo->rollBack();
                        admin_edit_product_remove_new_image($newImageAbsolutePath);
                        $newImageAbsolutePath = null;
                        $newImagePath = null;
                        $formError = 'This product could not be found. Return to the product list and try again.';
                    } else {
                        $categoryQuery = $pdo->prepare(
                            'SELECT id, is_active
                             FROM categories
                             WHERE id = :category_id
                             LIMIT 1
                             FOR UPDATE'
                        );
                        $categoryQuery->execute(['category_id' => $categoryId]);
                        $selectedCategory = $categoryQuery->fetch();
                        $isCurrentCategory = $selectedCategory
                            && (string) $selectedCategory['id'] === (string) $lockedProduct['category_id'];

                        if (
                            !$selectedCategory
                            || ((int) $selectedCategory['is_active'] !== 1 && !$isCurrentCategory)
                        ) {
                            $pdo->rollBack();
                            admin_edit_product_remove_new_image($newImageAbsolutePath);
                            $newImageAbsolutePath = null;
                            $newImagePath = null;
                            $formError = 'Choose an active category. The current category may be kept if it is inactive.';
                        } else {
                            $slug = $lockedProduct['slug'];
                            if ($name !== $lockedProduct['name']) {
                                $baseSlug = admin_edit_product_slug_base($name);
                                $updated = false;
                                for ($attempt = 0; $attempt < 5 && !$updated; $attempt++) {
                                    $slug = admin_edit_product_unique_slug($pdo, $baseSlug, $productId);
                                    try {
                                        $updateProduct = $pdo->prepare(
                                            'UPDATE products
                                             SET category_id = :category_id,
                                                 name = :name,
                                                 slug = :slug,
                                                 description = :description,
                                                 price = :price,
                                                 image = :image,
                                                 is_active = :is_active
                                             WHERE id = :product_id'
                                        );
                                        $updateProduct->execute([
                                            'category_id' => $categoryId,
                                            'name' => $name,
                                            'slug' => $slug,
                                            'description' => $description === '' ? null : $description,
                                            'price' => $normalizedPrice,
                                            'image' => $newImagePath !== null
                                                ? $newImagePath
                                                : $lockedProduct['image'],
                                            'is_active' => (int) $status,
                                            'product_id' => $productId,
                                        ]);
                                        $updated = true;
                                    } catch (PDOException $exception) {
                                        if (!admin_edit_product_is_duplicate_slug($exception) || $attempt === 4) {
                                            throw $exception;
                                        }
                                    }
                                }
                                if (!$updated) {
                                    throw new RuntimeException('Unable to generate an available product slug.');
                                }
                            } else {
                                $updateProduct = $pdo->prepare(
                                    'UPDATE products
                                     SET category_id = :category_id,
                                         name = :name,
                                         description = :description,
                                         price = :price,
                                         image = :image,
                                         is_active = :is_active
                                     WHERE id = :product_id'
                                );
                                $updateProduct->execute([
                                    'category_id' => $categoryId,
                                    'name' => $name,
                                    'description' => $description === '' ? null : $description,
                                    'price' => $normalizedPrice,
                                    'image' => $newImagePath !== null
                                        ? $newImagePath
                                        : $lockedProduct['image'],
                                    'is_active' => (int) $status,
                                    'product_id' => $productId,
                                ]);
                            }

                            $oldImagePath = $lockedProduct['image'];
                            $shouldRemoveOldImage = $newImagePath !== null
                                && is_string($oldImagePath)
                                && $oldImagePath !== ''
                                && $oldImagePath !== $newImagePath;

                            $pdo->commit();
                            $newImageAbsolutePath = null;

                            if ($shouldRemoveOldImage) {
                                try {
                                    admin_edit_product_delete_old_image_if_unused(
                                        $pdo,
                                        $oldImagePath,
                                        $productId
                                    );
                                } catch (PDOException $exception) {
                                    error_log('Admin product old image reference check failed: ' . $exception->getMessage());
                                }
                            }

                            $_SESSION['admin_products_notice'] = [
                                'type' => 'success',
                                'message' => 'Product updated successfully.',
                            ];
                            header('Location: products.php', true, 303);
                            exit;
                        }
                    }
                }
            }
        }
    } catch (PDOException $exception) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        admin_edit_product_remove_new_image($newImageAbsolutePath);
        $newImageAbsolutePath = null;
        $newImagePath = null;
        error_log('Admin product update operation failed: ' . $exception->getMessage());

        if (admin_edit_product_is_duplicate_slug($exception)) {
            $formError = 'A product with that name already uses the generated URL. Try a slightly different name.';
        } elseif ($saveAttempted) {
            $formError = 'We could not update this product right now. Please try again later.';
        } else {
            $pageError = 'We could not load product details right now. Please try again later.';
        }
    } catch (RuntimeException $exception) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        admin_edit_product_remove_new_image($newImageAbsolutePath);
        $newImageAbsolutePath = null;
        $newImagePath = null;
        error_log('Admin product slug generation failed.');
        $formError = 'A unique product URL could not be created. Try a slightly different product name.';
    }
}

$currentImageSource = $product
    ? admin_edit_product_resolve_image_src($product['image'])
    : '';
$logoutToken = isset($_SESSION['login_csrf_token']) && is_string($_SESSION['login_csrf_token'])
    ? $_SESSION['login_csrf_token']
    : '';
$adminName = $admin['name'] !== '' ? $admin['name'] : 'Administrator';
$currentCategoryIsInactive = $product && (int) $product['category_is_active'] !== 1;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Edit a product in the MGA SweetSync catalog.">
    <title>Edit Product | MGA SweetSync Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .admin-edit-product-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .admin-edit-product-container {
            width: min(1000px, calc(100% - 48px));
            margin: 0 auto;
        }

        .admin-edit-product-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .admin-edit-product-nav {
            min-height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .admin-edit-product-brand {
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

        .admin-edit-product-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .admin-edit-product-nav-links {
            display: flex;
            align-items: center;
            gap: clamp(12px, 2vw, 24px);
            list-style: none;
        }

        .admin-edit-product-nav-links a {
            color: var(--cocoa);
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.045em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .admin-edit-product-nav-links a:hover,
        .admin-edit-product-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .admin-edit-product-logout {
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

        .admin-edit-product-main {
            padding-top: clamp(32px, 5vw, 58px);
            padding-bottom: 58px;
        }

        .admin-edit-product-heading {
            margin-bottom: 24px;
        }

        .admin-edit-product-eyebrow {
            margin-bottom: 6px;
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .admin-edit-product-heading h1 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 400;
            line-height: 1.1;
        }

        .admin-edit-product-heading p:last-child {
            margin-top: 8px;
            color: var(--cocoa);
        }

        .admin-edit-product-card {
            padding: clamp(20px, 4vw, 34px);
            border: 1px solid rgba(142, 70, 88, 0.09);
            border-radius: 18px;
            background: rgba(255, 254, 254, 0.94);
            box-shadow: var(--shadow);
        }

        .admin-edit-product-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .admin-edit-product-field {
            min-width: 0;
        }

        .admin-edit-product-field-wide {
            grid-column: 1 / -1;
        }

        .admin-edit-product-field label {
            display: block;
            margin-bottom: 7px;
            color: var(--chocolate);
            font-size: 0.78rem;
            font-weight: 700;
        }

        .admin-edit-product-field input,
        .admin-edit-product-field select,
        .admin-edit-product-field textarea {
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

        .admin-edit-product-field textarea {
            min-height: 120px;
            resize: vertical;
        }

        .admin-edit-product-field input:focus,
        .admin-edit-product-field select:focus,
        .admin-edit-product-field textarea:focus {
            border-color: var(--rose);
            outline: none;
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.12);
        }

        .admin-edit-product-help {
            margin-top: 6px;
            color: var(--cocoa);
            font-size: 0.74rem;
        }

        .admin-edit-product-current-image {
            width: min(260px, 100%);
            height: 190px;
            display: block;
            border-radius: 12px;
            background: var(--cream);
            object-fit: cover;
        }

        .admin-edit-product-image-fallback {
            width: min(260px, 100%);
            height: 190px;
            display: grid;
            place-items: center;
            border: 1px solid var(--cream-deep);
            border-radius: 12px;
            background: var(--pink);
            color: var(--rose-dark);
            font-size: 0.8rem;
            font-weight: 700;
        }

        .admin-edit-product-image-fallback[hidden] {
            display: none;
        }

        .admin-edit-product-message {
            margin-bottom: 18px;
            padding: 14px 16px;
            border: 1px solid #e8bbc3;
            border-radius: 12px;
            background: #fff3f4;
            color: #752f40;
            font-size: 0.87rem;
            overflow-wrap: anywhere;
        }

        .admin-edit-product-notice {
            margin-bottom: 18px;
            padding: 14px 16px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 12px;
            background: var(--cream);
            color: var(--cocoa);
            font-size: 0.84rem;
        }

        .admin-edit-product-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 12px;
            margin-top: 22px;
        }

        .admin-edit-product-save,
        .admin-edit-product-cancel {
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

        .admin-edit-product-save {
            border: 0;
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
        }

        .admin-edit-product-save:hover,
        .admin-edit-product-save:focus-visible {
            background: var(--rose-dark);
        }

        .admin-edit-product-cancel {
            border: 1px solid rgba(142, 70, 88, 0.25);
            background: transparent;
            color: var(--rose-dark);
        }

        .admin-edit-product-footer {
            padding-bottom: 28px;
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 760px) {
            .admin-edit-product-nav {
                align-items: flex-start;
                flex-direction: column;
            }

            .admin-edit-product-nav-links {
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
            }
        }

        @media (max-width: 560px) {
            .admin-edit-product-container {
                width: min(100% - 28px, 1000px);
            }

            .admin-edit-product-grid {
                grid-template-columns: minmax(0, 1fr);
            }

            .admin-edit-product-field-wide {
                grid-column: auto;
            }
        }
    </style>
</head>
<body>
    <div class="admin-edit-product-page">
        <header class="admin-edit-product-header">
            <nav class="admin-edit-product-container admin-edit-product-nav" aria-label="Admin navigation">
                <a class="admin-edit-product-brand" href="dashboard.php" aria-label="MGA SweetSync admin dashboard">
                    <span class="admin-edit-product-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync Admin</span>
                </a>
                <ul class="admin-edit-product-nav-links">
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="products.php" aria-current="page">Products</a></li>
                    <li>
                        <?php if ($logoutToken !== ''): ?>
                            <form method="post" action="../logout.php">
                                <input type="hidden" name="csrf_token" value="<?php echo admin_edit_product_escape($logoutToken); ?>">
                                <button class="admin-edit-product-logout" type="submit">Secure Logout</button>
                            </form>
                        <?php else: ?>
                            <span class="admin-edit-product-notice">Logout is unavailable; please sign in again.</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="admin-edit-product-container admin-edit-product-main">
            <header class="admin-edit-product-heading">
                <p class="admin-edit-product-eyebrow">Bakery administration</p>
                <h1>Edit Product</h1>
                <p>Welcome, <?php echo admin_edit_product_escape($adminName); ?>. Update this product’s catalog details.</p>
            </header>

            <?php if ($pageError !== ''): ?>
                <p class="admin-edit-product-message" role="alert"><?php echo admin_edit_product_escape($pageError); ?></p>
            <?php elseif ($formError !== ''): ?>
                <p class="admin-edit-product-message" role="alert"><?php echo admin_edit_product_escape($formError); ?></p>
            <?php endif; ?>

            <?php if ($product && !$notFound && $pageError === ''): ?>
                <section class="admin-edit-product-card" aria-label="Edit product details">
                    <?php if ($currentCategoryIsInactive): ?>
                        <p class="admin-edit-product-notice">This product’s current category is inactive. You can keep it or choose another active category.</p>
                    <?php endif; ?>
                    <form
                        method="post"
                        action="edit-product.php?id=<?php echo rawurlencode($productId); ?>"
                        enctype="multipart/form-data"
                    >
                        <input type="hidden" name="csrf_token" value="<?php echo admin_edit_product_escape($csrfToken); ?>">
                        <input type="hidden" name="product_id" value="<?php echo admin_edit_product_escape($productId); ?>">
                        <div class="admin-edit-product-grid">
                            <div class="admin-edit-product-field">
                                <label for="product-name">Product Name</label>
                                <input
                                    id="product-name"
                                    name="name"
                                    type="text"
                                    maxlength="150"
                                    required
                                    value="<?php echo admin_edit_product_escape($name); ?>"
                                >
                            </div>
                            <div class="admin-edit-product-field">
                                <label for="product-category">Category</label>
                                <select id="product-category" name="category_id" required>
                                    <?php if ($currentCategoryIsInactive): ?>
                                        <option
                                            value="<?php echo (int) $product['category_id']; ?>"
                                            <?php echo $categoryInput === (string) $product['category_id'] ? 'selected' : ''; ?>
                                        ><?php echo admin_edit_product_escape($product['category_name']); ?> (Inactive - current)</option>
                                    <?php endif; ?>
                                    <?php foreach ($categories as $category): ?>
                                        <option
                                            value="<?php echo (int) $category['id']; ?>"
                                            <?php echo $categoryInput === (string) $category['id'] ? 'selected' : ''; ?>
                                        ><?php echo admin_edit_product_escape($category['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="admin-edit-product-field">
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
                                    value="<?php echo admin_edit_product_escape($priceInput); ?>"
                                >
                                <p class="admin-edit-product-help">Enter up to two decimal places; maximum &#8377;99,999,999.99.</p>
                            </div>
                            <div class="admin-edit-product-field">
                                <label for="product-status">Status</label>
                                <select id="product-status" name="is_active" required>
                                    <option value="1"<?php echo $status === '1' ? ' selected' : ''; ?>>Active</option>
                                    <option value="0"<?php echo $status === '0' ? ' selected' : ''; ?>>Inactive</option>
                                </select>
                            </div>
                            <div class="admin-edit-product-field admin-edit-product-field-wide">
                                <label for="product-description">Description (optional)</label>
                                <textarea id="product-description" name="description" maxlength="65535"><?php echo admin_edit_product_escape($description); ?></textarea>
                            </div>
                            <div class="admin-edit-product-field admin-edit-product-field-wide">
                                <label>Current Product Image</label>
                                <?php if ($currentImageSource !== ''): ?>
                                    <img
                                        class="admin-edit-product-current-image"
                                        src="<?php echo admin_edit_product_escape($currentImageSource); ?>"
                                        alt="<?php echo admin_edit_product_escape($product['name']); ?>"
                                        width="260"
                                        height="190"
                                    >
                                    <span class="admin-edit-product-image-fallback" hidden role="img" aria-label="Product image unavailable">Image unavailable</span>
                                <?php else: ?>
                                    <span class="admin-edit-product-image-fallback" role="img" aria-label="Product image unavailable">No product image</span>
                                <?php endif; ?>
                            </div>
                            <div class="admin-edit-product-field admin-edit-product-field-wide">
                                <label for="product-image">Replacement Image (optional)</label>
                                <input
                                    id="product-image"
                                    name="image"
                                    type="file"
                                    accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                                >
                                <p class="admin-edit-product-help">JPEG, PNG, or WebP only. Maximum file size: 2 MB. Leave empty to keep the current image.</p>
                            </div>
                        </div>
                        <div class="admin-edit-product-actions">
                            <button class="admin-edit-product-save" type="submit">Save Changes</button>
                            <a class="admin-edit-product-cancel" href="products.php">Cancel</a>
                        </div>
                    </form>
                </section>
            <?php endif; ?>
        </main>

        <footer class="admin-edit-product-container admin-edit-product-footer">
            <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
        </footer>
    </div>
    <script>
        (function () {
            var image = document.querySelector('.admin-edit-product-current-image');
            if (!image) {
                return;
            }
            image.addEventListener('error', function () {
                image.hidden = true;
                var fallback = image.nextElementSibling;
                if (fallback) {
                    fallback.hidden = false;
                }
            });
        }());
    </script>
</body>
</html>
