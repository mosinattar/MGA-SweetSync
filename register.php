<?php
session_start();

if (!isset($_SESSION['registration_csrf_token'])) {
    $_SESSION['registration_csrf_token'] = bin2hex(random_bytes(32));
}

function escapeHtml($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function textLength($value)
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    $characterCount = preg_match_all('/./us', $value, $matches);
    return $characterCount === false ? strlen($value) : $characterCount;
}

function emailDomainHasMxRecord($domain)
{
    if (function_exists('checkdnsrr')) {
        return checkdnsrr($domain, 'MX');
    }

    if (function_exists('getmxrr')) {
        $mailServers = [];
        return getmxrr($domain, $mailServers) && count($mailServers) > 0;
    }

    return null;
}

function validateRegistrationFields($name, $email, $phone, $plainPassword, $confirmPassword)
{
    $validationErrors = [];

    if ($name === '') {
        $validationErrors[] = 'Enter your full name.';
    } elseif (textLength($name) > 100) {
        $validationErrors[] = 'Your name must be 100 characters or fewer.';
    } elseif (preg_match('/\p{L}/u', $name) !== 1) {
        $validationErrors[] = 'Your name must contain at least one letter.';
    }

    if ($email === '') {
        $validationErrors[] = 'Enter your email address.';
    } elseif (strlen($email) > 191 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $validationErrors[] = 'Enter a valid email address.';
    } else {
        $atPosition = strrpos($email, '@');
        $emailDomain = strtolower(substr($email, $atPosition + 1));
        $mxRecordFound = emailDomainHasMxRecord($emailDomain);

        if ($mxRecordFound === false) {
            $validationErrors[] = 'The email domain has no MX record for mail routing. This check does not verify that a specific mailbox exists.';
        }
    }

    if ($phone === '') {
        $validationErrors[] = 'Enter your phone number.';
    } elseif (!preg_match('/^[0-9]{10}$/D', $phone)) {
        $validationErrors[] = 'Enter exactly 10 digits for an Indian mobile number.';
    } elseif (preg_match('/^([0-9])\1{9}$/D', $phone)) {
        $validationErrors[] = 'A mobile number cannot contain the same digit ten times.';
    } elseif (!preg_match('/^[6-9][0-9]{9}$/D', $phone)) {
        $validationErrors[] = 'Enter a valid Indian mobile number starting with 6, 7, 8, or 9.';
    }

    if ($plainPassword === '') {
        $validationErrors[] = 'Create a password.';
    } elseif (textLength($plainPassword) < 8) {
        $validationErrors[] = 'Your password must be at least 8 characters long.';
    }

    if ($confirmPassword === '') {
        $validationErrors[] = 'Confirm your password.';
    } elseif ($plainPassword !== $confirmPassword) {
        $validationErrors[] = 'The passwords do not match.';
    }

    return $validationErrors;
}

function isEmailAlreadyRegistered(PDO $pdo, $email)
{
    $duplicateQuery = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
    $duplicateQuery->execute(['email' => $email]);

    return (bool) $duplicateQuery->fetchColumn();
}

