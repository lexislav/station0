<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Seo;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** The page form's SEO previews: /admin/seo/resolve (Seo\Preview) and the panel. */
final class SeoPreviewAppTest extends TestCase
{
    use BootsApp;

    private const LAYOUT = '<html><head>{{ head_tags() }}</head><body>{{ content|raw }}</body></html>';

    private function app(?\Closure $prepare = null, ?int $role = Role::EDITOR, array $options = []): App
    {
        $options += ['canonicalBase' => 'https://example.com', 'siteName' => 'Studio'];
        return $this->boot(['seo' => $options], $role, self::LAYOUT, function (TestSite $site) use ($prepare) {
            $site->write('site/content/pages/about/page.txt',
                "Title: About\nMetatitle: About us\nStatus: published\n---\n# Heading\n\nWe make **chairs** & tables in Brno since 1990.\n");
            if ($prepare !== null) {
                $prepare($site);
            }
        });
    }

    /** @return array<string, mixed> */
    private function resolve(App $app, string $query, ?array $post = null, int $status = 200): array
    {
        $res = $post === null
            ? $this->get($app, '/admin/seo/resolve?' . $query)
            : $this->post($app, '/admin/seo/resolve?' . $query, $post, '/admin/pages/about/edit');
        self::assertSame($status, $res->getStatusCode(), (string) $res->getBody());
        self::assertStringStartsWith('application/json', $res->getHeaderLine('Content-Type'));
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        return json_decode((string) $res->getBody(), true);
    }

