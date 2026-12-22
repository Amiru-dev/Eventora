<?php
/**
 * Database Configuration
 *
 * PDO connection to the shared MySQL database.
 * All Eventora tables reside in this single database.
 */

// Load environment variables
require_once __DIR__ . '/env.php';

define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_NAME', getenv('DB_NAME') ?: 'eventora');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');
define('DB_CHARSET', getenv('DB_CHARSET') ?: 'utf8mb4');

/**
 * Get PDO database connection (singleton pattern)
 *
 * @return PDO
 */
function getDBConnection(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            // Align MySQL session timezone with PHP APP_TIMEZONE (Asia/Colombo)
            $offset = (new DateTime('now', new DateTimeZone(defined('APP_TIMEZONE') ? APP_TIMEZONE : 'Asia/Colombo')))->format('P');
            $pdo->exec("SET time_zone = " . $pdo->quote($offset));
        } catch (PDOException $e) {
            error_log('Database connection error: ' . $e->getMessage());
            throw $e;
        }
    }

    return $pdo;
}

/**
 * Safe helper to get PDO connection or null if database is unreachable.
 *
 * @return PDO|null
 */
function get_db_connection(): ?PDO
{
    try {
        return getDBConnection();
    } catch (\Throwable $e) {
        return null;
    }
}