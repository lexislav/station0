<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Composer\InstalledVersions;
use Delight\Auth\Auth;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Station0\Plugin\Plugins;
use Station0\Plugin\PluginSettings;
use Station0\Service\MailerService;
use Station0\Service\RateLimiter;
use Station0\Support\PageTemplates;
use Station0\Support\SqliteCheck;
use Station0\Support\SqliteRepair;
use Station0\Support\TimeLimit;

/**
 * `{adminPath}/settings` (admins): environment, plugins, templates, and the
 * "E-mail" section — how mail is sent (`MailerService::describe()`) and a
 * test send (`POST /settings/test-mail`, `MailerService::test()`, sent in the
 * request so the result shows at once; `TEST_MAX` per `TEST_WINDOW` per account),
 * and "Databases": an integrity check of the SQLite files on request
 * (`POST /settings/check-databases`, `SqliteCheck::integrity()`, only reads).
 */
final class SettingsController
{
    use Responds;

    public const TEST_MAX    = 10;
    public const TEST_WINDOW = 3600;
    /** Seconds after which the database check begins no further file. */
    public const CHECK_BUDGET = 15.0;

    public function __construct(
        private readonly Auth $auth,
        private readonly Twig $twig,
        private readonly array $roles,
        private readonly string $templatesDir,
        private readonly ?Plugins $plugins = null,
        private readonly ?PluginSettings $pluginSettings = null,
        private readonly ?MailerService $mailer = null,
        private readonly ?RateLimiter $throttle = null,
        /** @var array<string, mixed> admin strings (`lang`) — the test e-mail's text */
        private readonly array $lang = [],
        private readonly ?SqliteCheck $sqlite = null,
    ) {}

    public function index(Request $request, Response $response): Response
    {
        return $this->render($response, []);
    }

    /** Check every SQLite file and show the result. Changes nothing. */
    public function checkDatabases(Request $request, Response $response): Response
    {
        if ($this->sqlite === null) {
            return $response->withStatus(404);
        }
        $limit = TimeLimit::start(120);
        try {
            $databases = $this->sqlite->integrity(self::CHECK_BUDGET);
        } finally {
            TimeLimit::restore($limit);
        }
        return $this->render($response, [], $databases);
    }

    /** Send a test e-mail (default: to the signed-in admin) and show the outcome. */
    public function testMail(Request $request, Response $response): Response
    {
        if ($this->mailer === null) {
            return $response->withStatus(404);
        }
        $to  = trim((string) (((array) $request->getParsedBody())['to'] ?? ''));
        $key = 'admin-mail-test:' . (int) $this->auth->getUserId();

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return $this->render($response->withStatus(422), ['to' => $to, 'error' => 'settings_mail_err_address']);
        }
        if (($wait = $this->throttle?->blocked($key) ?? 0) > 0) {
            return $this->render($this->tooMany($response, $wait),
                ['to' => $to, 'error' => 'settings_mail_err_throttled']);
        }
        $this->throttle?->hit($key, self::TEST_MAX, self::TEST_WINDOW);

