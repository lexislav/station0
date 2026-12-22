<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\SearchIndex;
use Station0\Service\UnknownBlocks;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Blocks of a type the site no longer has: not shown, kept, removed only by an admin's choice. */
final class UnknownBlocksAppTest extends TestCase
{
    use BootsApp;

    private const URL = '/admin/settings/unknown-blocks';

    /** @param array<string, string> $files */
    private function site(array $files, ?int $role = Role::ADMIN): App
    {
        return $this->boot([], $role, prepare: function (TestSite $site) use ($files): void {
            $site->configure(['languages' => ['cs' => ['label' => 'CS'], 'en' => ['label' => 'EN']]]);
            $site->write('site/templates/blocks/quote/schema.yaml', "label: Quote\nfields:\n  text: { type: text, label: Text }\n  photo: { type: text, label: Photo, translate: false }\n");
            $site->write('site/templates/blocks/quote/template.twig', '<q>{{ block.text }}|{{ block.photo }}</q>');
            $site->write('site/templates/blocks/bare/template.twig', 'BARE');
            foreach ($files as $path => $text) {
                $site->write('site/content/' . $path, $text);
            }
        });
    }

    private function file(string $path): string
    {
        return (string) file_get_contents($this->site->dir . '/site/content/' . $path);
    }

    /** @return array<string, string> entry key ⇒ version, of one type */
    private function versions(string $type): array
    {
        foreach ($this->container->get(UnknownBlocks::class)->find() as $group) {
            if ($group['type'] === $type) {
                return array_column($group['entries'], 'version', 'key');
            }
        }
        return [];
    }

    public function testListedNotRenderedNotSearched(): void
    {
        $app = $this->site([
            'pages/about/page.txt' => "Title: About\nStatus: published\n---\n- type: ghost\n  text: Phantomword\n- type: quote\n  text: Realword\n- type: bare\n",
            'collections/people/ann/item.txt' => "Title: Ann\nStatus: draft\n---\n- type: ghost\n  text: x\n",
        ]);
        $html = (string) $this->get($app, self::URL)->getBody();
        self::assertStringContainsString('value="page:/about"', $html);
        self::assertStringContainsString('value="item:people/ann"', $html);
        self::assertStringContainsString('Phantomword', $html, 'the data that would go');
        self::assertStringNotContainsString('name="type" value="bare"', $html, 'a template without a schema still renders');
        self::assertStringContainsString(self::URL, (string) $this->get($this->reboot(), '/admin/settings')->getBody());

        $form = (string) $this->get($this->reboot(), '/admin/pages/about/edit')->getBody();
        self::assertStringContainsString('Unknown block: ghost', $form);
        self::assertStringContainsString('href="' . self::URL . '"', $form);

        $public = (string) $this->get($this->reboot(null), '/about')->getBody();
        self::assertStringContainsString('Realword', $public);
        self::assertStringNotContainsString('Phantomword', $public);
        $search = $this->container->get(SearchIndex::class);
        self::assertCount(0, $search->search('Phantomword'));
        self::assertCount(1, $search->search('Realword'));
    }

    /** Also a type that never had a schema: no other file says that it went. */
    public function testSearchFollowsATypeThatGoesAndComesBack(): void
    {
        $this->site(['pages/about/page.txt' => "Title: About\n---\n- type: bare\n  text: Phantomword\n"]);
        $found = function (): int {
            $this->reboot();
            return count($this->container->get(SearchIndex::class)->search('Phantomword'));
        };
        self::assertSame(1, $found());
        $template = $this->site->dir . '/site/templates/blocks/bare/template.twig';
        unlink($template);
        self::assertSame(0, $found());
        file_put_contents($template, 'BARE');
        self::assertSame(1, $found());
    }

    public function testRemovesFromTheTickedEntriesInEveryLanguage(): void
    {
        $head = "Title: About\nUpdated: 2020-01-01 10:00:00\nStatus: published\n---\n\n";
        $app  = $this->site([
            'pages/about/page.txt'    => $head . "- type: ghost\n  text: a\n# note\n- type: quote\n  text: Citát\n  photo: 2024-01-02\n",
            'pages/about/page.en.txt' => "Title: About EN\n---\n\n- type: ghost\n  text: b\n- type: quote\n  text: Quote\n",
            'pages/other/page.txt'    => "Title: Other\nStatus: published\n---\n- type: ghost\n  text: keep\n",
        ]);
        $versions = $this->versions('ghost');
        self::assertCount(2, $versions);
        $other = $this->file('pages/other/page.txt');

        $res = $this->post($app, self::URL . '/remove', ['type' => 'ghost', 'entries' => ['page:/about'], 'versions' => $versions]);
        self::assertSame(303, $res->getStatusCode());
        self::assertSame(self::URL . '?removed=2&skipped=0', $res->getHeaderLine('Location'));
        self::assertSame($head . "- type: quote\n  text: Citát\n  photo: 2024-01-02\n", str_replace("# note\n", '', $this->file('pages/about/page.txt')));
        self::assertSame("Title: About EN\n---\n\n- type: quote\n  text: Quote\n", $this->file('pages/about/page.en.txt'));
        self::assertSame($other, $this->file('pages/other/page.txt'), 'not ticked');
        self::assertStringContainsString('<q>Quote|', (string) $this->get($this->reboot(null), '/en/about')->getBody());
    }

