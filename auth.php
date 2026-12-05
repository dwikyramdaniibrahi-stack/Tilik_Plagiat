<?php
require_once __DIR__ . '/includes/session.php';

function expectsJsonResponse(): bool
{
    $requestedWith = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    return $requestedWith === 'fetch' ||
        (is_string($accept) && strpos($accept, 'application/json') !== false);
}

function respondWithJson(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function redirectToAuthPage(string $mode, string $status): void
{
    if (expectsJsonResponse()) {
        $messages = [
            'csrf' => 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba lagi.',
            'invalid' => 'Periksa kembali data yang dimasukkan.',
            'name' => 'Nama lengkap harus berisi 2 sampai 100 karakter.',
            'email' => 'Masukkan alamat email yang valid, maksimal 254 byte.',
            'region' => 'Pilih provinsi dan kabupaten/kota yang valid sebelum mendaftar.',
            'password' => 'Kata sandi harus berisi 8 sampai 72 byte.',
            'password-mismatch' => 'Konfirmasi kata sandi belum sama.',
            'exists' => 'Email tersebut sudah terdaftar. Silakan masuk atau gunakan email lain.',
            'database' => 'Data pendaftaran gagal disimpan. Periksa koneksi database.',
        ];
        $statusCodes = [
            'csrf' => 403,
            'invalid' => 400,
            'exists' => 409,
            'database' => 503,
        ];
        respondWithJson([
            'ok' => false,
            'error' => $messages[$status] ?? 'Pendaftaran tidak dapat diproses.',
        ], $statusCodes[$status] ?? 422);
    }

    $query = http_build_query(['mode' => $mode, 'status' => $status]);
    header('Location: index.html?' . $query);
    exit;
}

function maskEmailAddress(string $email): string
{
    $parts = explode('@', $email, 2);
    return substr($parts[0], 0, 1) . '***@' . $parts[1];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.html');
    exit;
}

$submittedMode = $_POST['action'] ?? '';
$mode = is_string($submittedMode) ? $submittedMode : '';
if (!in_array($mode, ['login', 'register'], true)) {
    redirectToAuthPage('login', 'invalid');
}
$email = $_POST['email'] ?? '';
$email = is_string($email) ? strtolower(trim($email)) : '';
$token = $_POST['csrf_token'] ?? '';

if (!is_string($token) || !hash_equals(csrfToken(), $token)) {
    redirectToAuthPage($mode, 'csrf');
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

$email = strtolower(trim($email));

if ($mode === 'login') {
    try {
        require_once __DIR__ . '/config/database.php';
        $database = getDatabase();
        $statement = $database->prepare(
            'SELECT id, display_name, email, password_hash, role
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
    require_once __DIR__ . '/config/mail.php';
    $database = getDatabase();
    $database->exec(
        'DELETE FROM pending_registrations WHERE otp_expires_at <= UTC_TIMESTAMP()'
    );
    $database->beginTransaction();
    try {
        $existingUser = $database->prepare('SELECT id FROM users WHERE email = :email FOR UPDATE');
        $existingUser->execute(['email' => $email]);
        if ($existingUser->fetch()) {
            $database->rollBack();
            redirectToAuthPage('register', 'exists');
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $statement = $database->prepare(
            'INSERT INTO pending_registrations
                (display_name, email, password_hash, province_code, province_name,
                 regency_code, regency_name, otp_hash, otp_expires_at, attempts, last_sent_at)
             VALUES
                (:display_name, :email, :password_hash, :province_code, :province_name,
                 :regency_code, :regency_name, :otp_hash,
                 DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE), 0, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                display_name = VALUES(display_name),
                password_hash = VALUES(password_hash),
                province_code = VALUES(province_code),
                province_name = VALUES(province_name),
                regency_code = VALUES(regency_code),
                regency_name = VALUES(regency_name),
                otp_hash = VALUES(otp_hash),
                otp_expires_at = VALUES(otp_expires_at),
                attempts = 0,
                last_sent_at = UTC_TIMESTAMP(),
                created_at = UTC_TIMESTAMP()'
        );
        $statement->execute([
            'display_name' => $displayName,
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'province_code' => $provinceCode,
            'province_name' => $provinceName,
            'regency_code' => $regencyCode,
            'regency_name' => $regencyName,
            'otp_hash' => password_hash($otp, PASSWORD_DEFAULT),
        ]);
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

$_SESSION['pending_email'] = $email;
if (!sendOtpEmail($email, $displayName, $otp)) {
    if (expectsJsonResponse()) {
        respondWithJson([
            'ok' => false,
            'error' => 'Kode verifikasi gagal dikirim. Periksa pengaturan email server.',
            'email_masked' => maskEmailAddress($email),
            'resend_after' => 60,
        ], 502);
    }
    header('Location: index.html?mode=verify&status=mail-failed');
    exit;
}

if (expectsJsonResponse()) {
    respondWithJson([
        'ok' => true,
        'email_masked' => maskEmailAddress($email),
        'resend_after' => 60,
    ]);
}

header('Location: index.html?mode=verify&status=otp-sent');
exit;
