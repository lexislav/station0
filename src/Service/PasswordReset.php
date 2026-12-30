<?php

declare(strict_types=1);

namespace Station0\Service;

use Delight\Auth\EmailNotVerifiedException;
use Delight\Auth\InvalidEmailException;
use Delight\Auth\ResetDisabledException;
use Delight\Auth\TooManyRequestsException;
use Psr\Log\LoggerInterface;

/**
 * Sends the admin password-reset e-mail (container service).
 *
 * Runs after the response (`AuthController::forgotPassword()` defers it), so
 * nothing here may reach the visitor: whatever happens — unknown or
 * unverified address, suspended account, reset disabled, Delight's own throttle, a mail failure
 * — is only logged (`app.log`, never the token). The e-mail goes out only
 * when Delight issued a token, i.e. for a real account.
 */
final class PasswordReset
{
    /**
     * @param \Closure(string, callable(string, string): void): void $forgot
     *        Delight's `Auth::forgotPassword($email, $callback)`
     */
    public function __construct(
        private readonly \Closure $forgot,
        private readonly MailerService $mailer,
        private readonly LoggerInterface $logger,
        private readonly string $baseUrl,
        private readonly string $adminPath,
        private readonly array $lang = [],
        /** @var ?\Closure(string): bool  Whether the address belongs to a suspended account. */
        private readonly ?\Closure $isSuspended = null,
    ) {}

    public function send(string $email): void
    {
        try {
            if ($this->isSuspended !== null && ($this->isSuspended)($email)) {
                $this->logger->info('Password reset requested for a suspended account; nothing sent.', ['email' => $email]);
                return;
            }
            ($this->forgot)($email, function (string $selector, string $token) use ($email): void {
                $link = rtrim($this->baseUrl, '/') . $this->adminPath . '/reset-password?selector='
                    . rawurlencode($selector) . '&token=' . rawurlencode($token);
                $body = '<p>' . htmlspecialchars($this->t('email_reset_intro')) . '</p>'
                    . '<p><a href="' . htmlspecialchars($link) . '">' . htmlspecialchars($link) . '</a></p>'
                    . '<p>' . htmlspecialchars($this->t('email_reset_ignore')) . '</p>';
                try {
                    $this->mailer->send($email, $this->t('email_reset_subject'), $body);
                    $this->logger->info('Password reset link sent.', ['email' => $email]);
                } catch (\Throwable $e) {
                    $this->logger->error('Password reset e-mail failed: ' . $e->getMessage(), ['email' => $email]);
                }
            });
        } catch (InvalidEmailException) {
            $this->logger->info('Password reset requested for an unknown address; nothing sent.', ['email' => $email]);
        } catch (EmailNotVerifiedException) {
            $this->logger->info('Password reset requested for an unverified account; nothing sent.', ['email' => $email]);
        } catch (ResetDisabledException) {
            $this->logger->info('Password reset is disabled for this account; nothing sent.', ['email' => $email]);
        } catch (TooManyRequestsException) {
            $this->logger->warning('Password reset throttled by the auth library; nothing sent.', ['email' => $email]);
        } catch (\Throwable $e) {
            $this->logger->error('Password reset failed: ' . $e->getMessage(), ['email' => $email]);
        }
    }

    private function t(string $key): string
    {
        return $this->lang[$key] ?? $key;
    }
}