        $info    = $this->mailer->describe();
        $result  = $this->mailer->test($to, $this->testSubject(), $this->testBody($info));
        return $this->render($response->withStatus($result['ok'] ? 200 : 502), [
            'to'         => $to,
            'sent'       => $result['ok'],
            'error'      => $result['ok'] ? null : 'settings_mail_failed',
            'detail'     => $result['error'],
            'transcript' => $result['transcript'],
        ]);
    }

    private function testSubject(): string
    {
        return $this->str('settings_mail_test_subject', 'Test e-mail from {site}', ['{site}' => $this->siteName()]);
    }

    /** @param array<string, mixed> $info MailerService::describe() */
    private function testBody(array $info): string
    {
        $h      = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $method = $this->methodLabel($info);
        return '<p>' . $h($this->str('settings_mail_test_body', 'This is a test e-mail from {site}. If you are reading it, the site can send mail.', ['{site}' => $this->siteName()])) . '</p>'
            . '<p><small>' . $h($this->str('settings_mail_method', 'Sent via')) . ': ' . $h($method)
            . '<br>' . $h($this->str('settings_mail_test_by', 'Sent by')) . ': ' . $h((string) $this->auth->getEmail())
            . '<br>' . $h(date('Y-m-d H:i:s T')) . '</small></p>';
    }

    /** @param array<string, mixed> $info */
    private function methodLabel(array $info): string
    {
        return match ($info['method']) {
            'smtp'  => 'SMTP ' . $info['host'] . ':' . $info['port'],
            'mail'  => 'PHP mail()',
            'log'   => 'writable/logs/mail.log',
            default => $info['method'],
        };
    }

    private function siteName(): string
    {
        $app = $this->twig->getEnvironment()->getGlobals()['app'] ?? [];
        return (string) ($app['name'] ?? '') ?: 'Station0';
    }

    /** @param array<string, string> $vars */
    private function str(string $key, string $fallback, array $vars = []): string
    {
        $s = $this->lang[$key] ?? null;
        return strtr(is_string($s) ? $s : $fallback, $vars);
    }

    /**
     * @param array<string, mixed> $mailTest outcome of a test send (to, sent, error, detail, transcript)
     * @param ?list<array> $databases result of the database check, null = not run
     */
    private function render(Response $response, array $mailTest, ?array $databases = null): Response
    {
        $pageTemplates = PageTemplates::in($this->templatesDir);

        $blockTypes = [];
        $blocksDir = $this->templatesDir . '/blocks';
        if (is_dir($blocksDir)) {
            foreach (glob($blocksDir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
                $blockTypes[] = basename($d);
            }
            sort($blockTypes);
        }

        $cmsVersion = class_exists(InstalledVersions::class)
            ? (InstalledVersions::getPrettyVersion('lexislav/station0') ?? 'dev')
            : 'dev';

        $deps = [];
        if (class_exists(InstalledVersions::class)) {
            foreach (['slim/slim', 'twig/twig', 'league/commonmark', 'delight-im/auth'] as $pkg) {
                $v = InstalledVersions::getPrettyVersion($pkg);
                if ($v !== null) {
                    $deps[$pkg] = $v;
                }
            }
        }

        return $this->twig->render($response->withHeader('Cache-Control', 'private, no-store'), '@admin/settings.twig', [
            'user' => [
                'email'   => $this->auth->getEmail(),
                'isAdmin' => $this->auth->hasRole($this->roles['admin']),
            ],
            'phpVersion'    => PHP_VERSION,
            'cmsVersion'    => $cmsVersion,
            'pageTemplates' => $pageTemplates,
            'blockTypes'    => $blockTypes,
            'deps'          => $deps,
            'plugins'       => $this->pluginRows(),
            'mail'          => $this->mailer?->describe(),
            'mailTest'      => $mailTest + ['to' => (string) $this->auth->getEmail()],
            'databases'     => $databases ?? $this->databases(),
            'databasesChecked' => $databases !== null,
        ]);
    }

    /** The files and what earlier automatic checks and repairs noted, without checking anything. */
    private function databases(): ?array
    {
        if ($this->sqlite === null) {
            return null;
        }
        $out = [];
        foreach ($this->sqlite->databases() as $file => $kind) {
            $out[] = ['name' => basename($file), 'kind' => $kind, 'size' => (int) @filesize($file),
                'state' => null, 'messages' => [], 'repair' => SqliteRepair::status($file)];
        }
        return $out;
    }

    /** Enabled plugins, with a settings link where the user may edit them. */
    private function pluginRows(): array
    {
        if ($this->plugins === null) {
            return [];
        }
        $editable = $this->pluginSettings?->editable() ?? [];
        return array_map(static fn (array $p): array => $p + [
            'settingsLabel' => $editable[$p['name']] ?? null,
        ], $this->plugins->info());
    }
}
