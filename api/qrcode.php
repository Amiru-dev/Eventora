<?php
/**
 * Eventora - QR Code SVG API Endpoint
 * Generates crisp vector SVG QR codes for ticket validation.
 * FR-TKT-002, NFR-SEC-007
 */

// The bundled phpqrcode library triggers PHP 8.1+ "optional parameter declared
// before required" deprecation notices at include time. Mask E_DEPRECATED so
// those can never be printed into (and corrupt) the SVG response, regardless of
// the server's display_errors / error_reporting settings.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);

if (!defined('APP_ROOT')) {
    require_once __DIR__ . '/../config/app.php';
}
require_once __DIR__ . '/../includes/auth.php';

// Ticket QR codes are only ever viewed by signed-in users on their e-ticket
// page, so require an authenticated session (the <img> request carries the
// session cookie). This stops the endpoint being used as an open QR service.
if (!is_logged_in()) {
    http_response_code(403);
    header('Content-Type: image/svg+xml; charset=utf-8');
    echo '<svg xmlns="http://www.w3.org/2000/svg" width="160" height="160" viewBox="0 0 160 160"><rect width="100%" height="100%" fill="#f8f9fa"/><text x="50%" y="50%" dominant-baseline="middle" text-anchor="middle" font-family="sans-serif" font-size="11" fill="#6c757d">Sign in required</text></svg>';
    exit;
}

require_once __DIR__ . '/../assets/vendor/phpqrcode/qrlib.php';

// Accept token, data, or t parameter
$data = trim($_GET['token'] ?? $_GET['data'] ?? $_GET['t'] ?? '');

if (empty($data)) {
    header('Content-Type: image/svg+xml; charset=utf-8');
    http_response_code(400);
    echo '<svg xmlns="http://www.w3.org/2000/svg" width="160" height="160" viewBox="0 0 160 160"><rect width="100%" height="100%" fill="#f8f9fa"/><text x="50%" y="50%" dominant-baseline="middle" text-anchor="middle" font-family="sans-serif" font-size="12" fill="#6c757d">No Data</text></svg>';
    exit;
}

// Limit payload size for safety
if (strlen($data) > 512) {
    $data = substr($data, 0, 512);
}

// Set caching headers for browser performance
header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: public, max-age=86400');

// Generate SVG QR code directly
QRcode::svg($data, false, QR_ECLEVEL_M, 4, 2);
exit;
