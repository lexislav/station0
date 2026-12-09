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
}
