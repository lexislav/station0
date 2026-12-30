<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

use Station0\Plugin\BasePlugin;
use Station0\Plugin\Registrar;

/** Selects whose options a function supplies (PluginSelectOptionsAppTest). */
final class OptionsPlugin extends BasePlugin
{
    /** What the function returns; a Throwable is thrown. */
    public static mixed $options = [];
    public static int $calls = 0;

    public function name(): string
    {
        return 'acc-ounts';
    }

    public function register(Registrar $r): void
    {
        $supply = static function (): mixed {
            self::$calls++;
            if (self::$options instanceof \Throwable) {
                throw self::$options;
            }
            return self::$options;
        };
        $r->translations(['en' => ['acc_none' => 'No account']]);
        $r->pageFields('page', 'account', 'Account', [
            'login' => ['type' => 'select', 'label' => 'Login', 'translate' => false, 'placeholder' => 'acc_none', 'options' => $supply],
        ], 'chief-editor', placement: 'meta');
        $r->pageFields('page', 'more', 'More', [
            'team' => ['type' => 'select', 'label' => 'Team', 'multiple' => true, 'options' => static fn (): array => ['red' => 'Red', 'blue' => 'Blue']],
            'rows' => ['type' => 'list', 'label' => 'Rows', 'item' => [
                'who' => ['type' => 'select', 'label' => 'Who', 'options' => static fn (): array => array_map(static fn (int $i): string => "w{$i}", range(1, 20))],
            ]],
        ]);
    }
}
