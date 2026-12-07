<?php

declare(strict_types=1);

namespace Station0\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\ContentIndex;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** The content index in the running app and in bin/console (index:rebuild, cache:clear). */
final class ContentIndexAppTest extends TestCase
{
    use BootsApp;

    private const TEMPLATE = '<h1>{{ page.title }}</h1>{% for p in child_pages(page.urlPath) %}[{{ p.title }}]{% endfor %}'
        . '{% for i in collection("products") %}({{ i.title }}){% endfor %}';

    private function site(array $config = []): App
    {
        return $this->boot([], null, self::TEMPLATE, function (TestSite $site) use ($config): void {
            if ($config !== []) {
                $site->configure($config);
            }
        });
    }

    private function body(App $app, string $path): string
    {
        return (string) $this->get($app, $path)->getBody();
    }

    /** @return array{int, string} */
    private function console(string ...$args): array
    {
        $root = dirname(__DIR__, 2);
        $cmd  = 'SITE_PATH=' . escapeshellarg($this->site->dir . '/site') . ' ' . escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg($root . '/bin/console') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        exec('cd ' . escapeshellarg($root) . ' && ' . $cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testDefaultModePicksUpHandEditsOnTheNextRequest(): void
    {
        $app = $this->site();
        self::assertStringContainsString('[Post](Chair)', $this->body($app, '/blog'));
        self::assertFileExists($this->site->dir . '/writable/cache/' . ContentIndex::INDEX_FILE);

        $this->site->write('site/content/pages/blog/post/page.txt', "Title: Post edited by hand\nStatus: published\n---\n");
        $this->site->write('site/content/collections/products/table/item.txt', "Title: Table\nStatus: published\n---\n");
        self::assertStringContainsString('[Post edited by hand](Chair)(Table)', $this->body($this->reboot(null), '/blog'));
    }

    public function testVersionModeWaitsForCacheClear(): void
    {
        $app = $this->site(['index' => ['check' => 'version']]);
        self::assertStringContainsString('[Post]', $this->body($app, '/blog'));

        $this->site->write('site/content/pages/blog/post/page.txt', "Title: Post edited by hand\nStatus: published\n---\n");
        self::assertStringContainsString('[Post]', $this->body($this->reboot(null), '/blog'));

        [$code, $out] = $this->console('cache:clear');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('[Post edited by hand]', $this->body($this->reboot(null), '/blog'));
    }

    public function testIndexRebuildCommand(): void
    {
        $this->site();
        [$code, $out] = $this->console('index:rebuild');
        self::assertSame(0, $code, $out);
        self::assertMatchesRegularExpression('/5 stránek, 1 položek/', $out);

        [, $help] = $this->console('help');
        self::assertStringContainsString('index:rebuild', $help);
    }
}
