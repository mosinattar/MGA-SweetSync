<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    $isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $isHttps,
        'samesite' => 'Lax',
    ]);

    if (!session_start()) {
        http_response_code(500);
        exit('Unable to complete logout. Please try again.');
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('This request method is not supported.');
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
$sessionToken = isset($_SESSION['login_csrf_token']) && is_string($_SESSION['login_csrf_token'])
    ? $_SESSION['login_csrf_token']
    : '';

if (
    empty($_SESSION['logged_in'])
    || $sessionToken === ''
    || !hash_equals($sessionToken, $submittedToken)
) {
    http_response_code(403);
    exit('Logout request could not be verified. Refresh the page and try again.');
}

$cookieName = session_name();
$cookieParameters = session_get_cookie_params();
$cookieOptions = [
    'expires' => time() - 42000,
    'path' => $cookieParameters['path'],
    'secure' => $cookieParameters['secure'],
    'httponly' => $cookieParameters['httponly'],
    'samesite' => isset($cookieParameters['samesite']) ? $cookieParameters['samesite'] : 'Lax',
];

if ($cookieParameters['domain'] !== '') {
    $cookieOptions['domain'] = $cookieParameters['domain'];
}

$_SESSION = [];

if (!session_destroy() || !setcookie($cookieName, '', $cookieOptions)) {
    http_response_code(500);
    exit('Unable to complete logout. Please try again.');
}

header('Location: login.php?logout=success', true, 303);
exit;
