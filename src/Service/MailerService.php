<?php

declare(strict_types=1);

namespace Station0\Service;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

/**
 * Outgoing mail. SMTP when `mail.host` is set to something else than
 * `localhost` or a `mail.username` is set; otherwise PHP's mail() (the
 * server's sendmail). An empty host counts as not set; with a username it is
 * an incomplete SMTP setup and sending throws.
 * There is no fallback from a failing SMTP server to mail(): the exception
 * reaches the caller. `mail.transport: log` (Bootstrap) passes a closure
 * that writes writable/logs/mail.log instead.
 */
final class MailerService
{
    /** Seconds a test send waits for the SMTP server (PHPMailer's default is 300). */
    public const TEST_TIMEOUT = 15;
    /** Lines of the SMTP conversation kept for a failed test. */
    private const TRANSCRIPT_LINES = 60;

    /**
     * @param ?\Closure(string, string, string): void $transport  replaces PHPMailer
     *        (to, subject, HTML body) — `mail.transport: log`, tests capture mail with it
     */
    public function __construct(
        private readonly array $config,
        private readonly ?\Closure $transport = null,
    ) {}

    private function isSmtpConfigured(): bool
    {
        return !in_array($this->host(), ['', 'localhost'], true) || ($this->config['username'] ?? '') !== '';
    }

    /** `MAIL_HOST=` in .env arrives as an empty string, not as a missing key. */
    private function host(): string
    {
        return trim((string) ($this->config['host'] ?? 'localhost'));
    }

    /**
     * How mail leaves, for the admin and `console mail:test` (never the password).
     *
     * @return array{method: string, host: ?string, port: ?int, encryption: ?string,
     *               username: ?string, from: string, fromName: string, fromValid: bool}
     *   method: smtp | mail (PHP mail()) | log (writable/logs/mail.log) | custom (another closure)
     */
    public function describe(): array
    {
        $method = match (true) {
            $this->transport !== null => ($this->config['transport'] ?? '') === 'log' ? 'log' : 'custom',
            $this->isSmtpConfigured() => 'smtp',
            default                   => 'mail',
        };
        $smtp = $method === 'smtp';
        $from = (string) ($this->config['from'] ?? '');
        return [
            'method'     => $method,
            'host'       => $smtp ? $this->host() : null,
            'port'       => $smtp ? (int) ($this->config['port'] ?? 587) : null,
            'encryption' => $smtp ? ((string) ($this->config['encryption'] ?? '') ?: null) : null,
            'username'   => $smtp ? ((string) ($this->config['username'] ?? '') ?: null) : null,
            'from'       => $from,
            'fromName'   => (string) ($this->config['fromName'] ?? ''),
            // PHPMailer refuses an invalid sender (noreply@localhost has no dot in the domain).
            'fromValid'  => PHPMailer::validateAddress($from),
        ];
    }

    public function send(string $to, string $subject, string $body): void
    {
        if ($this->transport !== null) {
            ($this->transport)($to, $subject, $body);
            return;
        }
        $this->build($to, $subject, $body)->send();
    }

    /**
     * Send and report instead of throwing: the admin "Send a test e-mail"
     * and `console mail:test`. SMTP waits at most TEST_TIMEOUT seconds; a
     * failure carries the last lines of the SMTP conversation (credentials
     * hidden by PHPMailer, the password removed again here).
     *
     * @return array{ok: bool, error: ?string, transcript: list<string>}
     */
    public function test(string $to, string $subject, string $body): array
    {
        $lines = [];
        try {
            if ($this->transport !== null) {
                ($this->transport)($to, $subject, $body);
                return ['ok' => true, 'error' => null, 'transcript' => []];
            }
            $mail = $this->build($to, $subject, $body);
            if ($mail->Mailer === 'smtp') {
                $mail->Timeout     = self::TEST_TIMEOUT;
                $mail->SMTPDebug   = SMTP::DEBUG_SERVER;
                $mail->Debugoutput = static function (string $line) use (&$lines): void {
                    foreach (preg_split('/\R/', rtrim($line)) ?: [] as $l) {
                        if (trim($l) !== '') {
                            $lines[] = rtrim($l);
                        }
                    }
                };
            }
            $mail->send();
            return ['ok' => true, 'error' => null, 'transcript' => []];
        } catch (\Throwable $e) {
            $message = trim($e->getMessage());
            if ($message === '' && isset($mail)) {
                $message = trim($mail->ErrorInfo);
            }
            return [
                'ok'         => false,
                'error'      => $this->redact($message !== '' ? $message : get_class($e)),
                'transcript' => array_map($this->redact(...), array_slice($lines, -self::TRANSCRIPT_LINES)),
            ];
        }
    }

    private function build(string $to, string $subject, string $body): PHPMailer
    {
        $mail = new PHPMailer(true);

        if ($this->isSmtpConfigured()) {
            if ($this->host() === '') {
                throw new \RuntimeException('MAIL_USERNAME is set but MAIL_HOST is empty: set the SMTP server, or clear the username to use PHP mail().');
            }
            $mail->isSMTP();
            $mail->Host       = $this->host();
            $mail->Port       = $this->config['port'];
            $mail->SMTPAuth   = $this->config['username'] !== '';
            $mail->Username   = $this->config['username'];
            $mail->Password   = $this->config['password'];
            $mail->SMTPSecure = $this->config['encryption'];
        } else {
            $mail->isMail();
        }

        $mail->setFrom($this->config['from'], $this->config['fromName']);
        $mail->addAddress($to);
        $mail->CharSet  = 'UTF-8';
        $mail->Subject  = $subject;
        $mail->isHTML(true);
        $mail->Body     = $body;
        $mail->AltBody  = strip_tags($body);

        return $mail;
    }

    /** The password (plain and base64, as AUTH sends it) never reaches the screen. */
    private function redact(string $text): string
    {
        $password = (string) ($this->config['password'] ?? '');
        if ($password === '') {
            return $text;
        }
        return str_replace([$password, base64_encode($password)], '[hidden]', $text);
    }
}
