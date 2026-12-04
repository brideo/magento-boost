<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

/**
 * UpturnStudio_Boost
 *
 * Masks secrets before anything reaches an agent: env.php credentials and keys, encrypted
 * core_config_data values, password hashes and tokens in query results.
 */
class Redactor
{
    public const MASK = '[redacted]';

    private const SECRET_KEY_PATTERN = '/(pass(word|wd)?|secret|(^|_)key$|^key$|token|salt|crypt|private|credential|auth|api_?key|signature|hash|otp|totp|dsn)/i';

    /** Column names whose values are never returned from database-query. */
    private const SECRET_COLUMNS = [
        'password', 'password_hash', 'rp_token', 'token', 'secret', 'consumer_secret', 'oauth_token',
        'access_token', 'refresh_token', 'api_key', 'rp_token_created_at_never', 'lock_expires_never',
        'extra', 'cc_number_enc', 'cc_cid_enc', 'cc_ss_issue', 'additional_information_secret',
    ];

    /** Recursively mask secret-looking keys in a config array (env.php). */
    public static function config(array $data, string $path = ''): array
    {
        foreach ($data as $key => $value) {
            $keyPath = $path === '' ? (string) $key : $path . '/' . $key;
            if (is_array($value)) {
                $data[$key] = self::config($value, $keyPath);
                continue;
            }
            if (self::isSecretKey((string) $key, $keyPath) && $value !== '' && $value !== null) {
                $data[$key] = self::MASK;
            }
        }
        return $data;
    }

    public static function isSecretKey(string $key, string $path = ''): bool
    {
        // Keys that look secret but are not: id_prefix, frontName, backend names...
        if (in_array($key, ['id_prefix', 'frontName', 'backend', 'key_prefix', 'cache_key', 'password_reset_never'], true)) {
            return false;
        }
        return (bool) preg_match(self::SECRET_KEY_PATTERN, $key)
            || str_starts_with($path, 'crypt/');
    }

    public static function isSecretColumn(string $column): bool
    {
        $column = strtolower($column);
        if (in_array($column, self::SECRET_COLUMNS, true)) {
            return true;
        }
        return (bool) preg_match('/(password|passwd|secret|_token$|^token$|api_key|private_key|_enc$)/', $column);
    }

    /**
     * Encrypted config values look like "0:3:base64" / "1:3:..." (Magento\Framework\Encryption).
     */
    public static function looksEncrypted(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^\d:\d:[A-Za-z0-9+\/=]{16,}$/', $value);
    }

    /** Mask secret columns and encrypted-looking values in result rows. */
    public static function rows(array $rows): array
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $configPath = isset($row['path']) && is_string($row['path']) ? $row['path'] : null;
            foreach ($row as $column => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                if (self::isSecretColumn((string) $column) || self::looksEncrypted($value)
                    || ($column === 'value' && $configPath !== null && self::isSecretConfigPath($configPath))
                ) {
                    $rows[$i][$column] = self::MASK;
                }
            }
        }
        return $rows;
    }

    /** core_config_data paths that hold credentials even when stored unencrypted. */
    public static function isSecretConfigPath(string $path): bool
    {
        $last = basename($path);
        return (bool) preg_match('/(password|passwd|secret|api_key|apikey|private_key|access_token|refresh_token|_token$|^token$|signature|license_key|client_secret)/i', $last);
    }
}
