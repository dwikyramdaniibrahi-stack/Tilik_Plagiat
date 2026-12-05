<?php
require_once __DIR__ . '/includes/session.php';

function redirectToAuthPage(string $mode, string $status): void
{
    $query = http_build_query(['mode' => $mode, 'status' => $status]);
    header('Location: index.html?' . $query);
    exit;
}

function redirectToVerification(string $email, string $status): void
{
    $query = http_build_query([
        'mode' => 'verify',
        'email' => $email,
        'status' => $status,
    ]);
    header('Location: index.html?' . $query);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.html');
    exit;
}

$submittedMode = $_POST['action'] ?? '';
$mode = is_string($submittedMode) ? $submittedMode : '';
if (!in_array($mode, ['login', 'register', 'verify', 'resend'], true)) {
    redirectToAuthPage('login', 'invalid');
}
$email = $_POST['email'] ?? '';
$email = is_string($email) ? strtolower(trim($email)) : '';
$token = $_POST['csrf_token'] ?? '';

if (!is_string($token) || !hash_equals(csrfToken(), $token)) {
    if ($mode === 'verify' || $mode === 'resend') {
        redirectToVerification($email, 'csrf');
    }
    redirectToAuthPage($mode, 'csrf');
}

if ($mode === 'verify' || $mode === 'resend') {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        redirectToVerification('', 'email');
    }

    try {
        require_once __DIR__ . '/config/database.php';
        require_once __DIR__ . '/includes/email-verification.php';
        $database = getDatabase();
        $userStatement = $database->prepare(
            'SELECT id, display_name, email, email_verified_at FROM users WHERE email = :email LIMIT 1'
        );
        $userStatement->execute(['email' => $email]);
        $user = $userStatement->fetch();
        if (!$user) {
            redirectToVerification($email, 'verification-invalid');
        }

        if ($user['email_verified_at'] !== null) {
            redirectToAuthPage('login', 'already-verified');
        }

        if ($mode === 'verify') {
            $code = $_POST['otp'] ?? '';
            if (!is_string($code) || !preg_match('/^\d{6}$/', $code)) {
                redirectToVerification($email, 'verification-invalid');
            }

            $result = verifyEmailCode($database, (int) $user['id'], $code);
            if ($result === 'verified') {
                redirectToAuthPage('login', 'verified');
            }
            if ($result === 'already-verified') {
                redirectToAuthPage('login', 'already-verified');
            }

            redirectToVerification($email, 'verification-' . $result);
        }

        try {
            $code = createEmailVerificationCode($database, (int) $user['id']);
        } catch (EmailVerificationRateLimitException $exception) {
            redirectToVerification($email, $exception->getMessage());
        }

        try {
            sendEmailVerificationCode($user['email'], $user['display_name'], $code);
        } catch (Throwable $exception) {
            error_log('Tilik verification email delivery failed: ' . $exception->getMessage());
            redirectToVerification($email, 'email-error');
        }

        redirectToVerification($email, 'verification-sent');
    } catch (PDOException $exception) {
        error_log('Tilik email verification database error: ' . $exception->getMessage());
        redirectToVerification($email, 'database');
    }
}

$password = $_POST['password'] ?? '';
$displayName = $_POST['display_name'] ?? '';
$provinceCode = $_POST['province_code'] ?? '';
$provinceName = $_POST['province_name'] ?? '';
$regencyCode = $_POST['regency_code'] ?? '';
$regencyName = $_POST['regency_name'] ?? '';
$passwordConfirmation = $_POST['password_confirmation'] ?? '';

if (
    !is_string($password) ||
    !is_string($displayName) ||
    !is_string($provinceCode) ||
    !is_string($provinceName) ||
    !is_string($regencyCode) ||
    !is_string($regencyName) ||
    !is_string($passwordConfirmation)
) {
    redirectToAuthPage($mode, 'invalid');
}

if ($mode === 'login') {
    try {
        require_once __DIR__ . '/config/database.php';
        $database = getDatabase();
        $statement = $database->prepare(
            'SELECT id, display_name, email, password_hash, role, email_verified_at
             FROM users WHERE email = :email LIMIT 1'
        );
        $statement->execute(['email' => $email]);
        $user = $statement->fetch();
    } catch (PDOException $exception) {
        error_log('Tilik login database error: ' . $exception->getMessage());
        redirectToAuthPage('login', 'database');
    }

    if (!$user || !password_verify($password, $user['password_hash'])) {
        redirectToAuthPage('login', 'login-invalid');
    }

    if ($user['email_verified_at'] === null) {
        redirectToVerification($email, 'verify-required');
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['display_name'] = $user['display_name'];
    $_SESSION['email'] = $user['email'];
    $_SESSION['role'] = $user['role'] === 'admin' ? 'admin' : 'user';
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    header('Location: app.php');
    exit;
}

$displayName = trim($displayName);
$displayNameLength = preg_match_all('/./us', $displayName);

if ($displayNameLength === false || $displayNameLength < 2 || $displayNameLength > 100) {
    redirectToAuthPage('register', 'name');
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
    redirectToAuthPage('register', 'email');
}

if (strlen($password) < 8 || strlen($password) > 72) {
    redirectToAuthPage('register', 'password');
}

if ($password !== $passwordConfirmation) {
    redirectToAuthPage('register', 'password-mismatch');
}

$provinceName = trim($provinceName);
$regencyName = trim($regencyName);
if (
    !preg_match('/^\d{2}$/', $provinceCode) ||
    !preg_match('/^\d{2}\.\d{2}$/', $regencyCode) ||
    substr($regencyCode, 0, 2) !== $provinceCode ||
    $provinceName === '' ||
    strlen($provinceName) > 100 ||
    $regencyName === '' ||
    strlen($regencyName) > 100
) {
    redirectToAuthPage('register', 'region');
}

try {
    require_once __DIR__ . '/config/database.php';
    require_once __DIR__ . '/includes/email-verification.php';
    $database = getDatabase();
    $database->beginTransaction();
    try {
        $statement = $database->prepare(
            'INSERT INTO users (display_name, email, password_hash, role, email_verified_at, province_code, province_name, regency_code, regency_name)
             VALUES (:display_name, :email, :password_hash, \'user\', NULL, :province_code, :province_name, :regency_code, :regency_name)'
        );
        $statement->execute([
            'display_name' => $displayName,
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'province_code' => $provinceCode,
            'province_name' => $provinceName,
            'regency_code' => $regencyCode,
            'regency_name' => $regencyName,
        ]);
        $userId = (int) $database->lastInsertId();
        $code = createEmailVerificationCode($database, $userId);
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
} catch (PDOException $exception) {
    if ($exception->getCode() === '23000') {
        redirectToAuthPage('register', 'exists');
    }

    error_log('Tilik registration database error: ' . $exception->getMessage());
    redirectToAuthPage('register', 'database');
}

try {
    sendEmailVerificationCode($email, $displayName, $code);
} catch (Throwable $exception) {
    error_log('Tilik verification email delivery failed: ' . $exception->getMessage());
    redirectToVerification($email, 'email-error');
}

redirectToVerification($email, 'verification-sent');
