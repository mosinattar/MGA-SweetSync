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

function admin_categories_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_categories_text_length($value)
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    $length = preg_match_all('/./us', $value, $matches);
    return $length === false ? strlen($value) : $length;
}

function admin_categories_normalize_id($value)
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

function admin_categories_slug_base($name)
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

    return $slug === '' ? 'category' : substr($slug, 0, 120);
}

function admin_categories_unique_slug(PDO $pdo, $baseSlug)
{
    for ($suffixNumber = 1; $suffixNumber <= 10000; $suffixNumber++) {
        $suffix = $suffixNumber === 1 ? '' : '-' . $suffixNumber;
        $availableBaseLength = 120 - strlen($suffix);
        $candidateBase = rtrim(substr($baseSlug, 0, $availableBaseLength), '-');
        $candidate = ($candidateBase !== '' ? $candidateBase : 'category') . $suffix;

        $slugQuery = $pdo->prepare(
            'SELECT id
             FROM categories
             WHERE slug = :slug
             LIMIT 1'
        );
        $slugQuery->execute(['slug' => $candidate]);

        if ($slugQuery->fetchColumn() === false) {
            return $candidate;
        }
    }

    throw new RuntimeException('Unable to generate an available category slug.');
}

function admin_categories_is_duplicate_slug(PDOException $exception)
{
    $errorInfo = $exception->errorInfo;

    return isset($errorInfo[1], $errorInfo[2])
        && (int) $errorInfo[1] === 1062
        && strpos((string) $errorInfo[2], 'uq_categories_slug') !== false;
}

function admin_categories_is_product_reference_error(PDOException $exception)
{
    $errorInfo = $exception->errorInfo;

    return isset($errorInfo[1]) && (int) $errorInfo[1] === 1451;
}

