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
$mailEnabledEnv = getenv('MAIL_ENABLED');
$mailSimulateEnv = getenv('MAIL_SIMULATE');
if ($mailEnabledEnv !== false) {
    $mailEnabled = filter_var($mailEnabledEnv, FILTER_VALIDATE_BOOLEAN);
} elseif ($mailSimulateEnv !== false) {
    $mailEnabled = !filter_var($mailSimulateEnv, FILTER_VALIDATE_BOOLEAN);
} else {
    $mailEnabled = false;
}
define('MAIL_ENABLED', $mailEnabled);

// --- SMTP Settings ---
define('MAIL_HOST', getenv('MAIL_HOST') ?: 'smtp.gmail.com');
define('MAIL_PORT', getenv('MAIL_PORT') ? (int)getenv('MAIL_PORT') : 587);
define('MAIL_ENCRYPTION', getenv('MAIL_ENCRYPTION') ?: 'tls');
define('MAIL_USERNAME', getenv('MAIL_USERNAME') ?: '');
define('MAIL_PASSWORD', getenv('MAIL_PASSWORD') ?: ''); // 16-character Gmail App Password

// --- Sender Details ---
define('MAIL_FROM_ADDRESS', getenv('MAIL_FROM_ADDRESS') ?: (getenv('MAIL_USERNAME') ?: 'noreply@eventora.local'));
define('MAIL_FROM_NAME', getenv('MAIL_FROM_NAME') ?: APP_NAME . ' Campus Events');

// --- Debugging & Options ---
define('MAIL_DEBUG', 0); // 0 = off, 1 = client messages, 2 = client and server messages
define('MAIL_CHARSET', 'UTF-8');
