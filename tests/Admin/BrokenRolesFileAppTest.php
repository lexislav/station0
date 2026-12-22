<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** A `_collection.yaml` / `_groups.yaml` that cannot be read must not open what it may restrict. */
final class BrokenRolesFileAppTest extends TestCase
{
    use BootsApp;

    /** @param array<string, string> $files */
    private function site(int $role, array $files): \Slim\App
    {
        return $this->boot([], $role, null, function (TestSite $site) use ($files): void {
            $site->write('site/content/collections/secret/_collection.yaml', "label: Secret\n");
            $site->write('site/content/collections/secret/a/item.txt', "Title: A\n---\nx\n");
            $site->write('site/content/collections/open/_collection.yaml', "label: Open\n");
            foreach ($files as $path => $text) {
                $site->write('site/content/' . $path, $text);
            }
        });
    }

    private function code(string $path): int
    {
        return $this->get($this->reboot($this->role), $path)->getStatusCode();
    }

    private int $role = Role::EDITOR;

    /** @return array<string, array{string}> */
    public static function brokenFiles(): array
    {
        return ['syntax' => ["label: Secret\nroles: [admin\n"], 'not a map' => ["roles\n"]];
    }

    #[DataProvider('brokenFiles')]
    public function testBrokenCollectionFile(string $yaml): void
    {
        $this->site($this->role, ['collections/secret/_collection.yaml' => $yaml]);
        self::assertSame(403, $this->code('/admin/collections/secret'));
        self::assertSame(403, $this->code('/admin/collections/secret/a/edit'), 'also from the stored index');
        self::assertSame(200, $this->code('/admin/collections/open'));

        $this->role = Role::ADMIN;
        self::assertSame(200, $this->code('/admin/collections/secret/a/edit'));
    }

    public function testEmptyFileRestrictsNothing(): void
    {
        $this->site($this->role, ['collections/secret/_collection.yaml' => "# nothing yet\n", '_groups.yaml' => "\n"]);
        self::assertSame(200, $this->code('/admin/collections/secret'));
    }

    public function testBrokenGroupsFile(): void
    {
        $this->site($this->role, [
            'collections/secret/_collection.yaml' => "label: Secret\ngroup: Office\n",
            'pages/about/page.txt'                => "Title: About\nGroup: Office\n---\nx\n",
            'pages/free/page.txt'                 => "Title: Free\n---\nx\n",
            '_groups.yaml'                        => "office: { label: Office, roles: [admin]\n",
        ]);
        self::assertSame(403, $this->code('/admin/collections/secret'));
        self::assertSame(403, $this->code('/admin/pages/about/edit'));
        self::assertSame(200, $this->code('/admin/pages/free/edit'), 'in no group');
        self::assertSame(200, $this->code('/admin/collections/open'));

        $this->role = Role::ADMIN;
        self::assertSame(200, $this->code('/admin/pages/about/edit'));
    }

    /** The site-wide file wins per group, so what it defines does not depend on the old file. */
    public function testBrokenOldGroupsFile(): void
    {
        $this->site($this->role, [
            'collections/secret/_collection.yaml' => "label: Secret\ngroup: Office\n",
            'collections/open/_collection.yaml'   => "label: Open\ngroup: Shop\n",
            '_groups.yaml'                        => "shop: { label: Shop }\n",
            'collections/_groups.yaml'            => "office: { roles: [admin]\n",
        ]);
        self::assertSame(403, $this->code('/admin/collections/secret'));
        self::assertSame(200, $this->code('/admin/collections/open'));
    }
}
