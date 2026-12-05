<?php
require_once __DIR__ . '/includes/session.php';

function respondWithResendJson(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respondWithResendJson(['ok' => false, 'error' => 'Metode permintaan tidak didukung.'], 405);
}

$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!is_string($token) || !hash_equals(csrfToken(), $token)) {
    respondWithResendJson(['ok' => false, 'error' => 'Sesi keamanan tidak valid. Muat ulang halaman.'], 403);
}

if (!isset($_SESSION['pending_email']) || !is_string($_SESSION['pending_email'])) {
    respondWithResendJson(['ok' => false, 'error' => 'Sesi verifikasi berakhir. Daftar kembali.'], 401);
}

try {
    require_once __DIR__ . '/config/database.php';
    require_once __DIR__ . '/config/mail.php';
    $database = getDatabase();
    $database->beginTransaction();

    $statement = $database->prepare(
        'SELECT id, display_name,
                TIMESTAMPDIFF(SECOND, last_sent_at, UTC_TIMESTAMP()) AS seconds_since_sent
         FROM pending_registrations WHERE email = :email FOR UPDATE'
    );
    $statement->execute(['email' => $_SESSION['pending_email']]);
    $pending = $statement->fetch();

    if (!$pending) {
        $database->commit();
        unset($_SESSION['pending_email']);
        respondWithResendJson(['ok' => false, 'error' => 'Pendaftaran sementara tidak ditemukan. Daftar kembali.'], 410);
    }

    $secondsSinceSent = (int) $pending['seconds_since_sent'];
    if ($secondsSinceSent < 60) {
        $database->commit();
        $resendAfter = min(60, max(1, 60 - $secondsSinceSent));
        respondWithResendJson([
            'ok' => false,
            'error' => 'Tunggu sebelum meminta kode baru.',
            'resend_after' => $resendAfter,
        ], 429);
    }

    $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $update = $database->prepare(
        'UPDATE pending_registrations
         SET otp_hash = :otp_hash,
             otp_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE),
             attempts = 0,
             last_sent_at = UTC_TIMESTAMP()
         WHERE id = :id'
    );
    $update->execute([
        'otp_hash' => password_hash($otp, PASSWORD_DEFAULT),
        'id' => $pending['id'],
    ]);
    $database->commit();

    if (!sendOtpEmail($_SESSION['pending_email'], $pending['display_name'], $otp)) {
        respondWithResendJson([
            'ok' => false,
            'error' => 'Kode verifikasi gagal dikirim. Periksa pengaturan email server.',
        ], 502);
    }

    respondWithResendJson(['ok' => true, 'resend_after' => 60]);
} catch (PDOException $exception) {
    if (isset($database) && $database instanceof PDO && $database->inTransaction()) {
        $database->rollBack();
    }
    error_log('Tilik OTP resend database error: ' . $exception->getMessage());
    respondWithResendJson(['ok' => false, 'error' => 'Database gagal mengirim ulang kode. Coba lagi.'], 503);
}