    public function testNestedBlocksAndPagesLeftWithoutBlocks(): void
    {
        $app = $this->site([
            'pages/a/page.txt'    => "Title: A\n---\n- type: columns\n  layout: 1-1\n  columns:\n    - blocks:\n        - type: ghost\n        - type: quote\n          text: In\n    - blocks: []\n",
            'pages/b/page.txt'    => "Title: B\n---\n- type: quote\n  text: B\n",
            'pages/b/page.en.txt' => "Title: B\n---\n- type: ghost\n",
            'pages/c/page.txt'    => "Title: C\n---\n- type: ghost\n",
        ]);
        $versions = $this->versions('ghost');
        $this->post($app, self::URL . '/remove', ['type' => 'ghost', 'entries' => array_keys($versions), 'versions' => $versions]);
        self::assertStringNotContainsString('ghost', $this->file('pages/a/page.txt'));
        self::assertStringContainsString('text: In', $this->file('pages/a/page.txt'));
        self::assertStringEndsWith("---\n\n[]\n", $this->file('pages/b/page.en.txt'), 'an empty body would show the default text');
        self::assertSame("Title: C\n---\n\n\n", $this->file('pages/c/page.txt'));
        self::assertSame([], $this->container->get(UnknownBlocks::class)->find());
    }

    public function testSkipsWhatChangedAndTypesThatAreBack(): void
    {
        $page = "Title: A\n---\n- type: ghost\n  text: a\n";
        $app  = $this->site(['pages/a/page.txt' => $page, 'pages/b/page.txt' => "Title: B\n---\n- type: quote\n  text: q\n"]);
        $versions = $this->versions('ghost');
        $this->site->write('site/content/pages/a/page.txt', $page . "- type: quote\n  text: new\n");
        $res = $this->post($app, self::URL . '/remove', ['type' => 'ghost', 'entries' => ['page:/a'], 'versions' => $versions]);
        self::assertStringEndsWith('?removed=0&skipped=1', $res->getHeaderLine('Location'));
        self::assertStringContainsString('ghost', $this->file('pages/a/page.txt'));

        // A type the site has is never deleted here.
        $v = \Station0\Support\ContentVersion::of($this->site->dir . '/site/content/pages/b/page.txt');
        $this->post($this->reboot(), self::URL . '/remove', ['type' => 'quote', 'entries' => ['page:/b'], 'versions' => ['page:/b' => $v]]);
        self::assertStringContainsString('type: quote', $this->file('pages/b/page.txt'));
    }

    /** A typo in schema.yaml is not a missing type: nothing to delete. */
    public function testATypeWithAnUnreadableSchemaIsNotUnknown(): void
    {
        $this->site(['pages/b/page.txt' => "Title: B\n---\n- type: quote\n  text: q\n"]);
        $this->site->write('site/templates/blocks/quote/schema.yaml', "label: [broken\n");
        @unlink($this->site->dir . '/site/templates/blocks/quote/template.twig');
        self::assertStringContainsString('No unknown blocks', (string) $this->get($this->reboot(), self::URL)->getBody());
    }

    public function testAdminsOnly(): void
    {
        $app = $this->site(['pages/a/page.txt' => "Title: A\n---\n- type: ghost\n"], Role::EDITOR);
        self::assertSame(403, $this->get($app, self::URL)->getStatusCode());
        self::assertSame(403, $this->post($app, self::URL . '/remove', ['type' => 'ghost', 'entries' => ['page:/a']])->getStatusCode());
        $form = (string) $this->get($app, '/admin/pages/a/edit')->getBody();
        self::assertStringContainsString('Unknown block: ghost', $form);
        self::assertStringNotContainsString(self::URL, $form);
    }

    /** The block structure of a translation is locked to the default's: no × there, so a save must not drop it. */
    public function testSavingALockedTranslationKeepsIt(): void
    {
        $app = $this->site([
            'pages/a/page.txt'    => "Title: A\n---\n- type: quote\n  text: Citát\n  photo: p\n",
            'pages/a/page.en.txt' => "Title: A\n---\n- type: ghost\n  text: b\n- type: quote\n  text: Quote\n",
        ]);
        $res = $this->post($app, '/admin/pages/a/update?lang=en', [
            'title' => 'A', 'visibility_status' => 'published',
            'body'  => "- type: ghost\n  text: b\n- type: quote\n  text: Quote 2\n",
        ]);
        self::assertSame(302, $res->getStatusCode());
        $en = $this->file('pages/a/page.en.txt');
        self::assertMatchesRegularExpression('/Quote 2.*type: ghost\n  text: b/s', $en);
    }
}
