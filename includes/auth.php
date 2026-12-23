<?php

/**
 * Start the application session with the same cookie protections as login.php.
 * Call this before sending page output; repeated calls do not restart a session.
 */
function app_start_session()
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return true;
    }

    if (session_status() === PHP_SESSION_DISABLED || headers_sent()) {
        return false;
    }

    if (
        ini_set('session.use_strict_mode', '1') === false
        || ini_set('session.use_only_cookies', '1') === false
        || ini_set('session.use_trans_sid', '0') === false
    ) {
        return false;
    }

    $isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== ''
        && strtolower((string) $_SERVER['HTTPS']) !== 'off';

    session_set_cookie_params([
        'httponly' => true,
        'secure' => $isHttps,
        'samesite' => 'Lax',
    ]);

    return session_start();
}

/**
 * Return true only for a session with the authenticated flag, positive user ID,
 * and one of the application's supported roles.
 */
function is_authenticated()
{
    if (!app_start_session()) {
        return false;
    }

    $userId = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : null;
    $hasValidId = (is_int($userId) && $userId > 0)
        || (is_string($userId) && ctype_digit($userId) && (int) $userId > 0);

    return isset($_SESSION['logged_in'])
        && $_SESSION['logged_in'] === true
        && $hasValidId
        && isset($_SESSION['role'])
        && in_array($_SESSION['role'], ['customer', 'admin'], true);
}

/**
 * Return the signed-in user's safe session fields, or null when unauthenticated.
 * Escape these values with htmlspecialchars() when rendering them in HTML.
 */
function current_user()
{
    if (!is_authenticated()) {
        return null;
    }

    return [
        'user_id' => (int) $_SESSION['user_id'],
        'name' => isset($_SESSION['name']) && is_string($_SESSION['name'])
            ? $_SESSION['name']
            : '',
        'email' => isset($_SESSION['email']) && is_string($_SESSION['email'])
            ? $_SESSION['email']
            : '',
        'role' => $_SESSION['role'],
    ];
}

/**
 * Send no-cache headers for protected pages so authenticated content is not
 * retained by browser or intermediary caches.
 */
function app_disable_protected_page_caching()
{
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
}

/**
 * Protect a page that requires any authenticated customer or admin account.
 * Future root-level protected pages should require this file and call
 * require_login() before output; unauthenticated visitors go to login.php.
 */
function require_login()
{
    app_disable_protected_page_caching();

    if (!app_start_session()) {
        http_response_code(500);
        exit('Unable to verify your session. Please try again.');
    }

    if (!is_authenticated()) {
        header('Location: login.php', true, 302);
        exit;
    }
}

/**
 * Protect a page for one or more roles, for example require_role(['admin']).
 * Call this before output; unsupported roles and insufficient permissions are
 * denied with HTTP 403.
 */
function require_role($allowedRoles)
{
    require_login();

    if (!is_array($allowedRoles)) {
        $allowedRoles = [$allowedRoles];
    }

    $supportedRoles = ['customer', 'admin'];
    foreach ($allowedRoles as $role) {
        if (!is_string($role) || !in_array($role, $supportedRoles, true)) {
            http_response_code(403);
            exit('You do not have permission to access this page.');
        }
    }

    $user = current_user();
    if ($user === null || !in_array($user['role'], $allowedRoles, true)) {
        http_response_code(403);
        exit('You do not have permission to access this page.');
    }
}

/**
 * Return a reusable random CSRF token for forms using this helper.
 * Existing login and registration tokens remain separate and unchanged.
 */
function app_csrf_token()
{
    if (!app_start_session()) {
        return '';
    }

    if (!isset($_SESSION['app_csrf_token']) || !is_string($_SESSION['app_csrf_token'])) {
        $_SESSION['app_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['app_csrf_token'];
}

/**
 * Validate a submitted token against the helper's session token.
 * Pass the posted token string; invalid, missing, or expired tokens return false.
 */
function app_validate_csrf_token($submittedToken)
{
    if (!is_string($submittedToken) || $submittedToken === '' || !app_start_session()) {
        return false;
    }

    $sessionToken = isset($_SESSION['app_csrf_token']) && is_string($_SESSION['app_csrf_token'])
        ? $_SESSION['app_csrf_token']
        : '';

    return $sessionToken !== '' && hash_equals($sessionToken, $submittedToken);
}