$errors = [];
$name = '';
$email = '';
$phone = '';
$successMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = isset($_POST['name']) && is_string($_POST['name']) ? trim($_POST['name']) : '';
    $email = isset($_POST['email']) && is_string($_POST['email']) ? trim($_POST['email']) : '';
    $phone = isset($_POST['phone']) && is_string($_POST['phone']) ? trim($_POST['phone']) : '';
    $plainPassword = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
    $confirmPassword = isset($_POST['confirm_password']) && is_string($_POST['confirm_password'])
        ? $_POST['confirm_password']
        : '';
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : '';

    if (!hash_equals($_SESSION['registration_csrf_token'], $submittedToken)) {
        $errors[] = 'Your form session has expired. Please try again.';
    }

    $errors = array_merge(
        $errors,
        validateRegistrationFields($name, $email, $phone, $plainPassword, $confirmPassword)
    );

    if (!$errors) {
        try {
            require_once __DIR__ . '/config/database.php';

            if (isEmailAlreadyRegistered($pdo, $email)) {
                $errors[] = 'An account with this email address already exists.';
            } else {
                $passwordHash = password_hash($plainPassword, PASSWORD_DEFAULT);

                if ($passwordHash === false) {
                    throw new RuntimeException('Password hashing failed.');
                }

                $insertUser = $pdo->prepare(
                    'INSERT INTO users (name, email, phone, password_hash, role)
                     VALUES (:name, :email, :phone, :password_hash, :role)'
                );
                $insertUser->execute([
                    'name' => $name,
                    'email' => $email,
                    'phone' => $phone,
                    'password_hash' => $passwordHash,
                    'role' => 'customer',
                ]);

                $_SESSION['registration_success'] = 'Your customer account has been created successfully.';
                unset($_SESSION['registration_csrf_token']);
                header('Location: register.php', true, 303);
                exit;
            }
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                $errors[] = 'An account with this email address already exists.';
            } else {
                error_log('Customer registration database error: ' . $exception->getMessage());
                $errors[] = 'We could not complete your registration right now. Please try again later.';
            }
        } catch (RuntimeException $exception) {
            error_log('Customer registration processing error: ' . $exception->getMessage());
            $errors[] = 'We could not complete your registration right now. Please try again later.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_SESSION['registration_success'])) {
        $successMessage = $_SESSION['registration_success'];
        unset($_SESSION['registration_success']);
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
    <meta name="description" content="Create your MGA SweetSync customer account.">
    <title>Create Account | MGA SweetSync</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .register-page {
            min-height: 100vh;
            display: grid;
            grid-template-columns: minmax(0, 0.9fr) minmax(420px, 1.1fr);
            background:
                radial-gradient(circle at 14% 12%, rgba(255, 255, 255, 0.8), transparent 30%),
                linear-gradient(135deg, #fff8f5, var(--pink));
        }

        .register-story {
            position: relative;
            display: flex;
            min-height: 100%;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            padding: 64px clamp(28px, 7vw, 100px);
        }

        .register-story::before,
        .register-story::after {
            position: absolute;
            width: 290px;
            height: 290px;
            border: 1px solid rgba(142, 70, 88, 0.12);
            border-radius: 50%;
            content: "";
            pointer-events: none;
        }

        .register-story::before {
            top: -150px;
            left: -125px;
        }

        .register-story::after {
            right: -165px;
            bottom: -155px;
        }

        .story-content {
            position: relative;
            z-index: 1;
            max-width: 470px;
        }

        .register-brand {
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

        .register-brand-mark {
            width: 38px;
            height: 38px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: rgba(255, 254, 254, 0.8);
            color: var(--rose-dark);
            font-family: var(--sans);
        }

        .story-eyebrow,
        .form-eyebrow {
            color: var(--rose-dark);
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.22em;
            text-transform: uppercase;
        }

        .story-content h1 {
            margin: 12px 0 16px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2.7rem, 5vw, 4.7rem);
            font-weight: 400;
            letter-spacing: -0.035em;
            line-height: 1.02;
        }

        .story-copy {
            max-width: 390px;
            color: var(--cocoa);
            font-size: 1rem;
        }

        .story-note {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            margin-top: 30px;
            color: var(--rose-dark);
            font-family: var(--serif);
            font-size: 1.05rem;
            font-style: italic;
        }

        .story-note span {
            font-family: var(--sans);
            font-style: normal;
        }

        .register-panel {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 48px clamp(24px, 5vw, 72px);
        }

        .register-card {
            width: 100%;
            max-width: 540px;
            padding: clamp(28px, 4vw, 48px);
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 24px;
            background: rgba(255, 254, 254, 0.94);
            box-shadow: var(--shadow);
        }

        .register-card h2 {
            margin: 7px 0 5px;
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 4vw, 2.65rem);
            font-weight: 400;
            line-height: 1.1;
        }

        .register-intro {
            margin-bottom: 25px;
            color: var(--cocoa);
            font-size: 0.9rem;
        }

        .register-message {
            margin-bottom: 18px;
            padding: 12px 14px;
            border-radius: 10px;
            font-size: 0.88rem;
        }

        .register-message ul {
            margin-left: 19px;
        }

        .register-error {
            border: 1px solid #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .register-success {
            border: 1px solid #c8dfc7;
            background: #f2faf1;
            color: #315d34;
        }

        .register-form {
            display: grid;
            gap: 16px;
        }

        .form-field label {
            display: block;
            margin-bottom: 6px;
            color: var(--chocolate);
            font-size: 0.78rem;
            font-weight: 700;
            letter-spacing: 0.035em;
        }

        .form-field input {
            width: 100%;
            min-height: 48px;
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

        .form-field input:focus {
            border-color: var(--rose);
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.15);
        }

        .password-fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }

        .show-password {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            justify-self: start;
            color: var(--cocoa);
            cursor: pointer;
            font-size: 0.8rem;
        }

        .show-password input {
            accent-color: var(--rose-dark);
        }

        .create-account {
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

        .create-account:hover,
        .create-account:focus-visible {
            background: var(--rose-dark);
            box-shadow: 0 12px 26px rgba(72, 43, 37, 0.2);
            transform: translateY(-2px);
        }

        .register-links {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 12px;
            margin-top: 22px;
            color: var(--cocoa);
            font-size: 0.82rem;
        }

        .register-links a {
            color: var(--rose-dark);
            font-weight: 700;
            text-decoration-thickness: 1px;
            text-underline-offset: 3px;
        }

        @media (max-width: 900px) {
            .register-page {
                grid-template-columns: minmax(0, 0.8fr) minmax(400px, 1.2fr);
            }

            .register-story {
                padding: 42px 28px;
            }

            .register-brand {
                margin-bottom: 48px;
            }

            .register-panel {
                padding: 32px 24px;
            }
        }

        @media (max-width: 700px) {
            .register-page {
                grid-template-columns: 1fr;
            }

            .register-story {
                min-height: auto;
                justify-content: flex-start;
                padding: 26px 22px 10px;
            }

            .register-brand {
                margin-bottom: 25px;
            }

            .story-content h1 {
                margin: 7px 0 9px;
                font-size: clamp(2.35rem, 10vw, 3.2rem);
            }

            .story-copy {
                max-width: 500px;
                font-size: 0.9rem;
            }

            .story-note {
                margin-top: 12px;
                font-size: 0.92rem;
            }

            .register-panel {
                padding: 22px 18px 34px;
            }

            .register-card {
                max-width: 540px;
                padding: 27px 22px;
                border-radius: 19px;
            }
        }

        @media (max-width: 460px) {
            .password-fields {
                grid-template-columns: 1fr;
                gap: 16px;
            }

            .register-links {
                flex-direction: column;
            }
        }
    </style>
</head>
<body>
    <main class="register-page">
        <section class="register-story" aria-labelledby="welcome-title">
            <div class="story-content">
                <a class="register-brand" href="index.php" aria-label="MGA SweetSync homepage">
                    <span class="register-brand-mark" aria-hidden="true">M</span>
                    <span>MGA SweetSync</span>
                </a>
                <p class="story-eyebrow">A sweeter kind of welcome</p>
                <h1 id="welcome-title">Make room for something lovely.</h1>
                <p class="story-copy">Create your customer account and keep all your favourite bakery moments close at hand.</p>
                <p class="story-note"><span aria-hidden="true">&#10047;</span> Freshly made, warmly shared.</p>
            </div>
        </section>

        <section class="register-panel" aria-labelledby="register-title">
            <div class="register-card">
                <p class="form-eyebrow">Join our little bakery</p>
                <h2 id="register-title">Create your account</h2>
                <p class="register-intro">A few details and you’ll be part of the SweetSync family.</p>

                <?php if ($errors): ?>
                    <div class="register-message register-error" role="alert">
                        <ul>
                            <?php foreach ($errors as $error): ?>
                                <li><?php echo escapeHtml($error); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <?php if ($successMessage !== ''): ?>
                    <p class="register-message register-success" role="status"><?php echo escapeHtml($successMessage); ?></p>
                <?php endif; ?>

                <form class="register-form" method="post" action="register.php">
                    <input type="hidden" name="csrf_token" value="<?php echo escapeHtml($_SESSION['registration_csrf_token']); ?>">

                    <div class="form-field">
                        <label for="name">Full name</label>
                        <input id="name" name="name" type="text" autocomplete="name" maxlength="100" required value="<?php echo escapeHtml($name); ?>">
                    </div>

                    <div class="form-field">
                        <label for="email">Email address</label>
                        <input id="email" name="email" type="email" autocomplete="email" maxlength="191" pattern="[^@\s]+@[^@\s]+\.[^@\s]+" required value="<?php echo escapeHtml($email); ?>">
                    </div>

                    <div class="form-field">
                        <label for="phone">Phone number</label>
                        <input id="phone" name="phone" type="tel" autocomplete="tel" inputmode="numeric" minlength="10" maxlength="10" pattern="[6-9][0-9]{9}" title="Enter a 10-digit Indian mobile number starting with 6, 7, 8, or 9." required value="<?php echo escapeHtml($phone); ?>">
                    </div>

                    <div class="password-fields">
                        <div class="form-field">
                            <label for="password">Password</label>
                            <input id="password" name="password" type="password" autocomplete="new-password" minlength="8" required>
                        </div>
                        <div class="form-field">
                            <label for="confirm-password">Confirm password</label>
                            <input id="confirm-password" name="confirm_password" type="password" autocomplete="new-password" minlength="8" required>
                        </div>
                    </div>

                    <label class="show-password" for="show-password">
                        <input id="show-password" type="checkbox">
                        Show passwords
                    </label>

                    <button class="create-account" type="submit">Create Account</button>
                </form>

                <div class="register-links">
                    <span>Already have an account? <a href="login.php">Log in</a></span>
                    <a href="index.php">Back to homepage</a>
                </div>
            </div>
        </section>
    </main>

    <script>
        (function () {
            var visibilityToggle = document.getElementById('show-password');
            var nameField = document.getElementById('name');
            var phoneField = document.getElementById('phone');
            var passwordField = document.getElementById('password');
            var confirmPasswordField = document.getElementById('confirm-password');
            var passwordFields = [
                passwordField,
                confirmPasswordField
            ];

            function validateName() {
                var name = nameField.value.trim();
                nameField.setCustomValidity(
                    name !== '' && !/\p{L}/u.test(name)
                        ? 'Enter a full name containing at least one letter.'
                        : ''
                );
            }

            function validatePhone() {
                var phone = phoneField.value;
                var message = '';

                if (phone !== '' && !/^[0-9]{10}$/.test(phone)) {
                    message = 'Enter exactly 10 digits for an Indian mobile number.';
                } else if (/^([0-9])\1{9}$/.test(phone)) {
                    message = 'A mobile number cannot contain the same digit ten times.';
                } else if (phone !== '' && !/^[6-9][0-9]{9}$/.test(phone)) {
                    message = 'Enter a valid Indian mobile number starting with 6, 7, 8, or 9.';
                }

                phoneField.setCustomValidity(message);
            }

            function validatePasswordConfirmation() {
                confirmPasswordField.setCustomValidity(
                    confirmPasswordField.value !== ''
                    && passwordField.value !== confirmPasswordField.value
                        ? 'The passwords do not match.'
                        : ''
                );
            }

            nameField.addEventListener('input', validateName);
            phoneField.addEventListener('input', validatePhone);
            passwordField.addEventListener('input', validatePasswordConfirmation);
            confirmPasswordField.addEventListener('input', validatePasswordConfirmation);

            visibilityToggle.addEventListener('change', function () {
                var inputType = visibilityToggle.checked ? 'text' : 'password';

                passwordFields.forEach(function (field) {
                    field.type = inputType;
                });
            });
        }());
    </script>
</body>
</html>
