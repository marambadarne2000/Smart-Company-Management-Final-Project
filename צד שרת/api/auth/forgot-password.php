<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../lib/session.php';
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/utils.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_err('METHOD_NOT_ALLOWED', 'Only POST is allowed', [], 405);
}

require_csrf();

function ensure_password_resets_table(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS password_resets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            token_hash VARCHAR(255) NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_password_resets_user_id (user_id),
            INDEX idx_password_resets_expires_at (expires_at),
            CONSTRAINT fk_password_resets_user
                FOREIGN KEY (user_id) REFERENCES users(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function generic_success(): void {
    json_ok([
        'message' => 'If the email exists, a password reset link has been sent.',
    ]);
}

try {
    $pdo = db();
    ensure_password_resets_table($pdo);

    $in = json_input();
    $email = mb_strtolower(trim((string)($in['email'] ?? '')), 'UTF-8');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        generic_success();
    }

    $st = $pdo->prepare("
        SELECT id, name, email, status
        FROM users
        WHERE LOWER(email) = ?
        LIMIT 1
    ");
    $st->execute([$email]);
    $user = $st->fetch(PDO::FETCH_ASSOC);

    if (!$user || ($user['status'] ?? '') !== 'active') {
        generic_success();
    }

    $token = bin2hex(random_bytes(32));
    $tokenHash = password_hash($token, PASSWORD_DEFAULT);
    $expiresAt = (new DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s');

    $pdo->beginTransaction();

    $pdo->prepare("
        UPDATE password_resets
        SET used_at = NOW()
        WHERE user_id = ? AND used_at IS NULL
    ")->execute([(int)$user['id']]);

    $pdo->prepare("
        INSERT INTO password_resets (user_id, token_hash, expires_at)
        VALUES (?, ?, ?)
    ")->execute([
        (int)$user['id'],
        $tokenHash,
        $expiresAt,
    ]);

    $pdo->commit();

    $resetUrl =
        'http://localhost/backend/api/auth/reset-password.php?token=' .
        urlencode($token);

    $mail = new PHPMailer(true);

    $mail->isSMTP();
    $mail->Host = 'smtp.gmail.com';
    $mail->SMTPAuth = true;
    $mail->Username = 'maram.software.tech@gmail.com';
    $mail->Password = 'finr fqff iqdc xhgq';
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = 587;
    $mail->CharSet = 'UTF-8';

    $mail->setFrom('maram.software.tech@gmail.com', 'SmartCo');
    $mail->addAddress((string)$user['email'], (string)$user['name']);

    $mail->isHTML(true);
    $mail->Subject = 'SmartCo Password Reset';

    $safeUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');

    $mail->Body = "
        <div style='font-family:Arial,sans-serif;text-align:left'>
            <h2>SmartCo Password Reset</h2>
            <p>We received a request to reset your SmartCo account password.</p>
            <p>Click the button below to choose a new password:</p>
            <p>
                <a href='$safeUrl'
                   style='display:inline-block;padding:12px 20px;background:#2563eb;color:#ffffff;text-decoration:none;border-radius:8px'>
                   Reset Password
                </a>
            </p>
            <p>This link is valid for one hour only.</p>
            <p>If you did not request a password reset, you can safely ignore this email.</p>
        </div>
    ";

    $mail->AltBody = "To reset your SmartCo password, open this link: $resetUrl";

    $mail->send();

    generic_success();

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Password reset email error: ' . $e->getMessage());

    json_err('SERVER_ERROR', 'Failed to send reset email', [], 500);
}