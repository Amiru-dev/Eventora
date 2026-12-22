<?php
/**
 * Eventora - Common Helper Functions
 * CSRF protection, input sanitization, flash messaging, currency & datetime formatting
 */

if (!defined('APP_NAME')) {
    require_once __DIR__ . '/../config/app.php';
}

/**
 * Whether the application is running in the local/assessment environment.
 * Mock data is only acceptable for local demos, never for a public host.
 */
function app_is_local(): bool
{
    return defined('APP_IS_LOCAL') && APP_IS_LOCAL;
}

/**
 * Send standard HTTP security headers (NFR-SEC-009)
 */
function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    // CSP: AngularJS 1.x requires 'unsafe-eval' and the app uses inline
    // handlers, so those stay. External *scripts* are no longer allowed from
    // arbitrary https origins (script-src is self-only), AJAX is locked to
    // same-origin, and form posts are limited to self + the PayHere sandbox.
    header("Content-Security-Policy: default-src 'self' 'unsafe-inline' 'unsafe-eval' data: blob: https:; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline' https:; font-src 'self' data: https:; img-src 'self' data: https: blob:; connect-src 'self'; form-action 'self' https://sandbox.payhere.lk;");
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
}

/**
 * Start PHP session safely with hardened cookie parameters
 */
function start_session_safe(): void
{
    $lifetime = defined('SESSION_LIFETIME') ? (int)SESSION_LIFETIME : 3600;
    if (session_status() === PHP_SESSION_NONE) {
        if (php_sapi_name() !== 'cli') {
            @ini_set('session.gc_maxlifetime', (string)$lifetime);
        }
        $cookieParams = session_get_cookie_params();
        session_set_cookie_params([
            'lifetime' => $lifetime,
            'path'     => '/',
            'domain'   => $cookieParams['domain'],
            'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        session_start();
    }

    // Enforce sliding idle session timeout
    if (isset($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity']) > $lifetime) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }
    $_SESSION['last_activity'] = time();

    send_security_headers();
}

/**
 * Generate or retrieve CSRF token
 * FR-VAL-003, NFR-SEC-005
 * 
 * @return string
 */
function csrf_token(): string
{
    start_session_safe();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Output hidden CSRF token input field for HTML forms
 * 
 * @return string
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * Verify submitted CSRF token against session
 * FR-VAL-003, NFR-SEC-005
 * 
 * @param string|null $token
 * @return bool
 */
function verify_csrf_token(?string $token = null): bool
{
    start_session_safe();
    if ($token === null) {
        $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (empty($token) && isset($_SERVER['CONTENT_TYPE']) && stripos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
            $json = json_decode(file_get_contents('php://input'), true);
            if (is_array($json) && !empty($json['csrf_token'])) {
                $token = (string)$json['csrf_token'];
            }
        }
    }
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], (string)$token);
}

/**
 * Sanitize plain text string
 * 
 * @param mixed $input
 * @return string
 */
function sanitize_input($input): string
{
    if (is_null($input)) {
        return '';
    }
    return trim(strip_tags((string)$input));
}

/**
 * Escape output for safe HTML display (XSS prevention)
 * NFR-SEC-003
 * 
 * @param mixed $str
 * @return string
 */
function e($str): string
{
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

/**
 * Add a flash notification message to session
 * 
 * @param string $type ('success', 'danger', 'warning', 'info')
 * @param string $message
 */
function set_flash_message(string $type, string $message): void
{
    start_session_safe();
    if ($type === 'error') {
        $type = 'danger';
    }
    if (!isset($_SESSION['flash_messages'])) {
        $_SESSION['flash_messages'] = [];
    }
    $_SESSION['flash_messages'][] = [
        'type'    => $type,
        'message' => $message
    ];
}

/**
 * Retrieve and clear all pending flash messages
 * 
 * @return array
 */
function get_flash_messages(): array
{
    start_session_safe();
    $messages = $_SESSION['flash_messages'] ?? [];
    unset($_SESSION['flash_messages']);
    return $messages;
}

/**
 * Render flash messages as accessible Bootstrap alerts
 * 
 * @return string HTML
 */
function render_flash_messages(): string
{
    $messages = get_flash_messages();
    if (empty($messages)) {
        return '';
    }

    $html = '<div class="container mt-3" aria-live="polite">';
    foreach ($messages as $msg) {
        $type = e($msg['type']);
        $text = e($msg['message']);
        $html .= "<div class=\"alert alert-{$type} alert-dismissible fade show shadow-sm\" role=\"alert\">";
        $html .= "<span>{$text}</span>";
        $html .= '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>';
        $html .= '</div>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Format currency with 2 decimal places and LKR prefix
 * BR-09, NFR-LOC-001
 * 
 * @param float|int|string $amount
 * @return string
 */
function format_currency($amount): string
{
    $val = (float)$amount;
    return 'LKR ' . number_format($val, 2, '.', ',');
}

/**
 * Format datetime string in Asia/Colombo time
 * BR-10, NFR-LOC-001
 * 
 * @param string $datetime
 * @param string $format
 * @return string
 */
function format_datetime(string $datetime, string $format = 'M d, Y · h:i A'): string
{
    try {
        $dt = new DateTime($datetime, new DateTimeZone(APP_TIMEZONE));
        return $dt->format($format);
    } catch (Exception $e) {
        return $datetime;
    }
}

/**
 * Convenient alias for format_datetime
 */
function format_date(string $datetime, string $format = 'M d, Y · h:i A'): string
{
    return format_datetime($datetime, $format);
}

/**
 * Return the bundled fallback thumbnail URL for an event category.
 * Used when an organizer has not uploaded an event image.
 */
function get_category_thumbnail_url(string $category = ''): string
{
    $thumbnails = [
        'workshop' => 'workshop.jpg',
        'seminar'  => 'seminar.jpg',
        'sports'   => 'sports.jpg',
        'cultural' => 'cultural.jpg',
        'tech'     => 'tech.jpg',
        'social'   => 'social.jpg',
    ];

    $key  = strtolower(trim($category));
    $file = $thumbnails[$key] ?? 'default.jpg';

    return rtrim(APP_URL, '/') . '/assets/img/categories/' . $file;
}

/**
 * Resolve an event's image URL, falling back to its category thumbnail.
 */
function resolve_event_image_url(?string $imageUrl, string $category = ''): string
{
    $imageUrl = trim((string)$imageUrl);

    if ($imageUrl === '') {
        return get_category_thumbnail_url($category);
    }

    if (preg_match('/^https?:\/\//i', $imageUrl)) {
        return $imageUrl;
    }

    return rtrim(APP_URL, '/') . '/' . ltrim($imageUrl, '/');
}

/**
 * Convenient alias for set_flash_message
 */
function set_flash(string $type, string $message): void
{
    set_flash_message($type, $message);
}

/**
 * Convenient alias for render_flash_messages
 */
function flash_messages(): string
{
    return render_flash_messages();
}

/**
 * Convenient alias for verify_csrf_token
 */
function verify_csrf(?string $token = null): bool
{
    return verify_csrf_token($token);
}

/**
 * Safe HTTP header redirect
 * 
 * @param string $url
 */
function redirect(string $url): void
{
    header("Location: {$url}");
    exit;
}

/**
 * Handle image file upload with validation
 * 
 * @param string $fieldName - Name of the file input field
 * @param string $targetDir - Target directory for uploaded files
 * @return array ['success' => bool, 'path' => string|null, 'error' => string|null]
 */
function handle_image_upload(string $fieldName, string $targetDir): array
{
    // Check if file was uploaded
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return ['success' => false, 'path' => null, 'error' => null]; // No file uploaded, not an error
    }

    // Check for upload errors
    if ($_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'path' => null, 'error' => 'File upload failed. Please try again.'];
    }

    $file = $_FILES[$fieldName];

    // Validate file size (max 5MB)
    $maxSize = 5 * 1024 * 1024; // 5MB
    if ($file['size'] > $maxSize) {
        return ['success' => false, 'path' => null, 'error' => 'File size exceeds 5MB limit.'];
    }

    // Validate MIME type
    $allowedTypes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp'
    ];

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!isset($allowedTypes[$mimeType])) {
        return ['success' => false, 'path' => null, 'error' => 'Invalid file type. Only JPG, PNG, GIF and WebP images are allowed.'];
    }

    // Create target directory if it doesn't exist
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }

    // Generate unique filename
    $extension = $allowedTypes[$mimeType];
    $filename = uniqid('event_', true) . '.' . $extension;
    $targetPath = $targetDir . '/' . $filename;

    // Move uploaded file
    if (move_uploaded_file($file['tmp_name'], $targetPath)) {
        // Return relative path for storage in database (without leading slash)
        $normalizedTarget = str_replace('\\', '/', realpath($targetPath) ?: $targetPath);
        $normalizedRoot   = str_replace('\\', '/', realpath(ROOT_PATH) ?: ROOT_PATH);
        $relativePath     = str_replace($normalizedRoot, '', $normalizedTarget);
        // Remove leading slash if present
        $relativePath = ltrim($relativePath, '/');
        return ['success' => true, 'path' => $relativePath, 'error' => null];
    } else {
        return ['success' => false, 'path' => null, 'error' => 'Failed to save uploaded file.'];
    }
}
