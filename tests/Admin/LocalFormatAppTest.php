<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\PasswordHash;
use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Plugin\Redirects\Log;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Dates, numbers and file sizes of admin screens in an English and a Czech admin (Support\LocalFormat). */
final class LocalFormatAppTest extends TestCase
{
    use BootsApp;

    /**
     * The same screen in both languages, non-breaking spaces shown as `_`.
     *
     * @return array{en: string, cs: string}
     */
    private function both(string $path): array
    {
        $out = [];
        foreach (['en', 'cs', 'de'] as $locale) {
            $this->site->configure(['admin_locale' => $locale]);
            $res = $this->get($this->reboot(), $path);
            self::assertSame(200, $res->getStatusCode(), $path);
            $out[$locale] = str_replace("\u{A0}", '_', (string) $res->getBody());
        }
        self::assertSame(self::dates($out['en']), self::dates($out['de']), 'unknown language ⇒ English');
        return $out;
    }

    /** @return list<string> */
    private static function dates(string $html): array
    {
        preg_match_all('/[A-Z][a-z]{2}_\d+,_\d{4}(?:_\d\d:\d\d)?/', $html, $m);
        self::assertNotSame([], $m[0]);
        return $m[0];
    }

    public function testItemList(): void
    {
        $this->boot([], Role::ADMIN, null, function (TestSite $site): void {
            @mkdir($site->dir . '/site/content/collections/banners/spring', 0775, true);
            $site->write('site/content/collections/banners/_collection.yaml', "label: Banners\nlist:\n  columns: [title, expireAt, status]\n");
            $site->write('site/content/collections/banners/spring/item.txt', "Title: Spring\nStatus: published\nExpireAt: 2099-03-31 23:59\n---\n");
        });
        $html = $this->both('/admin/collections/banners');
        self::assertMatchesRegularExpression('~<time datetime="2099-03-31T23:59:00[^"]*">Mar_31,_2099_23:59</time>~', $html['en']);
        self::assertMatchesRegularExpression('~<time datetime="2099-03-31T23:59:00[^"]*">31._3._2099_23:59</time>~', $html['cs']);
        self::assertMatchesRegularExpression('~<span class="tag ok" title="[^"]*Mar_31,_2099_23:59~', $html['en'], 'status tooltip');
        self::assertMatchesRegularExpression('~<span class="tag ok" title="[^"]*31\._3\._2099_23:59~', $html['cs']);
    }

    public function testProfile(): void
    {
        $this->get($this->boot([]), '/admin/profile'); // creates the database
        $pdo = new \PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite');
        $pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered, last_login) VALUES (1, ?, ?, ?, 1, ?, ?, ?)')
            ->execute(['ed@example.com', PasswordHash::from('old-secret'), 'ed', Role::ADMIN,
                strtotime('2026-03-05 10:00'), strtotime('2026-12-23 19:42')]);
        $html = $this->both('/admin/profile');
        self::assertStringContainsString('<dd>Mar_5,_2026</dd>', $html['en']);
        self::assertStringContainsString('<dd>Dec_23,_2026_19:42</dd>', $html['en']);
        self::assertStringContainsString('<dd>5._3._2026</dd>', $html['cs']);
        self::assertStringContainsString('<dd>23._12._2026_19:42</dd>', $html['cs']);
    }

    public function testRedirectsListAndNumbers(): void
    {
        $app = $this->boot(['redirects' => []], Role::ADMIN, null, function (TestSite $site): void {
            $site->write('site/content/_redirects.yaml', "- from: /old\n  to: /about\n  auto: 2026-03-05\n  note: Renamed\n");
        });
        $this->get($app, '/admin/redirects'); // creates the log's tables
        $store = $app->getContainer()->get(\Station0\Plugin\Redirects\Store::class);
        $pdo = new \PDO('sqlite:' . $this->site->dir . '/writable/' . Log::FILE);
        $pdo->prepare('INSERT INTO station0_redirect_hits (rule, hits, last_hit) VALUES (?, 1234, ?)')
            ->execute([$store->load()['rules'][0]['id'], date('c', strtotime('2026-12-23 19:42'))]);

        $html = $this->both('/admin/redirects');
        self::assertStringContainsString('title="Dec_23,_2026_19:42">Dec_23,_2026</time>', $html['en']);
        self::assertStringContainsString('title="23._12._2026_19:42">23._12._2026</time>', $html['cs']);
        self::assertStringContainsString('<td class="redirects-hits">1,234</td>', $html['en']);
        self::assertStringContainsString('<td class="redirects-hits">1_234</td>', $html['cs']);
        self::assertStringContainsString('Renamed · Mar_5,_2026', $html['en']);
        self::assertStringContainsString('Renamed · 5._3._2026', $html['cs']);
    }

    public function testFileSizesAndTheSeparatorsForScripts(): void
    {
        $this->boot([], Role::ADMIN, null, function (TestSite $site): void {
            $site->configure(['media' => ['maxImageSize' => '1.5MB']]);
            $site->write('site/templates/page.blocks.yaml', "fields:\n  hero: { type: image, label: Hero }\n");
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\n");
            $site->write('site/content/pages/about/big.pdf', str_repeat('x', (int) (2.5 * 1048576)));
        });
        $html = [];
        foreach (['en', 'cs'] as $locale) {
            $this->site->configure(['admin_locale' => $locale, 'media' => ['maxImageSize' => '1.5MB']]);
            $html[$locale] = str_replace("\u{A0}", '_', (string) $this->get($this->reboot(), '/admin/pages/about/edit')->getBody());
        }
        self::assertStringContainsString('<span class="page-file-size">2.5_MB</span>', $html['en']);
        self::assertStringContainsString('<span class="page-file-size">2,5_MB</span>', $html['cs']);
        self::assertMatchesRegularExpression('~class="field-limit">[^<]*1\.5_MB~', $html['en']);
        self::assertMatchesRegularExpression('~class="field-limit">[^<]*1,5_MB~', $html['cs']);
        self::assertStringContainsString('number: {"decimal":".","thousands":","}', $html['en']);
        self::assertStringContainsString('number: {"decimal":",","thousands":"\u00a0"}', $html['cs']);
    }
}
