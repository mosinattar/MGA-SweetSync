<?php
require_once __DIR__ . '/includes/auth.php';

if (!app_start_session()) {
    http_response_code(500);
    exit('Unable to start a secure session. Please try again later.');
}

app_disable_protected_page_caching();
if (!headers_sent()) {
    header('Referrer-Policy: no-referrer');
}

$csrfToken = app_csrf_token();
if ($csrfToken === '') {
    http_response_code(500);
    exit('Unable to prepare a secure form. Please try again later.');
}

function resetPasswordEscape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function resetPasswordLength($value)
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    return strlen($value);
}

$errors = [];
$success = false;
$formToken = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formToken = isset($_POST['reset_token']) && is_string($_POST['reset_token'])
        ? $_POST['reset_token']
        : '';
    $submittedCsrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : '';
    $password = isset($_POST['password']) && is_string($_POST['password'])
        ? $_POST['password']
        : '';
    $confirmPassword = isset($_POST['confirm_password']) && is_string($_POST['confirm_password'])
        ? $_POST['confirm_password']
        : '';

    if (!app_validate_csrf_token($submittedCsrfToken)) {
        $errors[] = 'Your form session has expired. Refresh the page and try again.';
    }

    if (!preg_match('/\A[a-f0-9]{64}\z/i', $formToken)) {
        $errors[] = 'This password reset link is invalid or has expired.';
    }

    if ($password === '' || resetPasswordLength($password) < 8) {
        $errors[] = 'Your password must be at least 8 characters long.';
    }

    if ($confirmPassword === '' || $password !== $confirmPassword) {
        $errors[] = 'The passwords do not match.';
    }

    if (!$errors) {
        try {
            require_once __DIR__ . '/config/database.php';
            $pdo->beginTransaction();

            $resetQuery = $pdo->prepare(
                'SELECT id, user_id
                 FROM password_resets
                 WHERE token_hash = :token_hash
                   AND used_at IS NULL
                   AND expires_at > CURRENT_TIMESTAMP
                 LIMIT 1
                 FOR UPDATE'
            );
            $resetQuery->execute(['token_hash' => hash('sha256', $formToken)]);
            $resetRecord = $resetQuery->fetch();

            if (!$resetRecord) {
                $pdo->rollBack();
                $errors[] = 'This password reset link is invalid or has expired.';
            } else {
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                if ($passwordHash === false) {
                    $pdo->rollBack();
                    error_log('Password reset could not hash a new password.');
                    $errors[] = 'We could not reset your password right now. Please try again later.';
                } else {
                    $updateUser = $pdo->prepare(
                        'UPDATE users
                         SET password_hash = :password_hash
                         WHERE id = :user_id'
                    );
                    $updateUser->execute([
                        'password_hash' => $passwordHash,
                        'user_id' => $resetRecord['user_id'],
                    ]);

                    $useToken = $pdo->prepare(
                        'UPDATE password_resets
                         SET used_at = CURRENT_TIMESTAMP
                         WHERE id = :id
                           AND used_at IS NULL
                           AND expires_at > CURRENT_TIMESTAMP'
                    );
                    $useToken->execute(['id' => $resetRecord['id']]);

                    if ($updateUser->rowCount() !== 1 || $useToken->rowCount() !== 1) {
                        $pdo->rollBack();
                        $errors[] = 'This password reset link is invalid or has expired.';
                    } else {
                        $pdo->commit();
                        $success = true;
                        $formToken = '';
                    }
                }
            }
        } catch (PDOException $exception) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Password reset could not be completed.');
            $errors[] = 'We could not reset your password right now. Please try again later.';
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
    <title>Reset Password | MGA SweetSync</title>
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

        .reset-button:disabled {
            cursor: not-allowed;
            opacity: 0.55;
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
            <h1 id="reset-title">Choose a new password</h1>
            <p class="reset-copy">Use the form below to set a new password for your account.</p>

            <?php if ($errors): ?>
                <div class="reset-message reset-error" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo resetPasswordEscape($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <p class="reset-message reset-success" role="status">Your password has been reset. You can now sign in with your new password.</p>
            <?php else: ?>
                <p id="token-status" class="reset-copy" role="status">Checking the reset link…</p>
                <form id="reset-form" class="reset-form" method="post" action="reset_password.php">
                    <input type="hidden" name="csrf_token" value="<?php echo resetPasswordEscape($csrfToken); ?>">
                    <input id="reset-token" type="hidden" name="reset_token" value="<?php echo resetPasswordEscape($formToken); ?>">
                    <div class="reset-field">
                        <label for="password">New password</label>
                        <input id="password" name="password" type="password" autocomplete="new-password" minlength="8" required>
                    </div>
                    <div class="reset-field">
                        <label for="confirm-password">Confirm new password</label>
                        <input id="confirm-password" name="confirm_password" type="password" autocomplete="new-password" minlength="8" required>
                    </div>
                    <button id="reset-button" class="reset-button" type="submit" disabled>Reset password</button>
                </form>
            <?php endif; ?>

            <p class="reset-back"><a href="login.php">Back to login</a></p>
        </section>
    </main>
    <?php if (!$success): ?>
        <script>
            (function () {
                var tokenField = document.getElementById('reset-token');
                var status = document.getElementById('token-status');
                var button = document.getElementById('reset-button');
                var fragmentToken = window.location.hash.substring(1);

                if (/^[a-f0-9]{64}$/i.test(fragmentToken)) {
                    tokenField.value = fragmentToken;
                }

                if (window.location.hash && window.history && window.history.replaceState) {
                    window.history.replaceState(null, document.title, window.location.pathname + window.location.search);
                }

                if (/^[a-f0-9]{64}$/i.test(tokenField.value)) {
                    status.textContent = 'Reset link ready. Choose a new password below.';
                    button.disabled = false;
                } else {
                    status.textContent = 'This reset link is missing or invalid. Request a new link from the forgot password page.';
                }
            }());
        </script>
    <?php endif; ?>
</body>
</html>
