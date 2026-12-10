<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use DI\Container;
use Delight\Auth\Auth;
use Delight\Auth\UserManager;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Station0\Bootstrap;
use Station0\Plugin\Analytics\Collector;
use Station0\Plugin\Analytics\Store;
use Station0\Tests\Plugin\TestSite;

/**
 * The full app on a TestSite with the analytics plugin, keeping the
 * container (hits are written by Collector::flush(), which a real request
 * runs after the response) and an optional fixed clock for the Store.
 */
trait BootsAnalytics
{
    private ?TestSite $site = null;
    private ?Container $container = null;
    private TestHandler $log;
    private ?int $now = null;

    protected function tearDown(): void
    {
        $this->container?->get(Collector::class)->flush();
        $this->site?->remove();
        unset($_SESSION);
    }

    private function boot(array $options = [], ?int $role = null, ?\Closure $prepare = null): App
    {
        $this->site?->remove();
        $this->site = new TestSite(['analytics' => $options]);
        if ($prepare !== null) {
            $prepare($this->site);
        }
        return $this->reboot($role);
    }

    private function reboot(?int $role = null): App
    {
        $config    = $this->site->config();
        $roles     = require dirname(__DIR__, 3) . '/config/roles.php';
        $this->log = new TestHandler();
        $logger    = new Logger('test', [$this->log]);
        $container = Bootstrap::container($config, $roles, dirname(__DIR__, 3), Bootstrap::plugins($config, $logger), $logger);
        $container->set(Auth::class, (new \ReflectionClass(Auth::class))->newInstanceWithoutConstructor());
        if ($this->now !== null) {
            $clock = fn (): int => $this->now;
            $container->set(Store::class, fn () => new Store($this->dbFile(), 30, 25, $clock));
        }
        $_SESSION = $role === null ? [] : [
            UserManager::SESSION_FIELD_LOGGED_IN => true,
            UserManager::SESSION_FIELD_USER_ID   => 1,
            UserManager::SESSION_FIELD_EMAIL     => 'ed@example.com',
            UserManager::SESSION_FIELD_ROLES     => $role,
        ];
        if ($role !== null) {
            $container->get(\Station0\Support\Session::class)->start();
        }
        $this->container = $container;
        return Bootstrap::app($container);
    }

    private function dbFile(): string
    {
        return $this->site->dir . '/writable/analytics.sqlite';
    }

    private const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15';

    /** A GET as a browser sends it (UA, Accept-Language, REMOTE_ADDR). */
    private function visit(App $app, string $path, array $headers = [], string $ip = '203.0.113.42', string $method = 'GET'): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'http://example.org' . $path, ['REMOTE_ADDR' => $ip]);
        $headers += ['User-Agent' => self::UA, 'Accept-Language' => 'cs,en;q=0.8', 'Accept' => 'text/html'];
        foreach ($headers as $name => $value) {
            if ($value !== null) {
                $request = $request->withHeader($name, $value);
            }
        }
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        return $app->handle($request->withQueryParams($query));
    }

    private function flush(): int
    {
        return $this->container->get(Collector::class)->flush();
    }

    /** @return list<array<string, mixed>> */
    private function hits(): array
    {
        if (!is_file($this->dbFile())) {
            return [];
        }
        $pdo = new \PDO('sqlite:' . $this->dbFile());
        return $pdo->query('SELECT * FROM hits ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }
}
