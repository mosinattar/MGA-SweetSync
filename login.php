<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    $isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $isHttps,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (!isset($_SESSION['login_csrf_token'])) {
    $_SESSION['login_csrf_token'] = bin2hex(random_bytes(32));
}

function escapeLoginHtml($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$errors = [];
$email = '';
$successMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = isset($_POST['email']) && is_string($_POST['email']) ? trim($_POST['email']) : '';
    $submittedPassword = isset($_POST['password']) && is_string($_POST['password'])
        ? $_POST['password']
        : '';
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : '';

    if (!hash_equals($_SESSION['login_csrf_token'], $submittedToken)) {
        $errors[] = 'Your login form has expired. Refresh the page and try again.';
    }

    if ($email === '') {
        $errors[] = 'Enter your email address.';
    } elseif (strlen($email) > 191 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    }

    if ($submittedPassword === '') {
        $errors[] = 'Enter your password.';
    }

    if (!$errors) {
        try {
            require_once __DIR__ . '/config/database.php';

            $userQuery = $pdo->prepare(
                'SELECT id, name, email, password_hash, role
                 FROM users
                 WHERE email = :email
                 LIMIT 1'
            );
            $userQuery->execute(['email' => $email]);
            $user = $userQuery->fetch();

            if (!$user || !password_verify($submittedPassword, $user['password_hash'])) {
                $errors[] = 'The email address or password is incorrect.';
            } elseif (!in_array($user['role'], ['customer', 'admin'], true)) {
                $errors[] = 'The email address or password is incorrect.';
                error_log('Login rejected because the account has an unsupported role.');
            } else {
                if (!session_regenerate_id(true)) {
                    throw new RuntimeException('Unable to regenerate the login session ID.');
                }

                $_SESSION['user_id'] = (int) $user['id'];
                $_SESSION['name'] = $user['name'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['logged_in'] = true;
                $_SESSION['login_success'] = true;
                $_SESSION['login_csrf_token'] = bin2hex(random_bytes(32));

                $redirectLocation = $user['role'] === 'customer'
                    ? 'customer/dashboard.php'
                    : 'login.php';
                header('Location: ' . $redirectLocation, true, 303);
                exit;
            }
        } catch (PDOException $exception) {
            error_log('Login database error: ' . $exception->getMessage());
            $errors[] = 'Login is temporarily unavailable. Please try again later.';
        } catch (RuntimeException $exception) {
            error_log('Login session error: ' . $exception->getMessage());
            $errors[] = 'Login is temporarily unavailable. Please try again later.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['logout']) && is_string($_GET['logout']) && $_GET['logout'] === 'success') {
        $successMessage = 'You have been logged out successfully.';
    } elseif (!empty($_SESSION['login_success']) && !empty($_SESSION['logged_in'])) {
        $successMessage = 'Signed in successfully as '
            . (string) $_SESSION['role']
            . ': '
            . (string) $_SESSION['name']
            . '.';
        unset($_SESSION['login_success']);
    }
} else {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('This request method is not supported.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Sign in to your MGA SweetSync account.">
    <title>Login | MGA SweetSync</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .login-page {
            min-height: 100vh;
            display: grid;
            grid-template-columns: minmax(0, 0.9fr) minmax(420px, 1.1fr);
            background:
                radial-gradient(circle at 14% 12%, rgba(255, 255, 255, 0.8), transparent 30%),
                linear-gradient(135deg, #fff8f5, var(--pink));
        }

        .login-story {
            position: relative;
            display: flex;
            min-height: 100%;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            padding: 64px clamp(28px, 7vw, 100px);
        }

        .login-story::before,
        .login-story::after {
            position: absolute;
            width: 290px;
            height: 290px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 50%;
            content: "";
            pointer-events: none;
        }

        .login-story::before {
            top: -150px;
            left: -125px;
        }

        .login-story::after {
            right: -165px;
            bottom: -155px;
        }

        .login-story-content {
            position: relative;
            z-index: 1;
            max-width: 470px;
        }

        .login-brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 65px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.3rem;
            font-weight: 700;
            text-decoration: none;
        }

        .login-brand-mark {
            width: 38px;
            height: 38px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: rgba(255, 254, 254, 0.8);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .login-eyebrow {
            color: var(--rose-dark);
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.22em;
            text-transform: uppercase;
        }

        .login-story-content h1 {
            margin: 12px 0 16px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2.7rem, 5vw, 4.7rem);
            font-weight: 400;
            letter-spacing: -0.035em;
            line-height: 1.02;
        }

        .login-story-copy {
            max-width: 390px;
            color: var(--cocoa);
            font-size: 1rem;
        }

        .login-story-note {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            margin-top: 30px;
            color: var(--rose-dark);
            font-family: var(--serif);
            font-size: 1.05rem;
            font-style: italic;
        }

        .login-story-note span {
            font-family: var(--sans);
            font-style: normal;
        }

        .login-panel {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 48px clamp(24px, 5vw, 72px);
        }

        .login-card {
            width: 100%;
            max-width: 520px;
            padding: clamp(28px, 4vw, 48px);
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 24px;
            background: rgba(255, 254, 254, 0.94);
            box-shadow: var(--shadow);
        }

        .login-card h2 {
            margin: 7px 0 5px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 4vw, 2.65rem);
            font-weight: 400;
            line-height: 1.1;
        }

        .login-intro {
            margin-bottom: 25px;
            color: var(--cocoa);
            font-size: 0.9rem;
        }

        .login-message {
            margin-bottom: 18px;
            padding: 12px 14px;
            border-radius: 10px;
            font-size: 0.88rem;
        }

        .login-message ul {
            margin-left: 19px;
        }

        .login-error {
            border: 1px solid #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .login-success {
            border: 1px solid #c8dfc7;
            background: #f2faf1;
            color: #315d34;
            overflow-wrap: anywhere;
        }

        .login-form {
            display: grid;
            gap: 18px;
        }

        .login-field label {
            display: block;
            margin-bottom: 6px;
            color: var(--chocolate);
            font-size: 0.78rem;
            font-weight: 700;
            letter-spacing: 0.035em;
        }

        .login-field input {
            width: 100%;
            min-height: 49px;
            padding: 11px 13px;
            border: 1px solid #ead9d7;
            border-radius: 10px;
            outline: none;
            background: #fffdfb;
            color: var(--chocolate);
            font: inherit;
            font-size: 0.92rem;
            transition: border-color 180ms ease, box-shadow 180ms ease;
        }

        .login-field input:focus {
            border-color: var(--rose);
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.15);
        }

        .login-form-options {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .show-login-password {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: var(--cocoa);
            cursor: pointer;
            font-size: 0.8rem;
        }

        .show-login-password input {
            accent-color: var(--rose-dark);
        }

        .login-form-options a,
        .login-links a {
            color: var(--rose-dark);
            font-size: 0.82rem;
            font-weight: 700;
            text-decoration-thickness: 1px;
            text-underline-offset: 3px;
        }

        .login-submit {
            width: 100%;
            min-height: 50px;
            margin-top: 3px;
            border: 0;
            border-radius: 999px;
            background: var(--chocolate);
            box-shadow: 0 9px 22px rgba(72, 43, 37, 0.15);
            color: var(--white);
            cursor: pointer;
            font: inherit;
            font-size: 0.8rem;
            font-weight: 700;
            letter-spacing: 0.11em;
            text-transform: uppercase;
            transition: background 180ms ease, transform 180ms ease, box-shadow 180ms ease;
        }

        .login-submit:hover,
        .login-submit:focus-visible {
            background: var(--rose-dark);
            box-shadow: 0 12px 26px rgba(72, 43, 37, 0.2);
            transform: translateY(-2px);
        }

        .login-links {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 12px;
            margin-top: 23px;
            color: var(--cocoa);
            font-size: 0.82rem;
        }

        @media (max-width: 900px) {
            .login-page {
                grid-template-columns: minmax(0, 0.8fr) minmax(400px, 1.2fr);
            }

            .login-story {
                padding: 42px 28px;
            }

            .login-brand {
                margin-bottom: 48px;
            }

            .login-panel {
                padding: 32px 24px;
            }
        }

        @media (max-width: 700px) {
            .login-page {
                grid-template-columns: 1fr;
            }

            .login-story {
                min-height: auto;
                justify-content: flex-start;
                padding: 26px 22px 10px;
            }

            .login-brand {
                margin-bottom: 25px;
            }

            .login-story-content h1 {
                margin: 7px 0 9px;
                font-size: clamp(2.35rem, 10vw, 3.2rem);
            }

            .login-story-copy {
                max-width: 500px;
                font-size: 0.9rem;
            }

            .login-story-note {
                margin-top: 12px;
                font-size: 0.92rem;
            }

            .login-panel {
                padding: 22px 18px 34px;
            }

            .login-card {
                max-width: 540px;
                padding: 27px 22px;
                border-radius: 19px;
            }
        }

        @media (max-width: 460px) {
            .login-links {
                flex-direction: column;
            }
        }
    </style>
</head>
<body>
    <main class="login-page">
        <section class="login-story" aria-labelledby="welcome-title">
            <div class="login-story-content">
                <a class="login-brand" href="index.php" aria-label="MGA SweetSync homepage">
                    <span class="login-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync</span>
                </a>
                <p class="login-eyebrow">A sweeter kind of welcome</p>
                <h1 id="welcome-title">Your favourite treats are waiting.</h1>
                <p class="login-story-copy">Sign in to continue your SweetSync journey and keep the good moments close.</p>
                <p class="login-story-note"><span aria-hidden="true">&#10047;</span> Freshly made, warmly shared.</p>
            </div>
        </section>

        <section class="login-panel" aria-labelledby="login-title">
            <div class="login-card">
                <p class="login-eyebrow">Welcome back</p>
                <h2 id="login-title">Sign in to SweetSync</h2>
                <p class="login-intro">Enter your account details to continue.</p>

                <?php if ($errors): ?>
                    <div class="login-message login-error" role="alert">
                        <ul>
                            <?php foreach ($errors as $error): ?>
                                <li><?php echo escapeLoginHtml($error); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <?php if ($successMessage !== ''): ?>
                    <p class="login-message login-success" role="status"><?php echo escapeLoginHtml($successMessage); ?></p>
                <?php endif; ?>

                <form class="login-form" method="post" action="login.php">
                    <input type="hidden" name="csrf_token" value="<?php echo escapeLoginHtml($_SESSION['login_csrf_token']); ?>">

                    <div class="login-field">
                        <label for="email">Email address</label>
                        <input id="email" name="email" type="email" autocomplete="username" maxlength="191" required value="<?php echo escapeLoginHtml($email); ?>">
                    </div>

                    <div class="login-field">
                        <label for="password">Password</label>
                        <input id="password" name="password" type="password" autocomplete="current-password" required>
                    </div>

                    <div class="login-form-options">
                        <label class="show-login-password" for="show-password">
                            <input id="show-password" type="checkbox">
                            Show password
                        </label>
                        <a href="forgot_password.php">Forgot password?</a>
                    </div>

                    <button class="login-submit" type="submit">Login</button>
                </form>

                <div class="login-links">
                    <span>New to SweetSync? <a href="register.php">Create an account</a></span>
                    <a href="index.php">Back to homepage</a>
                </div>
            </div>
        </section>
    </main>

    <script>
        (function () {
            var visibilityToggle = document.getElementById('show-password');
            var passwordField = document.getElementById('password');

            visibilityToggle.addEventListener('change', function () {
                passwordField.type = visibilityToggle.checked ? 'text' : 'password';
            });
        }());
    </script>
</body>
</html>
