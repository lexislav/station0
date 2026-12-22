<?php

declare(strict_types=1);

namespace Station0\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Station0\Service\SearchIndex;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** A typo in a block's schema.yaml or a template manifest: pages and forms stay up, hidden values stay hidden. */
final class BrokenSchemaAppTest extends TestCase
{
    use BootsApp;

    private const SCHEMA   = "label: Note\nfields:\n  shown: { type: text, label: S }\n  internal: { type: text, label: I, search: false }\n";
    private const MANIFEST = "fields:\n  remark: { type: text, label: R, search: false }\n";
    private const PAGE     = "Title: About\nStatus: published\nRemark: walrus remark\n---\n- type: text\n  body: Plain giraffe\n"
        . "- type: note\n  shown: visible heron\n  internal: hidden zebra\n";

    private function site(string $schema, string $manifest, ?int $role = null): \Slim\App
    {
        return $this->boot([], $role, '<main>{{ content|raw }}</main>', function (TestSite $site) use ($schema, $manifest): void {
            $site->write('site/content/pages/about/page.txt', self::PAGE);
            $site->write('site/templates/page.blocks.yaml', $manifest);
            $site->write('site/templates/blocks/note/schema.yaml', $schema);
            $site->write('site/templates/blocks/note/template.twig', '<b>{{ block.shown }}</b>');
        });
    }

    /** @return list<string> which of the words the index finds */
    private function found(\Slim\App $app): array
    {
        $index = $app->getContainer()->get(SearchIndex::class);
        return array_values(array_filter(['giraffe', 'heron', 'zebra', 'walrus'], fn (string $w): bool => $index->search($w) !== []));
    }

    public function testReadableSchemas(): void
    {
        $app = $this->site(self::SCHEMA, self::MANIFEST);
        self::assertStringContainsString('<b>visible heron</b>', (string) $this->get($app, '/about')->getBody());
        self::assertSame(['giraffe', 'heron'], $this->found($app));
    }

    /** @return array<string, array{string}> */
    public static function broken(): array
    {
        return [
            'syntax'         => [rtrim(self::SCHEMA, " }\n")],
            'not a map'      => ["just text\n"],
            'fields: a text' => ["label: Note\nfields: none\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('broken')]
    public function testBrokenBlockSchema(string $schema): void
    {
        $app  = $this->site($schema, self::MANIFEST, \Delight\Auth\Role::ADMIN);
        $page = $this->get($app, '/about');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('Plain giraffe', (string) $page->getBody());
        self::assertStringContainsString('<!-- block:note render error', (string) $page->getBody());
        self::assertStringNotContainsString('heron', (string) $page->getBody());
        self::assertSame(['giraffe'], $this->found($app));

        $form = $this->get($this->reboot(), '/admin/pages/about/edit');
        self::assertSame(200, $form->getStatusCode());
        self::assertStringContainsString('hidden zebra', (string) $form->getBody(), 'kept for the save');
        self::assertStringContainsString('This site has no form for this type of block', (string) $form->getBody());
    }

    public function testBrokenManifest(): void
    {
        $app = $this->site(self::SCHEMA, rtrim(self::MANIFEST, " }\n"));
        self::assertSame(200, $this->get($app, '/about')->getStatusCode());
        self::assertSame(['giraffe', 'heron'], $this->found($app));
    }
}
