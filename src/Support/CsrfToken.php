<?php

declare(strict_types=1);

namespace Station0\Support;

use Station0\Middleware\SessionGuard;

/**
 * The `csrf` Twig global: `csrf.nameKey` / `csrf.valueKey` are fixed;
 * `csrf.name` / `csrf.value` are the request's token when the Guard set one,
 * else created on first read (SessionGuard::tokenPair() — that starts the
 * session). A page that never prints a token never starts a session.
 *
 * @implements \ArrayAccess<string, ?string>
 */
final class CsrfToken implements \ArrayAccess
{
    /** @var array<string, string>|null */
    private ?array $pair = null;

    public function __construct(
        private readonly SessionGuard $guard,
        private readonly ?string $name = null,
        private readonly ?string $value = null,
    ) {}

    public function offsetExists(mixed $offset): bool
    {
        return in_array($offset, ['nameKey', 'valueKey', 'name', 'value'], true);
    }

    public function offsetGet(mixed $offset): ?string
    {
        return match ($offset) {
            'nameKey'  => $this->guard->getTokenNameKey(),
            'valueKey' => $this->guard->getTokenValueKey(),
            'name'     => $this->name ?? $this->pair()[$this->guard->getTokenNameKey()] ?? null,
            'value'    => $this->value ?? $this->pair()[$this->guard->getTokenValueKey()] ?? null,
            default    => null,
        };
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('The csrf global is read-only.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('The csrf global is read-only.');
    }

    /** @return array<string, string> */
    private function pair(): array
    {
        return $this->pair ??= $this->guard->tokenPair();
    }
}
