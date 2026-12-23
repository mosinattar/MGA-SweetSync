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

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('This request method is not supported.');
}

$csrfToken = app_csrf_token();
if ($csrfToken === '') {
    http_response_code(500);
    exit('Unable to prepare a secure form. Please try again.');
}

function customer_profile_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function customer_profile_text_length($value)
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    $characterCount = preg_match_all('/./us', $value, $matches);
    return $characterCount === false ? strlen($value) : $characterCount;
}

$profile = null;
$displayName = '';
$displayPhone = '';
$errors = [];
$pageError = '';
$successMessage = isset($_SESSION['profile_success']) && is_string($_SESSION['profile_success'])
    ? $_SESSION['profile_success']
    : '';
unset($_SESSION['profile_success']);
$logoutToken = isset($_SESSION['login_csrf_token']) && is_string($_SESSION['login_csrf_token'])
    ? $_SESSION['login_csrf_token']
    : '';

try {
    require_once __DIR__ . '/../config/database.php';

    $profileQuery = $pdo->prepare(
        'SELECT name, email, phone
         FROM users
         WHERE id = :user_id
         LIMIT 1'
    );
    $profileQuery->execute(['user_id' => $customer['user_id']]);
    $profile = $profileQuery->fetch();

    if (!$profile) {
        http_response_code(404);
        $pageError = 'We could not load your profile. Please sign in again.';
    } else {
        $displayName = (string) $profile['name'];
        $displayPhone = $profile['phone'] === null ? '' : (string) $profile['phone'];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $displayName = isset($_POST['name']) && is_string($_POST['name'])
                ? trim($_POST['name'])
                : '';
            $displayPhone = isset($_POST['phone']) && is_string($_POST['phone'])
                ? trim($_POST['phone'])
                : '';
            $submittedCsrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
                ? $_POST['csrf_token']
                : '';

            if (!app_validate_csrf_token($submittedCsrfToken)) {
                $errors[] = 'Your form session has expired. Refresh the page and try again.';
            }

            if ($displayName === '') {
                $errors[] = 'Enter your full name.';
            } elseif (customer_profile_text_length($displayName) > 100) {
                $errors[] = 'Your name must be 100 characters or fewer.';
            } elseif (preg_match('/\p{L}/u', $displayName) !== 1) {
                $errors[] = 'Your name must contain at least one letter.';
            }

            if ($displayPhone === '') {
                $errors[] = 'Enter your mobile number.';
            } elseif (!preg_match('/\A[0-9]{10}\z/', $displayPhone)) {
                $errors[] = 'Enter exactly 10 digits for an Indian mobile number.';
            } elseif (preg_match('/\A([0-9])\1{9}\z/', $displayPhone)) {
                $errors[] = 'A mobile number cannot contain the same digit ten times.';
            } elseif (!preg_match('/\A[6-9][0-9]{9}\z/', $displayPhone)) {
                $errors[] = 'Enter a valid Indian mobile number starting with 6, 7, 8, or 9.';
            }

            if (!$errors) {
                $updateProfile = $pdo->prepare(
                    'UPDATE users
                     SET name = :name, phone = :phone
                     WHERE id = :user_id'
                );
                $updateProfile->execute([
                    'name' => $displayName,
                    'phone' => $displayPhone,
                    'user_id' => $customer['user_id'],
                ]);

                $profileQuery->execute(['user_id' => $customer['user_id']]);
                $profile = $profileQuery->fetch();

                if (!$profile) {
                    http_response_code(404);
                    $pageError = 'We could not load your profile. Please sign in again.';
                } else {
                    $_SESSION['name'] = $profile['name'];
                    $_SESSION['email'] = $profile['email'];
                    $_SESSION['profile_success'] = 'Your profile has been updated successfully.';
                    header('Location: profile.php', true, 303);
                    exit;
                }
            }
        }
    }
} catch (PDOException $exception) {
    error_log('Customer profile operation failed: ' . $exception->getMessage());
    $pageError = 'We could not load or update your profile right now. Please try again later.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="View and update your MGA SweetSync customer profile.">
    <title>My Profile | MGA SweetSync</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .profile-page {
            min-height: 100vh;
            background:
                radial-gradient(circle at 92% 10%, rgba(247, 220, 226, 0.62), transparent 25%),
                var(--cream);
        }

        .profile-header {
            background: rgba(255, 250, 244, 0.94);
            border-bottom: 1px solid rgba(142, 70, 88, 0.1);
        }

        .profile-nav {
            min-height: 78px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
        }

        .profile-brand {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: 1.3rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
        }

        .profile-links {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: clamp(12px, 2vw, 26px);
            list-style: none;
        }

        .profile-links a {
            color: var(--cocoa);
            font-size: 0.86rem;
            font-weight: 700;
            text-decoration: none;
        }

        .profile-links a:hover,
        .profile-links a:focus-visible {
            color: var(--rose-dark);
        }

        .profile-logout {
            padding: 10px 15px;
            border: 0;
            border-radius: 999px;
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
            font: inherit;
            font-size: 0.78rem;
            font-weight: 700;
        }

        .profile-main {
            width: min(760px, calc(100% - 36px));
            margin: 0 auto;
            padding-top: clamp(34px, 6vw, 66px);
            padding-bottom: 64px;
        }

        .profile-heading {
            margin-bottom: 25px;
        }

        .profile-eyebrow {
            margin-bottom: 6px;
            color: var(--rose-dark);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .profile-heading h1 {
            color: var(--chocolate);
            font-family: var(--serif);
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 400;
            line-height: 1.1;
        }

        .profile-heading p:last-child {
            margin-top: 9px;
            color: var(--cocoa);
        }

        .profile-card {
            padding: clamp(22px, 4vw, 38px);
            border: 1px solid rgba(142, 70, 88, 0.1);
            border-radius: 20px;
            background: rgba(255, 254, 254, 0.95);
            box-shadow: var(--shadow);
        }

        .profile-field {
            margin-bottom: 20px;
        }

        .profile-field label,
        .profile-field dt {
            display: block;
            margin-bottom: 7px;
            color: var(--chocolate);
            font-size: 0.8rem;
            font-weight: 700;
        }

        .profile-field input,
        .profile-value {
            width: 100%;
            min-height: 49px;
            padding: 12px 14px;
            border: 1px solid #ead9d7;
            border-radius: 10px;
            background: #fffdfb;
            color: var(--cocoa);
            font: inherit;
        }

        .profile-field input:focus {
            border-color: var(--rose);
            outline: none;
            box-shadow: 0 0 0 3px rgba(189, 109, 128, 0.15);
        }

        .profile-value {
            overflow-wrap: anywhere;
        }

        .profile-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 14px;
            margin-top: 6px;
        }

        .profile-submit {
            min-height: 48px;
            padding: 0 24px;
            border: 0;
            border-radius: 999px;
            background: var(--chocolate);
            color: var(--white);
            cursor: pointer;
            font: inherit;
            font-size: 0.82rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .profile-submit:hover,
        .profile-submit:focus-visible {
            background: var(--rose-dark);
        }

        .profile-back {
            color: var(--rose-dark);
            font-size: 0.86rem;
            font-weight: 700;
            text-underline-offset: 3px;
        }

        .profile-message {
            margin-bottom: 18px;
            padding: 13px 15px;
            border-radius: 10px;
            font-size: 0.88rem;
            overflow-wrap: anywhere;
        }

        .profile-error {
            border: 1px solid #e8bbc3;
            background: #fff3f4;
            color: #752f40;
        }

        .profile-success {
            border: 1px solid #c8dfc7;
            background: #f2faf1;
            color: #315d34;
        }

        @media (max-width: 620px) {
            .profile-nav {
                align-items: flex-start;
                flex-direction: column;
                padding-top: 16px;
                padding-bottom: 16px;
            }

            .profile-links {
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
                gap: 12px 18px;
            }

            .profile-main {
                padding-top: 32px;
            }

            .profile-actions {
                align-items: stretch;
                flex-direction: column;
            }
        }
    </style>
</head>
<body>
    <div class="profile-page">
        <header class="profile-header">
            <nav class="container profile-nav" aria-label="Customer navigation">
                <a class="profile-brand" href="../index.php">MGA SweetSync</a>
                <ul class="profile-links">
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="order-history.php">Order History</a></li>
                    <li><a href="profile.php" aria-current="page">My Profile</a></li>
                    <li>
                        <?php if ($logoutToken !== ''): ?>
                            <form method="post" action="../logout.php">
                                <input type="hidden" name="csrf_token" value="<?php echo customer_profile_escape($logoutToken); ?>">
                                <button class="profile-logout" type="submit">Secure Logout</button>
                            </form>
                        <?php else: ?>
                            <span>Logout is unavailable; please sign in again.</span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="profile-main">
            <header class="profile-heading">
                <p class="profile-eyebrow">Your SweetSync account</p>
                <h1>My Profile</h1>
                <p>Keep your name and mobile number up to date.</p>
            </header>

            <?php if ($successMessage !== ''): ?>
                <p class="profile-message profile-success" role="status"><?php echo customer_profile_escape($successMessage); ?></p>
            <?php endif; ?>

            <?php if ($pageError !== ''): ?>
                <p class="profile-message profile-error" role="alert"><?php echo customer_profile_escape($pageError); ?></p>
            <?php elseif ($profile): ?>
                <?php if ($errors): ?>
                    <div class="profile-message profile-error" role="alert">
                        <ul>
                            <?php foreach ($errors as $error): ?>
                                <li><?php echo customer_profile_escape($error); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <section class="profile-card" aria-label="Customer profile details">
                    <dl class="profile-field">
                        <dt>Email Address</dt>
                        <dd class="profile-value"><?php echo customer_profile_escape($profile['email']); ?></dd>
                    </dl>

                    <form method="post" action="profile.php">
                        <input type="hidden" name="csrf_token" value="<?php echo customer_profile_escape($csrfToken); ?>">

                        <div class="profile-field">
                            <label for="name">Full Name</label>
                            <input id="name" name="name" type="text" autocomplete="name" maxlength="100" required value="<?php echo customer_profile_escape($displayName); ?>">
                        </div>

                        <div class="profile-field">
                            <label for="phone">Mobile Number</label>
                            <input id="phone" name="phone" type="tel" autocomplete="tel" inputmode="numeric" minlength="10" maxlength="10" pattern="[6-9][0-9]{9}" title="Enter a 10-digit Indian mobile number starting with 6, 7, 8, or 9." required value="<?php echo customer_profile_escape($displayPhone); ?>">
                        </div>

                        <div class="profile-actions">
                            <button class="profile-submit" type="submit">Save Profile</button>
                            <a class="profile-back" href="dashboard.php">Back to Dashboard</a>
                        </div>
                    </form>
                </section>
            <?php endif; ?>
        </main>
    </div>
</body>
</html>
