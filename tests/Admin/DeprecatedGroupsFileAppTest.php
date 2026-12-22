<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** site/content/collections/_groups.yaml: still read, logged at most once a day, admin requests only. */
final class DeprecatedGroupsFileAppTest extends TestCase
{
    use BootsApp;

    /** @return list<string> */
    private function lines(): array
    {
        return array_values(array_filter(
            array_map(fn ($r) => $r->message, $this->log->getRecords()),
            fn (string $m) => str_starts_with($m, 'Deprecated: ') && str_contains($m, '_groups.yaml'),
        ));
    }

    private function prepare(string $file): \Closure
    {
        return function (TestSite $site) use ($file): void {
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\ngroup: shop\n");
            $site->write('site/content/' . $file, "shop: { label: Old shop tab }\n");
        };
    }

    public function testOldFileStillWorksAndIsLoggedOnce(): void
    {
        $app = $this->boot([], null, null, $this->prepare('collections/_groups.yaml'));
        self::assertSame(200, $this->get($app, '/about')->getStatusCode());
        self::assertSame([], $this->lines(), 'public requests never look');

        $app = $this->reboot();
        self::assertStringContainsString('Old shop tab', (string) $this->get($app, '/admin/collections/products')->getBody());
        self::assertCount(1, $this->lines());
        self::assertStringContainsString('/site/content/_groups.yaml', $this->lines()[0]);

        $this->get($this->reboot(), '/admin/collections/products');   // the next request
        self::assertSame([], $this->lines());
    }

    public function testNoWarningWithTheCurrentFile(): void
    {
        $app = $this->boot([], prepare: $this->prepare('_groups.yaml'));
        self::assertStringContainsString('Old shop tab', (string) $this->get($app, '/admin/collections/products')->getBody());
        self::assertSame([], $this->lines());
    }
}
