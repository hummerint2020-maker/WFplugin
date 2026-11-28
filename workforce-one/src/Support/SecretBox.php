<?php
namespace WorkforceOne\Support;

if (!defined('ABSPATH')) exit;

/**
 * A secret kept in the database (the schedule planner's Gemini key, 3.31.168): XSalsa20-Poly1305 with a key derived from the
 * wp-config salts, as the daily workers' national ids (src/DailyWorkers/NationalId.php). Never stored in plain text: without
 * sodium, nothing is stored.
 * Pure: no WordPress calls.
 */
final class SecretBox
{
    public static function available(): bool
    {
        return function_exists('sodium_crypto_secretbox') && defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES');
    }

    /** @param string $key 32 bytes */
    public static function seal(string $value, string $key): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, $key));
    }

    /** @return string|null null when tampered with, the key is wrong or sodium is missing */
    public static function open(string $sealed, string $key): ?string
    {
        if (!self::available() || strpos($sealed, 'v1:') !== 0) return null;
        $raw = base64_decode(substr($sealed, 3), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
        try {
            $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        } catch (\Throwable $e) {
            return null;
        }
        return $plain === false ? null : $plain;
    }
}
