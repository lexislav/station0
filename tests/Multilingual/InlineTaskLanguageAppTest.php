<?php

declare(strict_types=1);

namespace Station0\Tests\Multilingual;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\Languages;
use Station0\Service\TaskLauncher;
use Station0\Service\TaskRegistry;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * A task run inside a request (`inline`, `fastcgi`, `'background' => false`)
 * reads the site's default language like `task:run` and the spawned worker,
 * whatever language the visitor who triggered it asked for — and the page
 * render that goes on afterwards keeps the visitor's language.
 */
final class InlineTaskLanguageAppTest extends TestCase
{
    use BootsApp;

    private const TEMPLATE = '<html lang="{{ lang }}"><h1>{{ page.title }}</h1>{{ content|raw }}'
        . '|nav:{% for p in nav_pages() %}<a href="{{ url(p) }}">{{ p.title }}</a>{% endfor %}'
        . '|people:{% for i in collection("people") %}{{ i.title }}{% endfor %}'
        . '|t:{{ t("greeting") }}';

    private const TASK = <<<'PHP'
        <?php
        return ['on' => ['visibility.changed'], 'run' => function (\Station0\Service\TaskContext $task): int {
            $about = $task->pages()->find('/about');
            $task->info('page: ' . $about->title . ' ' . $about->lang);
            $task->info('untranslated: ' . ($task->pages()->find('/only')?->title ?? 'null'));
            $task->info('children: ' . implode(' ', array_map(fn ($p) => $p->title, $task->pages()->children('/about'))));
            $task->info('item: ' . $task->collections()->find('people', 'eva')->title);
            $about->extra['stamp'] = 'task';
            $task->pages()->save($about);
            if (is_file(__DIR__ . '/fail')) {
                throw new \RuntimeException('boom');
            }
            return 0;
        }];
        PHP;

    private const EXPECTED = ['page: O nás cs', 'untranslated: Jen česky', 'children: Tým', 'item: Eva česky'];

    private function app(bool $fail = false): App
    {
        $app = $this->boot([], null, self::TEMPLATE, function (TestSite $site) use ($fail): void {
            $site->configure([
                'languages' => ['cs' => ['label' => 'Čeština'], 'en' => ['label' => 'English']],
                'tasks'     => ['runner' => 'inline'],
            ]);
            $site->write('site/content/pages/about/page.txt', "Title: O nás\nStatus: published\n---\nČesky\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About us\n---\nIn English\n");
            $site->write('site/content/pages/about/team/page.txt', "Title: Tým\nStatus: published\n---\n");
            $site->write('site/content/pages/about/team/page.en.txt', "Title: Team\n---\n");
            $site->write('site/content/pages/only/page.txt', "Title: Jen česky\nStatus: published\n---\n");
            // Went live half an hour ago, after the last scan below.
            $site->write('site/content/pages/news/page.txt', "Title: Novinka\nStatus: published\nPublishAt: "
                . date('Y-m-d H:i', time() - 1800) . "\n---\n");
            $site->write('site/content/collections/people/eva/item.txt', "Title: Eva česky\nStatus: published\n---\n");
            $site->write('site/content/collections/people/eva/item.en.txt', "Title: Eva English\n---\n");
            $site->write('site/lang/cs.yaml', "greeting: Ahoj\n");
            $site->write('site/lang/en.yaml', "greeting: Hello\n");
            $site->write('site/tasks/probe.php', self::TASK);
            if ($fail) {
                $site->write('site/tasks/fail', '');
            }
            $site->write('writable/cache/.visibility-scanned', (string) (time() - 3600));
        });
        return $app;
    }

    public function testInlineHookReadsTheDefaultLanguageAndTheResponseStaysEnglish(): void
    {
        $html = (string) $this->get($this->app(), '/en/about')->getBody();

        $run = $this->lastRun();
        self::assertSame('visibility.changed', $run['event']['event']);
        self::assertSame('done', $run['status']);
        self::assertSame(self::EXPECTED, array_column($run['output'], 'text'));
        $this->assertSavedToTheDefaultFile();
        $this->assertEnglish($html);
    }

    public function testTheResponseStaysEnglishWhenTheTaskThrows(): void
    {
        $html = (string) $this->get($this->app(true), '/en/about')->getBody();

        $run = $this->lastRun();
        self::assertSame('failed', $run['status']);
        self::assertSame(self::EXPECTED, array_slice(array_column($run['output'], 'text'), 0, 4));
        self::assertStringContainsString('boom', end($run['output'])['text']);
        $this->assertEnglish($html);
    }

    /** The `fastcgi` runner: a queued run executed at the end of the request, still in its language. */
    public function testDeferredRunReadsTheDefaultLanguage(): void
    {
        $this->app();
        $this->container->get(Languages::class)->setCurrent('en');
        $tasks = $this->container->get(TaskRegistry::class);
        $id    = $tasks->runs()->create('probe', 'hook', null, [], []);
        $this->container->get(TaskLauncher::class)->work($id);

        self::assertSame(self::EXPECTED, array_column($tasks->info($id)['output'], 'text'));
        self::assertSame('en', $this->container->get(Languages::class)->current());
    }

    private function lastRun(): array
    {
        $run = $this->container->get(TaskRegistry::class)->lastRun('probe');
        self::assertNotNull($run, 'the hook ran inside the request');
        return $run;
    }

    private function assertEnglish(string $html): void
    {
        self::assertStringContainsString('<html lang="en"><h1>About us</h1><p>In English</p>', $html);
        self::assertStringContainsString('<a href="/en/about">About us</a>', $html);
        self::assertStringNotContainsString('Jen česky', $html, 'untranslated pages stay out of the English menu');
        self::assertStringContainsString('|people:Eva English|t:Hello', $html);
    }

    private function assertSavedToTheDefaultFile(): void
    {
        $dir = $this->site->dir . '/site/content/pages/about/';
        self::assertStringContainsString('task', (string) file_get_contents($dir . 'page.txt'));
        self::assertStringNotContainsString('task', (string) file_get_contents($dir . 'page.en.txt'));
    }
}
