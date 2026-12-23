<?php
require_once __DIR__ . '/includes/auth.php';

if (!app_start_session()) {
    http_response_code(500);
    exit('Unable to start a secure session. Please try again later.');
}

$csrfToken = app_csrf_token();
if ($csrfToken === '') {
    http_response_code(500);
    exit('Unable to prepare a secure form. Please try again later.');
}

function forgotPasswordEscape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$email = '';
$errors = [];
$successMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = isset($_POST['email']) && is_string($_POST['email'])
        ? trim($_POST['email'])
        : '';
    $submittedCsrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : '';

    if (!app_validate_csrf_token($submittedCsrfToken)) {
        $errors[] = 'Your form session has expired. Refresh the page and try again.';
    }

    if ($email === '' || strlen($email) > 191 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    }

    if (!$errors) {
        try {
            require_once __DIR__ . '/config/database.php';

            $userQuery = $pdo->prepare(
                'SELECT id, email
                 FROM users
                 WHERE email = :email
                 LIMIT 1'
            );
            $userQuery->execute(['email' => $email]);
            $user = $userQuery->fetch();

            if ($user && filter_var($user['email'], FILTER_VALIDATE_EMAIL)) {
                $token = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $token);

                $insertReset = $pdo->prepare(
                    'INSERT INTO password_resets (user_id, token_hash, expires_at)
                     VALUES (:user_id, :token_hash, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 1 HOUR))'
                );
                $insertReset->execute([
                    'user_id' => $user['id'],
                    'token_hash' => $tokenHash,
                ]);

                // This local URL must be changed to the canonical HTTPS URL before deployment.
                $resetLink = 'http://localhost/MGASweetSync/reset_password.php#' . $token;
                $subject = 'Reset your MGA SweetSync password';
                $message = "A password reset was requested for your MGA SweetSync account.\n\n"
                    . "Open this link within one hour to choose a new password:\n"
                    . $resetLink
                    . "\n\nIf you did not request this change, you can ignore this email.";
                $headers = "From: MGA SweetSync <no-reply@localhost>\r\n"
                    . "Content-Type: text/plain; charset=UTF-8";

                if (!mail($user['email'], $subject, $message, $headers)) {
                    error_log('Password reset email delivery failed.');
                }
            }

            $successMessage = 'If an account matches that email address, a reset link will be sent when email delivery is available. If no email arrives, contact the bakery administrator.';
        } catch (PDOException $exception) {
            error_log('Password reset request could not be processed.');
            $errors[] = 'We could not process your request right now. Please try again later.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>Forgot Password | MGA SweetSync</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .reset-page {
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 32px 18px;
            background:
                radial-gradient(circle at 15% 10%, rgba(255, 255, 255, 0.8), transparent 32%),
                linear-gradient(135deg, #fff8f5, var(--pink));
        }

        .reset-card {
            width: min(100%, 520px);
            padding: clamp(26px, 5vw, 46px);
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 22px;
            background: rgba(255, 254, 254, 0.96);
            box-shadow: var(--shadow);
        }

        .reset-brand {
            margin-bottom: 24px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.35rem;
            font-weight: 700;
        }

        .reset-card h1 {
            margin-bottom: 8px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(1.9rem, 6vw, 2.5rem);
            font-weight: 400;
            line-height: 1.15;
        }

        .reset-copy {
            margin-bottom: 22px;
            color: var(--cocoa);
            font-size: 0.92rem;
        }

        .reset-field label {
            display: block;
            margin-bottom: 6px;
            color: var(--chocolate);
            font-size: 0.82rem;
            font-weight: 700;
        }

        .reset-field input {
            width: 100%;
            min-height: 49px;
            padding: 11px 13px;
            border: 1px solid #ead9d7;
            border-radius: 10px;
            outline: none;
            background: #fffdfb;
            color: var(--chocolate);
            font: inherit;
        }

        .reset-field input:focus {
            border-color: var(--rose);
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.15);
        }

        .reset-form {
            display: grid;
            gap: 16px;
        }

        .reset-button {
            min-height: 50px;
            border: 0;
            border-radius: 999px;
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
            font: inherit;
            font-size: 0.82rem;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        .reset-button:hover,
        .reset-button:focus-visible {
            background: var(--rose-dark);
        }

        .reset-message {
            margin: 0 0 18px;
            padding: 12px 14px;
            border-radius: 10px;
            font-size: 0.88rem;
            overflow-wrap: anywhere;
        }

        .reset-error {
            border: 1px solid #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .reset-success {
            border: 1px solid #c8dfc7;
            background: #f2faf1;
            color: #315d34;
        }

        .reset-back {
            margin-top: 20px;
            color: var(--rose-dark);
            font-size: 0.88rem;
            font-weight: 700;
        }

        .reset-back a {
            text-underline-offset: 3px;
        }
    </style>
</head>
<body>
    <main class="reset-page">
        <section class="reset-card" aria-labelledby="reset-title">
            <p class="reset-brand">MGA SweetSync</p>
            <h1 id="reset-title">Forgot your password?</h1>
            <p class="reset-copy">Enter the email address associated with your account. If it matches an account, we will provide reset instructions when email delivery is available.</p>

            <?php if ($errors): ?>
                <div class="reset-message reset-error" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo forgotPasswordEscape($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($successMessage !== ''): ?>
                <p class="reset-message reset-success" role="status"><?php echo forgotPasswordEscape($successMessage); ?></p>
            <?php endif; ?>

            <form class="reset-form" method="post" action="forgot_password.php">
                <input type="hidden" name="csrf_token" value="<?php echo forgotPasswordEscape($csrfToken); ?>">
                <div class="reset-field">
                    <label for="email">Email address</label>
                    <input id="email" name="email" type="email" autocomplete="email" maxlength="191" required value="<?php echo forgotPasswordEscape($email); ?>">
                </div>
                <button class="reset-button" type="submit">Send reset link</button>
            </form>

            <p class="reset-back"><a href="login.php">Back to login</a></p>
        </section>
    </main>
</body>
</html>