function admin_categories_redirect($type, $message)
{
    $_SESSION['admin_categories_notice'] = [
        'type' => $type,
        'message' => $message,
    ];
    header('Location: categories.php', true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedCsrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : '';

    if (!app_validate_csrf_token($submittedCsrfToken)) {
        admin_categories_redirect('error', 'Your request could not be verified. Refresh the page and try again.');
    }

    $action = isset($_POST['action']) && is_string($_POST['action'])
        ? $_POST['action']
        : '';

    try {
        require_once __DIR__ . '/../config/database.php';

        if ($action === 'create') {
            $name = isset($_POST['name']) && is_string($_POST['name'])
                ? trim($_POST['name'])
                : '';
            $description = isset($_POST['description']) && is_string($_POST['description'])
                ? trim($_POST['description'])
                : null;

            if ($name === '' || admin_categories_text_length($name) > 100 || preg_match('//u', $name) !== 1) {
                admin_categories_redirect('error', 'Enter a valid category name of 100 characters or fewer.');
            }
            if ($description === null || preg_match('//u', $description) !== 1 || strlen($description) > 65535) {
                admin_categories_redirect('error', 'Enter a valid description within the database text limit.');
            }

            $baseSlug = admin_categories_slug_base($name);
            $created = false;
            for ($attempt = 0; $attempt < 5 && !$created; $attempt++) {
                $slug = admin_categories_unique_slug($pdo, $baseSlug);
                try {
                    $insertCategory = $pdo->prepare(
                        'INSERT INTO categories (name, slug, description, is_active)
                         VALUES (:name, :slug, :description, :is_active)'
                    );
                    $insertCategory->execute([
                        'name' => $name,
                        'slug' => $slug,
                        'description' => $description === '' ? null : $description,
                        'is_active' => 1,
                    ]);
                    $created = true;
                } catch (PDOException $exception) {
                    if (!admin_categories_is_duplicate_slug($exception) || $attempt === 4) {
                        throw $exception;
                    }
                }
            }

            if (!$created) {
                admin_categories_redirect('error', 'A unique category slug could not be generated. Please try again.');
            }

            admin_categories_redirect('success', 'Category created successfully.');
        }

        $categoryId = admin_categories_normalize_id(
            isset($_POST['category_id']) ? $_POST['category_id'] : null
        );
        if ($categoryId === null) {
            admin_categories_redirect('error', 'The category ID is invalid.');
        }

        if ($action === 'delete') {
            $pdo->beginTransaction();
            $existingCategoryQuery = $pdo->prepare(
                'SELECT id
                 FROM categories
                 WHERE id = :category_id
                 LIMIT 1
                 FOR UPDATE'
            );
            $existingCategoryQuery->execute(['category_id' => $categoryId]);
            if ($existingCategoryQuery->fetchColumn() === false) {
                $pdo->rollBack();
                admin_categories_redirect('error', 'That category could not be found.');
            }

            $productCountQuery = $pdo->prepare(
                'SELECT COUNT(*)
                 FROM products
                 WHERE category_id = :category_id'
            );
            $productCountQuery->execute(['category_id' => $categoryId]);
            if ((int) $productCountQuery->fetchColumn() > 0) {
                $pdo->rollBack();
                admin_categories_redirect(
                    'error',
                    'This category cannot be deleted because products are linked to it. Deactivate it instead.'
                );
            }

            $deleteCategory = $pdo->prepare(
                'DELETE FROM categories
                 WHERE id = :category_id'
            );
            $deleteCategory->execute(['category_id' => $categoryId]);
            if ($deleteCategory->rowCount() !== 1) {
                $pdo->rollBack();
                admin_categories_redirect('error', 'That category could not be found.');
            }

            $pdo->commit();
            admin_categories_redirect('success', 'Category deleted successfully.');
        }

        if ($action === 'edit') {
            $name = isset($_POST['name']) && is_string($_POST['name'])
                ? trim($_POST['name'])
                : '';
            $description = isset($_POST['description']) && is_string($_POST['description'])
                ? trim($_POST['description'])
                : null;

            if ($name === '' || admin_categories_text_length($name) > 100 || preg_match('//u', $name) !== 1) {
                admin_categories_redirect('error', 'Enter a valid category name of 100 characters or fewer.');
            }
            if ($description === null || preg_match('//u', $description) !== 1 || strlen($description) > 65535) {
                admin_categories_redirect('error', 'Enter a valid description within the database text limit.');
            }

            $pdo->beginTransaction();
            $existingCategoryQuery = $pdo->prepare(
                'SELECT id
                 FROM categories
                 WHERE id = :category_id
                 LIMIT 1
                 FOR UPDATE'
            );
            $existingCategoryQuery->execute(['category_id' => $categoryId]);
            if ($existingCategoryQuery->fetchColumn() === false) {
                $pdo->rollBack();
                admin_categories_redirect('error', 'That category could not be found.');
            }

            $updateCategory = $pdo->prepare(
                'UPDATE categories
                 SET name = :name, description = :description
                 WHERE id = :category_id'
            );
            $updateCategory->execute([
                'name' => $name,
                'description' => $description === '' ? null : $description,
                'category_id' => $categoryId,
            ]);
            $pdo->commit();
            admin_categories_redirect('success', 'Category details updated successfully.');
        }

        if ($action === 'status') {
            $isActive = isset($_POST['is_active']) && is_string($_POST['is_active'])
                ? $_POST['is_active']
                : '';
            if (!in_array($isActive, ['0', '1'], true)) {
                admin_categories_redirect('error', 'Choose a valid category status.');
            }

            $pdo->beginTransaction();
            $existingCategoryQuery = $pdo->prepare(
                'SELECT id
                 FROM categories
                 WHERE id = :category_id
                 LIMIT 1
                 FOR UPDATE'
            );
            $existingCategoryQuery->execute(['category_id' => $categoryId]);
            if ($existingCategoryQuery->fetchColumn() === false) {
                $pdo->rollBack();
                admin_categories_redirect('error', 'That category could not be found.');
            }

            $updateCategory = $pdo->prepare(
                'UPDATE categories
                 SET is_active = :is_active
                 WHERE id = :category_id'
            );
            $updateCategory->execute([
                'is_active' => (int) $isActive,
                'category_id' => $categoryId,
            ]);
            $pdo->commit();
            admin_categories_redirect(
                'success',
                (int) $isActive === 1 ? 'Category activated successfully.' : 'Category deactivated successfully.'
            );
        }

        admin_categories_redirect('error', 'Choose a valid category action.');
    } catch (PDOException $exception) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if (admin_categories_is_duplicate_slug($exception)) {
            admin_categories_redirect('error', 'That category slug is already in use. Please try again.');
        }
        if (admin_categories_is_product_reference_error($exception)) {
            admin_categories_redirect(
                'error',
                'This category cannot be deleted because products are linked to it. Deactivate it instead.'
            );
        }

        error_log('Admin category operation failed: ' . $exception->getMessage());
        admin_categories_redirect('error', 'We could not save the category right now. Please try again later.');
    } catch (RuntimeException $exception) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Admin category slug generation failed.');
        admin_categories_redirect('error', 'We could not create a unique category slug. Please try again.');
    }
}

