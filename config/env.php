<?php
/**
 * Environment Configuration Loader
 *
 * Loads environment variables from .env file in the project root.
 * This file should be included before any other config files.
 *
 * Values are stored in $_ENV and read through env() so configuration also
 * works on hosts that disable putenv() (for example InfinityFree).
 */

if (!function_exists('env')) {
    /**
     * Read a configuration value from .env or the real environment.
     *
     * Returns $default only when the key is missing; an explicitly empty
     * value (e.g. DB_PASS=) is returned as an empty string.
     *
     * @param string $key     Environment variable name
     * @param mixed  $default Value returned when the key is not set
     * @return mixed
     */
    function env(string $key, mixed $default = false): mixed
    {
        if (array_key_exists($key, $_ENV)) {
            return $_ENV[$key];
        }

        $value = getenv($key);
        return $value === false ? $default : $value;
    }
}

if (!function_exists('loadEnv')) {
    /**
     * Load environment variables from .env file
     *
     * @param string $path Path to the .env file directory
     * @return void
     */
    function loadEnv(string $path = __DIR__ . '/..'): void
    {
        $envFile = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . '.env';

        if (!file_exists($envFile) || !is_readable($envFile)) {
            return;
        }

        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        foreach ($lines as $line) {
            // Skip comments
            if (strpos(trim($line), '#') === 0) {
                continue;
            }

            // Parse key=value pairs
            if (strpos($line, '=') !== false) {
                list($key, $value) = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value);

                // Remove quotes if present
                if (preg_match('/^(["\'])(.*)\1$/', $value, $matches)) {
                    $value = $matches[2];
                }

                // Store in $_ENV (always works) and mirror into the process
                // environment when putenv() is available.
                $_ENV[$key] = $value;
                if (function_exists('putenv')) {
                    @putenv("$key=$value");
                }
            }
        }
    }
}

// Load environment variables immediately
loadEnv();
