<?php

declare(strict_types=1);

namespace Station0\Support;

use Psr\Log\LoggerInterface;

/**
 * Jobs that run after the response has been sent (container service).
 *
 * The first defer() registers one shutdown function: it closes the session,
 * finishes the response (`fastcgi_finish_request` under PHP-FPM) and then
 * runs the queued jobs in order. A job that throws is logged and the rest
 * still run. Used where the work must not show in the response time — the
 * password-reset and member sign-in link e-mails, so a known address answers
 * as fast as an unknown one.
 *
 * Without PHP-FPM (`php -S`, mod_php) the jobs still run after the response
 * body was written, but the connection may stay open until they finish.
 *
 * Tests: `new AfterResponse($logger, manual: true)`, then pending() / run().
 */
final class AfterResponse
{
    /** @var list<callable(): void> */
    private array $jobs = [];
    private bool $registered = false;

    public function __construct(
        private readonly ?LoggerInterface $logger = null,
        private readonly bool $manual = false,
    ) {}

    /** @param callable(): void $job */
    public function defer(callable $job): void
    {
        $this->jobs[] = $job;
        if ($this->manual || $this->registered) {
            return;
        }
        $this->registered = true;
        register_shutdown_function(function (): void {
            ignore_user_abort(true);
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();   // don't block the visitor's next request
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            $this->run();
        });
    }

    /** Jobs not run yet. */
    public function pending(): int
    {
        return count($this->jobs);
    }

    /** Run (and forget) the queued jobs. */
    public function run(): void
    {
        while ($this->jobs !== []) {
            $job = array_shift($this->jobs);
            try {
                $job();
            } catch (\Throwable $e) {
                $this->logger?->error('Deferred job failed: ' . $e->getMessage());
            }
        }
    }
}
