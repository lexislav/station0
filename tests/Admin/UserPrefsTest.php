<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Station0\Service\UserPrefs;

final class UserPrefsTest extends TestCase
{
    public function testThemeDefaultsToSystemAndIsKeptPerUser(): void
    {
        $prefs = new UserPrefs(new \PDO('sqlite::memory:'));
        self::assertSame('system', $prefs->theme(1));

        $prefs->setTheme(1, 'dark');
        $prefs->setTheme(2, 'light');
        self::assertSame('dark', $prefs->theme(1));
        self::assertSame('light', $prefs->theme(2));

        $prefs->setTheme(1, 'system');
        self::assertNull($prefs->get(1, 'theme'), 'the default is not stored');

        $prefs->set(2, 'theme', 'purple');
        self::assertSame('system', $prefs->theme(2), 'an unknown stored value falls back to System');

        $prefs->forget(2);
        self::assertNull($prefs->get(2, 'theme'));
    }

    public function testUnknownThemeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new UserPrefs(new \PDO('sqlite::memory:')))->setTheme(1, 'neon');
    }
}
