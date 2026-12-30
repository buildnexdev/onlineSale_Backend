<?php

function mail_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/../config/mail.php';
    }
    return $cfg;
}

function send_shop_mail(string $to, string $subject, string $body): array
{
    $cfg = mail_config();
    $fromName = $cfg['from_name'] ?? shop_name();
    $fromEmail = $cfg['from_email'] ?? 'noreply@localhost';
    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'From: ' . $fromName . ' <' . $fromEmail . '>',
        'Reply-To: ' . $fromEmail,
        'X-Mailer: PHP/' . PHP_VERSION,
    ];
    $ok = false;
    try {
        $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode("\r\n", $headers));
    } catch (Throwable $e) {
        $ok = false;
    }

    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $line = date('c') . "\tto=" . $to . "\tsubject=" . $subject . "\tsent=" . ($ok ? '1' : '0') . "\n" . $body . "\n---\n";
    file_put_contents($dir . DIRECTORY_SEPARATOR . 'mail.log', $line, FILE_APPEND);

    return ['sent' => (bool) $ok, 'debug' => !empty($cfg['debug'])];
}

function send_otp_mail(string $email, string $otp, string $purpose = 'reset'): array
{
    $name = shop_name();
    $subject = $name . ' verification code';
    $why = $purpose === 'reset' ? 'reset your password' : 'verify your account';
    $body = "Your {$name} code to {$why} is {$otp}.\n\nThis code expires in 10 minutes. If you did not ask for this, ignore this email.";
    return send_shop_mail($email, $subject, $body);
}
