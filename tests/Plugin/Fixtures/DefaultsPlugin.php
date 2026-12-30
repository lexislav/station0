<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

use Station0\Plugin\BasePlugin;
use Station0\Plugin\Registrar;

/** Declares the field defaults a test puts into $declare (closures can't be options of a written config). */
class DefaultsPlugin extends BasePlugin
{
    /** @var array<string, list<array{string, string, callable}>> plugin name ⇒ [target, field, value] */
    public static array $declare = [];

    public function name(): string
    {
        return 'defaults';
    }

    public function register(Registrar $r): void
    {
        foreach (self::$declare[$this->name()] ?? [] as [$target, $field, $value]) {
            $r->fieldDefault($target, $field, $value);
        }
    }
}
