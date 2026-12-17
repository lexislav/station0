<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Symmetric encryption of small secrets stored in the database (the TOTP
 * seeds of two-factor sign-in): libsodium `crypto_secretbox`
 * (XSalsa20-Poly1305), a random nonce per value.
 *
 * Stored form: `s0e1:` + base64(nonce ‖ ciphertext). Values without the
 * prefix are plain text from before encryption (`isSealed()`).
 *
 * The key is any string with enough entropy (64 hex characters as written
 * by `ThumbService::loadOrCreateKey()`); it is hashed to the 32-byte box key
 * with a context, so the same key file can never decrypt another kind of
 * value by accident.
 */
final class SecretBox
{
    public const PREFIX = 's0e1:';

    private readonly string $key;

    public function __construct(string $key, string $context = 'station0-2fa')
    {
        if (strlen($key) < 32) {
            throw new \InvalidArgumentException('Secret key too short (at least 32 characters).');
        }
        $this->key = sodium_crypto_generichash($context . "\0" . $key, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    /** Whether libsodium is there (bundled with PHP; a few builds leave it out). */
    public static function available(): bool
    {
        return function_exists('sodium_crypto_secretbox');
    }

    public static function isSealed(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }

    public function seal(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    /** The plain value, or null when it was sealed with another key / is damaged. */
    public function open(string $sealed): ?string
    {
        if (!self::isSealed($sealed)) {
            return null;
        }
        $raw = base64_decode(substr($sealed, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key,
        );
        return $plain === false ? null : $plain;
    }
}