    private static function meta(string $html, string $attr, string $name): ?string
    {
        return preg_match('/<meta ' . $attr . '="' . preg_quote($name, '/') . '" content="([^"]*)">/', $html, $m)
            ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5) : null;
    }

    private static function png(string $file, int $w, int $h): void
    {
        imagepng(imagecreatetruecolor($w, $h), $file);
    }

    public function testResolvedValuesMatchTheHead(): void
    {
        $gd  = extension_loaded('gd');
        $app = $this->app(function (TestSite $site) use ($gd) {
            if ($gd) {
                self::png($site->dir . '/site/content/pages/about/hero.png', 1600, 900);
            }
            $site->write('site/content/pages/about/page.txt',
                "Title: About\nMetatitle: About us\nStatus: published\nSeo_og_title: Our chairs\n" . ($gd ? "Seo_image: hero.png\nSeo_image_alt: A chair\n" : '')
                . "---\n# Heading\n\nWe make **chairs** & tables in Brno since 1990.\n");
        }, null);
        $html = (string) $this->get($app, '/about')->getBody();

        $app = $this->reboot(Role::EDITOR);
        $r   = $this->resolve($app, 'path=/about');

        self::assertSame('<title>' . htmlspecialchars($r['title']) . '</title>', preg_match('#<title>.*?</title>#', $html, $m) ? $m[0] : null);
        self::assertSame('About us · Studio', $r['title']);
        self::assertSame(self::meta($html, 'name', 'description'), $r['description']);
        self::assertSame('We make chairs & tables in Brno since 1990.', $r['description']);
        self::assertSame(self::meta($html, 'name', 'robots'), $r['robots']);
        self::assertSame(self::meta($html, 'property', 'og:title'), $r['shareTitle']);
        self::assertSame(self::meta($html, 'property', 'og:description'), $r['shareDescription']);
        self::assertSame(self::meta($html, 'property', 'og:url'), $r['url']);
        self::assertSame('https://example.com/about', $r['url']);
        self::assertSame('Studio', $r['siteName']);
        self::assertTrue($r['indexable']);
        self::assertSame(['titlePx' => 580, 'descriptionPx' => 920, 'descriptionLength' => 160], $r['limits']);
        if ($gd) {
            self::assertSame(self::meta($html, 'property', 'og:image'), $r['image']['url']);
            self::assertSame(self::meta($html, 'property', 'og:image:alt'), $r['image']['alt']);
            self::assertSame(1200, $r['image']['width']);
            self::assertStringStartsWith('/thumb/1200x630-c/', $r['image']['src']);   // local, for the admin
        }
    }

    public function testUnsavedValuesAndPlaceholders(): void
    {
        $app = $this->app();
        $r   = $this->resolve($app, 'path=/about', [
            'title'     => 'About',
            'metatitle' => 'Chairs from Brno',
            'fields'    => json_encode(['seo_description' => 'Handmade *oak* chairs.', 'seo_og_description' => '', 'seo_noindex' => true]),
        ]);
        self::assertSame('Chairs from Brno · Studio', $r['title']);
        self::assertSame('Handmade oak chairs.', $r['description']);
        self::assertSame('Chairs from Brno', $r['shareTitle']);
        self::assertSame('Handmade oak chairs.', $r['shareDescription']);
        self::assertFalse($r['indexable']);
        self::assertStringStartsWith('noindex', $r['robots']);
        self::assertFalse($r['descriptionCut']);

        // Placeholders: what an empty field falls back to.
        self::assertSame('We make chairs & tables in Brno since 1990.', $r['placeholders']['seo_description']);
        self::assertSame('Chairs from Brno', $r['placeholders']['seo_og_title']);
        self::assertSame('Handmade oak chairs.', $r['placeholders']['seo_og_description']);
        self::assertSame('Chairs from Brno', $r['placeholders']['seo_image_alt']);
        self::assertSame('https://example.com/about', $r['placeholders']['seo_canonical']);
        self::assertSame('', $r['placeholders']['seo_image']);

        // Nothing was saved.
        self::assertStringNotContainsString('Seo_', (string) file_get_contents($this->site->dir . '/site/content/pages/about/page.txt'));

        // A typed description longer than descriptionLength is reported.
        $r = $this->resolve($app, 'path=/about', ['fields' => json_encode(['seo_description' => str_repeat('word ', 40)])]);
        self::assertTrue($r['descriptionCut']);
        self::assertStringEndsWith('…', $r['description']);

        // A template page field `summary` is a description fallback.
        $r = $this->resolve($app, 'path=/about', ['fields' => json_encode(['summary' => 'From the summary.'])]);
        self::assertSame('From the summary.', $r['description']);
    }

    public function testImagePlaceholderIsTheSourceFromTheText(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('GD needed');
        }
        $app = $this->app(function (TestSite $site) {
            self::png($site->dir . '/site/content/pages/about/photo.png', 1600, 900);
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\nText.\n\n![Photo](photo.png)\n");
        });
        $r = $this->resolve($app, 'path=/about');
        self::assertSame('/media/about/photo.png', $r['placeholders']['seo_image']);
        self::assertStringStartsWith('/thumb/1200x630-c/', $r['image']['src']);
        self::assertSame('/media/about/photo.png', $r['image']['source']);
    }

    public function testRolesAndSections(): void
    {
        // Signed out: the admin sign-in.
        $app = $this->app(null, null);
        self::assertSame(302, $this->get($app, '/admin/seo/resolve?path=/about')->getStatusCode());

        // An editor cannot lay the admin-only `canonical` field over the page.
        $app = $this->reboot(Role::EDITOR);
        $fields = ['fields' => json_encode(['seo_canonical' => '/elsewhere'])];
        self::assertSame('https://example.com/about', $this->resolve($app, 'path=/about', $fields)['url']);
        $app = $this->reboot(Role::ADMIN);
        self::assertSame('https://example.com/elsewhere', $this->resolve($app, 'path=/about', $fields)['url']);

        self::assertSame(['error' => 'not_found'], $this->resolve($app, 'path=/missing', null, 404));
    }

    public function testPanelOnTheEditFormOnly(): void
    {
        $app  = $this->app();
        $edit = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        self::assertStringContainsString('id="panel-seo-preview"', $edit);
        self::assertStringContainsString('data-url="/admin/seo/resolve?path=%2Fabout"', $edit);
        self::assertStringContainsString('Search &amp; sharing preview', $edit);

        $new = (string) $this->get($app, '/admin/pages/new')->getBody();
        self::assertStringNotContainsString('id="panel-seo-preview"', $new);
    }

    public function testTranslation(): void
    {
        $app = $this->app(function (TestSite $site) {
            $site->configure([
                'languages'        => ['cs' => ['locale' => 'cs_CZ'], 'en' => ['locale' => 'en-gb']],
                'languageFallback' => 'content',
            ]);
            $site->write('site/content/pages/about/page.txt', "Title: O nás\nStatus: published\nSeo_description: Česky\n---\nO nás\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About\nSlug: about-us\nSeo_description: English\n---\nAbout\n");
        });
        $en = $this->resolve($app, 'path=/about&lang=en');
        self::assertSame('en', $en['lang']);
        self::assertSame('https://example.com/en/about-us', $en['url']);
        self::assertSame('English', $en['description']);
        self::assertSame('About · Studio', $en['title']);

        $cs = $this->resolve($app, 'path=/about');
        self::assertSame('https://example.com/about', $cs['url']);
        self::assertSame('Česky', $cs['description']);

        $edit = (string) $this->get($app, '/admin/pages/about/edit?lang=en')->getBody();
        self::assertStringContainsString('data-url="/admin/seo/resolve?path=%2Fabout&amp;lang=en"', $edit);
    }
}
