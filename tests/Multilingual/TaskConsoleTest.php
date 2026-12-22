<?php

declare(strict_types=1);

namespace Station0\Tests\Multilingual;

use PHPUnit\Framework\TestCase;
use Station0\Bootstrap;
use Station0\Service\TaskLauncher;
use Station0\Service\TaskRegistry;
use Station0\Tests\Plugin\TestSite;

/**
 * Site tasks on a two-language site: `task:run` and the background worker
 * (`task:worker`, the `spawn` runner) see the same site as a run inside the
 * web app — languages, shared page and block fields, title collation.
 */
final class TaskConsoleTest extends TestCase
{
    private const EN_ITEM = "Title: Eva\nStatus: published\n---\n- type: photo\n  src: old.jpg\n  alt: English alt\n";

    private const TASK = <<<'PHP'
        <?php
        return ['label' => 'Probe', 'run' => function (\Station0\Service\TaskContext $task): int {
            $about = $task->pages()->in('en')->find('/about');
            $task->info('page: ' . $about->title . ' ' . $about->lang . ' ' . ($about->extra['price'] ?? '-'));
            $task->info('default: ' . $task->pages()->find('/about')->title . ' ' . $task->pages()->find('/about')->lang);
            $task->info('order: ' . implode(' ', array_map(fn ($p) => $p->title, $task->pages()->children('/trees'))));
            $item = $task->collections()->in('en')->find('people', 'eva');
            $task->info('item: ' . (str_contains($item->body, 'eva.jpg') ? 'shared' : 'own') . ' src');
            $item->title = 'Eva E.';
            $task->collections()->in('en')->save($item);
            return 0;
        }];
        PHP;

    private const EXPECTED = [
        'page: About us en 120',
        'default: O nás cs',
        'order: Cedr Čilimník Dub',
        'item: shared src',
    ];

    private TestSite $site;

    protected function setUp(): void
    {
        $this->site = new TestSite();
        $this->site->configure([
            'languages' => ['cs' => ['locale' => 'cs_CZ'], 'en' => ['locale' => 'en_US']],
            'tasks'     => ['runner' => 'inline'],
        ]);
        $this->site->write('site/templates/page.blocks.yaml', "fields:\n  price: { type: number, translate: false }\n");
        $this->site->write('site/templates/blocks/photo/schema.yaml', "fields:\n  src: { type: image, translate: false }\n  alt: { type: text }\n");
        $this->site->write('site/templates/blocks/photo/template.twig', '');
        $this->site->write('site/content/pages/about/page.txt', "Title: O nás\nStatus: published\nPrice: 120\n---\nO nás\n");
        $this->site->write('site/content/pages/about/page.en.txt', "Title: About us\nPrice: 5\n---\nAbout\n");
        $this->site->write('site/content/pages/trees/page.txt', "Title: Stromy\nStatus: published\nChildOrder: title-asc\n---\n");
        foreach (['Dub', 'Čilimník', 'Cedr'] as $i => $title) {
            $this->site->write("site/content/pages/trees/t{$i}/page.txt", "Title: {$title}\nStatus: published\n---\n");
        }
        $this->site->write('site/content/collections/people/eva/item.txt', "Title: Eva\nStatus: published\n---\n- type: photo\n  src: eva.jpg\n  alt: Popis\n");
        $this->site->write('site/content/collections/people/eva/item.en.txt', self::EN_ITEM);
        $this->site->write('site/tasks/probe.php', self::TASK);
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testTaskRunSeesTheMultilingualSite(): void
    {
        [$code, $out] = $this->console('task:run', 'probe');
        self::assertSame(0, $code, implode("\n", $out));
        self::assertSame($this->expected(), $out);
        $this->assertSavedTranslation();
    }

    public function testBackgroundWorkerMatchesAnInlineRun(): void
    {
        $container = Bootstrap::container($this->site->config(), require dirname(__DIR__, 2) . '/config/roles.php', dirname(__DIR__, 2));
        $tasks     = $container->get(TaskRegistry::class);
        $task      = $tasks->find('probe');

        $inline = $container->get(TaskLauncher::class)->start($task, [], 'hook');
        $this->assertSavedTranslation();
        $this->site->write('site/content/collections/people/eva/item.en.txt', self::EN_ITEM);

        // What the `spawn` runner does: a queued record, run by another process.
        $queued = $tasks->runs()->create('probe', 'hook', null, [], []);
        [$code, $out] = $this->console('task:worker', $queued);
        self::assertSame(0, $code, implode("\n", $out));

        self::assertSame('done', $tasks->runs()->get($queued)['status']);
        self::assertSame($this->expected(), $this->lines($tasks, $queued));
        self::assertSame($this->lines($tasks, $inline), $this->lines($tasks, $queued));
        $this->assertSavedTranslation();
    }

    public function testRetitleStripsSharedBlockFields(): void
    {
        $this->site->write('site/content/collections/people/_collection.yaml', "title: \"{role}\"\nfields:\n  role: { type: text }\n");
        $this->site->write('site/content/collections/people/eva/item.en.txt', str_replace('Status:', "Role: Director\nStatus:", self::EN_ITEM));
        [$code, $out] = $this->console('collections:retitle');
        self::assertSame(0, $code, implode("\n", $out));
        $this->assertSavedTranslation('Director');
    }

    /** The console takes repositories and the database from the container only. */
    public function testConsoleBuildsNoRepositoriesOfItsOwn(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/console');
        self::assertDoesNotMatchRegularExpression('/new\s+\\\\?(\w+\\\\)*(ContentRepository|CollectionRepository|PDO)\s*\(/', $source);
    }

    /** @return list<string> */
    private function expected(): array
    {
        if (!class_exists(\Collator::class)) {
            self::markTestSkipped('ext-intl needed for the collated order.');
        }
        return self::EXPECTED;
    }

    private function assertSavedTranslation(string $title = 'Eva E.'): void
    {
        $file = (string) file_get_contents($this->site->dir . '/site/content/collections/people/eva/item.en.txt');
        self::assertStringContainsString('Title: ' . $title, $file);
        self::assertStringContainsString('English alt', $file);
        self::assertStringNotContainsString('src:', $file, 'the shared block field stays in the default file');
    }

    /** @return list<string> */
    private function lines(TaskRegistry $tasks, string $id): array
    {
        return array_column($tasks->info($id)['output'], 'text');
    }

    /** @return array{int, list<string>} exit code, output lines */
    private function console(string ...$args): array
    {
        $root = dirname(__DIR__, 2);
        exec('cd ' . escapeshellarg($root) . ' && SITE_PATH=' . escapeshellarg($this->site->dir . '/site') . ' '
            . escapeshellarg(PHP_BINARY) . ' bin/console ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $code);
        return [$code, $out];
    }
}
