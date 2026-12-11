<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\Roles;

final class RolesTest extends TestCase
{
    private array $map;

    protected function setUp(): void
    {
        $this->map = require dirname(__DIR__, 2) . '/config/roles.php';
    }

    public function testAHigherRolePassesTheChecksOfTheRolesBelow(): void
    {
        self::assertEqualsCanonicalizing(['editor', 'chief-editor', 'admin'], Roles::granting('editor', $this->map));
        self::assertEqualsCanonicalizing(['chief-editor', 'admin'], Roles::granting('chief-editor', $this->map));
        self::assertSame(['admin'], Roles::granting('admin', $this->map));
        self::assertEqualsCanonicalizing(['member', 'admin'], Roles::granting('member', $this->map));

        self::assertTrue(Roles::allows(['chief-editor'], 'editor', $this->map));
        self::assertFalse(Roles::allows(['editor'], 'chief-editor', $this->map));
        self::assertFalse(Roles::allows(['chief-editor'], 'admin', $this->map));
        self::assertFalse(Roles::allows(['chief-editor'], 'member', $this->map));
        self::assertTrue(Roles::allows(['admin'], 'chief-editor', $this->map));
        self::assertFalse(Roles::allows(['admin'], 'unknown', $this->map));
        self::assertSame([], Roles::grantingMasks('unknown', $this->map));
    }

    public function testAdminRolesListedInConfigLetTheRolesAboveIn(): void
    {
        self::assertEqualsCanonicalizing(['admin', 'editor', 'chief-editor'], Roles::expand(['admin', 'editor'], $this->map));
        self::assertEqualsCanonicalizing(['editor', 'chief-editor'], Roles::expand(['editor', 'nope'], $this->map));
        self::assertSame(['admin'], Roles::expand(['admin'], $this->map));
    }

    public function testAChiefEditorManagesEveryRoleButAdmin(): void
    {
        self::assertSame(array_keys($this->map), Roles::assignable(['admin'], $this->map));
        self::assertSame(['chief-editor', 'editor', 'member'], Roles::assignable(['chief-editor'], $this->map));
        self::assertSame([], Roles::assignable(['editor'], $this->map));
        self::assertSame([], Roles::assignable(['member'], $this->map));
    }

    public function testTopIsTheHighestAdminRole(): void
    {
        self::assertSame('admin', Roles::top(['editor', 'admin']));
        self::assertSame('chief-editor', Roles::top(['member', 'chief-editor']));
        self::assertNull(Roles::top(['member']));
    }
}
