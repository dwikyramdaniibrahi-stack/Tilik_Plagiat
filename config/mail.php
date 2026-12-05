<?php

function sendOtpEmail(string $to, string $name, string $otp): bool
{
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!is_file($autoload)) {
        error_log('Tilik OTP email failed: Composer dependencies are not installed.');
        return false;
    }

    require_once $autoload;

    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
        error_log('Tilik OTP email failed: PHPMailer is not installed.');
        return false;
    }

    $host = getenv('TILIK_SMTP_HOST') ?: '';
    $port = filter_var(getenv('TILIK_SMTP_PORT') ?: '587', FILTER_VALIDATE_INT);
    $username = getenv('TILIK_SMTP_USER') ?: '';
    $password = getenv('TILIK_SMTP_PASSWORD') ?: '';
    $from = getenv('TILIK_SMTP_FROM') ?: '';
    $fromName = getenv('TILIK_SMTP_FROM_NAME') ?: 'Tilik';

    if (
        $host === '' ||
        $port === false ||
        $port < 1 ||
        $port > 65535 ||
        $username === '' ||
        $password === '' ||
        !filter_var($from, FILTER_VALIDATE_EMAIL)
    ) {
        error_log('Tilik OTP email failed: SMTP environment variables are missing or invalid.');
        return false;
    }

    try {
        $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mailer->isSMTP();
        $mailer->Host = $host;
        $mailer->SMTPAuth = true;
        $mailer->Username = $username;
        $mailer->Password = $password;
        $mailer->Port = $port;
        $mailer->SMTPSecure = $port === 465
            ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
            : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mailer->CharSet = \PHPMailer\PHPMailer\PHPMailer::CHARSET_UTF8;
        $mailer->setFrom($from, $fromName);
        $mailer->addAddress($to, $name);
        $mailer->Subject = 'Kode verifikasi email Tilik';
        $mailer->isHTML(true);
        $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $mailer->Body = '<p>Halo ' . $safeName . ',</p>'
            . '<p>Kode verifikasi email Anda: <strong>' . $otp . '</strong></p>'
            . '<p>Kode ini berlaku selama 10 menit. Jangan bagikan kepada siapa pun.</p>';
        $mailer->AltBody = "Halo {$name},\n\n"
            . "Kode verifikasi email Tilik Anda: {$otp}\n"
            . "Kode berlaku selama 10 menit. Jangan bagikan kepada siapa pun.";
        $mailer->send();
        return true;
    } catch (Throwable $exception) {
        error_log('Tilik OTP email failed: ' . $exception->getMessage());
        return false;
    }
}