$csrfToken = app_csrf_token();
if ($csrfToken === '') {
    http_response_code(500);
    exit('Unable to prepare a secure form. Please try again.');
}

$notice = isset($_SESSION['admin_categories_notice']) && is_array($_SESSION['admin_categories_notice'])
    ? $_SESSION['admin_categories_notice']
    : null;
unset($_SESSION['admin_categories_notice']);

$categories = [];
$pageError = '';
try {
    require_once __DIR__ . '/../config/database.php';

    $categoriesQuery = $pdo->prepare(
        'SELECT c.id, c.name, c.slug, c.description, c.is_active, c.created_at,
                COUNT(p.id) AS product_count
         FROM categories AS c
         LEFT JOIN products AS p ON p.category_id = c.id
         GROUP BY c.id, c.name, c.slug, c.description, c.is_active, c.created_at
         ORDER BY c.name, c.id'
    );
    $categoriesQuery->execute();
    $categories = $categoriesQuery->fetchAll();
} catch (PDOException $exception) {
    error_log('Admin category listing query failed: ' . $exception->getMessage());
    $pageError = 'We could not load categories right now. Please try again later.';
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
    <meta name="description" content="Manage MGA SweetSync product categories.">
    <title>Categories | MGA SweetSync Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .admin-categories-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .admin-categories-header {
            background: rgba(255, 250, 244, 0.96);
            border-bottom: 1px solid rgba(142, 70, 88, 0.12);
        }

        .admin-categories-nav {
            min-height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding-top: 12px;
            padding-bottom: 12px;
        }

        .admin-categories-brand {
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

        .admin-categories-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--pink);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .admin-categories-nav-links {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: clamp(12px, 2vw, 24px);
            list-style: none;
        }

        .admin-categories-nav-links a {
            color: var(--cocoa);
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.045em;
            text-decoration: none;
            text-transform: uppercase;
        }

        .admin-categories-nav-links a:hover,
        .admin-categories-nav-links a:focus-visible {
            color: var(--rose-dark);
        }

        .admin-categories-logout {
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

        .admin-categories-main {
            padding-top: clamp(32px, 5vw, 58px);
            padding-bottom: 56px;
        }

        .admin-categories-heading {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 18px;
            margin-bottom: 24px;
        }

        .admin-categories-eyebrow {
            margin-bottom: 6px;
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .admin-categories-heading h1 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 400;
            line-height: 1.1;
        }

        .admin-categories-heading p:last-child {
            margin-top: 8px;
            color: var(--cocoa);
        }

        .admin-categories-card {
            min-width: 0;
            margin-bottom: 20px;
            padding: clamp(18px, 3vw, 28px);
            border: 1px solid rgba(142, 70, 88, 0.09);
            border-radius: 18px;
            background: rgba(255, 254, 254, 0.94);
            box-shadow: var(--shadow);
        }

        .admin-categories-card h2 {
            margin-bottom: 16px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.55rem;
            font-weight: 400;
        }

        .admin-category-form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }

        .admin-category-field {
            min-width: 0;
        }

        .admin-category-field-wide {
            grid-column: 1 / -1;
        }

        .admin-category-field label {
            display: block;
            margin-bottom: 6px;
            color: var(--chocolate);
            font-size: 0.75rem;
            font-weight: 700;
        }

        .admin-category-field input,
        .admin-category-field textarea {
            width: 100%;
            min-height: 44px;
            padding: 10px 12px;
            border: 1px solid #ead9d7;
            border-radius: 9px;
            background: #fffdfb;
            color: var(--chocolate);
            font: inherit;
            font-size: 0.86rem;
        }

        .admin-category-field textarea {
            min-height: 82px;
            resize: vertical;
        }

        .admin-category-field input:focus,
        .admin-category-field textarea:focus {
            border-color: var(--rose);
            outline: none;
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.12);
        }

        .admin-category-form-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 12px;
            margin-top: 15px;
        }

        .admin-category-primary,
        .admin-category-status-button {
            min-height: 42px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 9px 16px;
            border: 0;
            border-radius: 999px;
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
            font: inherit;
            font-size: 0.75rem;
            font-weight: 700;
        }

        .admin-category-primary:hover,
        .admin-category-primary:focus-visible,
        .admin-category-status-button:hover,
        .admin-category-status-button:focus-visible {
            background: var(--rose-dark);
        }

        .admin-category-search {
            max-width: 520px;
            margin-bottom: 18px;
        }

        .admin-category-search label {
            display: block;
            margin-bottom: 6px;
            color: var(--chocolate);
            font-size: 0.75rem;
            font-weight: 700;
        }

        .admin-category-search input {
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

        .admin-category-search input:focus {
            border-color: var(--rose);
            outline: none;
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.12);
        }

        .admin-categories-table-wrap {
            width: 100%;
            overflow-x: auto;
            overscroll-behavior-x: contain;
        }

        .admin-categories-table {
            width: 100%;
            min-width: 1060px;
            border-collapse: collapse;
            text-align: left;
        }

        .admin-categories-table th {
            padding: 11px 12px;
            border-bottom: 1px solid var(--cream-deep);
            color: var(--rose-dark);
            font-size: 0.68rem;
            letter-spacing: 0.055em;
            text-transform: uppercase;
        }

        .admin-categories-table td {
            padding: 13px 12px;
            border-bottom: 1px solid rgba(244, 233, 220, 0.8);
            color: var(--cocoa);
            font-size: 0.82rem;
            vertical-align: top;
        }

        .admin-categories-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .admin-category-name {
            color: var(--chocolate);
            font-weight: 700;
        }

        .admin-category-description {
            max-width: 260px;
            overflow-wrap: anywhere;
        }

        .admin-category-status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 999px;
            background: var(--pink);
            color: var(--rose-dark);
            font-size: 0.73rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .admin-category-status-inactive {
            background: var(--cream-deep);
            color: var(--cocoa);
        }

        .admin-category-actions {
            min-width: 220px;
        }

        .admin-category-actions details {
            margin-bottom: 9px;
        }

        .admin-category-actions summary {
            color: var(--rose-dark);
            cursor: pointer;
            font-size: 0.78rem;
            font-weight: 700;
        }

        .admin-category-edit-form {
            min-width: 260px;
            margin-top: 10px;
            padding: 12px;
            border: 1px solid var(--cream-deep);
            border-radius: 10px;
            background: var(--cream);
        }

        .admin-category-edit-form .admin-category-field {
            margin-bottom: 10px;
        }

        .admin-category-edit-form input,
        .admin-category-edit-form textarea,
        .admin-category-status-form select {
            width: 100%;
            min-height: 38px;
            padding: 8px 9px;
            border: 1px solid #ead9d7;
            border-radius: 8px;
            background: #fffdfb;
            color: var(--chocolate);
            font: inherit;
            font-size: 0.8rem;
        }

        .admin-category-edit-form textarea {
            min-height: 65px;
            resize: vertical;
        }

        .admin-category-status-actions {
            display: flex;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 8px;
        }

        .admin-category-status-form {
            display: grid;
            flex: 1 1 200px;
            min-width: 0;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: end;
            gap: 7px;
        }

        .admin-category-status-form label {
            grid-column: 1 / -1;
            color: var(--chocolate);
            font-size: 0.72rem;
            font-weight: 700;
        }

        .admin-category-status-form select {
            grid-column: 1;
            min-width: 0;
        }

        .admin-category-status-button {
            min-height: 36px;
            padding: 7px 12px;
            grid-column: 2;
        }

        .admin-category-delete-form {
            flex: 0 0 auto;
            margin: 0;
        }

        .admin-category-delete-button {
            min-height: 36px;
            padding: 7px 12px;
            border: 1px solid #a74455;
            border-radius: 999px;
            background: #fff3f4;
            color: #752f40;
            cursor: pointer;
            font: inherit;
            font-size: 0.75rem;
            font-weight: 700;
        }

        .admin-category-delete-button:hover,
        .admin-category-delete-button:focus-visible {
            background: #a74455;
            color: var(--white);
        }

        .admin-categories-message {
            margin-bottom: 18px;
            padding: 14px 16px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 12px;
            background: var(--cream);
            color: var(--cocoa);
            font-size: 0.87rem;
            overflow-wrap: anywhere;
        }

        .admin-categories-error {
            border-color: #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .admin-categories-success {
            border-color: #c8dfc7;
            background: #f2faf1;
            color: #315d34;
        }

        .admin-categories-footer {
            padding-top: 0;
            padding-bottom: 28px;
            color: var(--cocoa);
            font-size: 0.78rem;
            text-align: center;
        }

        @media (max-width: 760px) {
            .admin-categories-nav {
                align-items: flex-start;
                flex-direction: column;
            }

            .admin-categories-nav-links {
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
            }
        }

        @media (max-width: 560px) {
            .admin-categories-main {
                padding-top: 28px;
            }

            .admin-category-form-grid {
                grid-template-columns: 1fr;
            }

            .admin-category-field-wide {
                grid-column: auto;
            }

            .admin-categories-card {
                padding: 17px 14px;
            }
        }
    </style>
