<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * The admin's Content-Security-Policy nonce: one random value per request.
 *
 * `SecurityHeadersMiddleware` calls `reset()` when an admin request comes in
 * and sends `script-src 'self' 'nonce-<value>'` with the response. Templates
 * print the same value through the Twig function `csp_nonce()`:
 *
 *     <script nonce="{{ csp_nonce() }}">…</script>
 *
 * An inline `<script>` without it — or any `on…=` attribute or
 * `javascript:` URL — is blocked by the browser on admin pages. Plugin PHP
 * code that writes a script tag gets the value via `$r->get(CspNonce::class)`.
 *
 * Made lazily (no randomness on requests that never ask for it).
 */
final class CspNonce
{
    private ?string $value = null;

    /** Base64 of 16 random bytes (128 bits, as CSP3 recommends). */
    public function value(): string
    {
        return $this->value ??= base64_encode(random_bytes(16));
    }

    /** `nonce="…"` for code that builds HTML itself. */
    public function attribute(): string
    {
        return 'nonce="' . $this->value() . '"';
    }

    /** Forget the value: the next value() is a new one (start of a request). */
    public function reset(): void
    {
        $this->value = null;
    }
}
