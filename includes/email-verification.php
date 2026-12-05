<?php

require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

class EmailVerificationRateLimitException extends RuntimeException
{
}

function createEmailVerificationCode(PDO $database, int $userId): string
{
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    } else {
        $database->exec('SAVEPOINT email_verification_issue');
    }

    try {
        $userStatement = $database->prepare('SELECT id FROM users WHERE id = :id FOR UPDATE');
        $userStatement->execute(['id' => $userId]);
        if (!$userStatement->fetch()) {
            throw new RuntimeException('Cannot issue a verification code for a missing user.');
        }

        $statement = $database->prepare(
            'SELECT TIMESTAMPDIFF(SECOND, last_sent_at, UTC_TIMESTAMP()) AS seconds_since_sent,
                    TIMESTAMPDIFF(SECOND, window_started_at, UTC_TIMESTAMP()) AS seconds_since_window,
                    sent_count
             FROM email_verification_codes WHERE user_id = :user_id FOR UPDATE'
        );
        $statement->execute(['user_id' => $userId]);
        $record = $statement->fetch();

        if ($record && (int) $record['seconds_since_sent'] < 60) {
            throw new EmailVerificationRateLimitException('verification-cooldown');
        }

        if (
            $record &&
            (int) $record['seconds_since_window'] < 86400 &&
            (int) $record['sent_count'] >= 5
        ) {
            throw new EmailVerificationRateLimitException('verification-rate-limit');
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $codeHash = password_hash($code, PASSWORD_DEFAULT);

        if (!$record) {
            $insert = $database->prepare(
                'INSERT INTO email_verification_codes
                    (user_id, code_hash, expires_at, attempts, last_sent_at, sent_count, window_started_at)
                 VALUES (:user_id, :code_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE), 0,
                    UTC_TIMESTAMP(), 1, UTC_TIMESTAMP())'
            );
            $insert->execute(['user_id' => $userId, 'code_hash' => $codeHash]);
        } else {
            $resetWindow = (int) $record['seconds_since_window'] >= 86400;
            $update = $database->prepare(
                'UPDATE email_verification_codes
                 SET code_hash = :code_hash,
                     expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE),
                     attempts = 0,
                     last_sent_at = UTC_TIMESTAMP(),
                     sent_count = :sent_count,
                     window_started_at = IF(:reset_window = 1, UTC_TIMESTAMP(), window_started_at)
                 WHERE user_id = :user_id'
            );
            $update->execute([
                'code_hash' => $codeHash,
                'sent_count' => $resetWindow ? 1 : (int) $record['sent_count'] + 1,
                'reset_window' => $resetWindow ? 1 : 0,
                'user_id' => $userId,
            ]);
        }

        if ($ownsTransaction) {
            $database->commit();
        } else {
            $database->exec('RELEASE SAVEPOINT email_verification_issue');
        }
        return $code;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        } elseif ($database->inTransaction()) {
            $database->exec('ROLLBACK TO SAVEPOINT email_verification_issue');
            $database->exec('RELEASE SAVEPOINT email_verification_issue');
        }
        throw $exception;
    }
}

function verifyEmailCode(PDO $database, int $userId, string $code): string
{
    $database->beginTransaction();

    try {
        $userStatement = $database->prepare(
            'SELECT email_verified_at FROM users WHERE id = :id FOR UPDATE'
        );
        $userStatement->execute(['id' => $userId]);
        $user = $userStatement->fetch();
        if (!$user) {
            $database->commit();
            return 'missing';
        }
        if ($user['email_verified_at'] !== null) {
            $database->commit();
            return 'already-verified';
        }

        $statement = $database->prepare(
            'SELECT code_hash, expires_at, attempts,
                    (expires_at <= UTC_TIMESTAMP()) AS is_expired
             FROM email_verification_codes WHERE user_id = :user_id FOR UPDATE'
        );
        $statement->execute(['user_id' => $userId]);
        $record = $statement->fetch();

        if (!$record) {
            $database->commit();
            return 'missing';
        }
        if ((int) $record['attempts'] >= 5) {
            $database->commit();
            return 'attempts';
        }
        if ((int) $record['is_expired'] === 1) {
            $delete = $database->prepare(
                'DELETE FROM email_verification_codes WHERE user_id = :user_id'
            );
            $delete->execute(['user_id' => $userId]);
            $database->commit();
            return 'expired';
        }
        if (!password_verify($code, $record['code_hash'])) {
            $update = $database->prepare(
                'UPDATE email_verification_codes SET attempts = attempts + 1 WHERE user_id = :user_id'
            );
            $update->execute(['user_id' => $userId]);
            $database->commit();
            return 'invalid';
        }

        $updateUser = $database->prepare(
            'UPDATE users SET email_verified_at = UTC_TIMESTAMP() WHERE id = :user_id'
        );
        $updateUser->execute(['user_id' => $userId]);
        $delete = $database->prepare(
            'DELETE FROM email_verification_codes WHERE user_id = :user_id'
        );
        $delete->execute(['user_id' => $userId]);
        $database->commit();
        return 'verified';
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function sendEmailVerificationCode(string $email, string $displayName, string $code): void
{
    $host = getenv('SMTP_HOST') ?: '';
    $username = getenv('SMTP_USERNAME') ?: '';
    $password = getenv('SMTP_PASSWORD') ?: '';
    $fromAddress = getenv('MAIL_FROM_ADDRESS') ?: '';
    $fromName = getenv('MAIL_FROM_NAME') ?: 'Tilik';
    $port = filter_var(getenv('SMTP_PORT') ?: '587', FILTER_VALIDATE_INT);
    $encryption = strtolower(getenv('SMTP_ENCRYPTION') ?: 'tls');

    if (
        $host === '' ||
        $username === '' ||
        $password === '' ||
        !filter_var($fromAddress, FILTER_VALIDATE_EMAIL) ||
        $port === false ||
        $port < 1 ||
        $port > 65535 ||
        !in_array($encryption, ['tls', 'ssl'], true)
    ) {
        throw new RuntimeException('SMTP environment variables are missing or invalid.');
    }

    $mailer = new PHPMailer(true);
    try {
        $mailer->isSMTP();
        $mailer->Host = $host;
        $mailer->SMTPAuth = true;
        $mailer->Username = $username;
        $mailer->Password = $password;
        $mailer->Port = $port;
        $mailer->SMTPSecure = $encryption === 'ssl'
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
        $mailer->CharSet = PHPMailer::CHARSET_UTF8;
        $mailer->setFrom($fromAddress, $fromName);
        $mailer->addAddress($email, $displayName);
        $mailer->isHTML(true);
        $mailer->Subject = 'Kode verifikasi email Tilik';
        $safeName = htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $mailer->Body = '<p>Halo ' . $safeName . ',</p>'
            . '<p>Gunakan kode berikut untuk memverifikasi alamat email Anda di Tilik:</p>'
            . '<p style="font-size:28px;font-weight:bold;letter-spacing:8px">' . $code . '</p>'
            . '<p>Kode berlaku selama 10 menit. Jangan bagikan kode ini kepada siapa pun.</p>';
        $mailer->AltBody = "Halo {$displayName},\n\n"
            . "Kode verifikasi email Tilik Anda: {$code}\n"
            . "Kode berlaku selama 10 menit. Jangan bagikan kode ini kepada siapa pun.";
        $mailer->send();
    } catch (MailerException $exception) {
        throw new RuntimeException('SMTP could not send the verification email.', 0, $exception);
    }
}
