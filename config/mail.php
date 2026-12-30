<?php
/**
 * Eventora - Mail Configuration (PHPMailer + Gmail SMTP)
 * FR-MAIL-001 to FR-MAIL-005
 * 
 * Note: Never commit real credentials to version control.
 */

if (!defined('APP_NAME')) {
    require_once __DIR__ . '/app.php';
}

// Set to true when valid Gmail SMTP credentials are provided (supports MAIL_ENABLED or MAIL_SIMULATE)
$mailEnabledEnv = env('MAIL_ENABLED');
$mailSimulateEnv = env('MAIL_SIMULATE');
if ($mailEnabledEnv !== false) {
    $mailEnabled = filter_var($mailEnabledEnv, FILTER_VALIDATE_BOOLEAN);
} elseif ($mailSimulateEnv !== false) {
    $mailEnabled = !filter_var($mailSimulateEnv, FILTER_VALIDATE_BOOLEAN);
} else {
    $mailEnabled = false;
}
define('MAIL_ENABLED', $mailEnabled);

// --- SMTP Settings ---
define('MAIL_HOST', env('MAIL_HOST') ?: 'smtp.gmail.com');
define('MAIL_PORT', env('MAIL_PORT') ? (int)env('MAIL_PORT') : 587);
define('MAIL_ENCRYPTION', env('MAIL_ENCRYPTION') ?: 'tls');
define('MAIL_USERNAME', env('MAIL_USERNAME') ?: '');
define('MAIL_PASSWORD', env('MAIL_PASSWORD') ?: ''); // 16-character Gmail App Password

// --- Sender Details ---
define('MAIL_FROM_ADDRESS', env('MAIL_FROM_ADDRESS') ?: (env('MAIL_USERNAME') ?: 'noreply@eventora.local'));
define('MAIL_FROM_NAME', env('MAIL_FROM_NAME') ?: APP_NAME . ' Campus Events');

// --- Debugging & Options ---
define('MAIL_DEBUG', 0); // 0 = off, 1 = client messages, 2 = client and server messages
define('MAIL_CHARSET', 'UTF-8');
