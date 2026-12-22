<?php

declare(strict_types=1);

namespace Station0\Tests\Multilingual;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** `translate: false` block fields: shared across languages on read, not stored in translations, locked in the admin. */
final class SharedBlockFieldsAppTest extends TestCase
{
    use BootsApp;

    private const CS = <<<YAML
        - type: gallery
          title: Galerie
          images:
            - { src: a.jpg, alt: Áčko }
            - { src: b.jpg, alt: Béčko }
        YAML;

    private function app(?int $role = null): App
    {
        return $this->boot([], $role, null, function (TestSite $site): void {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/templates/blocks/gallery/schema.yaml', <<<YAML
                label: Gallery
                fields:
                  title: { type: text, label: Title }
                  images:
                    type: list
                    label: Images
                    item:
                      src: { type: image, label: Image, translate: false }
                      alt: { type: text, label: Alt }
                YAML);
            $site->write('site/templates/blocks/gallery/template.twig',
                '{{ block.title }}:{% for i in block.images %}[{{ i.src }}|{{ i.alt }}]{% endfor %}');
            $site->write('site/content/pages/about/page.txt', "Title: O nás\nStatus: published\n---\n" . self::CS . "\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About\n---\n- type: gallery\n  title: Gallery\n  images:\n    - { alt: A }\n");
        });
    }

    public function testImagesAreSharedAndCaptionsTranslated(): void
    {
        self::assertStringContainsString('Gallery:[/media/about/a.jpg|A][/media/about/b.jpg|Béčko]', (string) $this->get($this->app(), '/en/about')->getBody());
        self::assertStringContainsString('Galerie:[/media/about/a.jpg|Áčko][/media/about/b.jpg|Béčko]', (string) $this->get($this->reboot(null), '/about')->getBody());

        // A photo replaced in the default language shows up in English too.
        $file = $this->site->dir . '/site/content/pages/about/page.txt';
        file_put_contents($file, str_replace('a.jpg', 'new.jpg', (string) file_get_contents($file)));
        touch($file, time() + 5);
        self::assertStringContainsString('Gallery:[/media/about/new.jpg|A]', (string) $this->get($this->reboot(null), '/en/about')->getBody());
    }

    public function testAdminLocksSharedFieldsAndSavesWithoutThem(): void
    {
        $app  = $this->app(Role::ADMIN);
        $html = (string) $this->get($app, '/admin/pages/about/edit?lang=en')->getBody();
        self::assertStringContainsString('list-field--shared', $html);
        self::assertMatchesRegularExpression('#class="field field--img field-shared"\s+inert#', $html);
        self::assertStringContainsString('value="b.jpg"', $html, 'merged list shown');
        $shared = substr($html, strpos($html, 'list-field--shared"'));
        $shared = substr($shared, 0, (int) strpos($shared, 'gallery-uploader'));
        self::assertStringContainsString('value="b.jpg"', $shared);
        self::assertStringNotContainsString('class="list-item-handle"', $shared, 'a shared list keeps the default order: no drag handles');

        $posted = "- type: gallery\n  title: Gallery!\n  images:\n    - { src: a.jpg, alt: A }\n    - { src: b.jpg, alt: B }\n";
        $res = $this->post($app, '/admin/pages/about/update?lang=en', [
            'title' => 'About', 'body' => $posted, 'visibility_status' => 'published',
        ], '/admin/pages/about/edit?lang=en');
        self::assertSame(302, $res->getStatusCode());
        $en = (string) file_get_contents($this->site->dir . '/site/content/pages/about/page.en.txt');
        self::assertStringContainsString('Gallery!', $en);
        self::assertStringNotContainsString('.jpg', $en, 'shared image refs stay in page.txt');
        self::assertStringContainsString('Gallery!:[/media/about/a.jpg|A][/media/about/b.jpg|B]', (string) $this->get($this->reboot(null), '/en/about')->getBody());

        // The default-language form is not locked.
        $cs = (string) $this->get($this->reboot(Role::ADMIN), '/admin/pages/about/edit')->getBody();
        self::assertStringNotContainsString('list-field--shared"', $cs, 'no locked list (the editor script names the class)');
    }

    /** Text + gallery on /story: two blocks, the gallery has shared image refs. */
    private function storyApp(string $en): App
    {
        $app = $this->app(Role::ADMIN);
        $this->site->write('site/content/pages/story/page.txt', "Title: Příběh\nStatus: published\n---\n- type: text\n  body: Úvod\n" . self::CS . "\n");
        $this->site->write('site/content/pages/story/page.en.txt', "Title: Story\n---\n" . $en);
        $this->site->write('site/content/pages/plain/page.txt', "Title: Prosté\nStatus: published\n---\n- type: text\n  body: Jedna\n");
        return $this->reboot(Role::ADMIN);
    }

    public function testTranslationTabLocksTheBlockStructure(): void
    {
        $app  = $this->storyApp("- type: text\n  body: Intro\n- type: gallery\n  title: Gallery\n");
        $html = (string) $this->get($app, '/admin/pages/story/edit?lang=en')->getBody();
        self::assertStringContainsString('is-structure-locked', $html);
        self::assertStringContainsString('builder-locked-hint', $html);
        $list = substr($html, (int) strpos($html, 'id="block-list"'));
        $list = substr($list, 0, (int) strpos($list, 'id="block-live"'));
        self::assertSame(2, substr_count($list, 'class="block-item"'));
        foreach (['class="block-handle"', 'block-up', 'block-down', 'block-remove', 'block-add-toggle', 'id="block-add-menu"'] as $needle) {
            self::assertStringNotContainsString($needle, $list, $needle);
        }
        self::assertStringNotContainsString('lang_block_structure_aligned', $html);
        self::assertStringNotContainsString('class="notice" role="status"', $html, 'aligned translation: no notice');

        // The default tab and a translation of a page without shared fields stay free.
        foreach (['/admin/pages/story/edit', '/admin/pages/plain/edit?lang=en'] as $url) {
            $free = (string) $this->get($this->reboot(Role::ADMIN), $url)->getBody();
            self::assertStringNotContainsString('is-structure-locked', $free, $url);
            self::assertStringContainsString('class="block-handle"', $free, $url);
            self::assertStringContainsString('builder-add-top', $free, $url);
        }
    }

    public function testPostedTranslationIsAlignedToTheDefaultStructure(): void
    {
        $app = $this->storyApp("- type: text\n  body: Intro\n- type: gallery\n  title: Gallery\n");
        // Reordered, with an extra block — e.g. a crafted post.
        $posted = "- type: gallery\n  title: Gallery!\n  images:\n    - { src: x.jpg, alt: A }\n    - { alt: B }\n"
                . "- type: text\n  body: Intro!\n- type: text\n  body: Extra\n";
        $res = $this->post($app, '/admin/pages/story/update?lang=en', [
            'title' => 'Story', 'body' => $posted, 'visibility_status' => 'published',
        ], '/admin/pages/story/edit?lang=en');
        self::assertSame(302, $res->getStatusCode());

        $en = (string) file_get_contents($this->site->dir . '/site/content/pages/story/page.en.txt');
        self::assertStringNotContainsString('Extra', $en);
        self::assertStringNotContainsString('.jpg', $en, 'shared refs still stripped');
        self::assertLessThan(strpos($en, 'Gallery!'), strpos($en, 'Intro!'), 'default order: text, gallery');
        self::assertStringContainsString('Intro!Gallery!:[/media/story/a.jpg|A][/media/story/b.jpg|B]',
            str_replace(["\n", '<p>', '</p>'], '', (string) $this->get($this->reboot(null), '/en/story')->getBody()));
    }

    public function testOutOfStepTranslationOpensAligned(): void
    {
        $app  = $this->storyApp("- type: gallery\n  title: Gallery\n  images:\n    - { alt: A }\n- type: text\n  body: Intro\n");
        $html = (string) $this->get($app, '/admin/pages/story/edit?lang=en')->getBody();
        self::assertStringContainsString('class="notice" role="status"', $html, 're-aligned notice');
        $list = substr($html, (int) strpos($html, 'id="block-list"'));
        self::assertMatchesRegularExpression('#data-type="text".*data-type="gallery"#s', $list, 'default order');
        self::assertStringContainsString('value="a.jpg"', $list, 'shared images merged at the new position');
        self::assertMatchesRegularExpression('#id="save-btn"[^>]*>#', $html);
        self::assertDoesNotMatchRegularExpression('#id="save-btn"[^>]*disabled#', $html, 'saving the fix is one click');
    }

    // ── A block list with elements without a `type` ───────────────────────

    public function testMixedBodyIsMergedShownAndSavedWithoutLoss(): void
    {
        $loose = "- body: %s\n- note: %s\n- %s\n";
        $this->app(Role::ADMIN);
        $this->site->write('site/content/pages/story/page.txt', "Title: Příběh\nStatus: published\n---\n" . self::CS . "\n" . sprintf($loose, 'Bez typu', 'poznámka', 'slova'));
        $this->site->write('site/content/pages/story/page.en.txt', "Title: Story\n---\n- type: gallery\n  title: Gallery\n  images:\n    - { alt: A }\n" . sprintf($loose, 'No type', 'remark', 'words'));

        $public = (string) $this->get($this->reboot(null), '/en/story')->getBody();
        self::assertStringContainsString('Gallery:[/media/story/a.jpg|A][/media/story/b.jpg|Béčko]', $public, 'shared images in the translation');
        self::assertStringContainsString('<p>No type</p>', $public);

        foreach (['' => ['Bez typu', 'poznámka', 'slova'], '?lang=en' => ['No type', 'remark', 'words']] as $query => [$body, $note, $words]) {
            $app  = $this->reboot(Role::ADMIN);
            $html = (string) $this->get($app, '/admin/pages/story/edit' . $query)->getBody();
            self::assertStringContainsString('<textarea data-field="body" hidden>' . $body . '</textarea>', $html, 'editable as text');
            // What the form posts back for the rest: the placeholders' raw data.
            preg_match_all('#<script type="application/json" class="block-raw">(.*?)</script>#s', $html, $m);
            self::assertSame([['note' => $note], $words], array_map(fn (string $j) => json_decode($j, true), $m[1]));

            $posted = "- type: gallery\n  title: Gallery\n  images:\n    - { src: a.jpg, alt: A }\n    - { src: b.jpg, alt: B }\n- type: text\n  body: {$body}\n- note: {$note}\n- {$words}\n";
            $res = $this->post($app, '/admin/pages/story/update' . $query, [
                'title' => 'Story', 'slug' => 'story', 'body' => $posted, 'visibility_status' => 'published',
            ], '/admin/pages/story/edit' . $query);
            self::assertSame(302, $res->getStatusCode());
            $file = (string) file_get_contents($this->site->dir . '/site/content/pages/story/page' . ($query === '' ? '' : '.en') . '.txt');
            foreach ([$body, 'note: ' . $note, '- ' . $words] as $kept) {
                self::assertStringContainsString($kept, $file);
            }
            self::assertSame($query === '', str_contains($file, '.jpg'), 'shared images only in the default file');
        }
    }
}