</head>
<body>
    <div class="admin-categories-page">
        <header class="admin-categories-header">
            <nav class="container admin-categories-nav" aria-label="Admin navigation">
                <a class="admin-categories-brand" href="dashboard.php" aria-label="MGA SweetSync admin dashboard">
                    <span class="admin-categories-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync Admin</span>
                </a>
                <ul class="admin-categories-nav-links">
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="orders.php">Manage Orders</a></li>
                    <li><a href="customers.php">Customers</a></li>
                    <li><a href="categories.php" aria-current="page">Categories</a></li>
                    <li>
                        <?php if ($logoutToken !== ''): ?>
                            <form method="post" action="../logout.php">
                                <input type="hidden" name="csrf_token" value="<?php echo admin_categories_escape($logoutToken); ?>">
                                <button class="admin-categories-logout" type="submit">Secure Logout</button>
                            </form>
                        <?php else: ?>
                            <span class="admin-categories-message">Logout is unavailable; please sign in again.</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="container admin-categories-main">
            <header class="admin-categories-heading">
                <div>
                    <p class="admin-categories-eyebrow">Bakery administration</p>
                    <h1>Category Management</h1>
                    <p>Welcome, <?php echo admin_categories_escape($adminName); ?>. Add, edit, and activate product categories.</p>
                </div>
            </header>

            <?php if ($notice && isset($notice['message']) && is_string($notice['message'])): ?>
                <p class="admin-categories-message <?php echo isset($notice['type']) && $notice['type'] === 'success' ? 'admin-categories-success' : 'admin-categories-error'; ?>" role="<?php echo isset($notice['type']) && $notice['type'] === 'success' ? 'status' : 'alert'; ?>"><?php echo admin_categories_escape($notice['message']); ?></p>
            <?php endif; ?>

            <section class="admin-categories-card" aria-labelledby="add-category-title">
                <h2 id="add-category-title">Add Category</h2>
                <form method="post" action="categories.php">
                    <input type="hidden" name="csrf_token" value="<?php echo admin_categories_escape($csrfToken); ?>">
                    <input type="hidden" name="action" value="create">
                    <div class="admin-category-form-grid">
                        <div class="admin-category-field">
                            <label for="new-category-name">Category Name</label>
                            <input id="new-category-name" name="name" type="text" maxlength="100" required>
                        </div>
                        <div class="admin-category-field admin-category-field-wide">
                            <label for="new-category-description">Description (optional)</label>
                            <textarea id="new-category-description" name="description" maxlength="65535"></textarea>
                        </div>
                    </div>
                    <div class="admin-category-form-actions">
                        <button class="admin-category-primary" type="submit">Create Category</button>
                    </div>
                </form>
            </section>

            <section class="admin-categories-card" aria-labelledby="categories-list-title">
                <h2 id="categories-list-title">Categories</h2>
                <?php if ($pageError !== ''): ?>
                    <p class="admin-categories-message admin-categories-error" role="alert"><?php echo admin_categories_escape($pageError); ?></p>
                <?php else: ?>
                    <div class="admin-category-search" role="search">
                        <label for="category-search">Search categories</label>
                        <input id="category-search" type="search" placeholder="Search name, slug, description, or status" autocomplete="off">
                    </div>

                    <div class="admin-categories-table-wrap">
                        <table class="admin-categories-table">
                            <thead>
                                <tr>
                                    <th scope="col">ID</th>
                                    <th scope="col">Name</th>
                                    <th scope="col">Slug</th>
                                    <th scope="col">Description</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Created</th>
                                    <th scope="col">Products</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="category-table-body">
                                <?php foreach ($categories as $category): ?>
                                    <?php
                                    $createdAt = strtotime((string) $category['created_at']);
                                    $createdDate = $createdAt === false ? 'Date unavailable' : date('M j, Y', $createdAt);
                                    $isActive = (int) $category['is_active'] === 1;
                                    ?>
                                    <tr>
                                        <td><?php echo (int) $category['id']; ?></td>
                                        <td class="admin-category-name"><?php echo admin_categories_escape($category['name']); ?></td>
                                        <td><?php echo admin_categories_escape($category['slug']); ?></td>
                                        <td class="admin-category-description"><?php echo admin_categories_escape($category['description'] !== null && $category['description'] !== '' ? $category['description'] : '—'); ?></td>
                                        <td>
                                            <span class="admin-category-status<?php echo $isActive ? '' : ' admin-category-status-inactive'; ?>">
                                                <?php echo $isActive ? 'Active' : 'Inactive'; ?>
                                            </span>
                                        </td>
                                        <td><?php echo admin_categories_escape($createdDate); ?></td>
                                        <td><?php echo (int) $category['product_count']; ?></td>
                                        <td class="admin-category-actions">
                                            <details>
                                                <summary>Edit details</summary>
                                                <form class="admin-category-edit-form" method="post" action="categories.php">
                                                    <input type="hidden" name="csrf_token" value="<?php echo admin_categories_escape($csrfToken); ?>">
                                                    <input type="hidden" name="action" value="edit">
                                                    <input type="hidden" name="category_id" value="<?php echo (int) $category['id']; ?>">
                                                    <div class="admin-category-field">
                                                        <label for="category-name-<?php echo (int) $category['id']; ?>">Category Name</label>
                                                        <input id="category-name-<?php echo (int) $category['id']; ?>" name="name" type="text" maxlength="100" required value="<?php echo admin_categories_escape($category['name']); ?>">
                                                    </div>
                                                    <div class="admin-category-field">
                                                        <label for="category-description-<?php echo (int) $category['id']; ?>">Description</label>
                                                        <textarea id="category-description-<?php echo (int) $category['id']; ?>" name="description" maxlength="65535"><?php echo admin_categories_escape($category['description']); ?></textarea>
                                                    </div>
                                                    <button class="admin-category-primary" type="submit">Update Category</button>
                                                </form>
                                            </details>
                                            <div class="admin-category-status-actions">
                                                <form class="admin-category-status-form" method="post" action="categories.php">
                                                    <input type="hidden" name="csrf_token" value="<?php echo admin_categories_escape($csrfToken); ?>">
                                                    <input type="hidden" name="action" value="status">
                                                    <input type="hidden" name="category_id" value="<?php echo (int) $category['id']; ?>">
                                                    <label for="category-status-<?php echo (int) $category['id']; ?>">Change status</label>
                                                    <select id="category-status-<?php echo (int) $category['id']; ?>" name="is_active">
                                                        <option value="1"<?php echo $isActive ? ' selected' : ''; ?>>Active</option>
                                                        <option value="0"<?php echo !$isActive ? ' selected' : ''; ?>>Inactive</option>
                                                    </select>
                                                    <button class="admin-category-status-button" type="submit">Save Status</button>
                                                </form>
                                                <form class="admin-category-delete-form" method="post" action="categories.php" data-category-name="<?php echo admin_categories_escape($category['name']); ?>">
                                                    <input type="hidden" name="csrf_token" value="<?php echo admin_categories_escape($csrfToken); ?>">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="category_id" value="<?php echo (int) $category['id']; ?>">
                                                    <button class="admin-category-delete-button" type="submit">Delete Category</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="admin-categories-message" id="category-search-empty" role="status" aria-live="polite"<?php echo $categories ? ' hidden' : ''; ?>><?php echo $categories ? 'No categories match your search.' : 'No categories have been created yet.'; ?></p>
                <?php endif; ?>
            </section>
        </main>

        <footer class="container admin-categories-footer">
            <p>&copy; <?php echo date('Y'); ?> MGA SweetSync. Baked with love.</p>
        </footer>
    </div>
    <?php if ($pageError === ''): ?>
        <script>
            (function () {
                var searchInput = document.getElementById('category-search');
                var tableBody = document.getElementById('category-table-body');
                var emptyMessage = document.getElementById('category-search-empty');
                var deleteForms = document.querySelectorAll('.admin-category-delete-form');

                searchInput.addEventListener('input', function () {
                    var query = searchInput.value.trim().toLocaleLowerCase();
                    var rows = tableBody.querySelectorAll('tr');
                    var visibleCount = 0;

                    Array.prototype.forEach.call(rows, function (row) {
                        var searchableText = [
                            row.cells[1].textContent,
                            row.cells[2].textContent,
                            row.cells[3].textContent,
                            row.cells[4].textContent
                        ].join(' ').toLocaleLowerCase();
                        var matches = searchableText.indexOf(query) !== -1;
                        row.hidden = !matches;
                        if (matches) {
                            visibleCount += 1;
                        }
                    });

                    emptyMessage.hidden = visibleCount !== 0;
                    emptyMessage.textContent = rows.length === 0
                        ? 'No categories have been created yet.'
                        : 'No categories match your search.';
                });

                Array.prototype.forEach.call(deleteForms, function (form) {
                    form.addEventListener('submit', function (event) {
                        var categoryName = form.getAttribute('data-category-name') || 'this category';
                        if (!window.confirm('Are you sure you want to delete this category? "' + categoryName + '"')) {
                            event.preventDefault();
                        }
                    });
                });
            }());
        </script>
    <?php endif; ?>
</body>
</html>
