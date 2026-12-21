<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

use Station0\Plugin\BasePlugin;
use Station0\Plugin\Registrar;

/** Declares admin settings (PluginSettingsAppTest); /settings-fixture prints config(). */
final class SettingsPlugin extends BasePlugin
{
    public function name(): string
    {
        return 'tuned';
    }

    protected function defaults(): array
    {
        return ['greeting' => 'hello', 'limit' => 10, 'mode' => 'a', 'size' => 4, 'box' => [], 'role' => 'admin'];
    }

    protected function configure(array $config): array
    {
        if ((int) $config['limit'] > 100) {
            throw new \InvalidArgumentException('tuned: limit must be at most 100');
        }
        $config['box'] = ['enabled' => (bool) ($config['box']['enabled'] ?? false), 'color' => (string) ($config['box']['color'] ?? '')];
        return $config;
    }

    public function register(Registrar $r): void
    {
        $config = $this->config();
        $r->settings([
            'greeting'    => ['type' => 'text', 'label' => 'tuned_greeting', 'help' => 'Shown on top.'],
            'limit'       => ['type' => 'number', 'label' => 'Limit', 'min' => 1, 'width' => '1/2'],
            'mode'        => ['type' => 'select', 'label' => 'Mode', 'options' => ['a' => 'Mode A', 'b' => 'Mode B']],
            'size'        => ['type' => 'number', 'label' => 'Size', 'min' => 2, 'max' => 10, 'step' => 2],
            'box.enabled' => ['type' => 'boolean', 'label' => 'Box'],
            'box.color'   => ['type' => 'color', 'label' => 'Box color'],
        ], (string) $config['role'], 'tuned_label');
        $r->translations([
            'en' => ['tuned_label' => 'Tuned plugin', 'tuned_greeting' => 'Greeting'],
            'cs' => ['tuned_label' => 'Laděný plugin', 'tuned_greeting' => 'Pozdrav'],
        ]);
        $r->publicRoutes(function ($app) use ($config) {
            $app->get('/settings-fixture', function ($request, $response) use ($config) {
                $response->getBody()->write(json_encode($config));
                return $response->withHeader('Content-Type', 'application/json');
            });
        });
    }
}
