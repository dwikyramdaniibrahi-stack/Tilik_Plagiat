<?php
require_once __DIR__ . '/includes/session.php';

function respondWithOtpJson(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    respondWithOtpJson(['ok' => false, 'error' => 'Metode permintaan tidak didukung.'], 405);
}

$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!is_string($token) || !hash_equals(csrfToken(), $token)) {
    respondWithOtpJson(['ok' => false, 'error' => 'Sesi keamanan tidak valid. Muat ulang halaman.'], 403);
}

if (!isset($_SESSION['pending_email']) || !is_string($_SESSION['pending_email'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        respondWithOtpJson(['ok' => false, 'error' => 'Sesi verifikasi tidak ditemukan.'], 401);
    }
    respondWithOtpJson(['ok' => false, 'error' => 'Sesi verifikasi berakhir. Daftar kembali.'], 401);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $emailParts = explode('@', $_SESSION['pending_email'], 2);
    if (count($emailParts) !== 2) {
        respondWithOtpJson(['ok' => false, 'error' => 'Sesi verifikasi tidak valid.'], 401);
    }

    respondWithOtpJson([
        'ok' => true,
        'email_masked' => substr($emailParts[0], 0, 1) . '***@' . $emailParts[1],
    ]);
}

$payload = json_decode(file_get_contents('php://input') ?: '', true);
$code = is_array($payload) ? ($payload['code'] ?? null) : null;
if (!is_string($code) || !preg_match('/^\d{6}$/', $code)) {
    respondWithOtpJson(['ok' => false, 'error' => 'Masukkan kode OTP 6 digit yang valid.'], 422);
}

try {
    require_once __DIR__ . '/config/database.php';
    $database = getDatabase();
    $database->beginTransaction();

    $statement = $database->prepare(
        'SELECT id, display_name, email, password_hash, province_code, province_name,
                regency_code, regency_name, otp_hash, attempts,
                (otp_expires_at <= UTC_TIMESTAMP()) AS is_expired
         FROM pending_registrations WHERE email = :email FOR UPDATE'
    );
    $statement->execute(['email' => $_SESSION['pending_email']]);
    $pending = $statement->fetch();

    if (!$pending) {
        $database->commit();
        unset($_SESSION['pending_email']);
        respondWithOtpJson(['ok' => false, 'error' => 'Kode OTP kedaluwarsa. Daftar kembali.'], 410);
    }

    if ((int) $pending['attempts'] >= 5) {
        $database->commit();
        respondWithOtpJson(['ok' => false, 'error' => 'Batas 5 percobaan tercapai. Kirim ulang kode.'], 423);
    }

    if ((int) $pending['is_expired'] === 1) {
        $database->commit();
        respondWithOtpJson(['ok' => false, 'error' => 'Kode OTP sudah kedaluwarsa. Kirim ulang kode.'], 410);
    }

    if (!password_verify($code, $pending['otp_hash'])) {
        $attempts = (int) $pending['attempts'] + 1;
        if ($attempts >= 5) {
            $update = $database->prepare(
                'UPDATE pending_registrations
                 SET attempts = 5, otp_hash = \'\'
                 WHERE id = :id'
            );
            $update->execute(['id' => $pending['id']]);
            $database->commit();
            respondWithOtpJson(['ok' => false, 'error' => 'Batas 5 percobaan tercapai. Kirim ulang kode.'], 423);
        }

        $update = $database->prepare(
            'UPDATE pending_registrations SET attempts = :attempts WHERE id = :id'
        );
        $update->execute(['attempts' => $attempts, 'id' => $pending['id']]);
        $database->commit();
        respondWithOtpJson(['ok' => false, 'error' => 'Kode OTP salah. Periksa kembali kode email Anda.'], 422);
    }

    $existingUser = $database->prepare(
        'SELECT id FROM users WHERE email = :email FOR UPDATE'
    );
    $existingUser->execute(['email' => $pending['email']]);
    if ($existingUser->fetch()) {
        $delete = $database->prepare('DELETE FROM pending_registrations WHERE id = :id');
        $delete->execute(['id' => $pending['id']]);
        $database->commit();
        unset($_SESSION['pending_email']);
        respondWithOtpJson(['ok' => false, 'error' => 'Email tersebut sudah terdaftar. Silakan masuk.'], 409);
    }

    $insert = $database->prepare(
        'INSERT INTO users
            (display_name, email, password_hash, province_code, province_name,
             regency_code, regency_name)
         VALUES
            (:display_name, :email, :password_hash, :province_code, :province_name,
             :regency_code, :regency_name)'
    );
    $insert->execute([
        'display_name' => $pending['display_name'],
        'email' => $pending['email'],
        'password_hash' => $pending['password_hash'],
        'province_code' => $pending['province_code'],
        'province_name' => $pending['province_name'],
        'regency_code' => $pending['regency_code'],
        'regency_name' => $pending['regency_name'],
    ]);

    $delete = $database->prepare('DELETE FROM pending_registrations WHERE id = :id');
    $delete->execute(['id' => $pending['id']]);
    $database->commit();

    unset($_SESSION['pending_email']);
    respondWithOtpJson(['ok' => true]);
} catch (PDOException $exception) {
    if (isset($database) && $database instanceof PDO && $database->inTransaction()) {
        $database->rollBack();
    }
    error_log('Tilik OTP verification database error: ' . $exception->getMessage());
    respondWithOtpJson(['ok' => false, 'error' => 'Database gagal memverifikasi akun. Coba lagi.'], 503);
}
