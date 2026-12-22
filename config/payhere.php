<?php
/**
 * Eventora - PayHere Sandbox Configuration
 *
 * Configures credentials and endpoints for PayHere Sandbox.
 * Note: Never store live production credentials in source code.
 */

if (!defined('APP_URL')) {
    require_once __DIR__ . '/app.php';
}

// PayHere Sandbox Merchant Credentials (FR-PAY-001)
define('PAYHERE_MERCHANT_ID', getenv('PAYHERE_MERCHANT_ID') ?: '');
define('PAYHERE_MERCHANT_SECRET', getenv('PAYHERE_SECRET') ?: '');

// PayHere Endpoints (Sandbox environment only during development/assessment, FR-PAY-001)
define('PAYHERE_CHECKOUT_URL', 'https://sandbox.payhere.lk/pay/checkout');
define('PAYHERE_ENVIRONMENT', 'sandbox');

/**
 * Local webhook simulation switch.
 *
 * The academic demo needs a way to exercise the verified IPN state machine
 * because PayHere cannot reach localhost. It is enabled automatically only
 * for local/loopback installations; any public deployment must opt in via
 * PAYHERE_SIMULATION=true (and should normally never do so in production).
 */
$payhereSimulationEnv = getenv('PAYHERE_SIMULATION');
if ($payhereSimulationEnv !== false && trim((string)$payhereSimulationEnv) !== '') {
    $payhereSimulation = filter_var($payhereSimulationEnv, FILTER_VALIDATE_BOOLEAN);
} else {
    $payhereSimulation = defined('APP_IS_LOCAL') && APP_IS_LOCAL;
}
define('PAYHERE_SIMULATION_ENABLED', $payhereSimulation);

/**
 * Whether real sandbox credentials have been supplied.
 */
function payhere_is_configured(): bool
{
    return PAYHERE_MERCHANT_ID !== '' && PAYHERE_MERCHANT_SECRET !== '';
}

// Return, Cancel and Server Notification URLs (FR-PAY-002)
define('PAYHERE_RETURN_URL', APP_URL . '/pages/payment/return.php');
define('PAYHERE_CANCEL_URL', APP_URL . '/pages/payment/cancel.php');
define('PAYHERE_NOTIFY_URL', APP_URL . '/pages/payment/notify.php');