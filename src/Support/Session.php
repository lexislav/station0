<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * The PHP session, started only when something needs it (0.15.5): a request
 * that already carries the session cookie (or the admin "remember me"
 * cookie), the admin, member sign-in routes, unsafe methods (CSRF), site
 * actions, a CSRF token actually rendered (the `csrf` Twig global) and
 * Auth. Anonymous page views without a form never start one, so they get
 * no `Set-Cookie` and can be cached (see Http\PageCache).
 *
 * PHP's cache limiter is off (`session_cache_limiter('')`): responses get
 * their Cache-Control from the app (SessionMiddleware: `private, no-store`
 * once a session is in use).
 *
 * CLI (console, tests): no real session; start() only marks it used and
 * makes sure `$_SESSION` is an array.
 */
final class Session
{
    private bool $started = false;
    private bool $configured = false;

    public function __construct(
        private readonly string $name,
        private readonly string $savePath,
        private readonly array $cookie = [],
    ) {}

    public static function fromConfig(array $config): self
    {
        $s = (array) ($config['session'] ?? []);
        return new self(
            (string) ($s['name'] ?? 'station0'),
            (string) ($config['paths']['sessions'] ?? ''),
            [
                'lifetime' => (int) ($s['cookieLifetime'] ?? 0),
                'path'     => '/',
                'secure'   => (bool) ($s['secure'] ?? false),
                'httponly' => true,
                'samesite' => (string) ($s['sameSite'] ?? 'Lax'),
            ],
        );
    }

    public function name(): string
    {
        return $this->name;
    }

    /** Start (or join) the session. Idempotent. */
    public function start(): void
    {
        if ($this->started) {
            return;
        }
        $this->started = true;
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            if (!isset($_SESSION) || !is_array($_SESSION)) {
                $_SESSION = [];
            }
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $this->configure();
        session_start();
    }

    /**
     * Name, save path, cookie parameters and no cache limiter, without
     * starting — so whoever starts it (also Delight\Auth) gets them, and
     * the remember-cookie name is right. Bootstrap::createApp() calls it
     * before anything is sent. Web only; idempotent.
     */
    public function configure(): void
    {
        if ($this->configured || PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' || session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $this->configured = true;
        if ($this->savePath !== '') {
            session_save_path($this->savePath);
        }
        session_name($this->name);
        // Never take a session id the client made up (session fixation).
        ini_set('session.use_strict_mode', '1');
        session_set_cookie_params($this->cookie);
        session_cache_limiter('');
    }

    /** Whether this request uses a session (started here or by anyone else). */
    public function started(): bool
    {
        return $this->started || session_status() === PHP_SESSION_ACTIVE;
    }

    /**
     * The request carries a session to continue: the session cookie or the
     * admin's "remember me" cookie (Delight\Auth signs in from it).
     *
     * @param array<string, mixed> $cookies
     */
    public function resumable(array $cookies): bool
    {
        if (isset($cookies[$this->name]) && $cookies[$this->name] !== '') {
            return true;
        }
        return isset($cookies[\Delight\Auth\Auth::createRememberCookieName($this->name)]);
    }
}
